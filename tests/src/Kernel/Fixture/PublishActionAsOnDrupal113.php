<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel\Fixture;

use Drupal\Core\Action\Plugin\Action\PublishAction;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Core's Publish action, built the way Drupal 11.3 builds it.
 *
 * Drupal 11.3's EntityActionBase::create() calls the constructor itself, so
 * no #[Required] setter runs. Drupal 11.4 removed that create() in favor of
 * PluginBase's autowiring, which calls them. This is 11.3's create(), copied,
 * so a test on any core can build an action as 11.3 does.
 */
abstract class PublishActionAsOnDrupal113 extends PublishAction {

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
    );
  }

}
