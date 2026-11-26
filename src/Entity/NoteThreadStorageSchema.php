<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the indexes the notes panel and the overview query by.
 */
class NoteThreadStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   The schema.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $base_table = $this->storage->getBaseTable();
    if ($base_table) {
      // Every edit form loads the open notes of one translation of one piece
      // of content, and the publishing gate counts them.
      $schema[$base_table]['indexes']['editorial_note_thread__host'] = [
        'entity_type',
        'entity_id',
        'entity_langcode',
        'resolved',
      ];
      // The overview lists open notes by last activity; cron purges old
      // resolved ones.
      $schema[$base_table]['indexes']['editorial_note_thread__status_changed'] = [
        'resolved',
        'changed',
      ];
    }
    return $schema;
  }

}
