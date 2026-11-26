<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures the panel with many notes on a long article.
 *
 * The budgets are generous so slow CI machines pass; the measured figures are
 * recorded in the build report.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PerformanceTest extends EditorialNotesJavascriptTestBase {

  /**
   * The figures measured in the last run.
   *
   * @var array<string, int|float>
   */
  protected array $metrics = [];

  /**
   * Loads, anchors and saves 200 notes on a 20,000-word article in budget.
   */
  public function testManyNotes(): void {
    $paragraphs = [];
    for ($p = 0; $p < 400; $p++) {
      $words = [];
      for ($w = 0; $w < 50; $w++) {
        $words[] = "w{$p}x{$w}";
      }
      $paragraphs[] = '<p>' . implode(' ', $words) . '.</p>';
    }
    $node = $this->createArticle(implode('', $paragraphs));
    $threads = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $messages = $this->container->get('entity_type.manager')->getStorage('editorial_note_message');
    for ($i = 0; $i < 200; $i++) {
      $p = $i * 2;
      $exact = "w{$p}x10 w{$p}x11 w{$p}x12";
      $thread = $threads->create([
        'uid' => $this->editor->id(),
        'entity_type' => 'node',
        'entity_id' => $node->id(),
        'entity_langcode' => 'en',
        'field_name' => 'body',
        'quote' => $exact,
        'prefix' => "w{$p}x9 ",
        'suffix' => " w{$p}x13",
      ]);
      $thread->save();
      for ($m = 0; $m < 3; $m++) {
        $messages->create([
          'thread' => $thread->id(),
          'uid' => $m % 2 ? $this->reviewer->id() : $this->editor->id(),
          'body' => "Message $m on note $i.",
        ])->save();
      }
    }

    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor', static::WAIT));
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.querySelectorAll('.editorial-notes__list .editorial-note').length === 200"), 'All 200 notes are listed.');
    $this->assertTrue($this->getSession()->wait(static::WAIT, "new Set([...document.querySelectorAll('.ck-editor__editable [data-editorial-note]')].map((s) => s.dataset.editorialNote)).size === 200"), 'All 200 notes are highlighted.');

    $metrics = $this->withEditor(<<<JS
  const notes = editor.plugins.get('EditorialNotesEditing');
  const controller = notes.controller;
  const entry = performance.getEntriesByType('resource').find((e) => e.name.includes('/threads'));
  const threads = [...controller.threads.values()];
  // Anchoring from scratch: drop the markers, then place all 200 again.
  threads.forEach((t) => notes.removeThread(t.uuid));
  let start = performance.now();
  const missing = notes.anchorThreads(threads);
  const anchor = performance.now() - start;
  start = performance.now();
  const report = notes.collectAnchors();
  const collect = performance.now() - start;
  start = performance.now();
  controller.render();
  const render = performance.now() - start;
  return {
    request: entry ? entry.duration : -1,
    transfer: entry ? entry.encodedBodySize : -1,
    anchor,
    collect,
    render,
    missing: missing.length,
    reported: Object.keys(report).length,
    textLength: notes._index().text.length,
  };
JS);
    $this->assertSame(0, $metrics['missing']);
    $this->assertSame(200, $metrics['reported']);
    $this->assertGreaterThan(100000, $metrics['textLength']);
    $this->assertLessThan(5000, $metrics['request'], 'Loading 200 notes takes under 5 s.');
    $this->assertLessThan(2000, $metrics['anchor'], 'Anchoring 200 notes takes under 2 s.');
    $this->assertLessThan(1000, $metrics['collect'], 'Reporting 200 anchors takes under 1 s.');
    $this->assertLessThan(2000, $metrics['render'], 'Rendering 200 notes takes under 2 s.');
    // Kept for the build report; see tearDown().
    $this->metrics = $metrics;

    // Saving sends the 200 anchors with the form.
    $this->saveForm();
  }

  /**
   * {@inheritdoc}
   *
   * Set EDITORIAL_NOTES_METRICS_FILE to a writable path to keep the figures.
   */
  protected function tearDown(): void {
    if ($this->metrics && getenv('EDITORIAL_NOTES_METRICS_FILE')) {
      file_put_contents((string) getenv('EDITORIAL_NOTES_METRICS_FILE'), json_encode($this->metrics));
    }
    parent::tearDown();
  }

}
