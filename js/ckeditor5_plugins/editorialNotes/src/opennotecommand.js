/* eslint-disable import/no-extraneous-dependencies, import/no-unresolved */
// "ckeditor5/src/*" resolves to core's CKEditor 5 DLL when webpack builds the
// plugin; there is no package to resolve it against here.

import { Command } from 'ckeditor5/src/core';

/**
 * Moves from noted text to its note in the panel.
 */
export default class OpenNoteCommand extends Command {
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
    this.isEnabled = !!this.notes.controller && !!this.notes.noteAtSelection();
  }

  /**
   * @inheritdoc
   */
  execute() {
    const uuid = this.notes.noteAtSelection();
    if (uuid && this.notes.controller) {
      this.notes.controller.focusThreadInPanel(uuid);
    }
  }
}
