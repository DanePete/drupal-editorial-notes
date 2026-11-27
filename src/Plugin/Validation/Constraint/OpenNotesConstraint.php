<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Stops content going live while it has open notes, when the gate is on.
 *
 * It sits on two fields and acts on one of them: on moderation_state for
 * moderated content, and on the published field (such as a node's status)
 * for content without a workflow. The message comes from PublishGate, which
 * words it for the person saving: whether they can see the notes, and whom
 * to ask if not. The constraint takes no options, so core's constraint
 * factory builds it with no arguments.
 */
#[Constraint(
  id: 'EditorialNotesOpenNotes',
  label: new TranslatableMarkup('No open editorial notes when publishing', [], ['context' => 'Validation']),
)]
class OpenNotesConstraint extends SymfonyConstraint {
}
