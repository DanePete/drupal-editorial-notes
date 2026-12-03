<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\EntityOwnerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Emails people about notes: mentions, replies and new notes.
 *
 * Each person gets at most one email per message, for the most specific
 * reason: being mentioned beats taking part in the note (having written in
 * it or been mentioned in it before), which beats owning the content. Nobody
 * is emailed about their own message, or about a note they cannot see.
 *
 * Emails are worked out when the message is posted and sent once the
 * response has gone, so the person posting never waits on the mail server,
 * and a failed or slow send cannot fail the request or leave an error
 * message for their next page. Failures are logged on the module's channel.
 */
class Notifier implements DestructableInterface {

  /**
   * Emails worked out in this request and not yet sent.
   *
   * @var list<array{key: string, to: string, langcode: string, params: array<string, mixed>, thread: int, host: string}>
   */
  protected array $pending = [];

  /**
   * The flood event that caps how much mail one person's notes can send.
   */
  public const FLOOD_EVENT = 'editorial_notes.mail';

  /**
   * Emails one author's notes may trigger per window.
   *
   * Mentions are limited to people who can edit the content, so this guards
   * against a runaway script or a compromised editor account rather than
   * ordinary use: 100 an hour is far above what a person writes.
   */
  public const FLOOD_THRESHOLD = 100;

  /**
   * The flood window, in seconds.
   */
  public const FLOOD_WINDOW = 3600;

  /**
   * The start of every flood identifier, "uid-" and the author's user ID.
   *
   * Core's flood backends forget identifiers by a prefix followed by a dash,
   * which is how uninstalling clears them all.
   *
   * @see \Drupal\Core\Flood\PrefixFloodInterface::clearByPrefix()
   */
  public const FLOOD_PREFIX = 'uid';

  public function __construct(
    protected MailManagerInterface $mailManager,
    protected ConfigFactoryInterface $configFactory,
    protected FloodInterface $flood,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    #[Autowire(service: 'logger.channel.editorial_notes')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Sends the emails a newly posted message calls for.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\editorial_notes\NoteMessageInterface $message
   *   The message just posted.
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param \Drupal\user\UserInterface[] $mentioned
   *   People the message mentions, already checked by MentionFinder.
   * @param \Drupal\Core\Session\AccountInterface $author
   *   Who posted the message.
   * @param bool $is_first
   *   Whether the message started the note.
   *
   * @return int
   *   How many emails were queued; they go out after the response.
   */
  public function messagePosted(NoteThreadInterface $thread, NoteMessageInterface $message, ContentEntityInterface $host, array $mentioned, AccountInterface $author, bool $is_first): int {
    $settings = $this->configFactory->get('editorial_notes.settings');
    $recipients = [];

    if ($settings->get('notify_mentions')) {
      foreach ($mentioned as $user) {
        $recipients[(int) $user->id()] = ['user' => $user, 'key' => 'mention'];
      }
    }
    if (!$is_first && $settings->get('notify_participants')) {
      foreach ($this->participants($thread) as $user) {
        $recipients += [(int) $user->id() => ['user' => $user, 'key' => 'reply']];
      }
    }
    if ($is_first && $settings->get('notify_owner') && $host instanceof EntityOwnerInterface) {
      // Load by ID: the owner may have been deleted.
      $owner_id = (int) $host->getOwnerId();
      $owner = $owner_id ? $this->entityTypeManager->getStorage('user')->load($owner_id) : NULL;
      if ($owner) {
        $recipients += [(int) $owner->id() => ['user' => $owner, 'key' => 'new_note']];
      }
    }
    unset($recipients[(int) $author->id()]);

    return $this->send($recipients, $thread, $message, $host, $author);
  }

  /**
   * Emails people newly mentioned when a message is edited.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\editorial_notes\NoteMessageInterface $message
   *   The edited message.
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param \Drupal\user\UserInterface[] $added
   *   People mentioned by the edit who were not mentioned before.
   * @param \Drupal\Core\Session\AccountInterface $author
   *   Who edited the message.
   *
   * @return int
   *   How many emails were queued; they go out after the response.
   */
  public function mentionsAdded(NoteThreadInterface $thread, NoteMessageInterface $message, ContentEntityInterface $host, array $added, AccountInterface $author): int {
    if (!$this->configFactory->get('editorial_notes.settings')->get('notify_mentions')) {
      return 0;
    }
    $recipients = [];
    foreach ($added as $user) {
      $recipients[(int) $user->id()] = ['user' => $user, 'key' => 'mention'];
    }
    unset($recipients[(int) $author->id()]);
    return $this->send($recipients, $thread, $message, $host, $author);
  }

  /**
   * Returns everyone taking part in a note.
   *
   * That is the note's author, everyone who replied, and everyone mentioned
   * along the way: being pulled into a conversation subscribes you to it.
   *
   * @return \Drupal\user\UserInterface[]
   *   Users keyed by ID.
   */
  protected function participants(NoteThreadInterface $thread): array {
    $uids = [(int) $thread->getOwnerId()];
    // A note has at most NoteManager::MAX_MESSAGES_PER_THREAD messages.
    foreach ($this->entityTypeManager->getStorage('editorial_note_message')->loadByProperties(['thread' => $thread->id()]) as $message) {
      if ($message instanceof NoteMessageInterface) {
        $uids[] = (int) $message->getOwnerId();
        array_push($uids, ...$message->getMentionedUserIds());
      }
    }
    $uids = array_filter(array_unique($uids));
    $users = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($uids) as $user) {
      $users[(int) $user->id()] = $user;
    }
    return $users;
  }

