<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests adding notes in CKEditor 5 and keeping them on their text.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class NotesEditorTest extends EditorialNotesJavascriptTestBase {

  /**
   * A note added in the editor is saved, highlighted and comes back.
   */
  public function testAddSaveReload(): void {
    $html = '<p>The quick brown fox jumps over the lazy dog.</p><p>A second paragraph.</p>';
    $node = $this->createArticle($html);
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $assert = $this->assertSession();
    $assert->pageTextContains('No open notes.');

    $this->selectText('brown fox');
    $button = $assert->waitForElementVisible('xpath', "//button[span[text()='Add note']]", static::WAIT);
    $this->assertNotNull($button);
    $this->assertFalse($button->hasClass('ck-disabled'));
    $button->click();

    $textarea = $assert->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
    $this->assertNotNull($textarea);
    $assert->elementTextContains('css', '.editorial-notes__quote-preview', '“brown fox”');
    // The passage is held with a dashed highlight while the note is written.
    $assert->elementExists('css', '.ck-editor__editable .editorial-note-highlight--pending');
    $textarea->setValue('Is it brown, or red? Check with the acme photo desk.');
    $this->getSession()->getPage()->pressButton('Post note');

    $item = $this->waitForThread('brown fox');
    $this->assertStringContainsString('Check with the acme photo desk.', $item->getText());
    $this->assertStringContainsString('acme_editor', $item->getText());
    $this->waitForHighlights(['brown fox']);
    $assert->elementNotExists('css', '.editorial-notes__new-note');
    $this->assertSame('1', $assert->elementExists('css', '.editorial-notes__filter[aria-pressed="true"] .editorial-notes__filter-count')->getText());
    // Notes never reach the data the editor saves.
    $this->assertSame($html, $this->editorData());

    $threads = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadMultiple();
    $this->assertCount(1, $threads);
    $thread = reset($threads);
    assert($thread instanceof NoteThreadInterface);
    $this->assertSame('brown fox', $thread->getAnchor()->exact);
    $this->assertSame('The quick ', $thread->getAnchor()->prefix);
    $this->assertSame(10, $thread->getAnchor()->start);

    // Saving keeps the HTML exactly as written.
    $this->saveForm();
    $assert->pageTextContains('Article Acme launch notes has been updated.');
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node_storage->resetCache();
    $saved = $node_storage->load((int) $node->id());
    $this->assertSame($html, $saved?->get('body')->value);
    $this->assertStringNotContainsString('editorial', $this->getSession()->getPage()->getContent(), 'Nothing about notes leaks into the rendered page.');

    // The note is back on its passage the next time the form opens.
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['brown fox']);
    $this->waitForThread('brown fox');
  }

  /**
   * The note follows its passage as text changes around it, through a save.
   */
  public function testAnchorFollowsEdits(): void {
    $node = $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p><p>Another brown fox.</p>');
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['brown fox']);

    // Type before the passage, and add a paragraph above it.
    $this->withEditor(<<<JS
  editor.model.change((writer) => {
    const root = editor.model.document.getRoot();
    writer.insertText('Today, ', writer.createPositionAt(root.getChild(0), 0));
    const p = writer.createElement('paragraph');
    writer.insertText('A brown fox appears here too.', p);
    writer.insert(p, root, 0);
  });
JS);
    $this->waitForHighlights(['brown fox']);
    // The highlight stayed on the first paragraph's fox, not the new one.
    $this->assertSame('Today, The quick brown fox', (string) $this->getSession()->evaluateScript("(function(){const s=document.querySelector('.ck-editor__editable [data-editorial-note]');const p=s.closest('p');return p.textContent.slice(0, p.textContent.indexOf(s.textContent)+s.textContent.length);})()"));

    $this->saveForm();
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    // 30 characters and a block break were added before it.
    $this->assertSame(10 + 30 + 7, $saved->getAnchor()->start);
    // The context reaches back into the paragraph above.
    $this->assertStringEndsWith("too.\nToday, The quick ", $saved->getAnchor()->prefix);
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node_storage->resetCache();
    $this->assertSame((int) $node_storage->load((int) $node->id())?->getRevisionId(), $saved->getHostRevisionId());

    // On the next visit the stored anchor finds the same fox among three.
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['brown fox']);
    $this->assertSame('Today, The quick brown fox', (string) $this->getSession()->evaluateScript("(function(){const s=document.querySelector('.ck-editor__editable [data-editorial-note]');const p=s.closest('p');return p.textContent.slice(0, p.textContent.indexOf(s.textContent)+s.textContent.length);})()"));
  }

  /**
   * Removing the passage detaches the note; it can be attached elsewhere.
   */
  public function testDetachAndReattach(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['brown fox']);

    $this->selectText('quick brown fox jumps');
    $this->withEditor("editor.execute('delete');");
    $this->waitForHighlights([]);
    $item = $this->waitForThread('brown fox');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.editorial-note.is-detached', static::WAIT));
    $this->assertStringContainsString('The text this note was on has been changed or removed.', $item->getText());

    // Undo brings the text, and the note's place in it, back.
    $this->withEditor("editor.execute('undo');");
    $this->waitForHighlights(['brown fox']);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-note.is-detached', static::WAIT);

    // Saving with the text gone records the note as detached.
    $this->selectText('brown fox');
    $this->withEditor("editor.execute('delete');");
    $this->waitForHighlights([]);
    $this->saveForm();
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertTrue($saved->isDetached());
    $this->assertSame('brown fox', $saved->getAnchor()->exact, 'The last known anchor is kept.');

    // The panel offers to attach the note to new text.
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForThread('brown fox');
    $this->selectText('lazy dog');
    $this->getSession()->getPage()->pressButton('Attach to selected text');
    $this->waitForHighlights(['lazy dog']);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-note.is-detached', static::WAIT);
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertSame('lazy dog', $saved->getAnchor()->exact);
    $this->assertFalse($saved->isDetached());
  }

  /**
   * A note keeps its place when its editor is replaced before saving.
   *
   * Choosing another text format replaces the field's editor. The new editor
   * has to find the passage as it is now, with this visit's edits inside it,
   * not as the last save left it.
   */
  public function testAnchorSurvivesEditorSwitch(): void {
    $this->createNotesFormat('notes_basic', FALSE);
    $node = $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p>');
    $thread = $this->startNote($node, 'quick brown fox', $this->editor);
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['quick brown fox']);

    // Type inside the passage: "The quick " is ten characters.
    $this->withEditor(<<<JS
  editor.model.change((writer) => {
    writer.insertText('very ', writer.createPositionAt(editor.model.document.getRoot().getChild(0), 10));
  });
  editor.editorialNotesTestOld = true;
JS);
    $this->waitForHighlights(['quick very brown fox']);

    $this->getSession()->getPage()->selectFieldOption('body[0][format]', 'notes_basic');
    $continue = $this->assertSession()->waitForElementVisible('xpath', "//div[contains(@class, 'ui-dialog-buttonset')]//button[normalize-space()='Continue']", static::WAIT);
    $this->assertNotNull($continue);
    $continue->click();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "Drupal.CKEditor5Instances.size === 1 && ![...Drupal.CKEditor5Instances.values()][0].editorialNotesTestOld && [...Drupal.CKEditor5Instances.values()][0].state === 'ready'"), 'The new editor is ready.');
    $this->waitForHighlights(['quick very brown fox']);

    $this->saveForm();
    $saved = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertFalse($saved->isDetached());
    $this->assertSame('quick very brown fox', $saved->getAnchor()->exact);
  }

  /**
   * Switching to source editing and back keeps every note on its text.
   */
  public function testSourceEditing(): void {
    $node = $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p>');
    $this->startNote($node, 'brown fox', $this->editor);
    $this->startNote($node, 'lazy dog', $this->editor);
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['brown fox', 'lazy dog']);

    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Source']]")?->click();
    $source = $this->assertSession()->waitForElementVisible('css', '.ck-source-editing-area textarea', static::WAIT);
    $this->assertNotNull($source);
    $value = $source->getValue();
    $this->assertIsString($value);
    $this->assertStringNotContainsString('editorial', $value, 'The source has no trace of notes.');
    // The Add note button is off while the source is shown.
    $this->assertTrue($this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->hasClass('ck-disabled'));
    $source->setValue('<p>Breaking: the quick brown fox jumps over the very lazy dog.</p>');
    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Source']]")?->click();
    $this->assertSession()->waitForElementVisible('css', '.ck-editor__editable', static::WAIT);
    $this->waitForHighlights(['brown fox', 'lazy dog']);
  }

  /**
   * Notes on reordered items of a multiple-value field stay on their text.
   *
   * A note whose text is now in another item of its field is placed in that
   * item's editor. It must stay there however the editors come and go:
   * reopening another note hands every editor its notes again, and "Add
   * another item" rebuilds every editor of the field, one after another, while
   * the notes are already loaded.
   */
  public function testReorderedItemsKeepTheirNotes(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_sections',
      'entity_type' => 'node',
      'type' => 'text_long',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_sections',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Sections',
    ])->save();
    EntityFormDisplay::load('node.article.default')?->setComponent('field_sections', ['type' => 'text_textarea'])->save();
    $node = $this->createArticle('<p>The quick brown fox.</p>', [
      'field_sections' => [
        ['value' => '<p>Alpha intro. The payment terms apply.</p>', 'format' => 'notes_html'],
        ['value' => '<p>The merger clause stays.</p>', 'format' => 'notes_html'],
      ],
    ]);
    $manager = $this->container->get('editorial_notes.manager');
    // As a save after the two items swapped places leaves them: each note
    // names the other item.
    $merger = $manager->createThread($node, 'field_sections', 0, new Anchor('merger clause', 'The ', ' stays.', 4, 17), 'Check the merger clause.', [], $this->editor);
    $payment = $manager->createThread($node, 'field_sections', 1, new Anchor('payment terms', 'Alpha intro. The ', ' apply.', 17, 30), 'Check the payment terms.', [], $this->editor);
    $done = $manager->createThread($node, 'field_sections', 0, new Anchor('Alpha intro', '', '. The', 0, 11), 'Done.', [], $this->editor);
    $manager->setResolved($done, TRUE, $this->editor);

    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['payment terms', 'merger clause']);
    $this->assertSession()->elementNotExists('css', '.editorial-note.is-detached');

    // Reopen the resolved note.
    $page = $this->getSession()->getPage();
    $page->pressButton('Resolved 1');
    $this->waitForThread('Alpha intro')->find('css', '[data-action="status"]')?->click();
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__list .editorial-note', static::WAIT);
    $page->pressButton('Open 3');
    $this->waitForHighlights(['Alpha intro', 'payment terms', 'merger clause']);

    // Add an item, and save once its box is there. The form already offers
    // one empty item after the two filled ones.
    $editors = "document.querySelectorAll('.field--name-field-sections .ck-editor').length";
    $this->assertSame(3, $this->getSession()->evaluateScript($editors));
    $page->pressButton('Add another item');
    $this->assertTrue($this->getSession()->wait(static::WAIT, "$editors === 4"), 'The new item has an editor.');
    $this->saveForm();

    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $state = [];
    foreach (['merger' => $merger, 'payment' => $payment, 'done' => $done] as $key => $thread) {
      $saved = $storage->loadUnchanged((int) $thread->id());
      assert($saved instanceof NoteThreadInterface);
      $state[$key] = ['detached' => $saved->isDetached(), 'delta' => $saved->getDelta()];
    }
    $this->assertSame([
      'merger' => ['detached' => FALSE, 'delta' => 1],
      'payment' => ['detached' => FALSE, 'delta' => 0],
      'done' => ['detached' => FALSE, 'delta' => 0],
    ], $state, 'Every note is saved on the item its text is in.');
  }

}
