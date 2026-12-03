/**
 * @file
 * The notes panel on content edit forms.
 *
 * One controller per form. CKEditor 5 instances with the Add note button
 * register with it (see js/ckeditor5_plugins/editorialNotes); the controller
 * loads the notes, hands each editor the notes on its field, renders the
 * panel and sends changes to the notes endpoints.
 *
 * Everything people wrote is put on the page with textContent, never as
 * markup.
 */
((Drupal, once) => {
  const { el, button, formatDate, shorten, renderBody, scrollWithin } =
    Drupal.editorialNotes.utils;
  const { shortcut, notesError, uniqueId, plain } = Drupal.editorialNotes.utils;
  const { Composer } = Drupal.editorialNotes;

  /**
   * Controllers keyed by panel element.
   *
   * @type {WeakMap<HTMLElement, NotesController>}
   */
  const controllers = new WeakMap();

  /**
   * The notes panel of one form.
   */
  class NotesController {
    /**
     * @param {HTMLElement} panel
     *   The panel element.
     */
    constructor(panel) {
      this.panel = panel;
      this.form = panel.closest('form');
      try {
        this.config = JSON.parse(panel.dataset.editorialNotesConfig || '{}');
      } catch (error) {
        this.config = {};
      }
      this.config.urls = this.config.urls || {};
      this.config.fields = this.config.fields || {};
      this.config.reactions = this.config.reactions || [];
      this.editors = new Set();
      this.threads = new Map();
      this.filter = 'open';
      this.counts = { open: 0, resolved: 0 };
      this.activeId = null;
      this.lastEditor = null;
      this.loaded = false;
      this.failed = false;
      this.resolvedLoaded = false;
      this.resolvedNext = null;
      this.newComposer = null;
      // Open text boxes, keyed 'new', 'reply:<note UUID>' or
      // 'edit:<message ID>'. Re-rendering the list puts them back.
      this.drafts = new Map();
      this.token = null;
      this.suggestionCache = new Map();
      this.lastLoad = 0;

      // A value the browser restored from an earlier visit must not be sent.
      const report = this.form.querySelector('[data-editorial-notes-anchors]');
      if (report) {
        report.value = '';
      }
      this.placeInSidebar();
      this.build();
      this.form.addEventListener('submit', () => this.fillAnchors(), true);
      panel.addEventListener('keydown', (event) => this.onPanelKeydown(event));
      // A link to another note on the same form changes only the fragment,
      // which reloads nothing.
      window.addEventListener('hashchange', () => this.openFromLocation());
      document.addEventListener('visibilitychange', () => {
        if (
          document.visibilityState === 'visible' &&
          Date.now() - this.lastLoad > 60000
        ) {
          this.refresh(false);
        }
      });
      if (this.config.saved) {
        this.load();
      }
    }

    /**
     * Moves the panel to the end of a two-column form's sidebar.
     *
     * Claro renders the form sidebar as a stretched grid column, so a panel
     * placed directly in it can stay in view while the page scrolls.
     */
    placeInSidebar() {
      const wrapper =
        this.panel.closest('.editorial-notes-region') || this.panel;
      const sidebar = wrapper.closest('.layout-region--secondary');
      if (sidebar && wrapper.parentElement !== sidebar) {
        sidebar.append(wrapper);
      }
      if (sidebar) {
        wrapper.classList.add('editorial-notes-region--sticky');
      }
    }

    /**
     * Opens the form sidebar the panel is in, when the theme has closed it.
     *
     * Core's Default Admin theme and Gin keep the form sidebar off-canvas on
     * narrower screens, and either can be closed by the person. A note being
     * started or opened must never go into a panel nobody can see, so the
     * theme's own sidebar is opened, as its toggle would.
     */
    revealPanel() {
      const hidden =
        !this.panel.getClientRects().length ||
        getComputedStyle(this.panel).visibility === 'hidden';
      if (!hidden) {
        return;
      }
      const sidebar = Drupal.adminSidebar || Drupal.ginSidebar;
      if (sidebar && typeof sidebar.showSidebar === 'function') {
        sidebar.showSidebar();
      }
    }

    /**
     * Builds the panel's parts.
     */
    build() {
      const body = this.panel.querySelector('[data-editorial-notes-body]');
      this.status = body.querySelector('.editorial-notes__status');
      this.countOpen = el('span', { class: 'editorial-notes__filter-count' }, [
        '0',
      ]);
      this.countResolved = el(
        'span',
        { class: 'editorial-notes__filter-count' },
        ['0'],
      );
      this.filterOpen = button(
        '',
        {
          class: 'editorial-notes__filter',
          'aria-pressed': 'true',
        },
        [Drupal.t('Open'), ' ', this.countOpen],
      );
      this.filterResolved = button(
        '',
        {
          class: 'editorial-notes__filter',
          'aria-pressed': 'false',
        },
        [Drupal.t('Resolved'), ' ', this.countResolved],
      );
      this.refreshButton = button(Drupal.t('Refresh'), {
        class: 'editorial-notes__refresh editorial-notes__button--link',
      });
      this.error = el('p', {
        class: 'editorial-notes__error editorial-notes__error--panel',
        role: 'alert',
        hidden: true,
      });
      this.hint = el('p', { class: 'editorial-notes__hint' }, [
        Drupal.t(
          'Select text in the editor, then choose Add note or press @shortcut.',
          { '@shortcut': shortcut },
        ),
      ]);
      this.composerSlot = el('div', { class: 'editorial-notes__new' });
      this.list = el('ol', {
        class: 'editorial-notes__list',
        'aria-label': Drupal.t('Open notes'),
      });
      this.empty = el('p', { class: 'editorial-notes__empty', hidden: true });
      this.more = button(Drupal.t('Show more resolved notes'), {
        class:
          'button button--small editorial-notes__button editorial-notes__more',
        hidden: true,
      });
      this.scroller = el('div', { class: 'editorial-notes__scroller' }, [
        this.composerSlot,
        this.list,
        this.empty,
        this.more,
      ]);

      if (!this.config.saved) {
        return;
      }
      body.replaceChildren(
        el(
          'div',
          {
            class: 'editorial-notes__filters',
            role: 'group',
            'aria-label': Drupal.t('Show notes'),
          },
          [this.filterOpen, this.filterResolved, this.refreshButton],
        ),
        this.status,
        this.error,
        this.hint,
        this.scroller,
      );
      this.filterOpen.addEventListener('click', () => this.setFilter('open'));
      this.filterResolved.addEventListener('click', () =>
        this.setFilter('resolved'),
      );
      this.refreshButton.addEventListener('click', () => this.refresh(true));
      this.more.addEventListener('click', () => this.loadResolved(true));
    }

    /**
     * Whether the content has been saved, so it can have notes.
     *
     * @return {boolean}
     *   TRUE for saved content.
     */
    isSaved() {
      return !!this.config.saved;
    }

    /**
     * Whether a note can be started now.
     *
     * @return {boolean}
     *   TRUE once the notes have loaded.
     */
    canCreate() {
      return this.isSaved() && this.loaded && !!this.config.urls.create;
    }

    /**
     * Registers an editor.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     */
    addEditor(editor) {
      this.editors.add(editor);
      const { focusTracker } = editor.editor.ui;
      editor.listenTo(
        focusTracker,
        'change:isFocused',
        (evt, name, focused) => {
          if (focused) {
            this.lastEditor = editor;
          }
        },
      );
      if (this.loaded) {
        this.distribute([editor]);
        this.render();
      }
    }

    /**
     * Forgets an editor that is being destroyed.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     */
    detach(editor) {
      // An editor is replaced when its field changes text format. Its notes
      // keep the places it tracked, this visit's edits included, so the
      // editor that replaces it finds them as the text is now.
      try {
        const report = editor.collectAnchors();
        Object.keys(report).forEach((uuid) => {
          const thread = this.threads.get(uuid);
          if (thread && report[uuid].anchor) {
            thread.anchor = report[uuid].anchor;
          }
        });
      } catch (error) {
        // An editor torn down half-built has nothing to report.
      }
      this.editors.delete(editor);
      if (this.lastEditor === editor) {
        this.lastEditor = null;
      }
    }

    /**
     * Returns the editor for a field item.
     *
     * @param {string} field
     *   The field name.
     * @param {number} delta
     *   The delta.
     *
     * @return {object|null}
     *   The EditorialNotesEditing plugin, or null.
     */
    editorFor(field, delta) {
      return (
        [...this.editors].find((e) => e.field === field && e.delta === delta) ||
        null
      );
    }

    /**
     * Returns the editor that holds a note.
     *
     * @param {string} uuid
     *   The note's UUID.
     *
     * @return {object|null}
     *   The EditorialNotesEditing plugin, or null.
     */
    editorOf(uuid) {
      return [...this.editors].find((e) => e.hasThread(uuid)) || null;
    }

    /**
     * Sends a request to a notes endpoint.
     *
     * @param {string} method
     *   The HTTP method.
     * @param {string} url
     *   The URL.
     * @param {object|null} body
     *   The JSON body.
     *
     * @return {Promise<object>}
     *   The decoded response.
     */
    async request(method, url, body = null) {
      const headers = { Accept: 'application/json' };
      if (method !== 'GET') {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = await this.getToken();
      }
      let response;
      try {
        response = await fetch(url, {
          method,
          headers,
          credentials: 'same-origin',
          body: body === null ? undefined : JSON.stringify(body),
        });
      } catch (error) {
        throw notesError(
          Drupal.t(
            'The notes could not be reached. Check your connection and try again.',
          ),
          0,
        );
      }
      let data = null;
      try {
        data = await response.json();
      } catch (error) {
        data = null;
      }
      if (!response.ok) {
        if (
          data &&
          typeof data.message === 'string' &&
          response.status === 422
        ) {
          throw notesError(data.message, response.status);
        }
        if (response.status === 403) {
          throw notesError(
            Drupal.t(
              'You cannot do that, or your session has ended. Reload the page and try again.',
            ),
            403,
          );
        }
        if (response.status === 404) {
          throw notesError(
            Drupal.t(
              'That note no longer exists. Someone may have deleted it.',
            ),
            404,
          );
        }
        throw notesError(
          Drupal.t(
            'Something went wrong and the change was not saved. Try again.',
          ),
          response.status,
        );
      }
      return data || {};
    }

    /**
     * Returns the CSRF token for writes.
     *
     * @return {Promise<string>}
     *   The token.
     */
    async getToken() {
      if (!this.token) {
        const response = await fetch(this.config.urls.token, {
          credentials: 'same-origin',
        });
        this.token = await response.text();
      }
      return this.token;
    }

    /**
     * Builds an endpoint URL from a template.
     *
     * @param {string} name
     *   The template name.
     * @param {number} id
     *   The note or message ID.
     *
     * @return {string}
     *   The URL.
     */
    url(name, id) {
      return this.config.urls[name]
        .replace('{thread}', String(id))
        .replace('{message}', String(id));
    }

    /**
     * Loads the open notes.
     */
    async load() {
      this.list.setAttribute('aria-busy', 'true');
      try {
        const data = await this.request('GET', this.config.urls.threads);
        this.applyLoad(data);
        this.loaded = true;
        this.failed = false;
        this.status.hidden = true;
      } catch (error) {
        this.failed = true;
        this.status.textContent = error.message;
        this.status.hidden = false;
      } finally {
        this.list.removeAttribute('aria-busy');
      }
      this.lastLoad = Date.now();
      this.editors.forEach((editor) => editor.refreshCommands());
      this.render();
      this.openFromLocation();
    }

    /**
     * Takes in a list of open notes from the server.
     *
     * @param {{threads: Array, counts: object}} data
     *   The response.
     */
    applyLoad(data) {
      const seen = new Set();
      (data.threads || []).forEach((thread) => {
        seen.add(thread.uuid);
        this.threads.set(thread.uuid, thread);
      });
      // Open notes the server no longer lists were resolved or deleted
      // elsewhere.
      [...this.threads.values()].forEach((thread) => {
        if (!thread.resolved && !seen.has(thread.uuid)) {
          this.threads.delete(thread.uuid);
          const editor = this.editorOf(thread.uuid);
          if (editor) {
            editor.removeThread(thread.uuid);
          }
        }
      });
      this.counts = data.counts || this.counts;
      this.distribute([...this.editors]);
    }

    /**
     * Gives editors the open notes on their field items.
     *
     * A note whose passage is not in its own item is looked for in the
     * other items of its field, since multiple-value items can be reordered.
     * A note keeps to one editor: one already placed in another item stays
     * there, and a note no editor could place is looked for again as each
     * editor of its field arrives, since editors become ready one by one.
     *
     * @param {object[]} editors
     *   The editors to fill.
     */
    distribute(editors) {
      const open = [...this.threads.values()].filter((t) => !t.resolved);
      editors.forEach((editor) => {
        const mine = open.filter(
          (t) =>
            t.field === editor.field &&
            t.delta === editor.delta &&
            ![...this.editors].some(
              (other) =>
                other !== editor &&
                other.hasThread(t.uuid) &&
                other.hasMarker(t.uuid),
            ),
        );
        // Notes of this field that the editor holding them could not place.
        open.forEach((thread) => {
          if (thread.field !== editor.field || editor.hasThread(thread.uuid)) {
            return;
          }
          const holder = this.editorOf(thread.uuid);
          if (
            holder &&
            holder !== editor &&
            !holder.hasMarker(thread.uuid) &&
            editor.tryAnchor(thread)
          ) {
            holder.removeThread(thread.uuid);
          }
        });
        const missing = editor.anchorThreads(mine);
        missing.forEach((uuid) => {
          const thread = this.threads.get(uuid);
          const sibling = [...this.editors].find(
            (other) =>
              other !== editor &&
              other.field === thread.field &&
              !other.hasThread(uuid) &&
              other.tryAnchor(thread),
          );
          if (sibling) {
            editor.removeThread(uuid);
          }
        });
      });
    }

    /**
     * Shows the open or the resolved notes.
     *
     * @param {string} filter
     *   'open' or 'resolved'.
     */
    setFilter(filter) {
      if (this.filter === filter) {
        return;
      }
      this.filter = filter;
      this.filterOpen.setAttribute('aria-pressed', String(filter === 'open'));
      this.filterResolved.setAttribute(
        'aria-pressed',
        String(filter === 'resolved'),
      );
      this.list.setAttribute(
        'aria-label',
        filter === 'open' ? Drupal.t('Open notes') : Drupal.t('Resolved notes'),
      );
      if (filter === 'resolved' && !this.resolvedLoaded) {
        this.loadResolved(false);
      } else {
        this.render();
      }
    }

    /**
     * Loads a page of resolved notes.
     *
     * @param {boolean} more
     *   TRUE to add the next page, FALSE to start again.
     */
    async loadResolved(more) {
      const offset = more && this.resolvedNext !== null ? this.resolvedNext : 0;
      this.list.setAttribute('aria-busy', 'true');
      try {
        const separator = this.config.urls.threads.includes('?') ? '&' : '?';
        const data = await this.request(
          'GET',
          `${this.config.urls.threads}${separator}status=resolved&offset=${offset}`,
        );
        if (!more) {
          [...this.threads.values()]
            .filter((t) => t.resolved)
            .forEach((t) => this.threads.delete(t.uuid));
        }
        (data.threads || []).forEach((thread) =>
          this.threads.set(thread.uuid, thread),
        );
        this.counts = data.counts || this.counts;
        this.resolvedNext = data.next;
        this.resolvedLoaded = true;
        this.showError(null);
      } catch (error) {
        this.showError(error.message);
      } finally {
        this.list.removeAttribute('aria-busy');
      }
      this.render();
    }

    /**
     * Reloads the notes, unless that would lose something being written.
     *
     * @param {boolean} manual
     *   Whether someone asked for it.
     */
    async refresh(manual) {
      if (!this.loaded) {
        return;
      }
      if ([...this.drafts.values()].some((draft) => draft.hasText())) {
        if (manual) {
          this.showError(
            Drupal.t(
              'Post or cancel what you are writing first, then refresh.',
            ),
          );
        }
        return;
      }
      try {
        const data = await this.request('GET', this.config.urls.threads);
        this.applyLoad(data);
        this.showError(null);
        if (this.filter === 'resolved') {
          await this.loadResolved(false);
          return;
        }
        if (manual) {
          Drupal.announce(Drupal.t('Notes refreshed.'));
        }
      } catch (error) {
        if (manual) {
          this.showError(error.message);
        }
      }
      this.lastLoad = Date.now();
      this.render();
    }

    /**
     * Shows or clears the panel's error message.
     *
     * @param {string|null} message
     *   The message.
     */
    showError(message) {
      this.error.textContent = message || '';
      this.error.hidden = !message;
    }

    /**
     * Returns the notes the current filter shows, in reading order.
     *
     * @return {object[]}
     *   The notes.
     */
    visibleThreads() {
      const fieldOrder = Object.keys(this.config.fields);
      const rank = (field) => {
        const i = fieldOrder.indexOf(field);
        return i === -1 ? fieldOrder.length : i;
      };
      const resolved = this.filter === 'resolved';
      const list = [...this.threads.values()].filter(
        (t) => !!t.resolved === resolved,
      );
      if (resolved) {
        return list.sort((a, b) =>
          String(b.resolvedTime).localeCompare(String(a.resolvedTime)),
        );
      }
      return list.sort(
        (a, b) =>
          rank(a.field) - rank(b.field) ||
          a.delta - b.delta ||
          Number(this.isDetached(a)) - Number(this.isDetached(b)) ||
          a.anchor.start - b.anchor.start ||
          a.id - b.id,
      );
    }

    /**
     * Whether a note's passage is missing from the editor right now.
     *
     * @param {object} thread
     *   The note.
     *
     * @return {boolean}
     *   TRUE when an editor holds the note but cannot find its passage, or
     *   when its field is not on this form.
     */
    isDetached(thread) {
      if (thread.resolved) {
        return false;
      }
      const editor = this.editorOf(thread.uuid);
      if (editor) {
        return !editor.isAnchored(thread.uuid);
      }
      return !this.editorFor(thread.field, thread.delta) && this.loaded;
    }

    /**
     * Renders the counts and the list.
     */
    render() {
      this.countOpen.textContent = String(this.counts.open || 0);
      this.countResolved.textContent = String(this.counts.resolved || 0);
      this.filterOpen.setAttribute(
        'aria-label',
        Drupal.formatPlural(
          this.counts.open || 0,
          'Open: 1 note',
          'Open: @count notes',
        ),
      );
      this.filterResolved.setAttribute(
        'aria-label',
        Drupal.formatPlural(
          this.counts.resolved || 0,
          'Resolved: 1 note',
          'Resolved: @count notes',
        ),
      );
      const focusedId =
        document.activeElement && this.list.contains(document.activeElement)
          ? document.activeElement.closest('.editorial-note')?.dataset.uuid
          : null;
      const threads = this.visibleThreads();
      this.keepTyping(() => {
        this.list.replaceChildren(...threads.map((t) => this.renderThread(t)));
      });
      this.hint.hidden = this.filter !== 'open';
      this.empty.hidden = threads.length > 0 || !this.loaded;
      this.empty.textContent =
        this.filter === 'open'
          ? Drupal.t('No open notes.')
          : Drupal.t('No resolved notes.');
      this.more.hidden = !(
        this.filter === 'resolved' && this.resolvedNext !== null
      );
      if (focusedId) {
        const item = this.itemFor(focusedId);
        if (item) {
          item.focus({ preventScroll: true });
        }
      }
    }

    /**
     * Returns a note's list item.
     *
     * @param {string} uuid
     *   The note's UUID.
     *
     * @return {HTMLElement|null}
     *   The item.
     */
    itemFor(uuid) {
      return this.list.querySelector(`[data-uuid="${CSS.escape(uuid)}"]`);
    }

    /**
     * Renders one note.
     *
     * @param {object} thread
     *   The note.
     *
     * @return {HTMLElement}
     *   The list item.
     */
    renderThread(thread) {
      const headingId = `editorial-note-${thread.uuid}-quote`;
      const detached = this.isDetached(thread);
      const editor = this.editorOf(thread.uuid);
      const item = el('li', {
        id: `editorial-note-${thread.uuid}`,
        class: [
          'editorial-note',
          thread.resolved ? 'is-resolved' : '',
          detached ? 'is-detached' : '',
          thread.uuid === this.activeId ? 'is-active' : '',
        ]
          .join(' ')
          .trim(),
        'data-uuid': thread.uuid,
        tabindex: '-1',
        'aria-labelledby': headingId,
        'aria-current': thread.uuid === this.activeId ? 'true' : null,
      });

      const quoteText = `“${shorten(thread.anchor.exact, 140)}”`;
      let quote;
      if (!detached && editor && !thread.resolved) {
        quote = button(
          '',
          {
            id: headingId,
            class: 'editorial-note__quote',
          },
          [
            el('span', { class: 'visually-hidden' }, [
              Drupal.t('Go to the text'),
            ]),
            ' ',
            quoteText,
          ],
        );
        quote.addEventListener('click', () => {
          this.setActive(thread.uuid);
          editor.focusThread(thread.uuid);
        });
      } else {
        quote = el(
          'p',
          {
            id: headingId,
            class: 'editorial-note__quote editorial-note__quote--static',
          },
          [quoteText],
        );
      }
      const context = el('div', { class: 'editorial-note__context' }, [quote]);
      const fieldLabel = this.config.fields[thread.field];
      if (Object.keys(this.config.fields).length > 1 || !fieldLabel) {
        context.append(
          el('p', { class: 'editorial-note__field' }, [
            fieldLabel || Drupal.t('A field not on this form'),
          ]),
        );
      }
      if (detached) {
        context.append(
          el('p', { class: 'editorial-note__notice' }, [
            editor || this.editorFor(thread.field, thread.delta)
              ? Drupal.t(
                  'The text this note was on has been changed or removed.',
                )
              : Drupal.t('The field this note is on is not on this form.'),
          ]),
        );
      }
      if (thread.resolved && thread.resolvedBy) {
        context.append(
          el('p', { class: 'editorial-note__notice' }, [
            plain(
              Drupal.t('Resolved by @name, @when', {
                '@name': thread.resolvedBy.name,
                '@when': formatDate(thread.resolvedTime),
              }),
            ),
          ]),
        );
      }
      item.append(context);

      const messages = el('ol', {
        class: 'editorial-note__messages',
        'aria-label': Drupal.t('Messages'),
      });
      thread.messages.forEach((message) => {
        messages.append(this.renderMessage(thread, message));
      });
      item.append(messages);
      const actions = this.renderThreadActions(thread, detached);
      item.append(actions);
      const reply = this.drafts.get(`reply:${thread.uuid}`);
      if (reply) {
        actions.hidden = true;
        actions
          .querySelector('[data-action="reply"]')
          ?.setAttribute('aria-expanded', 'true');
        item.append(reply.element);
      }
      return item;
    }

    /**
     * Renders one message.
     *
     * @param {object} thread
     *   Its note.
     * @param {object} message
     *   The message.
     *
     * @return {HTMLElement}
     *   The list item.
     */
    renderMessage(thread, message) {
      const item = el('li', {
        class: 'editorial-note__message',
        'data-message': String(message.id),
      });
      const edit = this.drafts.get(`edit:${message.id}`);
      if (edit) {
        item.append(edit.element);
        return item;
      }
      const body = el('p', { class: 'editorial-note__body' });
      body.append(renderBody(message.body, message.mentions || []));
      item.append(
        el('p', { class: 'editorial-note__meta' }, [
          el('span', { class: 'editorial-note__author' }, [
            message.author.name,
          ]),
          ' ',
          el('time', { datetime: message.created }, [
            formatDate(message.created),
          ]),
          message.edited
            ? el('span', { class: 'editorial-note__edited' }, [
                ` ${Drupal.t('(edited)')}`,
              ])
            : null,
        ]),
        body,
      );
      const reactions = this.renderReactions(thread, message);
      if (reactions) {
        item.append(reactions);
      }
      const actions = el('div', { class: 'editorial-note__message-actions' });
      if (message.can.edit) {
        const edit = button(Drupal.t('Edit'), {
          class: 'editorial-notes__button--link',
          'aria-label': plain(
            Drupal.t('Edit message by @name', {
              '@name': message.author.name,
            }),
          ),
        });
        edit.addEventListener('click', () =>
          this.editMessage(thread, message, item),
        );
        actions.append(edit);
      }
      if (message.can.delete) {
        const remove = button(Drupal.t('Delete'), {
          class: 'editorial-notes__button--link',
          'aria-label': message.first
            ? Drupal.t('Delete this note and its replies')
            : plain(
                Drupal.t('Delete message by @name', {
                  '@name': message.author.name,
                }),
              ),
        });
        remove.addEventListener('click', () =>
          this.confirmDelete(thread, message, actions, remove),
        );
        actions.append(remove);
      }
      if (actions.childElementCount) {
        item.append(actions);
      }
      return item;
    }

    /**
     * Renders a message's reactions and the button to add one.
     *
     * @param {object} thread
     *   Its note.
     * @param {object} message
     *   The message.
     *
     * @return {HTMLElement|null}
     *   The reactions group, or null when there is nothing to show.
     */
    renderReactions(thread, message) {
      const available = this.config.reactions;
      if (
        !available.length ||
        (!message.reactions.length && !message.can.react)
      ) {
        return null;
      }
      const byKey = new Map(message.reactions.map((r) => [r.key, r]));
      const group = el('div', {
        class: 'editorial-note__reactions',
        role: 'group',
        'aria-label': Drupal.t('Reactions'),
      });
      available.forEach((reaction) => {
        const current = byKey.get(reaction.key);
        if (!current) {
          return;
        }
        const label = plain(
          current.mine
            ? Drupal.formatPlural(
                current.count,
                '@reaction: you',
                '@reaction: @count people, including you',
                { '@reaction': reaction.label },
              )
            : Drupal.formatPlural(
                current.count,
                '@reaction: 1 person',
                '@reaction: @count people',
                { '@reaction': reaction.label },
              ),
        );
        const chip = button(
          '',
          {
            class: 'editorial-note__reaction',
            'aria-pressed': current.mine ? 'true' : 'false',
            'aria-label': label,
            title: current.names.join(', '),
            disabled: !message.can.react,
          },
          [
            el('span', { 'aria-hidden': 'true' }, [reaction.emoji]),
            ' ',
            el('span', { 'aria-hidden': 'true' }, [String(current.count)]),
          ],
        );
        chip.addEventListener('click', () =>
          this.react(thread, message, reaction.key, !current.mine),
        );
        group.append(chip);
      });
      if (message.can.react) {
        const paletteId = uniqueId('palette');
        const toggle = button(
          '',
          {
            class: 'editorial-note__reaction editorial-note__reaction--add',
            'aria-expanded': 'false',
            'aria-controls': paletteId,
            'aria-label': Drupal.t('Add a reaction'),
          },
          [el('span', { 'aria-hidden': 'true' }, ['☺+'])],
        );
        const palette = el('div', {
          id: paletteId,
          class: 'editorial-note__palette',
          role: 'group',
          'aria-label': Drupal.t('Choose a reaction'),
          hidden: true,
        });
        available.forEach((reaction) => {
          const current = byKey.get(reaction.key);
          const option = button(
            '',
            {
              class: 'editorial-note__reaction',
              'aria-label': reaction.label,
              title: reaction.label,
              'aria-pressed': current && current.mine ? 'true' : 'false',
            },
            [el('span', { 'aria-hidden': 'true' }, [reaction.emoji])],
          );
          option.addEventListener('click', () =>
            this.react(
              thread,
              message,
              reaction.key,
              !(current && current.mine),
            ),
          );
          palette.append(option);
        });
        // A press anywhere outside the palette or its toggle closes it.
        const outside = (event) => {
          if (!group.contains(event.target)) {
            // eslint-disable-next-line no-use-before-define
            close();
          }
        };
        const close = () => {
          palette.hidden = true;
          toggle.setAttribute('aria-expanded', 'false');
          document.removeEventListener('pointerdown', outside, true);
        };
        toggle.addEventListener('click', () => {
          const opening = palette.hidden;
          palette.hidden = !opening;
          toggle.setAttribute('aria-expanded', String(opening));
          if (opening) {
            document.addEventListener('pointerdown', outside, true);
            palette.querySelector('button').focus();
          } else {
            document.removeEventListener('pointerdown', outside, true);
          }
        });
        palette.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close();
            toggle.focus();
          }
        });
        group.append(toggle, palette);
      }
      return group;
    }

    /**
     * Renders a note's actions: reply, resolve or reopen, attach.
     *
     * @param {object} thread
     *   The note.
     * @param {boolean} detached
     *   Whether its passage is missing.
     *
     * @return {HTMLElement}
     *   The actions.
     */
    renderThreadActions(thread, detached) {
      const actions = el('div', { class: 'editorial-note__actions' });
      if (thread.can.reply) {
        const reply = button(Drupal.t('Reply'), {
          class: 'button button--small editorial-notes__button',
          'aria-expanded': 'false',
          'data-action': 'reply',
        });
        reply.addEventListener('click', () =>
          this.openReply(thread, actions, reply),
        );
        actions.append(reply);
      }
      if (thread.can.resolve) {
        const toggle = button(
          thread.resolved ? Drupal.t('Reopen') : Drupal.t('Resolve'),
          {
            class: 'button button--small editorial-notes__button',
            'data-action': 'status',
          },
        );
        toggle.addEventListener('click', () =>
          this.setResolved(thread, !thread.resolved),
        );
        actions.append(toggle);
      }
      if (thread.can.move && !thread.resolved && detached) {
        const attach = button(Drupal.t('Attach to selected text'), {
          class: 'button button--small editorial-notes__button',
          'data-action': 'attach',
        });
        attach.addEventListener('click', () => this.attachToSelection(thread));
        actions.append(attach);
      }
      return actions;
    }

    /**
     * Registers an open text box, so re-rendering keeps it.
     *
     * @param {string} key
     *   'new', 'reply:<note UUID>' or 'edit:<message ID>'.
     * @param {Composer} composer
     *   The composer.
     */
    trackDraft(key, composer) {
      this.drafts.set(key, composer);
    }

    /**
     * Forgets a closed text box.
     *
     * @param {string} key
     *   Its key.
     */
    untrackDraft(key) {
      this.drafts.delete(key);
    }

    /**
     * Runs a DOM update without losing focus or the cursor in a text box.
     *
     * Re-rendering moves open text boxes into new list items, which takes
     * focus away from whoever is typing in one.
     *
     * @param {Function} update
     *   The update.
     */
    keepTyping(update) {
      const active = document.activeElement;
      const composer = [...this.drafts.values()].find(
        (draft) => draft.textarea === active,
      );
      const start = composer ? composer.textarea.selectionStart : 0;
      const end = composer ? composer.textarea.selectionEnd : 0;
      update();
      if (composer && document.activeElement !== composer.textarea) {
        composer.textarea.focus({ preventScroll: true });
        composer.textarea.setSelectionRange(start, end);
      }
    }

    /**
     * Starts a note on an editor's selection.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     */
    requestNewThread(editor) {
      if (!this.canCreate()) {
        return;
      }
      const anchor = editor.beginPending();
      if (!anchor) {
        Drupal.announce(Drupal.t('Select some text to add a note to.'));
        return;
      }
      this.revealPanel();
      this.setFilter('open');
      this.lastEditor = editor;
      const previous = this.newComposer;
      const text = previous ? previous.textarea.value : '';
      if (previous) {
        this.untrackDraft('new');
      }
      const quote = el('p', { class: 'editorial-notes__quote-preview' }, [
        `“${shorten(anchor.exact, 140)}”`,
      ]);
      const composer = new Composer(this, {
        label: Drupal.t('New note'),
        submitLabel: Drupal.t('Post note'),
        field: editor.field,
        text,
        mentions: previous
          ? [...previous.mentions].map(([uid, name]) => ({ uid, name }))
          : [],
        onSubmit: async (body, mentions) => {
          const data = await this.request('POST', this.config.urls.create, {
            field: editor.field,
            delta: editor.delta,
            anchor: editor.pendingAnchor() || anchor,
            body,
            mentions,
          });
          const { thread } = data;
          editor.commitPending(thread.uuid);
          this.threads.set(thread.uuid, thread);
          this.counts.open = (this.counts.open || 0) + 1;
          this.closeNewComposer();
          this.setActive(thread.uuid);
          this.render();
          Drupal.announce(Drupal.t('Note added.'));
          editor.editor.editing.view.focus();
        },
        onCancel: () => {
          editor.cancelPending();
          this.closeNewComposer();
          editor.editor.editing.view.focus();
        },
      });
      this.newComposer = composer;
      this.trackDraft('new', composer);
      this.composerSlot.replaceChildren(
        el('div', { class: 'editorial-notes__new-note' }, [
          quote,
          composer.element,
        ]),
      );
      this.scroller.scrollTop = 0;
      composer.focus();
    }

    /**
     * Closes the new note composer.
     */
    closeNewComposer() {
      if (this.newComposer) {
        this.untrackDraft('new');
        this.newComposer = null;
      }
      this.composerSlot.replaceChildren();
    }

    /**
     * Opens the reply box under a note.
     *
     * @param {object} thread
     *   The note.
     * @param {HTMLElement} actions
     *   The note's actions, which the box replaces while it is open.
     * @param {HTMLElement} trigger
     *   The Reply button.
     */
    openReply(thread, actions, trigger) {
      const key = `reply:${thread.uuid}`;
      const composer = new Composer(this, {
        label: Drupal.t('Reply'),
        submitLabel: Drupal.t('Post reply'),
        field: thread.field,
        onSubmit: async (body, mentions) => {
          const data = await this.request(
            'POST',
            this.url('reply', thread.id),
            { body, mentions },
          );
          this.untrackDraft(key);
          const reopened = thread.resolved && !data.thread.resolved;
          if (reopened) {
            this.counts.open += 1;
            this.counts.resolved = Math.max(0, this.counts.resolved - 1);
          }
          this.replaceThread(data.thread);
          if (reopened) {
            this.render();
          }
          Drupal.announce(
            reopened
              ? Drupal.t('Reply posted. The note is open again.')
              : Drupal.t('Reply posted.'),
          );
          this.focusAction(data.thread.uuid, 'reply');
        },
        onCancel: () => {
          // Render the note afresh rather than reusing elements that a
          // re-render may have replaced since the box opened.
          this.untrackDraft(key);
          this.replaceThread(this.threads.get(thread.uuid) || thread);
          this.focusAction(thread.uuid, 'reply');
        },
      });
      this.trackDraft(key, composer);
      trigger.setAttribute('aria-expanded', 'true');
      actions.hidden = true;
      actions.after(composer.element);
      composer.focus();
    }

    /**
     * Turns a message into an edit box.
     *
     * @param {object} thread
     *   Its note.
     * @param {object} message
     *   The message.
     * @param {HTMLElement} item
     *   The message's list item.
     */
    editMessage(thread, message, item) {
      const key = `edit:${message.id}`;
      const composer = new Composer(this, {
        label: Drupal.t('Edit message'),
        submitLabel: Drupal.t('Save'),
        field: thread.field,
        text: message.body,
        mentions: message.mentions,
        onSubmit: async (body, mentions) => {
          const data = await this.request(
            'PATCH',
            this.url('message', message.id),
            { body, mentions },
          );
          this.untrackDraft(key);
          this.replaceThread(data.thread);
          Drupal.announce(Drupal.t('Message saved.'));
          this.focusThread(data.thread.uuid);
        },
        onCancel: () => {
          this.untrackDraft(key);
          this.replaceThread(this.threads.get(thread.uuid) || thread);
          this.focusThread(thread.uuid);
        },
      });
      this.trackDraft(key, composer);
      item.replaceChildren(composer.element);
      composer.focus();
    }

    /**
     * Asks to confirm deleting a message or a note, in place.
     *
     * @param {object} thread
     *   The note.
     * @param {object} message
     *   The message; the first message stands for the note.
     * @param {HTMLElement} actions
     *   The message's actions.
     * @param {HTMLElement} trigger
     *   The Delete button.
     */
    confirmDelete(thread, message, actions, trigger) {
      const question = message.first
        ? Drupal.t('Delete this note and its replies?')
        : Drupal.t('Delete this message?');
      const yes = button(Drupal.t('Delete'), {
        class:
          'button button--small button--danger editorial-notes__button editorial-notes__button--danger',
      });
      const no = button(Drupal.t('Cancel'), {
        class: 'button button--small editorial-notes__button',
      });
      const box = el(
        'div',
        {
          class: 'editorial-note__confirm',
          role: 'group',
          'aria-label': question,
        },
        [el('p', {}, [question]), yes, no],
      );
      actions.hidden = true;
      actions.after(box);
      yes.focus();
      no.addEventListener('click', () => {
        box.remove();
        actions.hidden = false;
        trigger.focus();
      });
      yes.addEventListener('click', async () => {
        yes.disabled = true;
        try {
          const data = message.first
            ? await this.request('DELETE', this.url('deleteThread', thread.id))
            : await this.request('DELETE', this.url('message', message.id));
          if (data.deleted) {
            this.removeThreadLocally(thread);
            Drupal.announce(Drupal.t('Note deleted.'));
          } else {
            this.replaceThread(data.thread);
            Drupal.announce(Drupal.t('Message deleted.'));
            this.focusThread(thread.uuid);
          }
        } catch (error) {
          yes.disabled = false;
          this.showError(error.message);
        }
      });
    }

    /**
     * Resolves or reopens a note.
     *
     * @param {object} thread
     *   The note.
     * @param {boolean} resolved
     *   The new state.
     */
    async setResolved(thread, resolved) {
      const next = this.neighbor(thread.uuid);
      try {
        const data = await this.request('POST', this.url('status', thread.id), {
          resolved,
        });
        this.showError(null);
        const editor = this.editorOf(thread.uuid);
        if (resolved && editor) {
          editor.removeThread(thread.uuid);
        }
        this.threads.set(data.thread.uuid, data.thread);
        this.counts.open += resolved ? -1 : 1;
        this.counts.resolved += resolved ? 1 : -1;
        if (!resolved) {
          this.distribute([...this.editors]);
        }
        if (this.activeId === thread.uuid) {
          this.setActive(null);
        }
        this.render();
        Drupal.announce(
          resolved ? Drupal.t('Note resolved.') : Drupal.t('Note reopened.'),
        );
        this.focusAfterRemoval(next);
      } catch (error) {
        this.showError(error.message);
      }
    }

    /**
     * Adds or removes the current user's reaction.
     *
     * @param {object} thread
     *   The note.
     * @param {object} message
     *   The message.
     * @param {string} key
     *   The reaction.
     * @param {boolean} on
     *   Whether to add it.
     */
    async react(thread, message, key, on) {
      try {
        const data = await this.request('POST', this.url('react', message.id), {
          reaction: key,
          on,
        });
        this.showError(null);
        this.replaceThread(data.thread);
        const reaction = this.config.reactions.find((r) => r.key === key);
        Drupal.announce(
          on
            ? Drupal.t('Reaction @reaction added.', {
                '@reaction': reaction.label,
              })
            : Drupal.t('Reaction @reaction removed.', {
                '@reaction': reaction.label,
              }),
        );
        this.focusThread(thread.uuid);
      } catch (error) {
        this.showError(error.message);
      }
    }

    /**
     * Attaches a detached note to the text selected in an editor.
     *
     * @param {object} thread
     *   The note.
     */
    async attachToSelection(thread) {
      const editor = this.lastEditor || [...this.editors][0];
      const anchor = editor ? editor.beginPending() : null;
      if (!anchor) {
        this.showError(
          Drupal.t(
            'First select the text to attach the note to, in the editor.',
          ),
        );
        return;
      }
      try {
        const data = await this.request('POST', this.url('move', thread.id), {
          field: editor.field,
          delta: editor.delta,
          langcode: this.config.host.langcode,
          anchor: editor.pendingAnchor() || anchor,
        });
        this.editors.forEach((other) => {
          if (other !== editor && other.hasThread(thread.uuid)) {
            other.removeThread(thread.uuid);
          }
        });
        editor.commitPending(thread.uuid);
        this.showError(null);
        this.replaceThread(data.thread);
        this.setActive(thread.uuid);
        Drupal.announce(Drupal.t('Note attached to the selected text.'));
        this.focusThread(thread.uuid);
      } catch (error) {
        editor.cancelPending();
        this.showError(error.message);
      }
    }

    /**
     * Puts a changed note in place of the old one.
     *
     * @param {object} thread
     *   The note as the server returned it.
     */
    replaceThread(thread) {
      this.threads.set(thread.uuid, thread);
      const item = this.itemFor(thread.uuid);
      if (item) {
        this.keepTyping(() => item.replaceWith(this.renderThread(thread)));
      } else {
        this.render();
      }
    }

    /**
     * Removes a deleted note everywhere.
     *
     * @param {object} thread
     *   The note.
     */
    removeThreadLocally(thread) {
      const next = this.neighbor(thread.uuid);
      this.threads.delete(thread.uuid);
      const editor = this.editorOf(thread.uuid);
      if (editor) {
        editor.removeThread(thread.uuid);
      }
      if (thread.resolved) {
        this.counts.resolved = Math.max(0, this.counts.resolved - 1);
      } else {
        this.counts.open = Math.max(0, this.counts.open - 1);
      }
      if (this.activeId === thread.uuid) {
        this.setActive(null);
      }
      this.render();
      this.focusAfterRemoval(next);
    }

    /**
     * Returns the note shown after (or else before) a note.
     *
     * @param {string} uuid
     *   The note's UUID.
     *
     * @return {string|null}
     *   The neighbor's UUID.
     */
    neighbor(uuid) {
      const ids = this.visibleThreads().map((t) => t.uuid);
      const i = ids.indexOf(uuid);
      return ids[i + 1] || ids[i - 1] || null;
    }

    /**
     * Moves focus somewhere sensible after a note left the list.
     *
     * @param {string|null} uuid
     *   The note to focus, or null for the panel heading.
     */
    focusAfterRemoval(uuid) {
      const item = uuid ? this.itemFor(uuid) : null;
      if (item) {
        item.focus();
        return;
      }
      const heading = this.panel.querySelector('.editorial-notes__title');
      heading.setAttribute('tabindex', '-1');
      heading.focus();
    }

    /**
     * Focuses a note's list item.
     *
     * @param {string} uuid
     *   The note's UUID.
     */
    focusThread(uuid) {
      const item = this.itemFor(uuid);
      if (item) {
        item.focus();
      }
    }

    /**
     * Focuses one of a note's action buttons.
     *
     * @param {string} uuid
     *   The note's UUID.
     * @param {string} action
     *   The data-action value.
     */
    focusAction(uuid, action) {
      const item = this.itemFor(uuid);
      const target = item && item.querySelector(`[data-action="${action}"]`);
      (target || item)?.focus();
    }

    /**
     * Marks a note as the one being looked at, in the panel and the editor.
     *
     * @param {string|null} uuid
     *   The note's UUID, or null.
     */
    setActive(uuid) {
      const previous = this.activeId;
      this.activeId = uuid;
      this.editors.forEach((editor) => editor.setActive(uuid));
      if (previous && previous !== uuid) {
        const old = this.itemFor(previous);
        if (old) {
          old.classList.remove('is-active');
          old.removeAttribute('aria-current');
        }
      }
      const item = uuid ? this.itemFor(uuid) : null;
      if (item) {
        item.classList.add('is-active');
        item.setAttribute('aria-current', 'true');
        scrollWithin(this.scroller, item);
      }
    }

    /**
     * Follows the cursor in an editor.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     * @param {string|null} uuid
     *   The note the cursor is in, or null.
     * @param {string|null} previous
     *   The note the cursor was in before, or null.
     */
    selectionChanged(editor, uuid, previous) {
      this.lastEditor = editor;
      window.clearTimeout(this.announceTimer);
      if (uuid) {
        this.setActive(uuid);
        const thread = this.threads.get(uuid);
        if (thread && thread.messages.length) {
          // Wait until the cursor settles, so arrowing through text does not
          // read out every note it passes.
          this.announceTimer = window.setTimeout(() => {
            Drupal.announce(
              Drupal.t('Note by @name: @text. Press @shortcut to open it.', {
                '@name': thread.messages[0].author.name,
                '@text': shorten(thread.messages[0].body, 100),
                '@shortcut': shortcut,
              }),
            );
          }, 600);
        }
      } else if (previous && this.activeId === previous) {
        // The cursor left the note being looked at, however it became the
        // one being looked at.
        this.setActive(null);
      }
    }

    /**
     * Updates a note when its passage disappears from the text or returns.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     * @param {string} uuid
     *   The note's UUID.
     * @param {boolean} anchored
     *   Whether the passage is in the text now.
     */
    anchorChanged(editor, uuid, anchored) {
      const thread = this.threads.get(uuid);
      if (!thread) {
        return;
      }
      const item = this.itemFor(uuid);
      if (item) {
        this.keepTyping(() => item.replaceWith(this.renderThread(thread)));
      }
      if (!anchored) {
        Drupal.announce(
          Drupal.t(
            'The text of a note was removed. The note stays in the Notes panel.',
          ),
        );
      }
    }

    /**
     * Moves focus from noted text to its note.
     *
     * @param {string} uuid
     *   The note's UUID.
     */
    focusThreadInPanel(uuid) {
      this.revealPanel();
      this.setFilter('open');
      this.setActive(uuid);
      const item = this.itemFor(uuid);
      if (item) {
        item.focus();
      }
    }

    /**
     * Opens the note a link points at (#editorial-note-UUID).
     */
    async openFromLocation() {
      const match = /^#editorial-note-([0-9a-f-]{36})$/.exec(
        window.location.hash,
      );
      if (!match || !this.loaded) {
        return;
      }
      const uuid = match[1];
      if (!this.threads.has(uuid)) {
        await this.loadResolved(false);
        // Resolved notes come a page at a time, newest first, so an old one
        // can be several pages in. Content holds at most 1,000 notes, and a
        // page that fails to load ends the search.
        for (let page = 0; page < 25 && !this.threads.has(uuid); page++) {
          const before = this.resolvedNext;
          if (before === null) {
            break;
          }
          // eslint-disable-next-line no-await-in-loop
          await this.loadResolved(true);
          if (this.resolvedNext === before) {
            break;
          }
        }
        if (this.threads.has(uuid)) {
          this.setFilter('resolved');
        }
      }
      if (!this.threads.has(uuid)) {
        this.showError(
          Drupal.t(
            'The note in the link was not found. It may have been deleted.',
          ),
        );
        return;
      }
      if (this.threads.get(uuid).resolved) {
        this.setFilter('resolved');
      }
      this.render();
      this.revealPanel();
      this.setActive(uuid);
      const highlight = document.querySelector(
        `.ck-editor__editable [data-editorial-note="${CSS.escape(uuid)}"]`,
      );
      if (highlight) {
        highlight.scrollIntoView({ block: 'center' });
      }
      const item = this.itemFor(uuid);
      if (item) {
        item.focus({ preventScroll: !!highlight });
        scrollWithin(this.scroller, item);
      }
    }

    /**
     * Sends the editors' anchors with the form, when it is submitted.
     */
    fillAnchors() {
      const input = this.form.querySelector('[data-editorial-notes-anchors]');
      if (!input || !this.loaded) {
        return;
      }
      const report = {};
      this.editors.forEach((editor) => {
        Object.assign(report, editor.collectAnchors());
      });
      input.value = JSON.stringify(report);
    }

    /**
     * Returns people to mention, from the server or the cache.
     *
     * Only people who can see the field are suggested, so the field is part
     * of the request.
     *
     * @param {string} query
     *   What was typed after "@".
     * @param {string} field
     *   The field the note is on.
     *
     * @return {Promise<Array<{uid: number, name: string}>>}
     *   The suggestions.
     */
    async suggest(query, field) {
      const key = `${field}\n${query}`;
      if (!this.suggestionCache.has(key)) {
        const separator = this.config.urls.mentions.includes('?') ? '&' : '?';
        this.suggestionCache.set(
          key,
          this.request(
            'GET',
            `${this.config.urls.mentions}${separator}field=${encodeURIComponent(field)}&q=${encodeURIComponent(query)}`,
          ).then((data) => data.suggestions || []),
        );
      }
      try {
        return await this.suggestionCache.get(key);
      } catch (error) {
        this.suggestionCache.delete(key);
        throw error;
      }
    }

    /**
     * Sends Escape in the panel back to the editor.
     *
     * @param {KeyboardEvent} event
     *   The event.
     */
    onPanelKeydown(event) {
      if (event.key !== 'Escape' || event.defaultPrevented) {
        return;
      }
      const editor =
        (this.activeId && this.editorOf(this.activeId)) || this.lastEditor;
      if (!editor) {
        return;
      }
      event.preventDefault();
      if (!(this.activeId && editor.focusThread(this.activeId))) {
        editor.editor.editing.view.focus();
      }
    }
  }

  /**
   * Returns the controller of a panel, creating it on first use.
   *
   * @param {HTMLElement} panel
   *   The panel element.
   *
   * @return {NotesController}
   *   The controller.
   */
  function controllerFor(panel) {
    if (!controllers.has(panel)) {
      controllers.set(panel, new NotesController(panel));
    }
    return controllers.get(panel);
  }

  /**
   * The entry point the CKEditor 5 plugin uses.
   *
   * @namespace
   */
  Object.assign(Drupal.editorialNotes, {
    /**
     * Registers an editor with its form's panel.
     *
     * @param {object} editor
     *   The EditorialNotesEditing plugin.
     * @param {HTMLElement} source
     *   The editor's source textarea.
     *
     * @return {NotesController|null}
     *   The panel's controller, or null when the form has no panel.
     */
    attach(editor, source) {
      const form = source.closest('form');
      const panel = form && form.querySelector('[data-editorial-notes-panel]');
      if (!panel) {
        return null;
      }
      const controller = controllerFor(panel);
      controller.addEditor(editor);
      return controller;
    },
  });

  /**
   * Starts the notes panel on content edit forms.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.editorialNotesPanel = {
    attach(context) {
      once(
        'editorial-notes-panel',
        '[data-editorial-notes-panel]',
        context,
      ).forEach((panel) => controllerFor(panel));
    },
  };
})(Drupal, once);
