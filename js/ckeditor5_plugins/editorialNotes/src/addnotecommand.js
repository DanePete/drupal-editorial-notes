/* eslint-disable import/no-extraneous-dependencies, import/no-unresolved */
// "ckeditor5/src/*" resolves to core's CKEditor 5 DLL when webpack builds the
// plugin; there is no package to resolve it against here.

import { Command } from 'ckeditor5/src/core';

/**
 * Starts a note on the selected text.
 *
 * The command does not change the content, so it stays available in
 * read-only mode: people who may not edit a field can still comment on it.
 */
export default class AddNoteCommand extends Command {
  /**
   * @param {module:core/editor/editor~Editor} editor
   *   The editor.
   * @param {object} notes
   *   The EditorialNotesEditing plugin.
   */
  constructor(editor, notes) {
    super(editor);
    this.notes = notes;
    this.affectsData = false;
  }

  /**
   * @inheritdoc
   */
  refresh() {
    const { controller } = this.notes;
    this.isEnabled =
      !!controller && controller.canCreate() && this.notes.selectionHasText();
  }

  /**
   * @inheritdoc
   */
  execute() {
    if (this.isEnabled) {
      this.notes.controller.requestNewThread(this.notes);
    }
  }
}
