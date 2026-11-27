<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Suggests and checks the people a note can mention.
 *
 * Only people who can see the note can be mentioned: active accounts with a
 * notes permission that can edit the content and see the field the note is
 * on. Nobody is ever emailed about, or suggested for, a note they cannot see.
 * Suggestions match the name people see, never the login name or email
 * address (see MentionDirectory).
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
   * How many matching accounts are access-checked per suggestion request.
   *
   * Each candidate needs an entity access check, which on a site with node
   * access grants is a query, so this bounds the work of one keystroke.
   */
  protected const MAX_CANDIDATES = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected MentionDirectory $directory,
  ) {}

  /**
   * Suggests people to mention, for the composer's autocomplete.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param string $field_name
   *   The field the note is on.
   * @param string $search
   *   What was typed after "@"; may be empty.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person typing, who is never suggested.
   *
   * @return list<array{uid: int, name: string, label: string}>
   *   Suggestions, names that start with the search first. "name" is plain
   *   text for the composer to insert and show as text. "label" is the same
   *   name HTML-escaped, as core's autocomplete convention requires of any
   *   label a client might render as markup.
   */
  public function suggest(ContentEntityInterface $host, string $field_name, string $search, AccountInterface $account): array {
    $search = MentionDirectory::fold(mb_substr($search, 0, 60));
    $starts = [];
    $contains = [];
    foreach ($this->directory->entries() as [$uid, $name, $folded]) {
      if ($uid === (int) $account->id()) {
        continue;
      }
      $at = $search === '' ? 0 : mb_strpos($folded, $search);
      if ($at === FALSE) {
        continue;
      }
      // A match at the start of the name or of one of its words comes first.
      if ($at === 0 || mb_substr($folded, $at - 1, 1) === ' ') {
        $starts[] = [$uid, $name];
      }
      else {
        $contains[] = [$uid, $name];
      }
      if (count($starts) >= self::MAX_CANDIDATES) {
        break;
      }
    }
    $candidates = array_slice(array_merge($starts, $contains), 0, self::MAX_CANDIDATES);
    $suggestions = [];
    $storage = $this->entityTypeManager->getStorage('user');
    foreach (array_chunk($candidates, 50) as $chunk) {
      $users = $storage->loadMultiple(array_column($chunk, 0));
      foreach ($chunk as [$uid]) {
        $user = $users[$uid] ?? NULL;
        if ($user === NULL || !$this->canBeMentioned($host, $user, $field_name)) {
          continue;
        }
        $name = (string) $user->getDisplayName();
        $suggestions[] = [
          'uid' => $uid,
          'name' => $name,
          'label' => Html::escape($name),
        ];
        if (count($suggestions) >= self::MAX_SUGGESTIONS) {
          return $suggestions;
        }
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
   * @param string|null $field_name
   *   The field the note is on; people who cannot see it are left out.
   *
   * @return \Drupal\user\UserInterface[]
   *   The users, keyed by ID, who can see the note and whose "@name" is in
   *   the text.
   */
  public function filter(ContentEntityInterface $host, mixed $uids, string $body, AccountInterface $author, ?string $field_name = NULL): array {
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
      if ($this->canBeMentioned($host, $user, $field_name)) {
        $names[(int) $user->id()] = (string) $user->getDisplayName();
        $users[(int) $user->id()] = $user;
      }
    }
    $present = MentionParser::present($body, $names);
    return array_intersect_key($users, array_flip($present));
  }

  /**
   * Whether a person can be mentioned in a note on a piece of content.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The content the note is on.
   * @param \Drupal\user\UserInterface $user
   *   The person.
   * @param string|null $field_name
   *   The field the note is on, which they must be able to see.
   */
  public function canBeMentioned(ContentEntityInterface $host, UserInterface $user, ?string $field_name = NULL): bool {
    return $user->isActive() && !$user->isAnonymous() && $this->hosts->access($host, $user, $field_name)->isAllowed();
  }

}
