<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Functional;

use Drupal\Core\Session\AccountInterface;
use Drupal\editorial_notes\Controller\NotesApiController;
use Drupal\editorial_notes\NoteMessageInterface;
use Drupal\editorial_notes\NoteThreadInterface;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\editorial_notes\Traits\EditorialNotesTestTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests access to, and input handling of, every notes endpoint.
 */
#[CoversClass(NotesApiController::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class ApiAccessTest extends BrowserTestBase {

  use EditorialNotesTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'ckeditor5', 'editorial_notes', 'editorial_notes_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The article.
   */
  protected NodeInterface $node;

  /**
   * A note on it, by the editor, with a reply by the reviewer.
   */
  protected NoteThreadInterface $thread;

  /**
   * The note's first message.
   */
  protected NoteMessageInterface $first;

  /**
   * The reviewer's reply.
   */
  protected NoteMessageInterface $reply;

  /**
   * People.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  protected array $people = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article']);
    $this->createNotesFormat();
    $edit = ['access content', 'edit any article content', 'use text format notes_html'];
    $this->people = [
      'editor' => $this->drupalCreateUser([...$edit, 'access editorial notes'], 'acme_editor'),
      'reviewer' => $this->drupalCreateUser([...$edit, 'access editorial notes'], 'northwind_reviewer'),
      'no_notes' => $this->drupalCreateUser($edit, 'plain_editor'),
      'cannot_edit' => $this->drupalCreateUser(['access content', 'access editorial notes'], 'reader'),
      'admin' => $this->drupalCreateUser(['access content', 'administer editorial notes'], 'notes_admin'),
    ];
    $this->node = $this->createArticle();
    $this->thread = $this->startNote($this->node, 'brown fox', $this->people['editor']);
    $manager = $this->container->get('editorial_notes.manager');
    $this->reply = $manager->addReply($this->thread, 'Agreed', [], $this->people['reviewer']);
    $messages = $manager->loadMessages([(int) $this->thread->id()])[(int) $this->thread->id()];
    $first = reset($messages);
    assert($first instanceof NoteMessageInterface);
    $this->first = $first;
  }

  /**
   * Reading notes needs the permission and edit access to the content.
   */
  public function testReadAccess(): void {
    $threads = $this->hostPath('threads');
    $mentions = $this->hostPath('mentions');
    foreach ([NULL, 'no_notes', 'cannot_edit', 'admin'] as $who) {
      $this->assertSame(403, $this->call('GET', $threads, NULL, $who)->getStatusCode(), "$who reading notes");
      $this->assertSame(403, $this->call('GET', $mentions, NULL, $who)->getStatusCode(), "$who reading mentions");
    }

    $response = $this->call('GET', $threads, NULL, 'editor');
    $this->assertSame(200, $response->getStatusCode());
    $cache_control = $response->getHeaderLine('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('no-store', $cache_control);
    $data = $this->json($response);
    $this->assertSame(['open' => 1, 'resolved' => 0], $data['counts']);
    $this->assertSame((string) $this->thread->uuid(), $data['threads'][0]['uuid']);
    $this->assertSame('brown fox', $data['threads'][0]['anchor']['exact']);
    $this->assertCount(2, $data['threads'][0]['messages']);
    $this->assertSame(['reply' => TRUE, 'resolve' => TRUE, 'move' => TRUE, 'delete' => FALSE], $data['threads'][0]['can']);
    $this->assertTrue($data['threads'][0]['messages'][0]['can']['edit']);
    $this->assertFalse($data['threads'][0]['messages'][1]['can']['edit'], 'Not someone else\'s message.');

    $response = $this->call('GET', $mentions . '?field=body&q=north', NULL, 'editor');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['northwind_reviewer'], array_column($this->json($response)['suggestions'], 'name'));
    // Suggestions are for one field, which must be named and visible.
    foreach (['?q=north', '?field=title&q=north'] as $query) {
      $this->assertSame(422, $this->call('GET', $mentions . $query, NULL, 'editor')->getStatusCode(), $query);
    }
    $this->assertSame(400, $this->call('GET', $mentions . '?field[]=body&q=north', NULL, 'editor')->getStatusCode());

    // Bad hosts are refused, never an error.
    $bad_hosts = [
      '/editorial-notes/node/999/en/threads',
      '/editorial-notes/node/1/fr/threads',
      '/editorial-notes/filter_format/1/en/threads',
      '/editorial-notes/user/1/en/threads',
    ];
    foreach ($bad_hosts as $path) {
      $this->assertSame(403, $this->call('GET', $path, NULL, 'editor')->getStatusCode(), $path);
    }
    $this->assertSame(404, $this->call('GET', '/editorial-notes/node/abc/en/threads', NULL, 'editor')->getStatusCode());
  }

  /**
   * Starting a note: permission, edit access, CSRF and input checks.
   */
  public function testCreate(): void {
    $path = $this->hostPath('threads');
    $body = [
      'field' => 'body',
      'delta' => 0,
      'anchor' => ['exact' => 'lazy dog', 'prefix' => 'over the ', 'suffix' => '.', 'start' => 35, 'end' => 43],
      'body' => 'Which dog?',
      'mentions' => [],
    ];
    foreach ([NULL, 'no_notes', 'cannot_edit'] as $who) {
      $this->assertSame(403, $this->call('POST', $path, $body, $who)->getStatusCode(), (string) $who);
    }
    $this->assertSame(403, $this->call('POST', $path, $body, 'editor', FALSE)->getStatusCode(), 'A write without the CSRF header is refused.');

    $response = $this->call('POST', $path, $body, 'editor');
    $this->assertSame(201, $response->getStatusCode());
    $this->assertSame('lazy dog', $this->json($response)['thread']['anchor']['exact']);

    $invalid = [
      'not JSON' => ['{', 'The request could not be read.'],
      'a JSON list' => ['[1,2]', 'The request could not be read.'],
      'a title note' => [['field' => 'title'] + $body, 'Notes cannot be added to this field.'],
      'a string delta' => [['delta' => '0'] + $body, 'Notes cannot be added to this field.'],
      'no anchor' => [['anchor' => NULL] + $body, 'The text to attach the note to is missing.'],
      'an empty body' => [['body' => '  '] + $body, 'Write something first.'],
      'a body array' => [['body' => ['x']] + $body, 'Write something first.'],
    ];
    foreach ($invalid as $case => [$input, $message]) {
      $response = $this->call('POST', $path, $input, 'editor');
      $this->assertSame(422, $response->getStatusCode(), $case);
      $this->assertSame($message, $this->json($response)['message'], $case);
    }
    $response = $this->call('POST', $path, str_repeat('x', NotesApiController::MAX_REQUEST_BYTES + 1), 'editor');
    $this->assertSame('The request is too large.', $this->json($response)['message']);
  }

  /**
   * Replying, resolving, moving and reacting follow access to the note.
   */
  public function testThreadActions(): void {
    $id = $this->thread->id();
    $react = "/editorial-notes/message/{$this->first->id()}/reactions";
    $move = "/editorial-notes/thread/$id/anchor";
    $anchor_to = fn (string $field, string $langcode): array => [
      'field' => $field,
      'delta' => 0,
      'langcode' => $langcode,
      'anchor' => ['exact' => 'lazy dog'],
    ];
    $actions = [
      ['POST', "/editorial-notes/thread/$id/messages", ['body' => 'More', 'mentions' => []], 201],
      ['POST', "/editorial-notes/thread/$id/status", ['resolved' => TRUE], 200],
      ['POST', $move, $anchor_to('body', 'en'), 200],
      ['POST', $react, ['reaction' => 'thumbs_up', 'on' => TRUE], 200],
    ];
    foreach ($actions as [$method, $path, $body, $status]) {
      foreach ([NULL, 'no_notes', 'cannot_edit', 'admin'] as $who) {
        $this->assertSame(403, $this->call($method, $path, $body, $who)->getStatusCode(), "$who: $path");
      }
      $this->assertSame(403, $this->call($method, $path, $body, 'reviewer', FALSE)->getStatusCode(), "No CSRF header: $path");
      $this->assertSame($status, $this->call($method, $path, $body, 'reviewer')->getStatusCode(), $path);
    }
    $this->assertSame(405, $this->call('GET', "/editorial-notes/thread/$id/status", NULL, 'reviewer')->getStatusCode());

    $data = $this->json($this->call('POST', $react, ['reaction' => 'heart', 'on' => TRUE], 'editor'));
    $reactions = array_column($data['thread']['messages'][0]['reactions'], NULL, 'key');
    $this->assertSame(1, $reactions['thumbs_up']['count']);
    $this->assertFalse($reactions['thumbs_up']['mine'], 'The reviewer reacted, not the editor.');
    $this->assertTrue($reactions['heart']['mine']);
    $this->assertSame(['northwind_reviewer'], $reactions['thumbs_up']['names']);

    foreach ([
      'unknown reaction' => [$react, ['reaction' => 'skull', 'on' => TRUE]],
      'missing state' => ["/editorial-notes/thread/$id/status", ['resolved' => 'yes']],
      'other translation' => [$move, $anchor_to('body', 'fr')],
      'moved to the title' => [$move, $anchor_to('title', 'en')],
    ] as $case => [$path, $body]) {
      $this->assertSame(422, $this->call('POST', $path, $body, 'editor')->getStatusCode(), $case);
    }
  }

  /**
   * People change their own messages; deleting a note follows its own rule.
   */
  public function testMessageEditAndDelete(): void {
    $reply_path = "/editorial-notes/message/{$this->reply->id()}";
    $first_path = "/editorial-notes/message/{$this->first->id()}";
    $this->assertSame(403, $this->call('PATCH', $reply_path, ['body' => 'Hijacked'], 'editor')->getStatusCode());
    $this->assertSame(403, $this->call('PATCH', $reply_path, ['body' => 'Hijacked'], 'admin')->getStatusCode());
    $this->assertSame(403, $this->call('PATCH', $reply_path, ['body' => 'Edited'], 'reviewer', FALSE)->getStatusCode());
    $response = $this->call('PATCH', $reply_path, ['body' => 'Edited'], 'reviewer');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($this->json($response)['thread']['messages'][1]['edited']);

    // The editor cannot delete the note: the reviewer replied.
    $response = $this->call('DELETE', $first_path, NULL, 'editor');
    $this->assertSame(403, $response->getStatusCode(), substr((string) $response->getBody(), 0, 3000));
    $this->assertSame(403, $this->call('DELETE', "/editorial-notes/thread/{$this->thread->id()}", NULL, 'editor')->getStatusCode());
    $this->assertSame(403, $this->call('DELETE', $reply_path, NULL, 'editor')->getStatusCode());
    // The reviewer deletes their reply, and then the editor can delete.
    $this->assertSame(200, $this->call('DELETE', $reply_path, NULL, 'reviewer')->getStatusCode());
    $response = $this->call('DELETE', $first_path, NULL, 'editor');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame((string) $this->thread->uuid(), $this->json($response)['deleted']);
    $this->assertSame(404, $this->call('DELETE', $first_path, NULL, 'editor')->getStatusCode());
  }

  /**
   * A field hidden from someone hides its notes on every endpoint.
   */
  public function testFieldAccess(): void {
    $this->addTextField();
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged((int) $this->node->id());
    assert($node instanceof NodeInterface);
    $this->node = $node;
    $this->node->set('field_legal', ['value' => '<p>Settlement is 4.2 million.</p>', 'format' => 'notes_html'])->save();
    $legal = $this->startNoteOn($this->node, 'field_legal', 'Settlement is 4.2 million', $this->people['editor']);
    $messages = $this->container->get('editorial_notes.manager')->loadMessages([(int) $legal->id()])[(int) $legal->id()];
    $message = reset($messages);
    assert($message instanceof NoteMessageInterface);
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['field_legal' => ['view' => [(int) $this->people['reviewer']->id()]]]);

    $response = $this->call('GET', $this->hostPath('threads'), NULL, 'reviewer');
    $this->assertSame(200, $response->getStatusCode());
    $body = (string) $response->getBody();
    $this->assertStringNotContainsString('Settlement', $body);
    $this->assertStringNotContainsString('counsel', $body);
    $this->assertSame(['open' => 1, 'resolved' => 0], $this->json($response)['counts']);
    $editor_view = $this->json($this->call('GET', $this->hostPath('threads'), NULL, 'editor'));
    $this->assertSame(['open' => 2, 'resolved' => 0], $editor_view['counts']);

    $id = $legal->id();
    foreach ([
      ['POST', "/editorial-notes/thread/$id/messages", ['body' => 'Saw it', 'mentions' => []]],
      ['POST', "/editorial-notes/thread/$id/status", ['resolved' => TRUE]],
      [
        'POST',
        "/editorial-notes/thread/$id/anchor",
        ['field' => 'body', 'delta' => 0, 'langcode' => 'en', 'anchor' => ['exact' => 'lazy dog']],
      ],
      ['DELETE', "/editorial-notes/thread/$id", NULL],
      ['POST', "/editorial-notes/message/{$message->id()}/reactions", ['reaction' => 'thumbs_up', 'on' => TRUE]],
      ['PATCH', "/editorial-notes/message/{$message->id()}", ['body' => 'Changed']],
      ['DELETE', "/editorial-notes/message/{$message->id()}", NULL],
    ] as [$method, $path, $data]) {
      $response = $this->call($method, $path, $data, 'reviewer');
      $this->assertSame(403, $response->getStatusCode(), "$method $path");
      $this->assertStringNotContainsString('Settlement', (string) $response->getBody());
    }
    $mentions = $this->hostPath('mentions');
    $this->assertSame(422, $this->call('GET', $mentions . '?field=field_legal&q=acme', NULL, 'reviewer')->getStatusCode());
    // And the editor cannot mention the reviewer on that field.
    $this->assertSame([], $this->json($this->call('GET', $mentions . '?field=field_legal&q=north', NULL, 'editor'))['suggestions']);
  }

  /**
   * One broken character in a request costs that character, not the request.
   */
  public function testBrokenSurrogates(): void {
    // Half an emoji at the start of the prefix and the end of the suffix,
    // as a browser that cuts text by code unit would send them.
    $raw = '{"field":"body","delta":0,"anchor":{"exact":"lazy dog","prefix":"\ude80 over the ","suffix":". \ud83d","start":35,"end":43},"body":"Which dog? \ud83d\ude80","mentions":[]}';
    $response = $this->call('POST', $this->hostPath('threads'), $raw, 'editor');
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $thread = $this->json($response)['thread'];
    $this->assertSame("\u{FFFD} over the ", $thread['anchor']['prefix']);
    $this->assertSame(". \u{FFFD}", $thread['anchor']['suffix']);
    $this->assertSame('Which dog? 🚀', $thread['messages'][0]['body'], 'Whole pairs are kept.');
  }

  /**
   * Administrators can delete any note, even on content they cannot edit.
   */
  public function testAdminDelete(): void {
    $path = "/editorial-notes/thread/{$this->thread->id()}";
    $this->assertSame(403, $this->call('DELETE', $path, NULL, 'reviewer')->getStatusCode());
    $this->assertSame(200, $this->call('DELETE', $path, NULL, 'admin')->getStatusCode());
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('editorial_note_thread')->loadUnchanged((int) $this->thread->id()));
  }

  /**
   * Returns the path of one of the article's host endpoints.
   */
  protected function hostPath(string $endpoint): string {
    return '/editorial-notes/node/' . $this->node->id() . '/en/' . $endpoint;
  }

  /**
   * Sends a request as someone, with or without the CSRF header.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path.
   * @param mixed $body
   *   An array to send as JSON, a raw string, or NULL.
   * @param string|null $who
   *   A key of $this->people, or NULL for anonymous.
   * @param bool $csrf
   *   Whether to send the CSRF token header.
   */
  protected function call(string $method, string $path, mixed $body, ?string $who, bool $csrf = TRUE): ResponseInterface {
    $account = $who ? $this->people[$who] : NULL;
    $this->switchTo($account);
    $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
    // An anonymous visitor has no session. Asking the browser for its cookies
    // before it has visited a page is an error on Drupal's 12.x branch, and a
    // test may start with an anonymous call.
    $cookies = $account ? $this->getSessionCookies() : new CookieJar();
    if ($csrf && $method !== 'GET') {
      $headers['X-CSRF-Token'] = (string) $this->getHttpClient()->request('GET', $this->buildUrl('/session/token'), ['cookies' => $cookies])->getBody();
    }
    $query = [];
    if (str_contains($path, '?')) {
      [$path, $query_string] = explode('?', $path, 2);
      parse_str($query_string, $query);
    }
    return $this->getHttpClient()->request($method, $this->buildUrl($path, ['query' => $query]), [
      'cookies' => $cookies,
      'headers' => $headers,
      'body' => is_array($body) ? json_encode($body) : $body,
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Logs in as an account, or out.
   */
  protected function switchTo(?AccountInterface $account): void {
    $current = $this->loggedInUser;
    if ($account === NULL) {
      if ($current) {
        $this->drupalLogout();
      }
      return;
    }
    if (!$current || (int) $current->id() !== (int) $account->id()) {
      assert($account instanceof UserInterface);
      $this->drupalLogin($account);
    }
  }

  /**
   * Decodes a JSON response.
   *
   * @return array<string, mixed>
   *   The data.
   */
  protected function json(ResponseInterface $response): array {
    $data = json_decode((string) $response->getBody(), TRUE);
    $this->assertIsArray($data, (string) $response->getBody());
    return $data;
  }

}
