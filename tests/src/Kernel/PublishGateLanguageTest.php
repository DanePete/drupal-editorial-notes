<?php

declare(strict_types=1);

// cspell:ignore lancement renard brun texte
namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\content_moderation\Form\EntityModerationForm;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Action\ActionInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\editorial_notes\Exception\PublishingBlockedException;
use Drupal\editorial_notes\Hook\PublishGateHooks;
use Drupal\editorial_notes\PublishGate;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Language\LanguageInterface;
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
      'view any unpublished content',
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
   * With Published shared, publishing the original publishes every translation.
   *
   * Core's own change check skips untranslatable fields on translations when
   * the bundle hides them, so it is run both ways.
   */
  public function testSharedPublishedStatus(): void {
    $this->shareField('page', 'status');
    foreach ([TRUE, FALSE] as $hide) {
      $this->container->get('content_translation.manager')->setBundleTranslationSettings('node', 'page', ['untranslatable_fields_hide' => $hide]);
      $page = $this->createPage(FALSE);
      $page->addTranslation('fr', [
        'title' => 'Page',
        'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
      ])->save();
      $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

      $original = $this->reload($page);
      $original->setPublished();
      $this->assertTrue($original->getTranslation('fr')->isPublished(), 'Published is shared.');
      $violations = $original->validate();
      $this->assertCount(1, $violations, $hide ? 'Hidden' : 'Shown');
      $this->assertSame('Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.', (string) $violations->get(0)->getMessage());
      $this->assertSaveBlocked($original);
      $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
    }
  }

  /**
   * A translation published from the original's object is judged too.
   */
  public function testOtherTranslationPublishedInSameSave(): void {
    $page = $this->createPage(FALSE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
      'status' => 0,
    ])->save();
    $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);
    $original = $this->reload($page);
    $original->getTranslation('fr')->setPublished();
    $this->assertSaveBlocked($original);
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
  }

  /**
   * Under Content Moderation with Published shared, the same holds.
   *
   * Each translation keeps its own moderation state, but Content Moderation
   * writes the state's published flag to the shared field, so publishing the
   * original makes a draft translation visible too.
   */
  public function testSharedPublishedStatusModerated(): void {
    $this->shareField('article', 'status');
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $article->addTranslation('fr', [
      'title' => 'Notes de lancement',
      'body' => ['value' => '<p>Le renard brun.</p>', 'format' => 'notes_html'],
      'moderation_state' => 'draft',
    ])->save();
    $this->startNote($this->reload($article)->getTranslation('fr'), 'renard', $this->editor);

    $original = $this->reload($article);
    $original->set('moderation_state', 'published');
    $violations = $original->validate();
    $messages = array_map(static fn ($violation): string => (string) $violation->getMessage(), iterator_to_array($violations));
    $this->assertContains('Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.', $messages);
    $this->assertSaveBlocked($original);
    $this->assertFalse($this->reload($article)->getTranslation('fr')->isPublished());
  }

  /**
   * The moderation control refuses on the form to publish a noted translation.
   *
   * With Published shared, moving the original into a published state also
   * publishes the French draft. The control has to say so as a form error;
   * left to the check before saving, the submit fails with an exception.
   */
  public function testSharedStatusModerationControl(): void {
    $this->shareField('article', 'status');
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $article->addTranslation('fr', [
      'title' => 'Notes de lancement',
      'body' => ['value' => '<p>Le renard brun.</p>', 'format' => 'notes_html'],
      'moderation_state' => 'draft',
    ])->save();
    $this->startNote($this->reload($article)->getTranslation('fr'), 'renard', $this->editor);

    $form_state = (new FormState())->setValues(['new_state' => 'published', 'revision_log' => '']);
    $form_object = $this->container->get('class_resolver')->getInstanceFromDefinition(EntityModerationForm::class);
    $this->container->get('form_builder')->submitForm($form_object, $form_state, $this->reload($article));
    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('new_state', $errors);
    $this->assertSame('Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.', (string) $errors['new_state']);
    $this->assertFalse($this->reload($article)->getTranslation('fr')->isPublished());
  }

  /**
   * The Publish action skips content that would publish a noted translation.
   *
   * With Published shared, publishing the original publishes the French
   * translation as well, so the action must say so before it runs rather
   * than fail at save time.
   */
  public function testSharedStatusPublishAction(): void {
    $role = Role::load($this->editor->getRoles(TRUE)[0]);
    assert($role instanceof RoleInterface);
    $role->grantPermission('administer nodes')->save();
    $this->shareField('page', 'status');
    $page = $this->createPage(FALSE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
    ])->save();
    $thread = $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

    $action = $this->container->get('plugin.manager.action')->createInstance('entity:publish_action:node');
    assert($action instanceof ActionInterface);
    $hooks = $this->container->get(PublishGateHooks::class);
    assert($hooks instanceof PublishGateHooks);
    $this->assertFalse($action->access($this->reload($page), $this->editor));
    $warnings = array_map('strval', $this->container->get('messenger')->messagesByType('warning'));
    $this->assertSame(['<em class="placeholder">Northwind page</em> was not published. Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.'], $warnings);
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
    // Scheduler asks the same question, and waits.
    $this->assertFalse($hooks->schedulerPublishingAllowed($this->reload($page)));

    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $page = $this->reload($page);
    $this->assertNull($hooks->schedulerPublishingAllowed($page));
    $this->assertTrue($action->access($page, $this->editor));
    $action->executeMultiple([$page]);
    $this->assertTrue($this->reload($page)->getTranslation('fr')->isPublished());
  }

  /**
   * Loading content with the gate on creates no translation objects.
   *
   * The gate records what each loaded object holds on every load, front end
   * included, so the record must cost no more than two numbers.
   */
  public function testLoadingCreatesNoTranslationObjects(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $ids = [];
    for ($i = 0; $i < 5; $i++) {
      $page = $this->createPage(TRUE);
      foreach (['fr', 'de'] as $langcode) {
        $page->addTranslation($langcode, ['title' => "Page $langcode", 'status' => 1]);
      }
      $page->save();
      $this->startNote($page, 'text', $this->editor);
      $ids[] = (int) $page->id();
    }
    $initialized = function (array $ids) use ($storage): int {
      $storage->resetCache($ids);
      $count = 0;
      foreach ($storage->loadMultiple($ids) as $node) {
        $translations = (new \ReflectionProperty(ContentEntityBase::class, 'translations'))->getValue($node);
        foreach ($translations as $langcode => $translation) {
          if ($langcode !== LanguageInterface::LANGCODE_DEFAULT && isset($translation['entity'])) {
            $count++;
          }
        }
      }
      return $count;
    };
    $this->config('editorial_notes.settings')->set('block_publishing', FALSE)->save();
    $without = $initialized($ids);
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->assertSame($without, $initialized($ids), 'The gate adds no translation objects to a load.');
    $this->assertSame(0, $without);
  }

  /**
   * Makes a base field shared across translations on one bundle.
   */
  protected function shareField(string $bundle, string $field_name): void {
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node');
    $definitions[$field_name]->getConfig($bundle)->setTranslatable(FALSE)->save();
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
