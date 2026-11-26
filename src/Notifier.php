<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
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
 */
class Notifier {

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
   *   How many emails were sent.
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
   *   How many emails were sent.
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
   * Sends one email per recipient.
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
   *   How many emails were sent.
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
      'quote' => Unicode::truncate($thread->getAnchor()->exact, 300, TRUE, TRUE),
      'body' => $message->getBody(),
      'url' => $url,
    ];
    $flood_id = 'uid:' . $author->id();
    $sent = 0;
    foreach ($recipients as $recipient) {
      $user = $recipient['user'];
      $email = $user->getEmail();
      // Someone can lose access between being picked and the email going out
      // (or was never checked, like an earlier participant), so check again.
      if (!$email || !$user->isActive() || !$this->hosts->access($host, $user)->isAllowed()) {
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
      $result = $this->mailManager->mail('editorial_notes', $recipient['key'], $email, $user->getPreferredLangcode(), $params + ['recipient' => (string) $user->getDisplayName()]);
      if (!empty($result['result'])) {
        $sent++;
      }
    }
    return $sent;
  }

}
