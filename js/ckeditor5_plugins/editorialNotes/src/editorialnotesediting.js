/* eslint-disable import/no-extraneous-dependencies, import/no-unresolved */
// "ckeditor5/src/*" resolves to core's CKEditor 5 DLL when webpack builds the
// plugin; there is no package to resolve it against here.
// cspell:ignore editorialnotesediting addnotecommand opennotecommand markercollection

import { Plugin } from 'ckeditor5/src/core';
import * as anchoring from './anchoring';
import AddNoteCommand from './addnotecommand';
import OpenNoteCommand from './opennotecommand';

/**
 * The marker group of notes. Must match NoteThreadInterface::MARKER_GROUP.
 */
export const NOTE_GROUP = 'editorialNote';

/**
 * The marker group that highlights the note being looked at.
 */
const ACTIVE_GROUP = 'editorialNoteActive';

/**
 * The marker that holds a selection while its note is being written.
 */
const PENDING_MARKER = 'editorialNotePending:new';

/**
 * Anchors notes to text with markers, and talks to the notes panel.
 *
 * Notes are model markers in the "editorialNote" group, named after the
 * note's UUID. They are managed by operations, so undo and redo put them back
 * where the text goes, and they do not affect the data: nothing about a note
 * reaches editor.getData() or the saved HTML. Only the editing view
 * highlights them.
 *
 * The panel (Drupal.editorialNotes, in editorial-notes.panel.js) owns the
 * notes themselves. This plugin tells it where the cursor is and gives it
 * anchors; the panel tells this plugin which notes to show and which one is
 * active.
 */
export default class EditorialNotesEditing extends Plugin {
  /**
   * @inheritdoc
   */
  static get pluginName() {
    return 'EditorialNotesEditing';
  }

  /**
   * The anchoring helpers, for tests and for the panel.
   *
   * @return {object}
   *   The functions of anchoring.js.
   */
  static get anchoring() {
    return anchoring;
  }

  /**
   * @inheritdoc
   */
  init() {
    const { editor } = this;

    /**
     * The field this editor edits, or null when notes are not available.
     *
     * @type {string|null}
     */
    this.field = null;

    /**
     * The field item this editor edits.
     *
     * @type {number}
     */
    this.delta = 0;

    /**
     * The panel controller, once this editor is registered with it.
     *
     * @type {object|null}
     */
    this.controller = null;

    // Observable, so the toolbar button can show or hide itself.
    this.set('isAvailable', false);
    this.set('isSaved', false);

    // UUIDs of the notes the panel gave this editor, with whether each one
    // is anchored to text right now.
    this._threads = new Map();
    this._selectionNote = null;
    this._activeNote = null;
    this._snapshot = null;

    this._defineConverters();
    editor.commands.add('addEditorialNote', new AddNoteCommand(editor, this));
    editor.commands.add('openEditorialNote', new OpenNoteCommand(editor, this));
    this._trackSelection();
    this._keepAnchorsThroughDataChanges();
    this._keepActiveHighlightInStep();
  }

  /**
   * @inheritdoc
   */
  afterInit() {
    const { editor } = this;
    const source = editor.sourceElement;
    const field = source && source.dataset.editorialNotesField;
    const notes = window.Drupal && window.Drupal.editorialNotes;
    if (!field || !notes || typeof notes.attach !== 'function') {
      return;
    }
    this.field = field;
    this.delta = parseInt(source.dataset.editorialNotesDelta || '0', 10) || 0;
    editor.on('ready', () => {
      this.controller = notes.attach(this, source);
      if (this.controller) {
        this.isAvailable = true;
        this.isSaved = this.controller.isSaved();
      }
      this.refreshCommands();
    });
  }

  /**
   * @inheritdoc
   */
  destroy() {
    if (this.controller) {
      this.controller.detach(this);
      this.controller = null;
    }
    super.destroy();
  }

  /**
   * Re-evaluates whether the note commands are enabled.
   */
  refreshCommands() {
    this.editor.commands.get('addEditorialNote').refresh();
    this.editor.commands.get('openEditorialNote').refresh();
  }

