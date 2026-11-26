<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Knows who wrote in each note, for the rest of the request.
 *
 * Deciding whether an author may delete their note means knowing whether
 * anyone else wrote in it. Asking the database once per note would make the
 * notes panel's load grow with the number of notes, so the panel primes this
 * index from the messages it loads anyway, and access checks read from it.
 */
class MessageAuthorIndex {

  /**
   * Author IDs keyed by note ID.
   *
   * @var array<int, int[]>
   */
  protected array $authors = [];

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Records the authors of notes whose messages are already loaded.
   *
   * @param array<int, \Drupal\editorial_notes\NoteMessageInterface[]> $messages
   *   Messages keyed by note ID, every message of each note.
   */
  public function prime(array $messages): void {
    foreach ($messages as $thread_id => $list) {
      $this->authors[(int) $thread_id] = array_values(array_unique(array_map(
        static fn (NoteMessageInterface $message): int => (int) $message->getOwnerId(),
        $list,
      )));
    }
  }

  /**
   * Returns everyone who wrote in a note.
   *
   * @return int[]
   *   User IDs.
   */
  public function authors(int $thread_id): array {
    if (!isset($this->authors[$thread_id])) {
      $rows = $this->entityTypeManager->getStorage('editorial_note_message')->getAggregateQuery()
        ->accessCheck(FALSE)
        ->condition('thread', $thread_id)
        ->groupBy('uid')
        ->execute();
      $this->authors[$thread_id] = array_map(static fn (array $row): int => (int) $row['uid'], $rows);
    }
    return $this->authors[$thread_id];
  }

  /**
   * Forgets a note, after a message is added or removed.
   */
  public function reset(int $thread_id): void {
    unset($this->authors[$thread_id]);
  }

}
