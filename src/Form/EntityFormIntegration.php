<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Container;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\editorial_notes\JsonInput;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\ReactionCatalogue;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Puts notes on content edit forms.
 *
 * Three steps, in the order the form is built and saved:
 * - Each formatted text widget of the form's own entity is tagged with its
 *   field name and delta, which the CKEditor 5 plugin reads to know where it
 *   is.
 * - The form gets the notes panel and a hidden field the editor fills, when
 *   the form is submitted, with where every open note's passage now is.
 * - After the entity is saved, those anchors are stored against the new
 *   revision.
 */
class EntityFormIntegration {

  /**
   * The hidden form element that carries the editor's anchor report.
   */
  public const ANCHORS_ELEMENT = 'editorial_notes_anchors';

  /**
   * The largest anchor report accepted, in bytes.
   *
   * A thousand open notes quoting a paragraph each fit comfortably.
   */
  public const MAX_ANCHORS_BYTES = 4194304;

  public function __construct(
    protected AccountInterface $currentUser,
    protected NoteHosts $hosts,
    protected NoteManager $manager,
    protected ReactionCatalogue $catalogue,
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'logger.channel.editorial_notes')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Tags a formatted text widget so the editor plugin knows its place.
   *
   * @param array<mixed> $element
   *   The widget's form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $context
   *   The widget context.
   */
  public function alterWidget(array &$element, FormStateInterface $form_state, array $context): void {
    if (($element['#type'] ?? NULL) !== 'text_format') {
      return;
    }
    $items = $context['items'] ?? NULL;
    $host = $this->formEntity($form_state);
    // Only the form's own entity. Text fields of entities nested in the form
    // (inline entity forms, paragraphs) are not supported yet: their notes
    // would need saving with an entity this form does not save directly.
    if (!$items instanceof FieldItemListInterface || !$host || $items->getEntity() !== $host) {
      return;
    }
    $field_name = (string) $items->getName();
    if (!$this->hosts->isNotableField($host, $field_name)) {
      return;
    }
    // Only fields the person can see and change get notes, on this form or
    // any other; the form display hides the rest anyway.
    $access = $this->formAccess($host)->andIf($this->hosts->fieldAccess($host, $field_name, $this->currentUser, 'update'));
    CacheableMetadata::createFromRenderArray($element)->addCacheableDependency($access)->applyTo($element);
    if (!$access->isAllowed()) {
      return;
    }
    $element['#attributes']['data-editorial-notes-field'] = $field_name;
    $element['#attributes']['data-editorial-notes-delta'] = (string) ($context['delta'] ?? 0);
    $form_state->set(['editorial_notes', 'fields', $field_name], (string) $items->getFieldDefinition()->getLabel());
  }

  /**
   * Adds the notes panel to a form that has a tagged widget.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function alterForm(array &$form, FormStateInterface $form_state): void {
    $fields = $form_state->get(['editorial_notes', 'fields']);
    $host = $this->formEntity($form_state);
    if (!$fields || !$host) {
      return;
    }
    $saved = $this->notesAvailable($host);
    $form['editorial_notes'] = [
      '#type' => 'container',
      '#weight' => 100,
      '#attributes' => [
        'class' => ['editorial-notes-region'],
      ],
      'panel' => [
        '#theme' => 'editorial_notes_panel',
        '#config' => $this->panelConfig($host, $fields),
        '#saved' => $saved,
        '#notice' => $this->notice($host),
      ],
      '#attached' => [
        'library' => ['editorial_notes/panel'],
      ],
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => ['config:editorial_notes.settings'],
      ],
      // Where the panel goes depends on the theme, which alters the form
      // after this module does; see placePanel().
      '#process' => [
        [static::class, 'placePanel'],
        [Container::class, 'processGroup'],
        [Container::class, 'processContainer'],
      ],
    ];
    if (!$saved) {
      return;
    }
    $form[self::ANCHORS_ELEMENT] = [
      '#type' => 'hidden',
      '#default_value' => '',
      // Browsers restore form values on back and forward navigation; a stale
      // report must never be sent, so the script fills this on each submit.
      '#attributes' => [
        'data-editorial-notes-anchors' => '',
        'autocomplete' => 'off',
      ],
    ];
    // Like menu_ui, run after every action that saves the entity, so the
    // anchors are stored against the revision that was just written.
    foreach ($form['actions'] ?? [] as $key => $action) {
      if (is_array($action) && in_array('::save', $action['#submit'] ?? [], TRUE)) {
        $form['actions'][$key]['#submit'][] = 'editorial_notes.form_integration:submitAnchors';
      }
    }
  }

  /**
   * Puts the panel in the form's sidebar when the theme has one.
   *
   * Claro and Gin turn the "advanced" group into a sidebar container, the
   * natural place for the panel. Other themes, such as Olivero and Stark,
   * keep it as vertical tabs, where the panel would be a tab of its own or
   * not show at all, so there it follows the fields. Themes alter the form
   * after modules, so this is decided while the form is processed, when the
   * theme's changes are in place.
   *
   * @param array<mixed> $element
   *   The panel's container.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<mixed> $complete_form
   *   The whole form.
   *
   * @return array<mixed>
   *   The container.
   */
  public static function placePanel(array &$element, FormStateInterface $form_state, array &$complete_form): array {
    if (($complete_form['advanced']['#type'] ?? NULL) === 'container') {
      $element['#group'] = 'advanced';
    }
    return $element;
  }

