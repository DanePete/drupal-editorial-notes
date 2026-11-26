<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\NoteManager;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;

/**
 * Sets up articles with a CKEditor 5 body and people who use notes.
 */
abstract class EditorialNotesKernelTestBase extends KernelTestBase {

  use ContentTypeCreationTrait;
  use EditorialNotesTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'editor',
    'ckeditor5',
    'node',
    'editorial_notes',
  ];

  /**
   * An editor who uses notes and can edit any article.
   */
  protected UserInterface $editor;

  /**
   * A second editor with the same rights.
   */
  protected UserInterface $reviewer;

  /**
   * Someone who can edit articles but has no notes permission.
   */
  protected UserInterface $noNotes;

  /**
   * Someone with the notes permission who cannot edit articles.
   */
  protected UserInterface $cannotEdit;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('editorial_note_thread');
    $this->installEntitySchema('editorial_note_message');
    $this->installSchema('editorial_notes', ['editorial_notes_reaction']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'filter', 'node', 'editorial_notes']);
    $this->createContentType(['type' => 'article']);
    $this->createNotesFormat();

    // Take user 1, who bypasses every permission check.
    $this->createUser([], 'site_owner');
    $edit = ['access content', 'edit any article content', 'access editorial notes'];
    $this->editor = $this->createUser($edit, 'acme_editor', FALSE, ['mail' => 'editor@example.test']);
    $this->reviewer = $this->createUser($edit, 'northwind_reviewer', FALSE, ['mail' => 'reviewer@example.test']);
    $this->noNotes = $this->createUser(['access content', 'edit any article content'], 'plain_editor', FALSE, ['mail' => 'plain@example.test']);
    $this->cannotEdit = $this->createUser(['access content', 'access editorial notes'], 'reader', FALSE, ['mail' => 'reader@example.test']);
  }

  /**
   * Returns the note manager.
   */
  protected function manager(): NoteManager {
    return $this->container->get('editorial_notes.manager');
  }

  /**
   * Makes an account the current user.
   */
  protected function actAs(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

}
