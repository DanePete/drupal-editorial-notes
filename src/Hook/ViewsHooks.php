<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\views\ViewExecutable;

/**
 * Keeps notes the viewer may not see out of every Views listing.
 *
 * Whether someone may see a note depends on the content and the field it is
 * on, which no query can check. So before a view of notes runs for someone
 * who cannot see every note, the notes matching its filters are checked one
 * by one and the query is limited to those they may see. Its pager then
 * counts only those: page counts and short pages say nothing about notes
 * on content or fields hidden from the viewer.
 */
class ViewsHooks {

  /**
   * The most notes checked for one listing.
   *
   * Only people who cannot see every note pay for the check; administrators
   * of notes skip it. Past this many notes matching the filters, the listing
   * covers the first ones in its own order. It does not say so: a message
   * would tell the viewer that many notes match, hidden ones included.
   */
  public const MAX_CHECKED = 10000;

  /**
   * The columns that hold the content's own text.
   */
  public const TEXT_COLUMNS = ['quote', 'prefix', 'suffix'];

  public function __construct(
    protected NoteHosts $hosts,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_views_pre_build().
   *
   * The table style sorts on any field the URL's "order" parameter names,
   * whether the view lets people sort on it or not. For someone who cannot
   * see every note, a sort on the quoted text or its context would decide
   * which notes preExecute() checks first, so the order of notes they
   * cannot see would show through. The view then sorts as it would with no
   * "order" at all.
   */
  #[Hook('views_pre_build')]
  public function preBuild(ViewExecutable $view): void {
    if (!$this->restricts($view)) {
      return;
    }
    $request = $view->getRequest();
    $order = $request->query->get('order');
    if (!is_string($order)) {
      return;
    }
    $fields = $view->display_handler->getOption('fields');
    $field = is_array($fields) ? ($fields[$order] ?? NULL) : NULL;
    if (!is_array($field) || ($field['table'] ?? NULL) !== 'editorial_note_thread' || !in_array($field['field'] ?? NULL, self::TEXT_COLUMNS, TRUE)) {
      return;
    }
    $query = $request->query->all();
    unset($query['order'], $query['sort']);
    $view->setRequest($request->duplicate($query));
  }

  /**
   * Implements hook_views_pre_execute().
   *
   * Limits the query, and the pager's count query, to the notes the viewer
   * may see. The entity type varies its lists by user, so a cached result is
   * never shared between people.
   */
  #[Hook('views_pre_execute')]
  public function preExecute(ViewExecutable $view): void {
    if (!$this->restricts($view)) {
      return;
    }
    $query = $view->build_info['query'] ?? NULL;
    $count_query = $view->build_info['count_query'] ?? NULL;
    if (!$query instanceof SelectInterface || $query->getGroupBy()) {
      // Grouped rows carry no note to check; postExecute() drops them.
      return;
    }
    $base = (string) $view->storage->get('base_table');
    $candidates = clone $query;
    $candidates->range(0, self::MAX_CHECKED);
    $candidates->addField($base, 'id', 'editorial_notes_candidate_id');
    $ids = [];
    foreach ($candidates->execute() ?? [] as $row) {
      $ids[] = (int) $row->editorial_notes_candidate_id;
    }
    $visible = $this->visible(array_values(array_unique($ids)));
    // IDs start at 1, so 0 matches nothing when nothing is visible.
    $query->condition($base . '.id', $visible ?: [0], 'IN');
    if ($count_query instanceof SelectInterface) {
      $count_query->condition($base . '.id', $visible ?: [0], 'IN');
    }
  }

  /**
   * Implements hook_views_post_execute().
   *
   * A second line behind preExecute(): drops any row the viewer may not see,
   * and every row that carries no note, such as grouped rows.
   */
  #[Hook('views_post_execute')]
  public function postExecute(ViewExecutable $view): void {
    if (!$this->restricts($view)) {
      return;
    }
    $threads = [];
    foreach ($view->result as $row) {
      if ($row->_entity instanceof NoteThreadInterface) {
        $threads[] = $row->_entity;
      }
    }
    $this->primeHosts($threads);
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

  /**
   * Whether a view lists notes for someone who may not see them all.
   */
  protected function restricts(ViewExecutable $view): bool {
    return $view->storage->get('base_table') === 'editorial_note_thread' && !$this->currentUser->hasPermission('administer editorial notes');
  }

  /**
   * Returns the notes, of the ones given, that the viewer may see.
   *
   * @param int[] $ids
   *   Note IDs.
   *
   * @return int[]
   *   The visible ones, in the order given.
   */
  protected function visible(array $ids): array {
    $storage = $this->entityTypeManager->getStorage('editorial_note_thread');
    $visible = [];
    foreach (array_chunk($ids, 200) as $chunk) {
      $threads = array_filter($storage->loadMultiple($chunk), static fn ($thread): bool => $thread instanceof NoteThreadInterface);
      $this->primeHosts($threads);
      foreach ($chunk as $id) {
        $thread = $threads[$id] ?? NULL;
        if ($thread instanceof NoteThreadInterface && $this->hosts->canSeeInListing($thread, $this->currentUser)) {
          $visible[] = $id;
        }
      }
      // Keep memory flat when many notes match.
      $storage->resetCache($chunk);
    }
    return $visible;
  }

  /**
   * Loads the content of some notes in one go per type.
   *
   * @param \Drupal\editorial_notes\NoteThreadInterface[] $threads
   *   The notes.
   */
  protected function primeHosts(array $threads): void {
    $ids = [];
    foreach ($threads as $thread) {
      $ids[$thread->getHostEntityTypeId()][] = $thread->getHostEntityId();
    }
    foreach ($ids as $entity_type_id => $entity_ids) {
      if ($this->hosts->isSupportedEntityType($entity_type_id)) {
        $this->hosts->loadMultiple($entity_type_id, $entity_ids);
      }
    }
  }

}
