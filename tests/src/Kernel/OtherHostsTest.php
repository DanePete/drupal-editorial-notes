<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\NoteHosts;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\block_content\Traits\BlockContentCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests notes on content entities other than nodes.
 */
#[CoversClass(NoteHosts::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class OtherHostsTest extends EditorialNotesKernelTestBase {

  use BlockContentCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['taxonomy', 'block', 'block_content'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('block_content');
    $this->installConfig(['taxonomy', 'block_content']);
  }

  /**
   * Taxonomy term descriptions, a formatted text base field, take notes.
   */
  public function testTaxonomyTerm(): void {
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    $term = Term::create([
      'vid' => 'topics',
      'name' => 'Northwind',
      'description' => ['value' => '<p>Suppliers of acme parts.</p>', 'format' => 'notes_html'],
    ]);
    $term->save();
    $tagger = $this->createUser(['access editorial notes', 'edit terms in topics'], 'tagger');
    $hosts = $this->container->get('editorial_notes.hosts');
    $this->assertTrue($hosts->isSupportedEntityType('taxonomy_term'));
    $this->assertTrue($hosts->isNotableField($term, 'description'));
    $this->assertFalse($hosts->isNotableField($term, 'name'));
    $this->assertTrue($hosts->access($term, $tagger)->isAllowed());
    $this->assertFalse($hosts->access($term, $this->editor)->isAllowed(), 'Editing articles is not editing terms.');

    $thread = $this->manager()->createThread($term, 'description', 0, new Anchor('acme parts'), 'Which parts?', [], $tagger);
    $this->assertSame('taxonomy_term', $thread->getHostEntityTypeId());
    $this->assertSame(1, $this->manager()->countOpen($term));
    $this->assertTrue($thread->access('update', $tagger));

    $term->delete();
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id()));
  }

  /**
   * Custom block bodies take notes.
   */
  public function testBlockContent(): void {
    $this->createBlockContentType(['id' => 'basic'], TRUE);
    $block = BlockContent::create([
      'type' => 'basic',
      'info' => 'Acme footer',
      'body' => ['value' => '<p>Call northwind support.</p>', 'format' => 'notes_html'],
    ]);
    $block->save();
    $designer = $this->createUser(['access editorial notes', 'edit any basic block content'], 'designer');
    $thread = $this->manager()->createThread($block, 'body', 0, new Anchor('northwind support'), 'Add the hours.', [], $designer);
    $this->assertSame('block_content', $thread->getHostEntityTypeId());
    $this->assertTrue($thread->access('view', $designer));
    $this->assertFalse($thread->access('view', $this->editor));
  }

  /**
   * Config entities and entity types without integer IDs are refused.
   */
  public function testUnsupportedTypes(): void {
    $hosts = $this->container->get('editorial_notes.hosts');
    $this->assertFalse($hosts->isSupportedEntityType('block_content_type'));
    $this->assertFalse($hosts->isSupportedEntityType('filter_format'));
    $this->assertFalse($hosts->isSupportedEntityType('no_such_type'));
    $this->assertNull($hosts->load('filter_format', '1'));
  }

}
