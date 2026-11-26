<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Stores who reacted to which message, and how.
 */
class ReactionStorage {

  /**
   * The table name.
   */
  public const TABLE = 'editorial_notes_reaction';

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
  ) {}

  /**
   * Adds or removes one person's reaction to a message.
   *
   * Both directions are idempotent: adding twice or removing a reaction that
   * is not there changes nothing.
   */
  public function set(int $message_id, int $uid, string $reaction, bool $on): void {
    if ($on) {
      $this->database->merge(self::TABLE)
        ->keys([
          'message_id' => $message_id,
          'uid' => $uid,
          'reaction' => $reaction,
        ])
        ->insertFields([
          'message_id' => $message_id,
          'uid' => $uid,
          'reaction' => $reaction,
          'created' => $this->time->getRequestTime(),
        ])
        ->execute();
      return;
    }
    $this->database->delete(self::TABLE)
      ->condition('message_id', $message_id)
      ->condition('uid', $uid)
      ->condition('reaction', $reaction)
      ->execute();
  }

  /**
   * Loads the reactions on a set of messages.
   *
   * @param int[] $message_ids
   *   Message IDs.
   *
   * @return array<int, array<string, int[]>>
   *   User IDs keyed by message ID and reaction key, in the order people
   *   reacted.
   */
  public function loadForMessages(array $message_ids): array {
    $result = [];
    foreach (array_chunk(array_values(array_unique($message_ids)), 500) as $chunk) {
      $rows = $this->database->select(self::TABLE, 'r')
        ->fields('r', ['message_id', 'uid', 'reaction'])
        ->condition('message_id', $chunk, 'IN')
        ->orderBy('created')
        ->orderBy('uid')
        ->execute() ?? [];
      foreach ($rows as $row) {
        $result[(int) $row->message_id][(string) $row->reaction][] = (int) $row->uid;
      }
    }
    return $result;
  }

  /**
   * Deletes every reaction on a set of messages.
   *
   * @param int[] $message_ids
   *   Message IDs.
   */
  public function deleteForMessages(array $message_ids): void {
    foreach (array_chunk(array_values(array_unique($message_ids)), 500) as $chunk) {
      $this->database->delete(self::TABLE)
        ->condition('message_id', $chunk, 'IN')
        ->execute();
    }
  }

  /**
   * Deletes every reaction a person made.
   */
  public function deleteForUser(int $uid): void {
    $this->database->delete(self::TABLE)
      ->condition('uid', $uid)
      ->execute();
  }

}
