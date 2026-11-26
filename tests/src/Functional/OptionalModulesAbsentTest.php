<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a site with neither Views nor Content Moderation, in Stark.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OptionalModulesAbsentTest extends BrowserTestBase {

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
   * The panel, the gate and the delete form work without the extras.
   */
  public function testWithoutOptionalModules(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('views'));
    $this->assertFalse($this->container->get('module_handler')->moduleExists('content_moderation'));
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $editor = $this->drupalCreateUser([
      'access content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
      'administer nodes',
    ], 'acme_editor');
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0]);
    $thread = $this->startNote($node, 'brown fox', $editor);

    // In Stark the "advanced" group is vertical tabs; the panel stays out.
    $this->drupalLogin($editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertSession()->elementExists('css', 'aside[data-editorial-notes-panel]');
    $this->assertSession()->elementNotExists('css', '[data-vertical-tabs-panes] [data-editorial-notes-panel], .vertical-tabs [data-editorial-notes-panel]');

    // Without a workflow, ticking Published is what the gate stops.
    $this->submitForm(['status[value]' => TRUE], 'Save');
    $this->assertSession()->pageTextContains('This content has open notes (1). Resolve them before publishing.');

    // The delete form falls back to the content's edit form without Views.
    $this->drupalLogin($this->drupalCreateUser([
      'administer editorial notes',
      'access content',
      'edit any article content',
    ]));
    $this->drupalGet('admin/content/editorial-notes/' . $thread->id() . '/delete');
    $this->assertSession()->linkByHrefExists('/node/' . $node->id() . '/edit');
    $this->submitForm([], 'Delete');
    $this->assertSession()->addressEquals('node/' . $node->id() . '/edit');
    $this->assertSession()->pageTextContains('The note has been deleted.');
  }

}
