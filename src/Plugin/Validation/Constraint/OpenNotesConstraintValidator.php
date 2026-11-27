<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\PublishGate;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Reports open notes when a validated save would take content live.
 *
 * This is how the edit form, REST and JSON:API learn about the gate: they
 * validate before saving, so the person gets the reason as a form error or a
 * 422 response. PublishGate holds the rules; see it for what "going live"
 * means and who is held back.
 */
class OpenNotesConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected PublishGate $gate,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('editorial_notes.publish_gate'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof FieldItemListInterface) {
      return;
    }
    $entity = $value->getEntity();
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    $field_name = (string) $value->getName();
    $reason = $this->gate->checkSave($entity, $this->currentUser, $field_name);
    // The other translations saved with this one, from the field that
    // publishes, so each save is reported once.
    if ($reason === NULL && $field_name === $this->gate->publishingField($entity)) {
      $reason = $this->gate->checkOtherTranslations($entity, $this->currentUser);
    }
    if ($reason !== NULL) {
      // The gate words the message for this person; its arguments are plain
      // values, so the violation escapes them exactly once.
      // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
      $this->context->addViolation($reason->getUntranslatedString(), $reason->getArguments());
    }
  }

}
