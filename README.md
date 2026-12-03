# Editorial Notes

## Table of contents

- Introduction
- Requirements
- Installation
- Configuration
- Usage
- Architecture
- API
- Troubleshooting
- FAQ
- Maintainers


## Introduction

Editorial Notes lets editors attach comment threads, called notes, to passages
of text while they edit, the way comments work in a shared document. A note is
anchored to the selected text inside CKEditor 5 and moves with it as the text
around it changes. People reply, mention colleagues, react, and resolve notes
when they are dealt with. Optionally, open notes hold back any new version
of the content from going live until they are resolved.

CKEditor 5's own comments are part of a paid plan. This module builds the
same idea on CKEditor 5's open-source markers API and is free.

What sets it apart:

- **Notes sit on text, not on fields.** Select a phrase, press Ctrl+Alt+M
  (Cmd+Option+M on a Mac), write. The note is highlighted on that phrase and
  stays on it while people type, paste, undo, or switch to source editing.
- **The content stays clean.** Notes are never written into the field's HTML.
  The saved HTML is exactly what the editor would save without the module, so
  nothing has to be stripped on output, no text format needs extra tags, and
  uninstalling leaves the content untouched.
- **Notes survive saves and outside edits.** When the content is saved, each
  note's passage is stored as a quote with its surrounding text. The next time
  the editor opens, the quote is found again, even if text around it changed.
  If the passage itself was deleted, the note says so and can be attached to
  new text.
- **Keyboard and screen reader friendly.** The Notes panel is operable from
  the keyboard, announces changes, and moves focus predictably between the
  editor and the panel.

