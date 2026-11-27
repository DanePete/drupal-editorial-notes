<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\editor\Entity\Editor;
use Drupal\editorial_notes\Drush\Commands\EditorialNotesCommands;
use Drupal\editorial_notes\Hook\EditorialNotesHooks;
use Drupal\editorial_notes\ReactionCatalogue;
use Drush\Commands\DrushCommands;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings, the status report and the Drush commands.
 */
#[CoversClass(ReactionCatalogue::class)]
#[CoversClass(EditorialNotesHooks::class)]
#[CoversClass(EditorialNotesCommands::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class ConfigAndOperationsTest extends EditorialNotesKernelTestBase {

  /**
   * The schema's reaction choices are the catalogue's keys.
   */
  public function testReactionKeysMatchSchema(): void {
    $definition = $this->container->get('config.typed')->getDefinition('editorial_notes.settings');
    $choices = $definition['mapping']['reactions']['sequence']['constraints']['Choice']['choices'];
    $this->assertSame(ReactionCatalogue::KEYS, $choices);
    $this->assertSame(ReactionCatalogue::KEYS, array_keys($this->container->get('editorial_notes.reaction_catalogue')->all()));
  }

  /**
   * The shipped settings are valid, and bad values are caught.
   */
  public function testSettingsValidation(): void {
    $typed = $this->container->get('config.typed');
    $config = $this->config('editorial_notes.settings');
    $this->assertCount(0, $typed->createFromNameAndData('editorial_notes.settings', $config->getRawData())->validate());

    $bad = [
      'reactions' => ['thumbs_up', 'skull'],
      'max_length' => 50,
      'purge_resolved_after' => -1,
    ] + $config->getRawData();
    $paths = [];
    foreach ($typed->createFromNameAndData('editorial_notes.settings', $bad)->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    sort($paths);
    $this->assertSame(['max_length', 'purge_resolved_after', 'reactions.1'], $paths);

    $missing = $config->getRawData();
    unset($missing['notify_owner']);
    $this->assertGreaterThan(0, count($typed->createFromNameAndData('editorial_notes.settings', $missing)->validate()));
  }

  /**
   * Only enabled reactions are offered, in catalogue order.
   */
  public function testEnabledReactions(): void {
    $catalogue = $this->container->get('editorial_notes.reaction_catalogue');
    $this->assertSame(['thumbs_up', 'check', 'eyes', 'heart', 'celebrate'], array_keys($catalogue->enabled()));
    $this->config('editorial_notes.settings')->set('reactions', ['smile', 'thumbs_up'])->save();
    $this->assertSame(['thumbs_up', 'smile'], array_keys($catalogue->enabled()));
    $this->assertTrue($catalogue->isEnabled('smile'));
    $this->assertFalse($catalogue->isEnabled('heart'));
    $this->config('editorial_notes.settings')->set('reactions', [])->save();
    $this->assertSame([], $catalogue->enabled());
  }

  /**
   * The status report says whether any text format has the button.
   */
  public function testRuntimeRequirements(): void {
    $hooks = $this->container->get(EditorialNotesHooks::class);
    assert($hooks instanceof EditorialNotesHooks);
    $requirement = $hooks->runtimeRequirements()['editorial_notes'];
    $this->assertSame(RequirementSeverity::Info, $requirement['severity']);
    $this->assertSame('Text formats with the Add note button: Notes HTML.', (string) $requirement['description']);

    $editor = Editor::load('notes_html');
    $settings = $editor?->getSettings();
    $settings['toolbar']['items'] = ['bold'];
    $editor?->setSettings($settings)->save();
    $requirement = $hooks->runtimeRequirements()['editorial_notes'];
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertSame('No text format has the Add note button', (string) $requirement['value']);
  }

  /**
   * Drush lists notes for scripts.
   */
  public function testDrushCommands(): void {
    $node = $this->createArticle();
    $other = $this->createArticle('<p>Northwind</p>');
    $open = $this->startNote($node, 'quick', $this->editor);
    $resolved = $this->startNote($node, 'lazy dog', $this->editor);
    $this->manager()->setResolved($resolved, TRUE, $this->editor);
    $this->startNote($other, 'Northwind', $this->editor);

    // The commands' messages go through Drush's dt(), which Composer does not
    // autoload: Drush's preflight includes the file, as done here.
    require_once dirname((string) (new \ReflectionClass(DrushCommands::class))->getFileName(), 3) . '/includes/output.inc';
    $commands = new EditorialNotesCommands($this->container->get('entity_type.manager'), $this->manager());
    $rows = $commands->list('node', (string) $node->id(), ['status' => 'open', 'limit' => 100]);
    $data = $rows->getArrayCopy();
    $this->assertSame([(int) $open->id()], array_keys($data));
    $this->assertSame('node/' . $node->id(), $data[(int) $open->id()]['content']);
    $this->assertSame('open', $data[(int) $open->id()]['status']);
    $this->assertSame(1, $data[(int) $open->id()]['messages']);

    $this->assertCount(2, $commands->list('node', (string) $node->id(), ['status' => 'all', 'limit' => 100])->getArrayCopy());
    $this->assertCount(2, $commands->list(NULL, NULL, ['status' => 'open', 'limit' => 100])->getArrayCopy());
    $this->assertCount(1, $commands->list(NULL, NULL, ['status' => 'open', 'limit' => 1])->getArrayCopy());

    foreach ([
      [NULL, NULL, ['status' => 'closed', 'limit' => 1]],
      [NULL, '5', ['status' => 'open', 'limit' => 1]],
    ] as [$type, $id, $options]) {
      try {
        $commands->list($type, $id, $options);
        $this->fail('Bad arguments were accepted.');
      }
      catch (\InvalidArgumentException) {
        // Expected.
      }
    }
    // The purge command needs a Drush console; see DrushCommandsTest.
  }

}
