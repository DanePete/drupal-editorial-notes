<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\EventSubscriber;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\PublishGate;
use Drupal\workspaces\Event\WorkspacePublishEvent;
use Drupal\workspaces\WorkspaceManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stops a workspace being published while it would take noted content live.
 *
 * Publishing a workspace saves its revisions as syncing saves, which the
 * check before saving lets through, so the gate is applied here first: if
 * any content the workspace would publish goes live with open notes, the
 * whole publication stops, as Workspaces does for its own conflicts.
 */
class WorkspacePublishGate implements EventSubscriberInterface {

  use MessengerTrait;
  use StringTranslationTrait;

  /**
   * The event; spelled out so the container builds without Workspaces.
   */
  protected const PRE_PUBLISH = 'Drupal\workspaces\Event\WorkspacePrePublishEvent';

  public function __construct(
    protected PublishGate $gate,
    protected NoteHosts $hosts,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected ?WorkspaceManagerInterface $workspaceManager = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [self::PRE_PUBLISH => 'onPrePublish'];
  }

  /**
   * Checks the content a workspace is about to publish.
   */
  public function onPrePublish(WorkspacePublishEvent $event): void {
    if (!$this->workspaceManager || !$this->gate->isOn()) {
      return;
    }
    // Notes and their access belong to the live site, so the check runs
    // there, whatever workspace the person publishing has open.
    $blocked = $this->workspaceManager->executeOutsideWorkspace(fn (): array => $this->blocked($event->getPublishedRevisionIds()));
    if (!$blocked) {
      return;
    }
    $labels = array_slice(array_keys($blocked), 0, 5);
    $reason = $this->formatPlural(count($blocked),
      'The workspace was not published: %labels has open notes. @reason',
      'The workspace was not published: @count items have open notes, including %labels. @reason',
      ['%labels' => implode(', ', $labels), '@reason' => reset($blocked)],
    );
    $event->stopPublishing()->setPublishingStoppedReason($reason);
    // Workspaces reports a stopped publication only as a failure, so say why.
    $this->messenger()->addError($reason);
  }

  /**
   * Finds the content that open notes stop going live.
   *
   * @param array<string, array<int|string, int|string>> $tracked
   *   Revision IDs keyed by entity type, each mapped to its entity ID.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The gate's reasons, keyed by the content's label.
   */
  protected function blocked(array $tracked): array {
    $blocked = [];
    foreach ($tracked as $entity_type_id => $revisions) {
      if (!$this->hosts->isSupportedEntityType($entity_type_id)) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      if (!$storage instanceof RevisionableStorageInterface) {
        continue;
      }
      foreach (array_chunk($revisions, 50, TRUE) as $chunk) {
        $live = $storage->loadMultiple(array_values($chunk));
        foreach ($storage->loadMultipleRevisions(array_keys($chunk)) as $revision) {
          if (!$revision instanceof ContentEntityInterface) {
            continue;
          }
          $current = $live[$revision->id()] ?? NULL;
          foreach ($revision->getTranslationLanguages() as $langcode => $language) {
            $translation = $revision->getTranslation((string) $langcode);
            $before = $current instanceof ContentEntityInterface && $current->hasTranslation((string) $langcode) ? $current->getTranslation((string) $langcode) : NULL;
            if (!$this->goesLive($translation, $before)) {
              continue;
            }
            $reason = $this->gate->reason($before ?? $translation, $this->currentUser);
            if ($reason !== NULL) {
              $blocked[(string) $translation->label()] = $reason;
            }
          }
        }
      }
    }
    return $blocked;
  }

  /**
   * Whether a workspace revision publishes what is unpublished on the site.
   */
  protected function goesLive(ContentEntityInterface $revision, ?ContentEntityInterface $live): bool {
    if (!$revision instanceof EntityPublishedInterface || !$revision->isPublished()) {
      return FALSE;
    }
    return !$live instanceof EntityPublishedInterface || !$live->isPublished();
  }

}
