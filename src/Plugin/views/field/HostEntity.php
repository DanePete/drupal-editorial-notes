<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\field;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\ResultRow;

/**
 * Shows the content a note is on, linked to the note on its edit form.
 */
#[ViewsField('editorial_notes_host')]
class HostEntity extends HostFieldBase {

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values): MarkupInterface|string {
    $thread = $this->getThread($values);
    if (!$thread) {
      return '';
    }
    $host = $this->getHost($thread);
    if (!$host) {
      return $this->renderBuild([
        '#markup' => $this->t('Deleted content'),
        '#cache' => ['tags' => [$thread->getHostEntityTypeId() . '_list']],
      ]);
    }
    $access = $host->access('update', NULL, TRUE);
    $build = ['#plain_text' => (string) $host->label()];
    if ($access->isAllowed() && $host->hasLinkTemplate('edit-form')) {
      $build = [
        '#type' => 'link',
        '#title' => (string) $host->label(),
        '#url' => $host->toUrl('edit-form', ['fragment' => 'editorial-note-' . $thread->uuid()]),
      ];
    }
    CacheableMetadata::createFromObject($host)->addCacheableDependency($access)->applyTo($build);
    return $this->renderBuild($build);
  }

}
