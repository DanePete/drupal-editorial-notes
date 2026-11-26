<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\field;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base for fields that show something about the content a note is on.
 *
 * Loads every row's content once per page, grouped by entity type, instead
 * of once per row.
 */
abstract class HostFieldBase extends FieldPluginBase {

  /**
   * The content of the current page's notes, keyed by entity type and ID.
   *
   * @var array<string, array<int, \Drupal\Core\Entity\ContentEntityInterface>>
   */
  protected array $hostEntities = [];

  /**
   * The note hosts service.
   */
  protected NoteHosts $hosts;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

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
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->hosts = $container->get('editorial_notes.hosts');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function preRender(&$values): void {
    $ids = [];
    foreach ($values as $row) {
      $thread = $this->getEntity($row);
      if ($thread instanceof NoteThreadInterface) {
        $ids[$thread->getHostEntityTypeId()][] = $thread->getHostEntityId();
      }
    }
    foreach ($ids as $entity_type_id => $entity_ids) {
      if (!$this->hosts->isSupportedEntityType($entity_type_id)) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      foreach ($storage->loadMultiple(array_unique($entity_ids)) as $id => $entity) {
        if ($entity instanceof ContentEntityInterface) {
          $this->hostEntities[$entity_type_id][(int) $id] = $entity;
        }
      }
    }
  }

  /**
   * Returns the note of a row.
   */
  protected function getThread(ResultRow $row): ?NoteThreadInterface {
    $thread = $this->getEntity($row);
    return $thread instanceof NoteThreadInterface ? $thread : NULL;
  }

  /**
   * Returns the content a row's note is on, in the note's translation.
   */
  protected function getHost(NoteThreadInterface $thread): ?ContentEntityInterface {
    $host = $this->hostEntities[$thread->getHostEntityTypeId()][$thread->getHostEntityId()] ?? NULL;
    return $host ? $this->hosts->translation($host, $thread->getHostLangcode()) : NULL;
  }

  /**
   * Renders a render array the way Views would, keeping its cache metadata.
   *
   * @param array<string, mixed> $build
   *   The render array.
   */
  protected function renderBuild(array $build): MarkupInterface|string {
    return $this->getRenderer()->render($build);
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    // Everything comes from the note entity Views already loads for the row.
  }

}
