<?php

declare(strict_types=1);

// cspell:ignore zoëy
namespace Drupal\Tests\editorial_notes\Unit;

use Drupal\editorial_notes\MentionParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which picked mentions a message still names.
 */
#[CoversClass(MentionParser::class)]
#[Group('editorial_notes')]
class MentionParserTest extends UnitTestCase {

  /**
   * Finds the names that are really in the text.
   *
   * @param string $body
   *   The message.
   * @param array<int, string> $names
   *   Display names keyed by user ID.
   * @param int[] $expected
   *   The IDs expected.
   */
  #[DataProvider('providerPresent')]
  public function testPresent(string $body, array $names, array $expected): void {
    $this->assertSame($expected, MentionParser::present($body, $names));
  }

  /**
   * Messages and the mentions they hold.
   *
   * @return array<string, array{string, array<int, string>, int[]}>
   *   Body, names and expected IDs.
   */
  public static function providerPresent(): array {
    return [
      'plain' => ['Thanks @Alex', [3 => 'Alex'], [3]],
      'punctuation after' => ['@Alex, can you check?', [3 => 'Alex'], [3]],
      'at the start of a line' => ["Done.\n@Alex please review", [3 => 'Alex'], [3]],
      'name with a space' => ['Over to @Sam Lee.', [4 => 'Sam Lee'], [4]],
      'deleted from the text' => ['Over to you', [4 => 'Sam Lee'], []],
      'prefix of a longer word' => ['@Samantha knows', [5 => 'Sam'], []],
      'longer name claims its text' => ['@Sam Lee knows', [5 => 'Sam', 4 => 'Sam Lee'], [4]],
      'both named separately' => ['@Sam and @Sam Lee', [5 => 'Sam', 4 => 'Sam Lee'], [5, 4]],
      'inside an email address' => ['Write to sam@example.test', [6 => 'example.test'], []],
      'regex characters' => ['cc @A.B (QA)', [7 => 'A.B (QA)'], [7]],
      'regex characters do not match loosely' => ['cc @AxB (QA)', [7 => 'A.B (QA)'], []],
      'unicode letters' => ['@Zoë and @李雷 agree', [8 => 'Zoë', 9 => '李雷'], [8, 9]],
      'unicode word boundary' => ['@Zoëy', [8 => 'Zoë'], []],
      'without the at sign' => ['Alex said so', [3 => 'Alex'], []],
      'empty names are skipped' => ['@ hello', [10 => '', 11 => '  '], []],
      'order follows the input' => ['@Bea then @Ann', [1 => 'Ann', 2 => 'Bea'], [1, 2]],
      'surrounding spaces in a name' => ['Hi @Ann', [1 => ' Ann '], [1]],
    ];
  }

}
