<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Decides whether open notes stop content going live.
 *
 * "Going live" is the move from an unpublished state to a published one:
 * into a published moderation state under a workflow, or ticking Published
 * without one. Saving content that is already published is never blocked, so
 * an urgent fix to live content does not wait on a review conversation.
 *
 * Every way content goes live asks this service: the edit form and REST or
 * JSON:API through a validation constraint, Content Moderation's "Change to"
 * control, the Publish bulk action, Workspaces publishing, Scheduler, and,
 * for anything else that saves content, a check just before the save.
 */
class PublishGate {

  /**
   * Open notes hold back everyone who publishes, and cron and Drush.
   */
  public const SCOPE_EVERYONE = 'everyone';

  /**
   * Open notes hold back only people who can see them.
   */
  public const SCOPE_NOTE_USERS = 'note_users';

  /**
   * The permission that lets an account publish over open notes.
   */
  public const BYPASS_PERMISSION = 'publish with open editorial notes';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected NoteManager $manager,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
  ) {}

  /**
   * Whether the gate is turned on.
   */
  public function isOn(): bool {
    return (bool) $this->configFactory->get('editorial_notes.settings')->get('block_publishing');
  }

  /**
   * Who the gate holds back: one of the SCOPE_* constants.
   */
  public function scope(): string {
    $scope = $this->configFactory->get('editorial_notes.settings')->get('gate_scope');
    return $scope === self::SCOPE_NOTE_USERS ? self::SCOPE_NOTE_USERS : self::SCOPE_EVERYONE;
  }

  /**
   * Checks a save that is about to happen.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved, with its new values.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is saving it.
   * @param string|null $field_name
   *   For the validation constraint, the field it sits on; the check then
   *   only answers for the field that publishes this content, so a moderated
   *   save is not reported twice. NULL for any save.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why the save may not happen, or NULL when it may.
   */
  public function checkSave(ContentEntityInterface $entity, AccountInterface $account, ?string $field_name = NULL): ?TranslatableMarkup {
    // Counting open notes is one indexed query; working out whether the save
    // goes live may load the stored revision, so it comes second.
    if (!$this->applies($entity) || $this->manager->countOpen($entity) === 0 || !$this->goesLive($entity, $field_name)) {
      return NULL;
    }
    return $this->reason($entity, $account);
  }

  /**
   * Checks publishing content that is stored unpublished, as an action does.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The content as stored.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is publishing it.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why it may not be published, or NULL when it may.
   */
  public function checkPublish(ContentEntityInterface $entity, AccountInterface $account): ?TranslatableMarkup {
    if (!$this->applies($entity) || !$entity instanceof EntityPublishedInterface || $entity->isPublished()) {
      return NULL;
    }
    return $this->reason($entity, $account);
  }

  /**
   * Explains why open notes stop an account publishing a translation.
   *
   * This does not ask whether the content is going live; the callers know.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The reason, or NULL when nothing stops it.
   */
  public function reason(ContentEntityInterface $entity, AccountInterface $account): ?TranslatableMarkup {
    if ($account->hasPermission(self::BYPASS_PERMISSION)) {
      return NULL;
    }
    $total = $this->manager->countOpen($entity);
    if (!$total) {
      return NULL;
    }
    $can_see_notes = $this->hosts->access($entity, $account)->isAllowed();
    $visible = $can_see_notes ? $this->manager->countThreads($entity, FALSE, $account) : 0;
    if ($this->scope() === self::SCOPE_NOTE_USERS) {
      // Someone who cannot see a note could neither read nor resolve it, so
      // here it does not hold them back.
      return $visible ? new TranslatableMarkup('This content has open notes (@count). Resolve them before publishing.', ['@count' => $visible]) : NULL;
    }
    if ($visible === $total) {
      return new TranslatableMarkup('This content has open notes (@count). Resolve them before publishing.', ['@count' => $total]);
    }
    $names = $this->names($this->manager->hiddenOpenNoteOwners($entity, $account, $can_see_notes));
    $args = ['@count' => $total, '@hidden' => $total - $visible];
    if ($names === NULL) {
      return $visible === 0
        ? new TranslatableMarkup('This content has open notes (@count) that you cannot see. They must be resolved before it is published: ask an editor who works on its notes, or someone allowed to publish with open notes.', $args)
        : new TranslatableMarkup('This content has open notes (@count), and you cannot see @hidden of them. Resolve the ones you can, and ask an editor who works on its notes about the rest, or someone allowed to publish with open notes.', $args);
    }
    $args['@names'] = $names;
    return $visible === 0
      ? new TranslatableMarkup('This content has open notes (@count) that you cannot see. They must be resolved before it is published: ask @names, or someone allowed to publish with open notes.', $args)
      : new TranslatableMarkup('This content has open notes (@count), and you cannot see @hidden of them. Resolve the ones you can, and ask @names about the rest, or someone allowed to publish with open notes.', $args);
  }

  /**
   * Whether a save takes content from unpublished to published.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved.
   * @param string|null $field_name
   *   Only answer for this field: "moderation_state" for moderated content,
   *   the published field otherwise. NULL for whichever applies.
   */
  public function goesLive(ContentEntityInterface $entity, ?string $field_name = NULL): bool {
    $moderated = $this->moderationInformation?->isModeratedEntity($entity) ?? FALSE;
    if ($moderated) {
      if (($field_name !== NULL && $field_name !== 'moderation_state') || !$entity->hasField('moderation_state') || $entity->get('moderation_state')->isEmpty()) {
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
    // Content without a workflow: the published field is the switch.
    $published_key = (string) $entity->getEntityType()->getKey('published');
    if (($field_name !== NULL && $field_name !== $published_key) || !$entity instanceof EntityPublishedInterface || !$entity->isPublished()) {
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

  /**
   * Whether the gate has anything to say about saving this entity.
   *
   * New content has no notes yet. A save marked as syncing copies a decision
   * made elsewhere (a migration, a content deployment, Workspaces publishing,
   * which the gate checks before it starts), so it is not stopped here; nor
   * is a save inside a workspace, which publishes nothing yet.
   */
  protected function applies(ContentEntityInterface $entity): bool {
    if (!$this->isOn() || $entity->isNew() || $entity instanceof NoteThreadInterface || $entity instanceof NoteMessageInterface) {
      return FALSE;
    }
    // Saving in a workspace publishes nothing on the site; the gate runs
    // when the workspace is published (see WorkspacePublishGate).
    if ($this->hosts->inWorkspace()) {
      return FALSE;
    }
    if ($entity->isSyncing()) {
      return FALSE;
    }
    return $this->hosts->isSupportedEntityType($entity->getEntityType());
  }

  /**
   * Lists people by name for a message: "Ana, Ben and 2 others".
   *
   * @param int[] $uids
   *   User IDs; 0 for a deleted account, which is left out.
   *
   * @return string|null
   *   The names as plain text, for an "@" placeholder to escape once, or
   *   NULL when nobody can be named.
   */
  protected function names(array $uids): ?string {
    $uids = array_values(array_unique(array_filter($uids)));
    $names = [];
    foreach ($uids ? $this->entityTypeManager->getStorage('user')->loadMultiple(array_slice($uids, 0, 3)) : [] as $user) {
      $names[] = (string) $user->label();
    }
    if (!$names) {
      return NULL;
    }
    $others = count($uids) - count($names);
    if ($others > 0) {
      $list = new TranslatableMarkup('@names and @count others', [
        '@names' => implode(', ', $names),
        '@count' => $others,
      ]);
    }
    elseif (count($names) === 1) {
      return $names[0];
    }
    else {
      $last = array_pop($names);
      $list = new TranslatableMarkup('@names and @last', ['@names' => implode(', ', $names), '@last' => $last]);
    }
    return PlainTextOutput::renderFromHtml((string) $list);
  }

}