  /**
   * Stores the anchors the editor reported, after the entity is saved.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitAnchors(array &$form, FormStateInterface $form_state): void {
    $raw = $form_state->getValue(self::ANCHORS_ELEMENT);
    $host = $this->formEntity($form_state);
    if (!is_string($raw) || $raw === '' || !$host || $host->isNew()) {
      return;
    }
    if (strlen($raw) > self::MAX_ANCHORS_BYTES || !$this->hosts->access($host, $this->currentUser)->isAllowed()) {
      return;
    }
    try {
      // One note's broken text costs that note at most; see JsonInput.
      $payload = JsonInput::decode($raw, 8);
    }
    catch (\JsonException) {
      $this->logger->notice('The note anchors sent with @type @id could not be read.', [
        '@type' => $host->getEntityTypeId(),
        '@id' => $host->id(),
      ]);
      return;
    }
    $this->manager->applyAnchors($host, $payload, $this->currentUser);
  }

  /**
   * Returns the content entity a form edits, if it is one notes support.
   */
  protected function formEntity(FormStateInterface $form_state): ?ContentEntityInterface {
    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof ContentEntityFormInterface) {
      return NULL;
    }
    $entity = $form_object->getEntity();
    if (!$entity instanceof ContentEntityInterface || !$this->hosts->isSupportedEntityType($entity->getEntityType())) {
      return NULL;
    }
    return $entity;
  }

  /**
   * Checks whether the current user gets notes on this form.
   *
   * On new content or a new translation there is nothing to attach notes to
   * yet, and in a workspace notes are not offered; the panel still shows
   * there, to say why.
   */
  protected function formAccess(ContentEntityInterface $host): AccessResultInterface {
    if (!$this->notesAvailable($host)) {
      return AccessResult::allowedIfHasPermissions($this->currentUser, [
        'access editorial notes',
        'administer editorial notes',
      ], 'OR');
    }
    return $this->hosts->access($host, $this->currentUser);
  }

  /**
   * Whether notes can be loaded and added on this form.
   */
  protected function notesAvailable(ContentEntityInterface $host): bool {
    return !$host->isNew() && !$host->isNewTranslation() && !$this->hosts->inWorkspace();
  }

  /**
   * Says why notes are not available on this form, if they are not.
   */
  protected function notice(ContentEntityInterface $host): ?TranslatableMarkup {
    return match (TRUE) {
      $host->isNew() => new TranslatableMarkup('You can add notes once this content has been saved for the first time.'),
      $host->isNewTranslation() => new TranslatableMarkup('You can add notes once this translation has been saved.'),
      $this->hosts->inWorkspace() => new TranslatableMarkup('Notes are not available in a workspace. Switch to Live to see and add notes.'),
      default => NULL,
    };
  }

  /**
   * Builds what the panel's script needs to know.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $host
   *   The entity the form edits.
   * @param array<string, string> $fields
   *   Labels of the tagged fields, keyed by field name.
   *
   * @return array<string, mixed>
   *   The panel configuration.
   */
  protected function panelConfig(ContentEntityInterface $host, array $fields): array {
    $config = [
      'saved' => $this->notesAvailable($host),
      'host' => [
        'entityType' => $host->getEntityTypeId(),
        'id' => $host->isNew() ? NULL : (int) $host->id(),
        'langcode' => $host->language()->getId(),
      ],
      'fields' => $fields,
      'maxLength' => (int) $this->configFactory->get('editorial_notes.settings')->get('max_length'),
      'reactions' => [],
      'urls' => [],
    ];
    foreach ($this->catalogue->enabled() as $key => $reaction) {
      $config['reactions'][] = [
        'key' => $key,
        'emoji' => $reaction['emoji'],
        'label' => (string) $reaction['label'],
      ];
    }
    if (!$this->notesAvailable($host)) {
      return $config;
    }
    $host_parameters = [
      'entity_type_id' => $host->getEntityTypeId(),
      'entity_id' => $host->id(),
      'langcode' => $host->language()->getId(),
    ];
    $config['urls'] = [
      'token' => Url::fromRoute('system.csrftoken')->toString(),
      'threads' => Url::fromRoute('editorial_notes.api.threads', $host_parameters)->toString(),
      'create' => Url::fromRoute('editorial_notes.api.thread_create', $host_parameters)->toString(),
      'mentions' => Url::fromRoute('editorial_notes.api.mentions', $host_parameters)->toString(),
      'reply' => $this->template('editorial_notes.api.thread_reply', 'editorial_note_thread', '{thread}'),
      'status' => $this->template('editorial_notes.api.thread_status', 'editorial_note_thread', '{thread}'),
      'move' => $this->template('editorial_notes.api.thread_move', 'editorial_note_thread', '{thread}'),
      'deleteThread' => $this->template('editorial_notes.api.thread_delete', 'editorial_note_thread', '{thread}'),
      'message' => $this->template('editorial_notes.api.message_update', 'editorial_note_message', '{message}'),
      'react' => $this->template('editorial_notes.api.message_react', 'editorial_note_message', '{message}'),
    ];
    return $config;
  }

  /**
   * Builds a URL template for a route with one numeric parameter.
   *
   * The panel fills in the ID, so one template serves every note instead of
   * a URL per action per note in the JSON.
   */
  protected function template(string $route, string $parameter, string $placeholder): string {
    // A number no real ID will match, swapped for the placeholder afterwards
    // because the route requires digits.
    $sentinel = '7362514890';
    return str_replace($sentinel, $placeholder, Url::fromRoute($route, [$parameter => $sentinel])->toString());
  }

}
