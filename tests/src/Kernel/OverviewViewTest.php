<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Plugin\views\field\HostEntity;
use Drupal\editorial_notes\Plugin\views\field\HostFieldLabel;
use Drupal\editorial_notes\Plugin\views\field\ReplyCount;
use Drupal\editorial_notes\Views\NoteThreadViewsData;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the notes overview view and its fields.
 */
#[CoversClass(NoteThreadViewsData::class)]
#[CoversClass(HostEntity::class)]
#[CoversClass(HostFieldLabel::class)]
#[CoversClass(ReplyCount::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OverviewViewTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['views'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views']);
    // Optional config installs once Views is there.
    $this->container->get('config.installer')->installOptionalConfig();
  }

  /**
   * The view lists open notes with their content, field and replies.
   */
  public function testOverview(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['title' => 'Acme <launch>']);
    $first = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->addReply($first, 'One', [], $this->reviewer);
    $this->manager()->addReply($first, 'Two', [], $this->editor);
    $resolved = $this->startNote($node, 'brown fox', $this->reviewer);
    $this->manager()->setResolved($resolved, TRUE, $this->reviewer);
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->actAs($overseer);

    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $this->assertTrue($view->access('page_1', $overseer));
    $this->assertFalse($view->access('page_1', $this->editor), 'The overview needs its own permission.');

    $output = $this->renderOverview();
    $this->assertStringContainsString('quick', $output);
    $this->assertStringNotContainsString('brown fox', $output, 'Resolved notes are filtered out by default.');
    $this->assertStringContainsString('/node/' . $node->id() . '/edit#editorial-note-' . $first->uuid(), $output);
    $this->assertStringContainsString('Acme &lt;launch&gt;', $output, 'Titles are escaped.');
    $this->assertMatchesRegularExpression('/views-field-host-field"[^>]*>\s*Body\s*</', $output, 'The field label shows, not its machine name.');
    $this->assertMatchesRegularExpression('/views-field-reply-count[^>]*>\s*2\s*</', $output);
    $this->assertStringContainsString('acme_editor', $output);
    $this->assertStringNotContainsString('/admin/content/editorial-notes/' . $first->id() . '/delete', $output, 'Seeing every note is not deleting them.');

    // Administrators get a Delete link.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('/admin/content/editorial-notes/' . $first->id() . '/delete', $output);

    // Content the viewer cannot edit is listed, without a link into it.
    $this->actAs($this->createUser(['view editorial notes overview'], 'outsider'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('Acme &lt;launch&gt;', $output);
    $this->assertStringNotContainsString('/node/' . $node->id() . '/edit', $output);

    // Notes whose content is gone say so.
    $node->delete();
    $orphan = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->create([
      'uid' => $this->editor->id(),
      'entity_type' => 'node',
      'entity_id' => 4242,
      'entity_langcode' => 'en',
      'field_name' => 'body',
      'quote' => 'orphaned words',
    ]);
    $orphan->save();
    $output = $this->renderOverview();
    $this->assertStringContainsString('orphaned words', $output);
    $this->assertStringContainsString('Deleted content', $output);
  }

  /**
   * Renders the overview page display as the current user.
   */
  protected function renderOverview(): string {
    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $build = $view->buildRenderable('page_1');
    $this->assertIsArray($build);
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);
    $view->destroy();
    return $output;
  }

}
