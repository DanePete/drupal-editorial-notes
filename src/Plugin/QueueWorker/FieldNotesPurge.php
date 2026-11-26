<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Deletes the notes of a deleted field, a chunk at a time.
 */
#[QueueWorker(
  id: self::QUEUE,
  title: new TranslatableMarkup('Delete notes on deleted fields'),
  cron: ['time' => 30],
)]
class FieldNotesPurge extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The queue name.
   */
  public const QUEUE = 'editorial_notes_field_purge';

  /**
   * How many notes one item deletes before queueing the rest.
   */
  public const CHUNK = 100;

  /**
   * Constructs the queue worker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueueFactory $queueFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('queue'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !is_string($data['entity_type'] ?? NULL) || !is_string($data['field_name'] ?? NULL) || !is_int($data['before'] ?? NULL)) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('editorial_note_thread');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $data['entity_type'])
      ->condition('field_name', $data['field_name'])
      // A field re-created under the same name keeps the notes made since.
      ->condition('created', $data['before'], '<=')
      ->range(0, self::CHUNK)
      ->execute();
    if ($ids) {
      $storage->delete($storage->loadMultiple($ids));
    }
    if (count($ids) === self::CHUNK) {
      $this->queueFactory->get(self::QUEUE)->createItem($data);
    }
  }

}
