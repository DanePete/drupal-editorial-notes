<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\editorial_notes\Anchor;
use Drupal\editorial_notes\MentionDirectory;
use Drupal\editorial_notes\MentionFinder;
use Drupal\editorial_notes\Notifier;
use Drupal\editorial_notes_test\Hook\TestHooks;
use Drupal\editorial_notes_test\Plugin\Mail\FailingMail;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests who can be mentioned, and who is emailed.
 */
#[CoversClass(MentionFinder::class)]
#[CoversClass(MentionDirectory::class)]
#[CoversClass(Notifier::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class MentionsAndMailTest extends EditorialNotesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'editor',
    'ckeditor5',
    'node',
    'editorial_notes',
    'editorial_notes_test',
  ];

  /**
   * Only active people who can see the note are suggested.
   */
  public function testSuggestions(): void {
    $node = $this->createArticle();
    $blocked = $this->createUser(['access content', 'edit any article content', 'access editorial notes'], 'northwind_blocked');
    $blocked->block()->save();
    // Usernames cannot hold markup, but display names can, through
    // hook_user_format_name_alter(); store one directly to prove escaping.
    $odd = $this->createUser(['access content', 'edit any article content', 'access editorial notes'], 'odd');
    $odd->setUsername('<b>northwind</b> & co')->save();
    $finder = $this->container->get('editorial_notes.mentions');

    $names = array_column($finder->suggest($node, 'body', '', $this->editor), 'name');
    $this->assertContains('northwind_reviewer', $names);
    $this->assertContains('<b>northwind</b> & co', $names);
    $this->assertNotContains('acme_editor', $names, 'Nobody is suggested to themselves.');
    $this->assertNotContains('plain_editor', $names, 'People without the notes permission are not suggested.');
    $this->assertNotContains('reader', $names, 'People who cannot edit the content are not suggested.');
    $this->assertNotContains('northwind_blocked', $names, 'Blocked accounts are not suggested.');

    // Names that start with the search, or have a word that does, come first.
    $suggestions = $finder->suggest($node, 'body', 'NorthWind', $this->editor);
    $this->assertSame(['northwind_reviewer', '<b>northwind</b> & co'], array_column($suggestions, 'name'));
    $this->assertSame('&lt;b&gt;northwind&lt;/b&gt; &amp; co', $suggestions[1]['label'], 'Labels are HTML-escaped.');
    $this->assertSame((int) $odd->id(), $suggestions[1]['uid']);

    // Wildcards in the search are taken literally.
    $this->assertSame([], $finder->suggest($node, 'body', '%', $this->editor));
    $this->assertSame([], $finder->suggest($node, 'body', 'nobody-matches', $this->editor));
  }

  /**
   * Suggestions match the name people see, never the login or the email.
   */
  public function testSuggestionsUseDisplayNames(): void {
    $node = $this->createArticle();
    // A real-name module shows the reviewer by name; saving the account, as
    // such modules do, refreshes the directory.
    $this->container->get('state')->set(TestHooks::DISPLAY_NAMES, [(int) $this->reviewer->id() => 'Jane Doe']);
    Cache::invalidateTags(['user_list']);
    $finder = $this->container->get('editorial_notes.mentions');

    $jane = $finder->suggest($node, 'body', 'jane', $this->editor);
    $this->assertSame(['Jane Doe'], array_column($jane, 'name'));
    $this->assertSame([(int) $this->reviewer->id()], array_column($finder->suggest($node, 'body', 'doe', $this->editor), 'uid'), 'Any word of the name matches.');
    $this->assertSame([], $finder->suggest($node, 'body', 'northwind_rev', $this->editor), 'The login name is not searched.');
    $this->assertSame([], $finder->suggest($node, 'body', 'example.test', $this->editor), 'Email addresses are not searched.');
    $this->assertSame([], $finder->suggest($node, 'body', 'reviewer@', $this->editor));

    // The parser reads the display name too.
    $mentioned = $finder->filter($node, [(int) $this->reviewer->id()], 'Over to @Jane Doe', $this->editor, 'body');
    $this->assertSame([(int) $this->reviewer->id()], array_keys($mentioned));
  }

  /**
   * Only people who can see the note's field are suggested or mentioned.
   */
  public function testMentionsRespectFieldAccess(): void {
    $node = $this->createArticle();
    $finder = $this->container->get('editorial_notes.mentions');
    $reviewer = (int) $this->reviewer->id();
    $this->assertSame([$reviewer], array_column($finder->suggest($node, 'body', 'northwind_reviewer', $this->editor), 'uid'));

    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['body' => ['view' => [$reviewer]]]);
    $this->assertSame([], $finder->suggest($node, 'body', 'northwind_reviewer', $this->editor));
    $this->assertSame([], $finder->filter($node, [$reviewer], '@northwind_reviewer look', $this->editor, 'body'));

    // A thread on the field mentions nobody who cannot see it, and emails
    // nobody about it.
    $this->startNote($node, 'quick', $this->editor, '@northwind_reviewer look', [$reviewer]);
    $this->assertSame([], $this->getMails());
  }

  /**
   * When the authenticated role has the permission, no role filter applies.
   */
  public function testSuggestionsWithAuthenticatedPermission(): void {
    $node = $this->createArticle();
    $role = Role::load(RoleInterface::AUTHENTICATED_ID);
    assert($role instanceof RoleInterface);
    $role->grantPermission('access editorial notes')->grantPermission('edit any article content')->grantPermission('access content')->save();
    $everyone = $this->createUser([], 'northwind_everyone');
    $names = array_column($this->container->get('editorial_notes.mentions')->suggest($node, 'body', 'northwind', $this->editor), 'name');
    $this->assertContains('northwind_everyone', $names);
    $this->assertNotNull($everyone->id());
  }

  /**
   * A mention counts only for a permitted person still named in the text.
   */
  public function testFilter(): void {
    $node = $this->createArticle();
    $finder = $this->container->get('editorial_notes.mentions');
    $reviewer = (int) $this->reviewer->id();
    $body = 'Over to @northwind_reviewer and @plain_editor and @acme_editor';

    $sent = [$reviewer, (int) $this->noNotes->id(), (int) $this->editor->id(), '7', NULL, -1];
    $mentioned = $finder->filter($node, $sent, $body, $this->editor, 'body');
    $this->assertSame([$reviewer], array_keys($mentioned));
    $this->assertSame([], $finder->filter($node, [$reviewer], 'No name here', $this->editor));
    $this->assertSame([], $finder->filter($node, 'not a list', $body, $this->editor));
    $this->assertSame([], $finder->filter($node, [], $body, $this->editor));
  }

  /**
   * A mention emails the mentioned person, with the note and a link.
   */
  public function testMentionMail(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['title' => 'Acme & Northwind launch']);
    $thread = $this->startNote($node, 'brown fox', $this->editor, "@northwind_reviewer can you check <this>?\nSecond line", [(int) $this->reviewer->id()]);

    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $mail = $mails[0];
    $this->assertSame('reviewer@example.test', $mail['to']);
    $this->assertSame('mention', $mail['key']);
    $this->assertSame('acme_editor mentioned you in a note on "Acme & Northwind launch"', $mail['subject']);
    $this->assertStringContainsString('Quoted text: "brown fox"', $mail['body']);
    $this->assertStringContainsString("@northwind_reviewer can you check <this>?\nSecond line", $mail['body']);
    $this->assertStringContainsString('/node/' . $node->id() . '/edit#editorial-note-' . $thread->uuid(), $mail['body']);
  }

  /**
   * A quote across a line break or an inline image reads as text.
   *
   * The editor stands an inline object, such as a line break typed with
   * Shift+Enter or an inline image, for U+FFFC in the quote. The panel never
   * shows that character, and nor must the email or the note's label.
   */
  public function testQuoteWithInlineObjects(): void {
    $node = $this->createArticle('<p>12 Acme Street<br>Northwind</p>');
    $thread = $this->manager()->createThread($node, 'body', 0, new Anchor("12 Acme Street\u{FFFC}Northwind"), '@northwind_reviewer is this the address?', [(int) $this->reviewer->id()], $this->editor);
    $this->assertSame('12 Acme Street Northwind', $thread->label());
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertStringContainsString('Quoted text: "12 Acme Street Northwind"', $mails[0]['body']);
    $this->assertStringNotContainsString("\u{FFFC}", $mails[0]['body']);
  }

  /**
   * The subject is made plain text once, so a title keeps what it says.
   */
  public function testSubjectKeepsTitleCharacters(): void {
    $node = $this->createArticle('<p>The quick brown fox.</p>', ['title' => 'Use <b> & write &amp; in HTML']);
    $this->startNote($node, 'brown fox', $this->editor, '@northwind_reviewer see', [(int) $this->reviewer->id()]);
    $this->assertSame('acme_editor mentioned you in a note on "Use <b> & write &amp; in HTML"', $this->getMails()[0]['subject']);
  }

  /**
   * Mail goes out after the response, and a failure stays out of the way.
   */
  public function testMailFailureLeavesNoMessage(): void {
    $node = $this->createArticle();
    $notifier = $this->container->get('editorial_notes.notifier');
    $this->startNote($node, 'quick', $this->editor, '@northwind_reviewer look', [(int) $this->reviewer->id()]);
    $this->assertSame(1, $notifier->pendingCount(), 'The email waits for the response to be sent.');
    $this->assertSame([], $this->container->get('state')->get('system.test_mail_collector', []));
    $this->assertCount(1, $this->getMails());
    $this->assertSame(0, $notifier->pendingCount());

    $this->config('system.mail')->set('interface.editorial_notes', 'editorial_notes_test_failing')->save();
    $state = $this->container->get('state');
    $messenger = $this->container->get('messenger');

    // A mail system that reports failure: logged, and no message for the
    // editor's next page.
    $thread = $this->startNote($node, 'brown', $this->editor, '@northwind_reviewer look', [(int) $this->reviewer->id()]);
    $this->assertSame(0, $notifier->flush());
    $this->assertSame(1, $state->get(FailingMail::ATTEMPTS));
    $this->assertSame([], $messenger->messagesByType('error'));

    // One that throws: the request is not failed, and the next email still
    // goes. The log says which note and content, never the address the
    // transport's error quotes.
    $logger = new class() extends AbstractLogger {

      /**
       * The messages logged, placeholders filled.
       *
       * @var string[]
       */
      public array $lines = [];

      /**
       * {@inheritdoc}
       *
       * @param mixed $level
       *   The level.
       * @param string|\Stringable $message
       *   The message.
       * @param array<string, mixed> $context
       *   The placeholders.
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->lines[] = strtr((string) $message, array_map('strval', array_filter($context, 'is_scalar')));
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    $state->set(FailingMail::THROW, TRUE);
    $this->manager()->addReply($thread, '@northwind_reviewer again', [(int) $this->reviewer->id()], $this->editor);
    $this->manager()->addReply($thread, '@northwind_reviewer and again', [(int) $this->reviewer->id()], $this->editor);
    $this->assertSame(0, $notifier->flush());
    $this->assertSame(3, $state->get(FailingMail::ATTEMPTS));
    $this->assertSame([], $messenger->messagesByType('error'));
    $failures = array_values(array_filter($logger->lines, static fn (string $line): bool => str_contains($line, 'could not be sent')));
    $this->assertCount(2, $failures);
    $this->assertSame('A note email could not be sent (note ' . $thread->id() . ' on node ' . $node->id() . '): RuntimeException.', $failures[0]);
    foreach ($logger->lines as $line) {
      $this->assertStringNotContainsString('@example.test', $line, 'No address reaches the log.');
    }
  }

  /**
   * Replies email earlier participants once, and never the author.
   */
  public function testReplyMail(): void {
    $node = $this->createArticle();
    $third = $this->createUser(['access content', 'edit any article content', 'access editorial notes'], 'third', FALSE, ['mail' => 'third@example.test']);
    $thread = $this->startNote($node, 'quick', $this->editor);
    $this->manager()->addReply($thread, 'First reply', [], $this->reviewer);
    $this->assertSame(['editor@example.test'], array_column($this->getMails(['key' => 'reply']), 'to'));

    // A participant who is also mentioned gets the mention, not both.
    $this->container->get('state')->set('system.test_mail_collector', []);
    $mentions = [(int) $this->editor->id(), (int) $third->id()];
    $this->manager()->addReply($thread, '@acme_editor and @third, see above', $mentions, $this->reviewer);
    $mails = $this->getMails();
    $this->assertCount(2, $mails);
    $by_address = array_column($mails, 'key', 'to');
    $this->assertSame(['editor@example.test' => 'mention', 'third@example.test' => 'mention'], $by_address);

    // Someone mentioned earlier takes part from then on; a participant who
    // can no longer edit the content is not emailed.
    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->reviewer->removeRole($this->reviewer->getRoles(TRUE)[0])->save();
    $this->manager()->addReply($thread, 'Last word', [], $this->editor);
    $this->assertSame(['third@example.test'], array_column($this->getMails(), 'to'));

    // Nor is one who can no longer see the field the note is on: the email
    // quotes it.
    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, ['body' => ['view' => [(int) $third->id()]]]);
    $this->manager()->addReply($thread, 'After the restriction', [], $this->editor);
    $this->assertSame([], $this->getMails());
    $this->container->get('state')->set(TestHooks::FIELD_ACCESS, []);

    // Off means off.
    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->config('editorial_notes.settings')->set('notify_participants', FALSE)->set('notify_mentions', FALSE)->save();
    $this->manager()->addReply($thread, '@third again', [(int) $third->id()], $this->editor);
    $this->assertSame([], $this->getMails());
  }

  /**
   * The content owner can be told about new notes.
   */
  public function testOwnerMail(): void {
    $owner = $this->createUser(['access content', 'edit own article content', 'access editorial notes'], 'owner', FALSE, ['mail' => 'owner@example.test']);
    $node = $this->createArticle('<p>Owned text</p>', ['uid' => $owner->id()]);
    $this->startNote($node, 'Owned', $this->editor);
    $this->assertSame([], $this->getMails(), 'Off by default.');

    $this->config('editorial_notes.settings')->set('notify_owner', TRUE)->save();
    $this->startNote($node, 'text', $this->editor);
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertSame('new_note', $mails[0]['key']);
    $this->assertSame('owner@example.test', $mails[0]['to']);
    $this->assertSame('acme_editor added a note to "Acme launch notes"', $mails[0]['subject']);

    // The owner writing a note on their own content gets no email.
    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->startNote($node, 'Owned text', $owner);
    $this->assertSame([], $this->getMails());
  }

  /**
   * One author's notes send at most FLOOD_THRESHOLD emails an hour.
   */
  public function testFlood(): void {
    $node = $this->createArticle();
    $flood = $this->container->get('flood');
    for ($i = 0; $i < Notifier::FLOOD_THRESHOLD; $i++) {
      $flood->register(Notifier::FLOOD_EVENT, Notifier::FLOOD_WINDOW, Notifier::FLOOD_PREFIX . '-' . $this->editor->id());
    }
    $thread = $this->startNote($node, 'quick', $this->editor, '@northwind_reviewer look', [(int) $this->reviewer->id()]);
    $this->assertSame([], $this->getMails());
    $this->assertNotNull($thread->id(), 'The note is still saved.');
    // Other authors are not held back.
    $this->manager()->addReply($thread, '@acme_editor done', [(int) $this->editor->id()], $this->reviewer);
    $this->assertCount(1, $this->getMails());
  }

}
