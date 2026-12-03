/**
 * @file
 * Finds passages of text again, so notes stay attached across saves.
 *
 * While the editor is open, CKEditor 5 markers track each note's passage as
 * people type around it. Markers do not survive a save, so when the content
 * is saved every passage is described as a text quote with a little context
 * (a W3C Web Annotation TextQuoteSelector) and an offset (a
 * TextPositionSelector). When the editor opens again, the quote is looked up
 * in the text: the context tells repeated phrases apart and the offset breaks
 * any remaining tie.
 *
 * Offsets count UTF-16 code units in a plain-text projection of the model:
 * text as is, one "\n" between blocks, and U+FFFC for each inline object such
 * as an inline image or a line break. Only this file computes or reads them.
 *
 * @see https://www.w3.org/TR/annotation-model/#text-quote-selector
 */

// cspell:ignore rootelement

/**
 * How many characters (code points) before and after a quote are kept.
 */
export const CONTEXT_LENGTH = 32;

/**
 * Builds the plain-text projection of a root, with a map back to the model.
 *
 * @param {module:engine/model/model~Model} model
 *   The editor model.
 * @param {module:engine/model/rootelement~RootElement} root
 *   The root to project.
 *
 * @return {{text: string, segments: Array<{offset: number, length: number, start: module:engine/model/position~Position}>}}
 *   The text, and one segment per text node or inline object in document
 *   order, each with its offset in the text and its model position.
 */
export function buildTextIndex(model, root) {
  const segments = [];
  let text = '';
  const walker = model
    .createRangeIn(root)
    .getWalker({ ignoreElementEnd: true });
  [...walker].forEach((value) => {
    const { item } = value;
    if (value.type === 'text') {
      segments.push({
        offset: text.length,
        length: item.data.length,
        start: value.previousPosition,
      });
      text += item.data;
      return;
    }
    if (value.type !== 'elementStart') {
      return;
    }
    if (model.schema.isInline(item)) {
      segments.push({
        offset: text.length,
        length: 1,
        start: value.previousPosition,
      });
      text += '￼';
    } else if (text.length && !text.endsWith('\n')) {
      text += '\n';
    }
  });
  return { text, segments };
}

/**
 * Returns the text offset of a model position.
 *
 * @param {{text: string, segments: Array}} index
 *   The index from buildTextIndex().
 * @param {module:engine/model/position~Position} position
 *   A position in the indexed root.
 *
 * @return {number}
 *   The offset. A position between blocks counts as the end of the text
 *   before it.
 */
export function offsetAt(index, position) {
  const { segments } = index;
  let low = 0;
  let high = segments.length - 1;
  let found = -1;
  while (low <= high) {
    // eslint-disable-next-line no-bitwise
    const middle = (low + high) >> 1;
    const relation = segments[middle].start.compareWith(position);
    if (relation === 'before' || relation === 'same') {
      found = middle;
      low = middle + 1;
    } else {
      high = middle - 1;
    }
  }
  if (found === -1) {
    return 0;
  }
  const segment = segments[found];
  if (segment.start.parent === position.parent) {
    const delta = position.offset - segment.start.offset;
    if (delta >= 0 && delta <= segment.length) {
      return segment.offset + delta;
    }
  }
  return segment.offset + segment.length;
}

/**
 * Returns the model position of a text offset.
 *
 * @param {{text: string, segments: Array}} index
 *   The index from buildTextIndex().
 * @param {number} offset
 *   The text offset.
 * @param {string} bias
 *   'start' for the start of a range, 'end' for its end. They differ only
 *   between blocks, where a start moves forward into the next block and an
 *   end stays at the end of the previous one.
 *
 * @return {module:engine/model/position~Position|null}
 *   The position, or null when the root has no text at all.
 */
export function positionAt(index, offset, bias) {
  const { segments } = index;
  if (!segments.length) {
    return null;
  }
  // Segments are in offset order, so both searches are binary.
  if (bias === 'start') {
    // The first segment that ends after the offset.
    let low = 0;
    let high = segments.length - 1;
    let found = -1;
    while (low <= high) {
      // eslint-disable-next-line no-bitwise
      const middle = (low + high) >> 1;
      if (segments[middle].offset + segments[middle].length > offset) {
        found = middle;
        high = middle - 1;
      } else {
        low = middle + 1;
      }
    }
    if (found === -1) {
      const last = segments[segments.length - 1];
      return last.start.getShiftedBy(last.length);
    }
    const segment = segments[found];
    return offset >= segment.offset
      ? segment.start.getShiftedBy(offset - segment.offset)
      : segment.start;
  }
  // The last segment that starts before the offset.
  let low = 0;
  let high = segments.length - 1;
  let found = -1;
  while (low <= high) {
    // eslint-disable-next-line no-bitwise
    const middle = (low + high) >> 1;
    if (segments[middle].offset < offset) {
      found = middle;
      low = middle + 1;
    } else {
      high = middle - 1;
    }
  }
  if (found === -1) {
    return segments[0].start;
  }
  const segment = segments[found];
  return segment.start.getShiftedBy(
    Math.min(offset - segment.offset, segment.length),
  );
}

