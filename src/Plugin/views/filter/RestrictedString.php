<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\filter;

use Drupal\Core\Session\AccountInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\StringFilter;

/**
 * Filters by quoted text, for people who may see every note.
 *
 * Notes are removed from results the viewer may not see (see
 * ViewsHooks::postExecute()), but a filter on their text runs in the query:
 * offered to everyone, it would tell them whether text they cannot see
 * contains a phrase. So only administrators of notes get it; for anyone else
 * Views leaves it out.
 */
#[ViewsFilter('editorial_notes_restricted_string')]
class RestrictedString extends StringFilter {

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): bool {
    return $account->hasPermission('administer editorial notes') && parent::access($account);
  }

}
