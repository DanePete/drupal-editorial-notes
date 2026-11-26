<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Event;

/**
 * The events Editorial Notes dispatches.
 *
 * Every event fires after the change is saved. Subscribers can send their own
 * notifications (chat, task trackers) or keep an audit log; they cannot veto
 * the change.
 */
final class EditorialNotesEvents {

  /**
   * A note was started. The event is a NoteThreadEvent.
   */
  public const THREAD_CREATE = 'editorial_notes.thread_create';

  /**
   * A note was resolved. The event is a NoteThreadEvent.
   */
  public const THREAD_RESOLVE = 'editorial_notes.thread_resolve';

  /**
   * A resolved note was reopened. The event is a NoteThreadEvent.
   */
  public const THREAD_REOPEN = 'editorial_notes.thread_reopen';

  /**
   * A note is about to be deleted. The event is a NoteThreadEvent.
   */
  public const THREAD_DELETE = 'editorial_notes.thread_delete';

  /**
   * A message was posted: a note's first message or a reply.
   *
   * The event is a NoteMessageEvent and carries the people the message
   * mentions, after the module has checked they can see the note.
   */
  public const MESSAGE_CREATE = 'editorial_notes.message_create';

}
