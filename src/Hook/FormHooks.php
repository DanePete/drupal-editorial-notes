<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\editorial_notes\Form\EntityFormIntegration;

/**
 * Form hooks that put notes on content edit forms.
 */
class FormHooks {

  public function __construct(protected EntityFormIntegration $integration) {}

  /**
   * Implements hook_field_widget_single_element_form_alter().
   *
   * @param array<mixed> $element
   *   The widget element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $context
   *   The widget context.
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function widgetAlter(array &$element, FormStateInterface $form_state, array $context): void {
    $this->integration->alterWidget($element, $form_state, $context);
  }

  /**
   * Implements hook_form_alter().
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $this->integration->alterForm($form, $form_state);
  }

}
