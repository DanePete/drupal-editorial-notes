<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Form;

use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteThreadInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Confirms deleting a note from the notes overview.
 */
class NoteThreadDeleteForm extends ContentEntityDeleteForm {

  /**
   * The note manager.
   *
   * Protected and not readonly, so the form survives being serialized into
   * the form cache and restored.
   */
  protected NoteManager $noteManager;

  /**
   * The note hosts service.
   */
  protected NoteHosts $noteHosts;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->noteManager = $container->get('editorial_notes.manager');
    $form->noteHosts = $container->get('editorial_notes.hosts');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the note on "@quote"?', ['@quote' => (string) $this->getThread()->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    $messages = $this->noteManager->loadMessages([(int) $this->getThread()->id()]);
    $replies = max(0, count($messages[(int) $this->getThread()->id()] ?? []) - 1);
    return $this->formatPlural($replies,
      'The note and its 1 reply will be deleted. This cannot be undone.',
      'The note and its @count replies will be deleted. This cannot be undone.',
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return $this->overviewUrl();
  }

  /**
   * {@inheritdoc}
   */
  protected function getRedirectUrl(): Url {
    return $this->overviewUrl();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $thread = $this->getThread();
    $this->noteManager->deleteThread($thread, $this->currentUser());
    $this->messenger()->addStatus($this->t('The note has been deleted.'));
    $this->logger('editorial_notes')->info('Deleted note @id from the overview.', ['@id' => $thread->id()]);
    $form_state->setRedirectUrl($this->getRedirectUrl());
  }

  /**
   * Returns the note being deleted.
   */
  protected function getThread(): NoteThreadInterface {
    $thread = $this->getEntity();
    assert($thread instanceof NoteThreadInterface);
    return $thread;
  }

  /**
   * Returns where to go afterwards: the overview, the content, or home.
   */
  protected function overviewUrl(): Url {
    // The overview is a view, so it exists only while Views is installed.
    try {
      $overview = Url::fromRoute('view.editorial_notes.page_1');
      if ($overview->access()) {
        return $overview;
      }
    }
    catch (RouteNotFoundException) {
      // Views is not installed; fall back to the content or the front page.
    }
    $host = $this->noteHosts->loadForThread($this->getThread());
    if ($host && $host->hasLinkTemplate('edit-form') && $host->access('update')) {
      return $host->toUrl('edit-form');
    }
    return Url::fromRoute('<front>');
  }

}
