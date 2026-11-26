<?php

/**
 * @file
 * Documents the events Editorial Notes dispatches.
 *
 * The module has no hooks of its own. Notes and messages are content
 * entities, so the usual entity hooks fire for them, for example
 * hook_editorial_note_thread_insert() and hook_editorial_note_message_insert().
 * Prefer the events below: they carry the context the entity hooks lack, such
 * as who was mentioned and whether a message started its note.
 */

declare(strict_types=1);

/**
 * @defgroup editorial_notes_events Editorial Notes events
 * @{
 * Events fired after a note changes.
 *
 * All of them are dispatched after the change is saved, so a subscriber sees
 * the stored state and cannot veto it. Their names are constants on
 * \Drupal\editorial_notes\Event\EditorialNotesEvents:
 *
 * - THREAD_CREATE, THREAD_RESOLVE, THREAD_REOPEN, THREAD_DELETE: a
 *   \Drupal\editorial_notes\Event\NoteThreadEvent, with the note and the
 *   account that acted. THREAD_DELETE fires just before the note is deleted,
 *   so the note and its messages can still be read.
 * - MESSAGE_CREATE: a \Drupal\editorial_notes\Event\NoteMessageEvent, with
 *   the message, its note, the author, the people it mentions (only those
 *   who can see the note) and whether it is the note's first message.
 *
 * An example subscriber that posts every mention to a chat service. The
 * module's own email goes out regardless; this is additional.
 *
 * @code
 * namespace Drupal\acme_chat\EventSubscriber;
 *
 * use Drupal\editorial_notes\Event\EditorialNotesEvents;
 * use Drupal\editorial_notes\Event\NoteMessageEvent;
 * use Symfony\Component\EventDispatcher\EventSubscriberInterface;
 *
 * final class NoteMentionsToChat implements EventSubscriberInterface {
 *
 *   public function __construct(private readonly AcmeChatClient $chat) {}
 *
 *   public static function getSubscribedEvents(): array {
 *     return [EditorialNotesEvents::MESSAGE_CREATE => 'onMessage'];
 *   }
 *
 *   public function onMessage(NoteMessageEvent $event): void {
 *     foreach ($event->mentioned as $user) {
 *       $this->chat->direct($user, sprintf('%s mentioned you: %s',
 *         $event->account->getDisplayName(),
 *         $event->message->getBody(),
 *       ));
 *     }
 *   }
 *
 * }
 * @endcode
 * @}
 */
