<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Action;

use Drupal\Core\Action\Plugin\Action\PublishAction;

/**
 * Core's Publish action, which leaves content with open notes unpublished.
 *
 * Swapped in for core's class by EditorialNotesHooks::actionInfoAlter().
 */
class GatedPublishAction extends PublishAction {

  use PublishGateActionTrait;

}
