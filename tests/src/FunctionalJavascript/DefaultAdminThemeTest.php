<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the panel under core's newer administration theme, Default Admin.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class DefaultAdminThemeTest extends EditorialNotesJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!in_array('default_admin', $this->coreAdminThemes(), TRUE)) {
      $this->markTestSkipped(sprintf('Default Admin ships with core from Drupal 11.4; this is Drupal %s.', \Drupal::VERSION));
    }
    $this->container->get('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->config('node.settings')->set('use_admin_theme', TRUE)->save();
    foreach ([$this->editor, $this->reviewer] as $account) {
      $role = $this->container->get('entity_type.manager')->getStorage('user_role')->load($account->getRoles(TRUE)[0]);
      $role?->grantPermission('view the administration theme')->save();
    }
  }

  /**
   * The panel sits in the form's sidebar and notes work as in Claro.
   *
   * Below 1024 pixels Default Admin keeps that sidebar closed, off-canvas;
   * starting a note opens it, or the note would go into a hidden panel.
   */
  public function testPanelInDefaultAdmin(): void {
    $node = $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p>');
    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->assertSame('default_admin', $this->getSession()->evaluateScript("drupalSettings.ajaxPageState.theme"));
    $this->assertTrue($this->getSession()->evaluateScript("!!document.querySelector('.layout-region--secondary .editorial-notes')"), 'The panel is in the sidebar.');
    // Narrow the window so the theme closes its sidebar, then start a note.
    $this->getSession()->resizeWindow(900, 800);
    $this->getSession()->executeScript("Drupal.adminSidebar.collapseSidebar();");
    $this->assertTrue($this->getSession()->wait(static::WAIT, "getComputedStyle(document.querySelector('.editorial-notes')).visibility === 'hidden'"), 'The theme closed its sidebar.');

    $this->selectText('lazy dog');
    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->click();
    $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
    $this->assertSame('open', $this->getSession()->evaluateScript("document.body.getAttribute('data-meta-sidebar')"), 'Starting a note opened the sidebar.');
    $this->assertTrue($this->getSession()->wait(static::WAIT, "getComputedStyle(document.querySelector('.editorial-notes')).visibility === 'visible'"));
    $textarea?->setValue('Which dog?');
    $this->getSession()->getPage()->pressButton('Post note');
    $this->waitForThread('lazy dog');
    $this->waitForHighlights(['lazy dog']);
    // On a wide screen the sidebar sits beside the form, clear of Save.
    $this->getSession()->resizeWindow(1280, 900);
    $this->saveForm();

    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['lazy dog']);
  }

}
