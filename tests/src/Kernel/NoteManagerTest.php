<?php

declare(strict_types=1);

// cspell:ignore שלום
namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Event\EditorialNotesEvents;
use Drupal\editorial_notes\Event\NoteMessageEvent;
use Drupal\editorial_notes\Event\NoteThreadEvent;
use Drupal\editorial_notes\Exception\NoteValidationException;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests starting, replying to, resolving and removing notes.
 */
#[CoversClass(NoteManager::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class NoteManagerTest extends EditorialNotesKernelTestBase {

  /**
   * Events seen, as [name, event].
   *
   * @var array<int, array{string, object}>
   */
  protected array $events = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([
      EditorialNotesEvents::THREAD_CREATE,
      EditorialNotesEvents::THREAD_RESOLVE,
      EditorialNotesEvents::THREAD_REOPEN,
      EditorialNotesEvents::THREAD_DELETE,
      EditorialNotesEvents::MESSAGE_CREATE,
    ] as $name) {
      $dispatcher->addListener($name, function (object $event) use ($name): void {
        $this->events[] = [$name, $event];
      });
    }
  }

  /**
   * Starting a note stores the anchor, the message and the context.
   */
  public function testCreateThread(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->editor, "  First line\r\nsecond line  ");

    $this->assertSame('node', $thread->getHostEntityTypeId());
    $this->assertSame((int) $node->id(), $thread->getHostEntityId());
    $this->assertSame('en', $thread->getHostLangcode());
    $this->assertSame('body', $thread->getFieldName());
    $this->assertSame(0, $thread->getDelta());
    $this->assertSame((int) $node->getRevisionId(), $thread->getHostRevisionId());
    $this->assertSame('brown fox', $thread->getAnchor()->exact);
    $this->assertSame('The quick ', $thread->getAnchor()->prefix);
    $this->assertSame(10, $thread->getAnchor()->start);
    $this->assertFalse($thread->isResolved());
    $this->assertFalse($thread->isDetached());
    $this->assertSame('editorialNote:' . $thread->uuid(), $thread->getMarkerName());
    $this->assertSame('brown fox', $thread->label());

    $messages = $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()];
    $this->assertCount(1, $messages);
    $message = reset($messages);
    // Line endings are normalized and the ends trimmed.
    $this->assertSame("First line\nsecond line", $message->getBody());
    $this->assertSame((int) $this->editor->id(), (int) $message->getOwnerId());
    $this->assertTrue($this->manager()->isFirstMessage($message));

    $this->assertSame([EditorialNotesEvents::THREAD_CREATE, EditorialNotesEvents::MESSAGE_CREATE], array_column($this->events(), 0));
    $message_event = $this->events()[1][1];
    assert($message_event instanceof NoteMessageEvent);
    $this->assertTrue($message_event->isFirst);
    $this->assertSame((int) $thread->id(), (int) $message_event->thread->id());
    // Starting a note does not change the content.
    $this->assertSame('<p>The quick brown fox jumps over the lazy dog.</p>', $node->get('body')->value);
  }

  /**
   * The text of a note is checked and cleaned.
   */
  public function testBodyValidation(): void {
    $manager = $this->manager();
    // Control characters go; line breaks, tabs, joiners and bidi marks stay.
    $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
    $this->assertSame("a\tb\nc {$family} \u{200F}שלום", $manager->validateBody("a\tb\u{0007}\nc {$family} \u{200F}שלום\u{0000}"));
    foreach (['', "   \n ", "\u{0007}", NULL, 12, ['text']] as $bad) {
      try {
        $manager->validateBody($bad);
        $this->fail('An empty note was accepted.');
      }
      catch (NoteValidationException $e) {
        $this->assertSame('Write something first.', $e->userMessage->getUntranslatedString());
      }
    }
    $this->config('editorial_notes.settings')->set('max_length', 100)->save();
    $this->assertSame(str_repeat('é', 100), $manager->validateBody(str_repeat('é', 100)));
    $this->expectException(NoteValidationException::class);
    $manager->validateBody(str_repeat('é', 101));
  }

  /**
   * Notes go only on formatted text fields the author can edit.
   */
  public function testFieldMustBeNotable(): void {
    $node = $this->createArticle();
    $anchor = new Anchor('Acme');
    foreach (['title', 'no_such_field', 'uid'] as $field) {
      try {
        $this->manager()->createThread($node, $field, 0, $anchor, 'Hello', [], $this->editor);
        $this->fail("A note was added to $field.");
      }
      catch (NoteValidationException $e) {
        $this->assertSame('Notes cannot be added to this field.', $e->userMessage->getUntranslatedString());
      }
    }
    // The body has one item, so delta 1 does not exist.
    $this->expectException(NoteValidationException::class);
    $this->manager()->createThread($node, 'body', 1, $anchor, 'Hello', [], $this->editor);
  }

  /**
   * Replies keep the conversation, and reopen a resolved note.
   */
  public function testReplyResolveReopen(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'lazy dog', $this->editor);
    $this->events = [];

    $this->manager()->setResolved($thread, TRUE, $this->reviewer);
    $this->assertTrue($thread->isResolved());
    $this->assertSame((int) $this->reviewer->id(), (int) $thread->getResolvedBy()?->id());
    $this->assertNotNull($thread->getResolvedTime());
    // Resolving twice changes nothing and fires nothing.
    $this->manager()->setResolved($thread, TRUE, $this->reviewer);
    $this->assertSame([EditorialNotesEvents::THREAD_RESOLVE], array_column($this->events(), 0));

    $reply = $this->manager()->addReply($thread, 'Reopening: the figure is still wrong.', [], $this->reviewer);
    $this->assertFalse($thread->isResolved(), 'Replying reopens the note.');
    $this->assertNull($thread->getResolvedBy());
    $this->assertNull($thread->getResolvedTime());
    $this->assertFalse($this->manager()->isFirstMessage($reply));
    $this->assertSame([
      EditorialNotesEvents::THREAD_RESOLVE,
      EditorialNotesEvents::THREAD_REOPEN,
      EditorialNotesEvents::MESSAGE_CREATE,
    ], array_column($this->events(), 0));
    $event = $this->events()[2][1];
    assert($event instanceof NoteMessageEvent);
    $this->assertFalse($event->isFirst);

    $this->manager()->setResolved($thread, FALSE, $this->reviewer);
    $this->assertCount(3, $this->events(), 'Reopening an open note fires nothing.');
    $this->assertSame(1, $this->manager()->countOpen($node));
    $this->assertSame(0, $this->manager()->countThreads($node, TRUE));
  }

  /**
   * Editing a message marks it edited and emails only newly mentioned people.
   */
  public function testEditMessage(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->editor, 'Draft');
    $message = $this->firstMessage($thread);
    $this->assertFalse($message->isEdited());

    $this->manager()->editMessage($message, 'Draft', [], $this->editor);
    $this->assertFalse($message->isEdited(), 'Saving the same text is not an edit.');

    $this->manager()->editMessage($message, 'Over to @northwind_reviewer', [(int) $this->reviewer->id()], $this->editor);
    $this->assertTrue($message->isEdited());
    $this->assertSame([(int) $this->reviewer->id()], $message->getMentionedUserIds());
    $this->assertCount(1, $this->getMails(['key' => 'mention', 'to' => 'reviewer@example.test']));

    // Editing again with the same mention does not email again.
    $this->manager()->editMessage($message, 'Over to @northwind_reviewer, thanks', [(int) $this->reviewer->id()], $this->editor);
    $this->assertCount(1, $this->getMails(['key' => 'mention']));
  }

  /**
   * Deleting the first message deletes the note; a reply goes alone.
   */
  public function testDelete(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->editor);
    $reply = $this->manager()->addReply($thread, 'Agreed', [], $this->reviewer);
    $this->container->get('editorial_notes.reactions')->set((int) $reply->id(), (int) $this->editor->id(), 'thumbs_up', TRUE);

    $this->assertFalse($this->manager()->deleteMessage($reply, $this->reviewer));
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('editorial_note_message')->load((int) $reply->id()));
    $this->assertSame([], $this->container->get('editorial_notes.reactions')->loadForMessages([(int) $reply->id()]), 'Reactions go with their message.');
    $this->assertNotNull($this->reloadThread($thread));

    $this->events = [];
    $this->assertTrue($this->manager()->deleteMessage($this->firstMessage($thread), $this->editor));
    $this->assertNull($this->reloadThread($thread));
    $this->assertSame([], $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()]);
    $this->assertSame([EditorialNotesEvents::THREAD_DELETE], array_column($this->events(), 0));
    $event = $this->events()[0][1];
    assert($event instanceof NoteThreadEvent);
  }

  /**
   * The editor's anchor report replaces anchors, ties them to the revision.
   */
  public function testApplyAnchors(): void {
    $node = $this->createArticle();
    $kept = $this->startNote($node, 'brown fox', $this->editor);
    $lost = $this->startNote($node, 'lazy dog', $this->editor);
    $resolved = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->setResolved($resolved, TRUE, $this->editor);
    $other_node = $this->createArticle('<p>Northwind trading</p>');
    $elsewhere = $this->startNote($other_node, 'Northwind', $this->editor);
    $changed_before = $this->mustReload($kept)->getChangedTime();

    $node->setNewRevision();
    $node->set('body', ['value' => '<p>Today the quick brown fox jumps.</p>', 'format' => 'notes_html'])->save();
    $updated = $this->manager()->applyAnchors($node, [
      (string) $kept->uuid() => [
        'field' => 'body',
        'delta' => 0,
        'anchor' => [
          'exact' => 'brown fox',
          'prefix' => 'Today the quick ',
          'suffix' => ' jumps.',
          'start' => 16,
          'end' => 25,
        ],
      ],
      (string) $lost->uuid() => ['field' => 'body', 'delta' => 0, 'detached' => TRUE],
      // Neither resolved notes nor other content's notes can be touched.
      (string) $resolved->uuid() => ['field' => 'body', 'delta' => 0, 'anchor' => ['exact' => 'Today']],
      (string) $elsewhere->uuid() => ['field' => 'body', 'delta' => 0, 'anchor' => ['exact' => 'Today']],
      'not-a-uuid' => ['field' => 'body', 'anchor' => ['exact' => 'x']],
      'bad-entry' => 'nonsense',
    ]);
    $this->assertSame(2, $updated);

    $kept = $this->mustReload($kept);
    $this->assertSame(16, $kept->getAnchor()->start);
    $this->assertSame('Today the quick ', $kept->getAnchor()->prefix);
    $this->assertFalse($kept->isDetached());
    $this->assertSame((int) $node->getRevisionId(), $kept->getHostRevisionId());
    $this->assertSame($changed_before, $kept->getChangedTime(), 'Refreshing an anchor is not activity.');

    $lost = $this->mustReload($lost);
    $this->assertTrue($lost->isDetached());
    $this->assertSame('lazy dog', $lost->getAnchor()->exact, 'A detached note keeps its last anchor.');

    $this->assertSame('quick', $this->mustReload($resolved)->getAnchor()->exact);
    $this->assertSame('Northwind', $this->mustReload($elsewhere)->getAnchor()->exact);

    // A report that moves a note to another field, or carries a bad anchor,
    // is skipped.
    $this->assertSame(0, $this->manager()->applyAnchors($node, [
      (string) $kept->uuid() => ['field' => 'title', 'delta' => 0, 'anchor' => ['exact' => 'Acme']],
      (string) $lost->uuid() => ['field' => 'body', 'delta' => 0, 'anchor' => ['exact' => '']],
    ]));
    $this->assertSame(0, $this->manager()->applyAnchors($node, 'not an array'));

    // A delta the field cannot have is skipped, not left for the database to
    // refuse after the content is saved.
    $anchor = ['exact' => 'brown fox', 'prefix' => '', 'suffix' => '', 'start' => 16, 'end' => 25];
    foreach ([1, 5000000000, -1] as $delta) {
      $this->assertSame(0, $this->manager()->applyAnchors($node, [
        (string) $kept->uuid() => ['field' => 'body', 'delta' => $delta, 'anchor' => $anchor],
      ]), "Delta $delta");
    }
    $this->assertSame(0, $this->mustReload($kept)->getDelta());
  }

  /**
   * Editing, deleting and moving fire events, for audit trails.
   */
  public function testEvents(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $reply = $this->manager()->addReply($thread, 'A reply', [], $this->editor);
    $fired = [];
    $dispatcher = $this->container->get('event_dispatcher');
    $names = [
      EditorialNotesEvents::MESSAGE_UPDATE,
      EditorialNotesEvents::MESSAGE_DELETE,
      EditorialNotesEvents::THREAD_MOVE,
    ];
    foreach ($names as $name) {
      $dispatcher->addListener($name, function (NoteMessageEvent|NoteThreadEvent $event) use ($name, &$fired): void {
        $id = $event instanceof NoteMessageEvent ? $event->message->id() : $event->thread->id();
        $fired[] = [$name, (int) $id];
      });
    }
    $this->manager()->editMessage($reply, 'An edited reply', [], $this->editor);
    $this->manager()->moveThread($thread, $node, 'body', 0, new Anchor('lazy dog'), $this->editor);
    $this->manager()->deleteMessage($reply, $this->editor);
    $this->assertSame([
      [EditorialNotesEvents::MESSAGE_UPDATE, (int) $reply->id()],
      [EditorialNotesEvents::THREAD_MOVE, (int) $thread->id()],
      [EditorialNotesEvents::MESSAGE_DELETE, (int) $reply->id()],
    ], $fired);
  }

  /**
   * Moving a note re-attaches it and clears the detached flag.
   */
  public function testMoveThread(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $thread->setDetached(TRUE)->save();
    $this->manager()->moveThread($thread, $node, 'body', 0, new Anchor('lazy dog', 'over the ', '.', 35, 43), $this->editor);
    $thread = $this->mustReload($thread);
    $this->assertSame('lazy dog', $thread->getAnchor()->exact);
    $this->assertFalse($thread->isDetached());
    $this->expectException(NoteValidationException::class);
    $this->manager()->moveThread($thread, $node, 'title', 0, new Anchor('Acme'), $this->editor);
  }

  /**
   * A note holds at most MAX_MESSAGES_PER_THREAD messages.
   */
  public function testMessageLimit(): void {
    $node = $this->createArticle();
    $thread = $this->startNote($node, 'quick', $this->editor);
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_message');
    for ($i = 1; $i < NoteManager::MAX_MESSAGES_PER_THREAD; $i++) {
      $storage->create(['thread' => $thread->id(), 'uid' => $this->editor->id(), 'body' => "Reply $i"])->save();
    }
    try {
      $this->manager()->addReply($thread, 'One too many', [], $this->editor);
      $this->fail('The message limit was not enforced.');
    }
    catch (NoteValidationException $e) {
      $this->assertStringContainsString('the most it can hold', $e->userMessage->getUntranslatedString());
    }
  }

  /**
   * A piece of content holds at most MAX_THREADS_PER_HOST notes.
   */
  public function testThreadLimit(): void {
    $node = $this->createArticle();
    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    for ($i = 0; $i < NoteManager::MAX_THREADS_PER_HOST; $i++) {
      $storage->create([
        'uid' => $this->editor->id(),
        'entity_type' => 'node',
        'entity_id' => $node->id(),
        'entity_langcode' => 'en',
        'field_name' => 'body',
        'quote' => 'fox',
        // Resolved notes count as well: they are kept until deleted.
        'resolved' => $i % 2,
      ])->save();
    }
    $this->expectException(NoteValidationException::class);
    $this->startNote($node, 'quick', $this->editor);
  }

  /**
   * Deleting content deletes its notes; purging removes old resolved ones.
   */
  public function testDeleteForHostAndPurge(): void {
    $node = $this->createArticle();
    $other = $this->createArticle('<p>Keep me</p>');
    $thread = $this->startNote($node, 'quick', $this->editor);
    $kept = $this->startNote($other, 'Keep', $this->editor);
    $node->delete();
    $this->assertNull($this->reloadThread($thread));
    $this->assertSame([], $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()]);
    $this->assertNotNull($this->reloadThread($kept));

    $old = $this->startNote($other, 'Keep', $this->editor);
    $this->manager()->setResolved($old, TRUE, $this->editor);
    $old->setChangedTime(time() - 100 * 86400)->save();
    $recent = $this->startNote($other, 'me', $this->editor);
    $this->manager()->setResolved($recent, TRUE, $this->editor);

    $this->assertSame(1, $this->manager()->purgeResolved(90 * 86400));
    $this->assertNull($this->reloadThread($old));
    $this->assertNotNull($this->reloadThread($recent));
    $this->assertNotNull($this->reloadThread($kept), 'Open notes are never purged.');
  }

  /**
   * Cron purges only when a retention period is set.
   */
  public function testCronPurge(): void {
    $node = $this->createArticle();
    $old = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->setResolved($old, TRUE, $this->editor);
    $old->setChangedTime(time() - 40 * 86400)->save();

    $this->container->get('cron')->run();
    $this->assertNotNull($this->reloadThread($old), 'Notes are kept by default.');

    $this->config('editorial_notes.settings')->set('purge_resolved_after', 30)->save();
    $this->container->get('cron')->run();
    $this->assertNull($this->reloadThread($old));
  }

  /**
   * Returns the events seen so far.
   *
   * @return array<int, array{string, object}>
   *   Events as [name, event].
   */
  protected function events(): array {
    return $this->events;
  }

  /**
   * Loads a note afresh, failing the test if it is gone.
   */
  protected function mustReload(NoteThreadInterface $thread): NoteThreadInterface {
    $fresh = $this->reloadThread($thread);
    $this->assertNotNull($fresh, 'The note still exists.');
    return $fresh;
  }

  /**
   * Loads a note afresh.
   */
  protected function reloadThread(?NoteThreadInterface $thread): ?NoteThreadInterface {
    if (!$thread) {
      return NULL;
    }
    $fresh = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id());
    return $fresh instanceof NoteThreadInterface ? $fresh : NULL;
  }

  /**
   * Returns the first message of a note.
   */
  protected function firstMessage(NoteThreadInterface $thread): NoteMessageInterface {
    $messages = $this->manager()->loadMessages([(int) $thread->id()])[(int) $thread->id()];
    $message = reset($messages);
    assert($message instanceof NoteMessageInterface);
    return $message;
  }

}
