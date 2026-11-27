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
 * Tests the Drush commands through Drush itself.
 */
#[CoversClass(EditorialNotesCommands::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class DrushCommandsTest extends BrowserTestBase {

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
   * Lists notes as JSON and purges old resolved ones.
   */
  public function testCommands(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $editor = $this->drupalCreateUser(['access content', 'edit any article content', 'access editorial notes']);
    $node = $this->createArticle();
    $open = $this->startNote($node, 'brown fox', $editor);
    $old = $this->startNote($node, 'lazy dog', $editor);
    $this->container->get('editorial_notes.manager')->setResolved($old, TRUE, $editor);
    $old->setChangedTime(time() - 200 * 86400)->save();

    $this->drush('editorial-notes:list', [], ['format' => 'json', 'status' => 'all']);
    $rows = json_decode($this->getOutput(), TRUE);
    $this->assertIsArray($rows);
    $this->assertSame(['open', 'resolved'], array_values(array_map(fn (array $row): string => $row['status'], $rows)));
    $this->assertSame('node/' . $node->id(), $rows[(int) $open->id()]['content']);

    $this->drush('editorial-notes:purge-resolved', [], ['older-than' => '180', 'yes' => NULL]);
    $this->assertStringContainsString('Deleted 1 resolved notes.', $this->getErrorOutput() . $this->getOutput());
    $this->drush('editorial-notes:list', [], ['format' => 'json', 'status' => 'all']);
    $this->assertSame([(int) $open->id()], array_map('intval', array_keys(json_decode($this->getOutput(), TRUE))));

    $this->drush('editorial-notes:list', [], ['status' => 'closed'], NULL, NULL, 1);
    $this->assertStringContainsString('--status must be open, resolved or all.', $this->getErrorOutput());
  }

  /**
   * The publishing gate holds for a save from Drush.
   */
  public function testGateHoldsInDrush(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $editor = $this->drupalCreateUser(['access content', 'edit any article content', 'access editorial notes']);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0]);
    $thread = $this->startNote($node, 'brown fox', $editor);
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $publish = '\Drupal::entityTypeManager()->getStorage("node")->load(' . $node->id() . ')->setPublished()->save();';

    $this->drush('php:eval', [$publish], [], NULL, NULL, 1);
    // Drush wraps long messages; compare the words.
    $output = (string) preg_replace('/\s+/', ' ', $this->getErrorOutput() . $this->getOutput());
    $this->assertStringContainsString('Not publishing node ' . $node->id() . ' (en): This content has open notes (1) that you cannot see.', $output);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertFalse($storage->load((int) $node->id())?->isPublished());

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $editor);
    $this->drush('php:eval', [$publish]);
    $storage->resetCache();
    $this->assertTrue($storage->load((int) $node->id())?->isPublished());
  }

}
