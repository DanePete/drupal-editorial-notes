<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\FunctionalJavascript;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the panel takes the admin theme's buttons, and its contrast.
 *
 * The panel's buttons carry core's button classes, so Claro and Default Admin
 * style them as their own, and the panel must not lower their contrast below
 * what the theme gives the same button beside it. Its few fixed colors (the
 * accent, the danger cue, the editor highlights) must meet WCAG AA in light
 * and dark: 4.5:1 for text, 3:1 for borders, outlines and other parts of a
 * control. The buttons keep the theme's own focus ring. Every admin theme
 * core ships is checked, with Default Admin in both modes: Claro on 11.3,
 * Claro and Default Admin on 11.4, Default Admin on 12 (and a contrib Claro
 * where one is installed).
 */
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PanelThemeStylesTest extends EditorialNotesJavascriptTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The admin themes under test, as the site's theme list names them.
   *
   * @var list<string>
   */
  protected array $adminThemes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->adminThemes = $this->coreAdminThemes();
    $this->container->get('theme_installer')->install($this->adminThemes);
    $this->config('node.settings')->set('use_admin_theme', TRUE)->save();
    foreach ([$this->editor, $this->reviewer] as $account) {
      $role = $this->container->get('entity_type.manager')->getStorage('user_role')->load($account->getRoles(TRUE)[0]);
      $role?->grantPermission('view the administration theme')->save();
    }
  }

  /**
   * Buttons use the theme's classes; colors meet AA in light and dark.
   */
  public function testButtonsAndContrast(): void {
    $node = $this->createArticle('<p>The quick brown fox jumps over the lazy dog.</p>');
    $this->startNote($node, 'brown fox', $this->editor);
    $this->drupalLogin($this->editor);
    // A desktop window: Default Admin keeps the form's sidebar, where the
    // panel is, off-canvas below 1024 pixels.
    $this->getSession()->resizeWindow(1440, 1000);

    $cases = [];
    foreach ($this->adminThemes as $theme) {
      if ($theme === 'default_admin') {
        $cases['Default Admin, light'] = [$theme, '0'];
        $cases['Default Admin, dark'] = [$theme, '1'];
      }
      else {
        $cases[ucfirst($theme)] = [$theme, NULL];
      }
    }
    $this->assertNotEmpty($cases, sprintf('At least one admin theme is tested on Drupal %s.', \Drupal::VERSION));

    $problems = [];
    foreach ($cases as $label => [$theme, $dark]) {
      $this->config('system.theme')->set('admin', $theme)->save();
      if ($dark !== NULL) {
        $this->config('default_admin.settings')->set('enable_dark_mode', $dark)->save();
      }
      $this->drupalGet($node->toUrl('edit-form'));
      $this->waitForNotes();
      $this->assertSame($theme, $this->getSession()->evaluateScript('drupalSettings.ajaxPageState.theme'));
      $this->assertSame($dark === '1', $this->getSession()->evaluateScript("document.documentElement.classList.contains('dark-mode')"), "$label: the theme's mode is set.");

      $this->activateNote();
      $found = $this->measure(FALSE);
      $this->openQuestions();
      foreach ([...$found, ...$this->measure(TRUE)] as $problem) {
        $problems[] = "$label: $problem";
      }
    }
    $this->assertSame([], $problems, "Every button has core's classes and every color meets WCAG AA.\n" . implode("\n", $problems));
  }

  /**
   * Makes the note active, as choosing its quote does.
   */
  protected function activateNote(): void {
    $this->waitForThread('brown fox')->find('css', '.editorial-note__quote')?->click();
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.editorial-note.is-active', static::WAIT));
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.ck-editor__editable .editorial-note-highlight--active', static::WAIT));
  }

  /**
   * Opens a reply showing its error, and the delete question.
   */
  protected function openQuestions(): void {
    $item = $this->waitForThread('brown fox');
    // A reply posted empty shows the composer's error.
    $item->find('css', '[data-action="reply"]')?->click();
    $post = $this->assertSession()->waitForElementVisible('css', '.editorial-note .editorial-notes__composer .editorial-notes__button--primary', static::WAIT);
    $this->assertNotNull($post);
    $post->click();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.editorial-note .editorial-notes__composer .editorial-notes__error', static::WAIT));
    // Delete asks in place.
    $item->find('xpath', './/button[normalize-space()="Delete"]')?->click();
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '.editorial-note__confirm', static::WAIT));
    // Tab from Delete to Cancel, so the browser shows focus as for keyboard
    // use (:focus-visible) when the measurement moves it.
    $this->pressKeys(["\u{E004}"]);
  }

  /**
   * Returns every button-class and contrast problem on the page.
   *
   * @param bool $open
   *   FALSE for the note as listed (its actions, accents and highlights),
   *   TRUE with the reply and the delete question open.
   *
   * @return list<string>
   *   One line per problem; empty when there are none.
   */
  protected function measure(bool $open): array {
    $script = <<<'JS'
(function (open) {
  const problems = [];
  const canvas = document.createElement('canvas');
  canvas.width = 1;
  canvas.height = 1;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  // Any color the browser computes (rgb(), color(srgb ...), light-dark()
  // already resolved), as 8-bit sRGB with alpha.
  const rgba = (css) => {
    ctx.clearRect(0, 0, 1, 1);
    ctx.fillStyle = 'rgb(0 0 0 / 0)';
    ctx.fillStyle = css;
    ctx.fillRect(0, 0, 1, 1);
    const d = ctx.getImageData(0, 0, 1, 1).data;
    return [d[0], d[1], d[2], d[3] / 255];
  };
  const over = (top, bottom) => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3]));
  // The color behind an element: its own background and its ancestors',
  // composited down to the first opaque one, or the page's canvas.
  const behind = (element) => {
    const layers = [];
    for (let node = element; node; node = node.parentElement) {
      const color = rgba(getComputedStyle(node).backgroundColor);
      if (color[3] > 0) {
        layers.push(color);
      }
      if (color[3] >= 1) {
        break;
      }
    }
    const probe = document.createElement('div');
    probe.style.background = 'Canvas';
    document.body.append(probe);
    let result = rgba(getComputedStyle(probe).backgroundColor).slice(0, 3);
    probe.remove();
    layers.reverse().forEach((layer) => { result = over(layer, result); });
    return result;
  };
  const luminance = (rgb) => {
    const [r, g, b] = rgb.map((v) => {
      const c = v / 255;
      return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const ratio = (a, b) => {
    const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (hi + 0.05) / (lo + 0.05);
  };
  const visible = (element) => !!element && element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
  const describe = (element) => `${element.tagName.toLowerCase()}.${[...element.classList].join('.')} "${element.textContent.trim().slice(0, 24)}"`;
  const shown = (element, name) => {
    if (!visible(element)) {
      problems.push(`not shown: ${element ? describe(element) : name}`);
      return false;
    }
    return true;
  };
  const text = (element, minimum, name) => {
    if (!shown(element, name)) {
      return;
    }
    const background = behind(element);
    const value = ratio(over(rgba(getComputedStyle(element).color), background), background);
    if (value < minimum) {
      problems.push(`text ${value.toFixed(2)}:1, under ${minimum}:1: ${describe(element)}`);
    }
  };
  // A border or outline against the colors on both sides of it.
  const edge = (element, side, minimum, name) => {
    if (!shown(element, name)) {
      return;
    }
    const style = getComputedStyle(element);
    const prefix = side === 'Outline' ? 'outline' : `border${side}`;
    if (parseFloat(style[`${prefix}Width`]) === 0 || style[`${prefix}Style`] === 'none') {
      problems.push(`no ${side.toLowerCase()} line: ${describe(element)}`);
      return;
    }
    const inside = behind(element);
    const outside = element.parentElement ? behind(element.parentElement) : inside;
    const color = rgba(style[`${prefix}Color`]);
    const value = Math.min(ratio(over(color, inside), inside), ratio(over(color, outside), outside));
    if (value < minimum) {
      problems.push(`${side.toLowerCase()} line ${value.toFixed(2)}:1, under ${minimum}:1: ${describe(element)}`);
    }
  };

  const panel = document.querySelector('.editorial-notes');
  // A theme's display rule for .button (or the panel's own flex rows) must
  // never undo the hidden attribute.
  panel.querySelectorAll('[hidden]').forEach((element) => {
    if (visible(element)) {
      problems.push(`hidden, but shown: ${describe(element)}`);
    }
  });
  const buttons = [...panel.querySelectorAll('button.editorial-notes__button')].filter(visible);
  // Listed: Reply and Resolve. Open: Post reply and Cancel, Delete and Cancel.
  if (buttons.length < (open ? 4 : 2)) {
    problems.push(`only ${buttons.length} buttons shown`);
  }
  // A button with core's classes has the theme's colors. The panel must not
  // make it any worse than the same classes on the theme's own surface beside
  // the panel; where the theme reaches AA there, so must the panel. (Default
  // Admin's danger color on Drupal 12.0.0-beta2 is 3.72:1 on its own dark
  // surface: that is the theme's palette, not the panel's.)
  const themeContrast = (button) => {
    const probe = document.createElement('button');
    probe.type = 'button';
    probe.className = [...button.classList].filter((name) => name === 'button' || name.startsWith('button--')).join(' ');
    probe.textContent = button.textContent;
    panel.parentElement.append(probe);
    const background = behind(probe);
    const value = ratio(over(rgba(getComputedStyle(probe).color), background), background);
    probe.remove();
    return value;
  };
  buttons.forEach((button) => {
    if (!button.classList.contains('button') || !button.classList.contains('button--small')) {
      problems.push(`no core button classes: ${describe(button)}`);
      text(button, 4.5);
      return;
    }
    text(button, Math.min(4.5, themeContrast(button) - 0.01));
  });

  if (open) {
    const primary = panel.querySelector('.editorial-note .editorial-notes__composer .editorial-notes__button--primary');
    if (!primary || !primary.classList.contains('button--primary')) {
      problems.push('the reply button is not button--primary');
    }
    const danger = panel.querySelector('.editorial-note__confirm .editorial-notes__button--danger');
    if (!danger || !danger.classList.contains('button--danger')) {
      problems.push('the confirm button is not button--danger');
    }
    const error = panel.querySelector('.editorial-note .editorial-notes__composer .editorial-notes__error');
    text(error, 4.5, 'the reply error');
    edge(error, 'Left', 3, 'the reply error');
    // Every button keeps the theme's focus ring: the one its Save button gets.
    const ring = (element) => {
      element.focus({ preventScroll: true });
      const style = getComputedStyle(element);
      return `${style.outlineStyle} ${style.outlineWidth} ${style.outlineColor}`;
    };
    const save = document.querySelector('[data-drupal-selector="edit-submit"]');
    if (save) {
      const expected = ring(save);
      buttons.forEach((button) => {
        const actual = ring(button);
        if (actual !== expected) {
          problems.push(`focus ring "${actual}", not the theme's "${expected}": ${describe(button)}`);
        }
      });
    }
    else {
      problems.push('no Save button');
    }
    return problems;
  }

  edge(panel.querySelector('.editorial-note.is-active'), 'Left', 3, 'the active note');
  edge(panel.querySelector('.editorial-note__quote'), 'Left', 3, 'the quote');
  // The highlights in the editor: the text on them, the underline of every
  // note, and the outline of the active one.
  const highlight = document.querySelector('.ck-editor__editable .editorial-note-highlight');
  text(highlight, 4.5, 'the highlight');
  edge(highlight, 'Bottom', 3, 'the highlight');
  const active = document.querySelector('.ck-editor__editable .editorial-note-highlight--active');
  text(active, 4.5, 'the active highlight');
  edge(active, 'Bottom', 3, 'the active highlight');
  edge(active, 'Outline', 3, 'the active highlight');
  return problems;
})
JS;
    $problems = $this->getSession()->evaluateScript($script . '(' . ($open ? 'true' : 'false') . ')');
    $this->assertIsArray($problems);
    return array_values(array_map('strval', $problems));
  }

}
