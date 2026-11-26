<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Answers which content can carry notes, and who may use notes on it.
 *
 * "Host" is the content a note is on: a node, a block, a taxonomy term or any
 * other content entity with a formatted text field.
 */
class NoteHosts {

  /**
   * The field types whose text CKEditor 5 edits.
   */
  public const TEXT_FIELD_TYPES = ['text', 'text_long', 'text_with_summary'];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * Whether notes can be stored for an entity type.
   *
   * Notes reference their host by an integer column, which keeps the indexes
   * small and lets Views join them to the host's own tables. Content entity
   * types with string IDs are rare and are not supported.
   */
  public function isSupportedEntityType(EntityTypeInterface|string $entity_type): bool {
    if (is_string($entity_type)) {
      $entity_type = $this->entityTypeManager->getDefinition($entity_type, FALSE);
    }
    if (!$entity_type instanceof ContentEntityTypeInterface || !$entity_type->hasKey('id')) {
      return FALSE;
    }
    $id_key = (string) $entity_type->getKey('id');
    $definitions = $this->entityFieldManager->getBaseFieldDefinitions($entity_type->id());
    return isset($definitions[$id_key]) && $definitions[$id_key]->getType() === 'integer';
  }

  /**
   * Loads the content a request names, if it can carry notes.
   *
   * @param string $entity_type_id
   *   The entity type ID, straight from the route.
   * @param string|int $entity_id
   *   The entity ID, straight from the route.
   */
  public function load(string $entity_type_id, string|int $entity_id): ?ContentEntityInterface {
    if (!preg_match('/^[1-9][0-9]{0,17}$/', (string) $entity_id) || !$this->isSupportedEntityType($entity_type_id)) {
      return NULL;
    }
    $entity = $this->entityTypeManager->getStorage($entity_type_id)->load($entity_id);
    return $entity instanceof ContentEntityInterface ? $entity : NULL;
  }

  /**
   * Loads the content a note is on, in the note's translation.
   */
  public function loadForThread(NoteThreadInterface $thread): ?ContentEntityInterface {
    $host = $this->load($thread->getHostEntityTypeId(), $thread->getHostEntityId());
    return $host ? $this->translation($host, $thread->getHostLangcode()) : NULL;
  }

  /**
   * Returns a translation of the content, or the default one for shared notes.
   */
  public function translation(ContentEntityInterface $host, string $langcode): ?ContentEntityInterface {
    if ($langcode === NoteThreadInterface::SHARED_LANGCODE || $host->language()->getId() === $langcode) {
      return $host;
    }
    return $host->hasTranslation($langcode) ? $host->getTranslation($langcode) : NULL;
  }

  /**
   * Whether a field of the content is formatted text that can carry notes.
   */
  public function isNotableField(ContentEntityInterface $host, string $field_name): bool {
    $definition = $host->hasField($field_name) ? $host->getFieldDefinition($field_name) : NULL;
    return $definition !== NULL && in_array($definition->getType(), self::TEXT_FIELD_TYPES, TRUE);
  }

  /**
   * Returns the language code a new note on a field is stored under.
   */
  public function threadLangcode(ContentEntityInterface $host, string $field_name): string {
    $definition = $host->getFieldDefinition($field_name);
    if ($definition && !$definition->isTranslatable()) {
      return NoteThreadInterface::SHARED_LANGCODE;
    }
    return $host->language()->getId();
  }

  /**
   * Returns the language codes whose notes show on a translation's form.
   *
   * @return string[]
   *   The translation's own language code and the shared one.
   */
  public function visibleLangcodes(ContentEntityInterface $host): array {
    return [$host->language()->getId(), NoteThreadInterface::SHARED_LANGCODE];
  }

  /**
   * Checks whether an account may use notes on a piece of content.
   *
   * Notes are part of editing: someone who cannot edit the content never sees
   * its notes, whatever their notes permissions.
   */
  public function access(ContentEntityInterface $host, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, ['access editorial notes', 'administer editorial notes'], 'OR')
      ->andIf($host->access('update', $account, TRUE));
  }

}
