<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Traits;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\user\RoleInterface;

/**
 * Shared set-up for Editorial Notes tests.
 */
trait EditorialNotesTestTrait {

  /**
   * Returns the first of these themes that this codebase has, else Stark.
   *
   * Drupal 12 core ships neither Claro nor Olivero. A test that uses one of
   * them for realism falls back to a theme core 12 has, and still uses a
   * contrib copy where one is installed.
   *
   * @param list<string> $themes
   *   Theme machine names, preferred first.
   */
  protected function firstAvailableTheme(array $themes): string {
    // core/lib/Drupal.php is three levels below the Drupal root. Unlike
    // $this->root, this is known before setUp() on every supported core.
    $root = dirname((string) (new \ReflectionClass(\Drupal::class))->getFileName(), 3);
    foreach ($themes as $theme) {
      foreach (["core/themes/$theme", "themes/$theme", "themes/*/$theme"] as $pattern) {
        foreach (glob("$root/$pattern") ?: [] as $directory) {
          if (is_file("$directory/$theme.info.yml")) {
            return $theme;
          }
        }
      }
    }
    return 'stark';
  }

  /**
   * Creates a CKEditor 5 text format with the Add note button.
   *
   * @param string $id
   *   The format ID.
   * @param bool $source_editing
   *   Whether to add the Source button too.
   */
  protected function createNotesFormat(string $id = 'notes_html', bool $source_editing = TRUE): FilterFormat {
    $format = FilterFormat::create([
      'format' => $id,
      'name' => 'Notes HTML',
      'roles' => [RoleInterface::AUTHENTICATED_ID],
      'filters' => [
        'filter_html' => [
          'status' => TRUE,
          'settings' => [
            'allowed_html' => '<br> <p> <h2> <h3> <strong> <em> <a href>',
          ],
        ],
      ],
    ]);
    $format->save();
    $items = ['bold', 'italic', 'link', '|', 'editorialNote'];
    $plugins = [];
    if ($source_editing) {
      $items[] = 'sourceEditing';
      $plugins['ckeditor5_sourceEditing'] = ['allowed_tags' => []];
    }
    Editor::create([
      'format' => $id,
      'editor' => 'ckeditor5',
      'image_upload' => ['status' => FALSE],
      'settings' => [
        'toolbar' => ['items' => $items],
        'plugins' => $plugins,
      ],
    ])->save();
    return $format;
  }

  /**
   * Adds a formatted text field to a node type.
   *
   * @param string $field_name
   *   The field name.
   * @param string $label
   *   The field label.
   * @param string $bundle
   *   The node type.
   */
  protected function addTextField(string $field_name = 'field_legal', string $label = 'Legal review', string $bundle = 'article'): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'text_long',
      ])->save();
    }
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'node',
      'bundle' => $bundle,
      'label' => $label,
    ])->save();
    $display = EntityFormDisplay::load('node.' . $bundle . '.default') ?? EntityFormDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => $bundle,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->setComponent($field_name, ['type' => 'text_textarea'])->save();
  }

  /**
   * Starts a note on any field through the manager.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The content.
   * @param string $field_name
   *   The field.
   * @param string $exact
   *   The quoted text.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The author.
   * @param string $body
   *   The note.
   */
  protected function startNoteOn(NodeInterface $node, string $field_name, string $exact, AccountInterface $account, string $body = 'Confirm the figure with counsel.'): NoteThreadInterface {
    $text = strip_tags((string) $node->get($field_name)->value);
    $start = (int) mb_strpos($text, $exact);
    return $this->container->get('editorial_notes.manager')->createThread(
      $node,
      $field_name,
      0,
      new Anchor($exact, '', '', $start, $start + mb_strlen($exact)),
      $body,
      [],
      $account,
    );
  }

  /**
   * Creates an article whose body uses the notes format.
   *
   * @param string $html
   *   The body HTML.
   * @param array<string, mixed> $values
   *   More node values.
   */
  protected function createArticle(string $html = '<p>The quick brown fox jumps over the lazy dog.</p>', array $values = []): NodeInterface {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->create($values + [
      'type' => 'article',
      'title' => 'Acme launch notes',
      'body' => ['value' => $html, 'format' => 'notes_html'],
    ]);
    $node->save();
    return $node;
  }

  /**
   * Starts a note through the manager, as the panel would.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The article.
   * @param string $exact
   *   The quoted text.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The author.
   * @param string $body
   *   The note.
   * @param int[] $mentions
   *   Mentioned user IDs.
   */
  protected function startNote(NodeInterface $node, string $exact, AccountInterface $account, string $body = 'Check this figure with the northwind team.', array $mentions = []): NoteThreadInterface {
    $text = strip_tags((string) $node->get('body')->value);
    $start = mb_strpos($text, $exact);
    $start = $start === FALSE ? 0 : $start;
    return $this->container->get('editorial_notes.manager')->createThread(
      $node,
      'body',
      0,
      new Anchor($exact, mb_substr($text, max(0, $start - 32), min(32, $start)), mb_substr($text, $start + mb_strlen($exact), 32), $start, $start + mb_strlen($exact)),
      $body,
      $mentions,
      $account,
    );
  }

}