  /**
   * Queues one email per recipient, for sending after the response.
   *
   * @param array<int, array{user: \Drupal\user\UserInterface, key: string}> $recipients
   *   Recipients keyed by user ID.
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\editorial_notes\NoteMessageInterface $message
   *   The message the email is about.
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param \Drupal\Core\Session\AccountInterface $author
   *   Who wrote the message.
   *
   * @return int
   *   How many emails were queued.
   */
  protected function send(array $recipients, NoteThreadInterface $thread, NoteMessageInterface $message, ContentEntityInterface $host, AccountInterface $author): int {
    if (!$recipients) {
      return 0;
    }
    $url = $host->hasLinkTemplate('edit-form')
      ? $host->toUrl('edit-form', ['absolute' => TRUE, 'fragment' => 'editorial-note-' . $thread->uuid()])->toString()
      : '';
    $params = [
      'author' => (string) $author->getDisplayName(),
      'title' => (string) $host->label(),
      'quote' => Unicode::truncate($thread->getAnchor()->readable(), 300, TRUE, TRUE),
      'body' => $message->getBody(),
      'url' => $url,
      // A failure is logged here; core's "Unable to send email" message
      // would only surface on some later page, about nothing in particular.
      '_error_message' => '',
    ];
    $flood_id = self::FLOOD_PREFIX . '-' . $author->id();
    $queued = 0;
    foreach ($recipients as $recipient) {
      $user = $recipient['user'];
      $email = $user->getEmail();
      // Someone can lose access between being picked and the email going out
      // (or was never checked, like an earlier participant), so check again:
      // the email quotes the passage, so it needs access to the field too.
      if (!$email || !$user->isActive() || !$this->hosts->access($host, $user, $thread->getFieldName())->isAllowed()) {
        continue;
      }
      if (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_THRESHOLD, self::FLOOD_WINDOW, $flood_id)) {
        // No names or addresses in the log: the note ID is enough to look the
        // rest up.
        $this->logger->warning('Note emails were held back because one author reached the limit of @limit an hour (note @id).', [
          '@limit' => self::FLOOD_THRESHOLD,
          '@id' => $thread->id(),
        ]);
        break;
      }
      $this->flood->register(self::FLOOD_EVENT, self::FLOOD_WINDOW, $flood_id);
      $this->pending[] = [
        'key' => $recipient['key'],
        'to' => $email,
        'langcode' => $user->getPreferredLangcode(),
        'params' => $params + ['recipient' => (string) $user->getDisplayName()],
        'thread' => (int) $thread->id(),
        'host' => $host->getEntityTypeId() . ' ' . $host->id(),
      ];
      $queued++;
    }
    return $queued;
  }

  /**
   * Sends the emails queued in this request.
   *
   * Runs on its own once the response is sent (see destruct()); tests and
   * code that need the emails out at once can call it.
   *
   * @return int
   *   How many were accepted by the mail system.
   */
  public function flush(): int {
    $sent = 0;
    while ($item = array_shift($this->pending)) {
      try {
        $result = $this->mailManager->mail('editorial_notes', $item['key'], $item['to'], $item['langcode'], $item['params']);
        if (!empty($result['result'])) {
          $sent++;
          continue;
        }
      }
      catch (\Throwable $e) {
        // Only the exception's class: mail transports put the recipient's
        // address in their messages, and the log carries no personal data.
        $this->logger->error('A note email could not be sent (note @id on @host): @class.', [
          '@id' => $item['thread'],
          '@host' => $item['host'],
          '@class' => get_class($e),
        ]);
        continue;
      }
      $this->logger->error('A note email could not be sent (note @id on @host).', [
        '@id' => $item['thread'],
        '@host' => $item['host'],
      ]);
    }
    return $sent;
  }

  /**
   * Returns how many emails wait to be sent.
   */
  public function pendingCount(): int {
    return count($this->pending);
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $this->flush();
  }

}
