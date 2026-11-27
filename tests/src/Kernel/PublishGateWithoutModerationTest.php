<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Plugin\Action\GatedPublishAction;
use Drupal\editorial_notes\Plugin\Validation\Constraint\OpenNotesConstraintValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the publishing gate on a site without Content Moderation.
 */
#[CoversClass(OpenNotesConstraintValidator::class)]
#[CoversClass(GatedPublishAction::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGateWithoutModerationTest extends EditorialNotesKernelTestBase {

  /**
   * Ticking Published is blocked; already published content is not.
   */
  public function testGateWithoutModeration(): void {
    $this->assertFalse($this->container->has('content_moderation.moderation_information'));
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->actAs($this->editor);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0]);
    $this->startNote($node, 'brown fox', $this->editor);

    $node->setPublished();
    $violations = $node->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('status', $violations->get(0)->getPropertyPath());

    $node->setUnpublished();
    $this->assertCount(0, $node->validate());

    $live = $this->createArticle('<p>Live text.</p>', ['status' => 1]);
    $this->startNote($live, 'Live', $this->editor);
    $live->set('title', 'Fixed title');
    $this->assertCount(0, $live->validate(), 'Live content can always be fixed.');
  }

  /**
   * Without Content Moderation, core's Publish action is the gated one.
   */
  public function testPublishActionWithoutModeration(): void {
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $publisher = $this->createUser(['access content', 'edit any article content', 'administer nodes'], 'acme_publisher');
    $action = $this->container->get('plugin.manager.action')->createInstance('entity:publish_action:node');
    $this->assertInstanceOf(GatedPublishAction::class, $action);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0]);
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $this->assertFalse($action->access($node, $publisher));
    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->assertTrue($action->access($node, $publisher));
  }

}
