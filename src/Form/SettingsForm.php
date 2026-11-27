<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Form;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\editorial_notes\PublishGate;
use Drupal\editorial_notes\ReactionCatalogue;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Editorial Notes settings page.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * The configuration this form edits.
   */
  protected const CONFIG = 'editorial_notes.settings';

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected ReactionCatalogue $catalogue,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('editorial_notes.reaction_catalogue'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'editorial_notes_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   The configuration names.
   */
  protected function getEditableConfigNames(): array {
    return [self::CONFIG];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    foreach ($this->catalogue->all() as $key => $reaction) {
      // The emoji is decoration; screen readers read the name.
      $options[$key] = new FormattableMarkup('<span aria-hidden="true">@emoji</span> @label', [
        '@emoji' => $reaction['emoji'],
        '@label' => $reaction['label'],
      ]);
    }
    $form['reactions'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Reactions'),
      '#description' => $this->t('The reactions people can add to notes and replies. Clear them all to turn reactions off.'),
      '#options' => $options,
      '#config_target' => new ConfigTarget(
        self::CONFIG,
        'reactions',
        fromConfig: static fn (?array $keys): array => array_values((array) $keys),
        toConfig: static fn (array $values): array => array_values(array_intersect(ReactionCatalogue::KEYS, array_filter($values, 'is_string'))),
      ),
    ];

    $form['notifications'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Email'),
      '#description' => $this->t('Nobody is emailed about their own notes, or about notes they cannot see: on content they cannot edit, or on a field hidden from them.'),
    ];
    $form['notifications']['notify_mentions'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email people who are mentioned'),
      '#config_target' => self::CONFIG . ':notify_mentions',
    ];
    $form['notifications']['notify_participants'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email everyone in a note when someone replies'),
      '#config_target' => self::CONFIG . ':notify_participants',
    ];
    $form['notifications']['notify_owner'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email the content owner when someone adds a note'),
      '#config_target' => self::CONFIG . ':notify_owner',
    ];

    $form['gate'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Publishing gate'),
    ];
    $form['gate']['block_publishing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Block publishing while notes are open'),
      '#description' => $this->t('Content with open notes cannot go live until they are resolved: ticking Published or moving into a published state, publishing a forward draft, reverting to an older revision, publishing a new translation, or changing the language while publishing. This holds on the edit form, the moderation control, the revert forms, the Publish action on the content overview, REST and JSON:API, scheduled publishing with Scheduler, publishing a workspace, and any other save, from Drush or code. Saving the live revision of published content is never blocked, so live content can always be fixed. People with the <em>Publish with open notes</em> permission can always publish; saves marked as syncing, such as migrations, are not checked. Notes are not copied when content is duplicated, so a copy can be published at once.'),
      '#config_target' => self::CONFIG . ':block_publishing',
    ];
    $form['gate']['gate_scope'] = [
      '#type' => 'radios',
      '#title' => $this->t('Who open notes hold back'),
      '#options' => [
        PublishGate::SCOPE_EVERYONE => $this->t('Everyone'),
        PublishGate::SCOPE_NOTE_USERS => $this->t('Only people who can see the notes'),
      ],
      PublishGate::SCOPE_EVERYONE => [
        '#description' => $this->t('Every publish waits, including cron, Drush and people who cannot see the notes. Someone who cannot see them is told how many there are and who started them, so they know whom to ask.'),
      ],
      PublishGate::SCOPE_NOTE_USERS => [
        '#description' => $this->t('A note holds back people who can see it: they have <em>Use editorial notes</em>, can edit the content and can see the field it is on. Others publish as usual, and so do cron and Drush, which see no notes. Give publishers <em>Use editorial notes</em> to hold them to the notes.'),
      ],
      '#config_target' => self::CONFIG . ':gate_scope',
      '#states' => [
        'visible' => [
          ':input[name="block_publishing"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['max_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Longest note'),
      '#description' => $this->t('The most characters one note or reply can have.'),
      '#min' => 100,
      '#max' => 20000,
      '#field_suffix' => $this->t('characters'),
      '#config_target' => self::CONFIG . ':max_length',
    ];

    $form['purge_resolved_after'] = [
      '#type' => 'number',
      '#title' => $this->t('Delete resolved notes after'),
      '#description' => $this->t('Resolved notes with no activity for this many days are deleted by cron, with their replies. 0 keeps them for good.'),
      '#min' => 0,
      '#max' => 3650,
      '#field_suffix' => $this->t('days'),
      '#config_target' => self::CONFIG . ':purge_resolved_after',
    ];

    return parent::buildForm($form, $form_state);
  }

}
