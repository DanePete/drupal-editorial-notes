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
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\Access\NoteMessageAccessControlHandler;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * One message in a note: the note's own text, or a reply.
 *
 * The body is plain text. It is never run through a text format and is always
 * printed escaped, so a note cannot carry markup into the editor or an email.
 */
#[ContentEntityType(
  id: 'editorial_note_message',
  label: new TranslatableMarkup('Editorial note message'),
  label_collection: new TranslatableMarkup('Editorial note messages'),
  label_singular: new TranslatableMarkup('editorial note message'),
  label_plural: new TranslatableMarkup('editorial note messages'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
    'uid' => 'uid',
  ],
  handlers: [
    'access' => NoteMessageAccessControlHandler::class,
    // No Views data: a message is only readable through its note, whose
    // rows Views filters by access; a listing of bare messages could not be.
  ],
  admin_permission: 'administer editorial notes',
  base_table: 'editorial_note_message',
  internal: TRUE,
  list_cache_contexts: ['user'],
  label_count: [
    'singular' => '@count editorial note message',
    'plural' => '@count editorial note messages',
  ],
)]
class NoteMessage extends ContentEntityBase implements NoteMessageInterface {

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
      ->setLabel(new TranslatableMarkup('Author'))
      ->setDescription(new TranslatableMarkup('The person who wrote the message.'));

    $fields['thread'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Note'))
      ->setDescription(new TranslatableMarkup('The note the message belongs to.'))
      ->setRequired(TRUE)
      ->setSetting('target_type', 'editorial_note_thread');

    $fields['body'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Message'))
      ->setRequired(TRUE);

    $fields['mentions'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Mentions'))
      ->setDescription(new TranslatableMarkup('The people the message mentions.'))
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setSetting('target_type', 'user');

    $fields['edited'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Edited'))
      ->setDefaultValue(FALSE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Posted on'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return Unicode::truncate($this->getBody(), 80, TRUE, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getThread(): ?NoteThreadInterface {
    $thread = $this->get('thread')->entity;
    return $thread instanceof NoteThreadInterface ? $thread : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getThreadId(): int {
    return (int) ($this->get('thread')->getValue()[0]['target_id'] ?? 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getBody(): string {
    return (string) $this->get('body')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setBody(string $body): static {
    $this->set('body', $body);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getMentionedUserIds(): array {
    $ids = [];
    foreach ($this->get('mentions')->getValue() as $value) {
      if (isset($value['target_id'])) {
        $ids[] = (int) $value['target_id'];
      }
    }
    return $ids;
  }

  /**
   * {@inheritdoc}
   */
  public function setMentionedUserIds(array $uids): static {
    $this->set('mentions', array_values(array_unique(array_map('intval', $uids))));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function isEdited(): bool {
    return (bool) $this->get('edited')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setEdited(bool $edited): static {
    $this->set('edited', $edited);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);
    \Drupal::service('editorial_notes.message_authors')->reset($this->getThreadId());
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(EntityStorageInterface $storage, array $entities): void {
    parent::postDelete($storage, $entities);
    \Drupal::service('editorial_notes.reactions')->deleteForMessages(array_map('intval', array_keys($entities)));
    $index = \Drupal::service('editorial_notes.message_authors');
    foreach ($entities as $message) {
      if ($message instanceof NoteMessageInterface) {
        $index->reset($message->getThreadId());
      }
    }
  }

}
