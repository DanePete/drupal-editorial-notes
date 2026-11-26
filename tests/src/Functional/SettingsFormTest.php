<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\editorial_notes\Form\SettingsForm;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings page.
 */
#[CoversClass(SettingsForm::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Only administrators reach the page; values are saved and checked.
   */
  public function testSettings(): void {
    $this->drupalGet('admin/config/content/editorial-notes');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['access editorial notes']));
    $this->drupalGet('admin/config/content/editorial-notes');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['administer editorial notes']));
    $this->drupalGet('admin/config/content/editorial-notes');
    $this->assertSession()->statusCodeEquals(200);
    $assert = $this->assertSession();
    $assert->checkboxChecked('reactions[thumbs_up]');
    $assert->checkboxNotChecked('reactions[smile]');
    $assert->checkboxChecked('notify_mentions');
    $assert->checkboxNotChecked('block_publishing');
    $assert->fieldValueEquals('max_length', '5000');
    $assert->fieldValueEquals('purge_resolved_after', '0');
    // The emoji is decoration for screen readers.
    $assert->elementExists('css', 'label[for="edit-reactions-thumbs-up"] span[aria-hidden="true"]');

    $this->submitForm([
      'reactions[thumbs_up]' => TRUE,
      'reactions[check]' => FALSE,
      'reactions[eyes]' => FALSE,
      'reactions[heart]' => FALSE,
      'reactions[celebrate]' => FALSE,
      'reactions[smile]' => TRUE,
      'notify_owner' => TRUE,
      'notify_participants' => FALSE,
      'block_publishing' => TRUE,
      'max_length' => '2000',
      'purge_resolved_after' => '180',
    ], 'Save configuration');
    $assert->pageTextContains('The configuration options have been saved.');
    $config = $this->config('editorial_notes.settings');
    $this->assertSame(['thumbs_up', 'smile'], $config->get('reactions'));
    $this->assertTrue($config->get('notify_owner'));
    $this->assertFalse($config->get('notify_participants'));
    $this->assertTrue($config->get('block_publishing'));
    $this->assertSame(2000, $config->get('max_length'));
    $this->assertSame(180, $config->get('purge_resolved_after'));

    // Clearing every reaction turns reactions off.
    $this->submitForm([
      'reactions[thumbs_up]' => FALSE,
      'reactions[smile]' => FALSE,
    ], 'Save configuration');
    $this->assertSame([], $this->config('editorial_notes.settings')->get('reactions'));

    // Out-of-range values are refused.
    $this->submitForm(['max_length' => '50'], 'Save configuration');
    $assert->pageTextNotContains('The configuration options have been saved.');
    $this->assertSame(2000, $this->config('editorial_notes.settings')->get('max_length'));
  }

}
