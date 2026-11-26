<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Stops content going live while it has open notes, when the gate is on.
 *
 * It sits on two fields and acts on one of them: on moderation_state for
 * moderated content, and on the published field (such as a node's status)
 * for content without a workflow.
 */
#[Constraint(
  id: 'EditorialNotesOpenNotes',
  label: new TranslatableMarkup('No open editorial notes when publishing', [], ['context' => 'Validation']),
)]
class OpenNotesConstraint extends SymfonyConstraint {

  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public string $message = 'This content has open notes (@count). Resolve them before publishing.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
