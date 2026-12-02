<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel\Fixture;

use Drupal\editorial_notes\Plugin\Action\PublishGateActionTrait;

/**
 * GatedPublishAction, on a parent built the way Drupal 11.3 builds it.
 *
 * @see \Drupal\editorial_notes\Plugin\Action\GatedPublishAction
 */
final class GatedPublishActionAsOnDrupal113 extends PublishActionAsOnDrupal113 {

  use PublishGateActionTrait;

}
