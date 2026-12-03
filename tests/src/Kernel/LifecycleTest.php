<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Flood\DatabaseBackend;
use Drupal\editor\Entity\Editor;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Hook\EditorialNotesHooks;
use Drupal\editorial_notes\Hook\EntityHooks;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes\Notifier;
use Drupal\editorial_notes\Plugin\QueueWorker\FieldNotesPurge;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests notes following deleted people and fields, and uninstalling.
 */
#[CoversClass(EntityHooks::class)]
#[CoversClass(EditorialNotesHooks::class)]
#[CoversClass(FieldNotesPurge::class)]
#[CoversClass(Notifier::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class LifecycleTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Uses the flood backend sites use, which keeps entries in the database,
   * instead of kernel tests' in-memory one, which a container rebuild empties.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('flood', DatabaseBackend::class)
      ->addArgument(new Reference('database'))
      ->addArgument(new Reference('request_stack'))
      ->addArgument(new Reference('datetime.time'));
  }

  /**
   * A deleted person's words stay, without their name, mentions or reactions.
   */
  public function testUserDeleted(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->reviewer, '@acme_editor over to you', [(int) $this->editor->id()]);
    $reply = $this->manager()->addReply($thread, 'On it, @northwind_reviewer', [(int) $this->reviewer->id()], $this->editor);
    $this->manager()->setResolved($thread, TRUE, $this->reviewer);
    $this->container->get('editorial_notes.reactions')->set((int) $reply->id(), (int) $this->reviewer->id(), 'heart', TRUE);
    $this->container->get('editorial_notes.reactions')->set((int) $reply->id(), (int) $this->editor->id(), 'check', TRUE);

    $this->reviewer->delete();

    $thread = $this->reload('editorial_note_thread', $thread->id());
    assert($thread instanceof NoteThreadInterface);
    $this->assertSame(0, (int) $thread->getOwnerId());
    $this->assertNull($thread->getResolvedBy());
    $this->assertTrue($thread->isResolved(), 'The note stays resolved.');
    $reply = $this->reload('editorial_note_message', $reply->id());
    assert($reply instanceof NoteMessageInterface);
    $this->assertSame([], $reply->getMentionedUserIds());
    $this->assertSame('On it, @northwind_reviewer', $reply->getBody(), 'The words stay.');
    $this->assertSame(['check' => [(int) $this->editor->id()]], $this->container->get('editorial_notes.reactions')->loadForMessages([(int) $reply->id()])[(int) $reply->id()]);
    $messages = $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()];
    $first = reset($messages);
    assert($first instanceof NoteMessageInterface);
    $this->assertSame(0, (int) $first->getOwnerId());
    $this->assertSame([(int) $this->editor->id()], $first->getMentionedUserIds(), 'Other people stay mentioned.');
  }

  /**
   * Cancelling an account and handing its content to anonymous does the same.
   */
  public function testUserCancelReassign(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->reviewer);
    $this->container->get('module_handler')->invokeAll('user_cancel', [[], $this->reviewer, 'user_cancel_reassign']);
    $this->assertSame(0, (int) $this->reload('editorial_note_thread', $thread->id())?->getOwnerId());

    $other = $this->startNote($node, 'lazy', $this->editor);
    $this->container->get('module_handler')->invokeAll('user_cancel', [[], $this->editor, 'user_cancel_block']);
    $this->assertSame((int) $this->editor->id(), (int) $this->reload('editorial_note_thread', $other->id())?->getOwnerId(), 'Blocking keeps the author.');
  }

  /**
   * A deleted field's notes are deleted by cron, sparing a re-created field.
   */
  public function testFieldStorageDeleted(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_summary',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Summary',
    ])->save();
    $node = $this->createArticle('<p>Body text</p>', [
      'field_summary' => ['value' => '<p>Summary text</p>', 'format' => 'notes_html'],
    ]);
    $on_summary = $this->manager()->createThread($node, 'field_summary', 0, new Anchor('Summary'), 'Too long', [], $this->editor);
    $on_body = $this->startNote($node, 'Body', $this->editor);

    FieldStorageConfig::loadByName('node', 'field_summary')?->delete();
    $queue = $this->container->get('queue')->get(FieldNotesPurge::QUEUE);
    // One for the field leaving the article bundle, one for the storage.
    $this->assertSame(2, $queue->numberOfItems());
    // Pretend the field was re-created and noted before cron ran.
    $later = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->create([
      'uid' => $this->editor->id(),
      'entity_type' => 'node',
      'entity_id' => $node->id(),
      'entity_langcode' => 'en',
      'field_name' => 'field_summary',
      'quote' => 'new',
      'created' => time() + 10,
    ]);
    $later->save();

    $this->container->get('cron')->run();
    $this->assertNull($this->reload('editorial_note_thread', $on_summary->id()));
    $this->assertNotNull($this->reload('editorial_note_thread', $on_body->id()));
    $this->assertNotNull($this->reload('editorial_note_thread', $later->id()));
    $this->assertSame(0, $queue->numberOfItems());
  }

  /**
   * Uninstalling removes the button, the tables, the config and the queue.
   */
  public function testUninstall(): void {
    $node = $this->createArticle();
    // A mention sends an email, which the mail limit counts in the flood
    // table, and fills the mention directory's cache.
    $this->assertNotEmpty($this->container->get('editorial_notes.mention_directory')->entries());
    $thread = $this->startNote($node, 'quick', $this->editor, '@northwind_reviewer please check', [(int) $this->reviewer->id()]);
    $this->assertCount(1, $this->getMails(['id' => 'editorial_notes_mention']));
    $database = $this->container->get('database');
    $this->assertSame(1, $this->floodRows(), 'The email was counted.');
    // Notes are content: Drupal asks for them to be deleted first.
    $this->manager()->deleteThread($thread, $this->editor);
    $editor = Editor::load('notes_html');
    $this->assertContains(EditorialNotesHooks::TOOLBAR_ITEM, $editor?->getSettings()['toolbar']['items']);
    $this->container->get('queue')->get(FieldNotesPurge::QUEUE)->createItem([
      'entity_type' => 'node',
      'field_name' => 'x',
      'before' => 0,
    ]);

    $this->container->get('module_installer')->uninstall(['editorial_notes']);

    $editor = Editor::load('notes_html');
    $this->assertSame(['bold', 'italic', 'link', '|', 'sourceEditing'], $editor?->getSettings()['toolbar']['items']);
    $schema = $this->container->get('database')->schema();
    $tables = [
      'editorial_note_thread',
      'editorial_note_message',
      'editorial_note_message__mentions',
      'editorial_notes_reaction',
    ];
    foreach ($tables as $table) {
      $this->assertFalse($schema->tableExists($table), "$table is gone.");
    }
    $this->assertTrue($this->config('editorial_notes.settings')->isNew());
    $this->assertSame(0, $this->container->get('queue')->get(FieldNotesPurge::QUEUE)->numberOfItems());
    $this->assertSame(0, $this->floodRows(), 'The mail limit\'s flood entries are gone.');
    $this->assertFalse($this->container->get('cache.default')->get('editorial_notes:mention_directory'), 'The mention directory is no longer cached.');
    $this->assertTrue($database->schema()->tableExists('flood'), 'Other modules\' flood entries stay.');
  }

  /**
   * Counts the flood entries of the note mail limit.
   */
  protected function floodRows(): int {
    $database = $this->container->get('database');
    if (!$database->schema()->tableExists('flood')) {
      return 0;
    }
    return (int) $database->select('flood', 'f')
      ->condition('f.event', Notifier::FLOOD_EVENT)
      ->countQuery()
      ->execute()
      ?->fetchField();
  }

  /**
   * Loads an entity afresh.
   */
  protected function reload(string $entity_type_id, int|string|null $id): mixed {
    return $this->container->get('entity_type.manager')->getStorage($entity_type_id)->loadUnchanged((int) $id);
  }

}
