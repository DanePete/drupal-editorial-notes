<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\editorial_notes\Drush\Commands\EditorialNotesCommands;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush aliases, through Drush itself.
 *
 * Aliases follow the <abbreviation>-<verb> form of the maintainer's other
 * modules (bc-holidays, wba-verify). "edn" rather than "en", which would read
 * like core's "drush en".
 */
#[CoversClass(EditorialNotesCommands::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class DrushAliasesTest extends BrowserTestBase {

  use DrushTestTrait;
  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The aliases run the commands; the old two-letter ones are gone.
   */
  public function testAliases(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $editor = $this->drupalCreateUser(['access content', 'edit any article content', 'access editorial notes']);
    $node = $this->createArticle();
    $open = $this->startNote($node, 'brown fox', $editor);
    $old = $this->startNote($node, 'lazy dog', $editor);
    $this->container->get('editorial_notes.manager')->setResolved($old, TRUE, $editor);
    $old->setChangedTime(time() - 200 * 86400)->save();

    $this->drush('edn-list', [], ['format' => 'json', 'status' => 'all']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertIsArray($rows);
    $this->assertSame([(int) $open->id(), (int) $old->id()], array_map('intval', array_keys($rows)));

    $this->drush('edn-purge-resolved', [], ['older-than' => '180', 'yes' => NULL]);
    $this->assertStringContainsString('Deleted 1 resolved notes.', $this->getErrorOutput() . $this->getOutput());
    $this->drush('edn-list', [], ['format' => 'json', 'status' => 'all']);
    $this->assertSame([(int) $open->id()], array_map('intval', array_keys(json_decode($this->getOutput(), TRUE))));

    // The aliases this module shipped with before 1.0 no longer resolve.
    foreach (['enl', 'enp'] as $alias) {
      $this->drush($alias, [], [], NULL, NULL, 1);
      $this->assertStringContainsString("Command \"$alias\" is not defined.", $this->getErrorOutput());
    }
  }

}
