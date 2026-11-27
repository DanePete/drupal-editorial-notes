<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Exception;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Thrown when content would go live with open notes and the gate is on.
 *
 * Forms, the moderation control, the Publish action, REST and JSON:API all
 * refuse before saving and say why. This is what any other save meets: a
 * script, a Drush command, a module that publishes on its own. The entity
 * storage wraps it in an EntityStorageException, so callers catch that and
 * find this as its previous exception.
 *
 * To publish anyway, resolve the notes, save as an account with the "Publish
 * with open notes" permission, mark the save as syncing when it copies a
 * decision made elsewhere, or turn the gate off.
 */
final class PublishingBlockedException extends \RuntimeException {

  public function __construct(
    public readonly ContentEntityInterface $entity,
    public readonly TranslatableMarkup $reason,
  ) {
    parent::__construct(sprintf(
      'Not publishing %s %s (%s): %s',
      $entity->getEntityTypeId(),
      $entity->id(),
      $entity->language()->getId(),
      PlainTextOutput::renderFromHtml((string) $reason),
    ));
  }

}