/**
 * Returns the model range for a pair of text offsets.
 *
 * @param {module:engine/model/model~Model} model
 *   The editor model.
 * @param {{text: string, segments: Array}} index
 *   The index from buildTextIndex().
 * @param {number} start
 *   The start offset.
 * @param {number} end
 *   The end offset.
 *
 * @return {module:engine/model/range~Range|null}
 *   The range, or null when it would be empty.
 */
export function rangeFor(model, index, start, end) {
  const startPosition = positionAt(index, start, 'start');
  const endPosition = positionAt(index, end, 'end');
  if (!startPosition || !endPosition || !startPosition.isBefore(endPosition)) {
    return null;
  }
  return model.createRange(startPosition, endPosition);
}

/**
 * Narrows a pair of offsets so the passage neither starts nor ends in space.
 *
 * Browsers often include the space after a double-clicked word, and a
 * triple-click takes the paragraph break; neither belongs to the quote.
 *
 * @param {string} text
 *   The projected text.
 * @param {number} start
 *   The start offset.
 * @param {number} end
 *   The end offset.
 *
 * @return {{start: number, end: number}}
 *   The narrowed offsets; start equals end when only space was selected.
 */
export function trimOffsets(text, start, end) {
  let s = start;
  let e = end;
  while (s < e && /\s/.test(text[s])) {
    s += 1;
  }
  while (e > s && /\s/.test(text[e - 1])) {
    e -= 1;
  }
  return { start: s, end: e };
}

/**
 * Whether a UTF-16 code unit is the first half of a surrogate pair.
 *
 * @param {string} text
 *   The text.
 * @param {number} index
 *   The index of the unit.
 *
 * @return {boolean}
 *   TRUE for a high surrogate.
 */
function isHighSurrogate(text, index) {
  const code = text.charCodeAt(index);
  return code >= 0xd800 && code <= 0xdbff;
}

/**
 * Whether a UTF-16 code unit is the second half of a surrogate pair.
 *
 * @param {string} text
 *   The text.
 * @param {number} index
 *   The index of the unit.
 *
 * @return {boolean}
 *   TRUE for a low surrogate.
 */
function isLowSurrogate(text, index) {
  const code = text.charCodeAt(index);
  return code >= 0xdc00 && code <= 0xdfff;
}

/**
 * Whether an offset falls between the two halves of a surrogate pair.
 *
 * @param {string} text
 *   The text.
 * @param {number} offset
 *   The offset, in UTF-16 code units.
 *
 * @return {boolean}
 *   TRUE when cutting there would split a character.
 */
export function splitsCharacter(text, offset) {
  return (
    offset > 0 &&
    offset < text.length &&
    isHighSurrogate(text, offset - 1) &&
    isLowSurrogate(text, offset)
  );
}

/**
 * Moves an offset back a number of characters, never into a character.
 *
 * Characters are code points: an emoji, or a letter of an astral-plane
 * script such as Adlam, Osage or CJK Extension B, is two UTF-16 units and
 * counts as one.
 *
 * @param {string} text
 *   The text.
 * @param {number} offset
 *   Where to start, in UTF-16 code units.
 * @param {number} count
 *   How many characters to go back.
 *
 * @return {number}
 *   The new offset.
 */
export function backByCharacters(text, offset, count) {
  let at = offset;
  for (let i = 0; i < count && at > 0; i += 1) {
    at -= splitsCharacter(text, at - 1) ? 2 : 1;
  }
  return Math.max(0, at);
}

/**
 * Moves an offset forward a number of characters, never into a character.
 *
 * @param {string} text
 *   The text.
 * @param {number} offset
 *   Where to start, in UTF-16 code units.
 * @param {number} count
 *   How many characters to go forward.
 *
 * @return {number}
 *   The new offset.
 */
export function forwardByCharacters(text, offset, count) {
  let at = offset;
  for (let i = 0; i < count && at < text.length; i += 1) {
    at += splitsCharacter(text, at + 1) ? 2 : 1;
  }
  return Math.min(text.length, at);
}

/**
 * Describes the passage between two offsets as an anchor.
 *
 * The quote and its context never start or end inside a character: offsets
 * that would split a surrogate pair are widened to take the whole character,
 * and the context is counted in characters, the unit the server measures it
 * in. Half a pair would be unreadable text that a server can reject.
 *
 * @param {string} text
 *   The projected text.
 * @param {number} start
 *   The start offset.
 * @param {number} end
 *   The end offset.
 *
 * @return {{exact: string, prefix: string, suffix: string, start: number, end: number}}
 *   The anchor the server stores.
 */
