<?php

declare(strict_types=1);

// cspell:ignore lancement renard brun texte
namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\editorial_notes\Exception\PublishingBlockedException;
use Drupal\editorial_notes\PublishGate;
use Drupal\field\Entity\FieldConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the publishing gate across languages and translations.
 *
 * A translation is live only if the stored default revision has it,
 * published; notes are counted under the stored language and the new one.
 */
#[CoversClass(PublishGate::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGateLanguageTest extends EditorialNotesKernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'content_translation', 'workflows', 'content_moderation'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->createContentType(['type' => 'page']);
    $this->addTextField();
    $legal = FieldConfig::loadByName('node', 'article', 'field_legal');
    assert($legal instanceof FieldConfig);
    $legal->setTranslatable(FALSE)->save();
    foreach (['article', 'page'] as $bundle) {
      ContentLanguageSettings::loadByEntityTypeBundle('node', $bundle)->setLanguageAlterable(TRUE)->save();
      $this->container->get('content_translation.manager')->setEnabled('node', $bundle, TRUE);
    }
    $workflow = $this->createEditorialWorkflow();
    $type = $workflow->getTypePlugin();
    assert($type instanceof ContentModerationInterface);
    $type->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $role = Role::load($this->editor->getRoles(TRUE)[0]);
    assert($role instanceof RoleInterface);
    foreach ([
      'use editorial transition create_new_draft',
      'use editorial transition publish',
      'edit any page content',
      'translate any entity',
    ] as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->actAs($this->editor);
  }

  /**
   * Changing the language in the same save that publishes is going live.
   */
  public function testLanguageChangeWhilePublishing(): void {
    $page = $this->createPage(FALSE);
    $this->startNote($page, 'text', $this->editor);

    $page = $this->reload($page);
    $page->set('langcode', 'fr')->setPublished();
    $violations = $page->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('This content has open notes (1). Resolve them before publishing.', (string) $violations->get(0)->getMessage());
    $this->assertSaveBlocked($page);
    $stored = $this->reload($page);
    $this->assertFalse($stored->isPublished());
    $this->assertSame('en', $stored->language()->getId());

    // Changing the language alone is fine, and the notes follow it.
    $stored->set('langcode', 'fr')->save();
    $this->assertSame(1, $this->manager()->countOpen($this->reload($page)));
    $moved = $this->reload($page);
    $moved->setPublished();
    $this->assertSaveBlocked($moved);

    // Live content may change language: it was live already.
    $live = $this->createPage(TRUE);
    $this->startNote($live, 'text', $this->editor);
    $live = $this->reload($live);
    $live->set('langcode', 'fr')->save();
    $this->assertSame('fr', $this->reload($live)->language()->getId());
  }

  /**
   * A new published translation was not live, even under a workflow.
   */
  public function testNewModeratedTranslation(): void {
    $article = $this->createArticle('<p>The quick brown fox.</p>', [
      'moderation_state' => 'published',
      'field_legal' => ['value' => '<p>Acme terms apply.</p>', 'format' => 'notes_html'],
    ]);
    // A shared note, on a field that is not translated.
    $this->startNoteOn($article, 'field_legal', 'Acme terms', $this->editor);

    $article = $this->reload($article);
    $french = $article->addTranslation('fr', [
      'title' => 'Notes de lancement',
      'body' => ['value' => '<p>Le renard brun.</p>', 'format' => 'notes_html'],
      'moderation_state' => 'published',
    ]);
    $this->assertCount(1, $french->validate());
    $this->assertSaveBlocked($french);
    $this->assertFalse($this->reload($article)->hasTranslation('fr'));

    // A draft translation goes nowhere near live.
    $article = $this->reload($article);
    $article->addTranslation('fr', [
      'title' => 'Notes de lancement',
      'body' => ['value' => '<p>Le renard brun.</p>', 'format' => 'notes_html'],
      'moderation_state' => 'draft',
    ])->save();
    $this->assertTrue($this->reload($article)->hasTranslation('fr'));
  }

  /**
   * Reverting one translation to a published revision goes live.
   */
  public function testRevertTranslation(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $page = $this->createPage(TRUE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
      'status' => 1,
    ])->save();
    $published_revision = (int) $page->getRevisionId();
    $fr = $this->reload($page)->getTranslation('fr');
    $fr->setNewRevision();
    $fr->setUnpublished()->save();
    $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

    $old = $storage->loadRevision($published_revision);
    assert($old instanceof NodeInterface);
    $reverted = $storage->createRevision($old->getTranslation('fr'), TRUE, FALSE);
    $this->assertSaveBlocked($reverted);
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
    $this->assertTrue($this->reload($page)->isPublished(), 'The original stays live.');
  }

  /**
   * Saves and expects the gate to refuse.
   */
  protected function assertSaveBlocked(NodeInterface $node): void {
    try {
      $node->save();
      $this->fail('The save went through.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(PublishingBlockedException::class, $e->getPrevious());
    }
  }

  /**
   * Creates a page, which has no workflow.
   */
  protected function createPage(bool $published): NodeInterface {
    return $this->createArticle('<p>Page text here.</p>', [
      'type' => 'page',
      'title' => 'Northwind page',
      'status' => (int) $published,
    ]);
  }

  /**
   * Loads the latest revision of a node, uncached.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([(int) $node->id()]);
    $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
    assert($latest instanceof NodeInterface);
    return $latest;
  }

}
