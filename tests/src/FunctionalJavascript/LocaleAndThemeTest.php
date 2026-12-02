<?php

declare(strict_types=1);

// cspell:ignore الثعلب البني السريع يقفز فوق الكلب الكسول
// cspell:ignore ملاحظة صياغة غير رسمية مرحبا بالعالم للتجربة هنا
// cspell:ignore 𞤀𞤣𞤤𞤢𞤥 𞤆𞤵𞤤𞤢𞤪 𞤅𞤢𞤲𞤣𞤭 𐓏𐓘𐓻𐓘𐓻𐓟 𐓏𐓘𐓻 𐓂𐓣𐓟𐓸
namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests notes in right-to-left and astral-plane scripts, in Olivero.
 *
 * Drupal 12 core has no Olivero, so there these run in Stark, core's other
 * front-end theme, unless a contrib Olivero is installed.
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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->defaultTheme = $this->firstAvailableTheme(['olivero', 'stark']);
    parent::setUp();
  }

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

  /**
   * Notes on emoji, Adlam, Osage, CJK Extension B, and Arabic with emoji.
   *
   * Every character of these is two UTF-16 units. The first passage starts
   * 33 units after an emoji, where a context cut by unit would begin with
   * half of it, which the server could not read.
   */
  public function testAstralText(): void {
    $passages = [
      ['🚀' . str_repeat('x', 31) . 'launch day is set.', 'launch day'],
      ['𞤀𞤣𞤤𞤢𞤥 𞤆𞤵𞤤𞤢𞤪 𞤀𞤣𞤤𞤢𞤥 𞤆𞤵𞤤𞤢𞤪 𞤀𞤣𞤤𞤢𞤥 𞤆𞤵𞤤𞤢𞤪 𞤅𞤢𞤲𞤣𞤭 𞤆𞤵𞤤𞤢𞤪 𞤀𞤣𞤤𞤢𞤥', '𞤅𞤢𞤲𞤣𞤭'],
      ['𐓏𐓘𐓻𐓘𐓻𐓟 𐓏𐓘𐓻 𐓏𐓘𐓻𐓘𐓻𐓟 𐓏𐓘𐓻 𐓏𐓘𐓻𐓘𐓻𐓟 𐓂𐓣𐓟𐓸 𐓏𐓘𐓻', '𐓂𐓣𐓟𐓸'],
      ['𠀀𠀁𠀂𠀃 𠀄𠀅 𠀆𠀇𠀈 𠀉𠀊 𠀋𠀌𠀍𠀎 𠀏𠀐 𠀑𠀒', '𠀋𠀌𠀍𠀎'],
      ['مرحبا 🌍 بالعالم 🚀 نص 😀 للتجربة 🌍 هنا', 'للتجربة'],
    ];
    $html = implode('', array_map(static fn (array $passage): string => '<p>' . $passage[0] . '</p>', $passages));
    $node = $this->createArticle($html);

    $this->drupalLogin($this->editor);
    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $quotes = array_column($passages, 1);
    foreach ($quotes as $quote) {
      $this->selectText($quote);
      $this->getSession()->getPage()->find('xpath', "//button[span[text()='Add note']]")?->click();
      $textarea = $this->assertSession()->waitForElementVisible('css', '.editorial-notes__new-note textarea', static::WAIT);
      $this->assertNotNull($textarea);
      // ChromeDriver before 128 types only characters of the Basic
      // Multilingual Plane, so the emoji goes in as the browser's own
      // insertion, as a paste or an emoji picker does; the rest is typed.
      $textarea->setValue('Check this');
      $this->insertText('.editorial-notes__new-note textarea', ' 🔍');
      $this->assertSame('Check this 🔍', $textarea->getValue());
      $this->getSession()->getPage()->pressButton('Post note');
      $this->waitForThread($quote);
    }
    $this->assertSession()->elementNotExists('css', '.editorial-notes__error:not([hidden])');
    $this->waitForHighlights($quotes);
    $this->assertSame($html, $this->editorData());
    $this->saveForm();

    $storage = $this->container->get('entity_type.manager')->getStorage('editorial_note_thread');
    $storage->resetCache();
    $by_quote = [];
    $threads = $storage->loadMultiple();
    $messages = $this->container->get('editorial_notes.manager')->loadMessages(array_keys($threads));
    foreach ($threads as $id => $thread) {
      assert($thread instanceof NoteThreadInterface);
      $by_quote[$thread->getAnchor()->exact] = $thread->getAnchor();
      $bodies = array_map(static fn (NoteMessageInterface $message): string => $message->getBody(), $messages[(int) $id] ?? []);
      $this->assertSame(['Check this 🔍'], array_values($bodies), 'The note on ' . $thread->getAnchor()->exact . ' kept its emoji whole.');
    }
    $this->assertSame($quotes, array_values(array_intersect($quotes, array_keys($by_quote))));
    foreach ($by_quote as $quote => $anchor) {
      foreach (['prefix' => $anchor->prefix, 'suffix' => $anchor->suffix] as $side => $context) {
        $this->assertTrue(mb_check_encoding($context, 'UTF-8'), "$quote $side");
        $this->assertStringNotContainsString("\u{FFFD}", $context, "No character of the $side of $quote was cut in half.");
        $this->assertLessThanOrEqual(32, mb_strlen($context), "$quote $side is at most 32 characters.");
      }
    }
    $this->assertSame('🚀' . str_repeat('x', 31), $by_quote['launch day']->prefix, 'The context starts with the whole emoji.');

    $this->drupalGet($node->toUrl('edit-form'));
    $this->waitForNotes();
    $this->waitForHighlights($quotes);
  }

}
