<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Plugin\Validation\Constraint\OpenNotesConstraintValidator;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that open notes can stop content going live.
 */
#[CoversClass(OpenNotesConstraintValidator::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGateTest extends EditorialNotesKernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['workflows', 'content_moderation'];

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
    // Moderation transitions need their own permissions.
    foreach ([$this->editor, $this->reviewer] as $account) {
      $role = Role::load($account->getRoles(TRUE)[0]);
      assert($role instanceof RoleInterface);
      foreach ([
        'use editorial transition create_new_draft',
        'use editorial transition publish',
        'use editorial transition archive',
        'edit any page content',
      ] as $permission) {
        $role->grantPermission($permission);
      }
      $role->save();
    }
    $this->actAs($this->editor);
  }

  /**
   * The gate is off by default.
   */
  public function testOffByDefault(): void {
    $node = $this->createModerated('draft');
    $this->startNote($node, 'quick', $this->editor);
    $node->set('moderation_state', 'published');
    $this->assertCount(0, $node->validate());
  }

  /**
   * Draft to published is blocked while notes are open.
   */
  public function testModeratedPublishBlocked(): void {
    $this->gateOn();
    $node = $this->createModerated('draft');
    $thread = $this->startNote($node, 'quick', $this->editor);
    $second = $this->startNote($node, 'lazy dog', $this->editor);

    $node->set('moderation_state', 'published');
    $violations = $node->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('moderation_state', $violations->get(0)->getPropertyPath());
    $this->assertSame('This content has open notes (2). Resolve them before publishing.', (string) $violations->get(0)->getMessage());

    // Saving as another draft is fine.
    $node->set('moderation_state', 'draft');
    $this->assertCount(0, $node->validate());

    // Resolved notes do not block.
    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $node->set('moderation_state', 'published');
    $this->assertCount(1, $node->validate());
    $this->manager()->setResolved($second, TRUE, $this->editor);
    $this->assertCount(0, $node->validate());
  }

  /**
   * People with the bypass permission can publish anyway.
   */
  public function testBypassPermission(): void {
    $this->gateOn();
    $node = $this->createModerated('draft');
    $this->startNote($node, 'quick', $this->editor);
    $boss = $this->createUser([
      'access content',
      'edit any article content',
      'use editorial transition publish',
      'publish with open editorial notes',
    ], 'acme_boss');
    $this->actAs($boss);
    $node->set('moderation_state', 'published');
    $this->assertCount(0, $node->validate());
  }

  /**
   * Live content can always be saved: fixes must never wait on a review.
   */
  public function testPublishedToPublishedAllowed(): void {
    $this->gateOn();
    $node = $this->createModerated('published');
    $this->startNote($node, 'quick', $this->editor);
    $node->setNewRevision();
    $node->set('moderation_state', 'published');
    $this->assertCount(0, $node->validate());
  }

  /**
   * Publishing a draft on top of live content is going live.
   */
  public function testForwardDraftPublishBlocked(): void {
    $this->gateOn();
    $node = $this->createModerated('published');
    $node->setNewRevision();
    $node->set('moderation_state', 'draft')->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
    assert($latest instanceof NodeInterface);
    $this->startNote($latest, 'quick', $this->editor);
    $latest->setNewRevision();
    $latest->set('moderation_state', 'published');
    $this->assertCount(1, $latest->validate());
  }

  /**
   * Without a workflow, ticking Published is the switch.
   */
  public function testUnmoderatedContent(): void {
    $this->gateOn();
    $page = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'page',
      'title' => 'Northwind page',
      'status' => 0,
      'body' => ['value' => '<p>Page text here.</p>', 'format' => 'notes_html'],
    ]);
    $page->save();
    $this->startNote($page, 'text', $this->editor);

    $page->setPublished();
    $violations = $page->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('status', $violations->get(0)->getPropertyPath());

    // Saving it unpublished is fine; once live, edits are fine too.
    $page->setUnpublished();
    $this->assertCount(0, $page->validate());
    $this->config('editorial_notes.settings')->set('block_publishing', FALSE)->save();
    $page->setPublished()->save();
    $this->gateOn();
    $page->set('title', 'Northwind page, fixed');
    $this->assertCount(0, $page->validate());
  }

  /**
   * Turns the gate on.
   */
  protected function gateOn(): void {
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
  }

  /**
   * Creates a moderated article in a state.
   */
  protected function createModerated(string $state): NodeInterface {
    return $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p>', ['moderation_state' => $state]);
  }

}
