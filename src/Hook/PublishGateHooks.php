<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\content_moderation\Plugin\Action\ModerationOptOutPublish;
use Drupal\Core\Action\Plugin\Action\PublishAction;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Form\RevisionRevertForm;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\Plugin\Action\GatedModerationOptOutPublish;
use Drupal\editorial_notes\Plugin\Action\GatedPublishAction;
use Drupal\editorial_notes\PublishGate;
use Drupal\node\Form\NodeRevisionRevertForm;
use Drupal\node\Form\NodeRevisionRevertTranslationForm;

/**
 * Puts the publishing gate on the ways core and contrib publish content.
 *
 * The edit form, REST and JSON:API validate before they save, so the
 * validation constraint covers them. These cover the paths that do not:
 * Content Moderation's "Change to" control, the revision revert forms, the
 * Publish bulk action and Scheduler. Workspaces publishing is covered by
 * WorkspacePublishGate, and every other save by EntityHooks::entityPresave().
 */
class PublishGateHooks {

  public function __construct(
    protected PublishGate $gate,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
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
    // The other translations too: with Published shared, a published state
    // publishes them all, and the save would only fail on them.
    $reason = $this->gate->checkSave($candidate, $this->currentUser) ?? $this->gate->checkOtherTranslations($candidate, $this->currentUser);
    if ($reason !== NULL) {
      $form_state->setErrorByName('new_state', $reason);
    }
  }

  /**
   * Implements hook_form_alter().
   *
   * "Revert" on a Revisions tab saves an older revision as the new default
   * without validating it, so a revert that would put noted content live is
   * refused on the form, with the reason, rather than failing at save time.
   * Covers the node forms (whole revision and one translation) and core's
   * generic revert form used by media, blocks and terms.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $object = $form_state->getFormObject();
    if ($object instanceof NodeRevisionRevertForm || $object instanceof RevisionRevertForm) {
      $form['#validate'][] = static::class . ':validateRevert';
    }
  }

  /**
   * Refuses a revert that open notes hold back.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateRevert(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    $args = $form_state->getBuildInfo()['args'] ?? [];
    $revision = $object instanceof EntityFormInterface ? $object->getEntity() : ($args[0] ?? NULL);
    if (!$revision instanceof ContentEntityInterface) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage($revision->getEntityTypeId());
    // Build the revision the form's submit handler will save, as it does.
    $langcode = $object instanceof NodeRevisionRevertTranslationForm ? ($args[1] ?? NULL) : NULL;
    if (is_string($langcode) && $revision->hasTranslation($langcode) && $storage instanceof TranslatableRevisionableStorageInterface) {
      $candidate = $storage->createRevision($revision->getTranslation($langcode), TRUE, (bool) $form_state->getValue('revert_untranslated_fields'));
    }
    elseif ($storage instanceof RevisionableStorageInterface) {
      $candidate = $storage->createRevision($revision);
    }
    else {
      return;
    }
    // A revert can take other translations live as well: a whole revision
    // brings back every translation, and shared fields such as a shared
    // Published flag reach them all.
    $reason = $this->gate->checkSave($candidate, $this->currentUser) ?? $this->gate->checkOtherTranslations($candidate, $this->currentUser);
    if ($reason !== NULL) {
      $form_state->setError($form, $reason);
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