  /**
   * Highlights notes in the editing view only.
   */
  _defineConverters() {
    const { conversion } = this.editor;
    conversion.for('editingDowncast').markerToHighlight({
      model: NOTE_GROUP,
      view: ({ markerName }) => ({
        classes: ['editorial-note-highlight'],
        attributes: {
          'data-editorial-note': markerName.slice(NOTE_GROUP.length + 1),
        },
      }),
    });
    conversion.for('editingDowncast').markerToHighlight({
      model: ACTIVE_GROUP,
      view: {
        classes: ['editorial-note-highlight--active'],
        priority: 11,
      },
    });
    conversion.for('editingDowncast').markerToHighlight({
      model: 'editorialNotePending',
      view: {
        classes: [
          'editorial-note-highlight',
          'editorial-note-highlight--pending',
        ],
      },
    });
  }

  /**
   * Tells the panel which note the cursor is in, and which lost their text.
   */
  _trackSelection() {
    const { model } = this.editor;
    const update = () => {
      const id = this.noteAtSelection();
      if (id !== this._selectionNote) {
        const previous = this._selectionNote;
        this._selectionNote = id;
        if (this.controller) {
          this.controller.selectionChanged(this, id, previous);
        }
      }
    };
    this.listenTo(model.document.selection, 'change:range', update);
    this.listenTo(
      model.document,
      'change',
      () => {
        update();
        this._reportAnchorChanges();
      },
      { priority: 'low' },
    );
  }

  /**
   * Re-anchors notes after the whole content is replaced.
   *
   * Leaving source editing mode replaces the content with editor.data.set(),
   * which leaves every marker collapsed at the start. Each note's anchor is
   * taken just before and its passage looked up again just after.
   */
  _keepAnchorsThroughDataChanges() {
    const { data } = this.editor;
    this.listenTo(
      data,
      'set',
      () => {
        this._snapshot = this.collectAnchors(true);
      },
      { priority: 'high' },
    );
    this.listenTo(
      data,
      'set',
      () => {
        const snapshot = this._snapshot;
        this._snapshot = null;
        if (snapshot) {
          this._restore(snapshot);
        }
      },
      { priority: 'low' },
    );
  }

  /**
   * Keeps the active highlight on its note's passage as the text changes.
   *
   * The active highlight is a marker of its own; a post-fixer moves it with
   * the note's marker, including after undo, in the same change.
   */
  _keepActiveHighlightInStep() {
    const { model } = this.editor;
    model.document.registerPostFixer((writer) => {
      if (!this._activeNote) {
        return false;
      }
      const note = model.markers.get(`${NOTE_GROUP}:${this._activeNote}`);
      const active = model.markers.get(`${ACTIVE_GROUP}:${this._activeNote}`);
      if (!note || !active) {
        return false;
      }
      const range = this._liveRange(note);
      if (!range) {
        writer.removeMarker(active);
        return true;
      }
      if (!active.getRange().isEqual(range)) {
        writer.updateMarker(active, { range });
        return true;
      }
      return false;
    });
  }

  /**
   * Returns the note the cursor is in, the innermost when notes overlap.
   *
   * @return {string|null}
   *   The note's UUID.
   */
  noteAtSelection() {
    const { model } = this.editor;
    const position = model.document.selection.getFirstPosition();
    if (!position) {
      return null;
    }
    let best = null;
    let bestRange = null;
    [...model.markers.getMarkersGroup(NOTE_GROUP)].forEach((marker) => {
      const range = this._liveRange(marker);
      if (!range) {
        return;
      }
      const inside =
        range.containsPosition(position) ||
        range.start.isEqual(position) ||
        range.end.isEqual(position);
      if (inside && (!bestRange || bestRange.containsRange(range))) {
        best = marker.name.slice(NOTE_GROUP.length + 1);
        bestRange = range;
      }
    });
    return best;
  }

