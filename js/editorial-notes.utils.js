/**
 * @file
 * Small DOM and text helpers shared by the notes panel and its composer.
 *
 * Every helper that puts text on the page uses text nodes, never markup, so
 * whatever people wrote cannot become HTML.
 */
((Drupal) => {
  /**
   * Whether shortcuts should be shown the macOS way.
   *
   * @type {boolean}
   */
  const isMac = /Mac|iPhone|iPad/.test(navigator.platform || '');

  /**
   * The note shortcut as people type it on this platform.
   *
   * @type {string}
   */
  const shortcut = isMac ? '⌘⌥M' : 'Ctrl+Alt+M';

  /**
   * Counts ids handed out, so every panel element gets its own.
   *
   * @type {number}
   */
  let idCounter = 0;

  /**
   * Returns a fresh element id.
   *
   * @param {string} prefix
   *   A prefix.
   *
   * @return {string}
   *   The id.
   */
  function uniqueId(prefix) {
    idCounter += 1;
    return `editorial-notes-${prefix}-${idCounter}`;
  }

  /**
   * Creates an element.
   *
   * @param {string} tag
   *   The tag name.
   * @param {Object<string, string|boolean|null>} attributes
   *   Attributes; "class" may be given, false and null are skipped.
   * @param {Array<Node|string|null|false>} children
   *   Child nodes; strings become text nodes.
   *
   * @return {HTMLElement}
   *   The element.
   */
  function el(tag, attributes = {}, children = []) {
    const element = document.createElement(tag);
    Object.keys(attributes).forEach((name) => {
      const value = attributes[name];
      if (value === false || value === null || value === undefined) {
        return;
      }
      element.setAttribute(name, value === true ? '' : String(value));
    });
    children.forEach((child) => {
      if (child === null || child === false || child === undefined) {
        return;
      }
      element.append(
        typeof child === 'string' ? document.createTextNode(child) : child,
      );
    });
    return element;
  }

  /**
   * Creates a button that does not submit the form it sits in.
   *
   * @param {string} label
   *   The visible label.
   * @param {Object<string, string|boolean|null>} attributes
   *   More attributes.
   * @param {Array<Node|string>} children
   *   Children instead of the label.
   *
   * @return {HTMLButtonElement}
   *   The button.
   */
  function button(label, attributes = {}, children = null) {
    return el('button', { type: 'button', ...attributes }, children || [label]);
  }

  /**
   * Formats a date the way people near it expect.
   *
   * @param {string} iso
   *   An ISO 8601 date.
   *
   * @return {string}
   *   "5 minutes ago" for recent dates, else a short date and time.
   */
  function formatDate(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
      return '';
    }
    const lang = document.documentElement.lang || undefined;
    const seconds = Math.round((date.getTime() - Date.now()) / 1000);
    if (Math.abs(seconds) < 45) {
      return Drupal.t('just now');
    }
    if (
      Math.abs(seconds) < 7 * 86400 &&
      window.Intl &&
      Intl.RelativeTimeFormat
    ) {
      const relative = new Intl.RelativeTimeFormat(lang, { numeric: 'auto' });
      if (Math.abs(seconds) < 3600) {
        return relative.format(Math.round(seconds / 60), 'minute');
      }
      if (Math.abs(seconds) < 86400) {
        return relative.format(Math.round(seconds / 3600), 'hour');
      }
      return relative.format(Math.round(seconds / 86400), 'day');
    }
    return new Intl.DateTimeFormat(lang, {
      dateStyle: 'medium',
      timeStyle: 'short',
    }).format(date);
  }

  /**
   * Splits text into the characters a reader sees.
   *
   * Cutting by UTF-16 unit would split an emoji, or a character of an
   * astral-plane script such as Adlam or Osage, into half a surrogate pair;
   * cutting by grapheme also keeps flags, skin tones and combining accents
   * whole.
   *
   * @param {string} text
   *   The text.
   *
   * @return {string[]}
   *   Its graphemes, or its code points where the browser cannot segment.
   */
  function graphemes(text) {
    if (typeof Intl !== 'undefined' && Intl.Segmenter) {
      return Array.from(
        new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(
          text,
        ),
        (part) => part.segment,
      );
    }
    return Array.from(text);
  }

  /**
   * Shortens a quote for display.
   *
   * @param {string} text
   *   The quote.
   * @param {number} max
   *   The most characters, counted as a reader would.
   *
   * @return {string}
   *   The quote with whitespace collapsed, cut at a word with an ellipsis.
   */
  function shorten(text, max) {
    const flat = String(text)
      .replace(/\s+/g, ' ')
      .replace(/\uFFFC/g, '')
      .trim();
    const parts = graphemes(flat);
    if (parts.length <= max) {
      return flat;
    }
    const cut = parts.slice(0, max).join('');
    const space = cut.lastIndexOf(' ');
    return `${(space > cut.length * 0.6 ? cut.slice(0, space) : cut).trim()}…`;
  }

  /**
   * Turns a translated string back into plain text.
   *
   * Drupal.t() HTML-escapes its "@" placeholders, which is right for markup
   * and for Drupal.announce(). Text nodes and attributes take plain text, so
   * there the escaping would show: "O&#39;Brien". This undoes exactly what
   * Drupal.checkPlain() does, and nothing else.
   *
   * @param {string} text
   *   The output of Drupal.t() or Drupal.formatPlural().
   *
   * @return {string}
   *   The same text, unescaped, for a text node or an attribute only.
   */
  function plain(text) {
    return String(text)
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/&quot;/g, '"')
      .replace(/&#39;/g, "'")
      .replace(/&amp;/g, '&');
  }

  /**
   * Renders message text, marking up the people it mentions.
   *
   * @param {string} body
   *   The message text.
   * @param {Array<{uid: number, name: string}>} mentions
   *   The people mentioned.
   *
   * @return {DocumentFragment}
   *   Text nodes and mention elements.
   */
  function renderBody(body, mentions) {
    const fragment = document.createDocumentFragment();
    const names = mentions
      .map((mention) => mention.name)
      .filter((name) => name)
      .sort((a, b) => b.length - a.length)
      .map((name) => name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    if (!names.length) {
      fragment.append(document.createTextNode(body));
      return fragment;
    }
    const pattern = new RegExp(
      `@(${names.join('|')})(?![\\p{L}\\p{N}_])`,
      'gu',
    );
    let last = 0;
    body.replace(pattern, (match, name, offset) => {
      fragment.append(document.createTextNode(body.slice(last, offset)));
      fragment.append(
        el('span', { class: 'editorial-note__mention' }, [match]),
      );
      last = offset + match.length;
      return match;
    });
    fragment.append(document.createTextNode(body.slice(last)));
    return fragment;
  }

  /**
   * Scrolls an element into view inside its scrolling panel only.
   *
   * Element.scrollIntoView() would scroll the page too, which pulls the
   * editor away from someone who is typing.
   *
   * @param {HTMLElement} container
   *   The scrolling container.
   * @param {HTMLElement} element
   *   The element to show.
   */
  function scrollWithin(container, element) {
    if (container.scrollHeight <= container.clientHeight) {
      return;
    }
    const box = container.getBoundingClientRect();
    const target = element.getBoundingClientRect();
    if (target.top < box.top) {
      container.scrollTop -= box.top - target.top + 8;
    } else if (target.bottom > box.bottom) {
      container.scrollTop += Math.min(
        target.bottom - box.bottom + 8,
        target.top - box.top - 8,
      );
    }
  }

  /**
   * Creates an error with a message for people and the HTTP status.
   *
   * @param {string} message
   *   The message to show.
   * @param {number} status
   *   The HTTP status, or 0 for a network failure.
   *
   * @return {Error}
   *   The error, with a "status" property.
   */
  function notesError(message, status) {
    const error = new Error(message);
    error.status = status;
    return error;
  }

  Drupal.editorialNotes = Drupal.editorialNotes || {};

  /**
   * The helpers, for editorial-notes.composer.js and editorial-notes.panel.js.
   *
   * @namespace
   */
  Drupal.editorialNotes.utils = {
    isMac,
    shortcut,
    uniqueId,
    el,
    button,
    formatDate,
    graphemes,
    shorten,
    plain,
    renderBody,
    scrollWithin,
    notesError,
  };
})(Drupal);
