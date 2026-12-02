<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\content_moderation\Form\EntityModerationForm;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\Exception\PublishingBlockedException;
use Drupal\editorial_notes\Hook\EntityHooks;
use Drupal\editorial_notes\Hook\PublishGateHooks;
use Drupal\editorial_notes\Plugin\Action\GatedModerationOptOutPublish;
use Drupal\editorial_notes\PublishGate;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\Tests\editorial_notes\Kernel\Fixture\GatedModerationOptOutPublishAsOnDrupal113;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the publishing gate holds however content is published.
 *
 * The edit form, REST and JSON:API validate (PublishGateTest and the
 * functional tests); these are the paths that do not.
 */
#[CoversClass(PublishGate::class)]
#[CoversClass(EntityHooks::class)]
#[CoversClass(PublishGateHooks::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGatePathsTest extends EditorialNotesKernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'editor',
    'ckeditor5',
    'node',
    'workflows',
    'content_moderation',
    'editorial_notes',
    'editorial_notes_test',
  ];

  /**
   * Someone who may publish anything, with no notes permission.
   */
  protected AccountInterface $publisher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $type = $workflow->getTypePlugin();
    assert($type instanceof ContentModerationInterface);
    $type->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $this->createContentType(['type' => 'page']);
    $permissions = [
      'use editorial transition create_new_draft',
      'use editorial transition publish',
      'use editorial transition archive',
      'use editorial transition archived_draft',
      'use editorial transition archived_published',
      'edit any page content',
      'view any unpublished content',
      'view latest version',
      'administer nodes',
    ];
    foreach ([$this->editor, $this->reviewer] as $account) {
      $role = Role::load($account->getRoles(TRUE)[0]);
      assert($role instanceof RoleInterface);
      foreach ($permissions as $permission) {
        $role->grantPermission($permission);
      }
      $role->save();
    }
    $this->publisher = $this->createUser(array_merge($permissions, ['access content', 'edit any article content']), 'acme_publisher');
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->actAs($this->editor);
  }

  /**
   * A save from code, Drush or a module meets the check before saving.
   */
  public function testSaveFromCodeIsStopped(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $thread = $this->startNote($node, 'quick', $this->editor);

    foreach ([$this->editor, User::getAnonymousUser()] as $account) {
      $this->actAs($account);
      $node->set('moderation_state', 'published');
      $this->assertSaveBlocked($node, 'This content has open notes');
      $this->assertSame('draft', $this->reload($node)->get('moderation_state')->value, 'Nothing was saved.');
    }

    // Moving between unpublished states is fine.
    $this->actAs($this->editor);
    $node = $this->reload($node);
    $node->set('moderation_state', 'draft')->save();

    // A save marked as syncing copies a decision made elsewhere.
    $node = $this->reload($node);
    $node->set('moderation_state', 'published');
    $node->setSyncing(TRUE);
    $node->save();
    $this->assertTrue($this->reload($node)->isPublished());

    // Once live, it can always be saved.
    $node = $this->reload($node);
    $node->setTitle('A fix to live content')->save();

    // On content without a workflow, the published flag is the switch.
    $page = $this->createPage(FALSE);
    $page_note = $this->startNote($page, 'text', $this->editor);
    $page->setPublished();
    $this->assertSaveBlocked($page, 'This content has open notes (1)');
    $this->manager()->setResolved($page_note, TRUE, $this->editor);
    $page->save();
    $this->assertTrue($this->reload($page)->isPublished());
    $this->assertNotNull($thread->id());
  }

  /**
   * Reverting to an older published revision goes live, without a workflow.
   */
  public function testRevertUnmoderated(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $page = $this->createPage(TRUE);
    $published_revision = (int) $page->getRevisionId();
    $page->setNewRevision();
    $page->setUnpublished()->save();
    $this->startNote($page, 'text', $this->editor);

    $page = $this->reload($page);
    $page->setPublished();
    $this->assertSaveBlocked($page, 'This content has open notes (1)');

    // "Revert" on the Revisions tab: the old revision becomes a new default.
    $old = $storage->loadRevision($published_revision);
    assert($old instanceof NodeInterface);
    $reverted = $storage->createRevision($old);
    $this->assertSaveBlocked($reverted, 'This content has open notes (1)');

    // Making the old published revision the default, without a new one.
    $old = $storage->loadRevision($published_revision);
    assert($old instanceof NodeInterface);
    $old->isDefaultRevision(TRUE);
    $this->assertSaveBlocked($old, 'This content has open notes (1)');
    $this->assertFalse($this->reload($page)->isPublished(), 'Nothing went live.');
  }

  /**
   * Reverting to a published revision goes live under Content Moderation.
   */
  public function testRevertModerated(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'published']);
    $published_revision = (int) $article->getRevisionId();
    $article = $this->reload($article);
    $article->setNewRevision();
    $article->set('moderation_state', 'archived')->save();
    $this->startNote($article, 'quick', $this->editor);

    $old = $storage->loadRevision($published_revision);
    assert($old instanceof NodeInterface);
    $reverted = $storage->createRevision($old);
    $this->assertSame('published', $reverted->get('moderation_state')->value, 'A revert carries the old state.');
    $this->assertCount(1, $reverted->validate());
    $this->assertSaveBlocked($reverted, 'This content has open notes (1)');
    $this->assertSame('archived', $this->reload($article)->get('moderation_state')->value);
  }

  /**
   * Live content stays editable; a forward draft still goes live.
   *
   * A published revision that is not the default is not live: under Content
   * Moderation every published state is a default revision state, so this is
   * checked without a workflow.
   */
  public function testWhatCountsAsLive(): void {
    // Editing the live revision of published, moderated content.
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'published']);
    $this->startNote($article, 'quick', $this->editor);
    $article = $this->reload($article);
    $article->setNewRevision();
    $article->set('title', 'A fix to live content')->set('moderation_state', 'published')->save();
    $this->assertSame('A fix to live content', $this->reload($article)->label());

    // A forward draft on top of it, then publishing that draft.
    $draft = $this->reload($article);
    $draft->setNewRevision();
    $draft->set('moderation_state', 'draft')->save();
    $draft = $this->reload($article);
    $draft->set('moderation_state', 'published');
    $this->assertSaveBlocked($draft, 'This content has open notes (1)');

    // A non-default published revision of unpublished content is not live,
    // and saving one is not going live; publishing the default still is.
    $page = $this->createPage(FALSE);
    $this->startNote($page, 'text', $this->editor);
    $page->setNewRevision();
    $page->isDefaultRevision(FALSE);
    $page->setPublished()->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([(int) $page->id()]);
    $default = $storage->load((int) $page->id());
    assert($default instanceof NodeInterface);
    $this->assertFalse($default->isPublished());
    $default->setPublished();
    $this->assertSaveBlocked($default, 'This content has open notes (1)');
  }

  /**
   * Saving an outdated copy of live content is an edit of live content.
   *
   * A copy loaded while it was the live revision and saved after a newer one
   * replaces live content with live content. A revert of live content to an
   * older revision is still a pending version, and is held back.
   */
  public function testOutdatedCopyOfLiveContent(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $page = $this->createPage(TRUE);
    $first_revision = (int) $page->getRevisionId();
    $this->startNote($page, 'text', $this->editor);

    $copy = $storage->loadUnchanged((int) $page->id());
    $other = $storage->loadUnchanged((int) $page->id());
    assert($copy instanceof NodeInterface && $other instanceof NodeInterface);
    $other->setNewRevision();
    $other->setTitle('Saved by someone else')->save();
    $copy->setNewRevision();
    $copy->setTitle('Saved from the outdated copy')->save();
    $this->assertSame('Saved from the outdated copy', $this->reload($page)->label());

    // Core's revision_default flag says the old revision was a default one,
    // so it cannot tell a revert from an outdated copy; the gate does not use
    // it.
    $older = $storage->loadRevision($first_revision);
    assert($older instanceof NodeInterface);
    $this->assertTrue((bool) $older->wasDefaultRevision());
    $this->assertSaveBlocked($storage->createRevision($older), 'This content has open notes (1)');

    // An object rebuilt from values says no revision it starts from, and is
    // judged against what is live now: an edit of live content.
    $values = $this->reload($page)->toArray();
    unset($values['vid']);
    $rebuilt = $storage->create($values);
    $rebuilt->enforceIsNew(FALSE);
    $this->assertNull($this->container->get('editorial_notes.publish_gate')->checkSave($rebuilt, $this->editor));
  }

  /**
   * A draft saved from an object loaded live is not an outdated copy later.
   *
   * The object's own save makes it hold the draft, so publishing that draft
   * from it after a live fix elsewhere is still publishing a pending version.
   */
  public function testDraftSavedFromLiveObject(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'published']);
    $this->startNote($article, 'quick', $this->editor);
    $storage->resetCache([(int) $article->id()]);
    $worker = $storage->load((int) $article->id());
    assert($worker instanceof NodeInterface);
    $worker->setNewRevision();
    $worker->setTitle('Draft from the worker')->set('moderation_state', 'draft')->save();

    $fresh = $this->reload($article);
    $fresh->set('moderation_state', 'published');
    $this->assertSaveBlocked($fresh, 'This content has open notes (1)');

    $live = $storage->loadUnchanged((int) $article->id());
    assert($live instanceof NodeInterface);
    $live->setNewRevision();
    $live->setTitle('A live fix')->set('moderation_state', 'published')->save();

    $worker->setNewRevision();
    $worker->set('moderation_state', 'published');
    $this->assertSaveBlocked($worker, 'This content has open notes (1)');
    $storage->resetCache([(int) $article->id()]);
    $default = $storage->load((int) $article->id());
    assert($default instanceof NodeInterface);
    $this->assertSame('A live fix', $default->label());
  }

  /**
   * The record of what an object holds follows its saves.
   */
  public function testOutdatedCopyRecordFollowsSaves(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    // Saved live, then outdated by someone else's live save: still a copy of
    // live content.
    $page = $this->createPage(TRUE);
    $this->startNote($page, 'text', $this->editor);
    $worker = $storage->loadUnchanged((int) $page->id());
    assert($worker instanceof NodeInterface);
    $worker->setNewRevision();
    $worker->setTitle('Worker edit')->save();
    $other = $storage->loadUnchanged((int) $page->id());
    assert($other instanceof NodeInterface);
    $other->setNewRevision();
    $other->setTitle('Another fix')->save();
    $worker->setNewRevision();
    $worker->setTitle('Worker again')->save();
    $this->assertSame('Worker again', $this->reload($page)->label());

    // An object whose revision moved while the gate was off holds a pending
    // version, whatever was recorded before.
    $page = $this->createPage(TRUE);
    $this->startNote($page, 'text', $this->editor);
    $worker = $storage->loadUnchanged((int) $page->id());
    assert($worker instanceof NodeInterface);
    $this->config('editorial_notes.settings')->set('block_publishing', FALSE)->save();
    $worker->setNewRevision();
    $worker->isDefaultRevision(FALSE);
    $worker->setTitle('Pending')->save();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $other = $storage->loadUnchanged((int) $page->id());
    assert($other instanceof NodeInterface);
    $other->setNewRevision();
    $other->setTitle('Another fix')->save();
    $worker->setNewRevision();
    $worker->isDefaultRevision(TRUE);
    $this->assertSaveBlocked($worker, 'This content has open notes (1)');
  }

  /**
   * Only an object that held a published default revision is a copy of live.
   */
  public function testOutdatedCopyMustHaveBeenLive(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    // A pending revision saved from the object, outdated later.
    $page = $this->createPage(TRUE);
    $this->startNote($page, 'text', $this->editor);
    $worker = $storage->loadUnchanged((int) $page->id());
    assert($worker instanceof NodeInterface);
    $worker->setNewRevision();
    $worker->isDefaultRevision(FALSE);
    $worker->setTitle('Pending')->save();
    $other = $storage->loadUnchanged((int) $page->id());
    assert($other instanceof NodeInterface);
    $other->setNewRevision();
    $other->setTitle('Another fix')->save();
    $worker->setNewRevision();
    $worker->isDefaultRevision(TRUE);
    $this->assertSaveBlocked($worker, 'This content has open notes (1)');

    // Loaded while unpublished, published by someone allowed to meanwhile.
    $page = $this->createPage(FALSE);
    $this->startNote($page, 'text', $this->editor);
    $worker = $storage->loadUnchanged((int) $page->id());
    assert($worker instanceof NodeInterface);
    $boss = $this->createUser([
      'access content',
      'edit any page content',
      'administer nodes',
      PublishGate::BYPASS_PERMISSION,
    ], 'acme_boss');
    $this->actAs($boss);
    $other = $storage->loadUnchanged((int) $page->id());
    assert($other instanceof NodeInterface);
    $other->setNewRevision();
    $other->setPublished()->save();
    $this->actAs($this->editor);
    $worker->setNewRevision();
    $worker->setTitle('Older text, published')->setPublished();
    $this->assertSaveBlocked($worker, 'This content has open notes (1)');
  }

  /**
   * The bypass permission, and turning the gate off, let a save through.
   */
  public function testEscapeHatches(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->startNote($node, 'quick', $this->editor);
    $boss = $this->createUser([
      'access content',
      'edit any article content',
      'use editorial transition publish',
      PublishGate::BYPASS_PERMISSION,
    ], 'acme_boss');
    $this->actAs($boss);
    $node->set('moderation_state', 'published')->save();
    $this->assertTrue($this->reload($node)->isPublished());

    $page = $this->createPage(FALSE);
    $this->startNote($page, 'text', $this->editor);
    $this->actAs($this->editor);
    $this->config('editorial_notes.settings')->set('block_publishing', FALSE)->save();
    $page->setPublished()->save();
    $this->assertTrue($this->reload($page)->isPublished());
  }

  /**
   * Content Moderation's "Change to" control validates the change.
   */
  public function testModerationControl(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $thread = $this->startNote($node, 'quick', $this->editor);

    $form_state = $this->submitModerationForm($node, 'published');
    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('new_state', $errors);
    $this->assertSame('This content has open notes (1). Resolve them before publishing.', (string) $errors['new_state']);
    $this->assertSame('draft', $this->reload($node)->get('moderation_state')->value);
    $this->assertNotNull($thread->id());

    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $thread = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $form_state = $this->submitModerationForm($node, 'published');
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame('published', $this->reload($node)->get('moderation_state')->value);
  }

  /**
   * The Publish bulk action skips content with open notes, saying why.
   */
  public function testPublishAction(): void {
    $action = $this->container->get('plugin.manager.action')->createInstance('entity:publish_action:node');
    $this->assertInstanceOf(GatedModerationOptOutPublish::class, $action, 'The action runs after Content Moderation swaps its class.');

    $page = $this->createPage(FALSE);
    $thread = $this->startNote($page, 'text', $this->editor);
    $this->assertFalse($action->access($page, $this->editor));
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $this->assertCount(1, $warnings);
    $this->assertSame('<em class="placeholder">Northwind page</em> was not published. This content has open notes (1). Resolve them before publishing.', (string) $warnings[0]);

    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->assertTrue($action->access($page, $this->editor));
    $action->execute($page);
    $this->assertTrue($this->reload($page)->isPublished());

    // Content Moderation still refuses moderated content on its own.
    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->assertFalse($action->access($article, $this->editor));
  }

  /**
   * The gated action holds when built as Drupal 11.3 builds it.
   *
   * Drupal 11.3's ModerationOptOutPublish::create() calls the constructor and
   * no setter; 11.4 builds it by autowiring. The fixture's parent is 11.3's
   * create(), so this runs 11.3's construction on every core.
   */
  public function testPublishActionBuiltAsOnDrupal113(): void {
    $definition = $this->container->get('plugin.manager.action')->getDefinition('entity:publish_action:node');
    $action = GatedModerationOptOutPublishAsOnDrupal113::create(\Drupal::getContainer(), [], 'entity:publish_action:node', $definition);
    $page = $this->createPage(FALSE);
    $thread = $this->startNote($page, 'text', $this->editor);
    $this->assertFalse($action->access($page, $this->editor), 'Open notes hold the action back.');
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $this->assertSame(['<em class="placeholder">Northwind page</em> was not published. This content has open notes (1). Resolve them before publishing.'], array_map('strval', $warnings));

    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->assertTrue($action->access($page, $this->editor), 'With the note resolved, the action may publish.');
    $action->execute($page);
    $this->assertTrue($this->reload($page)->isPublished());

    $article = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->assertFalse($action->access($article, $this->editor), 'Content Moderation still refuses moderated content.');
  }

  /**
   * Scheduler leaves scheduled content unpublished while notes are open.
   */
  public function testScheduler(): void {
    $page = $this->createPage(FALSE);
    $thread = $this->startNote($page, 'text', $this->editor);
    // Scheduler runs on cron, as nobody in particular.
    $this->actAs(User::getAnonymousUser());

    // Scheduler lists the modules implementing its hook, then calls
    // "{module}_scheduler_publishing_allowed" by name.
    $modules = [];
    $this->container->get('module_handler')->invokeAllWith('scheduler_publishing_allowed', function (callable $hook, string $module) use (&$modules): void {
      $modules[] = $module;
    });
    $this->assertContains('editorial_notes', $modules);
    $this->assertTrue(function_exists('editorial_notes_scheduler_publishing_allowed'));
    $this->assertFalse(editorial_notes_scheduler_publishing_allowed($page));
    $this->assertSame([FALSE], $this->container->get('module_handler')->invokeAll('scheduler_publishing_allowed', [$page]));

    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->assertNull(editorial_notes_scheduler_publishing_allowed($page));
    $this->config('editorial_notes.settings')->set('block_publishing', FALSE)->save();
    $this->manager()->setResolved($thread, FALSE, $this->editor);
    $this->assertNull(editorial_notes_scheduler_publishing_allowed($page));
  }

  /**
   * Someone who cannot see the notes is told how many and whom to ask.
   */
  public function testPublisherWhoCannotSeeTheNotes(): void {
    $this->actAs($this->publisher);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->startNote($node, 'quick', $this->editor);
    $this->startNote($node, 'brown', $this->reviewer);
    $node->set('moderation_state', 'published');
    $violations = $node->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('This content has open notes (2) that you cannot see. They must be resolved before it is published: ask acme_editor and northwind_reviewer, or someone allowed to publish with open notes.', (string) $violations->get(0)->getMessage());

    // Names are escaped once, when the message is shown.
    $obrien = $this->createUser(['access content', 'edit any article content', 'access editorial notes'], "Siobhán O'Brien & Co");
    $named = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->startNote($named, 'quick', $obrien);
    $named->set('moderation_state', 'published');
    $this->assertSame('This content has open notes (1) that you cannot see. They must be resolved before it is published: ask Siobhán O&#039;Brien &amp; Co, or someone allowed to publish with open notes.', (string) $named->validate()->get(0)->getMessage());

    // Seeing some of them: the rest are named, from the field they are on.
    $this->addTextField();
    $node = $this->createArticle('<p>The quick brown fox.</p>', [
      'moderation_state' => 'draft',
      'field_legal' => ['value' => '<p>Settlement terms.</p>', 'format' => 'notes_html'],
    ]);
    $this->startNote($node, 'quick', $this->editor);
    $this->startNoteOn($node, 'field_legal', 'Settlement', $this->reviewer);
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $this->editor->id()]]]);
    $this->actAs($this->editor);
    $node->set('moderation_state', 'published');
    $this->assertSame('This content has open notes (2), and you cannot see 1 of them. Resolve the ones you can, and ask northwind_reviewer about the rest, or someone allowed to publish with open notes.', (string) $node->validate()->get(0)->getMessage());
  }

  /**
   * The gate can be limited to people who can see the notes.
   */
  public function testScopeNoteUsers(): void {
    $this->config('editorial_notes.settings')->set('gate_scope', PublishGate::SCOPE_NOTE_USERS)->save();
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $this->startNote($node, 'quick', $this->editor);
    $node->set('moderation_state', 'published');

    $this->actAs($this->editor);
    $this->assertCount(1, $node->validate(), 'People who can see the notes wait for them.');
    $this->actAs($this->publisher);
    $this->assertCount(0, $node->validate(), 'People who cannot see them do not.');
    $node->save();
    $this->assertTrue($this->reload($node)->isPublished());
  }

  /**
   * Notes on a field removed from the bundle stop counting, then go.
   */
  public function testFieldRemovedFromBundle(): void {
    $this->addTextField();
    $this->addTextField('field_legal', 'Legal review', 'page');
    $page = $this->createPage(FALSE, ['field_legal' => ['value' => '<p>Page terms.</p>', 'format' => 'notes_html']]);
    $page_note = $this->startNoteOn($page, 'field_legal', 'Page terms', $this->editor);
    $article = $this->createArticle('<p>The quick brown fox.</p>', [
      'moderation_state' => 'draft',
      'field_legal' => ['value' => '<p>Article terms.</p>', 'format' => 'notes_html'],
    ]);
    $article_note = $this->startNoteOn($article, 'field_legal', 'Article terms', $this->editor);

    $field = FieldConfig::loadByName('node', 'article', 'field_legal');
    assert($field instanceof FieldConfig);
    $field->delete();

    $article = $this->reload($article);
    $this->assertSame(0, $this->manager()->countOpen($article), 'The removed field\'s notes no longer count.');
    $article->set('moderation_state', 'published')->save();
    $this->assertTrue($this->reload($article)->isPublished());

    $this->container->get('cron')->run();
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $this->assertNull($storage->load((int) $article_note->id()), 'Cron deleted the note on the removed field.');
    $this->assertNotNull($storage->load((int) $page_note->id()), 'The field lives on in the other bundle, and so do its notes.');
  }

  /**
   * Submits the moderation control as the current user.
   */
  protected function submitModerationForm(NodeInterface $node, string $state): FormStateInterface {
    $form_state = (new FormState())->setValues(['new_state' => $state, 'revision_log' => '']);
    $form_object = $this->container->get('class_resolver')->getInstanceFromDefinition(EntityModerationForm::class);
    $this->container->get('form_builder')->submitForm($form_object, $form_state, $node);
    return $form_state;
  }

  /**
   * Saves and expects the gate to refuse.
   */
  protected function assertSaveBlocked(NodeInterface $node, string $reason): void {
    try {
      $node->save();
      $this->fail('The save went through.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(PublishingBlockedException::class, $e->getPrevious());
      $this->assertStringContainsString($reason, $e->getMessage());
    }
  }

  /**
   * Creates an unmoderated page.
   *
   * @param bool $published
   *   Whether it starts published.
   * @param array<string, mixed> $values
   *   More values.
   */
  protected function createPage(bool $published, array $values = []): NodeInterface {
    $page = $this->container->get('entity_type.manager')->getStorage('node')->create($values + [
      'type' => 'page',
      'title' => 'Northwind page',
      'status' => (int) $published,
      'body' => ['value' => '<p>Page text here.</p>', 'format' => 'notes_html'],
    ]);
    $page->save();
    return $page;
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
