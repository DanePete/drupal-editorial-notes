<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\editorial_notes\Hook\PublishGateHooks;
use Drupal\editorial_notes\Plugin\Action\GatedModerationOptOutPublish;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the gate on the moderation control, the bulk action and JSON:API.
 */
#[CoversClass(PublishGateHooks::class)]
#[CoversClass(GatedModerationOptOutPublish::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGatePathsUiTest extends BrowserTestBase {

  use ContentModerationTestTrait;
  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'ckeditor5',
    'content_moderation',
    'jsonapi',
    'serialization',
    'editorial_notes',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * An editor who can publish anything.
   */
  protected UserInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article']);
    $this->drupalCreateContentType(['type' => 'page']);
    $this->createNotesFormat();
    $workflow = $this->createEditorialWorkflow();
    $type = $workflow->getTypePlugin();
    assert($type instanceof ContentModerationInterface);
    $type->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    // JSON:API builds its routes from the bundles that exist.
    $this->rebuildAll();
    $this->editor = $this->drupalCreateUser([
      'access content',
      'access content overview',
      'administer nodes',
      'edit any article content',
      'edit any page content',
      'access editorial notes',
      'use text format notes_html',
      'use editorial transition create_new_draft',
      'use editorial transition publish',
      'view latest version',
      'view any unpublished content',
      'view all revisions',
      'revert all revisions',
    ]);
    $this->drupalLogin($this->editor);
  }

  /**
   * Refuses "Change to: Published" on the moderation control.
   */
  public function testModerationControl(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft', 'title' => 'Acme draft']);
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $this->drupalGet($node->toUrl());
    $this->submitForm(['new_state' => 'published'], 'Apply');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertSession()->pageTextContains('This content has open notes (1). Resolve them before publishing.');
    $this->assertSession()->pageTextNotContains('The moderation state has been updated.');
    $this->assertSame('draft', $this->reload($node)->get('moderation_state')->value);

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $this->editor);
    $this->drupalGet($node->toUrl());
    $this->submitForm(['new_state' => 'published'], 'Apply');
    $this->assertSession()->pageTextContains('The moderation state has been updated.');
    $this->assertTrue($this->reload($node)->isPublished());
  }

  /**
   * Skips noted content in "Publish content" on the content overview.
   */
  public function testBulkPublish(): void {
    $noted = $this->createPage('Northwind noted page');
    $this->startNote($noted, 'text', $this->editor);
    $clean = $this->createPage('Acme clean page');

    $this->drupalGet('admin/content', ['query' => ['type' => 'page', 'order' => 'title', 'sort' => 'asc']]);
    // Sorted by title: the clean page first, the noted one second.
    $this->submitForm([
      'node_bulk_form[0]' => TRUE,
      'node_bulk_form[1]' => TRUE,
      'action' => 'node_publish_action',
    ], 'Apply to selected items');
    $this->assertSession()->pageTextContains('Northwind noted page was not published. This content has open notes (1). Resolve them before publishing.');
    $this->assertFalse($this->reload($noted)->isPublished());
    $this->assertTrue($this->reload($clean)->isPublished(), 'Content without open notes is published as usual.');
  }

  /**
   * Refuses "Revert" on the Revisions tab while it would go live.
   */
  public function testRevertForm(): void {
    $page = $this->createPage('Northwind reverted page');
    $page->setPublished()->save();
    $published_revision = (int) $page->getRevisionId();
    $page->setNewRevision();
    $page->setUnpublished()->save();
    $thread = $this->startNote($page, 'text', $this->editor);

    $this->drupalGet('node/' . $page->id() . '/revisions/' . $published_revision . '/revert');
    $this->submitForm([], 'Revert');
    // A form error on the form, not a failed save.
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextContains('css', '[role="alert"], .messages--error', 'This content has open notes (1). Resolve them before publishing.');
    $this->assertSession()->buttonExists('Revert');
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertSession()->pageTextNotContains('has been reverted');
    $this->assertFalse($this->reload($page)->isPublished());

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $this->editor);
    $this->drupalGet('node/' . $page->id() . '/revisions/' . $published_revision . '/revert');
    $this->submitForm([], 'Revert');
    $this->assertSession()->pageTextContains('has been reverted');
    $this->assertTrue($this->reload($page)->isPublished());
  }

  /**
   * A JSON:API request that would publish is refused with a 422.
   */
  public function testJsonApi(): void {
    $page = $this->createPage('Northwind API page');
    $thread = $this->startNote($page, 'text', $this->editor);
    $response = $this->patchStatus($page);
    $this->assertSame(422, $response->getStatusCode());
    $document = json_decode((string) $response->getBody(), TRUE);
    $this->assertSame('status: This content has open notes (1). Resolve them before publishing.', $document['errors'][0]['detail']);
    $this->assertFalse($this->reload($page)->isPublished());

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $this->editor);
    $this->assertSame(200, $this->patchStatus($page)->getStatusCode());
    $this->assertTrue($this->reload($page)->isPublished());
  }

  /**
   * Publishes a page through JSON:API, as the logged-in editor.
   */
  protected function patchStatus(NodeInterface $page): ResponseInterface {
    $cookies = $this->getSessionCookies();
    $token = (string) $this->getHttpClient()->request('GET', $this->buildUrl('/session/token'), [RequestOptions::COOKIES => $cookies])->getBody();
    return $this->getHttpClient()->request('PATCH', $this->buildUrl('/jsonapi/node/page/' . $page->uuid()), [
      RequestOptions::COOKIES => $cookies,
      RequestOptions::HEADERS => [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/vnd.api+json',
        'X-CSRF-Token' => $token,
      ],
      RequestOptions::BODY => json_encode([
        'data' => [
          'type' => 'node--page',
          'id' => $page->uuid(),
          'attributes' => ['status' => TRUE],
        ],
      ], JSON_THROW_ON_ERROR),
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
  }

  /**
   * Creates an unpublished page, which has no workflow.
   */
  protected function createPage(string $title): NodeInterface {
    return $this->createArticle('<p>Page text here.</p>', ['type' => 'page', 'title' => $title, 'status' => 0]);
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
