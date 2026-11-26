<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

/**
 * Finds which mentioned people a message still names.
 *
 * The composer inserts "@Display Name" when someone is picked from the
 * suggestions and sends that person's user ID along. The ID is the source of
 * truth, but a mention that was deleted from the text afterwards must not
 * send mail, so an ID only counts when "@" plus the person's display name is
 * still in the message, as a whole name: "@Sam" does not count for "Sam Lee"
 * unless the message says "@Sam Lee", and "@Sam Lee" does not count for
 * "Sam" when a longer name is the one picked.
 */
final class MentionParser {

  /**
   * Returns the IDs whose "@name" appears in the body.
   *
   * @param string $body
   *   The message text.
   * @param array<int, string> $names
   *   Display names keyed by user ID.
   *
   * @return int[]
   *   The user IDs that are named, in the order given.
   */
  public static function present(string $body, array $names): array {
    $names = array_filter(array_map('trim', $names), static fn (string $name): bool => $name !== '');
    // Longer names claim their text first, so the "@Sam" inside "@Sam Lee"
    // is already taken by Sam Lee when Sam's turn comes.
    $order = array_keys($names);
    usort($order, static fn (int|string $a, int|string $b): int => mb_strlen($names[$b]) <=> mb_strlen($names[$a]) ?: (int) $a <=> (int) $b);
    $claimed = [];
    $found = [];
    foreach ($order as $uid) {
      // The name must end at the end of the text, whitespace or punctuation,
      // so "@Sam" is not found inside "@Samantha".
      $pattern = '/(?<![\p{L}\p{N}_])@' . preg_quote($names[$uid], '/') . '(?![\p{L}\p{N}_])/u';
      if (!preg_match_all($pattern, $body, $matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }
      foreach ($matches[0] as [$text, $offset]) {
        $end = $offset + strlen($text);
        foreach ($claimed as [$claimed_start, $claimed_end]) {
          if ($offset >= $claimed_start && $end <= $claimed_end) {
            continue 2;
          }
        }
        $claimed[] = [$offset, $end];
        $found[(int) $uid] = TRUE;
        break;
      }
    }
    // Report in the order the IDs were given.
    return array_values(array_filter(array_map('intval', array_keys($names)), static fn (int $uid): bool => isset($found[$uid])));
  }

}