  /**
   * Whether the selection covers some text a note could be attached to.
   *
   * @return {boolean}
   *   TRUE when there is non-space text in the selection.
   */
  selectionHasText() {
    const { selection } = this.editor.model.document;
    if (selection.isCollapsed) {
      return false;
    }
    return [...selection.getRanges()].some((range) =>
      [...range.getItems()].some(
        (item) =>
          (item.is('$textProxy') && item.data.trim() !== '') ||
          (item.is('element') && this.editor.model.schema.isInline(item)),
      ),
    );
  }

  /**
   * Builds the text index of the editor's content.
   *
   * @return {{text: string, segments: Array}}
   *   The index.
   */
  _index() {
    const { model } = this.editor;
    return anchoring.buildTextIndex(model, model.document.getRoot());
  }

  /**
   * Returns a marker's range if it covers text in the document right now.
   *
   * Deleting the text a marker covers moves the marker into the model's
   * graveyard with the text, which is what lets undo bring both back. Such a
   * range is not collapsed but shows nothing, so it is not text either.
   *
   * @param {module:engine/model/markercollection~Marker|undefined} marker
   *   The marker.
   *
   * @return {module:engine/model/range~Range|null}
   *   The range, or null when the marker covers no text in the document.
   */
  _liveRange(marker) {
    if (!marker) {
      return null;
    }
    const range = marker.getRange();
    const root = this.editor.model.document.getRoot();
    return range.root === root && !range.isCollapsed ? range : null;
  }

  /**
   * Returns the selection as one range, from its first to its last position.
   *
   * @return {module:engine/model/range~Range|null}
   *   The range, or null for a collapsed selection.
   */
  _selectionRange() {
    const { model } = this.editor;
    const { selection } = model.document;
    if (selection.isCollapsed) {
      return null;
    }
    return model.createRange(
      selection.getFirstPosition(),
      selection.getLastPosition(),
    );
  }

  /**
   * Places notes on their passages.
   *
   * @param {Array<{uuid: string, anchor: object}>} threads
   *   The notes the panel assigns to this editor.
   *
   * @return {string[]}
   *   The UUIDs whose passage could not be found.
   */
  anchorThreads(threads) {
    const { model } = this.editor;
    const missing = [];
    model.enqueueChange({ isUndoable: false }, (writer) => {
      const index = this._index();
      threads.forEach((thread) => {
        const name = `${NOTE_GROUP}:${thread.uuid}`;
        if (model.markers.has(name)) {
          this._threads.set(thread.uuid, true);
          return;
        }
        const match = anchoring.findAnchor(index.text, thread.anchor);
        const range = match
          ? anchoring.rangeFor(model, index, match.start, match.end)
          : null;
        if (!range) {
          this._threads.set(thread.uuid, false);
          missing.push(thread.uuid);
          return;
        }
        writer.addMarker(name, {
          range,
          usingOperation: true,
          affectsData: false,
        });
        this._threads.set(thread.uuid, true);
      });
    });
    return missing;
  }

  /**
   * Places a note here only if its passage is in this editor's text.
   *
   * Used to look for a note in the other items of its field. Unlike
   * anchorThreads(), a miss leaves no trace, so only the editor that owns the
   * note reports it as detached.
   *
   * @param {{uuid: string, anchor: object}} thread
   *   The note.
   *
   * @return {boolean}
   *   TRUE when the passage was found and the note placed.
   */
  tryAnchor(thread) {
    const { model } = this.editor;
    const index = this._index();
    const match = anchoring.findAnchor(index.text, thread.anchor);
    const range = match
      ? anchoring.rangeFor(model, index, match.start, match.end)
      : null;
    if (!range) {
      return false;
    }
    model.enqueueChange({ isUndoable: false }, (writer) => {
      writer.addMarker(`${NOTE_GROUP}:${thread.uuid}`, {
        range,
        usingOperation: true,
        affectsData: false,
      });
    });
    this._threads.set(thread.uuid, true);
    return true;
  }

  /**
   * Whether this editor holds a note, anchored or not.
   *
   * @param {string} uuid
   *   The note's UUID.
   *
   * @return {boolean}
   *   TRUE when the panel assigned the note to this editor.
   */
  hasThread(uuid) {
    return this._threads.has(uuid);
  }

