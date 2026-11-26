<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The reactions people can add to a message.
 *
 * Reactions are a fixed set with names rather than free emoji, so every one
 * has a translatable label that screen readers announce ("Thumbs up, 3,
 * including you") instead of an emoji's Unicode name.
 */
class ReactionCatalogue {

  /**
   * Every reaction key, in display order.
   *
   * @see config/schema/editorial_notes.schema.yml
   */
  public const KEYS = ['thumbs_up', 'check', 'eyes', 'heart', 'celebrate', 'thinking', 'smile'];

  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  /**
   * Returns every reaction, enabled or not.
   *
   * @return array<string, array{emoji: string, label: \Drupal\Core\StringTranslation\TranslatableMarkup}>
   *   The reactions keyed by key.
   */
  public function all(): array {
    return [
      'thumbs_up' => ['emoji' => "\u{1F44D}", 'label' => new TranslatableMarkup('Thumbs up')],
      'check' => ['emoji' => "\u{2705}", 'label' => new TranslatableMarkup('Done')],
      'eyes' => ['emoji' => "\u{1F440}", 'label' => new TranslatableMarkup('Looking into it')],
      'heart' => ['emoji' => "\u{2764}\u{FE0F}", 'label' => new TranslatableMarkup('Love it')],
      'celebrate' => ['emoji' => "\u{1F389}", 'label' => new TranslatableMarkup('Celebrate')],
      'thinking' => ['emoji' => "\u{1F914}", 'label' => new TranslatableMarkup('Thinking')],
      'smile' => ['emoji' => "\u{1F604}", 'label' => new TranslatableMarkup('Smile')],
    ];
  }

  /**
   * Returns the reactions the site offers, in display order.
   *
   * @return array<string, array{emoji: string, label: \Drupal\Core\StringTranslation\TranslatableMarkup}>
   *   The enabled reactions keyed by key; empty when reactions are off.
   */
  public function enabled(): array {
    $keys = (array) $this->configFactory->get('editorial_notes.settings')->get('reactions');
    return array_intersect_key($this->all(), array_flip(array_filter($keys, 'is_string')));
  }

  /**
   * Whether a reaction key is offered.
   */
  public function isEnabled(string $key): bool {
    return isset($this->enabled()[$key]);
  }

}
