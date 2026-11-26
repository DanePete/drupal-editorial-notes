<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteThreadInterface;

/**
 * Something happened to a note as a whole.
 */
class NoteThreadEvent extends Event {

  public function __construct(
    public readonly NoteThreadInterface $thread,
    public readonly AccountInterface $account,
  ) {}

}