  /**
   * Whether this editor has a marker for a note.
   *
   * A note whose passage was deleted here keeps its marker, out of the
   * document, so undo can bring both back; a note this editor could not
   * find has none.
   *
   * @param {string} uuid
   *   The note's UUID.
   *
   * @return {boolean}
   *   TRUE when the note has a marker in this editor.
   */
  hasMarker(uuid) {
    return this.editor.model.markers.has(`${NOTE_GROUP}:${uuid}`);
  }

  /**
   * Whether a note's passage is in the text right now.
   *
   * @param {string} uuid
   *   The note's UUID.
   *
   * @return {boolean}
   *   TRUE when the note has a non-empty marker.
   */
  isAnchored(uuid) {
    return !!this._liveRange(
      this.editor.model.markers.get(`${NOTE_GROUP}:${uuid}`),
    );
  }

  /**
   * Stops showing a note in this editor.
   *
   * @param {string} uuid
   *   The note's UUID.
   */
  removeThread(uuid) {
    const { model } = this.editor;
    this._threads.delete(uuid);
    if (this._activeNote === uuid) {
      this._activeNote = null;
    }
    model.enqueueChange({ isUndoable: false }, (writer) => {
      [`${NOTE_GROUP}:${uuid}`, `${ACTIVE_GROUP}:${uuid}`].forEach((name) => {
        if (model.markers.has(name)) {
          writer.removeMarker(name);
        }
      });
    });
  }

  /**
   * Highlights one note as the one being looked at, or none.
   *
   * @param {string|null} uuid
   *   The note's UUID, or null.
   */
  setActive(uuid) {
    const { model } = this.editor;
    const next = uuid && this.isAnchored(uuid) ? uuid : null;
    if (next === this._activeNote) {
      return;
    }
    this._activeNote = next;
    model.enqueueChange({ isUndoable: false }, (writer) => {
      [...model.markers.getMarkersGroup(ACTIVE_GROUP)].forEach((marker) => {
        writer.removeMarker(marker);
      });
      if (next) {
        writer.addMarker(`${ACTIVE_GROUP}:${next}`, {
          range: this._liveRange(model.markers.get(`${NOTE_GROUP}:${next}`)),
          usingOperation: false,
          affectsData: false,
        });
      }
    });
  }

  /**
   * Puts the cursor at the start of a note's passage and focuses the editor.
   *
   * The cursor goes to the start rather than selecting the passage, so a
   * keystroke cannot replace the text by accident; the active highlight
   * shows the whole passage.
   *
   * @param {string} uuid
   *   The note's UUID.
   *
   * @return {boolean}
   *   FALSE when the note's passage is not in this editor's text.
   */
  focusThread(uuid) {
    const { editor } = this;
    const { model } = editor;
    if (!this.isAnchored(uuid)) {
      return false;
    }
    const range = this._liveRange(model.markers.get(`${NOTE_GROUP}:${uuid}`));
    model.change((writer) => {
      writer.setSelection(range.start);
    });
    editor.editing.view.focus();
    editor.editing.view.scrollToTheSelection();
    return true;
  }

  /**
   * Holds the selection while a note is written for it.
   *
   * @return {{exact: string, prefix: string, suffix: string, start: number, end: number}|null}
   *   The selection's anchor, or null when it holds no text.
   */
  beginPending() {
    const { model } = this.editor;
    const selection = this._selectionRange();
    if (!selection) {
      return null;
    }
    const index = this._index();
    const anchor = anchoring.anchorForRange(index, selection);
    const range = anchor
      ? anchoring.rangeFor(model, index, anchor.start, anchor.end)
      : null;
    if (!range) {
      return null;
    }
    model.enqueueChange({ isUndoable: false }, (writer) => {
      if (model.markers.has(PENDING_MARKER)) {
        writer.removeMarker(PENDING_MARKER);
      }
      writer.addMarker(PENDING_MARKER, {
        range,
        usingOperation: false,
        affectsData: false,
      });
    });
    return anchor;
  }

