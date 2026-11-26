<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\field;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\ResultRow;

/**
 * Shows the label of the field a note is on.
 */
#[ViewsField('editorial_notes_field_label')]
class HostFieldLabel extends HostFieldBase {

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values): MarkupInterface|string {
    $thread = $this->getThread($values);
    if (!$thread) {
      return '';
    }
    $host = $this->getHost($thread);
    $definition = $host?->getFieldDefinition($thread->getFieldName());
    $build = ['#plain_text' => $definition ? (string) $definition->getLabel() : $thread->getFieldName()];
    if ($host) {
      CacheableMetadata::createFromObject($host)->applyTo($build);
    }
    return $this->renderBuild($build);
  }

}
