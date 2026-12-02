<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Entity;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\Access\NoteThreadAccessControlHandler;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Form\NoteThreadDeleteForm;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes\Views\NoteThreadViewsData;
use Drupal\user\EntityOwnerTrait;
use Drupal\user\UserInterface;

/**
 * A note attached to a passage of a formatted text field.
 *
 * The entity type is internal: it is only read and written through the
 * notes panel's endpoints and the module's services, which apply the rules
 * (host access, mentions, events) that a generic REST or JSON:API write would
 * skip.
 */
#[ContentEntityType(
  id: 'editorial_note_thread',
  label: new TranslatableMarkup('Editorial note'),
  label_collection: new TranslatableMarkup('Editorial notes'),
  label_singular: new TranslatableMarkup('editorial note'),
  label_plural: new TranslatableMarkup('editorial notes'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
    'uid' => 'uid',
  ],
  handlers: [
    'storage_schema' => NoteThreadStorageSchema::class,
    'access' => NoteThreadAccessControlHandler::class,
    'views_data' => NoteThreadViewsData::class,
    'form' => [
      'delete' => NoteThreadDeleteForm::class,
    ],
  ],
  links: [
    'delete-form' => '/admin/content/editorial-notes/{editorial_note_thread}/delete',
  ],
  admin_permission: 'administer editorial notes',
  base_table: 'editorial_note_thread',
  internal: TRUE,
  // Who may see a note depends on the person, not just their permissions:
  // edit access to the content and view access to its field.
  list_cache_contexts: ['user'],
  label_count: [
    'singular' => '@count editorial note',
    'plural' => '@count editorial notes',
  ],
)]
class NoteThread extends ContentEntityBase implements NoteThreadInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    assert($fields['uid'] instanceof BaseFieldDefinition);
    $fields['uid']
      ->setLabel(new TranslatableMarkup('Started by'))
      ->setDescription(new TranslatableMarkup('The person who started the note.'));

    $fields['entity_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Content entity type'))
      ->setDescription(new TranslatableMarkup('The entity type of the content the note is on.'))
      ->setRequired(TRUE)
      ->setSetting('is_ascii', TRUE)
      ->setSetting('max_length', EntityTypeInterface::ID_MAX_LENGTH);

    $fields['entity_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Content ID'))
      ->setDescription(new TranslatableMarkup('The ID of the content the note is on.'))
      ->setRequired(TRUE)
      ->setSetting('unsigned', TRUE);

    $fields['entity_langcode'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Translation'))
      ->setDescription(new TranslatableMarkup('The translation the note belongs to, or "zxx" when every translation shares the field.'))
      ->setRequired(TRUE)
      ->setSetting('is_ascii', TRUE)
      ->setSetting('max_length', 12);

    $fields['field_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Field'))
      ->setDescription(new TranslatableMarkup('The machine name of the field the note is on.'))
      ->setRequired(TRUE)
      ->setSetting('is_ascii', TRUE)
      // Configurable field names stop at 32 characters; base fields, such as a
      // taxonomy term's description, are not bound by that, so allow more.
      ->setSetting('max_length', 64);

    $fields['field_delta'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Field item'))
      ->setDescription(new TranslatableMarkup('Which item of a multiple-value field the note is on, counting from 0.'))
      ->setRequired(TRUE)
      ->setDefaultValue(0)
      ->setSetting('unsigned', TRUE);

    $fields['revision_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Content revision'))
      ->setDescription(new TranslatableMarkup('The revision whose text the anchor was last saved against.'))
      ->setSetting('unsigned', TRUE);

    $fields['quote'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Quoted text'))
      ->setDescription(new TranslatableMarkup('The passage the note is attached to.'))
      ->setRequired(TRUE);

    $fields['prefix'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Text before'))
      ->setDescription(new TranslatableMarkup('A little of the text just before the passage, used to find it again.'))
      ->setDefaultValue('')
      ->setSetting('max_length', Anchor::MAX_CONTEXT_LENGTH);

    $fields['suffix'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Text after'))
      ->setDescription(new TranslatableMarkup('A little of the text just after the passage, used to find it again.'))
      ->setDefaultValue('')
      ->setSetting('max_length', Anchor::MAX_CONTEXT_LENGTH);

    $fields['position_start'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Start offset'))
      ->setDefaultValue(0)
      ->setSetting('unsigned', TRUE);

    $fields['position_end'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('End offset'))
      ->setDefaultValue(0)
      ->setSetting('unsigned', TRUE);

    $fields['detached'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Detached'))
      ->setDescription(new TranslatableMarkup('Whether the editor could no longer find the quoted text when the content was last saved.'))
      ->setDefaultValue(FALSE);

    $fields['resolved'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Resolved'))
      ->setDefaultValue(FALSE)
      ->setSetting('on_label', new TranslatableMarkup('Resolved'))
      ->setSetting('off_label', new TranslatableMarkup('Open'));

    $fields['resolved_by'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Resolved by'))
      ->setSetting('target_type', 'user');

    $fields['resolved_time'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Resolved on'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Started on'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Last activity'))
      ->setDescription(new TranslatableMarkup('When the note was last replied to, resolved or reopened.'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return Unicode::truncate($this->getAnchor()->readable(), 80, TRUE, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getHostEntityTypeId(): string {
    return (string) $this->get('entity_type')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getHostEntityId(): int {
    return (int) $this->get('entity_id')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getHostLangcode(): string {
    return (string) $this->get('entity_langcode')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getFieldName(): string {
    return (string) $this->get('field_name')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getDelta(): int {
    return (int) $this->get('field_delta')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getHostRevisionId(): ?int {
    $value = $this->get('revision_id')->value;
    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function setHostRevisionId(?int $revision_id): static {
    $this->set('revision_id', $revision_id);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function setLocation(string $field_name, int $delta): static {
    $this->set('field_name', $field_name);
    $this->set('field_delta', $delta);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getAnchor(): Anchor {
    return new Anchor(
      (string) $this->get('quote')->value,
      (string) $this->get('prefix')->value,
      (string) $this->get('suffix')->value,
      (int) $this->get('position_start')->value,
      (int) $this->get('position_end')->value,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function setAnchor(Anchor $anchor): static {
    $this->set('quote', $anchor->exact);
    $this->set('prefix', $anchor->prefix);
    $this->set('suffix', $anchor->suffix);
    $this->set('position_start', $anchor->start);
    $this->set('position_end', $anchor->end);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function isDetached(): bool {
    return (bool) $this->get('detached')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setDetached(bool $detached): static {
    $this->set('detached', $detached);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function isResolved(): bool {
    return (bool) $this->get('resolved')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function resolve(int $uid, int $time): static {
    $this->set('resolved', TRUE);
    $this->set('resolved_by', $uid);
    $this->set('resolved_time', $time);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function reopen(): static {
    $this->set('resolved', FALSE);
    $this->set('resolved_by', NULL);
    $this->set('resolved_time', NULL);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getResolvedBy(): ?UserInterface {
    $user = $this->get('resolved_by')->entity;
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getResolvedTime(): ?int {
    $value = $this->get('resolved_time')->value;
    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getMarkerName(): string {
    return self::MARKER_GROUP . ':' . $this->uuid();
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    // The messages belong to the note and mean nothing without it. A note has
    // at most NoteManager::MAX_MESSAGES_PER_THREAD messages, so this load is
    // bounded.
    $message_storage = \Drupal::entityTypeManager()->getStorage('editorial_note_message');
    $ids = $message_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('thread', array_keys($entities), 'IN')
      ->execute();
    foreach (array_chunk($ids, 50) as $chunk) {
      $message_storage->delete($message_storage->loadMultiple($chunk));
    }
  }

}
