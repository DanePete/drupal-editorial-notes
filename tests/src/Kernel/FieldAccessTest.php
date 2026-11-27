<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Access\NoteMessageAccessControlHandler;
use Drupal\editorial_notes\Access\NoteThreadAccessControlHandler;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteNormalizer;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a note is as private as the field it is on.
 *
 * A field-access module (field_permissions, or any
 * hook_entity_field_access()) restricts a "Legal review" field to one person
 * here. Nobody else may see or change the notes on it, through any path.
 */
#[CoversClass(NoteHosts::class)]
#[CoversClass(NoteThreadAccessControlHandler::class)]
#[CoversClass(NoteMessageAccessControlHandler::class)]
#[CoversClass(NoteManager::class)]
#[CoversClass(NoteNormalizer::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class FieldAccessTest extends EditorialNotesKernelTestBase {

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
    'editorial_notes',
    'editorial_notes_test',
  ];

  /**
   * The article, with a body and a legal field.
   */
  protected NodeInterface $node;

  /**
   * The note on the legal field.
   */
  protected NoteThreadInterface $legal;

  /**
   * The note on the body.
   */
  protected NoteThreadInterface $body;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->addTextField();
    $this->node = $this->createArticle('<p>The quick brown fox.</p>', [
      'field_legal' => ['value' => '<p>Settlement is 4.2 million.</p>', 'format' => 'notes_html'],
    ]);
    $this->legal = $this->startNoteOn($this->node, 'field_legal', 'Settlement is 4.2 million', $this->editor);
    $this->body = $this->startNote($this->node, 'quick', $this->editor);
  }

  /**
   * Hides the legal field from the reviewer, for viewing or editing.
   */
  protected function restrict(string $operation, string $key = 'field_legal'): void {
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, [$key => [$operation => [(int) $this->reviewer->id()]]]);
    $this->container->get('entity_type.manager')->getAccessControlHandler('editorial_note_thread')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('editorial_note_message')->resetCache();
  }

  /**
   * Without view access to the field, nothing of its notes is reachable.
   */
  public function testNoViewAccess(): void {
    $this->assertTrue($this->legal->access('view', $this->reviewer), 'Before the restriction.');
    $this->restrict('view');

    $this->assertFalse($this->legal->access('view', $this->reviewer));
    $this->assertFalse($this->legal->access('update', $this->reviewer));
    $this->assertFalse($this->legal->access('delete', $this->reviewer));
    $message = $this->firstMessage($this->legal);
    foreach (['view', 'react', 'update', 'delete'] as $operation) {
      $this->assertFalse($message->access($operation, $this->reviewer), "Message: $operation");
    }
    // The body's note is unaffected, and the author keeps everything.
    $this->assertTrue($this->body->access('update', $this->reviewer));
    $this->assertTrue($this->legal->access('update', $this->editor));

    // The panel's list and counts leave the note out.
    $manager = $this->manager();
    $this->assertSame([(int) $this->body->id()], array_keys($manager->loadThreads($this->node, FALSE, 0, $this->reviewer)));
    $this->assertSame(1, $manager->countThreads($this->node, FALSE, $this->reviewer));
    $this->assertSame(2, $manager->countThreads($this->node, FALSE, $this->editor));
    $this->assertSame(2, $manager->countOpen($this->node), 'The gate still counts every note.');

    // What the threads endpoint serves carries no trace of the legal text.
    $normalized = $this->container->get('editorial_notes.normalizer')->normalizeThreads($manager->loadThreads($this->node, FALSE, 0, $this->reviewer), $this->reviewer);
    $encoded = json_encode($normalized, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('Settlement', $encoded);
    $this->assertStringNotContainsString('counsel', $encoded);
    $this->assertStringNotContainsString('field_legal', $encoded);
  }

  /**
   * View access without edit access shows the note, read-only.
   */
  public function testViewWithoutEditAccess(): void {
    $this->restrict('edit');
    $this->assertTrue($this->legal->access('view', $this->reviewer));
    $this->assertFalse($this->legal->access('update', $this->reviewer));
    $message = $this->firstMessage($this->legal);
    $this->assertTrue($message->access('view', $this->reviewer));
    $this->assertFalse($message->access('react', $this->reviewer));
    $normalized = $this->container->get('editorial_notes.normalizer')->normalizeThreads([(int) $this->legal->id() => $this->legal], $this->reviewer);
    $this->assertSame(['reply' => FALSE, 'resolve' => FALSE, 'move' => FALSE, 'delete' => FALSE], $normalized[0]['can']);
  }

  /**
   * The edit form's anchor report cannot move notes on fields one cannot edit.
   */
  public function testAnchorReportRespectsFieldAccess(): void {
    $this->restrict('edit');
    $report = [];
    foreach ([$this->legal, $this->body] as $thread) {
      $report[(string) $thread->uuid()] = [
        'field' => $thread->getFieldName(),
        'delta' => 0,
        'anchor' => ['exact' => 'moved', 'prefix' => '', 'suffix' => '', 'start' => 0, 'end' => 5],
      ];
    }
    $this->assertSame(1, $this->manager()->applyAnchors($this->node, $report, $this->reviewer));
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $legal = $storage->loadUnchanged((int) $this->legal->id());
    $body = $storage->loadUnchanged((int) $this->body->id());
    assert($legal instanceof NoteThreadInterface && $body instanceof NoteThreadInterface);
    $this->assertSame('Settlement is 4.2 million', $legal->getAnchor()->exact);
    $this->assertSame('moved', $body->getAnchor()->exact);
  }

  /**
   * Starting or moving a note onto a field takes edit access to it.
   */
  public function testCreateAndMoveNeedEditAccess(): void {
    $this->restrict('edit');
    try {
      $this->startNoteOn($this->node, 'field_legal', 'Settlement', $this->reviewer);
      $this->fail('A note was started on a read-only field.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('Notes cannot be added to this field.', $e->getMessage());
    }
  }

  /**
   * Restricting one translation's field leaves the other translations alone.
   */
  public function testTranslationScopedRestriction(): void {
    // The article is in English; a restriction on the French field does not
    // touch it.
    $this->restrict('view', 'field_legal:fr');
    $this->assertTrue($this->legal->access('view', $this->reviewer));
    $this->restrict('view', 'field_legal:en');
    $this->assertFalse($this->legal->access('view', $this->reviewer));
  }

  /**
   * Returns a note's first message.
   */
  protected function firstMessage(NoteThreadInterface $thread): NoteMessageInterface {
    $messages = $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()];
    $message = reset($messages);
    assert($message !== FALSE);
    return $message;
  }

}
