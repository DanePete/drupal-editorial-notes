<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The display names of everyone who may be mentioned in a note.
 *
 * Mentions are found by the name people see, which modules can change
 * (hook_user_format_name_alter(), as realname-style modules do) and which no
 * database query can search. So the names of active accounts holding a notes
 * permission are worked out once and cached until an account or a role
 * changes; the login name and email address are never searched, so the
 * composer cannot be used to look them up.
 */
class MentionDirectory {

  /**
   * The most accounts the directory holds.
   *
   * Sites with more people allowed to use notes get suggestions from the
   * first this many, by account ID; see the README.
   */
  public const MAX_ACCOUNTS = 10000;

  /**
   * The cache ID.
   */
  protected const CID = 'editorial_notes:mention_directory';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Returns the people who may be mentioned, by display name.
   *
   * @return list<array{0: int, 1: string, 2: string}>
   *   User ID, display name and the name folded for matching, sorted by
   *   folded name.
   */
  public function entries(): array {
    $cached = $this->cache->get(self::CID);
    if ($cached && is_array($cached->data) && array_is_list($cached->data)) {
      /** @var list<array{0: int, 1: string, 2: string}> */
      return $cached->data;
    }
    $entries = $this->build();
    $this->cache->set(self::CID, $entries, Cache::PERMANENT, ['user_list', 'config:user_role_list']);
    return $entries;
  }

  /**
   * Folds a name or search for matching: case and runs of space do not count.
   */
  public static function fold(string $text): string {
    return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
  }

  /**
   * Builds the directory.
   *
   * @return list<array{0: int, 1: string, 2: string}>
   *   The entries.
   */
  protected function build(): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('uid', 0, '>')
      ->sort('uid')
      ->range(0, self::MAX_ACCOUNTS);
    $role_ids = $this->permittedRoleIds();
    if ($role_ids !== NULL) {
      // User 1 is the only account that can hold the permission without a
      // role; access is checked per account when suggesting in any case.
      $group = $query->orConditionGroup()->condition('uid', 1);
      if ($role_ids) {
        $group->condition('roles', $role_ids, 'IN');
      }
      $query->condition($group);
    }
    $entries = [];
    foreach (array_chunk($query->execute(), 200) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $user) {
        $name = (string) $user->getDisplayName();
        if ($name !== '') {
          $entries[] = [(int) $user->id(), $name, self::fold($name)];
        }
      }
      // Keep memory flat on sites with many accounts.
      $storage->resetCache($chunk);
    }
    usort($entries, static fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);
    return $entries;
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
