<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\views\field;

use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\Element;
use Drupal\editorial_notes\Anchor;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\EntityField;
use Drupal\views\ResultRow;

/**
 * Shows a note's quoted text, or its context, as people read it.
 *
 * The editor stores inline objects in the passage, such as a line break or
 * an inline image, as U+FFFC, which any text formatter shows as a box. This
 * shows the text the way emails and labels do (Anchor::readable()), whatever
 * formatter the view picked.
 *
 * Sorting by this text is for administrators of notes, like the sort and
 * filter handlers on it, so for anyone else it is not click-sortable.
 * Views' table style click-sorts on any field the URL's "order" parameter
 * names, sortable or not: ViewsHooks::preBuild() drops such a sort from the
 * URL, and clickSort() here refuses it for any other style that asks.
 *
 * @see \Drupal\editorial_notes\Plugin\views\sort\RestrictedStandard
 * @see \Drupal\editorial_notes\Hook\ViewsHooks::preBuild()
 */
#[ViewsField('editorial_notes_quote')]
class QuotedText extends EntityField {

  /**
   * {@inheritdoc}
   */
  public function clickSortable(): bool {
    return $this->maySort() && parent::clickSortable();
  }

  /**
   * {@inheritdoc}
   *
   * For someone who cannot see every note, the listing checks the first
   * ViewsHooks::MAX_CHECKED notes in the query's order. Sorted by quoted
   * text, which of their own notes make that cut would depend on the text of
   * notes they cannot see.
   */
  public function clickSort($order): void {
    if ($this->maySort()) {
      parent::clickSort($order);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, array<string, mixed>>
   *   The items, each rendered as readable text.
   */
  public function getItems(ResultRow $values) {
    $items = parent::getItems($values);
    foreach ($items as &$item) {
      if (isset($item['raw']) && $item['raw'] instanceof FieldItemInterface) {
        $item['rendered'] = $this->readable($item['raw'], $item['rendered']);
      }
      elseif (isset($item['rendered']['#items'])) {
        // With field API classes on, the whole field is rendered at once.
        foreach (Element::children($item['rendered']) as $delta) {
          $raw = $item['rendered']['#items'][$delta] ?? NULL;
          if ($raw instanceof FieldItemInterface) {
            $item['rendered'][$delta] = $this->readable($raw, $item['rendered'][$delta]);
          }
        }
      }
    }
    return $items;
  }

  /**
   * Builds the readable text of a field item.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The quote, prefix or suffix.
   * @param array<string, mixed> $rendered
   *   What the formatter built, whose cacheability is kept.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function readable(FieldItemInterface $item, array $rendered): array {
    $build = ['#plain_text' => (new Anchor((string) $item->get('value')->getValue()))->readable()];
    BubbleableMetadata::createFromRenderArray($rendered)->applyTo($build);
    return $build;
  }

  /**
   * Whether the viewer may sort by quoted text.
   */
  protected function maySort(): bool {
    return $this->view->getUser()->hasPermission('administer editorial notes');
  }

}