  /**
   * Returns the held selection's current anchor.
   *
   * @return {object|null}
   *   The anchor, or null when its text has gone.
   */
  pendingAnchor() {
    const range = this._liveRange(
      this.editor.model.markers.get(PENDING_MARKER),
    );
    return range ? anchoring.anchorForRange(this._index(), range) : null;
  }

  /**
   * Turns the held selection into a note's marker.
   *
   * @param {string} uuid
   *   The new note's UUID.
   *
   * @return {boolean}
   *   FALSE when there was no held selection.
   */
  commitPending(uuid) {
    const { model } = this.editor;
    const pending = model.markers.get(PENDING_MARKER);
    if (!pending) {
      return false;
    }
    const range = this._liveRange(pending);
    model.enqueueChange({ isUndoable: false }, (writer) => {
      writer.removeMarker(PENDING_MARKER);
      const name = `${NOTE_GROUP}:${uuid}`;
      if (model.markers.has(name)) {
        writer.removeMarker(name);
      }
      if (range) {
        writer.addMarker(name, {
          range,
          usingOperation: true,
          affectsData: false,
        });
      }
    });
    this._threads.set(uuid, !!range);
    this._reportAnchorChanges();
    return true;
  }

  /**
   * Lets go of the held selection.
   */
  cancelPending() {
    const { model } = this.editor;
    if (model.markers.has(PENDING_MARKER)) {
      model.enqueueChange({ isUndoable: false }, (writer) => {
        writer.removeMarker(PENDING_MARKER);
      });
    }
  }

  /**
   * Reports every note's anchor, as the server stores it.
   *
   * @param {boolean} includePending
   *   Whether to include the held selection under the key "pending".
   *
   * @return {Object<string, {field: string, delta: number, anchor?: object, detached?: boolean}>}
   *   Anchors keyed by note UUID.
   */
  collectAnchors(includePending = false) {
    const { model } = this.editor;
    const index = this._index();
    const report = {};
    this._threads.forEach((anchored, uuid) => {
      const range = this._liveRange(model.markers.get(`${NOTE_GROUP}:${uuid}`));
      const anchor = range ? anchoring.anchorForRange(index, range) : null;
      report[uuid] = anchor
        ? { field: this.field, delta: this.delta, anchor }
        : { field: this.field, delta: this.delta, detached: true };
    });
    const pending = this._liveRange(model.markers.get(PENDING_MARKER));
    if (includePending && pending) {
      const anchor = anchoring.anchorForRange(index, pending);
      if (anchor) {
        report.pending = { anchor };
      }
    }
    return report;
  }

  /**
   * Looks every note up again after the content was replaced.
   *
   * @param {Object<string, object>} snapshot
   *   The report collectAnchors(true) gave before the change.
   */
  _restore(snapshot) {
    const { model } = this.editor;
    // Enqueued, so it runs after the change that replaced the content even
    // when editor.data.set() was itself called inside a change block.
    model.enqueueChange({ isUndoable: false }, (writer) => {
      const index = this._index();
      Object.keys(snapshot).forEach((key) => {
        const entry = snapshot[key];
        const name =
          key === 'pending' ? PENDING_MARKER : `${NOTE_GROUP}:${key}`;
        if (!entry.anchor || !model.markers.has(name)) {
          return;
        }
        const match = anchoring.findAnchor(index.text, entry.anchor);
        const range = match
          ? anchoring.rangeFor(model, index, match.start, match.end)
          : null;
        if (range) {
          writer.updateMarker(name, { range });
        }
      });
      this._reportAnchorChanges();
    });
  }

  /**
   * Tells the panel about notes whose passage disappeared or came back.
   */
  _reportAnchorChanges() {
    this._threads.forEach((wasAnchored, uuid) => {
      const anchored = this.isAnchored(uuid);
      if (anchored !== wasAnchored) {
        this._threads.set(uuid, anchored);
        if (this.controller) {
          this.controller.anchorChanged(this, uuid, anchored);
        }
      }
    });
  }
}
