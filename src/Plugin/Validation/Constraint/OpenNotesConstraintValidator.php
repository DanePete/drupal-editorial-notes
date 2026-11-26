<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Plugin\Validation\Constraint;

use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Checks for open notes when content is about to go live.
 *
 * "Going live" is the move from an unpublished state to a published one. Saving
 * content that is already published is never blocked, so an urgent fix to
 * live content does not wait on a review conversation; notes still show on
 * the form for whoever makes the fix.
 */
class OpenNotesConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected NoteManager $manager,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('editorial_notes.hosts'),
      $container->get('editorial_notes.manager'),
      $container->has('content_moderation.moderation_information') ? $container->get('content_moderation.moderation_information') : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof FieldItemListInterface || !$this->configFactory->get('editorial_notes.settings')->get('block_publishing')) {
      return;
    }
    $entity = $value->getEntity();
    if (!$entity instanceof ContentEntityInterface || $entity->isNew() || !$this->hosts->isSupportedEntityType($entity->getEntityType())) {
      return;
    }
    if (!$this->goesLive($entity, (string) $value->getName())) {
      return;
    }
    if ($this->currentUser->hasPermission('publish with open editorial notes')) {
      return;
    }
    assert($constraint instanceof OpenNotesConstraint);
    $open = $this->manager->countOpen($entity);
    if ($open > 0) {
      $this->context->addViolation($constraint->message, ['@count' => $open]);
    }
  }

  /**
   * Whether this save takes the content from unpublished to published.
   */
  protected function goesLive(ContentEntityInterface $entity, string $field_name): bool {
    $moderated = $this->moderationInformation?->isModeratedEntity($entity) ?? FALSE;
    if ($field_name === 'moderation_state') {
      if (!$moderated || $entity->get('moderation_state')->isEmpty()) {
        return FALSE;
      }
      $type = $this->moderationInformation->getWorkflowForEntity($entity)?->getTypePlugin();
      $state_id = (string) $entity->get('moderation_state')->value;
      $state = $type && $type->hasState($state_id) ? $type->getState($state_id) : NULL;
      if (!$state instanceof ContentModerationState || !$state->isPublishedState()) {
        return FALSE;
      }
      return !$this->moderationInformation->getOriginalState($entity)->isPublishedState();
    }
    // The published field: only for content that has no workflow, where the
    // field itself is the switch.
    if ($moderated || !$entity instanceof EntityPublishedInterface || !$entity->isPublished()) {
      return FALSE;
    }
    // Compare with what is stored, as Content Moderation does: the revision
    // the form loaded, which loadRevision() serves without disturbing the
    // static cache of the entity being saved.
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    $original = $entity->getLoadedRevisionId() && $storage instanceof RevisionableStorageInterface
      ? $storage->loadRevision($entity->getLoadedRevisionId())
      : $storage->loadUnchanged((int) $entity->id());
    $langcode = $entity->language()->getId();
    if (!$original instanceof ContentEntityInterface || !$original->hasTranslation($langcode)) {
      // A translation published on its first save goes live.
      return TRUE;
    }
    $original = $original->getTranslation($langcode);
    return !($original instanceof EntityPublishedInterface && $original->isPublished());
  }

}
