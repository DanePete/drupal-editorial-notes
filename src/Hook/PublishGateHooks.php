<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\content_moderation\Plugin\Action\ModerationOptOutPublish;
use Drupal\Core\Action\Plugin\Action\PublishAction;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\Plugin\Action\GatedModerationOptOutPublish;
use Drupal\editorial_notes\Plugin\Action\GatedPublishAction;
use Drupal\editorial_notes\PublishGate;

/**
 * Puts the publishing gate on the ways core and contrib publish content.
 *
 * The edit form, REST and JSON:API validate before they save, so the
 * validation constraint covers them. These cover the paths that do not:
 * Content Moderation's "Change to" control, the Publish bulk action and
 * Scheduler. Workspaces publishing is covered by WorkspacePublishGate, and
 * every other save by EntityHooks::entityPresave().
 */
class PublishGateHooks {

  public function __construct(
    protected PublishGate $gate,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_action_info_alter().
   *
   * Runs after Content Moderation, which swaps the Publish action for its
   * own class first. A class some other module put in place is left alone:
   * the check before saving still stops it.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The action plugin definitions.
   */
  #[Hook('action_info_alter', order: Order::Last)]
  public function actionInfoAlter(array &$definitions): void {
    foreach ($definitions as &$definition) {
      if (($definition['id'] ?? NULL) !== 'entity:publish_action') {
        continue;
      }
      $class = $definition['class'] ?? NULL;
      if ($class === PublishAction::class) {
        $definition['class'] = GatedPublishAction::class;
      }
      elseif ($class === ModerationOptOutPublish::class) {
        $definition['class'] = GatedModerationOptOutPublish::class;
      }
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for the moderation control.
   *
   * Core's "Change to" control on the latest version of moderated content
   * saves without validating, so it gets the gate's check here.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_content_moderation_entity_moderation_form_alter')]
  public function moderationFormAlter(array &$form, FormStateInterface $form_state): void {
    if (isset($form['new_state'])) {
      // A service callback, so a cached form never serializes this object.
      $form['#validate'][] = static::class . ':validateModerationForm';
    }
  }

  /**
   * Refuses a moderation state change that open notes hold back.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateModerationForm(array &$form, FormStateInterface $form_state): void {
    $entity = $form_state->get('entity');
    $new_state = $form_state->getValue('new_state');
    if (!$entity instanceof ContentEntityInterface || !is_string($new_state) || !$entity->hasField('moderation_state')) {
      return;
    }
    // Try the change on a copy, as the form's submit handler would make it.
    $candidate = clone $entity;
    $candidate->set('moderation_state', $new_state);
    $reason = $this->gate->checkSave($candidate, $this->currentUser);
    if ($reason !== NULL) {
      $form_state->setErrorByName('new_state', $reason);
    }
  }

  /**
   * Implements hook_scheduler_publishing_allowed().
   *
   * Scheduler (2.x) asks this before it publishes scheduled content, on cron
   * and when content with a past date is saved. While notes are open it
   * leaves the content unpublished and tries again on the next cron run.
   * Cron runs as nobody in particular, so the "Publish with open notes"
   * permission of whoever scheduled it does not apply.
   *
   * Scheduler calls the procedural function by name, so the module also
   * defines editorial_notes_scheduler_publishing_allowed(), which calls this.
   */
  #[Hook('scheduler_publishing_allowed')]
  public function schedulerPublishingAllowed(EntityInterface $entity): ?bool {
    if (!$entity instanceof ContentEntityInterface) {
      return NULL;
    }
    return $this->gate->checkPublish($entity, $this->currentUser) === NULL ? NULL : FALSE;
  }

}
