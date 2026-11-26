<?php

declare(strict_types=1);

// cspell:ignore brun lancement rapide renard
namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests notes on translated content.
 */
#[CoversClass(NoteHosts::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class TranslationTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'content_translation'];

  /**
   * The article, with a French translation.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ContentLanguageSettings::loadByEntityTypeBundle('node', 'article')->setLanguageAlterable(TRUE)->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $body = FieldConfig::loadByName('node', 'article', 'body');
    assert($body instanceof FieldConfig);
    $body->setTranslatable(TRUE)->save();
    FieldStorageConfig::create([
      'field_name' => 'field_legal',
      'entity_type' => 'node',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_legal',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Legal notice',
      'translatable' => FALSE,
    ])->save();
    $this->node = $this->createArticle('<p>The quick brown fox.</p>', [
      'field_legal' => ['value' => '<p>Acme Ltd terms apply.</p>', 'format' => 'notes_html'],
    ]);
    $this->node->addTranslation('fr', [
      'title' => 'Notes de lancement',
      'body' => ['value' => '<p>Le renard brun rapide.</p>', 'format' => 'notes_html'],
    ])->save();
  }

  /**
   * Notes on translatable text are per translation; others are shared.
   */
  public function testLangcodes(): void {
    $fr = $this->node->getTranslation('fr');
    $english = $this->startNote($this->node, 'brown fox', $this->editor);
    $french = $this->startNote($fr, 'renard', $this->editor);
    $shared = $this->manager()->createThread($fr, 'field_legal', 0, new Anchor('Acme Ltd'), 'Is this still the name?', [], $this->editor);

    $this->assertSame('en', $english->getHostLangcode());
    $this->assertSame('fr', $french->getHostLangcode());
    $this->assertSame(NoteThreadInterface::SHARED_LANGCODE, $shared->getHostLangcode());

    $this->assertSame([(int) $english->id(), (int) $shared->id()], array_keys($this->manager()->loadThreads($this->node)));
    $this->assertSame([(int) $french->id(), (int) $shared->id()], array_keys($this->manager()->loadThreads($fr)));
    $this->assertSame(2, $this->manager()->countOpen($fr));

    // Each note opens on the translation it belongs to.
    $hosts = $this->container->get('editorial_notes.hosts');
    $this->assertSame('fr', $hosts->loadForThread($french)?->language()->getId());
    $this->assertSame('en', $hosts->loadForThread($shared)?->language()->getId());
  }

  /**
   * Deleting a translation deletes its own notes and keeps shared ones.
   */
  public function testTranslationDeleted(): void {
    $fr = $this->node->getTranslation('fr');
    $french = $this->startNote($fr, 'renard', $this->editor);
    $shared = $this->manager()->createThread($fr, 'field_legal', 0, new Anchor('Acme Ltd'), 'Check', [], $this->editor);
    $english = $this->startNote($this->node, 'quick', $this->editor);

    $this->node->removeTranslation('fr');
    $this->node->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $this->assertNull($storage->loadUnchanged((int) $french->id()));
    $this->assertNotNull($storage->loadUnchanged((int) $shared->id()));
    $this->assertNotNull($storage->loadUnchanged((int) $english->id()));
  }

}
