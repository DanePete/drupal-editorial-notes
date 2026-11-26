<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Turns notes into the JSON the notes panel renders.
 *
 * All strings are plain text: the panel puts them in the page with
 * textContent, never as markup. Instead of a URL per action, each note and
 * message says which actions the viewer may take ("can"), and the panel
 * builds the URLs from templates; the server checks access again on every
 * request either way.
 */
class NoteNormalizer {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ReactionStorage $reactions,
    protected ReactionCatalogue $catalogue,
    protected NoteManager $manager,
  ) {}

  /**
   * Normalizes notes with their messages.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface[] $threads
   *   The notes.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is looking, for the "can" flags and "mine" reactions.
   *
   * @return list<array<string, mixed>>
   *   The notes in the order given.
   */
  public function normalizeThreads(array $threads, AccountInterface $account): array {
    if (!$threads) {
      return [];
    }
    $messages = $this->manager->loadMessages(array_map('intval', array_keys($threads)));
    $message_ids = [];
    $uids = [];
    foreach ($threads as $thread) {
      $uids[] = (int) $thread->getOwnerId();
      $uids[] = (int) $thread->get('resolved_by')->target_id;
    }
    foreach ($messages as $list) {
      foreach ($list as $message) {
        $message_ids[] = (int) $message->id();
        $uids[] = (int) $message->getOwnerId();
        array_push($uids, ...$message->getMentionedUserIds());
      }
    }
    $reactions = $this->reactions->loadForMessages($message_ids);
    foreach ($reactions as $by_key) {
      foreach ($by_key as $reaction_uids) {
        array_push($uids, ...$reaction_uids);
      }
    }
    $users = $this->loadUsers($uids);

    $result = [];
    foreach ($threads as $id => $thread) {
      $result[] = $this->normalizeThread($thread, $messages[$id] ?? [], $reactions, $users, $account);
    }
    return $result;
  }

  /**
   * Normalizes one note.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\editorial_notes\NoteMessageInterface[] $messages
   *   Its messages, oldest first.
   * @param array<int, array<string, int[]>> $reactions
   *   Reactions from ReactionStorage::loadForMessages().
   * @param array<int, array{uid: int, name: string}> $users
   *   Users keyed by ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is looking.
   *
   * @return array<string, mixed>
   *   The note.
   */
  protected function normalizeThread(NoteThreadInterface $thread, array $messages, array $reactions, array $users, AccountInterface $account): array {
    $can_update = $thread->access('update', $account);
    $normalized_messages = [];
    $first = TRUE;
    foreach ($messages as $message) {
      $normalized_messages[] = $this->normalizeMessage($message, $reactions[(int) $message->id()] ?? [], $users, $account, $can_update, $first ? $thread->access('delete', $account) : NULL);
      $first = FALSE;
    }
    $resolved_by = (int) $thread->get('resolved_by')->target_id;
    $resolved_time = $thread->getResolvedTime();
    return [
      'id' => (int) $thread->id(),
      'uuid' => (string) $thread->uuid(),
      'field' => $thread->getFieldName(),
      'delta' => $thread->getDelta(),
      'langcode' => $thread->getHostLangcode(),
      'anchor' => $thread->getAnchor()->toArray(),
      'detached' => $thread->isDetached(),
      'resolved' => $thread->isResolved(),
      'resolvedBy' => $resolved_by ? $this->user($users, $resolved_by) : NULL,
      'resolvedTime' => $resolved_time ? date('c', $resolved_time) : NULL,
      'author' => $this->user($users, (int) $thread->getOwnerId()),
      'created' => date('c', (int) $thread->get('created')->value),
      'changed' => date('c', $thread->getChangedTime()),
      'messages' => $normalized_messages,
      'can' => [
        'reply' => $can_update,
        'resolve' => $can_update,
        'move' => $can_update,
        'delete' => $thread->access('delete', $account),
      ],
    ];
  }

  /**
   * Normalizes one message.
   *
   * @param \Drupal\editorial_notes\NoteMessageInterface $message
   *   The message.
   * @param array<string, int[]> $reactions
   *   User IDs keyed by reaction key.
   * @param array<int, array{uid: int, name: string}> $users
   *   Users keyed by ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is looking.
   * @param bool $can_react
   *   Whether the viewer can react, which follows the note.
   * @param bool|null $delete_thread
   *   For a note's first message, whether the viewer may delete the note
   *   (deleting the first message deletes the note); NULL for replies.
   *
   * @return array<string, mixed>
   *   The message.
   */
  protected function normalizeMessage(NoteMessageInterface $message, array $reactions, array $users, AccountInterface $account, bool $can_react, ?bool $delete_thread): array {
    $enabled = $this->catalogue->enabled();
    $normalized_reactions = [];
    foreach ($enabled as $key => $reaction) {
      $reaction_uids = $reactions[$key] ?? [];
      if (!$reaction_uids) {
        continue;
      }
      $normalized_reactions[] = [
        'key' => $key,
        'count' => count($reaction_uids),
        'mine' => in_array((int) $account->id(), $reaction_uids, TRUE),
        'names' => array_map(fn (int $uid): string => $this->user($users, $uid)['name'], array_slice($reaction_uids, 0, 10)),
      ];
    }
    return [
      'id' => (int) $message->id(),
      'uuid' => (string) $message->uuid(),
      'author' => $this->user($users, (int) $message->getOwnerId()),
      'body' => $message->getBody(),
      'mentions' => array_map(fn (int $uid): array => $this->user($users, $uid), $message->getMentionedUserIds()),
      'created' => date('c', (int) $message->get('created')->value),
      'edited' => $message->isEdited(),
      'reactions' => $normalized_reactions,
      'first' => $delete_thread !== NULL,
      'can' => [
        'edit' => $message->access('update', $account),
        'delete' => $delete_thread ?? $message->access('delete', $account),
        'react' => $can_react && $enabled !== [],
      ],
    ];
  }

  /**
   * Loads display names for a set of users.
   *
   * @param int[] $uids
   *   User IDs; zeros and repeats are fine.
   *
   * @return array<int, array{uid: int, name: string}>
   *   Users keyed by ID.
   */
  protected function loadUsers(array $uids): array {
    $uids = array_values(array_filter(array_unique($uids)));
    $users = [];
    foreach (array_chunk($uids, 200) as $chunk) {
      foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($chunk) as $user) {
        $users[(int) $user->id()] = ['uid' => (int) $user->id(), 'name' => (string) $user->getDisplayName()];
      }
    }
    return $users;
  }

  /**
   * Returns a user from the loaded set, or a stand-in for a deleted account.
   *
   * @param array<int, array{uid: int, name: string}> $users
   *   Users keyed by ID.
   * @param int $uid
   *   The user ID.
   *
   * @return array{uid: int, name: string}
   *   The user.
   */
  protected function user(array $users, int $uid): array {
    return $users[$uid] ?? ['uid' => 0, 'name' => (string) $this->t('Former user')];
  }

}
