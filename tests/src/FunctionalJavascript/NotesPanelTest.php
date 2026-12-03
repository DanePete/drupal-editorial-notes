<?php

declare(strict_types=1);

// cspell:ignore abxy xxcd yycd
namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use Drupal\editorial_notes\NoteMessageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Notes panel: keyboard use, mentions and the conversation.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class NotesPanelTest extends EditorialNotesJavascriptTestBase {

  /**
   * W3C WebDriver key values.
   */
  protected const CONTROL = "\u{E009}";
  protected const ALT = "\u{E00A}";
  protected const ENTER = "\u{E007}";
  protected const ESCAPE = "\u{E00C}";
  protected const ARROW_DOWN = "\u{E015}";

  /**
   * The whole flow works from the keyboard, with focus where it belongs.
   */
  public function testKeyboard(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();

    // Ctrl+Alt+M on selected text opens the composer, focused.
    $this->selectText('lazy dog');
    $this->pressKeys([self::CONTROL, self::ALT, 'm']);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT));
    $this->assertSame('textarea.editorial-notes__textarea', $this->activeElement());
    $this->getSession()->getPage()->find('css', '.editorial-notes__new-note textarea')?->setValue('Is the dog really lazy?');
    // Ctrl+Enter posts, and the editor gets focus back.
    $this->pressKeys([self::CONTROL, self::ENTER]);
    $item = $this->waitForThread('lazy dog');
    $this->waitForHighlights(['lazy dog']);
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && !!document.activeElement.closest('.ck-editor__editable')"));

    // With the cursor in noted text, Ctrl+Alt+M moves to the note.
    $this->placeCursorIn('lazy dog');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.editorial-note.is-active[aria-current="true"]', static::WAIT));
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.ck-editor__editable .editorial-note-highlight--active', static::WAIT));
    $this->pressKeys([self::CONTROL, self::ALT, 'm']);
    $uuid = $item->getAttribute('data-uuid');
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.dataset.uuid === '$uuid'"));

    // Escape returns to the editor, at the note's text.
    $this->pressKeys([self::ESCAPE]);
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && !!document.activeElement.closest('.ck-editor__editable')"));
    $this->assertSame('lazy dog', $this->withEditor("return editor.plugins.get('EditorialNotesEditing').noteAtSelection() ? editor.model.markers.get('editorialNote:' + editor.plugins.get('EditorialNotesEditing').noteAtSelection()).getRange().getItems().next().value.data : null;"));

    // Choosing the quote moves the cursor to the text.
    $this->placeCursorIn('quick', 0);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-note.is-active', static::WAIT);
    $this->getSession()->getPage()->find('css', '.editorial-note__quote')?->click();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && !!document.activeElement.closest('.ck-editor__editable')"));
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.editorial-note.is-active', static::WAIT));

    // Escape with nothing typed abandons a new note.
    $this->selectText('quick');
    $this->pressKeys([self::CONTROL, self::ALT, 'm']);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT));
    $this->pressKeys([self::ESCAPE]);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__new-note', static::WAIT);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-note-highlight--pending', static::WAIT);

    // The shortcut is listed in CKEditor's accessibility help.
    $this->assertStringContainsString('Add a note to the selected text', (string) $this->withEditor("return JSON.stringify([...editor.accessibility.keystrokeInfos.get('contentEditing').groups.get('common').keystrokes]);"));
  }

  /**
   * Typing @ offers people to mention; picking one emails them.
   */
  public function testMentions(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->selectText('brown fox');
    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->click();
    $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
    $this->assertNotNull($textarea);

    $textarea->setValue('Over to @north');
    $option = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__suggestions [role="option"]', static::WAIT);
    $this->assertNotNull($option);
    $this->assertSame('northwind_reviewer', $option->getText());
    $this->assertSame('true', $option->getAttribute('aria-selected'));
    $this->assertSame($option->getAttribute('id'), $textarea->getAttribute('aria-activedescendant'));
    $this->assertSame($this->assertSession()->elementExists('css', '.editorial-notes__suggestions')->getAttribute('id'), $textarea->getAttribute('aria-controls'));

    $this->pressKeys([self::ENTER]);
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__suggestions [role="option"]', static::WAIT);
    $this->assertSame('Over to @northwind_reviewer ', $textarea->getValue());
    $this->getSession()->getPage()->find('css', '.editorial-notes__new-note textarea')?->setValue('Over to @northwind_reviewer for a check.');
    $this->getSession()->getPage()->pressButton('Post note');
    $item = $this->waitForThread('brown fox');
    $this->assertNotNull($item->find('css', '.editorial-note__mention'));
    $this->assertSame('@northwind_reviewer', $this->assertSession()->elementExists('css', '.editorial-note__mention', $item)->getText());

    // Mail goes out once the response is sent, so wait for it.
    $mails = $this->waitForMails(['key' => 'mention'], 1);
    $this->assertCount(1, $mails);
    $this->assertSame($this->reviewer->getEmail(), $mails[0]['to']);

    // Nobody matching closes the list.
    $this->selectText('lazy dog');
    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->click();
    $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
    $textarea?->setValue('Ask @zzz');
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__suggestions [role="option"]', static::WAIT);
  }

  /**
   * Replies, resolving, reopening and reactions work without saving.
   */
  public function testConversation(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->reviewer, 'Is it brown?');
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $page = $this->getSession()->getPage();
    $item = $this->waitForThread('brown fox');

    // Reply.
    $reply_button = $item->find('css', '[data-action="reply"]');
    $reply_button?->click();
    $this->assertSame('true', $reply_button?->getAttribute('aria-expanded'));
    $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-note .editorial-notes__composer textarea', static::WAIT);
    $textarea?->setValue('Yes, it is brown.');
    $page->pressButton('Post reply');
    $this->assertNotNull($this->assertSession()->waitForElement('xpath', '//li[contains(@class, "editorial-note__message")][contains(., "Yes, it is brown.")]', static::WAIT));
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.dataset.action === 'reply'"), 'Focus is on the Reply button again.');

    // React to the first message, then take it back.
    $this->waitForThread('brown fox')->find('css', '.editorial-note__reaction--add')?->click();
    $thumbs = $this->assertSession()->waitForElementVisible('css', '.editorial-note__palette button[aria-label="Thumbs up"]', static::WAIT);
    $thumbs?->click();
    $chip = $this->assertSession()->waitForElementVisible('css', '.editorial-note__reactions > .editorial-note__reaction[aria-pressed="true"]', static::WAIT);
    $this->assertNotNull($chip);
    $this->assertSame('Thumbs up: you', $chip->getAttribute('aria-label'));
    $chip->click();
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-note__reactions > .editorial-note__reaction[aria-pressed="true"]', static::WAIT);
    $this->assertSame([], $this->container->get('editorial_notes.reactions')->loadForMessages([$this->firstMessageId($thread->id())])[$this->firstMessageId($thread->id())] ?? []);

    // Resolve: the note leaves the open list and its highlight goes.
    $this->waitForThread('brown fox')->find('css', '[data-action="status"]')?->click();
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__list .editorial-note', static::WAIT);
    $this->waitForHighlights([]);
    $this->assertSession()->pageTextContains('No open notes.');
    $this->assertSame('1', $this->assertSession()->elementExists('xpath', '//button[contains(@class, "editorial-notes__filter")][contains(., "Resolved")]//span')->getText());
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.classList.contains('editorial-notes__title')"), 'Focus moves to the panel heading when no note is left.');

    // The resolved list has it; reopening brings the highlight back.
    $page->pressButton('Resolved 1');
    $resolved = $this->waitForThread('brown fox');
    $this->assertStringContainsString('Resolved by acme_editor', $resolved->getText());
    $resolved->find('css', '[data-action="status"]')?->click();
    $this->assertSession()->assertNoElementAfterWait('css', '.editorial-notes__list .editorial-note', static::WAIT);
    $page->pressButton('Open 1');
    $this->waitForThread('brown fox');
    $this->waitForHighlights(['brown fox']);

    // Edit my reply, then delete it with a confirmation in place.
    $reply = $this->assertSession()->waitForElement('xpath', '//li[contains(@class, "editorial-note__message")][contains(., "Yes, it is brown.")]', static::WAIT);
    $reply?->find('xpath', './/button[text()="Edit"]')?->click();
    $edit = $this->assertSession()->waitForElementVisible('css', '.editorial-note__message .editorial-notes__composer textarea', static::WAIT);
    $edit?->setValue('Yes, definitely brown.');
    $this->assertSession()->elementExists('css', '.editorial-note__message .editorial-notes__composer .editorial-notes__button--primary')->click();
    $this->assertNotNull($this->assertSession()->waitForElement('xpath', '//li[contains(@class, "editorial-note__message")][contains(., "definitely brown")][contains(., "(edited)")]', static::WAIT));
    $reply = $this->assertSession()->waitForElement('xpath', '//li[contains(@class, "editorial-note__message")][contains(., "definitely brown")]', static::WAIT);
    $reply?->find('xpath', './/button[text()="Delete"]')?->click();
    $this->assertSession()->waitForText('Delete this message?', static::WAIT);
    $this->assertSession()->elementExists('css', '.editorial-note__confirm')->find('xpath', './/button[text()="Delete"]')?->click();
    $this->assertSession()->assertNoElementAfterWait('xpath', '//li[contains(@class, "editorial-note__message")][contains(., "definitely brown")]', static::WAIT);
    // The reviewer's note is not the editor's to delete.
    $this->assertNull($this->waitForThread('brown fox')->find('xpath', './/button[text()="Delete"]'));
  }

  /**
   * Names with an apostrophe or ampersand read as written, never escaped.
   */
  public function testNamesShowAsWritten(): void {
    $obrien = $this->drupalCreateUser([
      'access content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
    ], "Siobhán O'Brien & Co");
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->reviewer, 'Is it brown?');
    $manager = $this->container->get('editorial_notes.manager');
    $manager->addReply($thread, 'It is.', [], $obrien);
    $manager->setResolved($thread, TRUE, $obrien);

    $this->drupalLogin($obrien);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->getSession()->getPage()->pressButton('Resolved 1');
    $item = $this->waitForThread('brown fox');
    $this->assertStringContainsString("Resolved by Siobhán O'Brien & Co,", $item->getText());
    $this->assertStringNotContainsString('&#39;', $item->getText());
    $edit = $item->find('xpath', './/button[text()="Edit"]');
    $this->assertNotNull($edit);
    $this->assertSame("Edit message by Siobhán O'Brien & Co", $edit->getAttribute('aria-label'));

    // The reaction palette closes on a press anywhere outside it.
    $item->find('css', '.editorial-note__reaction--add')?->click();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.editorial-note__palette', static::WAIT));
    $this->assertSession()->elementExists('css', '.editorial-notes__title')->click();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.querySelector('.editorial-note__palette').hidden"), 'The palette closed.');
    $this->assertSame('false', $item->find('css', '.editorial-note__reaction--add')?->getAttribute('aria-expanded'));
  }

  /**
   * A link to a note opens the form with that note focused.
   */
  public function testDeepLink(): void {
    $node = $this->createArticle('<p>One.</p><p>The quick brown fox jumps over the lazy dog.</p>');
    $this->startNote($node, 'quick', $this->editor);
    $target = $this->startNote($node, 'lazy dog', $this->editor, 'Look here');
    $resolved = $this->startNote($node, 'brown', $this->editor, 'Done already');
    $this->container->get('editorial_notes.manager')->setResolved($resolved, TRUE, $this->editor);
    $this->drupalLogin($this->editor);

    $this->drupalGet($node->toUrl('edit-form', ['fragment' => 'editorial-note-' . $target->uuid()]));
    $this->waitForNotes();
    $uuid = $target->uuid();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.dataset.uuid === '$uuid'"));
    $this->assertNotNull($this->assertSession()->waitForElement('css', ".editorial-note.is-active[data-uuid='$uuid']", static::WAIT));

    // A resolved note opens in the resolved list, also when only the
    // fragment changes and nothing reloads.
    $this->drupalGet($node->toUrl('edit-form', ['fragment' => 'editorial-note-' . $resolved->uuid()]));
    $this->waitForNotes();
    $uuid = $resolved->uuid();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.dataset.uuid === '$uuid'"));
    $this->assertSession()->elementAttributeContains('xpath', '//button[contains(@class, "editorial-notes__filter")][contains(., "Resolved")]', 'aria-pressed', 'true');

    // An old resolved note several pages into the resolved list is found.
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $oldest = NULL;
    for ($i = 0; $i < 60; $i++) {
      $note = $storage->create([
        'uid' => $this->editor->id(),
        'entity_type' => 'node',
        'entity_id' => $node->id(),
        'entity_langcode' => 'en',
        'field_name' => 'body',
        'quote' => "Resolved passage $i",
        'resolved' => TRUE,
        'resolved_by' => $this->editor->id(),
        'resolved_time' => 1700000000 + $i,
      ]);
      $note->save();
      $this->container->get('entity_type.manager')->getStorage('editorial_note_message')->create([
        'thread' => $note->id(),
        'uid' => $this->editor->id(),
        'body' => "Old note $i",
      ])->save();
      $oldest ??= $note;
    }
    $uuid = $oldest->uuid();
    $this->drupalGet($node->toUrl('edit-form', ['fragment' => 'editorial-note-' . $uuid]));
    $this->waitForNotes();
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.activeElement && document.activeElement.dataset.uuid === '$uuid'"));

    // A link to a note that is gone says so.
    $this->drupalGet($node->toUrl('edit-form', ['fragment' => 'editorial-note-00000000-0000-4000-8000-000000000000']));
    $this->waitForNotes();
    $this->assertSession()->waitForText('The note in the link was not found.', static::WAIT);
  }

  /**
   * Where notes cannot be used, there is no button and no panel.
   */
  public function testAvailability(): void {
    // Content that is not saved yet: the button is visible but off.
    $this->drupalLogin($this->editor);
    $this->drupalGet('node/add/article');
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor', static::WAIT));
    $button = $this->assertSession()->waitForElement('xpath', "//button[span[text()='Add note (available once the content is saved)']]", static::WAIT);
    $this->assertNotNull($button);
    $this->assertTrue($button->hasClass('ck-disabled'));
    $this->assertSession()->pageTextContains('You can add notes once this content has been saved for the first time.');

    // Someone without the permission gets the editor without the button.
    $node = $this->createArticle();
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'edit any article content',
      'use text format notes_html',
    ]));
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor', static::WAIT));
    $this->assertSession()->assertNoElementAfterWait('xpath', "//button[span[text()='Add note']][not(contains(@class, 'ck-hidden'))]", static::WAIT);
    $this->assertSession()->elementNotExists('css', '[data-editorial-notes-panel]');
  }

  /**
   * The anchoring helpers find the right passage, in the browser.
   */
  public function testAnchoringInBrowser(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    // WebDriver does not keep the key order of returned objects, so the
    // offset pairs are compared with assertEquals().
    $results = $this->withEditor(<<<JS
  const a = editor.plugins.get('EditorialNotesEditing').constructor.anchoring;
  const text = 'the cat sat. the cat ran. the dog sat.';
  return {
    exact: a.findAnchor(text, { exact: 'cat', prefix: 'the ', suffix: ' ran', start: 0 }),
    position: a.findAnchor(text, { exact: 'the', prefix: '', suffix: '', start: 25 }),
    context_over_position: a.findAnchor(text, { exact: 'sat', prefix: 'dog ', suffix: '', start: 9 }),
    gone: a.findAnchor(text, { exact: 'bird', prefix: '', suffix: '', start: 0 }),
    empty: a.findAnchor(text, { exact: '', start: 0 }),
    malformed: a.findAnchor(text, null),
    trim: a.trimOffsets('  hello  ', 0, 9),
    blank: a.trimOffsets('   ', 0, 3),
    prefix: a.commonPrefixLength('abcd', 'abxy'),
    suffix: a.commonSuffixLength('xxcd', 'yycd'),
    emoji: a.findAnchor('a 👍 b 👍 c', { exact: '👍', prefix: ' b ', suffix: ' c', start: 0 }),
    // A unit-counted context would start with half of the rocket.
    cut: a.anchorFor('🚀' + 'x'.repeat(31) + 'go' + 'y'.repeat(31) + '🚀', 33, 35),
    // Offsets from code can land inside a character; the quote widens.
    widened: a.anchorFor('a🚀b🚀c', 2, 5),
  };
JS);
    $this->assertEquals(['start' => 17, 'end' => 20], $results['exact']);
    $this->assertEquals(['start' => 26, 'end' => 29], $results['position']);
    $this->assertEquals(['start' => 34, 'end' => 37], $results['context_over_position']);
    $this->assertNull($results['gone']);
    $this->assertNull($results['empty']);
    $this->assertNull($results['malformed']);
    $this->assertEquals(['start' => 2, 'end' => 7], $results['trim']);
    $this->assertEquals(['start' => 3, 'end' => 3], $results['blank']);
    $this->assertSame(2, $results['prefix']);
    $this->assertSame(2, $results['suffix']);
    $this->assertEquals(['start' => 7, 'end' => 9], $results['emoji'], 'Offsets are UTF-16 code units.');
    $this->assertSame('🚀' . str_repeat('x', 31), $results['cut']['prefix'], 'Context is counted in characters.');
    $this->assertSame(str_repeat('y', 31) . '🚀', $results['cut']['suffix']);
    $this->assertSame('🚀b🚀', $results['widened']['exact']);
    $this->assertSame(1, $results['widened']['start']);
    $this->assertSame(6, $results['widened']['end']);

    // The projection puts one break between blocks and keeps offsets
    // stable through a round trip.
    $round_trip = $this->withEditor(<<<JS
  const a = editor.plugins.get('EditorialNotesEditing').constructor.anchoring;
  editor.setData('<p>One <strong>bold</strong> two.</p><h2>Head</h2><p>Three.</p>');
  const model = editor.model;
  const index = a.buildTextIndex(model, model.document.getRoot());
  const match = a.findAnchor(index.text, { exact: 'bold two.\\nHead', prefix: 'One ', suffix: '', start: 4 });
  const range = a.rangeFor(model, index, match.start, match.end);
  const back = a.anchorForRange(index, range);
  return { text: index.text, match, back: back.exact };
JS);
    $this->assertSame("One bold two.\nHead\nThree.", $round_trip['text']);
    $this->assertEquals(['start' => 4, 'end' => 18], $round_trip['match']);
    $this->assertSame("bold two.\nHead", $round_trip['back']);
  }

  /**
   * A note on a common phrase is found however often the phrase occurs.
   *
   * Every occurrence of the quote is a candidate, so the one whose context
   * matches wins even past the thousandth, both when its context is intact
   * and when part of it changed.
   */
  public function testAnchoringPastManyOccurrences(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $results = $this->withEditor(<<<JS
  const a = editor.plugins.get('EditorialNotesEditing').constructor.anchoring;
  const parts = [];
  for (let i = 0; i < 3000; i += 1) {
    parts.push('Clause ' + i + ' applies to the buyer.');
  }
  const text = parts.join(' ');
  const target = text.indexOf('Clause 2500 ') + 'Clause 2500 '.length;
  const intact = a.anchorFor(text, target, target + 'applies'.length);
  // The text before the passage was edited: only "Clause 2500 " is left of
  // the stored context, which still beats every other occurrence.
  const edited = { ...intact, prefix: 'Changed wording. Clause 2500 ' };
  // A stored offset far from the passage does not pull the match away.
  const moved = { ...intact, start: 0, end: 7 };
  return {
    target,
    intact: a.findAnchor(text, intact),
    edited: a.findAnchor(text, edited),
    moved: a.findAnchor(text, moved),
    nearest: a.findAnchor('ab ab ab ab', { exact: 'ab', prefix: '', suffix: '', start: 7 }),
    tie: a.findAnchor('xab xab', { exact: 'ab', prefix: 'x', suffix: '', start: 3 }),
    edge: a.findAnchor('ab', { exact: 'ab', prefix: 'zzz', suffix: 'zzz', start: 0 }),
    // A one-letter quote in 200,000 letters: 200,000 candidates, all looked at.
    many: a.findAnchor('e'.repeat(199999) + 'x', { exact: 'e', prefix: '', suffix: 'x', start: 0 }),
  };
JS);
    $expected = ['start' => $results['target'], 'end' => $results['target'] + 7];
    $this->assertEquals($expected, $results['intact'], 'The 2,501st occurrence, whose context is intact, is found.');
    $this->assertEquals($expected, $results['edited'], 'Partly matching context still finds it.');
    $this->assertEquals($expected, $results['moved'], 'Context outweighs the stored offset.');
    $this->assertEquals(['start' => 6, 'end' => 8], $results['nearest'], 'Without context the nearest occurrence wins.');
    $this->assertEquals(['start' => 1, 'end' => 3], $results['tie'], 'Of two equally good and equally near, the first wins.');
    $this->assertEquals(['start' => 0, 'end' => 2], $results['edge']);
    $this->assertEquals(['start' => 199998, 'end' => 199999], $results['many'], 'The last of 199,999 occurrences, the only one followed by its context, is found.');
  }

  /**
   * Returns the ID of a note's first message.
   */
  protected function firstMessageId(int|string|null $thread_id): int {
    $messages = $this->container->get('editorial_notes.manager')->loadMessages([(int) $thread_id])[(int) $thread_id];
    $first = reset($messages);
    assert($first instanceof NoteMessageInterface);
    return (int) $first->id();
  }

}
