<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\field;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows how many replies a note has, counted for the whole page at once.
 */
#[ViewsField('editorial_notes_reply_count')]
class ReplyCount extends FieldPluginBase {

  /**
   * Message counts keyed by note ID.
   *
   * @var array<int, int>
   */
  protected array $counts = [];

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
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    assert($this->query instanceof Sql);
    $this->ensureMyTable();
    $this->field_alias = $this->query->addField($this->tableAlias, 'id');
  }

  /**
   * {@inheritdoc}
   */
  public function preRender(&$values): void {
    $ids = [];
    foreach ($values as $row) {
      $id = $this->getValue($row);
      if (is_numeric($id)) {
        $ids[] = (int) $id;
      }
    }
    if (!$ids) {
      return;
    }
    $rows = $this->entityTypeManager->getStorage('editorial_note_message')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('thread', array_unique($ids), 'IN')
      ->groupBy('thread')
      ->aggregate('id', 'COUNT')
      ->execute();
    foreach ($rows as $row) {
      $this->counts[(int) $row['thread']] = (int) $row['id_count'];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values): MarkupInterface|string {
    $id = (int) $this->getValue($values);
    // The first message is the note itself, not a reply.
    $replies = max(0, ($this->counts[$id] ?? 1) - 1);
    $build = [
      '#plain_text' => (string) $replies,
      '#cache' => ['tags' => ['editorial_note_message_list']],
    ];
    return $this->getRenderer()->render($build);
  }

}
