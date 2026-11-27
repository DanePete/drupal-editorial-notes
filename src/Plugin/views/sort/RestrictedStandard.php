<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\sort;

use Drupal\Core\Session\AccountInterface;
use Drupal\views\Attribute\ViewsSort;
use Drupal\views\Plugin\views\sort\Standard;

/**
 * Sorting by quoted text, for people who may see every note.
 *
 * Where hidden notes would fall in a sorted list says something about their
 * text, so this follows the same rule as the filter.
 *
 * @see \Drupal\editorial_notes\Plugin\views\filter\RestrictedString
 */
#[ViewsSort('editorial_notes_restricted_standard')]
class RestrictedStandard extends Standard {

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): bool {
    return $account->hasPermission('administer editorial notes') && parent::access($account);
  }

}
