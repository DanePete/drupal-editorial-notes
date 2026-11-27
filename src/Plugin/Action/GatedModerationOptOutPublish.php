<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Action;

use Drupal\content_moderation\Plugin\Action\ModerationOptOutPublish;

/**
 * Content Moderation's Publish action, gated for content without a workflow.
 *
 * Content Moderation already refuses to publish moderated content this way;
 * the gate covers the bundles it leaves alone. Swapped in by
 * EditorialNotesHooks::actionInfoAlter() only when Content Moderation's class
 * is the one in place.
 */
class GatedModerationOptOutPublish extends ModerationOptOutPublish {

  use PublishGateActionTrait;

}
