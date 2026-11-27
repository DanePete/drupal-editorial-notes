<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the notes panel on a taxonomy term's edit form.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OtherEntityFormTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['taxonomy', 'ckeditor5', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Claro where this codebase has it; Drupal 12 core's default admin theme
    // where it does not.
    $this->defaultTheme = $this->firstAvailableTheme(['claro', 'default_admin']);
    parent::setUp();
  }

  /**
   * The term form gets the panel, on its description.
   */
  public function testTermForm(): void {
    $this->createNotesFormat();
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    $term = Term::create([
      'vid' => 'topics',
      'name' => 'Northwind',
      'description' => ['value' => '<p>Suppliers of acme parts.</p>', 'format' => 'notes_html'],
    ]);
    $term->save();
    $this->drupalLogin($this->drupalCreateUser([
      'access editorial notes',
      'edit terms in topics',
      'use text format notes_html',
    ]));
    $this->drupalGet($term->toUrl('edit-form'));
    $this->assertSession()->elementExists('css', 'aside[data-editorial-notes-panel]');
    $this->assertSession()->elementAttributeContains('css', 'textarea[name="description[0][value]"]', 'data-editorial-notes-field', 'description');
    $this->assertSession()->elementExists('css', 'input[name="editorial_notes_anchors"]');
  }

}
