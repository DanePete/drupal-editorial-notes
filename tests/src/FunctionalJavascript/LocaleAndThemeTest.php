<?php

declare(strict_types=1);

// cspell:ignore الثعلب البني السريع يقفز فوق الكلب الكسول
// cspell:ignore ملاحظة صياغة غير رسمية
namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests notes in a right-to-left language under a front-end theme.
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class LocaleAndThemeTest extends EditorialNotesJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'language', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'olivero';

  /**
   * Arabic content in Olivero: placement, direction and anchoring.
   */
  public function testArabicInOlivero(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $html = '<p>الثعلب البني السريع يقفز فوق الكلب الكسول.</p>';
    $node = $this->createArticle($html, ['langcode' => 'ar', 'title' => 'ملاحظة']);

    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->assertSame('rtl', $this->getSession()->evaluateScript("document.documentElement.getAttribute('dir')"));
    $this->assertSame('rtl', $this->getSession()->evaluateScript("getComputedStyle(document.querySelector('.editorial-notes')).direction"));
    // Olivero keeps the form's "advanced" group as vertical tabs; the panel
    // must not be hidden inside them.
    $this->assertSession()->elementNotExists('css', '.vertical-tabs .editorial-notes, [data-vertical-tabs-panes] .editorial-notes');
    $this->assertTrue($this->getSession()->evaluateScript("document.querySelector('.editorial-notes').getBoundingClientRect().height > 0"));

    $this->selectText('الكلب الكسول');
    $this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->click();
    $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
    $textarea?->setValue('صياغة غير رسمية');
    $this->getSession()->getPage()->pressButton('Post note');
    $this->waitForThread('الكلب الكسول');
    $this->waitForHighlights(['الكلب الكسول']);
    $this->assertSame($html, $this->editorData());

    $this->saveForm();
    $threads = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadMultiple();
    $thread = reset($threads);
    $this->assertInstanceOf(NoteThreadInterface::class, $thread);
    $this->assertSame('ar', $thread->getHostLangcode());
    $this->assertSame('الكلب الكسول', $thread->getAnchor()->exact);

    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights(['الكلب الكسول']);
  }

}
