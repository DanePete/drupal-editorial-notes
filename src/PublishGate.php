<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Decides whether open notes stop content going live.
 *
 * One rule, asked by every way content can go live:
 * - The translation was live when the revision this save starts from is the
 *   current default revision in storage and that translation of it is
 *   published. A translation the stored default revision lacks was not
 *   live, nor was anything saved from another revision: a forward draft, a
 *   revision being reverted to, a revision being made the default. Two
 *   saves of live content that start elsewhere still count as edits of it:
 *   a copy that was loaded as the live revision and saved after a newer one
 *   (an outdated copy), and an object rebuilt from values, which says no
 *   revision it starts from and is judged against what is live now.
 * - It will be live when this save leaves it published as the default
 *   revision: a published moderation state under a workflow, or the
 *   Published flag on a default revision without one.
 * - Going live is will-be-live after was-not-live. Saving the live revision
 *   of live content is never blocked, so an urgent fix to live content does
 *   not wait on a review conversation.
 *
 * Open notes are counted under the stored language as well as the new one,
 * so changing the content's language in the same save changes nothing.
 * Every translation a save takes live is judged, not just the one being
 * edited: with Published shared across translations, publishing the
 * original publishes them all.
 *
 * The paths that ask: the edit form, REST and JSON:API through a validation
 * constraint; Content Moderation's "Change to" control and the revision
 * revert forms through validate handlers; the Publish bulk action,
 * Scheduler and Workspaces publishing through checkPublish(); and, for
 * anything else that saves content, a check just before the save.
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

  /**
   * What each loaded or saved object holds: its revision, and if default.
   *
   * Keyed by the object, so a copy made later (a revert's new revision, a
   * form's working copy) is never mistaken for it. Only two numbers per
   * object: whether a translation was published is read from the revision
   * itself, and only when it decides a save.
   *
   * @var \WeakMap<\Drupal\Core\Entity\ContentEntityInterface, array{revision: int, default: bool}>
   */
  protected \WeakMap $loadedLive;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteHosts $hosts,
    protected NoteManager $manager,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
  ) {
    $this->loadedLive = new \WeakMap();
  }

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
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $stored
   *   The stored default revision, when the caller has loaded it already.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why the save may not happen, or NULL when it may.
   */
  public function checkSave(ContentEntityInterface $entity, AccountInterface $account, ?string $field_name = NULL, ?ContentEntityInterface $stored = NULL): ?TranslatableMarkup {
    // The existence check is one indexed query, so content without open notes
    // never loads its stored revision here.
    if (!$this->applies($entity) || !$this->manager->hasOpenNotes($entity->getEntityTypeId(), (int) $entity->id()) || !$this->willBeLive($entity, $field_name)) {
      return NULL;
    }
    $stored ??= $this->storedDefault($entity);
    if ($this->wasLive($entity, $stored)) {
      return NULL;
    }
    return $this->reason($entity, $account, $this->noteLangcodes($entity, $stored));
  }

  /**
   * Checks the other translations a save takes live.
   *
   * Saving one translation saves them all. A translation whose stored version
   * this save changes is judged by the same rule: new, any field different
   * (untranslatable ones included, which core's change check can skip), or
   * published along with the one being saved because Published is shared.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is saving it.
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $stored
   *   The stored default revision, when the caller has loaded it already.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why the save may not happen, naming the translation, or NULL.
   */
  public function checkOtherTranslations(ContentEntityInterface $entity, AccountInterface $account, ?ContentEntityInterface $stored = NULL): ?TranslatableMarkup {
    if (!$this->applies($entity) || !$this->manager->hasOpenNotes($entity->getEntityTypeId(), (int) $entity->id())) {
      return NULL;
    }
    $own = $entity->language()->getId();
    $languages = $entity->getTranslationLanguages();
    unset($languages[$own]);
    if (!$languages) {
      return NULL;
    }
    $stored ??= $this->storedDefault($entity);
    // With Published shared, a published original publishes every translation.
    $published_key = (string) $entity->getEntityType()->getKey('published');
    $shared = $published_key !== '' && $entity->hasField($published_key) && !$entity->getFieldDefinition($published_key)?->isTranslatable();
    $publishes_all = $shared && $this->willBeLive($entity);
    foreach (array_keys($languages) as $langcode) {
      $translation = $entity->getTranslation((string) $langcode);
      if (!$publishes_all && !$this->changesStored($translation, $stored)) {
        continue;
      }
      if (!$publishes_all && !$this->willBeLive($translation)) {
        continue;
      }
      if ($this->wasLive($translation, $stored)) {
        continue;
      }
      $langcodes = $this->noteLangcodes($translation, $stored);
      if ($this->reason($translation, $account, $langcodes) !== NULL) {
        return new TranslatableMarkup('Publishing this also publishes the @language translation, which has open notes (@count). Resolve them before publishing.', [
          '@language' => $translation->language()->getName(),
          '@count' => $this->manager->countOpen($translation, $langcodes),
        ]);
      }
    }
    return NULL;
  }

  /**
   * Whether the gate could hold back a save of this content at all.
   *
   * It is on, the content is a kind notes are kept for, and some note on it
   * is open: one indexed query, so other saves pay nothing more.
   */
  public function mayHold(ContentEntityInterface $entity): bool {
    return $this->applies($entity) && $this->manager->hasOpenNotes($entity->getEntityTypeId(), (int) $entity->id());
  }

  /**
   * Returns the field that publishes this content, for the constraint.
   */
  public function publishingField(ContentEntityInterface $entity): string {
    return $this->moderationInformation?->isModeratedEntity($entity) ? 'moderation_state' : (string) $entity->getEntityType()->getKey('published');
  }

  /**
   * Remembers the revision objects hold when they are loaded or saved.
   *
   * Called from hook_entity_load(), and from the insert and update hooks so
   * an object's record follows its own saves. It creates no translation
   * objects: this runs on every load while the gate is on, front end
   * included.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface[] $entities
   *   Objects just loaded from storage, or just saved.
   * @param bool $saved
   *   TRUE from the insert and update hooks, which run before the object's
   *   loaded revision ID moves to the revision just saved.
   */
  public function rememberLoaded(array $entities, bool $saved = FALSE): void {
    foreach ($entities as $entity) {
      if (!$entity->getEntityType()->isRevisionable()) {
        continue;
      }
      $revision = $saved ? $entity->getRevisionId() : $entity->getLoadedRevisionId();
      $this->loadedLive[$entity->getUntranslated()] = [
        'revision' => (int) $revision,
        'default' => $entity->isDefaultRevision(),
      ];
    }
  }

  /**
   * Checks a path that publishes by its nature.
   *
   * An action, Scheduler, a workspace being published: the content will be
   * live after it, so only whether it was live already decides, for it and
   * for any other translation it takes live with it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation about to be published, as the path holds it.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is publishing it.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why it may not be published, or NULL when it may.
   */
  public function checkPublish(ContentEntityInterface $entity, AccountInterface $account): ?TranslatableMarkup {
    if (!$this->applies($entity) || !$this->manager->hasOpenNotes($entity->getEntityTypeId(), (int) $entity->id())) {
      return NULL;
    }
    $stored = $this->storedDefault($entity);
    if ($this->wasLive($entity, $stored)) {
      return NULL;
    }
    $reason = $this->reason($entity, $account, $this->noteLangcodes($entity, $stored));
    if ($reason !== NULL) {
      return $reason;
    }
    // With Published shared, publishing this translation publishes the
    // others, so they are judged as the save will find them: on a published
    // copy, which leaves the object the path holds untouched.
    $candidate = clone $entity;
    if ($candidate instanceof EntityPublishedInterface && !$this->moderationInformation?->isModeratedEntity($candidate)) {
      $candidate->setPublished();
    }
    return $this->checkOtherTranslations($candidate, $account, $stored);
  }

  /**
   * Whether a save takes content live: see the class description.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved.
   * @param string|null $field_name
   *   Only answer for this field; see willBeLive().
   */
  public function goesLive(ContentEntityInterface $entity, ?string $field_name = NULL): bool {
    return $this->willBeLive($entity, $field_name) && !$this->wasLive($entity, $this->storedDefault($entity));
  }

  /**
   * Whether this save leaves the translation published as the default revision.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved.
   * @param string|null $field_name
   *   Only answer for this field: "moderation_state" for moderated content,
   *   the published field otherwise. NULL for whichever applies.
   */
  public function willBeLive(ContentEntityInterface $entity, ?string $field_name = NULL): bool {
    if ($this->moderationInformation?->isModeratedEntity($entity)) {
      if (($field_name !== NULL && $field_name !== 'moderation_state') || !$entity->hasField('moderation_state') || $entity->get('moderation_state')->isEmpty()) {
        return FALSE;
      }
      $type = $this->moderationInformation->getWorkflowForEntity($entity)?->getTypePlugin();
      $state_id = (string) $entity->get('moderation_state')->value;
      $state = $type && $type->hasState($state_id) ? $type->getState($state_id) : NULL;
      // Content Moderation requires every published state to be a default
      // revision state, so a published state always becomes the live one.
      return $state instanceof ContentModerationState && $state->isPublishedState();
    }
    $published_key = (string) $entity->getEntityType()->getKey('published');
    if (($field_name !== NULL && $field_name !== $published_key) || !$entity instanceof EntityPublishedInterface || !$entity->isPublished()) {
      return FALSE;
    }
    return !$entity->getEntityType()->isRevisionable() || $entity->isDefaultRevision();
  }

  /**
   * Whether the translation was live before this save.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being saved or published.
   * @param \Drupal\Core\Entity\ContentEntityInterface|null $stored
   *   The content's current default revision in storage, from
   *   storedDefault().
   */
  public function wasLive(ContentEntityInterface $entity, ?ContentEntityInterface $stored): bool {
    if ($stored === NULL) {
      return FALSE;
    }
    $translation = $this->storedTranslation($entity, $stored);
    if (!$translation instanceof EntityPublishedInterface || !$translation->isPublished()) {
      return FALSE;
    }
    if (!$entity->getEntityType()->isRevisionable()) {
      return TRUE;
    }
    $loaded = $entity->getLoadedRevisionId();
    // An object rebuilt from values says no revision it starts from; it is
    // judged against what is live now, as an edit of it. Code that rebuilds
    // an entity from an older revision's values without its revision ID is
    // reverting by hand, a choice made in code like setting the syncing
    // flag, so it is trusted the same way.
    if (empty($loaded) || (int) $loaded === (int) $stored->getRevisionId()) {
      return TRUE;
    }
    // A save that starts from any other revision than the live one puts other
    // text live: a forward draft, a reverted revision, a promoted one. The
    // exception is an outdated copy of live content: an object that still
    // holds the revision it held when it was loaded or last saved, which was
    // the default revision then and published in this translation, and which
    // a newer default has since replaced. An object's own later save moves its
    // loaded revision ID, so a draft saved from it is never mistaken for one.
    $record = $this->loadedLive[$entity->getUntranslated()] ?? NULL;
    if ($record === NULL || !$record['default'] || $record['revision'] !== (int) $loaded || !$this->isOutdatedCopy($entity, $stored)) {
      return FALSE;
    }
    return $this->wasPublishedIn((int) $loaded, $entity);
  }

  /**
   * Whether a stored revision was published in a translation.
   *
   * Read from the revision itself, which never changes once saved; this runs
   * only on the rare path of an outdated copy.
   */
  protected function wasPublishedIn(int $revision_id, ContentEntityInterface $entity): bool {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!$storage instanceof RevisionableStorageInterface) {
      return FALSE;
    }
    $revision = $storage->loadRevision($revision_id);
    if (!$revision instanceof ContentEntityInterface) {
      return FALSE;
    }
    $translation = $entity->isDefaultTranslation() ? $revision->getUntranslated() : ($revision->hasTranslation($entity->language()->getId()) ? $revision->getTranslation($entity->language()->getId()) : NULL);
    return $translation instanceof EntityPublishedInterface && $translation->isPublished();
  }

  /**
   * Whether an object's loaded revision was superseded by the stored default.
   *
   * Only a revision older than the stored default can be an outdated copy of
   * it; a revision saved later than the default is a forward draft.
   */
  protected function isOutdatedCopy(ContentEntityInterface $entity, ContentEntityInterface $stored): bool {
    return (int) $entity->getLoadedRevisionId() < (int) $stored->getRevisionId();
  }

  /**
   * Whether a translation differs from its stored version in any way.
   *
   * Unlike core's hasTranslationChanges(), untranslatable fields always
   * count, and the comparison is with the stored default revision.
   */
  protected function changesStored(ContentEntityInterface $translation, ?ContentEntityInterface $stored): bool {
    if ($stored === NULL || !$stored->hasTranslation($translation->language()->getId())) {
      return TRUE;
    }
    $before = $stored->getTranslation($translation->language()->getId());
    $entity_type = $translation->getEntityType();
    $skip = $entity_type instanceof ContentEntityTypeInterface ? array_values($entity_type->getRevisionMetadataKeys()) : [];
    $skip[] = (string) $entity_type->getKey('revision');
    foreach ($translation->getFieldDefinitions() as $name => $definition) {
      if ($definition->isComputed() || in_array($name, $skip, TRUE) || !$before->hasField($name)) {
        continue;
      }
      if ($translation->get($name)->filterEmptyItems()->hasAffectingChanges($before->get($name)->filterEmptyItems(), $translation->language()->getId())) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Loads the content's current default revision from storage.
   */
  public function storedDefault(ContentEntityInterface $entity): ?ContentEntityInterface {
    $id = $entity->id();
    if ($entity->isNew() || $id === NULL) {
      return NULL;
    }
    $stored = $this->entityTypeManager->getStorage($entity->getEntityTypeId())->loadUnchanged($id);
    return $stored instanceof ContentEntityInterface ? $stored : NULL;
  }

  /**
   * Returns the stored counterpart of a translation, if it has one.
   *
   * The original is matched with the stored original whatever its language,
   * so a save that changes the language compares like with like; any other
   * translation is matched by language.
   */
  protected function storedTranslation(ContentEntityInterface $entity, ContentEntityInterface $stored): ?ContentEntityInterface {
    if ($entity->isDefaultTranslation()) {
      return $stored->getUntranslated();
    }
    $langcode = $entity->language()->getId();
    return $stored->hasTranslation($langcode) ? $stored->getTranslation($langcode) : NULL;
  }

  /**
   * Returns the language codes the translation's open notes may be under.
   *
   * The ones its form shows, plus the stored language of the original when
   * this save changes it: the notes move to the new code only after the save.
   *
   * @return string[]
   *   Language codes.
   */
  protected function noteLangcodes(ContentEntityInterface $entity, ?ContentEntityInterface $stored): array {
    $langcodes = $this->hosts->visibleLangcodes($entity);
    if ($stored !== NULL && $entity->isDefaultTranslation()) {
      $langcodes[] = $stored->getUntranslated()->language()->getId();
    }
    return array_values(array_unique($langcodes));
  }

  /**
   * Explains why open notes stop an account publishing a translation.
   *
   * This does not ask whether the content is going live; the callers know.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is publishing it.
   * @param string[]|null $langcodes
   *   The language codes its notes may be under, or NULL for the ones its
   *   form shows.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The reason, or NULL when nothing stops it.
   */
  public function reason(ContentEntityInterface $entity, AccountInterface $account, ?array $langcodes = NULL): ?TranslatableMarkup {
    if ($account->hasPermission(self::BYPASS_PERMISSION)) {
      return NULL;
    }
    $total = $this->manager->countOpen($entity, $langcodes);
    if (!$total) {
      return NULL;
    }
    $can_see_notes = $this->hosts->access($entity, $account)->isAllowed();
    $visible = $can_see_notes ? $this->manager->countThreads($entity, FALSE, $account, $langcodes) : 0;
    if ($this->scope() === self::SCOPE_NOTE_USERS) {
      // Someone who cannot see a note could neither read nor resolve it, so
      // here it does not hold them back.
      return $visible ? new TranslatableMarkup('This content has open notes (@count). Resolve them before publishing.', ['@count' => $visible]) : NULL;
    }
    if ($visible === $total) {
      return new TranslatableMarkup('This content has open notes (@count). Resolve them before publishing.', ['@count' => $total]);
    }
    $names = $this->names($this->manager->hiddenOpenNoteOwners($entity, $account, $can_see_notes, $langcodes));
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
