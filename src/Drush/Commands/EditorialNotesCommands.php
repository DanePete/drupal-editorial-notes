<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteThreadInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for operators: list notes, and purge old resolved ones.
 */
final class EditorialNotesCommands extends DrushCommands {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteManager $manager,
  ) {
    parent::__construct();
  }

  /**
   * Lists notes, newest activity first.
   *
   * @param string|null $entity_type
   *   Only notes on this entity type, such as node.
   * @param string|null $entity_id
   *   Only notes on this entity ID; needs the entity type.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'editorial-notes:list', aliases: ['enl'])]
  #[CLI\Argument(name: 'entity_type', description: 'Only notes on this entity type, such as node.')]
  #[CLI\Argument(name: 'entity_id', description: 'Only notes on this entity; needs the entity type.')]
  #[CLI\Option(name: 'status', description: 'open, resolved or all.')]
  #[CLI\Option(name: 'limit', description: 'The most notes to list.')]
  #[CLI\FieldLabels(labels: [
    'id' => 'ID',
    'content' => 'Content',
    'field' => 'Field',
    'langcode' => 'Language',
    'status' => 'Status',
    'detached' => 'Detached',
    'quote' => 'Quoted text',
    'messages' => 'Messages',
    'changed' => 'Last activity',
  ])]
  #[CLI\DefaultTableFields(fields: ['id', 'content', 'field', 'status', 'quote', 'messages', 'changed'])]
  #[CLI\Usage(name: 'drush editorial-notes:list', description: 'The 100 open notes with the latest activity.')]
  #[CLI\Usage(name: 'drush editorial-notes:list node 12 --status=all', description: 'Every note on node 12.')]
  #[CLI\Usage(name: 'drush editorial-notes:list --format=json', description: 'Open notes as JSON, for a script.')]
  public function list(
    ?string $entity_type = NULL,
    ?string $entity_id = NULL,
    array $options = ['status' => 'open', 'limit' => 100],
  ): RowsOfFields {
    $status = (string) $options['status'];
    if (!in_array($status, ['open', 'resolved', 'all'], TRUE)) {
      throw new \InvalidArgumentException('--status must be open, resolved or all.');
    }
    if ($entity_id !== NULL && $entity_type === NULL) {
      throw new \InvalidArgumentException('Give the entity type as well as the ID.');
    }
    $limit = max(1, min(10000, (int) $options['limit']));
    $storage = $this->entityTypeManager->getStorage('editorial_note_thread');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, $limit);
    if ($status !== 'all') {
      $query->condition('resolved', (int) ($status === 'resolved'));
    }
    if ($entity_type !== NULL) {
      $query->condition('entity_type', $entity_type);
    }
    if ($entity_id !== NULL) {
      $query->condition('entity_id', (int) $entity_id);
    }
    $rows = [];
    foreach (array_chunk($query->execute(), 100) as $chunk) {
      $threads = $storage->loadMultiple($chunk);
      $messages = $this->manager->loadMessages(array_map('intval', array_keys($threads)));
      foreach ($threads as $thread) {
        assert($thread instanceof NoteThreadInterface);
        $rows[(int) $thread->id()] = [
          'id' => (int) $thread->id(),
          'content' => $thread->getHostEntityTypeId() . '/' . $thread->getHostEntityId(),
          'field' => $thread->getFieldName() . ($thread->getDelta() ? '[' . $thread->getDelta() . ']' : ''),
          'langcode' => $thread->getHostLangcode(),
          'status' => $thread->isResolved() ? 'resolved' : 'open',
          'detached' => $thread->isDetached() ? 'yes' : 'no',
          'quote' => Unicode::truncate($thread->getAnchor()->exact, 60, TRUE, TRUE),
          'messages' => count($messages[(int) $thread->id()] ?? []),
          'changed' => date('Y-m-d H:i', $thread->getChangedTime()),
        ];
      }
    }
    return new RowsOfFields($rows);
  }

  /**
   * Deletes resolved notes with no activity for a number of days.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'editorial-notes:purge-resolved', aliases: ['enp'])]
  #[CLI\Option(name: 'older-than', description: 'Days since the note last changed.')]
  #[CLI\Usage(name: 'drush editorial-notes:purge-resolved --older-than=180', description: 'Delete resolved notes untouched for six months.')]
  public function purgeResolved(array $options = ['older-than' => 90]): void {
    $days = (int) $options['older-than'];
    if ($days < 1) {
      throw new \InvalidArgumentException('--older-than must be at least 1 day.');
    }
    if (!$this->io()->confirm((string) $this->t('Delete every resolved note with no activity for @days days, with its replies?', ['@days' => $days]))) {
      return;
    }
    $total = 0;
    do {
      $count = $this->manager->purgeResolved($days * 86400, 100);
      $total += $count;
    } while ($count === 100);
    $this->io()->success((string) $this->t('Deleted @count resolved notes.', ['@count' => $total]));
  }

}
