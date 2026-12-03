<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Views;

use Drupal\editorial_notes\Hook\ViewsHooks;
use Drupal\views\EntityViewsData;

/**
 * Views data for notes, with fields that read the content a note is on.
 */
class NoteThreadViewsData extends EntityViewsData {

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   The views data.
   */
  public function getViewsData(): array {
    $data = parent::getViewsData();
    $table = (string) $this->entityType->getBaseTable();

    // The quote and its context are the content's own text. Rows the viewer
    // may not see are dropped after the query, but filtering, contextual
    // filtering or sorting on that text happens in the query, so those are
    // kept for administrators of notes. Shown as a field, the text reads as
    // text, and a click-sort on it follows the same rule.
    foreach (ViewsHooks::TEXT_COLUMNS as $name) {
      if (isset($data[$table][$name]['field'])) {
        $data[$table][$name]['field']['id'] = 'editorial_notes_quote';
      }
      if (isset($data[$table][$name]['filter'])) {
        $data[$table][$name]['filter']['id'] = 'editorial_notes_restricted_string';
      }
      if (isset($data[$table][$name]['argument'])) {
        $data[$table][$name]['argument']['id'] = 'editorial_notes_restricted_string';
      }
      if (isset($data[$table][$name]['sort'])) {
        $data[$table][$name]['sort']['id'] = 'editorial_notes_restricted_standard';
      }
    }

    $data[$table]['host'] = [
      'title' => $this->t('Content'),
      'help' => $this->t('The title of the content the note is on, linked to the note on its edit form for people who can edit it.'),
      'real field' => 'entity_id',
      'field' => [
        'id' => 'editorial_notes_host',
        'click sortable' => FALSE,
      ],
    ];
    $data[$table]['host_field'] = [
      'title' => $this->t('Field label'),
      'help' => $this->t('The label of the field the note is on, as the content type names it.'),
      'real field' => 'field_name',
      'field' => [
        'id' => 'editorial_notes_field_label',
        'click sortable' => FALSE,
      ],
    ];
    $data[$table]['reply_count'] = [
      'title' => $this->t('Replies'),
      'help' => $this->t('How many replies the note has.'),
      'real field' => 'id',
      'field' => [
        'id' => 'editorial_notes_reply_count',
        'click sortable' => FALSE,
      ],
    ];
    return $data;
  }

}
