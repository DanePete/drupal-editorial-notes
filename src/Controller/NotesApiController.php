<?php

declare(strict_types=1);

namespace Drupal\editorial_notes\Controller;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\editorial_notes\Access\HostAccessCheck;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\Exception\NoteValidationException;
use Drupal\editorial_notes\JsonInput;
use Drupal\editorial_notes\MentionFinder;
use Drupal\editorial_notes\NoteHosts;
use Drupal\editorial_notes\NoteManager;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteNormalizer;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes\ReactionCatalogue;
use Drupal\editorial_notes\ReactionStorage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The notes panel's JSON endpoints.
 *
 * Access is decided before these methods run (see editorial_notes.routing.yml);
 * the methods validate input and call NoteManager. Every response is private
 * and never stored, because it holds one person's view of unpublished
 * editorial conversation.
 */
class NotesApiController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  /**
   * The largest request body accepted, in bytes.
   *
   * The longest allowed note (20,000 characters of four-byte text) fits with
   * room for JSON escaping and the anchor.
   */
  public const MAX_REQUEST_BYTES = 262144;

  public function __construct(
    protected NoteManager $manager,
    protected NoteNormalizer $normalizer,
    protected NoteHosts $hosts,
    protected HostAccessCheck $hostAccess,
    protected MentionFinder $mentions,
    protected ReactionCatalogue $catalogue,
    protected ReactionStorage $reactions,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Lists the notes on a translation: all open ones, or a page of resolved.
   *
   * Only notes on fields the person can see are listed or counted.
   */
  public function threads(Request $request, RouteMatchInterface $route_match): JsonResponse {
    $host = $this->host($route_match);
    $resolved = $request->query->get('status') === 'resolved';
    $offset = max(0, $request->query->getInt('offset'));
    $threads = $this->manager->loadThreads($host, $resolved, $offset, $this->currentUser);
    $counts = [
      'open' => $this->manager->countThreads($host, FALSE, $this->currentUser),
      'resolved' => $this->manager->countThreads($host, TRUE, $this->currentUser),
    ];
    $next = NULL;
    if ($resolved && $offset + count($threads) < $counts['resolved']) {
      $next = $offset + count($threads);
    }
    return $this->json([
      'threads' => $this->normalizer->normalizeThreads($threads, $this->currentUser),
      'counts' => $counts,
      'next' => $next,
    ]);
  }

  /**
   * Starts a note.
   */
  public function createThread(Request $request, RouteMatchInterface $route_match): JsonResponse {
    $host = $this->host($route_match);
    try {
      $data = $this->decode($request);
      $field = $data['field'] ?? NULL;
      $delta = $data['delta'] ?? 0;
      if (!is_string($field) || !is_int($delta)) {
        throw new NoteValidationException(new TranslatableMarkup('Notes cannot be added to this field.'));
      }
      $thread = $this->manager->createThread($host, $field, $delta, Anchor::fromArray($data['anchor'] ?? NULL), $this->text($data['body'] ?? NULL), $data['mentions'] ?? [], $this->currentUser);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($thread, 201);
  }

  /**
   * Suggests people to mention in a note on one field.
   *
   * Only people who can see that field are suggested, so the request names
   * it; the person asking must be able to see it too.
   */
  public function mentions(Request $request, RouteMatchInterface $route_match): JsonResponse {
    $host = $this->host($route_match);
    $field = $request->query->get('field');
    if (!is_string($field) || !$this->hosts->fieldAccess($host, $field, $this->currentUser)->isAllowed()) {
      return $this->json(['message' => (string) $this->t('Notes cannot be added to this field.')], 422);
    }
    return $this->json([
      'suggestions' => $this->mentions->suggest($host, $field, (string) $request->query->get('q', ''), $this->currentUser),
    ]);
  }

  /**
   * Replies to a note.
   */
  public function reply(Request $request, NoteThreadInterface $editorial_note_thread): JsonResponse {
    try {
      $data = $this->decode($request);
      $this->manager->addReply($editorial_note_thread, $this->text($data['body'] ?? NULL), $data['mentions'] ?? [], $this->currentUser);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($editorial_note_thread, 201);
  }

  /**
   * Resolves or reopens a note.
   */
  public function status(Request $request, NoteThreadInterface $editorial_note_thread): JsonResponse {
    try {
      $data = $this->decode($request);
      if (!is_bool($data['resolved'] ?? NULL)) {
        throw new NoteValidationException(new TranslatableMarkup('Say whether the note is resolved.'));
      }
      $this->manager->setResolved($editorial_note_thread, $data['resolved'], $this->currentUser);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($editorial_note_thread);
  }

  /**
   * Attaches a note to a newly selected passage.
   */
  public function move(Request $request, NoteThreadInterface $editorial_note_thread): JsonResponse {
    try {
      $data = $this->decode($request);
      $field = $data['field'] ?? NULL;
      $delta = $data['delta'] ?? 0;
      $langcode = $data['langcode'] ?? NULL;
      if (!is_string($field) || !is_int($delta) || !is_string($langcode)) {
        throw new NoteValidationException(new TranslatableMarkup('Notes cannot be added to this field.'));
      }
      $host = $this->hosts->loadForThread($editorial_note_thread);
      $translation = $host ? $this->hosts->translation($host, $langcode) : NULL;
      // The note has to stay visible where it is being moved from: the
      // translation named must be one whose edit form shows the note.
      if (!$translation || !in_array($editorial_note_thread->getHostLangcode(), $this->hosts->visibleLangcodes($translation), TRUE)) {
        throw new NoteValidationException(new TranslatableMarkup('Notes cannot be added to this field.'));
      }
      $this->manager->moveThread($editorial_note_thread, $translation, $field, $delta, Anchor::fromArray($data['anchor'] ?? NULL), $this->currentUser);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($editorial_note_thread);
  }

  /**
   * Deletes a note.
   */
  public function deleteThread(NoteThreadInterface $editorial_note_thread): JsonResponse {
    $uuid = (string) $editorial_note_thread->uuid();
    $this->manager->deleteThread($editorial_note_thread, $this->currentUser);
    return $this->json(['deleted' => $uuid]);
  }

  /**
   * Changes the text of a message.
   */
  public function updateMessage(Request $request, NoteMessageInterface $editorial_note_message): JsonResponse {
    try {
      $data = $this->decode($request);
      $this->manager->editMessage($editorial_note_message, $this->text($data['body'] ?? NULL), $data['mentions'] ?? [], $this->currentUser);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($this->threadOf($editorial_note_message));
  }

  /**
   * Deletes a message, or the whole note when it is the first message.
   */
  public function deleteMessage(NoteMessageInterface $editorial_note_message): JsonResponse {
    $thread = $this->threadOf($editorial_note_message);
    if ($this->manager->isFirstMessage($editorial_note_message)) {
      // The route only checked the message; the note is at stake here.
      if (!$thread->access('delete', $this->currentUser)) {
        throw new AccessDeniedHttpException('Only an administrator can delete a note others have replied to.');
      }
      $uuid = (string) $thread->uuid();
      $this->manager->deleteThread($thread, $this->currentUser);
      return $this->json(['deleted' => $uuid]);
    }
    $this->manager->deleteMessage($editorial_note_message, $this->currentUser);
    return $this->thread($thread);
  }

  /**
   * Adds or removes the current user's reaction to a message.
   */
  public function react(Request $request, NoteMessageInterface $editorial_note_message): JsonResponse {
    try {
      $data = $this->decode($request);
      $key = $data['reaction'] ?? NULL;
      $on = $data['on'] ?? NULL;
      if (!is_string($key) || !$this->catalogue->isEnabled($key) || !is_bool($on)) {
        throw new NoteValidationException(new TranslatableMarkup('That reaction is not available.'));
      }
      $this->reactions->set((int) $editorial_note_message->id(), (int) $this->currentUser->id(), $key, $on);
    }
    catch (NoteValidationException $e) {
      return $this->invalid($e);
    }
    return $this->thread($this->threadOf($editorial_note_message));
  }

  /**
   * Returns the translation the route names; access already proved it exists.
   */
  protected function host(RouteMatchInterface $route_match): ContentEntityInterface {
    $host = $this->hostAccess->resolve($route_match);
    if (!$host) {
      throw new NotFoundHttpException();
    }
    return $host;
  }

  /**
   * Returns a message's note.
   */
  protected function threadOf(NoteMessageInterface $message): NoteThreadInterface {
    $thread = $message->getThread();
    if (!$thread) {
      throw new NotFoundHttpException();
    }
    return $thread;
  }

  /**
   * Decodes a JSON object request body.
   *
   * @return array<string, mixed>
   *   The decoded body.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  protected function decode(Request $request): array {
    $content = (string) $request->getContent();
    if (strlen($content) > self::MAX_REQUEST_BYTES) {
      throw new NoteValidationException(new TranslatableMarkup('The request is too large.'));
    }
    try {
      $data = JsonInput::decode($content, 16);
    }
    catch (\JsonException) {
      throw new NoteValidationException(new TranslatableMarkup('The request could not be read.'));
    }
    if (!is_array($data) || array_is_list($data) && $data !== []) {
      throw new NoteValidationException(new TranslatableMarkup('The request could not be read.'));
    }
    return $data;
  }

  /**
   * Returns a request value that must be text.
   *
   * @throws \Drupal\editorial_notes\Exception\NoteValidationException
   */
  protected function text(mixed $value): string {
    if (!is_string($value)) {
      throw new NoteValidationException(new TranslatableMarkup('Write something first.'));
    }
    return $value;
  }

  /**
   * Responds with one note, freshly loaded.
   */
  protected function thread(NoteThreadInterface $thread, int $status = 200): JsonResponse {
    $fresh = $this->entityTypeManager->getStorage('editorial_note_thread')->loadUnchanged((int) $thread->id());
    if (!$fresh instanceof NoteThreadInterface) {
      return $this->json(['deleted' => (string) $thread->uuid()]);
    }
    $normalized = $this->normalizer->normalizeThreads([(int) $fresh->id() => $fresh], $this->currentUser);
    return $this->json(['thread' => reset($normalized)], $status);
  }

  /**
   * Responds with a validation message.
   */
  protected function invalid(NoteValidationException $e): JsonResponse {
    return $this->json(['message' => (string) $e->userMessage], 422);
  }

  /**
   * Builds a JSON response that no cache keeps.
   *
   * @param array<string, mixed> $data
   *   The data.
   * @param int $status
   *   The HTTP status.
   */
  protected function json(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

}
