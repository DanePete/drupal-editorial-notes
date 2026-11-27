<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Event;

/**
 * The events Editorial Notes dispatches.
 *
 * Every event fires after the change is saved, except the two delete events,
 * which fire just before, while the note or message can still be read.
 * Subscribers can send their own notifications (chat, task trackers) or keep
 * an audit log; they cannot veto the change.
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
   *
   * Its messages go with it; no MESSAGE_DELETE fires for them.
   */
  public const THREAD_DELETE = 'editorial_notes.thread_delete';

  /**
   * A note was attached to another passage. The event is a NoteThreadEvent.
   *
   * Anchors that follow the text as people edit it are not moves: those are
   * saved with the content and fire nothing.
   */
  public const THREAD_MOVE = 'editorial_notes.thread_move';

  /**
   * A message was posted: a note's first message or a reply.
   *
   * The event is a NoteMessageEvent and carries the people the message
   * mentions, after the module has checked they can see the note.
   */
  public const MESSAGE_CREATE = 'editorial_notes.message_create';

  /**
   * A message's text was changed by its author.
   *
   * The event is a NoteMessageEvent; its mentioned people are only those the
   * edit added.
   */
  public const MESSAGE_UPDATE = 'editorial_notes.message_update';

  /**
   * A reply is about to be deleted. The event is a NoteMessageEvent.
   *
   * Deleting a note's first message deletes the note, which fires
   * THREAD_DELETE instead.
   */
  public const MESSAGE_DELETE = 'editorial_notes.message_delete';

}