export function anchorFor(text, start, end) {
  const from = splitsCharacter(text, start) ? start - 1 : start;
  const to = splitsCharacter(text, end) ? end + 1 : end;
  return {
    exact: text.slice(from, to),
    prefix: text.slice(backByCharacters(text, from, CONTEXT_LENGTH), from),
    suffix: text.slice(to, forwardByCharacters(text, to, CONTEXT_LENGTH)),
    start: from,
    end: to,
  };
}

/**
 * Returns the anchor of a model range, narrowed to its non-space text.
 *
 * @param {{text: string, segments: Array}} index
 *   The index from buildTextIndex().
 * @param {module:engine/model/range~Range} range
 *   The range.
 *
 * @return {{exact: string, prefix: string, suffix: string, start: number, end: number}|null}
 *   The anchor, or null when the range holds no text.
 */
export function anchorForRange(index, range) {
  const { start, end } = trimOffsets(
    index.text,
    offsetAt(index, range.start),
    offsetAt(index, range.end),
  );
  return end > start ? anchorFor(index.text, start, end) : null;
}

/**
 * Counts how many characters two strings share at their start.
 *
 * @param {string} a
 *   One string.
 * @param {string} b
 *   The other.
 *
 * @return {number}
 *   The length of the common start.
 */
export function commonPrefixLength(a, b) {
  const max = Math.min(a.length, b.length);
  let i = 0;
  while (i < max && a[i] === b[i]) {
    i += 1;
  }
  return i;
}

/**
 * Counts how many characters two strings share at their end.
 *
 * @param {string} a
 *   One string.
 * @param {string} b
 *   The other.
 *
 * @return {number}
 *   The length of the common end.
 */
export function commonSuffixLength(a, b) {
  const max = Math.min(a.length, b.length);
  let i = 0;
  while (i < max && a[a.length - 1 - i] === b[b.length - 1 - i]) {
    i += 1;
  }
  return i;
}

/**
 * Finds an anchor's passage in the current text.
 *
 * Every occurrence of the quote is a candidate. Each scores one point per
 * character of matching context on either side, less its distance from the
 * stored offset as a fraction of the text length, so context always
 * outweighs position and position only breaks ties; of two equal
 * candidates the first wins.
 *
 * No candidate can score more than one whose whole context still surrounds
 * it, so those are looked for first, with the browser's own search: the
 * usual case, a passage whose surroundings did not change, costs one search
 * however often the quote occurs. Otherwise every occurrence is scored, with
 * no copying, so the work stays linear in the length of the text.
 *
 * @param {string} text
 *   The projected text.
 * @param {{exact: string, prefix: string, suffix: string, start: number}} anchor
 *   The stored anchor.
 *
 * @return {{start: number, end: number}|null}
 *   The best match, or null when the quote no longer appears.
 */
export function findAnchor(text, anchor) {
  if (!anchor || typeof anchor.exact !== 'string' || anchor.exact === '') {
    return null;
  }
  const { exact } = anchor;
  const prefix = typeof anchor.prefix === 'string' ? anchor.prefix : '';
  const suffix = typeof anchor.suffix === 'string' ? anchor.suffix : '';
  const stored = Number.isInteger(anchor.start) ? anchor.start : 0;

  // Candidates with the whole context: the nearest to the stored offset.
  const whole = prefix + exact + suffix;
  let best = -1;
  let at = text.indexOf(whole);
  while (at !== -1) {
    const start = at + prefix.length;
    if (best === -1 || Math.abs(start - stored) < Math.abs(best - stored)) {
      best = start;
    }
    if (start >= stored) {
      // Later ones are only further away.
      break;
    }
    at = text.indexOf(whole, at + 1);
  }
  if (best !== -1) {
    return { start: best, end: best + exact.length };
  }

  let bestScore = -Infinity;
  at = text.indexOf(exact);
  while (at !== -1) {
    let before = 0;
    while (
      before < prefix.length &&
      before < at &&
      text[at - 1 - before] === prefix[prefix.length - 1 - before]
    ) {
      before += 1;
    }
    const end = at + exact.length;
    let after = 0;
    while (
      after < suffix.length &&
      end + after < text.length &&
      text[end + after] === suffix[after]
    ) {
      after += 1;
    }
    const score = before + after - Math.abs(at - stored) / (text.length + 1);
    if (score > bestScore) {
      best = at;
      bestScore = score;
    }
    at = text.indexOf(exact, at + 1);
  }
  return best === -1 ? null : { start: best, end: best + exact.length };
}
