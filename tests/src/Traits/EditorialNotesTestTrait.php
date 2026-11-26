<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Traits;

use Drupal\Core\Session\AccountInterface;
use Drupal\editor\Entity\Editor;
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
