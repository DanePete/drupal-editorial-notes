<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\editorial_notes\Plugin\Action\GatedPublishAction;
use Drupal\editorial_notes\Plugin\Validation\Constraint\OpenNotesConstraintValidator;
use Drupal\node\NodeInterface;
use Drupal\Tests\editorial_notes\Kernel\Fixture\GatedPublishActionAsOnDrupal113;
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

  /**
   * The gated action holds however core builds action plugins.
   *
   * Drupal 11.3 builds core's Publish action through EntityActionBase's own
   * create(), which calls the constructor and no setter; 11.4 builds it by
   * autowiring. The fixture's parent is 11.3's create(), so this runs 11.3's
   * construction on every core.
   */
  public function testPublishActionBuiltAsOnDrupal113(): void {
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $publisher = $this->createUser(['access content', 'edit any article content', 'administer nodes'], 'acme_publisher');
    $definition = $this->container->get('plugin.manager.action')->getDefinition('entity:publish_action:node');
    $action = GatedPublishActionAsOnDrupal113::create(\Drupal::getContainer(), [], 'entity:publish_action:node', $definition);
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['status' => 0]);
    $thread = $this->startNote($node, 'brown fox', $this->editor);
    $this->assertFalse($action->access($node, $publisher), 'Open notes hold the action back.');
    $this->manager()->setResolved($thread, TRUE, $this->editor);
    $this->assertTrue($action->access($node, $publisher), 'With the note resolved, the action may publish.');
    $action->execute($node);
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged((int) $node->id());
    $this->assertInstanceOf(NodeInterface::class, $stored);
    $this->assertTrue($stored->isPublished(), 'The action published the content.');
  }

  /**
   * A content type that overrides Published still has the gate on its form.
   *
   * Making a content type unpublished by default stores a base field
   * override, which does not carry the base field's constraints.
   */
  public function testOverriddenPublishedField(): void {
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node');
    $definitions['status']->getConfig('article')->setDefaultValue(FALSE)->save();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->actAs($this->editor);
    $node = $this->createArticle('<p>The quick brown fox.</p>');
    $this->assertFalse($node->isPublished(), 'Unpublished by default.');
    $this->startNote($node, 'brown fox', $this->editor);
    $node->setPublished();
    $violations = $node->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('status', $violations->get(0)->getPropertyPath());
  }

}
