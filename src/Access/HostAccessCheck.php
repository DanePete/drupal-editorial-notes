<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteHosts;

/**
 * Grants the notes endpoints of one translation of one piece of content.
 *
 * The routes carry the content as raw {entity_type_id}, {entity_id} and
 * {langcode} strings, because one route serves every entity type and no
 * parameter converter can upcast that. The check resolves them itself rather
 * than type-hinting an entity argument, which would turn a bad URL into a
 * server error instead of a denial.
 */
class HostAccessCheck implements AccessInterface {

  public function __construct(protected NoteHosts $hosts) {}

  /**
   * Checks access to the notes of the content a route names.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $host = $this->resolve($route_match);
    if (!$host) {
      return AccessResult::forbidden('The content does not exist, cannot have notes, or has no such translation.')
        ->setCacheMaxAge(0);
    }
    return $this->hosts->access($host, $account);
  }

  /**
   * Returns the translation a notes route names, if there is one.
   */
  public function resolve(RouteMatchInterface $route_match): ?ContentEntityInterface {
    $entity_type_id = $route_match->getRawParameter('entity_type_id');
    $entity_id = $route_match->getRawParameter('entity_id');
    $langcode = $route_match->getRawParameter('langcode');
    if (!is_string($entity_type_id) || !is_string($entity_id) || !is_string($langcode)) {
      return NULL;
    }
    $host = $this->hosts->load($entity_type_id, $entity_id);
    if (!$host || !$host->hasTranslation($langcode)) {
      return NULL;
    }
    return $host->getTranslation($langcode);
  }

}
