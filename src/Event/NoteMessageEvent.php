<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;

/**
 * A message of a note was posted, edited or is about to be deleted.
 */
class NoteMessageEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param \Drupal\editorial_notes\NoteMessageInterface $message
   *   The message.
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note it belongs to.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who posted, edited or is deleting it.
   * @param \Drupal\user\UserInterface[] $mentioned
   *   The people the message mentions who can see the note: all of them when
   *   it is posted, the ones an edit added, none when it is deleted.
   * @param bool $isFirst
   *   TRUE for the message that started the note, FALSE otherwise.
   */
  public function __construct(
    public readonly NoteMessageInterface $message,
    public readonly NoteThreadInterface $thread,
    public readonly AccountInterface $account,
    public readonly array $mentioned,
    public readonly bool $isFirst,
  ) {}

}
