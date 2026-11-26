/* eslint-disable import/no-extraneous-dependencies, import/no-unresolved */
// "ckeditor5/src/*" resolves to core's CKEditor 5 DLL when webpack builds the
// plugin; there is no package to resolve it against here.
// cspell:ignore editorialnotesediting

import { Plugin } from 'ckeditor5/src/core';
import { ButtonView } from 'ckeditor5/src/ui';
import noteIcon from '../theme/icons/note.svg';
import EditorialNotesEditing from './editorialnotesediting';

/**
 * The keystroke that adds a note, or goes to the note at the cursor.
 *
 * The same one Google Docs and CKEditor's own comments use; CKEditor maps
 * Ctrl to Cmd on macOS.
 */
export const NOTE_KEYSTROKE = 'Ctrl+Alt+M';

/**
 * The Add note toolbar button and keyboard shortcut.
 */
export default class EditorialNotesUI extends Plugin {
  /**
   * @inheritdoc
   */
  static get requires() {
    return [EditorialNotesEditing];
  }

  /**
   * @inheritdoc
   */
  static get pluginName() {
    return 'EditorialNotesUI';
  }

  /**
   * @inheritdoc
   */
  init() {
    const { editor } = this;
    const notes = editor.plugins.get('EditorialNotesEditing');
    const addCommand = editor.commands.get('addEditorialNote');
    const openCommand = editor.commands.get('openEditorialNote');

    editor.ui.componentFactory.add('editorialNote', (locale) => {
      const button = new ButtonView(locale);
      button.set({
        icon: noteIcon,
        tooltip: true,
        keystroke: NOTE_KEYSTROKE,
      });
      // Hidden where notes are not available at all, such as a comment form
      // or for someone without the permission; on content that has not been
      // saved yet it shows, disabled, and says why.
      button.bind('isVisible').to(notes, 'isAvailable');
      button
        .bind('label')
        .to(notes, 'isSaved', (saved) =>
          saved
            ? Drupal.t('Add note')
            : Drupal.t('Add note (available once the content is saved)'),
        );
      button.bind('isEnabled').to(addCommand, 'isEnabled');
      this.listenTo(button, 'execute', () => {
        editor.execute('addEditorialNote');
      });
      return button;
    });

    editor.keystrokes.set(NOTE_KEYSTROKE, (data, cancel) => {
      if (addCommand.isEnabled) {
        editor.execute('addEditorialNote');
        cancel();
      } else if (openCommand.isEnabled) {
        editor.execute('openEditorialNote');
        cancel();
      }
    });

    // List the shortcut in the editor's Accessibility help (Alt+0).
    editor.accessibility.addKeystrokeInfos({
      keystrokes: [
        {
          label: Drupal.t(
            'Add a note to the selected text, or go to the note at the cursor',
          ),
          keystroke: NOTE_KEYSTROKE,
        },
      ],
    });
  }
}
