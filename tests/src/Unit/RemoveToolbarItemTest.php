<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Unit;

use Drupal\editorial_notes\Hook\EditorialNotesHooks;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests taking the Add note button off a toolbar on uninstall.
 */
#[CoversClass(EditorialNotesHooks::class)]
#[Group('editorial_notes')]
class RemoveToolbarItemTest extends UnitTestCase {

  /**
   * Removes the item and tidies the separators around it.
   *
   * @param string[] $items
   *   The toolbar.
   * @param string[] $expected
   *   The toolbar afterwards.
   */
  #[DataProvider('providerToolbars')]
  public function testRemove(array $items, array $expected): void {
    $this->assertSame($expected, EditorialNotesHooks::removeToolbarItem($items, 'editorialNote'));
  }

  /**
   * Toolbars before and after.
   *
   * @return array<string, array{string[], string[]}>
   *   Items and expected items.
   */
  public static function providerToolbars(): array {
    return [
      'middle' => [['bold', 'editorialNote', 'italic'], ['bold', 'italic']],
      'between separators' => [['bold', '|', 'editorialNote', '|', 'italic'], ['bold', '|', 'italic']],
      'at the end after a separator' => [['bold', '|', 'editorialNote'], ['bold']],
      'at the start before a separator' => [['editorialNote', '|', 'bold'], ['bold']],
      'before a line break' => [['bold', '|', 'editorialNote', '-', 'italic'], ['bold', '-', 'italic']],
      'alone' => [['editorialNote'], []],
      'absent' => [['bold', '|', 'italic'], ['bold', '|', 'italic']],
    ];
  }

}
