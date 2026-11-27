<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Action;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\PublishGate;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Makes a Publish action skip content that open notes hold back.
 *
 * The bulk form on the content overview checks each item's access before it
 * runs the action, so content with open notes is reported as skipped rather
 * than failing the whole run at save time.
 */
trait PublishGateActionTrait {

  /**
   * The publishing gate.
   */
  protected PublishGate $publishGate;

  /**
   * Sets the publishing gate; the plugin factory calls this.
   */
  #[Required]
  public function setPublishGate(PublishGate $publish_gate): void {
    $this->publishGate = $publish_gate;
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $result = parent::access($object, $account, TRUE);
    assert($result instanceof AccessResult);
    if ($result->isAllowed() && $object instanceof ContentEntityInterface) {
      $reason = $this->publishGate->checkPublish($object, $account ?? \Drupal::currentUser());
      if ($reason !== NULL) {
        $this->messenger()->addWarning($this->t('%label was not published. @reason', [
          '%label' => (string) ($object->label() ?? $object->id()),
          '@reason' => $reason,
        ]));
        $result = AccessResult::forbidden((string) $reason)->setCacheMaxAge(0);
      }
    }
    return $return_as_object ? $result : $result->isAllowed();
  }

}
