<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Entity;

use Drupal\user\EntityOwnerTrait;
use Drupal\user\UserInterface;

/**
 * Core's EntityOwnerTrait, with native return types.
 *
 * The core trait's methods have no native return types, which Drupal 12
 * reports as a deprecation in every class that uses it. These methods add
 * them and keep the trait's behavior.
 *
 * @internal
 */
trait TypedEntityOwnerTrait {

  use EntityOwnerTrait {
    getOwner as private traitGetOwner;
    setOwner as private traitSetOwner;
    getOwnerId as private traitGetOwnerId;
    setOwnerId as private traitSetOwnerId;
  }

  /**
   * {@inheritdoc}
   *
   * NULL when the owner field is empty or names an account that no longer
   * exists, as with core's trait.
   */
  public function getOwner(): ?UserInterface {
    return $this->traitGetOwner();
  }

  /**
   * {@inheritdoc}
   */
  public function setOwner(UserInterface $account): static {
    return $this->traitSetOwner($account);
  }

  /**
   * {@inheritdoc}
   */
  public function getOwnerId(): ?int {
    // Storage hands back IDs as strings; the interface promises int|null.
    $id = $this->traitGetOwnerId();
    return $id === NULL ? NULL : (int) $id;
  }

  /**
   * {@inheritdoc}
   */
  public function setOwnerId($uid): static {
    return $this->traitSetOwnerId($uid);
  }

}
