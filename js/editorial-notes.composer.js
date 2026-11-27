/**
 * @file
 * The text box for writing a note, a reply or an edit, with @mentions.
 */
((Drupal) => {
  const { el, button, uniqueId, isMac } = Drupal.editorialNotes.utils;

  /**
   * A text box for a note, reply or edit, with @mention suggestions.
   *
   * The suggestions follow the ARIA combobox pattern: the text box keeps
   * focus and points at the highlighted option with aria-activedescendant.
   */
  class Composer {
    /**
     * @param {NotesController} controller
     *   The panel.
     * @param {object} options
     *   label, submitLabel, field (the field the note is on, which limits who
     *   can be mentioned), text, mentions, onSubmit(text, mentionIds) and
     *   onCancel().
     */
    constructor(controller, options) {
      this.controller = controller;
      this.options = options;
      this.mentions = new Map(
        (options.mentions || []).map((mention) => [mention.uid, mention.name]),
      );
      this.suggestions = [];
      this.highlighted = -1;
      this.query = null;
      this.noResultsFor = null;
      this.busy = false;

      const id = uniqueId('composer');
      this.listId = `${id}-suggestions`;
      this.textarea = el('textarea', {
        id,
        class: 'editorial-notes__textarea',
        rows: '3',
        maxlength: String(controller.config.maxLength || 5000),
        'aria-describedby': `${id}-help`,
        'aria-autocomplete': 'list',
        'aria-controls': this.listId,
      });
      this.textarea.value = options.text || '';
      this.list = el('ul', {
        id: this.listId,
        class: 'editorial-notes__suggestions',
        role: 'listbox',
        'aria-label': Drupal.t('People to mention'),
        hidden: true,
      });
      this.error = el('p', {
        class: 'editorial-notes__error',
        role: 'alert',
        hidden: true,
      });
      this.submitButton = button(options.submitLabel, {
        class:
          'button button--small button--primary editorial-notes__button editorial-notes__button--primary',
      });
      this.cancelButton = button(Drupal.t('Cancel'), {
        class: 'button button--small editorial-notes__button',
      });
      this.element = el('div', { class: 'editorial-notes__composer' }, [
        el('label', { for: id, class: 'editorial-notes__label' }, [
          options.label,
        ]),
        el('div', { class: 'editorial-notes__field' }, [
          this.textarea,
          this.list,
        ]),
        el('p', { id: `${id}-help`, class: 'editorial-notes__help' }, [
          Drupal.t('Type @ to mention someone. @shortcut posts.', {
            '@shortcut': isMac ? '⌘+Enter' : 'Ctrl+Enter',
          }),
        ]),
        this.error,
        el('div', { class: 'editorial-notes__buttons' }, [
          this.submitButton,
          this.cancelButton,
        ]),
      ]);

      this.textarea.addEventListener('input', () => this.onInput());
      this.textarea.addEventListener('keydown', (event) =>
        this.onKeydown(event),
      );
      this.textarea.addEventListener('blur', () => {
        // Let a click on a suggestion land first.
        window.setTimeout(() => this.closeSuggestions(), 150);
      });
      this.submitButton.addEventListener('click', () => this.submit());
      this.cancelButton.addEventListener('click', () => this.cancel());
    }

    /**
     * Moves focus into the text box, cursor at the end.
     */
    focus() {
      this.textarea.focus();
      const { length } = this.textarea.value;
      this.textarea.setSelectionRange(length, length);
    }

    /**
     * Whether something has been typed.
     *
     * @return {boolean}
     *   TRUE when the text box holds non-space text.
     */
    hasText() {
      return this.textarea.value.trim() !== '';
    }

    /**
     * Shows an error under the text box.
     *
     * @param {string|null} message
     *   The message, or null to clear it.
     */
    setError(message) {
      this.error.textContent = message || '';
      this.error.hidden = !message;
    }

    /**
     * Sends the text, keeping it if sending fails.
     */
    async submit() {
      if (this.busy) {
        return;
      }
      const text = this.textarea.value.trim();
      if (!text) {
        this.setError(Drupal.t('Write something first.'));
        this.textarea.focus();
        return;
      }
      const mentionIds = [...this.mentions.entries()]
        .filter(([, name]) => text.includes(`@${name}`))
        .map(([uid]) => uid);
      this.busy = true;
      this.submitButton.disabled = true;
      this.element.setAttribute('aria-busy', 'true');
      this.setError(null);
      try {
        await this.options.onSubmit(text, mentionIds);
      } catch (error) {
        this.setError(error.message);
        this.textarea.focus();
      } finally {
        this.busy = false;
        this.submitButton.disabled = false;
        this.element.removeAttribute('aria-busy');
      }
    }

    /**
     * Abandons the text.
     */
    cancel() {
      this.closeSuggestions();
      this.options.onCancel();
    }

    /**
     * Looks for an @mention being typed just before the cursor.
     */
    onInput() {
      const { value, selectionStart } = this.textarea;
      const before = value.slice(0, selectionStart);
      const match = /(?:^|[\s(])@([^\s@][^\n@]{0,39}|)$/u.exec(before);
      if (!match) {
        this.closeSuggestions();
        return;
      }
      const query = match[1];
      // A longer query cannot find anyone a shorter one did not.
      if (this.noResultsFor !== null && query.startsWith(this.noResultsFor)) {
        this.closeSuggestions();
        return;
      }
      this.query = query;
      window.clearTimeout(this.timer);
      this.timer = window.setTimeout(() => this.fetchSuggestions(query), 200);
    }

    /**
     * Fetches and shows the people matching a query.
     *
     * @param {string} query
     *   What was typed after "@".
     */
    async fetchSuggestions(query) {
      let suggestions;
      try {
        suggestions = await this.controller.suggest(query, this.options.field);
      } catch (error) {
        return;
      }
      if (query !== this.query) {
        return;
      }
      if (!suggestions.length) {
        this.noResultsFor = query;
        this.closeSuggestions();
        Drupal.announce(Drupal.t('Nobody to mention matches.'));
        return;
      }
      this.noResultsFor = null;
      this.suggestions = suggestions;
      this.highlighted = 0;
      this.list.replaceChildren(
        ...suggestions.map((suggestion, i) => {
          const option = el(
            'li',
            {
              id: `${this.listId}-${i}`,
              role: 'option',
              class: 'editorial-notes__suggestion',
              'aria-selected': i === 0 ? 'true' : 'false',
            },
            [suggestion.name],
          );
          option.addEventListener('mousedown', (event) => {
            event.preventDefault();
            this.choose(i);
          });
          return option;
        }),
      );
      this.list.hidden = false;
      this.textarea.setAttribute('aria-activedescendant', `${this.listId}-0`);
      Drupal.announce(
        Drupal.formatPlural(
          suggestions.length,
          '1 person found. Press Enter to mention them, or keep typing.',
          '@count people found. Use the up and down arrows to choose, and Enter to mention.',
        ),
      );
    }

    /**
     * Highlights a suggestion.
     *
     * @param {number} index
     *   The suggestion's index.
     */
    highlight(index) {
      const count = this.suggestions.length;
      this.highlighted = (index + count) % count;
      [...this.list.children].forEach((option, i) => {
        option.setAttribute(
          'aria-selected',
          i === this.highlighted ? 'true' : 'false',
        );
      });
      this.textarea.setAttribute(
        'aria-activedescendant',
        `${this.listId}-${this.highlighted}`,
      );
    }

    /**
     * Puts a suggested person into the text.
     *
     * @param {number} index
     *   The suggestion's index.
     */
    choose(index) {
      const suggestion = this.suggestions[index];
      if (!suggestion) {
        return;
      }
      const { value, selectionStart } = this.textarea;
      const before = value.slice(0, selectionStart);
      const at = before.lastIndexOf('@');
      const insert = `@${suggestion.name} `;
      this.textarea.value =
        value.slice(0, at) + insert + value.slice(selectionStart);
      const caret = at + insert.length;
      this.textarea.setSelectionRange(caret, caret);
      this.mentions.set(suggestion.uid, suggestion.name);
      this.closeSuggestions();
      this.textarea.focus();
      Drupal.announce(
        Drupal.t('@name will be mentioned.', { '@name': suggestion.name }),
      );
    }

    /**
     * Hides the suggestions.
     */
    closeSuggestions() {
      window.clearTimeout(this.timer);
      this.query = null;
      this.suggestions = [];
      this.highlighted = -1;
      this.list.hidden = true;
      this.list.replaceChildren();
      this.textarea.removeAttribute('aria-activedescendant');
    }

    /**
     * Handles keys in the text box.
     *
     * @param {KeyboardEvent} event
     *   The event.
     */
    onKeydown(event) {
      const open = !this.list.hidden && this.suggestions.length;
      if (open && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        event.preventDefault();
        this.highlight(this.highlighted + (event.key === 'ArrowDown' ? 1 : -1));
        return;
      }
      if (open && (event.key === 'Enter' || event.key === 'Tab')) {
        event.preventDefault();
        this.choose(this.highlighted);
        return;
      }
      if (event.key === 'Escape') {
        if (open) {
          // Close the suggestions only; the panel must not see this Escape.
          event.preventDefault();
          event.stopPropagation();
          this.closeSuggestions();
        } else if (!this.hasText()) {
          event.preventDefault();
          event.stopPropagation();
          this.cancel();
        }
        return;
      }
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        this.submit();
      }
    }
  }

  Drupal.editorialNotes.Composer = Composer;
})(Drupal);
