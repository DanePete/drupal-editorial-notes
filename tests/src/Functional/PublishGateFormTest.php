<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the publishing gate on the content edit form.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGateFormTest extends BrowserTestBase {

  use ContentModerationTestTrait;
  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'content_moderation', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The form explains why it will not publish, and publishes once resolved.
   */
  public function testGateOnForm(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $workflow = $this->createEditorialWorkflow();
    $type = $workflow->getTypePlugin();
    assert($type instanceof ContentModerationInterface);
    $type->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $editor = $this->drupalCreateUser([
      'access content',
      'edit any article content',
      'access editorial notes',
      'use text format notes_html',
      'use editorial transition create_new_draft',
      'use editorial transition publish',
      'view latest version',
      'view any unpublished content',
    ]);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['moderation_state' => 'draft']);
    $thread = $this->startNote($node, 'brown fox', $editor);

    $this->drupalLogin($editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->submitForm(['moderation_state[0][state]' => 'published'], 'Save');
    $this->assertSession()->pageTextContains('This content has open notes (1). Resolve them before publishing.');
    $this->assertSession()->pageTextNotContains('has been updated');

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->submitForm(['moderation_state[0][state]' => 'published'], 'Save');
    $this->assertSession()->pageTextContains('has been updated');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertTrue($storage->load((int) $node->id())?->isPublished());
  }

}
