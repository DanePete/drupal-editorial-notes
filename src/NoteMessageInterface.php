<?php

declare(strict_types=1);

namespace Drupal\editorial_notes;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * One message in a note: the note itself, or a reply to it.
 */
interface NoteMessageInterface extends ContentEntityInterface, EntityOwnerInterface, EntityChangedInterface {

  /**
   * Returns the note this message belongs to.
   */
  public function getThread(): ?NoteThreadInterface;

  /**
   * Returns the ID of the note this message belongs to.
   */
  public function getThreadId(): int;

  /**
   * Returns the message text, as plain text.
   */
  public function getBody(): string;

  /**
   * Sets the message text.
   */
  public function setBody(string $body): static;

  /**
   * Returns the IDs of the users the message mentions.
   *
   * @return int[]
   *   User IDs.
   */
  public function getMentionedUserIds(): array;

  /**
   * Sets the users the message mentions.
   *
   * @param int[] $uids
   *   User IDs.
   */
  public function setMentionedUserIds(array $uids): static;

  /**
   * Whether the text was changed after it was posted.
   */
  public function isEdited(): bool;

  /**
   * Records that the text was changed after it was posted.
   */
  public function setEdited(bool $edited): static;

}
