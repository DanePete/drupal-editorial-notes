<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\Event\EditorialNotesEvents;
use Drupal\editorial_notes\Event\NoteMessageEvent;
use Drupal\editorial_notes\Event\NoteThreadEvent;
use Drupal\editorial_notes\Exception\NoteValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Creates, changes and removes notes.
 *
 * Every write goes through here, so the limits, the mentions check, the
 * events and the emails apply the same way whether a change comes from the
 * notes panel, the edit form or Drush. Access is the caller's job: routes
 * check it with entity access and NoteHosts::access() before calling in.
 */
class NoteManager {

  /**
   * The most notes one piece of content can have, open and resolved.
   *
   * The edit form loads every open note at once, so the number has to be
   * bounded; resolved notes can be deleted, by hand or by the purge setting,
   * to make room.
   */
  public const MAX_THREADS_PER_HOST = 1000;

  /**
   * The most messages, the note included, one note can have.
   */
  public const MAX_MESSAGES_PER_THREAD = 500;

  /**
   * How many resolved notes the panel loads at a time.
   */
  public const RESOLVED_PAGE_SIZE = 50;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected MentionFinder $mentions,
    protected Notifier $notifier,
    protected MessageAuthorIndex $authors,
    protected EventDispatcherInterface $eventDispatcher,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'logger.channel.editorial_notes')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Builds a query for the notes that show on a translation's edit form.
   *
   * Only notes on fields the content still has count: a field removed from
   * the bundle takes its notes out of sight, and out of the publishing gate,
   * at once. Given an account, only notes on fields it can see count.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation.
   * @param bool|null $resolved
   *   TRUE or FALSE for resolved or open notes, NULL for both.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Only the notes on fields this account can see, or NULL for all.
   * @param string[]|null $langcodes
   *   The language codes to count notes under, or NULL for the ones the
   *   translation's form shows. The publishing gate adds the stored code
   *   when a save changes the content's language.
   */
  public function threadQuery(ContentEntityInterface $host, ?bool $resolved, ?AccountInterface $account = NULL, ?array $langcodes = NULL): QueryInterface {
    $query = $this->threadStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $host->getEntityTypeId())
      ->condition('entity_id', (int) $host->id())
      ->condition('entity_langcode', $langcodes ?? $this->hosts->visibleLangcodes($host), 'IN');
    $fields = $this->hosts->noteFields($host, $account);
    if ($fields) {
      $query->condition('field_name', $fields, 'IN');
    }
    else {
      // No field to show notes for; IDs start at 1, so this matches nothing.
      $query->condition('id', 0);
    }
    if ($resolved !== NULL) {
      $query->condition('resolved', (int) $resolved);
    }
    return $query;
  }

  /**
   * Loads the notes that show on a translation's edit form.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation.
   * @param bool $resolved
   *   Whether to load resolved notes rather than open ones.
   * @param int $offset
   *   Resolved notes are paged; where to start.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Only the notes on fields this account can see, or NULL for all.
   *
   * @return \Drupal\editorial_notes\NoteThreadInterface[]
   *   Open notes oldest first, or one page of resolved notes newest first.
   */
  public function loadThreads(ContentEntityInterface $host, bool $resolved = FALSE, int $offset = 0, ?AccountInterface $account = NULL): array {
    $query = $this->threadQuery($host, $resolved, $account);
    if ($resolved) {
      $query->sort('resolved_time', 'DESC')->sort('id', 'DESC')->range($offset, self::RESOLVED_PAGE_SIZE);
    }
    else {
      // Bounded by MAX_THREADS_PER_HOST.
      $query->sort('id');
    }
    $threads = [];
    $ids = $query->execute();
    assert(is_array($ids));
    foreach (array_chunk($ids, 200) as $chunk) {
      foreach ($this->threadStorage()->loadMultiple($chunk) as $thread) {
        assert($thread instanceof NoteThreadInterface);
        $threads[(int) $thread->id()] = $thread;
      }
    }
    return $threads;
  }

  /**
   * Counts the notes on a translation, as its edit form shows them.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation.
   * @param bool|null $resolved
   *   TRUE or FALSE for resolved or open notes, NULL for both.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Only the notes on fields this account can see, or NULL for all.
   * @param string[]|null $langcodes
   *   The language codes to count under; see threadQuery().
   */
  public function countThreads(ContentEntityInterface $host, ?bool $resolved, ?AccountInterface $account = NULL, ?array $langcodes = NULL): int {
    return (int) $this->threadQuery($host, $resolved, $account, $langcodes)->count()->execute();
  }

  /**
   * Counts the open notes on a translation, as the publishing gate does.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation.
   * @param string[]|null $langcodes
   *   The language codes to count under; see threadQuery().
   */
  public function countOpen(ContentEntityInterface $host, ?array $langcodes = NULL): int {
    return $this->countThreads($host, FALSE, NULL, $langcodes);
  }

  /**
   * Whether any note on a piece of content is open, in any language or field.
   *
   * One indexed query, so the publishing gate can step aside for content
   * without open notes before it loads anything.
   */
  public function hasOpenNotes(string $entity_type_id, int $entity_id): bool {
    return (bool) $this->threadStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $entity_type_id)
      ->condition('entity_id', $entity_id)
      ->condition('resolved', 0)
      ->count()
      ->execute();
  }

  /**
   * Returns who started the open notes an account cannot see.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account; notes on fields it can see are left out, unless it cannot
   *   use notes on this content at all.
   * @param bool $can_see_notes
   *   Whether the account can use notes on the content.
   * @param string[]|null $langcodes
   *   The language codes to look under; see threadQuery().
   *
   * @return int[]
   *   User IDs, at most 20, oldest note first; 0 for a deleted account.
   */
  public function hiddenOpenNoteOwners(ContentEntityInterface $host, AccountInterface $account, bool $can_see_notes, ?array $langcodes = NULL): array {
    $all = $this->hosts->noteFields($host);
    $hidden = $can_see_notes ? array_values(array_diff($all, $this->hosts->noteFields($host, $account))) : $all;
    if (!$hidden) {
      return [];
    }
    $rows = $this->threadStorage()->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $host->getEntityTypeId())
      ->condition('entity_id', (int) $host->id())
      ->condition('entity_langcode', $langcodes ?? $this->hosts->visibleLangcodes($host), 'IN')
      ->condition('field_name', $hidden, 'IN')
      ->condition('resolved', 0)
      ->groupBy('uid')
      ->aggregate('id', 'MIN')
      ->sortAggregate('id', 'MIN', 'ASC')
      ->range(0, 20)
      ->execute();
    return array_map(static fn (array $row): int => (int) $row['uid'], $rows);
  }

  /**
   * Loads the messages of a set of notes.
   *
   * @param int[] $thread_ids
   *   Note IDs.
   *
   * @return array<int, \Drupal\editorial_notes\NoteMessageInterface[]>
   *   Messages keyed by note ID, oldest first. Each note has at most
   *   MAX_MESSAGES_PER_THREAD.
   */
  public function loadMessages(array $thread_ids): array {
    $messages = array_fill_keys(array_map('intval', $thread_ids), []);
    foreach (array_chunk(array_values($thread_ids), 200) as $chunk) {
      $ids = $this->messageStorage()->getQuery()
        ->accessCheck(FALSE)
        ->condition('thread', $chunk, 'IN')
        ->sort('created')
        ->sort('id')
        ->execute();
      foreach (array_chunk($ids, 500) as $id_chunk) {
        foreach ($this->messageStorage()->loadMultiple($id_chunk) as $message) {
          assert($message instanceof NoteMessageInterface);
          $messages[$message->getThreadId()][(int) $message->id()] = $message;
        }
      }
    }
    $this->authors->prime($messages);
    return $messages;
  }

  /**
   * Starts a note.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation being edited.
   * @param string $field_name
   *   The formatted text field the passage is in.
   * @param int $delta
   *   The field item the passage is in.
   * @param \Drupal\editorial_notes\Anchor $anchor
   *   Where the passage is.
   * @param string $body
   *   What the note says.
   * @param mixed $mention_ids
   *   The user IDs the composer says are mentioned, untrusted.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is writing the note.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  public function createThread(ContentEntityInterface $host, string $field_name, int $delta, Anchor $anchor, string $body, mixed $mention_ids, AccountInterface $account): NoteThreadInterface {
    $this->assertNotableField($host, $field_name, $delta, $account);
    $body = $this->validateBody($body);
    if ($this->countThreads($host, NULL) >= self::MAX_THREADS_PER_HOST) {
      throw new NoteValidationException(new TranslatableMarkup('This content already has @count notes, the most it can hold. Delete resolved notes to make room.', ['@count' => self::MAX_THREADS_PER_HOST]));
    }
    $mentioned = $this->mentions->filter($host, $mention_ids, $body, $account, $field_name);

    $thread = $this->threadStorage()->create([
      'uid' => $account->id(),
      'entity_type' => $host->getEntityTypeId(),
      'entity_id' => (int) $host->id(),
      'entity_langcode' => $this->hosts->threadLangcode($host, $field_name),
      'field_name' => $field_name,
      'field_delta' => $delta,
      'revision_id' => $this->revisionId($host),
    ]);
    assert($thread instanceof NoteThreadInterface);
    $thread->setAnchor($anchor)->save();

    $message = $this->messageStorage()->create([
      'thread' => $thread->id(),
      'uid' => $account->id(),
      'body' => $body,
    ]);
    assert($message instanceof NoteMessageInterface);
    $message->setMentionedUserIds(array_keys($mentioned))->save();

    $this->eventDispatcher->dispatch(new NoteThreadEvent($thread, $account), EditorialNotesEvents::THREAD_CREATE);
    $this->eventDispatcher->dispatch(new NoteMessageEvent($message, $thread, $account, $mentioned, TRUE), EditorialNotesEvents::MESSAGE_CREATE);
    $this->notifier->messagePosted($thread, $message, $host, $mentioned, $account, TRUE);
    return $thread;
  }

  /**
   * Replies to a note. Replying to a resolved note reopens it.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  public function addReply(NoteThreadInterface $thread, string $body, mixed $mention_ids, AccountInterface $account): NoteMessageInterface {
    $host = $this->requireHost($thread);
    $body = $this->validateBody($body);
    $count = (int) $this->messageStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('thread', $thread->id())
      ->count()
      ->execute();
    if ($count >= self::MAX_MESSAGES_PER_THREAD) {
      throw new NoteValidationException(new TranslatableMarkup('This note has @count messages, the most it can hold. Start a new note to carry on.', ['@count' => self::MAX_MESSAGES_PER_THREAD]));
    }
    $mentioned = $this->mentions->filter($host, $mention_ids, $body, $account, $thread->getFieldName());

    $message = $this->messageStorage()->create([
      'thread' => $thread->id(),
      'uid' => $account->id(),
      'body' => $body,
    ]);
    assert($message instanceof NoteMessageInterface);
    $message->setMentionedUserIds(array_keys($mentioned))->save();

    $reopened = $thread->isResolved();
    if ($reopened) {
      $thread->reopen();
    }
    $thread->setChangedTime($this->time->getRequestTime())->save();

    if ($reopened) {
      $this->eventDispatcher->dispatch(new NoteThreadEvent($thread, $account), EditorialNotesEvents::THREAD_REOPEN);
    }
    $this->eventDispatcher->dispatch(new NoteMessageEvent($message, $thread, $account, $mentioned, FALSE), EditorialNotesEvents::MESSAGE_CREATE);
    $this->notifier->messagePosted($thread, $message, $host, $mentioned, $account, FALSE);
    return $message;
  }

  /**
   * Changes the text of a message, emailing anyone newly mentioned.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  public function editMessage(NoteMessageInterface $message, string $body, mixed $mention_ids, AccountInterface $account): void {
    $thread = $message->getThread();
    if (!$thread) {
      throw new NoteValidationException(new TranslatableMarkup('The note this message belongs to no longer exists.'));
    }
    $host = $this->requireHost($thread);
    $body = $this->validateBody($body);
    $before = $message->getMentionedUserIds();
    $mentioned = $this->mentions->filter($host, $mention_ids, $body, $account, $thread->getFieldName());
    if ($body === $message->getBody() && array_keys($mentioned) === $before) {
      return;
    }
    $message->setBody($body)
      ->setMentionedUserIds(array_keys($mentioned))
      ->setEdited(TRUE)
      ->save();
    $added = array_diff_key($mentioned, array_flip($before));
    $this->eventDispatcher->dispatch(new NoteMessageEvent($message, $thread, $account, $added, FALSE), EditorialNotesEvents::MESSAGE_UPDATE);
    if ($added) {
      $this->notifier->mentionsAdded($thread, $message, $host, $added, $account);
    }
  }

  /**
   * Whether a message is the one that started its note.
   */
  public function isFirstMessage(NoteMessageInterface $message): bool {
    $first = $this->messageStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('thread', $message->getThreadId())
      ->sort('created')
      ->sort('id')
      ->range(0, 1)
      ->execute();
    return (int) reset($first) === (int) $message->id();
  }

  /**
   * Deletes a reply; deleting a note's first message deletes the note.
   *
   * The caller checks the matching access: "delete" on the message for a
   * reply, "delete" on the note for its first message.
   *
   * @return bool
   *   TRUE when the whole note was deleted.
   */
  public function deleteMessage(NoteMessageInterface $message, AccountInterface $account): bool {
    $thread = $message->getThread();
    if ($thread && $this->isFirstMessage($message)) {
      $this->deleteThread($thread, $account);
      return TRUE;
    }
    if ($thread) {
      $this->eventDispatcher->dispatch(new NoteMessageEvent($message, $thread, $account, [], FALSE), EditorialNotesEvents::MESSAGE_DELETE);
    }
    $message->delete();
    return FALSE;
  }

  /**
   * Deletes a note with its messages and reactions.
   */
  public function deleteThread(NoteThreadInterface $thread, AccountInterface $account): void {
    $this->eventDispatcher->dispatch(new NoteThreadEvent($thread, $account), EditorialNotesEvents::THREAD_DELETE);
    $thread->delete();
  }

  /**
   * Resolves or reopens a note.
   */
  public function setResolved(NoteThreadInterface $thread, bool $resolved, AccountInterface $account): void {
    if ($thread->isResolved() === $resolved) {
      return;
    }
    if ($resolved) {
      $thread->resolve((int) $account->id(), $this->time->getRequestTime());
    }
    else {
      $thread->reopen();
    }
    $thread->setChangedTime($this->time->getRequestTime())->save();
    $this->eventDispatcher->dispatch(
      new NoteThreadEvent($thread, $account),
      $resolved ? EditorialNotesEvents::THREAD_RESOLVE : EditorialNotesEvents::THREAD_REOPEN,
    );
  }

  /**
   * Attaches a note to another passage, possibly in another field.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation being edited, which the note must show on.
   * @param string $field_name
   *   The field the new passage is in.
   * @param int $delta
   *   The field item the new passage is in.
   * @param \Drupal\editorial_notes\Anchor $anchor
   *   Where the new passage is.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is moving the note.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  public function moveThread(NoteThreadInterface $thread, ContentEntityInterface $host, string $field_name, int $delta, Anchor $anchor, AccountInterface $account): void {
    // The note may land in this translation, where it would hold back its
    // publishing: a shared note can be moved from any translation's form,
    // so edit access to the one named is checked here, not only to the
    // note's current place.
    if (!$this->hosts->access($host, $account, $field_name, 'update')->isAllowed()) {
      throw new NoteValidationException(new TranslatableMarkup('Notes cannot be added to this field.'));
    }
    $this->assertNotableField($host, $field_name, $delta, $account);
    $thread->setLocation($field_name, $delta)
      ->setAnchor($anchor)
      ->setDetached(FALSE);
    $thread->set('entity_langcode', $this->hosts->threadLangcode($host, $field_name));
    // Moving the passage is housekeeping, not activity, so it does not bump
    // the note's "last activity" time.
    $thread->setSyncing(TRUE);
    $thread->save();
    $thread->setSyncing(FALSE);
    $this->eventDispatcher->dispatch(new NoteThreadEvent($thread, $account), EditorialNotesEvents::THREAD_MOVE);
  }

  /**
   * Stores the anchors the editor reported when the content was saved.
   *
   * The editor knows where each open note's passage ended up after every
   * edit made in this session, so its report replaces the stored anchors and
   * ties them to the revision just saved. Entries are untrusted form input,
   * and each is checked on its own: one that does not describe an open note
   * on this content, on a field the account may change, is skipped and the
   * rest still apply.
   *
   * Nothing is stored from a workspace: notes belong to the live content,
   * and the workspace's text is not what they are anchored to.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The translation just saved.
   * @param mixed $payload
   *   Decoded JSON: note UUID => ['field', 'delta', 'anchor', 'detached'].
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Who saved the content: only notes they may change are updated. NULL
   *   for code that has already decided, which updates any open note.
   *
   * @return int
   *   How many notes were updated.
   */
  public function applyAnchors(ContentEntityInterface $host, mixed $payload, ?AccountInterface $account = NULL): int {
    if (!is_array($payload) || !$payload || $this->hosts->inWorkspace()) {
      return 0;
    }
    $revision_id = $this->revisionId($host);
    $by_uuid = [];
    foreach ($this->loadThreads($host, FALSE, 0, $account) as $thread) {
      $by_uuid[(string) $thread->uuid()] = $thread;
    }
    $editable = [];
    $updated = 0;
    $skipped = 0;
    foreach ($payload as $uuid => $entry) {
      $thread = $by_uuid[(string) $uuid] ?? NULL;
      if (!$thread || !is_array($entry)) {
        $skipped++;
        continue;
      }
      $field_name = $thread->getFieldName();
      if ($account) {
        $editable[$field_name] ??= $this->hosts->fieldAccess($host, $field_name, $account, 'update')->isAllowed();
        if (!$editable[$field_name]) {
          $skipped++;
          continue;
        }
      }
      $delta = $entry['delta'] ?? $thread->getDelta();
      // A note only changes field through moveThread(), which checks the
      // field; the save report may move it between items of its field.
      if (($entry['field'] ?? NULL) !== $field_name || !is_int($delta) || !$this->isValidDelta($host, $field_name, $delta)) {
        $skipped++;
        continue;
      }
      if (!empty($entry['detached'])) {
        // Keep the last known anchor: it is the best chance of finding the
        // passage again if the text comes back.
        $thread->setDetached(TRUE);
      }
      else {
        try {
          $thread->setAnchor(Anchor::fromArray($entry['anchor'] ?? NULL))->setDetached(FALSE);
        }
        catch (NoteValidationException) {
          $skipped++;
          continue;
        }
      }
      $thread->setLocation($field_name, $delta)->setHostRevisionId($revision_id);
      if ($thread->hasTranslationChanges()) {
        $thread->setSyncing(TRUE);
        $thread->save();
        $thread->setSyncing(FALSE);
        $updated++;
      }
    }
    if ($skipped) {
      $this->logger->notice('Skipped @count note anchors that did not match an open note on @type @id when it was saved.', [
        '@count' => $skipped,
        '@type' => $host->getEntityTypeId(),
        '@id' => $host->id(),
      ]);
    }
    return $updated;
  }

  /**
   * Moves a translation's notes to a new language code.
   *
   * When the language of the content's original is changed, its notes would
   * otherwise stay under the old code, which no translation has any more.
   * Content changed to "Not applicable" takes its notes to that code, the one
   * shared notes use, which is the only one its form shows; notes already
   * under it stay shared whatever the content changes to.
   *
   * @param string $entity_type_id
   *   The content's entity type.
   * @param int $entity_id
   *   The content's ID.
   * @param string $from
   *   The old language code.
   * @param string $to
   *   The new language code.
   *
   * @return int
   *   How many notes moved.
   */
  public function changeHostLangcode(string $entity_type_id, int $entity_id, string $from, string $to): int {
    if ($from === $to || $from === NoteThreadInterface::SHARED_LANGCODE) {
      return 0;
    }
    $ids = $this->threadStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $entity_type_id)
      ->condition('entity_id', $entity_id)
      ->condition('entity_langcode', $from)
      ->execute();
    // Bounded by MAX_THREADS_PER_HOST.
    foreach (array_chunk($ids, 50) as $chunk) {
      foreach ($this->threadStorage()->loadMultiple($chunk) as $thread) {
        assert($thread instanceof NoteThreadInterface);
        $thread->set('entity_langcode', $to);
        $thread->setSyncing(TRUE);
        $thread->save();
        $thread->setSyncing(FALSE);
      }
    }
    return count($ids);
  }

  /**
   * Deletes the notes on a piece of content.
   *
   * @param string $entity_type_id
   *   The content's entity type.
   * @param int $entity_id
   *   The content's ID.
   * @param string|null $langcode
   *   Only this translation's notes, or NULL for all of them.
   *
   * @return int
   *   How many notes were deleted.
   */
  public function deleteForHost(string $entity_type_id, int $entity_id, ?string $langcode = NULL): int {
    $query = $this->threadStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $entity_type_id)
      ->condition('entity_id', $entity_id);
    if ($langcode !== NULL) {
      $query->condition('entity_langcode', $langcode);
    }
    $ids = $query->execute();
    // Bounded by MAX_THREADS_PER_HOST.
    foreach (array_chunk($ids, 50) as $chunk) {
      $this->threadStorage()->delete($this->threadStorage()->loadMultiple($chunk));
    }
    return count($ids);
  }

  /**
   * Deletes resolved notes that have not changed for a while.
   *
   * @param int $older_than
   *   Age in seconds since the note's last activity.
   * @param int $limit
   *   The most notes to delete in this call.
   *
   * @return int
   *   How many notes were deleted.
   */
  public function purgeResolved(int $older_than, int $limit = 50): int {
    $ids = $this->threadStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('resolved', 1)
      ->condition('changed', $this->time->getRequestTime() - $older_than, '<')
      ->sort('changed')
      ->range(0, $limit)
      ->execute();
    foreach (array_chunk($ids, 50) as $chunk) {
      $this->threadStorage()->delete($this->threadStorage()->loadMultiple($chunk));
    }
    return count($ids);
  }

  /**
   * Cleans up and checks the text of a message.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  public function validateBody(mixed $body): string {
    if (!is_string($body)) {
      throw new NoteValidationException(new TranslatableMarkup('Write something first.'));
    }
    // One newline convention, and no control characters other than line
    // breaks and tabs: they render as nothing and only hide text. Format
    // characters stay: zero-width joiners build emoji and bidi marks keep
    // right-to-left text readable.
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $body = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $body));
    if ($body === '') {
      throw new NoteValidationException(new TranslatableMarkup('Write something first.'));
    }
    $max = (int) $this->configFactory->get('editorial_notes.settings')->get('max_length');
    if (mb_strlen($body) > $max) {
      throw new NoteValidationException(new TranslatableMarkup('Notes can be at most @max characters long. This one has @count.', [
        '@max' => $max,
        '@count' => mb_strlen($body),
      ]));
    }
    return $body;
  }

  /**
   * Checks that a field item can take a note from this person.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  protected function assertNotableField(ContentEntityInterface $host, string $field_name, int $delta, AccountInterface $account): void {
    if (!$this->hosts->fieldAccess($host, $field_name, $account, 'update')->isAllowed() || !$this->isValidDelta($host, $field_name, $delta)) {
      throw new NoteValidationException(new TranslatableMarkup('Notes cannot be added to this field.'));
    }
  }

  /**
   * Whether a field of the content can have an item at a delta.
   */
  protected function isValidDelta(ContentEntityInterface $host, string $field_name, int $delta): bool {
    $cardinality = $host->getFieldDefinition($field_name)?->getFieldStorageDefinition()->getCardinality() ?? 1;
    // Unlimited fields are capped well inside the unsigned column.
    return $delta >= 0 && $delta <= 1000 && ($cardinality < 1 || $delta < $cardinality);
  }

  /**
   * Loads the content a note is on, or explains that it is gone.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  protected function requireHost(NoteThreadInterface $thread): ContentEntityInterface {
    $host = $this->hosts->loadForThread($thread);
    if (!$host) {
      throw new NoteValidationException(new TranslatableMarkup('The content this note is on no longer exists.'));
    }
    return $host;
  }

  /**
   * Returns the content's revision ID, if it has revisions.
   */
  protected function revisionId(ContentEntityInterface $host): ?int {
    $id = $host->getEntityType()->isRevisionable() ? $host->getRevisionId() : NULL;
    return $id === NULL ? NULL : (int) $id;
  }

  /**
   * Returns the note storage.
   */
  protected function threadStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('editorial_note_thread');
  }

  /**
   * Returns the message storage.
   */
  protected function messageStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('editorial_note_message');
  }

}
