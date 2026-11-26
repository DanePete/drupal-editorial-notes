<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Database\Database;
use Drupal\editorial_notes\NoteNormalizer;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that loading notes for the panel does not grow with their number.
 */
#[CoversClass(NoteNormalizer::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class LoadPerformanceTest extends EditorialNotesKernelTestBase {

  /**
   * The number of queries does not grow with the number of notes.
   *
   * Messages and reactions are loaded in chunks of 500 to bound memory, so
   * 600 messages cost one more chunk of each (three queries: messages, their
   * mentions, and reactions) than 30 do. Nothing is queried per note.
   */
  public function testQueriesDoNotGrowWithNotes(): void {
    $small = $this->createArticle('<p>Small</p>');
    $large = $this->createArticle('<p>Large</p>');
    $this->seed($small, 10);
    $this->seed($large, 200);

    $small_run = $this->measure($small);
    $large_run = $this->measure($large);
    $this->assertSame(10, $small_run['threads']);
    $this->assertSame(200, $large_run['threads']);
    $extra_chunks = (int) ceil(600 / 500) - 1;
    $this->assertSame($small_run['queries'] + 3 * $extra_chunks, $large_run['queries'], 'Only chunking adds queries.');
    // One generous budget for slow CI machines; the build report has the
    // measured figure.
    $this->assertLessThan(5.0, $large_run['seconds']);
  }

  /**
   * Adds notes, each with two replies and a reaction, by three people.
   */
  protected function seed(NodeInterface $node, int $count): void {
    $threads = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $messages = $this->container->get('entity_type.manager')->getStorage('editorial_note_message');
    $reactions = $this->container->get('editorial_notes.reactions');
    $people = [$this->editor, $this->reviewer, $this->createUser(['access editorial notes'])];
    for ($i = 0; $i < $count; $i++) {
      $thread = $threads->create([
        'uid' => $people[$i % 3]->id(),
        'entity_type' => 'node',
        'entity_id' => $node->id(),
        'entity_langcode' => 'en',
        'field_name' => 'body',
        'quote' => "Passage $i",
      ]);
      $thread->save();
      for ($m = 0; $m < 3; $m++) {
        $message = $messages->create([
          'thread' => $thread->id(),
          'uid' => $people[($i + $m) % 3]->id(),
          'body' => "Message $m on passage $i, @" . $people[($m + 1) % 3]->getAccountName(),
          'mentions' => [$people[($m + 1) % 3]->id()],
        ]);
        $message->save();
        $reactions->set((int) $message->id(), (int) $people[$m]->id(), 'thumbs_up', TRUE);
      }
    }
  }

  /**
   * Loads and normalizes a node's notes, counting queries.
   *
   * @return array{threads: int, queries: int, seconds: float}
   *   What was measured.
   */
  protected function measure(NodeInterface $node): array {
    // Start cold, as a fresh request would.
    foreach (['editorial_note_thread', 'editorial_note_message', 'user', 'node'] as $type) {
      $this->container->get('entity_type.manager')->getStorage($type)->resetCache();
    }
    foreach (['editorial_note_thread', 'editorial_note_message'] as $type) {
      $this->container->get('entity_type.manager')->getAccessControlHandler($type)->resetCache();
    }
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $key = 'editorial_notes_' . $node->id();
    Database::startLog($key);
    $start = microtime(TRUE);
    $threads = $this->manager()->loadThreads($node);
    $data = $this->container->get('editorial_notes.normalizer')->normalizeThreads($threads, $this->editor);
    $seconds = microtime(TRUE) - $start;
    $queries = count(Database::getLog($key));
    return ['threads' => count($data), 'queries' => $queries, 'seconds' => $seconds];
  }

}
