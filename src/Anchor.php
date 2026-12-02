<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\Exception\NoteValidationException;

/**
 * Where a note is attached in the text, as a text quote and position.
 *
 * The anchor lives outside the HTML on purpose. CKEditor 5 tracks it as a
 * model marker while the editor is open, so it follows the text as people type
 * around it; when the content is saved, the editor reports each marker as an
 * anchor and only this record is stored. The field's HTML never carries a
 * trace of the note, so nothing has to be stripped on output and uninstalling
 * the module leaves the content untouched.
 *
 * The shape follows the W3C Web Annotation TextQuoteSelector (exact, prefix,
 * suffix) plus a TextPositionSelector (start, end). The quote can be found
 * again after the text has changed elsewhere; the prefix and suffix tell
 * repeated phrases apart; the position breaks the remaining ties. Offsets are
 * counted by the editor in its own plain-text projection of the field, so
 * they are only meaningful to the editor and are never interpreted here.
 *
 * @see https://www.w3.org/TR/annotation-model/#text-quote-selector
 */
final class Anchor {

  /**
   * The longest passage a note can be attached to, in characters.
   */
  public const MAX_QUOTE_LENGTH = 10000;

  /**
   * The most context kept on either side of the quote, in characters.
   */
  public const MAX_CONTEXT_LENGTH = 64;

  /**
   * The largest offset accepted, to keep integers well inside the column.
   */
  public const MAX_OFFSET = 100000000;

  public function __construct(
    public readonly string $exact,
    public readonly string $prefix = '',
    public readonly string $suffix = '',
    public readonly int $start = 0,
    public readonly int $end = 0,
  ) {}

  /**
   * Builds an anchor from untrusted input, such as a JSON request body.
   *
   * @param mixed $data
   *   The decoded input.
   *
   * @return self
   *   The anchor.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   *   When the input is not a usable anchor.
   */
  public static function fromArray(mixed $data): self {
    if (!is_array($data)) {
      throw new NoteValidationException(new TranslatableMarkup('The text to attach the note to is missing.'));
    }
    $exact = $data['exact'] ?? NULL;
    if (!is_string($exact) || trim($exact) === '') {
      throw new NoteValidationException(new TranslatableMarkup('Select some text to attach the note to.'));
    }
    if (mb_strlen($exact) > self::MAX_QUOTE_LENGTH) {
      throw new NoteValidationException(new TranslatableMarkup('Select a shorter passage. A note can be attached to at most @count characters.', ['@count' => self::MAX_QUOTE_LENGTH]));
    }
    $context = [];
    foreach (['prefix', 'suffix'] as $key) {
      $value = $data[$key] ?? '';
      if (!is_string($value)) {
        throw new NoteValidationException(new TranslatableMarkup('The text around the selection could not be read.'));
      }
      // Context is a hint for finding the quote again, so trimming an
      // over-long value to the end nearest the quote loses nothing important.
      $context[$key] = mb_strlen($value) > self::MAX_CONTEXT_LENGTH
        ? ($key === 'prefix' ? mb_substr($value, -self::MAX_CONTEXT_LENGTH) : mb_substr($value, 0, self::MAX_CONTEXT_LENGTH))
        : $value;
    }
    $start = $data['start'] ?? 0;
    $end = $data['end'] ?? 0;
    if (!is_int($start) || !is_int($end) || $start < 0 || $end < $start || $end > self::MAX_OFFSET) {
      throw new NoteValidationException(new TranslatableMarkup('The position of the selection could not be read.'));
    }
    return new self($exact, $context['prefix'], $context['suffix'], $start, $end);
  }

  /**
   * Returns the quote as people read it, outside the editor.
   *
   * The editor stands each inline object in the passage, such as a line
   * break typed with Shift+Enter or an inline image, for U+FFFC, which shows
   * as a box or not at all. In an email, a label or a listing each becomes a
   * space, and runs of white space one.
   */
  public function readable(): string {
    $text = trim((string) preg_replace('/[\s\x{FFFC}]+/u', ' ', $this->exact));
    // A passage of nothing but an inline object has no text to show.
    return $text === '' ? $this->exact : $text;
  }

  /**
   * Returns the anchor in the shape the editor sends and expects.
   *
   * @return array{exact: string, prefix: string, suffix: string, start: int, end: int}
   *   The anchor.
   */
  public function toArray(): array {
    return [
      'exact' => $this->exact,
      'prefix' => $this->prefix,
      'suffix' => $this->suffix,
      'start' => $this->start,
      'end' => $this->end,
    ];
  }

}
