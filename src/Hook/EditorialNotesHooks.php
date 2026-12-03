<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Hook;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Flood\PrefixFloodInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\Notifier;
use Drupal\editorial_notes\Plugin\QueueWorker\FieldNotesPurge;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Help, theming, mail, cron, the status report and uninstall clean-up.
 */
class EditorialNotesHooks {

  use StringTranslationTrait;

  /**
   * The CKEditor 5 toolbar item the module provides.
   */
  public const TOOLBAR_ITEM = 'editorialNote';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected NoteManager $manager,
    protected QueueFactory $queueFactory,
    #[Autowire(service: 'logger.channel.editorial_notes')]
    protected LoggerInterface $logger,
    protected FloodInterface $flood,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.editorial_notes') {
      return NULL;
    }
    $formats = Url::fromRoute('filter.admin_overview')->toString();
    $settings = Url::fromRoute('editorial_notes.settings')->toString();
    $permissions = Url::fromRoute('user.admin_permissions.module', ['modules' => 'editorial_notes'])->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Editorial Notes lets editors attach comment threads, called notes, to passages of text while they edit, the way comments work in a shared document. Notes are anchored to the selected text inside CKEditor 5 and move with it as the text around them changes. Notes never become part of the content itself: the saved HTML stays exactly as written.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Turning notes on') . '</dt>';
    $output .= '<dd>' . $this->t('Add the <em>Add note</em> button to the toolbar of a text format that uses CKEditor 5, on the <a href=":formats">Text formats and editors</a> page, and give people the <a href=":permissions">Use editorial notes</a> permission. Notes appear on the edit forms of saved content, for people who can edit that content.', [
      ':formats' => $formats,
      ':permissions' => $permissions,
    ]) . '</dd>';
    $output .= '<dt>' . $this->t('Adding a note') . '</dt>';
    $output .= '<dd>' . $this->t('Select text in the editor and press <em>Add note</em>, or Ctrl+Alt+M (Cmd+Option+M on a Mac). Write the note in the Notes panel and press <em>Post note</em>. Type @ to mention someone who can edit the content; they are emailed a link to the note.') . '</dd>';
    $output .= '<dt>' . $this->t('Working through notes') . '</dt>';
    $output .= '<dd>' . $this->t('The Notes panel lists every open note on the content, in the order they appear. Reply, react, resolve or reopen a note there. Choosing the quote of a note moves the cursor to its text in the editor; pressing Ctrl+Alt+M with the cursor inside noted text moves to its note, and Escape returns to the editor.') . '</dd>';
    $output .= '<dt>' . $this->t('Publishing gate') . '</dt>';
    $output .= '<dd>' . $this->t('On the <a href=":settings">settings page</a>, notes can be made to block publishing: content with open notes cannot go live until they are resolved, whether by publishing it, publishing a forward draft, reverting to an older revision or publishing a new translation. This holds however it is done: the edit form, the moderation control, the revert forms, the Publish action, REST and JSON:API, Scheduler, publishing a workspace, Drush or code. People with the <em>Publish with open notes</em> permission can still publish, and saves marked as syncing, such as migrations, are not checked. The settings page also says who open notes hold back: everyone, or only people who can see them.', [':settings' => $settings]) . '</dd>';
    $output .= '<dt>' . $this->t('Who sees a note') . '</dt>';
    $output .= '<dd>' . $this->t('A note is as private as the text it is on. Seeing it takes <em>Use editorial notes</em>, edit access to the content and view access to the field, in the translation the note is on; replying to it, resolving it or moving it takes edit access to the field as well. Emails and mention suggestions follow the same rules. Notes are not available in a workspace: they belong to the live content.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'editorial_notes_panel' => [
        'variables' => [
          'config' => [],
          'saved' => FALSE,
          'notice' => NULL,
        ],
        'initial preprocess' => static::class . ':preprocessPanel',
      ],
    ];
  }

  /**
   * Prepares variables for the notes panel template.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  public function preprocessPanel(array &$variables): void {
    $variables['heading_id'] = Html::getUniqueId('editorial-notes-heading');
    $variables['panel_attributes'] = new Attribute([
      'class' => ['editorial-notes'],
      'data-editorial-notes-panel' => '',
      'data-editorial-notes-config' => Json::encode($variables['config']),
      'aria-labelledby' => $variables['heading_id'],
    ]);
  }

  /**
   * Implements hook_mail().
   *
   * The message text is plain text; core's default mail plugin turns the
   * escaped placeholders back into the characters people typed, and HTML mail
   * plugins get safe markup.
   *
   * @param string $key
   *   The mail key: mention, reply or new_note.
   * @param array<string, mixed> $message
   *   The message being built.
   * @param array<string, mixed> $params
   *   The values Notifier passed.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $options = ['langcode' => $message['langcode']];
    $args = [
      '@author' => $params['author'] ?? '',
      '@title' => $params['title'] ?? '',
    ];
    $subject = match ($key) {
      'mention' => new TranslatableMarkup('@author mentioned you in a note on "@title"', $args, $options),
      'reply' => new TranslatableMarkup('@author replied to a note on "@title"', $args, $options),
      'new_note' => new TranslatableMarkup('@author added a note to "@title"', $args, $options),
      default => NULL,
    };
    if ($subject === NULL) {
      return;
    }
    // Core turns the subject into plain text once, when it sends the mail.
    $message['subject'] = $subject;
    $message['body'][] = new TranslatableMarkup('Quoted text: "@quote"', ['@quote' => $params['quote'] ?? ''], $options);
    $message['body'][] = new TranslatableMarkup('@author wrote:', $args, $options);
    // Mail plugins read the body as HTML, so keep the note's line breaks.
    $message['body'][] = nl2br(Html::escape((string) ($params['body'] ?? '')), FALSE);
    if (!empty($params['url'])) {
      $message['body'][] = new TranslatableMarkup('Open the note: @url', ['@url' => $params['url']], $options);
    }
  }

  /**
   * Implements hook_cron().
   *
   * Deletes resolved notes past the age set on the settings page, 200 a run,
   * so one cron run never takes long.
   */
  #[Hook('cron')]
  public function cron(): void {
    $days = (int) $this->configFactory->get('editorial_notes.settings')->get('purge_resolved_after');
    if ($days <= 0) {
      return;
    }
    $deleted = 0;
    for ($i = 0; $i < 4; $i++) {
      $count = $this->manager->purgeResolved($days * 86400, 50);
      $deleted += $count;
      if ($count < 50) {
        break;
      }
    }
    if ($deleted) {
      $this->logger->info('Deleted @count resolved notes older than @days days.', [
        '@count' => $deleted,
        '@days' => $days,
      ]);
    }
  }

  /**
   * Implements hook_module_preuninstall().
   *
   * Takes the Add note button off every toolbar. Core does not record a text
   * editor's dependency on the modules providing its toolbar items, so
   * without this the formats would keep pointing at a button that no longer
   * exists and fail validation the next time someone saves them.
   *
   * Also empties the clean-up queue and forgets the mail limit's flood
   * entries. Core flushes every cache bin when a module is uninstalled, so
   * the mention directory's cache entry goes with them.
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall(string $module): void {
    if ($module !== 'editorial_notes') {
      return;
    }
    foreach ($this->entityTypeManager->getStorage('editor')->loadMultiple() as $editor) {
      if ($editor->getEditor() !== 'ckeditor5') {
        continue;
      }
      $settings = $editor->getSettings();
      $items = $settings['toolbar']['items'] ?? [];
      if (!in_array(self::TOOLBAR_ITEM, $items, TRUE)) {
        continue;
      }
      $settings['toolbar']['items'] = self::removeToolbarItem($items, self::TOOLBAR_ITEM);
      $editor->setSettings($settings)->save();
    }
    $this->queueFactory->get(FieldNotesPurge::QUEUE)->deleteQueue();
    if ($this->flood instanceof PrefixFloodInterface) {
      $this->flood->clearByPrefix(Notifier::FLOOD_EVENT, Notifier::FLOOD_PREFIX);
    }
  }

  /**
   * Removes an item from a toolbar, tidying the separators it leaves.
   *
   * @param string[] $items
   *   The toolbar items, where '|' is a separator and '-' a line break.
   * @param string $remove
   *   The item to remove.
   *
   * @return string[]
   *   The toolbar without the item, with no doubled, leading or trailing
   *   separators.
   */
  public static function removeToolbarItem(array $items, string $remove): array {
    $result = [];
    foreach ($items as $item) {
      if ($item === $remove) {
        continue;
      }
      $last = end($result);
      if ($item === '|' && ($last === FALSE || $last === '|' || $last === '-')) {
        continue;
      }
      if ($item === '-' && $last === '|') {
        array_pop($result);
      }
      $result[] = $item;
    }
    while (in_array(end($result), ['|', '-'], TRUE)) {
      array_pop($result);
    }
    return $result;
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The status report entries.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $formats = [];
    foreach ($this->entityTypeManager->getStorage('editor')->loadMultiple() as $editor) {
      if ($editor->getEditor() === 'ckeditor5' && in_array(self::TOOLBAR_ITEM, $editor->getSettings()['toolbar']['items'] ?? [], TRUE)) {
        $format = $editor->getFilterFormat();
        $formats[] = $format ? (string) $format->label() : (string) $editor->id();
      }
    }
    $requirement = [
      'title' => $this->t('Editorial notes'),
    ];
    if (!$formats) {
      $requirement += [
        'value' => $this->t('No text format has the Add note button'),
        'description' => $this->t('Notes appear only where CKEditor 5 shows the <em>Add note</em> button. Add it to a text format on the <a href=":url">Text formats and editors</a> page.', [
          ':url' => Url::fromRoute('filter.admin_overview')->toString(),
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    else {
      $requirement += [
        'value' => $this->formatPlural(count($formats), 'Available in 1 text format', 'Available in @count text formats'),
        'description' => $this->t('Text formats with the Add note button: @formats.', ['@formats' => implode(', ', $formats)]),
        'severity' => RequirementSeverity::Info,
      ];
    }
    return ['editorial_notes' => $requirement];
  }

}
