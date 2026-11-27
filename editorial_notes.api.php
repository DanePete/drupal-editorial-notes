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
 * Events fired when a note changes.
 *
 * They are dispatched after the change is saved, so a subscriber sees the
 * stored state and cannot veto it; the two delete events fire just before,
 * so what is being deleted can still be read. Their names are constants on
 * \Drupal\editorial_notes\Event\EditorialNotesEvents:
 *
 * - THREAD_CREATE, THREAD_RESOLVE, THREAD_REOPEN, THREAD_MOVE, THREAD_DELETE:
 *   a \Drupal\editorial_notes\Event\NoteThreadEvent, with the note and the
 *   account that acted. THREAD_DELETE fires just before the note is deleted,
 *   with its messages, which fire no events of their own.
 * - MESSAGE_CREATE, MESSAGE_UPDATE, MESSAGE_DELETE: a
 *   \Drupal\editorial_notes\Event\NoteMessageEvent, with the message, its
 *   note, the account, the people it mentions (only those who can see the
 *   note: all of them for a new message, those an edit added, none for a
 *   deletion) and whether it is the note's first message. MESSAGE_DELETE
 *   fires just before a reply is deleted.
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
