<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\UserInterface;

/**
 * A note: a conversation attached to a passage of a formatted text field.
 *
 * The thread holds the anchor and the open or resolved state; what people
 * wrote lives in its messages, the first of which is the note itself.
 */
interface NoteThreadInterface extends ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  /**
   * The language code of notes shared by every translation.
   *
   * A note on a field that is not translatable is about text every
   * translation shares, so it shows on every translation's edit form.
   */
  public const SHARED_LANGCODE = LanguageInterface::LANGCODE_NOT_APPLICABLE;

  /**
   * The CKEditor 5 marker group that anchors notes in the editor.
   */
  public const MARKER_GROUP = 'editorialNote';

  /**
   * Returns the entity type ID of the content the note is on.
   */
  public function getHostEntityTypeId(): string;

  /**
   * Returns the ID of the content the note is on.
   */
  public function getHostEntityId(): int;

  /**
   * Returns the translation the note belongs to, or SHARED_LANGCODE.
   */
  public function getHostLangcode(): string;

  /**
   * Returns the machine name of the field the note is on.
   */
  public function getFieldName(): string;

  /**
   * Returns the field item delta the note is on.
   */
  public function getDelta(): int;

  /**
   * Returns the revision whose text the anchor was last saved against.
   */
  public function getHostRevisionId(): ?int;

  /**
   * Sets the revision whose text the anchor describes.
   */
  public function setHostRevisionId(?int $revision_id): static;

  /**
   * Moves the note to another field or field item.
   */
  public function setLocation(string $field_name, int $delta): static;

  /**
   * Returns where the note is attached.
   */
  public function getAnchor(): Anchor;

  /**
   * Sets where the note is attached.
   */
  public function setAnchor(Anchor $anchor): static;

  /**
   * Whether the editor last failed to find the quoted text.
   */
  public function isDetached(): bool;

  /**
   * Records whether the editor could find the quoted text.
   */
  public function setDetached(bool $detached): static;

  /**
   * Whether the note is resolved.
   */
  public function isResolved(): bool;

  /**
   * Marks the note resolved by a user at a time.
   */
  public function resolve(int $uid, int $time): static;

  /**
   * Reopens a resolved note.
   */
  public function reopen(): static;

  /**
   * Returns who resolved the note, if it is resolved.
   */
  public function getResolvedBy(): ?UserInterface;

  /**
   * Returns when the note was resolved, if it is.
   */
  public function getResolvedTime(): ?int;

  /**
   * Returns the CKEditor 5 marker name for this note.
   */
  public function getMarkerName(): string;

}
