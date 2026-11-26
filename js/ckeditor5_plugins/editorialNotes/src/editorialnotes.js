/* eslint-disable import/no-extraneous-dependencies, import/no-unresolved */
// "ckeditor5/src/*" resolves to core's CKEditor 5 DLL when webpack builds the
// plugin; there is no package to resolve it against here.
// cspell:ignore editorialnotesediting editorialnotesui

import { Plugin } from 'ckeditor5/src/core';
import EditorialNotesEditing from './editorialnotesediting';
import EditorialNotesUI from './editorialnotesui';

/**
 * Editorial notes: comment threads anchored to text with markers.
 */
export default class EditorialNotes extends Plugin {
  /**
   * @inheritdoc
   */
  static get requires() {
    return [EditorialNotesEditing, EditorialNotesUI];
  }

  /**
   * @inheritdoc
   */
  static get pluginName() {
    return 'EditorialNotes';
  }
}
