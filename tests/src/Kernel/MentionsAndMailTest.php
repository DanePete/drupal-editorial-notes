<?php

declare(strict_types=1);

namespace Drupal\Tests\editorial_notes\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\editorial_notes\MentionFinder;
use Drupal\editorial_notes\Notifier;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who can be mentioned, and who is emailed.
 */
#[CoversClass(MentionFinder::class)]
#[CoversClass(Notifier::class)]
#[Group('editorial_notes')]
#[RunTestsInSeparateProcesses]
class MentionsAndMailTest extends EditorialNotesKernelTestBase {

  use AssertMailTrait;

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

    $names = array_column($finder->suggest($node, '', $this->editor), 'name');
    $this->assertContains('northwind_reviewer', $names);
    $this->assertContains('<b>northwind</b> & co', $names);
    $this->assertNotContains('acme_editor', $names, 'Nobody is suggested to themselves.');
    $this->assertNotContains('plain_editor', $names, 'People without the notes permission are not suggested.');
    $this->assertNotContains('reader', $names, 'People who cannot edit the content are not suggested.');
    $this->assertNotContains('northwind_blocked', $names, 'Blocked accounts are not suggested.');

    $suggestions = $finder->suggest($node, 'northwind', $this->editor);
    $this->assertSame(['<b>northwind</b> & co', 'northwind_reviewer'], array_column($suggestions, 'name'));
    $this->assertSame('&lt;b&gt;northwind&lt;/b&gt; &amp; co', $suggestions[0]['label'], 'Labels are HTML-escaped.');
    $this->assertSame((int) $odd->id(), $suggestions[0]['uid']);

    // LIKE wildcards in the search are taken literally.
    $this->assertSame([], $finder->suggest($node, '%', $this->editor));
    $this->assertSame([], $finder->suggest($node, 'nobody-matches', $this->editor));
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
    $names = array_column($this->container->get('editorial_notes.mentions')->suggest($node, 'northwind', $this->editor), 'name');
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
    $mentioned = $finder->filter($node, $sent, $body, $this->editor);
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
      $flood->register(Notifier::FLOOD_EVENT, Notifier::FLOOD_WINDOW, 'uid:' . $this->editor->id());
    }
    $thread = $this->startNote($node, 'quick', $this->editor, '@northwind_reviewer look', [(int) $this->reviewer->id()]);
    $this->assertSame([], $this->getMails());
    $this->assertNotNull($thread->id(), 'The note is still saved.');
    // Other authors are not held back.
    $this->manager()->addReply($thread, '@acme_editor done', [(int) $this->editor->id()], $this->reviewer);
    $this->assertCount(1, $this->getMails());
  }

}
