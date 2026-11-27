<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\NoteThreadInterface;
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
   *
   * An item names a deleted field storage (entity type and field name), or a
   * field removed from one bundle (with "bundle"), whose notes on that
   * bundle's content go while the field lives on elsewhere.
   */
  public function processItem($data): void {
    if (!is_array($data) || !is_string($data['entity_type'] ?? NULL) || !is_string($data['field_name'] ?? NULL) || !is_int($data['before'] ?? NULL)) {
      return;
    }
    $bundle = $data['bundle'] ?? NULL;
    if ($bundle !== NULL && !is_string($bundle)) {
      return;
    }
    $after = is_int($data['after'] ?? NULL) ? $data['after'] : 0;
    $storage = $this->entityTypeManager->getStorage('editorial_note_thread');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', $data['entity_type'])
      ->condition('field_name', $data['field_name'])
      // A field re-created under the same name keeps the notes made since.
      ->condition('created', $data['before'], '<=')
      ->condition('id', $after, '>')
      ->sort('id')
      ->range(0, self::CHUNK)
      ->execute();
    if (!$ids) {
      return;
    }
    $threads = $storage->loadMultiple($ids);
    if ($bundle !== NULL) {
      $threads = $this->onBundle($threads, $data['entity_type'], $bundle);
    }
    if ($threads) {
      $storage->delete($threads);
    }
    if (count($ids) === self::CHUNK) {
      $this->queueFactory->get(self::QUEUE)->createItem(['after' => (int) max($ids)] + $data);
    }
  }

  /**
   * Keeps the notes whose content is of one bundle.
   *
   * @param \Drupal\Core\Entity\EntityInterface[] $threads
   *   Notes on one entity type.
   * @param string $entity_type_id
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   The notes on content of that bundle.
   */
  protected function onBundle(array $threads, string $entity_type_id, string $bundle): array {
    $host_ids = [];
    foreach ($threads as $thread) {
      if ($thread instanceof NoteThreadInterface) {
        $host_ids[] = $thread->getHostEntityId();
      }
    }
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return [];
    }
    $hosts = $this->entityTypeManager->getStorage($entity_type_id)->loadMultiple(array_unique($host_ids));
    return array_filter($threads, static function ($thread) use ($hosts, $bundle): bool {
      $host = $thread instanceof NoteThreadInterface ? ($hosts[$thread->getHostEntityId()] ?? NULL) : NULL;
      return $host !== NULL && $host->bundle() === $bundle;
    });
  }

}
