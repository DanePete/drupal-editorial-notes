<?php

declare(strict_types=1);

// cspell:ignore texte
namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\editorial_notes\Hook\PublishGateHooks;
use Drupal\editorial_notes\PublishGate;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the gate on the language selector and the translation revert form.
 */
#[CoversClass(PublishGate::class)]
#[CoversClass(PublishGateHooks::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class PublishGateTranslationUiTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'language', 'content_translation', 'editorial_notes'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * An editor who can translate, revert and publish pages.
   */
  protected UserInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'page']);
    $this->createNotesFormat();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ContentLanguageSettings::loadByEntityTypeBundle('node', 'page')->setLanguageAlterable(TRUE)->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->rebuildContainer();
    $this->config('editorial_notes.settings')->set('block_publishing', TRUE)->save();
    $this->editor = $this->drupalCreateUser([
      'access content',
      'administer nodes',
      'edit any page content',
      'access editorial notes',
      'use text format notes_html',
      'translate any entity',
      'create content translations',
      'update content translations',
      'view all revisions',
      'revert all revisions',
    ]);
    $this->drupalLogin($this->editor);
  }

  /**
   * Switching the language and ticking Published in one submit is refused.
   */
  public function testLanguageSwitchOnForm(): void {
    $page = $this->createPage(FALSE);
    $this->startNote($page, 'text', $this->editor);
    $this->drupalGet($page->toUrl('edit-form'));
    $this->submitForm([
      'langcode[0][value]' => 'fr',
      'status[value]' => TRUE,
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertSession()->pageTextContains('This content has open notes (1). Resolve them before publishing.');
    $stored = $this->reload($page);
    $this->assertFalse($stored->isPublished());
    $this->assertSame('en', $stored->language()->getId());
  }

  /**
   * Reverting one translation to a published revision is refused.
   */
  public function testRevertTranslationForm(): void {
    $page = $this->createPage(TRUE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
      'status' => 1,
    ])->save();
    $published_revision = (int) $page->getRevisionId();
    $fr = $this->reload($page)->getTranslation('fr');
    $fr->setNewRevision();
    $fr->setUnpublished()->save();
    $thread = $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

    $path = 'fr/node/' . $page->id() . '/revisions/' . $published_revision . '/revert/fr';
    $this->drupalGet($path);
    $this->submitForm([], 'Revert');
    // A form error on the form, not a failed save.
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextContains('css', '[role="alert"], .messages--error', 'This content has open notes (1). Resolve them before publishing.');
    $this->assertSession()->buttonExists('Revert');
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());

    $this->container->get('editorial_notes.manager')->setResolved($thread, TRUE, $this->editor);
    $this->drupalGet($path);
    $this->submitForm([], 'Revert');
    $this->assertTrue($this->reload($page)->getTranslation('fr')->isPublished());
  }

  /**
   * With Published shared, ticking it on the original is refused for French.
   */
  public function testSharedStatusOnForm(): void {
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node');
    $definitions['status']->getConfig('page')->setTranslatable(FALSE)->save();
    $this->container->get('content_translation.manager')->setBundleTranslationSettings('node', 'page', ['untranslatable_fields_hide' => TRUE]);
    $page = $this->createPage(FALSE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
    ])->save();
    $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

    $this->drupalGet($page->toUrl('edit-form'));
    $this->submitForm(['status[value]' => TRUE], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertSession()->pageTextContains('Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.');
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
  }

  /**
   * Reverting the original, with Published shared, is refused for French.
   *
   * The revert takes the shared Published flag back to a revision where it
   * was on, which publishes the French translation and its open note. The
   * form has to say so, as it does for the translation being reverted.
   */
  public function testRevertSharedStatusForm(): void {
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node');
    $definitions['status']->getConfig('page')->setTranslatable(FALSE)->save();
    $this->container->get('content_translation.manager')->setBundleTranslationSettings('node', 'page', ['untranslatable_fields_hide' => TRUE]);
    $page = $this->createPage(TRUE);
    $page->addTranslation('fr', [
      'title' => 'Page',
      'body' => ['value' => '<p>Le texte de la page.</p>', 'format' => 'notes_html'],
    ])->save();
    $published_revision = (int) $page->getRevisionId();
    $unpublished = $this->reload($page);
    $unpublished->setNewRevision();
    $unpublished->setUnpublished()->save();
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished(), 'Published is shared.');
    $this->startNote($this->reload($page)->getTranslation('fr'), 'texte', $this->editor);

    $this->drupalGet('node/' . $page->id() . '/revisions/' . $published_revision . '/revert/en');
    $this->submitForm([], 'Revert');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('EntityStorageException');
    $this->assertSession()->elementTextContains('css', '[role="alert"], .messages--error', 'Publishing this also publishes the French translation, which has open notes (1). Resolve them before publishing.');
    $this->assertSession()->buttonExists('Revert');
    $this->assertFalse($this->reload($page)->isPublished());
    $this->assertFalse($this->reload($page)->getTranslation('fr')->isPublished());
  }

  /**
   * Creates a page with a body in the notes format.
   */
  protected function createPage(bool $published): NodeInterface {
    return $this->createArticle('<p>Page text here.</p>', [
      'type' => 'page',
      'title' => 'Northwind page',
      'status' => (int) $published,
    ]);
  }

  /**
   * Loads the latest revision of a node, uncached.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([(int) $node->id()]);
    $latest = $storage->loadRevision((int) $storage->getLatestRevisionId((int) $node->id()));
    assert($latest instanceof NodeInterface);
    return $latest;
  }

}
