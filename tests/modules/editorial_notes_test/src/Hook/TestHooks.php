<?php

declare(strict_types=1);

namespace Drupal\editorial_notes_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Field access and display names a test sets through state.
 */
class TestHooks {

  /**
   * State key: field name => operation => user IDs denied.
   *
   * A key of "field_name:langcode" applies to one translation only.
   */
  public const FIELD_ACCESS = 'editorial_notes_test.field_access';

  /**
   * State key: user ID => display name.
   */
  public const DISPLAY_NAMES = 'editorial_notes_test.display_names';

  /**
   * State key: "entity_type:langcode" => operation => user IDs denied.
   *
   * Works like a per-language access module: one translation of the content
   * is closed to the accounts listed.
   */
  public const HOST_ACCESS = 'editorial_notes_test.host_access';

  public function __construct(protected StateInterface $state) {}

  /**
   * Implements hook_entity_field_access().
   *
   * Works like a field permissions module: the field is hidden from, or
   * read-only for, the accounts listed.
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
  #[Hook('entity_field_access')]
  public function fieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $denied = $this->state->get(self::FIELD_ACCESS, []);
    $uids = $denied[$field_definition->getName()][$operation] ?? [];
    if ($items) {
      $langcode = $items->getEntity()->language()->getId();
      $uids = array_merge($uids, $denied[$field_definition->getName() . ':' . $langcode][$operation] ?? []);
    }
    return AccessResult::forbiddenIf(in_array((int) $account->id(), $uids, TRUE))->setCacheMaxAge(0);
  }

  /**
   * Implements hook_entity_access().
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity, in the translation asked about.
   * @param string $operation
   *   The operation.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   */
  #[Hook('entity_access')]
  public function entityAccess(EntityInterface $entity, string $operation, AccountInterface $account): AccessResultInterface {
    $denied = $this->state->get(self::HOST_ACCESS, []);
    $uids = $denied[$entity->getEntityTypeId() . ':' . $entity->language()->getId()][$operation] ?? [];
    return AccessResult::forbiddenIf(in_array((int) $account->id(), $uids, TRUE))->setCacheMaxAge(0);
  }

  /**
   * Implements hook_user_format_name_alter().
   *
   * Works like a real-name module: people are shown by a name that is not
   * their login.
   *
   * @param string|\Stringable $name
   *   The name.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   */
  #[Hook('user_format_name_alter')]
  public function formatNameAlter(&$name, AccountInterface $account): void {
    $names = $this->state->get(self::DISPLAY_NAMES, []);
    if (isset($names[(int) $account->id()])) {
      $name = $names[(int) $account->id()];
    }
  }

}
