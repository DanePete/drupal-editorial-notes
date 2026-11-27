<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Routing\RouteMatch;
use Drupal\editorial_notes\Access\HostAccessCheck;
use Drupal\editorial_notes\Access\NoteThreadAccessControlHandler;
use Drupal\editorial_notes\NoteHosts;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests that notes follow node access grants, published or not.
 *
 * The node_access_test module gives authors view, update and delete on
 * their own nodes through a grant realm, and everyone with "node test view"
 * view only. Neither account has a permission that edits articles, so only
 * the grants decide.
 */
#[CoversClass(NoteHosts::class)]
#[CoversClass(HostAccessCheck::class)]
#[CoversClass(NoteThreadAccessControlHandler::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class NodeGrantsTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node_access_test'];

  /**
   * The author, whom the grants let update their own nodes.
   */
  protected UserInterface $author;

  /**
   * Someone the grants let view, not update.
   */
  protected UserInterface $viewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->author = $this->createUser(['access content', 'access editorial notes', 'node test view'], 'grant_author');
    $this->viewer = $this->createUser(['access content', 'access editorial notes', 'node test view'], 'grant_viewer');
  }

  /**
   * An update grant gives notes; a view grant alone does not.
   */
  public function testGrants(): void {
    foreach ([TRUE, FALSE] as $published) {
      $node = $this->createArticle('<p>The quick brown fox.</p>', [
        'uid' => $this->author->id(),
        'status' => (int) $published,
      ]);
      $label = $published ? 'published' : 'unpublished';
      $this->assertTrue($node->access('update', $this->author), "The grant lets the author edit ($label).");
      $this->assertFalse($node->access('update', $this->viewer), "The viewer cannot edit ($label).");

      $thread = $this->startNote($node, 'quick', $this->author);
      $this->assertTrue($thread->access('view', $this->author), $label);
      $this->assertTrue($thread->access('update', $this->author), $label);
      $this->assertFalse($thread->access('view', $this->viewer), $label);
      $this->assertFalse($thread->access('update', $this->viewer), $label);
      $this->assertTrue($this->routeAccess($node, $this->author), $label);
      $this->assertFalse($this->routeAccess($node, $this->viewer), $label);
      $this->assertSame([], $this->container->get('editorial_notes.mentions')->suggest($node, 'body', 'grant_viewer', $this->author), "Nobody without the grant is suggested ($label).");
    }
  }

  /**
   * Checks the notes endpoints' route access for one account.
   */
  protected function routeAccess(NodeInterface $node, UserInterface $account): bool {
    $route = new Route('/editorial-notes/{entity_type_id}/{entity_id}/{langcode}/threads');
    $route_match = new RouteMatch('editorial_notes.api.threads', $route, [], [
      'entity_type_id' => 'node',
      'entity_id' => (string) $node->id(),
      'langcode' => $node->language()->getId(),
    ]);
    return $this->container->get('editorial_notes.host_access')->access($route_match, $account)->isAllowed();
  }

}
