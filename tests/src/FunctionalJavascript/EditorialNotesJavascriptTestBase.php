<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use Behat\Mink\Driver\Selenium2Driver;
use Behat\Mink\Element\NodeElement;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\user\UserInterface;

/**
 * Sets up an article edit form with notes, and drives the editor.
 */
abstract class EditorialNotesJavascriptTestBase extends WebDriverTestBase {

  use AssertMailTrait;
  use EditorialNotesTestTrait;

  /**
   * How long condition waits may take, in milliseconds.
   *
   * These are ceilings, not delays: every wait returns as soon as its
   * condition holds. Shared CI runners can be slow to answer a request.
   */
  protected const WAIT = 30000;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * An editor who uses notes.
   */
  protected UserInterface $editor;

  /**
   * A second editor.
   */
  protected UserInterface $reviewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Claro where this codebase has it; Drupal 12 core's default admin theme
    // where it does not.
    $this->defaultTheme = $this->firstAvailableTheme([$this->defaultTheme, 'default_admin']);
    parent::setUp();
    if ($this->defaultTheme === 'default_admin') {
      // Default Admin keeps the form's sidebar, where the panel sits, closed
      // below 1024 pixels, which is core's test window. Give it the wide
      // layout Claro has at that size; DefaultAdminThemeTest covers the
      // narrow one.
      $this->getSession()->resizeWindow(1280, 900);
    }
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $this->createNotesFormat();
    $permissions = [
      'access content',
      'create article content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
    ];
    $this->editor = $this->drupalCreateUser($permissions, 'acme_editor');
    $this->reviewer = $this->drupalCreateUser($permissions, 'northwind_reviewer');
  }

  /**
   * Returns the admin themes core ships, as this site's theme list has them.
   *
   * Claro is core's admin theme until Drupal 12, which moved it to contrib
   * (it is included where a contrib copy is installed); Default Admin ships
   * from 11.4. The list is the one theme_installer checks, not the files on
   * disk. A theme this core ships must be in it: a missing one fails here,
   * naming what the site has, rather than having its checks skipped.
   *
   * @return list<string>
   *   Machine names, Claro first.
   */
  protected function coreAdminThemes(): array {
    $available = array_keys($this->container->get('extension.list.theme')->reset()->getList());
    $version = array_map('intval', explode('.', \Drupal::VERSION) + [1 => '0']);
    $expected = [];
    if ($version[0] < 12) {
      $expected[] = 'claro';
    }
    if ($version[0] > 11 || ($version[0] === 11 && $version[1] >= 4)) {
      $expected[] = 'default_admin';
    }
    $this->assertSame([], array_values(array_diff($expected, $available)), sprintf('Drupal %s ships %s, but the site lists only these themes: %s.', \Drupal::VERSION, implode(' and ', $expected), implode(', ', $available)));
    return array_values(array_intersect(['claro', 'default_admin'], $available));
  }

  /**
   * Waits for the editor and for the panel to finish loading.
   */
  protected function waitForNotes(): void {
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '.ck-editor', static::WAIT));
    $this->assertTrue($this->getSession()->wait(static::WAIT, "document.querySelector('.editorial-notes__filters') && document.querySelector('.editorial-notes__status').hidden && !document.querySelector('.editorial-notes__list[aria-busy]')"), 'The notes panel loaded.');
  }

  /**
   * Runs JavaScript with the first CKEditor 5 instance as "editor".
   *
   * @param string $script
   *   Statements; "return" a value to get it back.
   *
   * @return mixed
   *   What the script returned.
   */
  protected function withEditor(string $script): mixed {
    return $this->getSession()->evaluateScript(<<<JS
(function () {
  const editor = Drupal.CKEditor5Instances.get(Drupal.CKEditor5Instances.keys().next().value);
  $script
})()
JS);
  }

  /**
   * Selects a phrase in the editor's first matching text node.
   *
   * @param string $phrase
   *   Text inside one paragraph.
   */
  protected function selectText(string $phrase): void {
    $json = json_encode($phrase);
    $found = $this->withEditor(<<<JS
  const phrase = $json;
  const model = editor.model;
  const root = model.document.getRoot();
  for (const child of root.getChildren()) {
    let text = '';
    for (const item of model.createRangeIn(child).getItems()) {
      if (item.is('\$textProxy')) { text += item.data; }
    }
    const at = text.indexOf(phrase);
    if (at !== -1) {
      model.change((writer) => {
        writer.setSelection(writer.createRange(writer.createPositionAt(child, at), writer.createPositionAt(child, at + phrase.length)));
      });
      editor.editing.view.focus();
      return true;
    }
  }
  return false;
JS);
    $this->assertTrue($found, "Found \"$phrase\" in the editor.");
  }

  /**
   * Puts the cursor inside a phrase in the editor.
   *
   * @param string $phrase
   *   Text inside one paragraph.
   * @param int $offset
   *   Characters into the phrase.
   */
  protected function placeCursorIn(string $phrase, int $offset = 2): void {
    $json = json_encode($phrase);
    $this->withEditor(<<<JS
  const phrase = $json;
  const model = editor.model;
  for (const child of model.document.getRoot().getChildren()) {
    let text = '';
    for (const item of model.createRangeIn(child).getItems()) {
      if (item.is('\$textProxy')) { text += item.data; }
    }
    const at = text.indexOf(phrase);
    if (at !== -1) {
      model.change((writer) => writer.setSelection(writer.createPositionAt(child, at + $offset)));
      editor.editing.view.focus();
      return;
    }
  }
JS);
  }

  /**
   * Returns the text of every note highlight in the editor.
   *
   * @return string[]
   *   The highlighted passages, in document order.
   */
  protected function highlights(): array {
    return $this->getSession()->evaluateScript(<<<JS
(function () {
  const seen = new Map();
  document.querySelectorAll('.ck-editor__editable [data-editorial-note]').forEach((span) => {
    const id = span.getAttribute('data-editorial-note');
    seen.set(id, (seen.get(id) || '') + span.textContent);
  });
  return [...seen.values()];
})()
JS);
  }

  /**
   * Waits until the editor highlights exactly these passages.
   *
   * @param string[] $expected
   *   The passages.
   */
  protected function waitForHighlights(array $expected): void {
    $json = json_encode($expected);
    $this->getSession()->wait(static::WAIT, <<<JS
(function () {
  const seen = new Map();
  document.querySelectorAll('.ck-editor__editable [data-editorial-note]').forEach((span) => {
    const id = span.getAttribute('data-editorial-note');
    seen.set(id, (seen.get(id) || '') + span.textContent);
  });
  return JSON.stringify([...seen.values()]) === JSON.stringify($json);
})()
JS);
    $this->assertSame($expected, $this->highlights());
  }

  /**
   * Saves the edit form and waits until the save has gone through.
   *
   * A click returns before the browser has followed the form submission, so
   * without the wait a test could read the old page or the database too soon.
   */
  protected function saveForm(): void {
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertTrue($this->assertSession()->waitForText('has been updated', static::WAIT), 'The content was saved.');
  }

  /**
   * Returns the editor's data, as Drupal saves it.
   */
  protected function editorData(): string {
    return (string) $this->withEditor('return editor.getData();');
  }

  /**
   * Sends a key chord through WebDriver, as a person would press it.
   *
   * @param string[] $keys
   *   Keys pressed together, as W3C WebDriver key values.
   */
  protected function pressKeys(array $keys): void {
    $actions = [];
    foreach ($keys as $key) {
      $actions[] = ['type' => 'keyDown', 'value' => $key];
    }
    foreach (array_reverse($keys) as $key) {
      $actions[] = ['type' => 'keyUp', 'value' => $key];
    }
    $driver = $this->getSession()->getDriver();
    assert($driver instanceof Selenium2Driver);
    $driver->getWebDriverSession()->postActions([
      'actions' => [
        ['type' => 'key', 'id' => 'keyboard', 'actions' => $actions],
      ],
    ]);
  }

  /**
   * Inserts text at the end of a text box, as the browser's own edit.
   *
   * For text WebDriver cannot type: ChromeDriver before 128 sends only
   * characters of the Basic Multilingual Plane, so emoji and other astral
   * characters go in this way, as a paste or an emoji picker would. The
   * browser fires beforeinput and input as for any insertion.
   *
   * @param string $selector
   *   A CSS selector for a textarea or text input.
   * @param string $text
   *   The text to insert.
   */
  protected function insertText(string $selector, string $text): void {
    $arguments = json_encode([$selector, $text], JSON_THROW_ON_ERROR);
    $inserted = $this->getSession()->evaluateScript(<<<JS
(function ([selector, text]) {
  const field = document.querySelector(selector);
  if (!field) {
    return 'no element matches ' + selector;
  }
  field.focus();
  field.setSelectionRange(field.value.length, field.value.length);
  if (!document.execCommand('insertText', false, text)) {
    return 'the browser refused to insert the text';
  }
  return field.value.endsWith(text) ? 'inserted' : 'the value is "' + field.value + '"';
})($arguments)
JS);
    $this->assertSame('inserted', $inserted, "Text was inserted into $selector.");
  }

  /**
   * Waits for and returns a note's list item by its quoted text.
   *
   * @param string $quote
   *   Part of the quote.
   */
  protected function waitForThread(string $quote): NodeElement {
    $item = $this->assertSession()->waitForElement('xpath', '//li[contains(@class, "editorial-note")][.//*[contains(@class, "editorial-note__quote")][contains(., "' . $quote . '")]]', static::WAIT);
    $this->assertNotNull($item, "The note on \"$quote\" is listed.");
    return $item;
  }

  /**
   * Returns a description of the focused element, for focus assertions.
   */
  protected function activeElement(): string {
    return (string) $this->getSession()->evaluateScript(<<<JS
(function () {
  const el = document.activeElement;
  if (!el) { return ''; }
  if (el.closest('.ck-editor__editable')) { return 'editor'; }
  if (el.matches('.editorial-note')) { return 'note:' + el.dataset.uuid; }
  return el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).split(' ').join('.') : '');
})()
JS);
  }

  /**
   * {@inheritdoc}
   *
   * Switching to another user signs the browser out without core's logout
   * form; see signOutBrowser().
   */
  protected function drupalLogin(AccountInterface $account): void {
    if ($this->loggedInUser) {
      $this->signOutBrowser();
    }
    parent::drupalLogin($account);
  }

  /**
   * Signs the browser out at once, without a race.
   *
   * Core's drupalLogout() submits the logout confirmation and then looks for
   * the login form, but WebDriver does not wait for that submission to finish
   * navigating; on a busy machine the check reads the old page and fails.
   * Forgetting the session cookie signs the browser out the moment WebDriver
   * returns, and the test cookies Drupal sets for the test site stay.
   */
  protected function signOutBrowser(): void {
    $name = \Drupal::service('session_configuration')->getOptions(\Drupal::request())['name'];
    $this->getSession()->setCookie($name, NULL);
    $this->drupalResetSession();
  }

  /**
   * Waits for emails to be sent, which happens after the response.
   *
   * @param array<string, mixed> $filter
   *   Keys and values the emails must have.
   * @param int $count
   *   How many to wait for.
   *
   * @return array<int, array<string, mixed>>
   *   The emails.
   */
  protected function waitForMails(array $filter, int $count): array {
    $deadline = microtime(TRUE) + static::WAIT / 1000;
    do {
      $this->container->get('state')->resetCache();
      $mails = $this->getMails($filter);
      if (count($mails) >= $count) {
        return $mails;
      }
      // Poll the condition; the wait ends as soon as the emails are there.
      usleep(100000);
    } while (microtime(TRUE) < $deadline);
    return $mails;
  }

}
