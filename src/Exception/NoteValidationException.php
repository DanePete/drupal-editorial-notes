<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Exception;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Thrown when a note, reply or anchor cannot be accepted as given.
 *
 * The message is meant for the person who sent the request, so it is carried
 * as translatable markup and shown in the notes panel as plain text.
 */
final class NoteValidationException extends \InvalidArgumentException {

  public function __construct(public readonly TranslatableMarkup $userMessage) {
    parent::__construct($userMessage->getUntranslatedString());
  }

}
