<?php

declare(strict_types=1);

// cspell:ignore brun lancement rapide renard
namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Controller\NotesApiController;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\field\Entity\FieldConfig;
use Drupal\Core\Language\LanguageInterface;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests notes on translated content.
 */
#[CoversClass(NoteHosts::class)]
#[CoversClass(NoteManager::class)]
#[CoversClass(NotesApiController::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class TranslationTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'content_translation', 'editorial_notes_test'];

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
   * Changing the original's language takes its notes along.
   */
  public function testLanguageChange(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $english = $this->startNote($this->node, 'brown fox', $this->editor);
    $french = $this->startNote($this->node->getTranslation('fr'), 'renard', $this->editor);
    $shared = $this->manager()->createThread($this->node, 'field_legal', 0, new Anchor('Acme Ltd'), 'Check', [], $this->editor);

    // A fresh copy, which knows the new language.
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $original = $node_storage->loadUnchanged((int) $this->node->id());
    assert($original instanceof NodeInterface);
    $original->set('langcode', 'de')->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $moved = $storage->loadUnchanged((int) $english->id());
    assert($moved instanceof NoteThreadInterface);
    $this->assertSame('de', $moved->getHostLangcode());
    $node = $node_storage->loadUnchanged((int) $this->node->id());
    assert($node instanceof NodeInterface);
    $this->assertSame('de', $node->language()->getId());
    $this->assertSame([(int) $english->id(), (int) $shared->id()], array_keys($this->manager()->loadThreads($node)), 'The notes still show on the original.');
    $french = $storage->loadUnchanged((int) $french->id());
    assert($french instanceof NoteThreadInterface);
    $this->assertSame('fr', $french->getHostLangcode(), 'Other translations keep theirs.');
  }

  /**
   * Changing the original's language to "Not applicable" keeps its notes.
   *
   * "Not applicable" is the code shared notes are stored under, so the notes
   * of the old language must move to it, or no form would show them again
   * and the publishing gate would stop counting them.
   */
  public function testLanguageChangeToNotApplicable(): void {
    $article = $this->createArticle('<p>The quick brown fox.</p>');
    $thread = $this->startNote($article, 'brown fox', $this->editor);

    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $original = $node_storage->loadUnchanged((int) $article->id());
    assert($original instanceof NodeInterface);
    $original->set('langcode', LanguageInterface::LANGCODE_NOT_APPLICABLE)->save();

    $node = $node_storage->loadUnchanged((int) $article->id());
    assert($node instanceof NodeInterface);
    $this->assertSame([(int) $thread->id()], array_keys($this->manager()->loadThreads($node)), 'The note still shows on the content.');
    $this->assertSame(1, $this->manager()->countOpen($node), 'The publishing gate still counts it.');
    $moved = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id());
    assert($moved instanceof NoteThreadInterface);
    $this->assertTrue($moved->access('view', $this->editor), 'Its author can still open it.');
  }

  /**
   * A field restricted in one translation hides only that translation's notes.
   */
  public function testFieldAccessPerTranslation(): void {
    $english = $this->startNote($this->node, 'brown fox', $this->editor);
    $french = $this->startNote($this->node->getTranslation('fr'), 'renard', $this->editor);
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['body:fr' => ['view' => [(int) $this->reviewer->id()]]]);
    $this->assertTrue($english->access('view', $this->reviewer));
    $this->assertFalse($french->access('view', $this->reviewer));
    $this->assertSame([], array_keys($this->manager()->loadThreads($this->node->getTranslation('fr'), FALSE, 0, $this->reviewer)));
    $this->assertSame([(int) $english->id()], array_keys($this->manager()->loadThreads($this->node, FALSE, 0, $this->reviewer)));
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

  /**
   * Moving a shared note into a translation takes edit access to it.
   *
   * A shared note shows on every translation's form, so it can be moved from
   * any of them. Moving it onto translatable text makes it that
   * translation's note, where it holds back that translation's publishing:
   * someone who cannot edit the translation must not put it there.
   */
  public function testMovingSharedNoteNeedsTheTranslation(): void {
    $shared = $this->manager()->createThread($this->node, 'field_legal', 0, new Anchor('Acme Ltd'), 'Check', [], $this->editor);
    $this->container->get('state')->set(TestHooks::HOST_ACCESS, ['node:fr' => ['update' => [(int) $this->editor->id()]]]);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertFalse($this->node->getTranslation('fr')->access('update', $this->editor));
    $this->assertTrue($shared->access('update', $this->editor), 'The editor may change the shared note on the original.');
    $this->actAs($this->editor);

    $response = $this->move($shared, 'fr', 'body', new Anchor('renard', 'Le ', ' brun', 3, 9));
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $after = $storage->loadUnchanged((int) $shared->id());
    assert($after instanceof NoteThreadInterface);
    $this->assertSame(NoteThreadInterface::SHARED_LANGCODE, $after->getHostLangcode(), 'The note stays shared.');
    $this->assertSame('field_legal', $after->getFieldName());

    // The translation the editor may edit takes it.
    $response = $this->move($shared, 'en', 'body', new Anchor('brown fox', 'The quick ', '.', 10, 19));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $after = $storage->loadUnchanged((int) $shared->id());
    assert($after instanceof NoteThreadInterface);
    $this->assertSame('en', $after->getHostLangcode());
    $this->assertSame('body', $after->getFieldName());
  }

  /**
   * Sends a move request to the notes endpoint as the current user.
   */
  protected function move(NoteThreadInterface $thread, string $langcode, string $field, Anchor $anchor): JsonResponse {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(NotesApiController::class);
    $body = json_encode([
      'field' => $field,
      'delta' => 0,
      'langcode' => $langcode,
      'anchor' => $anchor->toArray(),
    ], JSON_THROW_ON_ERROR);
    return $controller->move(Request::create('/editorial-notes/thread/' . $thread->id() . '/anchor', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body), $thread);
  }

}
