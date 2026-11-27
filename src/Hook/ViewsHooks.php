<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\views\ViewExecutable;

/**
 * Keeps notes the viewer may not see out of every Views listing.
 */
class ViewsHooks {

  public function __construct(
    protected NoteHosts $hosts,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_views_post_execute().
   *
   * Whether someone may see a note depends on the content and the field it
   * is on, which no query can check, so rows are dropped once loaded: the
   * overview and any view a site builds on notes. The entity type varies its
   * lists by user, so a cached result is never shared between people.
   */
  #[Hook('views_post_execute')]
  public function postExecute(ViewExecutable $view): void {
    if ($view->storage->get('base_table') !== 'editorial_note_thread' || $this->currentUser->hasPermission('administer editorial notes')) {
      return;
    }
    // Load the content of the page's notes in one go per type, so the
    // access checks below do not load it one note at a time.
    $ids = [];
    foreach ($view->result as $row) {
      if ($row->_entity instanceof NoteThreadInterface) {
        $ids[$row->_entity->getHostEntityTypeId()][] = $row->_entity->getHostEntityId();
      }
    }
    foreach ($ids as $entity_type_id => $entity_ids) {
      if ($this->hosts->isSupportedEntityType($entity_type_id)) {
        $this->hosts->loadMultiple($entity_type_id, $entity_ids);
      }
    }
    $kept = [];
    foreach ($view->result as $row) {
      $thread = $row->_entity;
      if ($thread instanceof NoteThreadInterface && $this->hosts->canSeeInListing($thread, $this->currentUser)) {
        $row->index = count($kept);
        $kept[] = $row;
      }
    }
    $view->result = $kept;
  }

}
