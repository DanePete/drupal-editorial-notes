<?php

declare(strict_types=1);

// cspell:ignore renard brun
namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\editorial_notes\Anchor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the notes panel on a translation's edit form.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class TranslationFormTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'language', 'content_translation', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The French form loads French and shared notes, never English ones.
   */
  public function testTranslationForm(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ContentLanguageSettings::loadByEntityTypeBundle('node', 'article')->setLanguageAlterable(TRUE)->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $body = FieldConfig::loadByName('node', 'article', 'body');
    assert($body instanceof FieldConfig);
    $body->setTranslatable(TRUE)->save();
    FieldStorageConfig::create(['field_name' => 'field_legal', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create([
      'field_name' => 'field_legal',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Legal',
      'translatable' => FALSE,
    ])->save();
    $this->container->get('entity_display.repository')->getFormDisplay('node', 'article')->setComponent('field_legal', ['type' => 'text_textarea'])->save();
    $this->rebuildContainer();

    $editor = $this->drupalCreateUser([
      'access content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
      'translate any entity',
      'create content translations',
      'update content translations',
    ]);
    $node = $this->createArticle('<p>The quick brown fox.</p>', [
      'field_legal' => ['value' => '<p>Acme Ltd terms.</p>', 'format' => 'notes_html'],
    ]);
    $node->addTranslation('fr', [
      'title' => 'Notes',
      'body' => ['value' => '<p>Le renard brun.</p>', 'format' => 'notes_html'],
      'field_legal' => ['value' => '<p>Acme Ltd terms.</p>', 'format' => 'notes_html'],
    ])->save();
    $english = $this->startNote($node, 'brown fox', $editor);
    $fr = $node->getTranslation('fr');
    $french = $this->startNote($fr, 'renard', $editor);
    $shared = $this->container->get('editorial_notes.manager')->createThread($fr, 'field_legal', 0, new Anchor('Acme Ltd'), 'Check', [], $editor);

    $this->drupalLogin($editor);
    $this->drupalGet('fr/node/' . $node->id() . '/edit');
    $config = Json::decode((string) $this->assertSession()->elementExists('css', '[data-editorial-notes-panel]')->getAttribute('data-editorial-notes-config'));
    $this->assertSame('fr', $config['host']['langcode']);
    $this->assertStringContainsString('/node/' . $node->id() . '/fr/threads', $config['urls']['threads']);

    $this->drupalGet($config['urls']['threads']);
    $uuids = array_column(Json::decode($this->getSession()->getPage()->getContent())['threads'], 'uuid');
    sort($uuids);
    $expected = [(string) $french->uuid(), (string) $shared->uuid()];
    sort($expected);
    $this->assertSame($expected, $uuids);
    $this->assertNotContains((string) $english->uuid(), $uuids);

    // A translation being added has no notes yet: the panel says so, and
    // calls no endpoint that would refuse it.
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->drupalGet('de/node/' . $node->id() . '/translations/add/en/de');
    $panel = $this->assertSession()->elementExists('css', '[data-editorial-notes-panel]');
    $config = Json::decode((string) $panel->getAttribute('data-editorial-notes-config'));
    $this->assertFalse($config['saved']);
    $this->assertSame([], $config['urls']);
    $this->assertSession()->elementTextContains('css', '[data-editorial-notes-panel]', 'You can add notes once this translation has been saved.');
    $this->assertSession()->fieldNotExists('editorial_notes_anchors');
  }

}