For a full description, visit the
[project page](https://www.drupal.org/project/editorial_notes).

Report bugs and suggest features in the
[issue queue](https://www.drupal.org/project/issues/editorial_notes).


## Requirements

- Drupal 11.3 or later, or Drupal 12.
- PHP 8.3 or later.
- The core CKEditor 5, Editor, Filter, Text and User modules.

Optional:

- Views (core) adds the notes overview at Content » Notes.
- Content Moderation (core) lets the publishing gate act on moderation
  states. Without it, the gate acts on the Published checkbox.
- Drush 13 provides `editorial-notes:list` (`edn-list`) and
  `editorial-notes:purge-resolved` (`edn-purge-resolved`); see "Drush" under
  Usage.


## Installation

Install as you would normally install a contributed Drupal module:

```sh
composer require drupal/editorial_notes
drush en editorial_notes
```

For further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

The module ships its CKEditor 5 plugin already built, in `js/build`. You only
need Node.js if you change the plugin's source; see "Building the plugin"
below.


## Configuration

1. Go to Administration » Configuration » Content authoring » Text formats
   and editors, edit a format that uses CKEditor 5 (for example Basic HTML),
   and drag the **Add note** button into the toolbar. The button adds no HTML
   tags, so the format's allowed tags do not change.
2. Grant permissions at Administration » People » Permissions:
   - **Use editorial notes**: see, add, reply to, react to, resolve and
     reopen notes. People only ever see notes on content they can edit, and
     on fields they can see (see "Who sees a note" below).
   - **View the notes overview**: the list of notes at Content » Notes, on
     content the person can view, including content they cannot edit. It
     shows quoted text, so it is marked as restricted. While the content has
     a draft newer than its live version, its notes are listed only to
     people who may read that draft (see "The overview" under Usage).
   - **Publish with open notes**: publish even when the publishing gate is on.
   - **Administer editorial notes**: change the settings, and see and delete
     any note, including notes on content and fields the person cannot
     otherwise see, so orphaned notes can be cleaned up.
3. Optionally, change the settings at Administration » Configuration »
   Content authoring » Editorial notes (`/admin/config/content/editorial-notes`):
   - which reactions people can add, or none;
   - who is emailed: mentioned people (on by default), everyone taking part in
     a note when someone replies (on by default), and the content owner when a
     note is added (off by default);
   - whether open notes block publishing (off by default), and who they hold
     back: everyone, or only people who can see the notes;
   - the longest note, and how long resolved notes are kept.

The status report (Administration » Reports » Status report) says whether any
text format has the Add note button.


## Usage

### Adding a note

Open saved content for editing, select text in a CKEditor 5 field and press
**Add note** in the toolbar, or Ctrl+Alt+M (Cmd+Option+M). The Notes panel
opens a box for the note; the selected text gets a dashed highlight until the
note is posted. Press **Post note** or Ctrl+Enter (Cmd+Enter).

On Windows, Ctrl+Alt is the same key as AltGr, so on layouts where AltGr+M
types a character (µ on a German keyboard), that keystroke starts a note
while text is selected, rather than typing the character. With nothing
selected it types as usual. CKEditor's own commercial comments make the same
choice.

Notes can be added once content has been saved for the first time, and once
a new translation has been saved; until then, the panel says so.

### Mentions

Type `@` and part of someone's name in a note or reply: the name the site
shows for them, which a real-name module may set. Login names and email
addresses are never searched. Only people who can see the note are listed:
they have "Use editorial notes", can edit the content and can see the field
the note is on. Pick one with the arrow keys and Enter, or the mouse.
Mentioned people are emailed a link that opens the content with the note
selected. Anyone mentioned in a note is also emailed about later replies.

Names come from a directory of the accounts that hold a notes permission,
cached until an account or role changes. It holds up to 10,000 accounts, by
account ID; on a site with more, people beyond that cannot be suggested.

### The Notes panel

On node forms in Claro and core's Default Admin, the panel sits in the form's
sidebar and stays in view as you scroll. On other forms it follows the fields.

- **Open** and **Resolved** switch between the open notes, in the order they
  appear in the text, and the resolved ones, most recent first.
- Choosing a note's quoted text moves the cursor to that text in the editor.
- With the cursor inside noted text, Ctrl+Alt+M moves to its note, and the
  note's text is read out by screen readers after a short pause.
- Escape in the panel returns to the editor.
- **Reply**, **Resolve**, **Reopen**, reactions, and **Edit** or **Delete**
  on your own messages work without leaving the form, and without saving it.
  Replying to a resolved note reopens it.
- A note whose text has been deleted shows that the text was changed or
  removed, and offers **Attach to selected text**: select new text in the
  editor and press it.

### The overview

With Views installed, Content » Notes (`/admin/content/editorial-notes`)
lists notes: the quoted text, the content, the field, who started the note,
how many replies it has and when it last changed. It shows open notes by
default and can be filtered by status. The view is `editorial_notes` and can
be changed like any other.

Every view of notes, this one or one a site builds, leaves out the notes the
viewer may not see: on content they cannot view, on a field they cannot see,
or on content that is gone (shown to administrators only). Filtering,
sorting or a contextual filter on the quoted text would tell people whether
text they cannot see contains a phrase, so those are offered to
administrators of notes only; that includes sorting a table by the quoted
text through the URL (`?order=quote`), which for anyone else sorts as if it
were not there. Results vary by user and are not cached.

Notes are written on the edit form, which opens the latest version of the
content. When that is a draft that is not live yet, such as a forward draft
under Content Moderation, a note's quoted text may be words only the draft
has. So someone who sees a note only through "View the notes overview" sees
it, while such a draft exists, only if they may read the draft the way core
lets them: view access to it (for unpublished content, "View any
unpublished content" or their own), plus "View the latest version" or
access to that revision on the Revisions tab. People who can edit the
content see its notes either way. Once the draft is published, or there is
none, viewing the content is enough again.

Quoted text shows as plain text: a line break or an inline image inside the
passage shows as a space, as in the emails.

### The publishing gate

With **Block publishing while notes are open** on, open notes hold back every
pending version of the content from becoming live: unpublished content, a
forward draft, a workspace, an older revision, a new translation. They never
hold back a save of the live revision itself.

Precisely: going live means a save leaves a translation published as the
default revision when it was not live before. It was live only if the save
starts from the current default revision and that revision is published in
that translation. So all of these count as going live:

- ticking Published, or moving into a published moderation state;
- publishing a draft on top of a published revision (a forward draft);
- **Revert** on the Revisions tab, for the whole content or one translation,
  and making any older revision the default;
- adding a translation that is published on its first save;
- changing the content's language in the same save that publishes it; the
  notes are counted under the old language and the new one;
- publishing the original when Published is shared across translations, which
  publishes every translation: each is held back by its own open notes.

Saving the live revision of content that is already published is never
blocked, so live content can always be fixed. That includes a save from code
of an outdated copy of live content: an object loaded (or last saved) as the
published default revision, still holding that revision, and saved after a
newer one. An object that saved a draft or other pending version since then
holds that version, and is held back like any pending version. Code that
builds an entity from an older revision's values without its revision ID is
judged as an edit of what is live now: that is a revert made by hand in code,
trusted the way a save marked as syncing is.

What this means on a site with Content Moderation:

- Editing published content directly, with no draft, and keeping it
  Published (the state the form offers first) is a save of the live revision.
  It goes live without the gate, whatever notes are open; that is how urgent
  fixes stay possible. Saving the same change as a draft and publishing the
  draft later is held back. To have every change reviewed, split core's
  **Publish** transition in the workflow: keep draft to published as
  "Publish", add a separate published to published transition (for example
  "Fix live content"), and grant that one only to the people allowed to
  change live content without review.
- One open note on a page holds back every later draft of that page until it
  is resolved, including a note nobody is looking at any more. Resolve or
  delete stale notes.

It holds however the content is published:

- the edit form, REST and JSON:API (which validate first, so the person gets
  the reason as a form error or a 422 response);
- Content Moderation's **Change to** control on the content's page, and the
  revision **Revert** forms;
- the **Publish content** action on the content overview, which skips the
  content and says why;
- scheduled publishing with Scheduler 2.x, which leaves the content
  unpublished and tries again on each cron run;
- publishing a workspace, which stops and names the content. A workspace's
  revision is never the live one, so, like a forward draft, every published
  item in it goes live when the workspace is published. Publishing a workspace
  is all or nothing: one open note on any page it changed stops the whole
  workspace from being published;
- any other save, from code or Drush, which throws a
  `PublishingBlockedException` (wrapped in an `EntityStorageException`).

**Who it holds back** is a setting. With **Everyone** (the default), every
publish waits, including cron and Drush, which see no notes. Someone who
cannot see the notes is told how many there are and who started them, so
they know whom to ask. With **Only people who can see the notes**, a note
holds back people who could read and resolve it, and others publish as usual,
as do cron and Drush. Give publishers "Use editorial notes" to hold them to
the notes either way.

Notes stay with the content they were written on. Duplicating content (with
modules such as Entity Clone, Quick Node Clone or Replicate) does not copy its
notes, so a copy can be published at once, whatever notes the original has.

**The escape hatches**, for a site administrator:

- the **Publish with open notes** permission (user 1 has it), for a person
  or for code that switches to such an account;
- saves marked as syncing (`$entity->setSyncing(TRUE)`), which copy a
  decision made elsewhere: migrations, content deployment tools;
- turning the gate off, for example
  `drush config:set editorial_notes.settings block_publishing 0`.


### Drush

```sh
# The 100 open notes with the latest activity (alias: edn-list).
drush editorial-notes:list
# Every note on node 12, open or resolved.
drush edn-list node 12 --status=all
# Open notes as JSON, for a script.
drush edn-list --format=json
# Delete resolved notes untouched for six months, with their replies
# (alias: edn-purge-resolved; the default is 90 days). It asks first; add
# --yes in a script.
drush editorial-notes:purge-resolved --older-than=180
```


## Architecture

### Where a note lives

A note is two content entities and a small table:

- `editorial_note_thread`: the note itself. It records the content it is on
  (entity type, ID and translation), the field and field item, the revision
  the anchor was last saved against, the anchor, and whether the note is
  resolved and by whom.
- `editorial_note_message`: each message, the first one being the note's own
  text. Messages are plain text; they are never run through a text format and
  are always printed escaped.
- `editorial_notes_reaction`: who reacted to which message, and how.

Both entity types are internal: they are not exposed through REST or JSON:API.
Every change goes through `NoteManager`, so limits, mention checks, events and
email apply the same way everywhere.

### Anchoring

While the editor is open, each open note is a CKEditor 5 model marker in the
`editorialNote` group, named after the note's UUID. Markers are managed by
operations, so undo and redo put them back with the text, and they do not
affect the data: `editor.getData()`, and so the saved HTML, never contains
them. Only the editing view highlights them.

Markers do not survive a save, so the module stores each note's passage
outside the HTML, as a W3C Web Annotation TextQuoteSelector (the exact text,
plus up to 32 characters before and after) and a TextPositionSelector (its
offsets). Offsets count UTF-16 code units in a plain-text projection of the
editor's model: text as is, one line break between blocks, and an object
replacement character for each inline object.

When an edit form opens, the plugin builds that projection and looks for each
open note's quote. Every occurrence is a candidate, scored one point per
matching character of context on either side, less its distance from the
stored offset as a fraction of the text length. Context always decides; the
offset only breaks ties. Occurrences whose whole context is still around them
are looked for first, with one search, since nothing can beat them; only when
there are none is every occurrence scored. Either way every occurrence
counts, however common the phrase, and the work grows only with the length of
the text. When the quote is not found in the note's field item, the other
items of the same field are tried, since multiple-value items can be
reordered; a note stays with the one editor that found it, and one no editor
has found yet is looked for again as each editor of its field becomes ready.
A note whose quote is nowhere to be found is shown as detached.

When the form is submitted, the editor reports where every open note's marker
now is, in a hidden field. After the content is saved, those anchors replace
the stored ones and are tied to the new revision. A note whose marker
collapsed because its text was deleted is marked detached and keeps its last
anchor, the best chance of finding the passage if it comes back.

Leaving source editing mode replaces the editor's content, which leaves every
marker collapsed at the start. The plugin records each note's anchor just
before and looks the passage up again just after.

### Translations

A note on a translatable field belongs to the translation it was written on.
A note on a field that is not translatable is shared, stored with the language
code `zxx`, and shows on every translation's form. Deleting a translation
deletes its own notes. Changing the language of the original moves its notes
to the new language code.

### Who sees a note

A note is as private as the text it is on. Seeing it takes "Use editorial
notes", edit access to the content (so node access grants apply) and view
access to the field, in the note's translation. Replying to it, reacting,
resolving, moving or deleting it takes edit access to the field as well.
Moving a note to new text takes edit access to the translation it moves to:
a note every translation shares can be moved from any translation's form,
and moving it onto translatable text makes it that translation's note. A
field-access module such as Field Permissions keeps a restricted field's notes
from everyone it hides the field from: they are left out of the panel, its
counts, the endpoints, the overview, mention suggestions and emails, and the
anchors the edit form sends cannot touch them.

### Workspaces

Notes belong to the live site. In a workspace other than Live, the panel says
notes are not available, the endpoints refuse, and saving content there
leaves the live notes' anchors as they are. Publishing a workspace runs the
publishing gate on the content it would take live.

### Fields that go away

When a field is removed from one bundle, its notes on that bundle's content
stop showing and stop counting for the publishing gate at once; cron then
deletes them in chunks. Deleting a field storage does the same for every
bundle.

### The panel and its endpoints

The panel is plain JavaScript (`js/editorial-notes.*.js`). It talks to JSON
endpoints under `/editorial-notes/`, which check access on every request (see
"Who sees a note"). Writes need the `X-CSRF-Token` header from
`/session/token`. Responses are private and never stored. Request bodies are
decoded tolerantly: a character cut in half becomes U+FFFD, so one broken
character never costs a whole request or the anchors of other notes.

Emails go out after the response is sent, so posting never waits on the mail
server, and a failed send is logged on the `editorial_notes` channel rather
than shown to the editor on some later page.

### Performance

The edit form loads every open note on the content in one request. Nothing is
queried per note: the request uses a fixed number of queries, plus three more
for each further 500 messages, because messages, their mentions and reactions
are loaded in chunks of 500 to bound memory. On a test site with 200 open
notes of three messages each on a 20,000-word article, loading and preparing
the notes took 0.47 seconds of server time (11 queries for 10 notes, 14 for
200), and in the browser the editor placed all 200 notes in about 0.1 seconds
and listed them in about 0.1 seconds. The build report has the details. A
piece of content holds at most 1,000 notes and a note at most 500 messages, so
no load is unbounded.

For people without "Administer editorial notes", each overview request (and
any view of notes) checks the notes matching its filters before paging, so
its counts reveal nothing about notes they cannot see: up to 10,000 notes and
their content, loaded and access-checked in chunks of 200. Past 10,000
matching notes, the listing covers the first ones in its own order, without
saying so; narrow the filters to reach later ones. Administrators skip the
check.

Mention suggestions check access for up to 200 matching accounts per request
(typing is debounced and answers are cached in the page). On a site with node
access grants each check is a query, so very common name fragments cost more
there.

### Compatibility

- Databases: everything goes through the entity and database APIs, with no
  engine-specific SQL. The tests were run locally on Drupal 11.4 with SQLite
  and MariaDB. The drupal.org pipeline runs them on MySQL/MariaDB, PostgreSQL
  and SQLite, and on Drupal 11.3 and 12.
- Hosting: the module writes no files and needs no environment variable,
  service or CDN, so it runs on read-only file systems and any host.
- Themes: the panel's buttons carry core's `button` classes, so the theme
  styles them as its own, and its other colors follow the theme's text color,
  with Default Admin's status colors where the theme has them. The panel's
  own colors (highlights, accents, borders) meet WCAG AA contrast in Claro and
  in Default Admin's light and dark modes, and the panel never lowers the
  contrast of the theme's buttons. Tested in Claro, Default Admin, Olivero and
  Stark. In Claro and Default
  Admin the panel sits in the form's sidebar; in themes that keep that area as
  vertical tabs, such as Olivero and Stark, it follows the fields. Default
  Admin closes that sidebar on narrower screens; starting or opening a note
  opens it again.
- Gin was not tested. It turns the same area into a sidebar as Claro does, and
  the panel opens Gin's sidebar the way it opens Default Admin's, so it is
  expected to behave like Default Admin, but that is unverified.
- Languages: every string is translatable; notes work on right-to-left text
  and on astral-plane scripts and emoji (Adlam, Osage, CJK Extension B), and
  the panel follows the page's direction. Context around a quote is counted
  in characters, never by halves of one.

### Building the plugin

The CKEditor 5 plugin's source is in `js/ckeditor5_plugins/editorialNotes`.
Imports from CKEditor are webpack externals, as in core's own plugins, so
nothing of CKEditor itself is bundled. The one built file uses the CKEditor 5
that core loads: the `CKEDITOR` global on Drupal 12, the DLL on Drupal 11.

```
npm install
npm run build
```

Or, without installing anything, with core's own build tools:

```
NODE_PATH=web/core/node_modules web/core/node_modules/.bin/webpack \
  --config web/modules/contrib/editorial_notes/webpack.config.js
```


## API

### Events

`Drupal\editorial_notes\Event\EditorialNotesEvents` lists the events. Each
fires after the change is saved, except the two delete events, which fire just
before, while the note or message can still be read:

- `THREAD_CREATE`, `THREAD_RESOLVE`, `THREAD_REOPEN`, `THREAD_MOVE`,
  `THREAD_DELETE`: a `NoteThreadEvent` with the note and the account.
- `MESSAGE_CREATE`, `MESSAGE_UPDATE`, `MESSAGE_DELETE`: a `NoteMessageEvent`
  with the message, the note, the account, the people mentioned (already
  checked to be able to see the note: all of them for a new message, the ones
  an edit added, none for a deletion), and whether this is the note's first
  message.

Subscribe to them to send notes to chat or a task tracker, or to keep an
audit trail. See `editorial_notes.api.php` for an example.

### Services

- `editorial_notes.manager` (`NoteManager`): create, reply, edit, resolve,
  move and delete notes; load notes for content.
- `editorial_notes.hosts` (`NoteHosts`): which content and fields can carry
  notes, and who may see or change a note.
- `editorial_notes.publish_gate` (`PublishGate`): whether open notes stop a
  save or a publish, and why.
- `editorial_notes.mentions` (`MentionFinder`): suggest and check mentions.

### Entity hooks

The usual entity hooks fire for `editorial_note_thread` and
`editorial_note_message`, for example
`hook_editorial_note_thread_insert()`.


## Troubleshooting

- **The Add note button does not appear.** Check that the text format uses
  CKEditor 5 and has the button in its toolbar, that you have the "Use
  editorial notes" permission, and that you are editing saved content. The
  button is hidden on forms where notes cannot be stored, such as a comment
  form.
- **The panel says "Loading notes…" and nothing happens.** Look for errors in
  the browser console and the site log. A 403 response means the session ended
  or access changed; reload the page.
- **A note shows as "changed or removed".** Its quoted text could not be
  found, usually because it was deleted or rewritten. Select new text and
  press "Attach to selected text", or resolve the note.
- **Mentioned people are not emailed.** They must be active, have the "Use
  editorial notes" permission and be able to edit the content. One person's
  notes send at most 100 emails an hour; beyond that, emails are held back
  and a warning is logged.
- **Content with open notes was published.** The gate is off by default, and
  people with "Publish with open notes" are not blocked, nor are syncing
  saves such as migrations. With **Only people who can see the notes**, people
  who cannot see a note, and cron and Drush, are not held back by it.
- **A save from code fails with "Not publishing …".** The publishing gate
  stopped it; see "The escape hatches" above.


## FAQ

**Q: Does this add markup to my content?**

A: No. Notes are stored separately and the saved HTML is unchanged.

**Q: What happens to notes when I uninstall the module?**

A: Drupal first asks for the notes to be deleted: the uninstall page links to
deleting all editorial notes, as it does for any module with content. Once
they are gone, uninstalling removes the module's tables, its settings, its
clean-up queue and the entries of its email limit, and removes the Add note
button from every toolbar. The content is untouched.

**Q: Can I add notes to fields inside Paragraphs?**

A: Not yet. Notes work on formatted text fields of the entity the form edits:
nodes, blocks, taxonomy terms, media and other content entities with integer
IDs.

**Q: Is there suggestion mode, or track changes?**

A: No. See the issue queue for plans.

**Q: Who can see a note?**

A: People with "Use editorial notes" who can edit the content and see the
field the note is on, and people with "View the notes overview" who can view
the content and the field (and, while it has a newer draft, read that
draft), in the overview. Administrators of notes see every note. Nobody
else.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
