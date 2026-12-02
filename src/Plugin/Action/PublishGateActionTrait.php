<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Action;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\PublishGate;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes a Publish action skip content that open notes hold back.
 *
 * The bulk form on the content overview checks each item's access before it
 * runs the action, so content with open notes is reported as skipped rather
 * than failing the whole run at save time.
 */
trait PublishGateActionTrait {

  /**
   * The publishing gate.
   */
  protected PublishGate $publishGate;

  /**
   * Builds the action as its parent does, then gives it the gate.
   *
   * The gate is set here, after the parent builds the plugin, because core
   * builds action plugins differently by version. Drupal 11.3's
   * EntityActionBase and ModerationOptOutPublish have their own create(),
   * which calls the constructor directly; only 11.4's autowiring
   * (PluginBase::create()) calls #[Required] setters, so a setter alone left
   * the gate unset on 11.3.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   *
   * @return static
   *   The action, with the gate set.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->publishGate = $container->get('editorial_notes.publish_gate');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $result = parent::access($object, $account, TRUE);
    assert($result instanceof AccessResult);
    if ($result->isAllowed() && $object instanceof ContentEntityInterface) {
      $reason = $this->publishGate->checkPublish($object, $account ?? \Drupal::currentUser());
      if ($reason !== NULL) {
        $this->messenger()->addWarning($this->t('%label was not published. @reason', [
          '%label' => (string) ($object->label() ?? $object->id()),
          '@reason' => $reason,
        ]));
        $result = AccessResult::forbidden((string) $reason)->setCacheMaxAge(0);
      }
    }
    return $return_as_object ? $result : $result->isAllowed();
  }

}
