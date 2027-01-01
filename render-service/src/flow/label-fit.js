'use strict';

/**
 * Making a label fit its box (WHIT-2317).
 *
 * A label is the one print with a fixed height, and its code is the part that
 * does the work: a label without it can't be scanned. So a label that is too
 * full first gives up empty room, then text size, down to the 8.5pt floor of
 * printed text (6.5). Codes shrink too, never under what a scanner reads. Only
 * a label still too full then loses whole lines, from the last one up, never a
 * code, and is counted, so the person is told before they print.
 *
 * A label that fits as it is prints exactly as it always did.
 */

/** Smallest text on paper, in points (decision 6.5). */
const MIN_TEXT_PT = 8.5;
/** A QR square under this is a blur on a 203 dpi label printer: about three dots. */
const MIN_QR_MODULE_MM = 0.33;
/** A barcode drawn narrower than this share of its full width no longer scans. */
const MIN_BARCODE_SHARE = 0.65;

const pt = (selector, size) => `.flow-fit ${selector} { font-size: max(${MIN_TEXT_PT}pt, calc(${size}pt * var(--fit))); }`;

const LABEL_FIT_CSS = `
.flow-label-body.flow-fit { font-size: max(${MIN_TEXT_PT}pt, calc(9.5pt * var(--fit))); line-height: 1.25; }
.flow-fit > * { margin-top: 0; margin-bottom: 0.4mm; }
.flow-fit > .flow-qr, .flow-fit > .flow-barcode { margin-top: 0.6mm; }
${[
  ['.flow-heading-1', 22],
  ['.flow-heading-2', 14],
  ['.flow-heading-3', 12],
  ['.flow-heading-4, .flow-fit .flow-heading-5, .flow-fit .flow-heading-6', 10.5],
  ['.flow-table table', 9],
  ['.flow-fact-value', 11],
  ['.flow-qr-reference', 9],
]
  .map(([selector, size]) => pt(selector, size))
  .join('\n')}
.flow-fit .flow-table th, .flow-fit .flow-table td { padding: 0.3mm 1mm; line-height: 1.2; }
.flow-fit .flow-table th:first-child, .flow-fit .flow-table td:first-child { padding-inline-start: 0; }
.flow-fit .flow-facts { display: grid; grid-template-columns: fit-content(40%) minmax(0, 1fr); column-gap: 2mm; border: 0; border-radius: 0; }
.flow-fit .flow-fact { display: contents; }
.flow-fit .flow-fact-value { overflow-wrap: anywhere; }
.flow-fit .flow-qr-code { width: max(var(--qr-min, 15mm), calc(var(--qr) * var(--fit))) !important; height: auto !important; aspect-ratio: 1; }
.flow-fit .flow-barcode { gap: 0.3mm; align-items: stretch; }
.flow-fit .flow-barcode-code svg { height: max(7mm, calc(14mm * var(--fit))); max-width: 100%; }
.flow-label-body [hidden] { display: none !important; }
`;

/** Runs in the printed page once the fonts are in. Returns how many labels lost something. */
const LABEL_FIT_JS = `
function fitLabels() {
  var lost = 0;
  function codes(el) { return el.querySelector('.flow-qr-code, .flow-barcode-code') !== null; }
  /** The label's blocks: its children, or those of its parts when it is arranged (./label-layout.js). */
  function units(body) {
    return body.classList.contains('flow-label-banded')
      ? body.querySelectorAll('.flow-label-foot > *, .flow-label-band > *, .flow-label-facts > *, .flow-label-codes > *')
      : body.children;
  }
  function fits(body) {
    if (body.scrollHeight > body.clientHeight + 1 || body.scrollWidth > body.clientWidth + 1) return false;
    return Array.prototype.every.call(units(body), function (unit) { return unit.hidden || unit.scrollWidth <= unit.clientWidth + 1; });
  }
  function bars(body) {
    var whole = true;
    body.querySelectorAll('.flow-barcode-code svg').forEach(function (svg) {
      // The bars may be lower than they were, and a little narrower; they are never cut.
      svg.setAttribute('preserveAspectRatio', 'none');
      svg.style.width = svg.dataset.width + 'px';
      if (svg.getBoundingClientRect().width < svg.dataset.width * ${MIN_BARCODE_SHARE}) whole = false;
    });
    return whole;
  }
  /** What can be left out, in reading order: rows where a block has them, else the block. Never a code. */
  function lines(body) {
    var out = [];
    var banded = body.classList.contains('flow-label-banded');
    Array.prototype.forEach.call(units(body), function (unit) {
      // The band and the foot say which one it is and when: only the facts are left out.
      if (codes(unit) || (banded && !unit.closest('.flow-label-facts'))) return;
      var rows = unit.querySelectorAll('tbody tr, [data-flow-item]');
      if (rows.length > 1) Array.prototype.push.apply(out, rows); else out.push(unit);
    });
    return out;
  }
  document.querySelectorAll('.flow-label-body').forEach(function (body) {
    body.querySelectorAll('.flow-barcode-code svg').forEach(function (svg) { svg.dataset.width = svg.getBoundingClientRect().width; });
    if (fits(body)) return;
    body.classList.add('flow-fit');
    var whole = true;
    for (var fit = 100; fit >= 40; fit -= 5) {
      body.style.setProperty('--fit', String(fit / 100));
      whole = bars(body);
      if (fits(body)) { if (!whole) lost += 1; return; }
    }
    lost += 1;
    var out = lines(body);
    while (out.length > 0 && !fits(body)) out.pop().hidden = true;
  });
  return lost;
}
`;

module.exports = { LABEL_FIT_CSS, LABEL_FIT_JS, MIN_QR_MODULE_MM, MIN_TEXT_PT };
