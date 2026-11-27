<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\argument;

use Drupal\Core\Session\AccountInterface;
use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\StringArgument;

/**
 * A contextual filter on quoted text, for people who may see every note.
 *
 * @see \Drupal\editorial_notes\Plugin\views\filter\RestrictedString
 */
#[ViewsArgument(id: 'editorial_notes_restricted_string')]
class RestrictedString extends StringArgument {

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): bool {
    return $account->hasPermission('administer editorial notes') && parent::access($account);
  }

}
