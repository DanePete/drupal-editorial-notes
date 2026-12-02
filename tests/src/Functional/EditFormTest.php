<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\editorial_notes\Form\EntityFormIntegration;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the notes panel on edit forms and storing anchors on save.
 */
#[CoversClass(EntityFormIntegration::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class EditFormTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Claro where this codebase has it; Drupal 12 core's default admin theme
    // where it does not.
    $this->defaultTheme = $this->firstAvailableTheme(['claro', 'default_admin']);
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $this->editor = $this->drupalCreateUser([
      'access content',
      'create article content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
    ], 'acme_editor');
  }

  /**
   * The panel shows on saved content for people who use notes.
   */
  public function testPanel(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $assert = $this->assertSession();

    $panel = $assert->elementExists('css', 'aside[data-editorial-notes-panel]');
    $this->assertSame('Notes', $assert->elementExists('css', '#' . $panel->getAttribute('aria-labelledby'))->getText());
    $config = Json::decode((string) $panel->getAttribute('data-editorial-notes-config'));
    $this->assertTrue($config['saved']);
    $this->assertSame(['entityType' => 'node', 'id' => (int) $node->id(), 'langcode' => 'en'], $config['host']);
    $this->assertSame(['body' => 'Body'], $config['fields']);
    $this->assertSame(5000, $config['maxLength']);
    // The site may live in a subdirectory: drupal.org's CI serves it from
    // /web.
    $this->assertSame(base_path() . 'editorial-notes/node/' . $node->id() . '/en/threads', parse_url($config['urls']['threads'], PHP_URL_PATH));
    $this->assertStringEndsWith('/editorial-notes/thread/{thread}/messages', $config['urls']['reply']);
    $this->assertSame(['thumbs_up', 'check', 'eyes', 'heart', 'celebrate'], array_column($config['reactions'], 'key'));
    $assert->pageTextContains('Loading notes…');

    // The body's textarea says where it is; the panel sits in the sidebar.
    $assert->elementAttributeContains('css', 'textarea[name="body[0][value]"]', 'data-editorial-notes-field', 'body');
    $assert->elementAttributeContains('css', 'textarea[name="body[0][value]"]', 'data-editorial-notes-delta', '0');
    $assert->elementExists('css', '.layout-region--secondary aside[data-editorial-notes-panel]');
    $assert->elementExists('css', 'input[type="hidden"][name="editorial_notes_anchors"]');
    $assert->elementAttributeContains('css', 'input[name="editorial_notes_anchors"]', 'autocomplete', 'off');
    // The title is not formatted text, so it gets no notes.
    $assert->elementNotExists('css', 'input[name="title[0][value]"][data-editorial-notes-field]');
  }

  /**
   * People without the permission see no trace of notes.
   */
  public function testNoPermission(): void {
    $node = $this->createArticle();
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'edit any article content',
      'use text format notes_html',
    ]));
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertSession()->elementNotExists('css', '[data-editorial-notes-panel]');
    $this->assertSession()->elementNotExists('css', '[data-editorial-notes-field]');
    $this->assertSession()->elementNotExists('css', 'input[name="editorial_notes_anchors"]');
  }

  /**
   * New content says notes come after the first save.
   */
  public function testNewContent(): void {
    $this->drupalLogin($this->editor);
    $this->drupalGet('node/add/article');
    $this->assertSession()->pageTextContains('You can add notes once this content has been saved for the first time.');
    $this->assertSession()->elementNotExists('css', 'input[name="editorial_notes_anchors"]');
    $config = Json::decode((string) $this->assertSession()->elementExists('css', '[data-editorial-notes-panel]')->getAttribute('data-editorial-notes-config'));
    $this->assertFalse($config['saved']);
    $this->assertSame([], $config['urls']);
  }

  /**
   * The anchor report sent with the form is stored after the save.
   */
  public function testAnchorsSavedWithForm(): void {
    $html = '<p>The quick brown fox jumps over the lazy dog.</p>';
    $node = $this->createArticle($html);
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $other = $this->createArticle('<p>Northwind</p>');
    $foreign = $this->startNote($other, 'Northwind', $this->editor);
    $revision = (int) $node->getRevisionId();
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));

    $report = [
      (string) $thread->uuid() => [
        'field' => 'body',
        'delta' => 0,
        'anchor' => [
          'exact' => 'brown fox',
          'prefix' => 'Hello. The quick ',
          'suffix' => ' jumps',
          'start' => 17,
          'end' => 26,
        ],
      ],
      // A note on other content is ignored.
      (string) $foreign->uuid() => ['field' => 'body', 'delta' => 0, 'detached' => TRUE],
    ];
    $this->assertSession()->hiddenFieldExists('editorial_notes_anchors')->setValue(Json::encode($report));
    // Article saves make a new revision by default.
    $this->submitForm([
      'body[0][value]' => '<p>Hello. The quick brown fox jumps over the lazy dog.</p>',
    ], 'Save');
    $this->assertSession()->pageTextContains('has been updated');

    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertSame(17, $saved->getAnchor()->start);
    $this->assertSame('Hello. The quick ', $saved->getAnchor()->prefix);
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node_storage->resetCache();
    $current = (int) $node_storage->load((int) $node->id())?->getRevisionId();
    $this->assertNotSame($revision, $current);
    $this->assertSame($current, $saved->getHostRevisionId());
    $foreign = $storage->loadUnchanged((int) $foreign->id());
    assert($foreign instanceof NoteThreadInterface);
    $this->assertFalse($foreign->isDetached());

    // One broken entry, or half an emoji in another's context, costs only
    // what is broken: the rest of the report is stored.
    $second = $this->startNote($node, 'lazy dog', $this->editor);
    $raw = '{"' . $thread->uuid() . '":{"field":"body","delta":0,"anchor":{"exact":"brown fox","prefix":"\ude80 The quick ","suffix":" jumps","start":20,"end":29}},'
      . '"' . $second->uuid() . '":{"field":"body","delta":0,"anchor":"broken"}}';
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertSession()->hiddenFieldExists('editorial_notes_anchors')->setValue($raw);
    $this->submitForm(['title[0][value]' => 'Acme launch notes'], 'Save');
    $this->assertSession()->pageTextContains('has been updated');
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertSame(20, $saved->getAnchor()->start);
    $this->assertSame("\u{FFFD} The quick ", $saved->getAnchor()->prefix);
    $kept = $storage->loadUnchanged((int) $second->id());
    assert($kept instanceof NoteThreadInterface);
    $this->assertSame('lazy dog', $kept->getAnchor()->exact);

    // A report that is not JSON is ignored without breaking the save.
    $this->drupalGet($node->toUrl('edit-form'));
    $this->assertSession()->hiddenFieldExists('editorial_notes_anchors')->setValue('{not json');
    $this->submitForm(['title[0][value]' => 'Acme launch notes, revised'], 'Save');
    $this->assertSession()->pageTextContains('has been updated');
    $saved = $storage->loadUnchanged((int) $thread->id());
    assert($saved instanceof NoteThreadInterface);
    $this->assertSame(20, $saved->getAnchor()->start);
  }

}
