'use strict';

/**
 * Bidi isolation and HTML escaping for the flowing render mode (#1072).
 *
 * ONE implementation, loaded twice: `require`d by src/flow/html.js when the
 * body content is generated in Node, and injected verbatim into the page (see
 * html.js) so the browser-side paginator can use the identical rule when it
 * generates the front-matter lists and the running headers. Two copies of
 * this rule would be two chances to isolate a page number in one place and
 * not the other, and the failure is invisible in Latin text.
 *
 * The problem it solves:
 *
 *   A contents entry in an Arabic document is a right-to-left line ending in
 *   a page number, which is a run of Latin digits. The characters between the
 *   caption's own Latin identifier and that trailing number — spaces, dots,
 *   dashes — are bidi-NEUTRAL. The Unicode bidi algorithm resolves a neutral
 *   run between two left-to-right runs as itself left-to-right, so the
 *   identifier, the neutrals and the page number all merge into ONE
 *   left-to-right run and are printed in the reverse of the order they were
 *   written in. "Table 34 ... 78" comes out as "78 ... 34", on every line of
 *   the list, looking entirely deliberate.
 *
 *   `<bdi>` opens a bidi ISOLATE: text inside it neither absorbs its
 *   neighbours nor is absorbed by them, so each run keeps its own order and
 *   the line keeps the document's.
 */

const HTML_ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

