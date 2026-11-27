<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\editorial_notes\EventSubscriber\WorkspacePublishGate;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\workspaces\Kernel\WorkspaceTestTrait;
use Drupal\workspaces\WorkspacePublishException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that notes stay with the live site, and gate workspace publishing.
 */
#[CoversClass(NoteHosts::class)]
#[CoversClass(WorkspacePublishGate::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class WorkspacesTest extends EditorialNotesKernelTestBase {

  use WorkspaceTestTrait;

  /**
   * The entity type manager, for the workspaces test trait.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->initializeWorkspacesModule();
  }

  /**
   * In a workspace, notes are not offered and live anchors are not touched.
   */
  public function testNotesStayLive(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>');
    $thread = $this->startNote($node, 'quick', $this->editor);
    $hosts = $this->container->get('editorial_notes.hosts');
    $this->assertFalse($hosts->inWorkspace());
    $this->assertTrue($thread->access('update', $this->editor));

    $this->switchToWorkspace('stage');
    $this->entityTypeManager->getAccessControlHandler('editorial_note_thread')->resetCache();
    $this->assertTrue($hosts->inWorkspace());
    $this->assertFalse($thread->access('view', $this->editor));
    $this->assertFalse($hosts->access($node, $this->editor)->isAllowed());

    // Saving the workspace's version reports anchors that must not move the
    // live note.
    $staged = $this->entityTypeManager->getStorage('node')->load((int) $node->id());
    assert($staged instanceof NodeInterface);
    $staged->set('body', ['value' => '<p>Staged: the quick brown fox.</p>', 'format' => 'notes_html'])->save();
    $this->assertSame(0, $this->manager()->applyAnchors($staged, [
      (string) $thread->uuid() => [
        'field' => 'body',
        'delta' => 0,
        'anchor' => ['exact' => 'quick', 'prefix' => 'Staged: the ', 'suffix' => '', 'start' => 12, 'end' => 17],
      ],
    ], $this->editor));
    $this->switchToLive();
    $live = $this->entityTypeManager->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id());
    assert($live instanceof NoteThreadInterface);
    $this->assertSame($thread->getAnchor()->toArray(), $live->getAnchor()->toArray());
  }

  /**
   * Publishing a workspace stops while it would take noted content live.
   */
  public function testWorkspacePublishingIsGated(): void {
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0, 'title' => 'Acme draft']);
    $thread = $this->startNote($node, 'quick', $this->editor);

    // Publishing inside the workspace publishes nothing on the site yet.
    $this->switchToWorkspace('stage');
    $staged = $this->entityTypeManager->getStorage('node')->load((int) $node->id());
    assert($staged instanceof NodeInterface);
    $staged->setPublished()->save();

    try {
      $this->workspaces['stage']->publish();
      $this->fail('The workspace was published.');
    }
    catch (WorkspacePublishException $e) {
      $this->assertSame('The workspace was not published: <em class="placeholder">Acme draft</em> has open notes. This content has open notes (1) that you cannot see. They must be resolved before it is published: ask acme_editor, or someone allowed to publish with open notes.', $e->getMessage());
    }
    $this->switchToLive();
    $live = $this->entityTypeManager->getStorage('node')->loadUnchanged((int) $node->id());
    assert($live instanceof NodeInterface);
    $this->assertFalse($live->isPublished());

    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->workspaces['stage']->publish();
    $live = $this->entityTypeManager->getStorage('node')->loadUnchanged((int) $node->id());
    assert($live instanceof NodeInterface);
    $this->assertTrue($live->isPublished());
  }

  /**
   * A workspace's edit of live content goes live like a forward draft.
   *
   * Its revision is not the live one, so publishing the workspace puts new
   * text live; open notes on the content hold it, as they hold a draft.
   */
  public function testWorkspaceEditOfLiveContent(): void {
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 1, 'title' => 'Acme live']);
    $thread = $this->startNote($node, 'quick', $this->editor);

    $this->switchToWorkspace('stage');
    $staged = $this->entityTypeManager->getStorage('node')->load((int) $node->id());
    assert($staged instanceof NodeInterface);
    $staged->setTitle('Acme live, reworded')->save();
    try {
      $this->workspaces['stage']->publish();
      $this->fail('The workspace was published.');
    }
    catch (WorkspacePublishException $e) {
      $this->assertStringContainsString('Acme live, reworded', $e->getMessage());
    }
    $this->switchToLive();
    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->workspaces['stage']->publish();
    $live = $this->entityTypeManager->getStorage('node')->loadUnchanged((int) $node->id());
    assert($live instanceof NodeInterface);
    $this->assertSame('Acme live, reworded', $live->label());
  }

}
