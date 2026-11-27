<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\Exception\PublishingBlockedException;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes\Plugin\QueueWorker\FieldNotesPurge;
use Drupal\editorial_notes\PublishGate;
use Drupal\editorial_notes\ReactionStorage;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\user\UserInterface;

/**
 * Keeps notes in step with the content, fields and people they refer to.
 */
class EntityHooks {

  public function __construct(
    protected NoteHosts $hosts,
    protected NoteManager $manager,
    protected ReactionStorage $reactions,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected Connection $database,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected QueueFactory $queueFactory,
    protected TimeInterface $time,
    protected PublishGate $gate,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_entity_base_field_info_alter().
   *
   * Puts the publishing gate on the field that publishes content: the
   * moderation state where there is one, and the published field otherwise.
   * The validator decides which applies to a given save.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface[] $fields
   *   The base field definitions.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   */
  #[Hook('entity_base_field_info_alter')]
  public function baseFieldInfoAlter(array &$fields, EntityTypeInterface $entity_type): void {
    // NoteHosts::isSupportedEntityType() reads base field definitions, which
    // are being built right now, so only the cheap checks happen here.
    if (!$entity_type instanceof ContentEntityTypeInterface) {
      return;
    }
    $candidates = ['moderation_state'];
    if ($entity_type->hasKey('published')) {
      $candidates[] = (string) $entity_type->getKey('published');
    }
    foreach ($candidates as $name) {
      if (isset($fields[$name]) && $fields[$name] instanceof BaseFieldDefinition) {
        $fields[$name]->addConstraint('EditorialNotesOpenNotes');
      }
    }
  }

  /**
   * Implements hook_entity_presave().
   *
   * The last line of the publishing gate. Forms, the moderation control, the
   * Publish action and the APIs refuse before saving and say why; this stops
   * every other save that would take content live with open notes: code,
   * Drush, and modules that publish on their own.
   *
   * @throws \Drupal\editorial_notes\Exception\PublishingBlockedException
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    if (!$entity instanceof ContentEntityInterface || $entity instanceof NoteThreadInterface || $entity instanceof NoteMessageInterface || !$this->gate->isOn()) {
      return;
    }
    // Every translation that changed is saved with the entity.
    foreach ($entity->getTranslationLanguages() as $langcode => $language) {
      $translation = $entity->getTranslation((string) $langcode);
      if (!$translation->hasTranslationChanges() && !$translation->isNewTranslation() && $langcode !== $entity->language()->getId()) {
        continue;
      }
      $reason = $this->gate->checkSave($translation, $this->currentUser);
      if ($reason !== NULL) {
        throw new PublishingBlockedException($translation, $reason);
      }
    }
  }

  /**
   * Implements hook_entity_update().
   *
   * When the language of the content's original changes, its notes move to
   * the new language code, or no edit form would show them again.
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    if (!$entity instanceof ContentEntityInterface || $entity instanceof NoteThreadInterface || $entity instanceof NoteMessageInterface) {
      return;
    }
    $original = $entity->getOriginal();
    if (!$original instanceof ContentEntityInterface || !$this->hosts->isSupportedEntityType($entity->getEntityType())) {
      return;
    }
    $from = $original->getUntranslated()->language()->getId();
    $to = $entity->getUntranslated()->language()->getId();
    if ($from !== $to) {
      $this->manager->changeHostLangcode($entity->getEntityTypeId(), (int) $entity->id(), $from, $to);
    }
  }

  /**
   * Implements hook_entity_delete().
   *
   * Notes are part of the content they are on and go with it.
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    if ($entity instanceof NoteThreadInterface || $entity instanceof NoteMessageInterface) {
      return;
    }
    if ($entity instanceof ContentEntityInterface && $this->hosts->isSupportedEntityType($entity->getEntityType())) {
      $this->manager->deleteForHost($entity->getEntityTypeId(), (int) $entity->id());
    }
  }

  /**
   * Implements hook_entity_translation_delete().
   *
   * A deleted translation takes its own notes; shared notes stay.
   */
  #[Hook('entity_translation_delete')]
  public function translationDelete(EntityInterface $translation): void {
    if ($translation instanceof ContentEntityInterface && $this->hosts->isSupportedEntityType($translation->getEntityType())) {
      $this->manager->deleteForHost($translation->getEntityTypeId(), (int) $translation->id(), $translation->language()->getId());
    }
  }

  /**
   * Implements hook_field_storage_config_delete().
   *
   * A deleted field's notes can never be shown against their text again.
   * There can be many, so they are deleted in chunks by cron.
   */
  #[Hook('field_storage_config_delete')]
  public function fieldStorageDelete(FieldStorageConfigInterface $field_storage): void {
    if ($this->hosts->isSupportedEntityType($field_storage->getTargetEntityTypeId())) {
      $this->queueFactory->get(FieldNotesPurge::QUEUE)->createItem([
        'entity_type' => $field_storage->getTargetEntityTypeId(),
        'field_name' => $field_storage->getName(),
        'before' => $this->time->getRequestTime(),
      ]);
    }
  }

  /**
   * Implements hook_field_config_delete().
   *
   * A field removed from one bundle takes its notes on that bundle's content
   * out of sight and out of the publishing gate at once (see
   * NoteHosts::noteFields()); cron then deletes them in chunks.
   */
  #[Hook('field_config_delete')]
  public function fieldConfigDelete(FieldConfigInterface $field): void {
    if ($this->hosts->isSupportedEntityType($field->getTargetEntityTypeId())) {
      $this->queueFactory->get(FieldNotesPurge::QUEUE)->createItem([
        'entity_type' => $field->getTargetEntityTypeId(),
        'field_name' => $field->getName(),
        'bundle' => $field->getTargetBundle(),
        'before' => $this->time->getRequestTime(),
      ]);
    }
  }

  /**
   * Implements hook_user_cancel().
   *
   * @param array<string, mixed> $edit
   *   The cancellation form values.
   * @param \Drupal\user\UserInterface $account
   *   The account being cancelled.
   * @param string $method
   *   The cancellation method.
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    if ($method === 'user_cancel_reassign') {
      $this->forgetUser((int) $account->id());
    }
  }

  /**
   * Implements hook_user_predelete().
   *
   * The conversation stays, so other people's replies keep their context, but
   * it no longer names the person: their notes and messages pass to the
   * anonymous account (shown as "Former user"), and their reactions and
   * mentions go.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->forgetUser((int) $account->id());
  }

  /**
   * Removes a person from every note.
   *
   * This runs as a handful of UPDATE and DELETE queries rather than loading
   * every note and message they ever wrote, which could be thousands.
   */
  protected function forgetUser(int $uid): void {
    if ($uid <= 0) {
      return;
    }
    $thread_storage = $this->entityTypeManager->getStorage('editorial_note_thread');
    $message_storage = $this->entityTypeManager->getStorage('editorial_note_message');
    assert($thread_storage instanceof SqlEntityStorageInterface && $message_storage instanceof SqlEntityStorageInterface);

    // Column and table names come from the table mapping, so this keeps
    // working if a site swaps in a storage with other names.
    foreach ([
      'editorial_note_thread' => ['uid' => 0, 'resolved_by' => NULL],
      'editorial_note_message' => ['uid' => 0],
    ] as $entity_type_id => $replacements) {
      $storage = $entity_type_id === 'editorial_note_thread' ? $thread_storage : $message_storage;
      $mapping = $storage->getTableMapping();
      $definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      foreach ($replacements as $field_name => $replacement) {
        $column = $mapping->getFieldColumnName($definitions[$field_name], 'target_id');
        $this->database->update($mapping->getFieldTableName($field_name))
          ->fields([$column => $replacement])
          ->condition($column, $uid)
          ->execute();
      }
    }
    // Mentions live in the multiple-value field's own table.
    $mapping = $message_storage->getTableMapping();
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('editorial_note_message');
    $this->database->delete($mapping->getFieldTableName('mentions'))
      ->condition($mapping->getFieldColumnName($definitions['mentions'], 'target_id'), $uid)
      ->execute();
    $this->reactions->deleteForUser($uid);

    $thread_storage->resetCache();
    $message_storage->resetCache();
    $this->cacheTagsInvalidator->invalidateTags(['editorial_note_thread_list', 'editorial_note_message_list']);
  }

}
