<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Routing\RouteMatch;
use Drupal\editorial_notes\Access\HostAccessCheck;
use Drupal\editorial_notes\Access\NoteMessageAccessControlHandler;
use Drupal\editorial_notes\Access\NoteThreadAccessControlHandler;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests who may see and change notes.
 */
#[CoversClass(NoteThreadAccessControlHandler::class)]
#[CoversClass(NoteMessageAccessControlHandler::class)]
#[CoversClass(HostAccessCheck::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class AccessTest extends EditorialNotesKernelTestBase {

  /**
   * Notes follow edit access to the content, plus the notes permission.
   */
  public function testThreadAccess(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->editor);
    $admin = $this->createUser(['administer editorial notes'], 'notes_admin');
    $anonymous = User::getAnonymousUser();

    foreach (['view', 'update'] as $operation) {
      $this->assertTrue($thread->access($operation, $this->editor), "Author: $operation");
      $this->assertTrue($thread->access($operation, $this->reviewer), "Other editor: $operation");
      $this->assertFalse($thread->access($operation, $this->noNotes), "No notes permission: $operation");
      $this->assertFalse($thread->access($operation, $this->cannotEdit), "Cannot edit the content: $operation");
      $this->assertFalse($thread->access($operation, $anonymous), "Anonymous: $operation");
    }
    // Administrators can see and delete, but replying is still for people
    // who can edit the content.
    $this->assertTrue($thread->access('view', $admin));
    $this->assertTrue($thread->access('delete', $admin));
    $this->assertFalse($thread->access('update', $admin));

    // The author may delete a note nobody else has replied to.
    $this->assertTrue($thread->access('delete', $this->editor));
    $this->assertFalse($thread->access('delete', $this->reviewer));
    $this->manager()->addReply($thread, 'Self reply', [], $this->editor);
    $this->resetAccess();
    $this->assertTrue($thread->access('delete', $this->editor), 'Own replies do not block deleting.');
    $this->manager()->addReply($thread, 'Someone else', [], $this->reviewer);
    $this->resetAccess();
    $this->assertFalse($thread->access('delete', $this->editor), 'Replies by others block deleting.');
    $this->assertTrue($thread->access('delete', $admin));

    // Unknown operations are not granted.
    $this->assertFalse($thread->access('publish', $this->editor));
    // Nothing is editable through generic entity forms or APIs.
    $this->assertFalse($thread->get('resolved')->access('edit', $admin));
  }

  /**
   * Losing edit access to the content takes notes away.
   */
  public function testAccessFollowsContent(): void {
    $own_only = $this->createUser(['access content', 'edit own article content', 'access editorial notes'], 'own_only');
    $mine = $this->createArticle('<p>Mine</p>', ['uid' => $own_only->id()]);
    $theirs = $this->createArticle('<p>Theirs</p>', ['uid' => $this->editor->id()]);
    $on_mine = $this->startNote($mine, 'Mine', $this->editor);
    $on_theirs = $this->startNote($theirs, 'Theirs', $this->editor);
    $this->assertTrue($on_mine->access('view', $own_only));
    $this->assertFalse($on_theirs->access('view', $own_only));

    // Once the content is gone, only administrators can reach the note.
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $orphan = $storage->create([
      'uid' => $this->editor->id(),
      'entity_type' => 'node',
      'entity_id' => 999,
      'entity_langcode' => 'en',
      'field_name' => 'body',
      'quote' => 'gone',
    ]);
    $orphan->save();
    assert($orphan instanceof NoteThreadInterface);
    $this->assertFalse($orphan->access('view', $this->editor));
    $this->assertTrue($orphan->access('delete', $this->createUser(['administer editorial notes'])));
  }

  /**
   * People edit only their own words; reacting follows the note.
   */
  public function testMessageAccess(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->editor);
    $reply = $this->manager()->addReply($thread, 'Reply', [], $this->reviewer);
    $admin = $this->createUser(['administer editorial notes'], 'notes_admin');

    $this->assertTrue($reply->access('view', $this->editor));
    $this->assertTrue($reply->access('react', $this->editor));
    $this->assertFalse($reply->access('react', $this->noNotes));
    $this->assertTrue($reply->access('update', $this->reviewer));
    $this->assertFalse($reply->access('update', $this->editor), 'Not someone else\'s words.');
    $this->assertFalse($reply->access('update', $admin), 'Not even an administrator\'s.');
    $this->assertTrue($reply->access('delete', $this->reviewer));
    $this->assertFalse($reply->access('delete', $this->editor));
    $this->assertTrue($reply->access('delete', $admin));
    $this->assertFalse($reply->access('view', $this->cannotEdit));

    // A message whose note is gone can only be cleaned up.
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_message');
    $stray = $storage->create(['thread' => 12345, 'uid' => $this->editor->id(), 'body' => 'Stray']);
    assert($stray instanceof NoteMessageInterface);
    $this->assertFalse($stray->access('view', $admin));
    $this->assertTrue($stray->access('delete', $admin));
    $this->assertFalse($stray->access('delete', $this->editor));
  }

  /**
   * The host route check resolves raw parameters and never errors.
   */
  public function testHostAccessCheck(): void {
    $node = $this->createArticle();
    $check = $this->container->get('editorial_notes.host_access');
    $route = new Route('/editorial-notes/{entity_type_id}/{entity_id}/{langcode}/threads');
    $match = fn (array $parameters): RouteMatch => new RouteMatch('editorial_notes.api.threads', $route, $parameters, $parameters);

    $good = ['entity_type_id' => 'node', 'entity_id' => (string) $node->id(), 'langcode' => 'en'];
    $this->assertTrue($check->access($match($good), $this->editor)->isAllowed());
    $this->assertFalse($check->access($match($good), $this->noNotes)->isAllowed());
    $this->assertFalse($check->access($match($good), $this->cannotEdit)->isAllowed());
    $this->assertSame((int) $node->id(), (int) $check->resolve($match($good))?->id());

    $bad = [
      'missing parameters' => [],
      'missing langcode' => ['entity_type_id' => 'node', 'entity_id' => (string) $node->id()],
      'unknown entity type' => ['entity_type_id' => 'no_such_type', 'entity_id' => '1', 'langcode' => 'en'],
      'config entity type' => ['entity_type_id' => 'filter_format', 'entity_id' => '1', 'langcode' => 'en'],
      'string ID' => ['entity_type_id' => 'node', 'entity_id' => 'abc', 'langcode' => 'en'],
      'leading zero' => ['entity_type_id' => 'node', 'entity_id' => '0' . $node->id(), 'langcode' => 'en'],
      'missing content' => ['entity_type_id' => 'node', 'entity_id' => '999', 'langcode' => 'en'],
      'missing translation' => ['entity_type_id' => 'node', 'entity_id' => (string) $node->id(), 'langcode' => 'fr'],
    ];
    foreach ($bad as $case => $parameters) {
      $result = $check->access($match($parameters), $this->editor);
      $this->assertTrue($result->isForbidden(), $case);
      $this->assertNull($check->resolve($match($parameters)), $case);
    }
  }

  /**
   * Clears static access caches between checks.
   */
  protected function resetAccess(): void {
    $this->container->get('entity_type.manager')->getAccessControlHandler('editorial_note_thread')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('editorial_note_message')->resetCache();
  }

}