function escapeHtml(value) {
  return String(value === null || value === undefined ? '' : value).replace(
    /[&<>"']/g,
    function (c) {
      return HTML_ESCAPES[c];
    }
  );
}

/* Strong right-to-left scripts: Hebrew/Arabic/Syriac/Thaana/NKo/Samaritan
 * (U+0590-U+08FF), Arabic Presentation Forms-A (U+FB1D-U+FDFF) and -B
 * (U+FE70-U+FEFF). */
const RTL_CLASS = '\\u0590-\\u08FF\\uFB1D-\\uFDFF\\uFE70-\\uFEFF';

/* A Latin/digit run: the punctuation that binds an identifier together, so
 * "A-7", "12.3" and "ISO/9" are isolated whole rather than in pieces, plus the
 * SPACE, so a multi-word Latin phrase inside an Arabic sentence ("Sample A-7")
 * is isolated as ONE run. Isolating its words separately would be correct bidi
 * and wrong typography: each word would keep its own order while the words
 * themselves ran right-to-left.
 *
 * Deliberately one character class rather than `TOKEN(?: +TOKEN)*`, which is
 * how this started: a quantifier inside a quantifier backtracks polynomially
 * on a long run of spaces, so a caller could hand this a caption and make it
 * the slowest thing in the render. One class matches the same runs in linear
 * time. The trailing space it now also swallows is put back outside the
 * isolate below, which the caller-facing behaviour already required. */
/* An amount can start with its currency's symbol or a minus (CU.2: "$312.00",
 * "−$35.00"). Neither is a Latin letter or digit, so without them here the
 * symbol stays outside the isolate and an Arabic page prints "312.00$". */
/* An email address or a web address is one run too (WHIT-1624): without "@"
 * here, "irb@example.edu" split into two isolates around the "@" and an Arabic
 * letterhead printed "example.edu@irb". "?", "=", "&" and "~" keep a query
 * string whole. "%" stays out on purpose: "50%" in Arabic text keeps its sign
 * on the reading side, as before. */
/* WHIT-2198. A sign that leads a number belongs to it ("+962 6", "-5", "#12"),
 * and so does an area code in brackets ("(06) 555"): only after a space, an
 * opening bracket or nothing, so the hyphen in an Arabic compound stays the text's.
 * Accented letters, µ, Ω and ° are Latin text too. An apostrophe, × and ÷ are
 * part of a run only when more of it follows, so a closing quote stays outside.
 * Every piece is one character or bounded, and no two match the same one, so
 * this is still linear.
 *
 * Asked for by the payload (`signedNumbers`, contract 6): an app that doesn't ask
 * keeps the lines it always printed. */
const PLAIN_RUN = /[$€£¥−A-Za-z0-9][A-Za-z0-9._,\-–\/+:#()$€£¥@?=&~ ]*/g;
const LATIN = 'A-Za-z0-9\\u00C0-\\u00D6\\u00D8-\\u00F6\\u00F8-\\u024F\\u1E00-\\u1EFF\\u00B5\\u03A9\\u03BC\\u2126';
const LTR_RUN = new RegExp(
  '(?:(?<![^\\s(])(?:[+\\-#\\u00B1](?=[$€£¥' + LATIN + '])|[+\\-]?(?=\\(\\+?\\d{1,5}\\)[ \\-]?\\d)\\()|[$€£¥−' + LATIN + '])' +
    '(?:[' + LATIN + "._,\\-–\\/+:#()$€£¥@?=&~\\u00B0 ]|['\\u2019](?=[" + LATIN + '])|[\\u00D7\\u00F7](?= ?[' + LATIN + ']))*',
  'g'
);

let signedNumbers = false;

/** Which rule the document being built asked for; set before its first line. */
function useSignedNumbers(on) {
  signedNumbers = on === true;
}

/* Also one class, also linear — see the note on LTR_RUN. */
function rtlRun() {
  return new RegExp('[' + RTL_CLASS + '][' + RTL_CLASS + '\\s.,()\\-]*', 'g');
}

/**
 * A run without what it swallowed at its end: whitespace, a comma, a closing
 * bracket it never opened, and an opening bracket it never closed (#1915).
 * "10:05 (بتوقيت عمّان)" matches the Latin run "10:05 (": the bracket opens the
 * Arabic note, so it belongs outside the isolate, with the space before it.
 * Both patterns allow brackets, so this holds in either direction.
 * Linear: each pass removes at least one character.
 */
function withoutTrailingNeutrals(run) {
  let end = run.length;
  let open = 0;
  for (let i = 0; i < end; i += 1) {
    if (run[i] === '(') open += 1;
    if (run[i] === ')') open -= 1;
  }
  while (end > 0) {
    const ch = run[end - 1];
    if (ch === ' ' || ch === ',') {
      end -= 1;
    } else if (ch === ')' && open < 0) {
      open += 1;
      end -= 1;
    } else if (ch === '(' && open > 0) {
      open -= 1;
      end -= 1;
    } else {
      break;
    }
  }
  return run.slice(0, end);
}

/**
 * HTML-escape `text` and wrap every run whose direction disagrees with
 * `direction` in `<bdi>`.
 *
 * @param {string} text
 * @param {'rtl'|'ltr'} direction The document's BASE direction.
 * @returns {string} HTML.
 */
function isolateForeignRuns(text, direction) {
  const source = String(text === null || text === undefined ? '' : text);
  if (source === '') {
    return '';
  }

  const pattern = direction === 'rtl' ? new RegExp((signedNumbers ? LTR_RUN : PLAIN_RUN).source, 'g') : rtlRun();

  let out = '';
  let last = 0;
  let match = pattern.exec(source);
  while (match !== null) {
    out += escapeHtml(source.slice(last, match.index));
    const run = match[0];
    let trimmed = withoutTrailingNeutrals(run);
    // The full stop that ends an Arabic sentence is the sentence's, not the
    // number's: kept inside, "2026." prints it on the number's right. A
    // name on its own keeps its own ("Example Co."), and so does one followed
    // by more text.
    if (
      direction === 'rtl' &&
      /[A-Za-z0-9)]\.$/.test(trimmed) &&
      rtlRun().test(source.slice(0, match.index)) &&
      source.slice(match.index + trimmed.length).trim() === ''
    ) {
      trimmed = trimmed.slice(0, -1);
    }
    // So is a colon after a number or name inside an Arabic sentence.
    if (direction === 'rtl' && /[A-Za-z0-9)]:$/.test(trimmed) && rtlRun().test(source.slice(0, match.index))) {
      trimmed = trimmed.slice(0, -1);
    }
    // And the full stop of a number that opens an Arabic line ("1. البند").
    if (direction === 'rtl' && /^\d+\.$/.test(trimmed) && source.slice(0, match.index).trim() === '' && rtlRun().test(source.slice(match.index + run.length))) {
      trimmed = trimmed.slice(0, -1);
    }
    out += '<bdi>' + escapeHtml(trimmed) + '</bdi>';
    // Trailing whitespace the run happened to swallow belongs OUTSIDE the
    // isolate; inside it, the gap between the isolated run and the next word
    // collapses and the spacing reads wrong in RTL. So does a comma that ends a
    // clause, and a closing bracket opened before the run: "(CliQ)" would
    // otherwise isolate "CliQ)" and print "CliQ))".
    if (trimmed.length !== run.length) {
      out += escapeHtml(run.slice(trimmed.length));
    }
    last = match.index + run.length;
    match = pattern.exec(source);
  }
  out += escapeHtml(source.slice(last));
  return out;
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { escapeHtml, isolateForeignRuns, useSignedNumbers, RTL_CLASS };
}
if (typeof window !== 'undefined') {
  useSignedNumbers(Boolean(window.__FLOW_DOC__ && window.__FLOW_DOC__.signedNumbers));
  window.__flowBidi = { escapeHtml: escapeHtml, isolateForeignRuns: isolateForeignRuns };
}
