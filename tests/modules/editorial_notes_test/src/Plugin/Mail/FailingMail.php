<?php

declare(strict_types=1);

namespace Drupal\editorial_notes_test\Plugin\Mail;

use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A mail system that fails, or throws, as a test sets through state.
 */
#[Mail(
  id: 'editorial_notes_test_failing',
  label: new TranslatableMarkup('Failing mail'),
  description: new TranslatableMarkup('Fails every message, for tests.'),
)]
class FailingMail implements MailInterface, ContainerFactoryPluginInterface {

  /**
   * State key: TRUE to throw instead of returning FALSE.
   */
  public const THROW = 'editorial_notes_test.mail_throws';

  /**
   * State key: how many messages were tried.
   */
  public const ATTEMPTS = 'editorial_notes_test.mail_attempts';

  public function __construct(protected StateInterface $state) {}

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
    return new static($container->get('state'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $message
   *   The message.
   *
   * @return array<string, mixed>
   *   The message.
   */
  public function format(array $message) {
    return $message;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $message
   *   The message.
   */
  public function mail(array $message): bool {
    $this->state->set(self::ATTEMPTS, (int) $this->state->get(self::ATTEMPTS, 0) + 1);
    if ($this->state->get(self::THROW)) {
      // Real transports quote the recipient in their errors.
      throw new \RuntimeException('Could not deliver to ' . $message['to'] . ': the test mail server is down.');
    }
    return FALSE;
  }

}
