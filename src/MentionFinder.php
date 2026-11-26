<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Utility\Html;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;

/**
 * Suggests and checks the people a note can mention.
 *
 * Only people who can see the note can be mentioned: active accounts with a
 * notes permission that can edit the content. Nobody is ever emailed about,
 * or suggested for, content they cannot open.
 */
class MentionFinder {

  /**
   * How many suggestions the composer shows.
   */
  public const MAX_SUGGESTIONS = 10;

  /**
   * How many people one message can mention.
   */
  public const MAX_MENTIONS = 20;

  /**
   * How many candidate accounts are checked per suggestion request.
   *
   * Each candidate needs an entity access check, so this bounds the work of
   * one keystroke on a site with many matching accounts.
   */
  protected const MAX_CANDIDATES = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected Connection $database,
  ) {}

  /**
   * Suggests people to mention, for the composer's autocomplete.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param string $search
   *   What was typed after "@"; may be empty.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person typing, who is never suggested.
   *
   * @return list<array{uid: int, name: string, label: string}>
   *   Suggestions. "name" is plain text for the composer to insert and show
   *   as text. "label" is the same name HTML-escaped, as core's autocomplete
   *   convention requires of any label a client might render as markup.
   */
  public function suggest(ContentEntityInterface $host, string $search, AccountInterface $account): array {
    $search = mb_substr(trim($search), 0, 60);
    $suggestions = [];
    $storage = $this->entityTypeManager->getStorage('user');
    $role_ids = $this->permittedRoleIds();
    for ($offset = 0; $offset < self::MAX_CANDIDATES && count($suggestions) < self::MAX_SUGGESTIONS; $offset += 50) {
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('status', 1)
        ->condition('uid', [0, (int) $account->id()], 'NOT IN')
        ->sort('name')
        ->range($offset, 50);
      if ($search !== '') {
        $query->condition('name', '%' . $this->database->escapeLike($search) . '%', 'LIKE');
      }
      if ($role_ids !== NULL) {
        // User 1 is the only account that can hold the permission without a
        // role; access is checked per account below in any case.
        $group = $query->orConditionGroup()->condition('uid', 1);
        if ($role_ids) {
          $group->condition('roles', $role_ids, 'IN');
        }
        $query->condition($group);
      }
      $ids = $query->execute();
      if (!$ids) {
        break;
      }
      foreach ($storage->loadMultiple($ids) as $user) {
        if ($this->canBeMentioned($host, $user)) {
          $name = (string) $user->getDisplayName();
          $suggestions[] = [
            'uid' => (int) $user->id(),
            'name' => $name,
            'label' => Html::escape($name),
          ];
          if (count($suggestions) >= self::MAX_SUGGESTIONS) {
            break;
          }
        }
      }
      if (count($ids) < 50) {
        break;
      }
    }
    return $suggestions;
  }

  /**
   * Returns the people a message really mentions.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param mixed $uids
   *   The user IDs the composer sent, untrusted.
   * @param string $body
   *   The message text.
   * @param \Drupal\Core\Session\AccountInterface $author
   *   The author, who cannot mention themselves.
   *
   * @return \Drupal\user\UserInterface[]
   *   The users, keyed by ID, who can see the note and whose "@name" is in
   *   the text.
   */
  public function filter(ContentEntityInterface $host, mixed $uids, string $body, AccountInterface $author): array {
    if (!is_array($uids)) {
      return [];
    }
    $ids = [];
    foreach ($uids as $uid) {
      if (is_int($uid) && $uid > 0 && $uid !== (int) $author->id()) {
        $ids[$uid] = $uid;
      }
    }
    $ids = array_slice($ids, 0, self::MAX_MENTIONS, TRUE);
    if (!$ids) {
      return [];
    }
    $names = [];
    $users = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($ids) as $user) {
      if ($this->canBeMentioned($host, $user)) {
        $names[(int) $user->id()] = (string) $user->getDisplayName();
        $users[(int) $user->id()] = $user;
      }
    }
    $present = MentionParser::present($body, $names);
    return array_intersect_key($users, array_flip($present));
  }

  /**
   * Whether a person can be mentioned in a note on a piece of content.
   */
  public function canBeMentioned(ContentEntityInterface $host, UserInterface $user): bool {
    return $user->isActive() && !$user->isAnonymous() && $this->hosts->access($host, $user)->isAllowed();
  }

  /**
   * Returns the roles that grant a notes permission.
   *
   * @return string[]|null
   *   Role IDs, or NULL when every authenticated account has the permission
   *   and no role filter applies.
   */
  protected function permittedRoleIds(): ?array {
    $ids = [];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
      if ($role->isAdmin() || $role->hasPermission('access editorial notes') || $role->hasPermission('administer editorial notes')) {
        if ($role->id() === RoleInterface::AUTHENTICATED_ID) {
          return NULL;
        }
        if ($role->id() !== RoleInterface::ANONYMOUS_ID) {
          $ids[] = (string) $role->id();
        }
      }
    }
    return $ids;
  }

}
