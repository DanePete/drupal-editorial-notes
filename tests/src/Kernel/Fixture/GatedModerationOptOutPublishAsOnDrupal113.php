<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel\Fixture;

use Drupal\editorial_notes\Plugin\Action\PublishGateActionTrait;

/**
 * GatedModerationOptOutPublish, on a parent built as Drupal 11.3 builds it.
 *
 * @see \Drupal\editorial_notes\Plugin\Action\GatedModerationOptOutPublish
 */
final class GatedModerationOptOutPublishAsOnDrupal113 extends ModerationOptOutPublishAsOnDrupal113 {

  use PublishGateActionTrait;

}
