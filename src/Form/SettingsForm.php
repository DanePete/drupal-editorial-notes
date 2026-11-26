<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Form;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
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
      '#description' => $this->t('Nobody is emailed about their own notes, or about notes on content they cannot edit.'),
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

    $form['block_publishing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Block publishing while notes are open'),
      '#description' => $this->t('Content with open notes cannot go from unpublished to published until they are resolved. With Content Moderation this applies to moving into a published state; without it, to ticking Published. Saving content that is already published is never blocked, so live content can always be fixed. People with the <em>Publish with open notes</em> permission are not blocked.'),
      '#config_target' => self::CONFIG . ':block_publishing',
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
