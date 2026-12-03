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
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\workspaces\WorkspaceManagerInterface;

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
    protected ?WorkspaceManagerInterface $workspaceManager = NULL,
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
   * Loads several pieces of content of one type into the entity cache.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param int[] $entity_ids
   *   The IDs.
   */
  public function loadMultiple(string $entity_type_id, array $entity_ids): void {
    foreach (array_chunk(array_values(array_unique($entity_ids)), 200) as $chunk) {
      $this->entityTypeManager->getStorage($entity_type_id)->loadMultiple($chunk);
    }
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
   * Returns the content's fields that can carry notes, as it has them now.
   *
   * A field removed from the content's bundle drops out here at once, so its
   * notes stop showing and stop counting for the publishing gate before the
   * clean-up queue deletes them.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Only the fields this account can see, or NULL for all of them.
   *
   * @return string[]
   *   Field names.
   */
  public function noteFields(ContentEntityInterface $host, ?AccountInterface $account = NULL): array {
    $names = [];
    foreach ($host->getFieldDefinitions() as $name => $definition) {
      if (!in_array($definition->getType(), self::TEXT_FIELD_TYPES, TRUE)) {
        continue;
      }
      if ($account && !$this->fieldAccess($host, (string) $name, $account)->isAllowed()) {
        continue;
      }
      $names[] = (string) $name;
    }
    return $names;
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
   * Whether a workspace other than Live is active.
   *
   * Notes are not workspace-aware: there is one set, on the live content. In
   * a workspace the text differs from what the notes were anchored to, so
   * notes are not offered there at all, and nothing done in a workspace
   * rewrites a live note's anchor.
   */
  public function inWorkspace(): bool {
    return $this->workspaceManager?->hasActiveWorkspace() ?? FALSE;
  }

  /**
   * Checks whether an account may use notes on a piece of content.
   *
   * Notes are part of editing: someone who cannot edit the content never sees
   * its notes, whatever their notes permissions. A note also shares the
   * access of the field it is on, in the note's translation: seeing it takes
   * view access to the field, and changing it (replying, resolving, moving,
   * deleting) takes edit access as well. So a field restricted by a
   * field-access module keeps its notes as private as its text.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content, in the translation the note is on.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param string|null $field_name
   *   The field the note is on, or NULL to ask about the content as a whole:
   *   whether the account may open its notes at all.
   * @param string $operation
   *   The operation: "view" to see a note, "update" to change one.
   */
  public function access(ContentEntityInterface $host, AccountInterface $account, ?string $field_name = NULL, string $operation = 'view'): AccessResultInterface {
    if ($this->workspaceManager) {
      if ($this->inWorkspace()) {
        return AccessResult::forbidden('Notes are not available in a workspace.')->addCacheContexts(['workspace']);
      }
      $result = AccessResult::allowed()->addCacheContexts(['workspace']);
    }
    else {
      $result = AccessResult::allowed();
    }
    $result = $result
      ->andIf(AccessResult::allowedIfHasPermissions($account, ['access editorial notes', 'administer editorial notes'], 'OR'))
      ->andIf($host->access('update', $account, TRUE));
    if ($field_name === NULL || !$result->isAllowed()) {
      return $result;
    }
    return $result->andIf($this->fieldAccess($host, $field_name, $account, $operation));
  }

  /**
   * Whether a listing of notes, such as the overview, may show a note.
   *
   * Administrators of notes see every note. Anyone else sees a note they
   * could open on the edit form, or, with the overview permission, a note on
   * content and a field they can view, which the permission extends to
   * content they cannot edit. A note on deleted content, or on a field the
   * content no longer has, shows to administrators only.
   *
   * A note quotes the text of the latest revision, the one the edit form
   * opens. When that is a pending revision, such as a forward draft, viewing
   * the live revision is not enough: see canViewLatest().
   */
  public function canSeeInListing(NoteThreadInterface $thread, AccountInterface $account): bool {
    if ($account->hasPermission('administer editorial notes')) {
      return TRUE;
    }
    $host = $this->loadForThread($thread);
    if (!$host || !$this->fieldAccess($host, $thread->getFieldName(), $account)->isAllowed()) {
      return FALSE;
    }
    if ($account->hasPermission('view editorial notes overview') && $host->access('view', $account) && $this->canViewLatest($host, $thread, $account)) {
      return TRUE;
    }
    return $thread->access('view', $account);
  }

  /**
   * Whether an account may read the revision a note's quote may come from.
   *
   * Notes are written on the edit form, which opens the latest revision. If
   * that is a pending revision, the quote may be text that is not live yet,
   * so seeing it takes what core asks for to read that revision: view access
   * to it, plus "View the latest version" (Content Moderation's Latest
   * version tab) or access to view that revision on the Revisions tab.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content, its default revision in the note's translation.
   * @param \Drupal\editorial_notes\NoteThreadInterface $thread
   *   The note.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   */
  protected function canViewLatest(ContentEntityInterface $host, NoteThreadInterface $thread, AccountInterface $account): bool {
    $storage = $this->entityTypeManager->getStorage($host->getEntityTypeId());
    if (!$host->getEntityType()->isRevisionable() || !$storage instanceof TranslatableRevisionableStorageInterface) {
      return TRUE;
    }
    // A shared note's field is the same in every translation, so a pending
    // revision of any translation may have changed it.
    $id = (int) $host->id();
    $latest_id = $thread->getHostLangcode() === NoteThreadInterface::SHARED_LANGCODE
      ? $storage->getLatestRevisionId($id)
      : $storage->getLatestTranslationAffectedRevisionId($id, $host->language()->getId());
    if ($latest_id === NULL || (int) $latest_id <= (int) $host->getRevisionId()) {
      return TRUE;
    }
    $latest = $storage->loadRevision($latest_id);
    if (!$latest instanceof ContentEntityInterface) {
      return FALSE;
    }
    $latest = $this->translation($latest, $thread->getHostLangcode()) ?? $latest;
    return $latest->access('view', $account)
      && ($account->hasPermission('view latest version') || $latest->access('view revision', $account));
  }

  /**
   * Checks an account's access to the field a note is on.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content, in the note's translation.
   * @param string $field_name
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param string $operation
   *   The operation: "view" needs view access to the field, "update" view
   *   and edit access.
   */
  public function fieldAccess(ContentEntityInterface $host, string $field_name, AccountInterface $account, string $operation = 'view'): AccessResultInterface {
    if (!$this->isNotableField($host, $field_name)) {
      return AccessResult::forbidden('The field this note is on is no longer part of the content.')
        ->addCacheableDependency($host);
    }
    $items = $host->get($field_name);
    $result = $items->access('view', $account, TRUE);
    if ($operation !== 'view') {
      $result = $result->andIf($items->access('edit', $account, TRUE));
    }
    return $result;
  }

}
