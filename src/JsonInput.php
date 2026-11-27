<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

/**
 * Decodes JSON sent by the notes panel, tolerating broken characters.
 *
 * Text cut by code unit in a browser can end in half of a surrogate pair, an
 * emoji or a character of an astral-plane script such as Adlam or Osage.
 * JSON.stringify() writes that half as a "\udXXX" escape, which PHP's
 * json_decode() rejects outright. The editor no longer cuts text that way,
 * but a request is untrusted input, and one broken character must cost at
 * most that character: lone surrogates and invalid UTF-8 become U+FFFD.
 */
final class JsonInput {

  /**
   * Decodes a JSON document.
   *
   * @param string $json
   *   The raw JSON.
   * @param int<1, max> $depth
   *   The deepest nesting allowed.
   *
   * @return mixed
   *   The decoded value; objects become arrays.
   *
   * @throws \JsonException
   *   When the document is not JSON at all.
   */
  public static function decode(string $json, int $depth): mixed {
    return json_decode(self::repairSurrogates($json), TRUE, $depth, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  /**
   * Replaces unpaired UTF-16 surrogate escapes with U+FFFD.
   *
   * Every escape sequence is matched in order, so an escaped backslash
   * followed by "u" is never mistaken for a "\u" escape.
   */
  public static function repairSurrogates(string $json): string {
    if (!str_contains($json, '\\')) {
      return $json;
    }
    return (string) preg_replace_callback(
      '/\\\\(?:u([dD][89abAB][0-9a-fA-F]{2})(\\\\u[dD][c-fC-F][0-9a-fA-F]{2})?|u([dD][c-fC-F][0-9a-fA-F]{2})|u[0-9a-fA-F]{4}|.)/s',
      static function (array $match): string {
        // A high surrogate with its low surrogate, or any other escape.
        if (($match[1] ?? '') === '' && ($match[3] ?? '') === '') {
          return $match[0];
        }
        if (($match[1] ?? '') !== '' && ($match[2] ?? '') !== '') {
          return $match[0];
        }
        return '\\ufffd';
      },
      $json,
    );
  }

}
