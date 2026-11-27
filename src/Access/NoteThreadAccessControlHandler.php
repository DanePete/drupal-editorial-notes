<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\MessageAuthorIndex;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Decides who may see, reply to, resolve and delete a note.
 *
 * - view: anyone with "Use editorial notes" who can edit the content the
 *   note is on and see the field it is on, in the note's translation.
 * - update (reply, resolve, reopen, move): the same, with edit access to the
 *   field as well.
 * - delete: administrators; or the note's author, while they could update
 *   it and nobody else has replied, so one person cannot erase a
 *   conversation others took part in.
 *
 * Administrators can view and delete any note, including notes whose content
 * or field is gone, so orphans can be cleaned up from the overview.
 */
class NoteThreadAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  public function __construct(
    EntityTypeInterface $entity_type,
    protected NoteHosts $hosts,
    protected MessageAuthorIndex $authors,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('editorial_notes.hosts'),
      $container->get('editorial_notes.message_authors'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof NoteThreadInterface);
    $admin = AccessResult::allowedIfHasPermission($account, 'administer editorial notes');
    if ($admin->isAllowed() && in_array($operation, ['view', 'delete'], TRUE)) {
      return $admin;
    }

    $host = $this->hosts->loadForThread($entity);
    if (!$host) {
      return AccessResult::forbidden('The content this note is on no longer exists.')
        ->addCacheableDependency($entity)
        ->cachePerPermissions();
    }
    if (!in_array($operation, ['view', 'update', 'delete'], TRUE)) {
      return AccessResult::neutral()->addCacheableDependency($entity);
    }
    $uses_notes = $this->hosts->access($host, $account, $entity->getFieldName(), $operation === 'view' ? 'view' : 'update');
    if ($uses_notes instanceof RefinableCacheableDependencyInterface) {
      $uses_notes->addCacheableDependency($entity);
    }
    return $operation === 'delete' ? $uses_notes->andIf($this->checkOwnDelete($entity, $account)) : $uses_notes;
  }

  /**
   * Allows the author to delete a note nobody else has replied to.
   */
  protected function checkOwnDelete(NoteThreadInterface $thread, AccountInterface $account): AccessResultInterface {
    $result = AccessResult::allowedIf($account->isAuthenticated() && (int) $thread->getOwnerId() === (int) $account->id())
      ->cachePerUser()
      ->addCacheableDependency($thread);
    if (!$result->isAllowed()) {
      return $result;
    }
    $others = array_diff($this->authors->authors((int) $thread->id()), [(int) $account->id()]);
    return $result->andIf(AccessResult::allowedIf($others === []))
      ->addCacheTags(['editorial_note_message_list']);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, mixed> $context
   *   The create context.
   * @param string|null $entity_bundle
   *   The bundle, unused.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    // Whether the person can add a note to a given piece of content is decided
    // per content by NoteHosts::access(); this only says the permission is
    // there at all.
    return AccessResult::allowedIfHasPermissions($account, ['access editorial notes', 'administer editorial notes'], 'OR');
  }

  /**
   * {@inheritdoc}
   *
   * @param string $operation
   *   The operation.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The field values.
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    // Notes change only through the module's services, which keep the anchor,
    // the resolved state and the events consistent. No field is editable
    // through a generic entity form or API.
    if ($operation === 'edit') {
      return AccessResult::forbidden('Notes are changed through the notes panel only.');
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
