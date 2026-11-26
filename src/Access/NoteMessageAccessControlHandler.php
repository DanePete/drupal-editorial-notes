<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteMessageInterface;

/**
 * Decides who may see, edit and delete a message in a note.
 *
 * Seeing a message, and reacting to it, follows its note. People edit only
 * their own words, so not even an administrator can put text in someone
 * else's mouth; administrators and authors can delete.
 */
class NoteMessageAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof NoteMessageInterface);
    $thread = $entity->getThread();
    if (!$thread) {
      return AccessResult::allowedIfHasPermission($account, 'administer editorial notes')
        ->andIf(AccessResult::allowedIf($operation === 'delete'))
        ->addCacheableDependency($entity);
    }
    // Administrators delete whatever the content's own access says: a
    // forbidden from the content must not stop them cleaning up.
    $admin = AccessResult::allowedIfHasPermission($account, 'administer editorial notes');
    if ($operation === 'delete' && $admin->isAllowed()) {
      return $admin;
    }
    $is_author = AccessResult::allowedIf($account->isAuthenticated() && (int) $entity->getOwnerId() === (int) $account->id())
      ->cachePerUser()
      ->addCacheableDependency($entity);

    return match ($operation) {
      'view' => $thread->access('view', $account, TRUE),
      // Reacting is taking part in the conversation, like replying.
      'react' => $thread->access('update', $account, TRUE),
      // The administrator permission was checked above, so the result
      // varies by permissions as well.
      'update', 'delete' => $is_author->cachePerPermissions()->andIf($thread->access('update', $account, TRUE)),
      default => AccessResult::neutral()->addCacheableDependency($entity),
    };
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
    if ($operation === 'edit') {
      return AccessResult::forbidden('Notes are changed through the notes panel only.');
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
