<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Hook\ViewsHooks;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes\Plugin\views\field\HostEntity;
use Drupal\editorial_notes\Plugin\views\field\HostFieldLabel;
use Drupal\editorial_notes\Plugin\views\field\ReplyCount;
use Drupal\editorial_notes\Views\NoteThreadViewsData;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the notes overview view and its fields.
 */
#[CoversClass(NoteThreadViewsData::class)]
#[CoversClass(HostEntity::class)]
#[CoversClass(HostFieldLabel::class)]
#[CoversClass(ReplyCount::class)]
#[CoversClass(NoteHosts::class)]
#[CoversClass(ViewsHooks::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OverviewViewTest extends EditorialNotesKernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['views', 'editorial_notes_test', 'workflows', 'content_moderation'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    // Optional config installs once Views is there.
    $this->container->get('config.installer')->installOptionalConfig();
  }

  /**
   * The view lists open notes with their content, field and replies.
   */
  public function testOverview(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['title' => 'Acme <launch>']);
    $first = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->addReply($first, 'One', [], $this->reviewer);
    $this->manager()->addReply($first, 'Two', [], $this->editor);
    $resolved = $this->startNote($node, 'brown fox', $this->reviewer);
    $this->manager()->setResolved($resolved, TRUE, $this->reviewer);
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->actAs($overseer);

    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $this->assertTrue($view->access('page_1', $overseer));
    $this->assertFalse($view->access('page_1', $this->editor), 'The overview needs its own permission.');

    $output = $this->renderOverview();
    $this->assertStringContainsString('quick', $output);
    $this->assertStringNotContainsString('brown fox', $output, 'Resolved notes are filtered out by default.');
    $this->assertStringContainsString('/node/' . $node->id() . '/edit#editorial-note-' . $first->uuid(), $output);
    $this->assertStringContainsString('Acme &lt;launch&gt;', $output, 'Titles are escaped.');
    $this->assertMatchesRegularExpression('/views-field-host-field"[^>]*>\s*Body\s*</', $output, 'The field label shows, not its machine name.');
    $this->assertMatchesRegularExpression('/views-field-reply-count[^>]*>\s*2\s*</', $output);
    $this->assertStringContainsString('acme_editor', $output);
    $this->assertStringNotContainsString('/admin/content/editorial-notes/' . $first->id() . '/delete', $output, 'Seeing every note is not deleting them.');

    // Administrators get a Delete link.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('/admin/content/editorial-notes/' . $first->id() . '/delete', $output);

    // Content the viewer can see but not edit is listed, without a link
    // into it; content they cannot see at all is not listed.
    $this->actAs($this->createUser(['view editorial notes overview', 'access content'], 'outsider'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('Acme &lt;launch&gt;', $output);
    $this->assertStringNotContainsString('/node/' . $node->id() . '/edit', $output);
    $this->actAs($this->createUser(['view editorial notes overview'], 'stranger'));
    $output = $this->renderOverview();
    $this->assertStringNotContainsString('Acme &lt;launch&gt;', $output);
    $this->assertStringNotContainsString('quick', $output);

    // Notes whose content is gone say so, to administrators.
    $node->delete();
    $orphan = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->create([
      'uid' => $this->editor->id(),
      'entity_type' => 'node',
      'entity_id' => 4242,
      'entity_langcode' => 'en',
      'field_name' => 'body',
      'quote' => 'orphaned words',
    ]);
    $orphan->save();
    $output = $this->renderOverview();
    $this->assertStringNotContainsString('orphaned words', $output, 'Only administrators see orphans.');
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'second_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('orphaned words', $output);
    $this->assertStringContainsString('Deleted content', $output);
  }

  /**
   * The overview shows nothing of notes the viewer may not see.
   */
  public function testOverviewRespectsAccess(): void {
    $this->addTextField();
    $node = $this->createArticle('<p>The quick brown fox.</p>', [
      'title' => 'Acme filing',
      'field_legal' => ['value' => '<p>Settlement is 4.2 million.</p>', 'format' => 'notes_html'],
    ]);
    $this->startNote($node, 'quick', $this->editor);
    $this->startNoteOn($node, 'field_legal', 'Settlement is 4.2 million', $this->editor);
    $draft = $this->createArticle('<p>Unannounced merger text.</p>', ['title' => 'Northwind merger', 'status' => 0]);
    $this->startNote($draft, 'Unannounced merger', $this->editor);
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $overseer->id()]]]);
    $this->actAs($overseer);

    $output = $this->renderOverview();
    $this->assertStringContainsString('quick', $output);
    $this->assertStringNotContainsString('Settlement', $output, 'A note on a field the viewer cannot see is left out.');
    $this->assertStringNotContainsString('Legal review', $output);
    $this->assertStringNotContainsString('Unannounced', $output, 'A note on content the viewer cannot see is left out.');
    $this->assertStringNotContainsString('Northwind merger', $output);
    $this->assertStringNotContainsString('name="quote"', $output, 'Searching quoted text is for administrators only.');

    // An administrator of notes sees every note, and can search them.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $output = $this->renderOverview();
    $this->assertStringContainsString('Settlement', $output);
    $this->assertStringContainsString('Unannounced', $output);
    $this->assertStringContainsString('name="quote"', $output);
  }

  /**
   * The pager counts only the notes the viewer may see.
   */
  public function testPagerCountsVisibleNotesOnly(): void {
    $this->addTextField();
    $node = $this->createArticle('<p>One two three four five six.</p>', [
      'field_legal' => ['value' => '<p>Alpha beta gamma delta epsilon.</p>', 'format' => 'notes_html'],
    ]);
    foreach (['One', 'two', 'three'] as $word) {
      $this->startNote($node, $word, $this->editor);
    }
    foreach (['Alpha', 'beta', 'gamma', 'delta', 'epsilon'] as $word) {
      $this->startNoteOn($node, 'field_legal', $word, $this->editor);
    }
    $overseer = $this->createUser(['view editorial notes overview', 'access content', 'edit any article content'], 'overseer');
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $overseer->id()]]]);
    $this->actAs($overseer);

    $pages = [];
    foreach ([0, 1] as $page) {
      $view = Views::getView('editorial_notes');
      $this->assertNotNull($view);
      $view->setDisplay('page_1');
      $view->setItemsPerPage(2);
      $view->setCurrentPage($page);
      $view->execute();
      $pages[$page] = count($view->result);
      $this->assertSame(3, (int) $view->total_rows, 'The total counts visible notes only.');
      $view->destroy();
    }
    $this->assertSame([0 => 2, 1 => 1], $pages, 'A full first page and the rest on the second: no gap where hidden notes were.');

    // An administrator of notes counts all eight.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $view->setDisplay('page_1');
    $view->setItemsPerPage(2);
    $view->execute();
    $this->assertSame(8, (int) $view->total_rows);
  }

  /**
   * The overview quotes a forward draft only to those who may read the draft.
   *
   * A note is written on the text of the latest revision, which may be a
   * draft that is not live yet. "View the notes overview" reaches content the
   * person can view but not edit: seeing the live revision is not seeing the
   * draft, which core guards with "View the latest version".
   */
  public function testForwardDraftQuotes(): void {
    $workflow = $this->createEditorialWorkflow();
    $type = $workflow->getTypePlugin();
    assert($type instanceof ContentModerationInterface);
    $type->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $node = $this->createArticle('<p>Acme opens a new office.</p>', ['moderation_state' => 'published', 'uid' => 1]);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $draft = $storage->createRevision($node, FALSE);
    $draft->set('body', [
      'value' => '<p>Acme opens a new office. Acme buys Northwind for 40 million.</p>',
      'format' => 'notes_html',
    ]);
    $draft->set('moderation_state', 'draft');
    $draft->save();
    $this->assertFalse($draft->isDefaultRevision(), 'The draft is a forward revision.');
    $this->startNote($draft, 'Acme buys Northwind', $this->editor);

    // A reader of the live page sees neither the draft's words nor a row.
    $outsider = $this->createUser(['view editorial notes overview', 'access content'], 'outsider');
    $this->actAs($outsider);
    $output = $this->renderOverview();
    $this->assertStringNotContainsString('Northwind', $output, 'Text only the draft has is not quoted to someone who cannot see the draft.');
    $this->assertStringNotContainsString('Acme launch notes', $output);

    // Someone core lets read the latest version sees the note.
    $this->actAs($this->createUser([
      'view editorial notes overview',
      'access content',
      'view latest version',
      'view any unpublished content',
    ], 'draft_reader'));
    $this->assertStringContainsString('Acme buys Northwind', $this->renderOverview());

    // "View the latest version" alone does not reach an unpublished draft.
    $this->actAs($this->createUser(['view editorial notes overview', 'access content', 'view latest version'], 'half_reader'));
    $this->assertStringNotContainsString('Northwind', $this->renderOverview());

    // So does someone who can edit the content: they see its notes anyway.
    $this->actAs($this->createUser([
      'view editorial notes overview',
      'access content',
      'edit any article content',
      'access editorial notes',
      'use editorial transition create_new_draft',
      'use editorial transition publish',
    ], 'overseer'));
    $this->assertStringContainsString('Acme buys Northwind', $this->renderOverview());

    // Once the draft is live, so is its text.
    $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
    assert($latest instanceof NodeInterface);
    $latest->set('moderation_state', 'published');
    $latest->save();
    $this->actAs($outsider);
    $this->assertStringContainsString('Acme buys Northwind', $this->renderOverview());
  }

  /**
   * A forward revision made without Content Moderation is guarded too.
   *
   * Core's revision permissions decide who may read a revision that is not
   * the live one.
   */
  public function testForwardRevisionWithoutModeration(): void {
    $node = $this->createArticle('<p>Acme opens a new office.</p>', ['uid' => 1]);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $pending = $storage->createRevision($node, FALSE);
    $pending->set('body', ['value' => '<p>Acme closes the Northwind plant.</p>', 'format' => 'notes_html']);
    $pending->save();
    $this->startNote($pending, 'Northwind plant', $this->editor);

    $this->actAs($this->createUser(['view editorial notes overview', 'access content'], 'outsider'));
    $this->assertStringNotContainsString('Northwind', $this->renderOverview());
    $this->actAs($this->createUser(['view editorial notes overview', 'access content', 'view all revisions'], 'revision_reader'));
    $this->assertStringContainsString('Northwind plant', $this->renderOverview());
  }

  /**
   * Quoted text reads as text: no box for a line break or inline image.
   */
  public function testQuoteIsReadable(): void {
    $node = $this->createArticle('<p>First line<br>second line.</p>');
    $this->manager()->createThread($node, 'body', 0, new Anchor("First line\u{FFFC}second"), 'Join these lines?', [], $this->editor);
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $output = $this->renderOverview();
    $this->assertStringNotContainsString("\u{FFFC}", $output, 'The object replacement character is not shown.');
    $this->assertMatchesRegularExpression('/views-field-quote[^>]*>\s*First line second\s*</', $output);
  }

  /**
   * Sorting by quoted text from the URL is for administrators of notes.
   *
   * The table style click-sorts on any field named in "?order=", sortable or
   * not. For someone who cannot see every note, the overview checks the
   * first ViewsHooks::MAX_CHECKED notes in the query's order; sorted by
   * quoted text, which notes make that cut depends on the text of notes they
   * cannot see, so their own note appearing or not would reveal it.
   */
  public function testQuoteClickSortIsForAdministrators(): void {
    $hidden = $this->createArticle('<p>Hidden.</p>', ['status' => 0, 'uid' => 1, 'title' => 'Northwind hidden']);
    $visible = $this->createArticle('<p>The middle of the road.</p>', ['title' => 'Acme visible']);
    $this->startNote($visible, 'middle', $this->editor);
    $this->insertNotes((int) $hidden->id(), ViewsHooks::MAX_CHECKED, 'aaa hidden');
    $this->actAs($this->createUser(['view editorial notes overview', 'access content'], 'outsider'));

    $this->assertStringContainsString('middle', $this->renderOverview(), 'The visible note is listed.');
    $this->assertStringContainsString('middle', $this->renderOverview(['order' => 'quote', 'sort' => 'asc']), 'Sorting by quoted text from the URL changes nothing for someone who cannot see every note.');
    $this->container->get('database')->update('editorial_note_thread')
      ->fields(['quote' => 'zzz hidden'])
      ->condition('entity_id', (int) $hidden->id())
      ->execute();
    $this->assertStringContainsString('middle', $this->renderOverview(['order' => 'quote', 'sort' => 'asc']));

    // An administrator of notes still sorts by quoted text.
    $this->actAs($this->createUser(['view editorial notes overview', 'administer editorial notes'], 'notes_admin'));
    $request_stack = $this->container->get('request_stack');
    $request = Request::create('/admin/content/editorial-notes', 'GET', ['order' => 'quote', 'sort' => 'desc']);
    $request->setSession($request_stack->getSession());
    $request_stack->push($request);
    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $view->setDisplay('page_1');
    $view->setItemsPerPage(1);
    $view->execute();
    $request_stack->pop();
    $first = $view->result[0]->_entity ?? NULL;
    $this->assertInstanceOf(NoteThreadInterface::class, $first);
    $this->assertSame('zzz hidden', $first->getAnchor()->exact, 'Sorted by quoted text, last first.');
  }

  /**
   * Adds many open notes to one piece of content, straight into the table.
   *
   * @param int $entity_id
   *   The node ID.
   * @param int $count
   *   How many notes.
   * @param string $quote
   *   Their quoted text.
   */
  protected function insertNotes(int $entity_id, int $count, string $quote): void {
    $database = $this->container->get('database');
    $uuid = $this->container->get('uuid');
    $row = [
      'uid' => 1,
      'entity_type' => 'node',
      'entity_id' => $entity_id,
      'entity_langcode' => 'en',
      'field_name' => 'body',
      'field_delta' => 0,
      'quote' => $quote,
      'prefix' => '',
      'suffix' => '',
      'position_start' => 0,
      'position_end' => 6,
      'detached' => 0,
      'resolved' => 0,
    ];
    // Chunks keep each statement inside every database's placeholder limit.
    foreach (array_chunk(range(1, $count), 1000) as $chunk) {
      $columns = array_merge(['uuid'], array_keys($row), ['created', 'changed']);
      $insert = $database->insert('editorial_note_thread')->fields($columns);
      foreach ($chunk as $i) {
        $insert->values(array_merge([$uuid->generate()], array_values($row), [1000 + $i, 1000 + $i]));
      }
      $insert->execute();
    }
  }

  /**
   * Renders the overview page display as the current user.
   *
   * @param array<string, string> $query
   *   Query string parameters of the request, such as a click-sort.
   */
  protected function renderOverview(array $query = []): string {
    $request_stack = $this->container->get('request_stack');
    $request = Request::create('/admin/content/editorial-notes', 'GET', $query);
    $request->setSession($request_stack->getSession());
    $request_stack->push($request);
    $view = Views::getView('editorial_notes');
    $this->assertNotNull($view);
    $build = $view->buildRenderable('page_1');
    $this->assertIsArray($build);
    $output = (string) $this->container->get('renderer')->renderInIsolation($build);
    $view->destroy();
    $request_stack->pop();
    return $output;
  }

}
