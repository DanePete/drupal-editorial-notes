<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Plugin\views\field\HostEntity;
use Drupal\editorial_notes\Plugin\views\field\HostFieldLabel;
use Drupal\editorial_notes\Plugin\views\field\ReplyCount;
use Drupal\editorial_notes\Views\NoteThreadViewsData;
use Drupal\editorial_notes_test\Hook\TestHooks;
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
  protected static $modules = ['views', 'editorial_notes_test'];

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

    // Content the viewer can see but not edit is listed, without a link
    // into it; content they cannot see at all is not listed.
    $this->actAs($this->createUser(['view editorial notes overview', 'access content'], 'outsider'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('Acme &lt;launch&gt;', $output);
    $this->assertStringNotContainsString('/node/' . $node->id() . '/edit', $output);
    $this->actAs($this->createUser(['view editorial notes overview'], 'stranger'));
    $output = $this->renderOverview();
    $this->assertStringNotContainsString('Acme &lt;launch&gt;', $output);
    $this->assertStringNotContainsString('quick', $output);

    // Notes whose content is gone say so, to administrators.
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
    $this->assertStringNotContainsString('orphaned words', $output, 'Only administrators see orphans.');
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'second_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('orphaned words', $output);
    $this->assertStringContainsString('Deleted content', $output);
  }

  /**
   * The overview shows nothing of notes the viewer may not see.
   */
  public function testOverviewRespectsAccess(): void {
    $this->addTextField();
    $node = $this->createArticle('<p>The quick brown fox.</p>', [
      'title' => 'Acme filing',
      'field_legal' => ['value' => '<p>Settlement is 4.2 million.</p>', 'format' => 'notes_html'],
    ]);
    $this->startNote($node, 'quick', $this->editor);
    $this->startNoteOn($node, 'field_legal', 'Settlement is 4.2 million', $this->editor);
    $draft = $this->createArticle('<p>Unannounced merger text.</p>', ['title' => 'Northwind merger', 'status' => 0]);
    $this->startNote($draft, 'Unannounced merger', $this->editor);
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $overseer->id()]]]);
    $this->actAs($overseer);

    $output = $this->renderOverview();
    $this->assertStringContainsString('quick', $output);
    $this->assertStringNotContainsString('Settlement', $output, 'A note on a field the viewer cannot see is left out.');
    $this->assertStringNotContainsString('Legal review', $output);
    $this->assertStringNotContainsString('Unannounced', $output, 'A note on content the viewer cannot see is left out.');
    $this->assertStringNotContainsString('Northwind merger', $output);
    $this->assertStringNotContainsString('name="quote"', $output, 'Searching quoted text is for administrators only.');

    // An administrator of notes sees every note, and can search them.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('Settlement', $output);
    $this->assertStringContainsString('Unannounced', $output);
    $this->assertStringContainsString('name="quote"', $output);
  }

  /**
   * The pager counts only the notes the viewer may see.
   */
  public function testPagerCountsVisibleNotesOnly(): void {
    $this->addTextField();
    $node = $this->createArticle('<p>One two three four five six.</p>', [
      'field_legal' => ['value' => '<p>Alpha beta gamma delta epsilon.</p>', 'format' => 'notes_html'],
    ]);
    foreach (['One', 'two', 'three'] as $word) {
      $this->startNote($node, $word, $this->editor);
    }
    foreach (['Alpha', 'beta', 'gamma', 'delta', 'epsilon'] as $word) {
      $this->startNoteOn($node, 'field_legal', $word, $this->editor);
    }
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $overseer->id()]]]);
    $this->actAs($overseer);

    $pages = [];
    foreach ([0, 1] as $page) {
      $view = Views::getView('editorial_notes');
      $this->assertNotNull($view);
      $view->setDisplay('page_1');
      $view->setItemsPerPage(2);
      $view->setCurrentPage($page);
      $view->execute();
      $pages[$page] = count($view->result);
      $this->assertSame(3, (int) $view->total_rows, 'The total counts visible notes only.');
      $view->destroy();
    }
    $this->assertSame([0 => 2, 1 => 1], $pages, 'A full first page and the rest on the second: no gap where hidden notes were.');

    // An administrator of notes counts all eight.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $view->setDisplay('page_1');
    $view->setItemsPerPage(2);
    $view->execute();
    $this->assertSame(8, (int) $view->total_rows);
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
