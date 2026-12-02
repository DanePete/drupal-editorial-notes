<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Unit;

use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Exception\NoteValidationException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading anchors from untrusted input.
 */
#[CoversClass(Anchor::class)]
#[Group('editorial_notes')]
class AnchorTest extends UnitTestCase {

  /**
   * A well-formed anchor survives the round trip unchanged.
   */
  public function testRoundTrip(): void {
    $input = [
      'exact' => 'brown fox',
      'prefix' => 'The quick ',
      'suffix' => ' jumps',
      'start' => 10,
      'end' => 19,
    ];
    $this->assertSame($input, Anchor::fromArray($input)->toArray());
  }

  /**
   * Missing context and offsets fall back to empty and zero.
   */
  public function testDefaults(): void {
    $anchor = Anchor::fromArray(['exact' => 'fox']);
    $this->assertSame(['exact' => 'fox', 'prefix' => '', 'suffix' => '', 'start' => 0, 'end' => 0], $anchor->toArray());
  }

  /**
   * The readable quote has no stand-ins for inline objects.
   */
  public function testReadable(): void {
    $this->assertSame('12 Acme Street Northwind', (new Anchor("12 Acme Street\u{FFFC}Northwind"))->readable());
    $this->assertSame('Acme logo here and there', (new Anchor("Acme logo \u{FFFC} here\nand  there"))->readable());
    // A passage of nothing but an inline image keeps what it has.
    $this->assertSame("\u{FFFC}", (new Anchor("\u{FFFC}"))->readable());
  }

  /**
   * Over-long context is trimmed to the end nearest the quote.
   */
  public function testContextIsTrimmedTowardsTheQuote(): void {
    $long = str_repeat('a', 60) . str_repeat('é', 10);
    $anchor = Anchor::fromArray([
      'exact' => 'x',
      'prefix' => $long,
      'suffix' => str_repeat('é', 10) . str_repeat('b', 60),
    ]);
    $this->assertSame(Anchor::MAX_CONTEXT_LENGTH, mb_strlen($anchor->prefix));
    $this->assertStringEndsWith(str_repeat('é', 10), $anchor->prefix);
    $this->assertSame(Anchor::MAX_CONTEXT_LENGTH, mb_strlen($anchor->suffix));
    $this->assertStringStartsWith(str_repeat('é', 10), $anchor->suffix);
  }

  /**
   * A quote at the limit is accepted, in characters rather than bytes.
   */
  public function testLongestQuoteIsAccepted(): void {
    $exact = str_repeat('ü', Anchor::MAX_QUOTE_LENGTH);
    $this->assertSame($exact, Anchor::fromArray(['exact' => $exact])->exact);
  }

  /**
   * Malformed input is refused with a message for people.
   *
   * @param mixed $input
   *   The input.
   * @param string $message
   *   The expected untranslated message.
   */
  #[DataProvider('providerInvalid')]
  public function testInvalid(mixed $input, string $message): void {
    try {
      Anchor::fromArray($input);
      $this->fail('The anchor was accepted.');
    }
    catch (NoteValidationException $e) {
      $this->assertSame($message, $e->userMessage->getUntranslatedString());
    }
  }

  /**
   * Malformed anchors.
   *
   * @return array<string, array{mixed, string}>
   *   Input and expected message.
   */
  public static function providerInvalid(): array {
    $position = 'The position of the selection could not be read.';
    return [
      'not an array' => ['brown fox', 'The text to attach the note to is missing.'],
      'null' => [NULL, 'The text to attach the note to is missing.'],
      'no exact' => [['start' => 1], 'Select some text to attach the note to.'],
      'empty exact' => [['exact' => ''], 'Select some text to attach the note to.'],
      'blank exact' => [['exact' => " \n\t"], 'Select some text to attach the note to.'],
      'exact not a string' => [['exact' => 42], 'Select some text to attach the note to.'],
      'too long' => [
        ['exact' => str_repeat('a', Anchor::MAX_QUOTE_LENGTH + 1)],
        'Select a shorter passage. A note can be attached to at most @count characters.',
      ],
      'prefix not a string' => [['exact' => 'a', 'prefix' => ['x']], 'The text around the selection could not be read.'],
      'suffix not a string' => [['exact' => 'a', 'suffix' => 7], 'The text around the selection could not be read.'],
      'negative start' => [['exact' => 'a', 'start' => -1, 'end' => 1], $position],
      'end before start' => [['exact' => 'a', 'start' => 5, 'end' => 4], $position],
      'string offsets' => [['exact' => 'a', 'start' => '1', 'end' => '2'], $position],
      'float offsets' => [['exact' => 'a', 'start' => 1.5, 'end' => 2], $position],
      'offset too large' => [['exact' => 'a', 'start' => 0, 'end' => Anchor::MAX_OFFSET + 1], $position],
    ];
  }

}
