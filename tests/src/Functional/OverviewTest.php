<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\editorial_notes\Form\NoteThreadDeleteForm;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the notes overview, the delete form, and the help page.
 */
#[CoversClass(NoteThreadDeleteForm::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OverviewTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'views', 'help', 'block', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The overview needs its permission; administrators can delete from it.
   */
  public function testOverviewAndDelete(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $editor = $this->drupalCreateUser([
      'access content',
      'edit any article content',
      'access editorial notes',
      'access content overview',
    ], 'acme_editor');
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $editor, 'Check the color');
    $colleague = $this->drupalCreateUser(['access content', 'edit any article content', 'access editorial notes'], 'northwind_reviewer');
    // A reply by someone else means the author may no longer delete the note.
    $this->container->get('editorial_notes.manager')->addReply($thread, 'Will do', [], $colleague);

    $this->drupalLogin($editor);
    $this->drupalGet('admin/content/editorial-notes');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('admin/content/editorial-notes/' . $thread->id() . '/delete');
    $this->assertSession()->statusCodeEquals(403);

    $admin = $this->drupalCreateUser([
      'access content',
      'access content overview',
      'edit any article content',
      'view editorial notes overview',
      'administer editorial notes',
    ], 'notes_admin');
    // Stark places no blocks; the tabs need the local tasks block.
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalLogin($admin);
    $this->drupalGet('admin/content');
    $this->assertSession()->linkExists('Notes');
    $this->clickLink('Notes');
    $this->assertSession()->addressEquals('admin/content/editorial-notes');
    $this->assertSession()->pageTextContains('brown fox');
    $this->assertSession()->linkByHrefExists('/node/' . $node->id() . '/edit#editorial-note-' . $thread->uuid());

    // Filtering for resolved notes finds none.
    $this->drupalGet('admin/content/editorial-notes', ['query' => ['status' => '2']]);
    $this->assertSession()->pageTextContains('No notes match.');

    $this->drupalGet('admin/content/editorial-notes');
    $this->clickLink('Delete');
    $this->assertSession()->pageTextContains('Delete the note on "brown fox"?');
    $this->assertSession()->pageTextContains('The note and its 1 reply will be deleted. This cannot be undone.');
    $this->assertSession()->linkByHrefExists('/admin/content/editorial-notes');
    $this->submitForm([], 'Delete');
    $this->assertSession()->pageTextContains('The note has been deleted.');
    $this->assertSession()->addressEquals('admin/content/editorial-notes');
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id()));
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('editorial_note_message')->loadByProperties(['thread' => $thread->id()]));
  }

  /**
   * The help page explains how to turn notes on.
   */
  public function testHelp(): void {
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('admin/help/editorial_notes');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Editorial Notes lets editors attach comment threads');
    $this->assertSession()->linkExists('Text formats and editors');
  }

}
