'use strict';

/**
 * The PAPER FORM look (WHIT-1708): a form response printed the way an
 * organisation's own paper form looks. Bordered grid rows for the questions,
 * tick boxes, ruled tables, an "Office use only" box, and a running header and
 * footer drawn like an official form's: names on both sides of a logo, a
 * department and a rule; marks, document control lines, a QR code, a stamp and
 * a centred page number.
 *
 * As with ./form.js, the caller (core's form printer) decided every word; this
 * file checks shapes and draws them. What matters most:
 *
 * - NOTHING HERE CHANGES AN EXISTING BLOCK: new block types, a new
 *   running-band `layout`, new CSS classes. A payload that uses none of them
 *   prints as before.
 * - EVERY CALLER STRING IS ESCAPED AND ISOLATED; images are data: URIs.
 * - EVERY ROW IS ITS OWN UNIT, so a grid breaks between rows by itself. A long
 *   answer's row also breaks between lines (`data-flow-splits`), and a table
 *   prints its column heads again on the next page (`data-flow-continued`).
 */

const { escapeHtml, isolateForeignRuns } = require('./bidi');

const PAPER_BLOCK_TYPES = ['officeBox', 'paperRow', 'paperTable', 'formNote'];
const CELL_KINDS = new Set(['head', 'label', 'answer', 'text', 'options', 'box', 'drawing', 'rich', 'stack']);
/** What a rich cell is drawn as: a grey row, a grey label, words of the form, an answer. */
const LOOKS = new Set(['head', 'label', 'text', 'answer']);
const BAND_LAYOUT = 'official';

const MAX_CELLS = 12;
const MAX_ROWS = 200;
const MAX_TEXT = 20000;
const MAX_PARAGRAPHS = 400;
const MAX_RUNS = 60;
const MAX_STACK_ROWS = 20;
const MAX_OPTIONS = 60;
const MAX_OPTION_COLUMNS = 4;
const MAX_OFFICE_ROWS = 4;
const MAX_CONTROL_LINES = 3;
const MAX_BAND_MARKS = 3;
const MAX_QR_VALUE = 512;
const MAX_STROKES = 200;
const MAX_STROKE_LENGTH = 20000;
/** Past this many characters an answer reads as prose, and may break across pages. */
const PROSE_CHARS = 200;
/** An SVG path's `d`: commands and numbers only (as in ./form.js). */
const PATH_DATA = /^[MmLlHhVvCcSsQqTtZz0-9.,\s-]+$/;

const isPlainObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const text = (v, max = MAX_TEXT) => typeof v === 'string' && v.length <= max;
const optional = (v, max) => v === undefined || text(v, max);
const width = (v) => v === undefined || (Number.isFinite(v) && v >= 1 && v <= 100);
const flag = (v) => v === undefined || typeof v === 'boolean';

/* ----------------------------------------------------------------- checks */

function validDrawing(d) {
  return isPlainObject(d) && Array.isArray(d.viewBox) && d.viewBox.length === 2
    && d.viewBox.every((n) => Number.isFinite(n) && n > 0 && n <= 10000)
    && Array.isArray(d.paths) && d.paths.length > 0 && d.paths.length <= MAX_STROKES
    && d.paths.every((p) => typeof p === 'string' && p.length <= MAX_STROKE_LENGTH && PATH_DATA.test(p));
}

/** One stretch of a rich paragraph: words, or a tick box (`chosen`). */
function validRun(run) {
  return isPlainObject(run) && (run.chosen === undefined ? text(run.text) : typeof run.chosen === 'boolean' && run.text === undefined)
    && flag(run.bold) && flag(run.small) && flag(run.answer);
}

function validateCell(cell, at, stacked = false) {
  if (!isPlainObject(cell) || !CELL_KINDS.has(cell.kind) || (stacked && cell.kind === 'stack')) {
    return `"${at}.kind" must be one of: ${[...CELL_KINDS].join(', ')}`;
  }
  if (!width(cell.width)) return `"${at}.width" must be a number from 1 to 100`;
  if (!flag(cell.centre)) return `"${at}.centre" must be true or false`;
  switch (cell.kind) {
    case 'head':
    case 'label':
      return text(cell.text) && optional(cell.number, 12) && optional(cell.guidance)
        ? null : `"${at}" must be {text, number?, guidance?}`;
    case 'answer':
    case 'text':
      return Array.isArray(cell.paragraphs) && cell.paragraphs.length <= MAX_PARAGRAPHS
        && cell.paragraphs.every((p) => text(p)) && optional(cell.wordCount, 200)
        ? null : `"${at}.paragraphs" must be up to ${MAX_PARAGRAPHS} strings`;
    case 'options':
      if (!Array.isArray(cell.options) || cell.options.length === 0 || cell.options.length > MAX_OPTIONS
        || !cell.options.every((o) => isPlainObject(o) && text(o.text) && typeof o.chosen === 'boolean')) {
        return `"${at}.options" must be 1-${MAX_OPTIONS} {text, chosen}`;
      }
      return cell.columns === undefined || (Number.isInteger(cell.columns) && cell.columns >= 0 && cell.columns <= MAX_OPTION_COLUMNS)
        ? null : `"${at}.columns" must be from 0 (in a line) to ${MAX_OPTION_COLUMNS}`;
    case 'rich':
      if (!LOOKS.has(cell.look)) return `"${at}.look" must be one of: ${[...LOOKS].join(', ')}`;
      return Array.isArray(cell.paragraphs) && cell.paragraphs.length <= MAX_PARAGRAPHS
        && cell.paragraphs.every((p) => isPlainObject(p) && flag(p.bullet) && Array.isArray(p.runs) && p.runs.length <= MAX_RUNS && p.runs.every(validRun))
        ? null : `"${at}.paragraphs" must be up to ${MAX_PARAGRAPHS} {runs: up to ${MAX_RUNS} {text, bold?, small?, answer?} or {chosen}, bullet?}`;
    case 'stack':
      if (!Array.isArray(cell.rows) || cell.rows.length === 0 || cell.rows.length > MAX_STACK_ROWS) return `"${at}.rows" must be 1-${MAX_STACK_ROWS} rows`;
      for (let r = 0; r < cell.rows.length; r += 1) {
        const err = validateCells(cell.rows[r], `${at}.rows[${r}]`, true);
        if (err) return err;
      }
      return null;
    case 'box':
      return typeof cell.chosen === 'boolean' ? null : `"${at}.chosen" must be true or false`;
    default:
      return (cell.drawing === undefined || validDrawing(cell.drawing)) && optional(cell.text, 300)
        ? null : `"${at}" must be {drawing?: {viewBox, paths}, text?}`;
  }
}

function validateCells(cells, at, stacked = false) {
  if (!Array.isArray(cells) || cells.length === 0 || cells.length > MAX_CELLS) return `"${at}" must be 1-${MAX_CELLS} cells`;
  for (let i = 0; i < cells.length; i += 1) {
    const err = validateCell(cells[i], `${at}[${i}]`, stacked);
    if (err) return err;
  }
  return null;
}

/** A paper block's own shape; null when it is fine (or not one of these). */
function validatePaperBlock(block, i) {
  const at = `content[${i}]`;
  switch (block.type) {
    case 'formNote':
      return text(block.text) && flag(block.centred) ? null : `"${at}" must be {text, centred?}`;
    case 'officeBox':
      if (!optional(block.committee, 300) || !text(block.label, 60) || !Array.isArray(block.rows)
        || block.rows.length === 0 || block.rows.length > MAX_OFFICE_ROWS
        || !block.rows.every((r) => isPlainObject(r) && text(r.label, 200) && optional(r.hint, 200) && text(r.value, 300))) {
        return `"${at}" must be {committee?, label, rows: 1-${MAX_OFFICE_ROWS} {label, hint?, value}}`;
      }
      return null;
    case 'paperRow':
      if (!flag(block.start) || !flag(block.keepWithNext)) return `"${at}.start" and "${at}.keepWithNext" must be true or false`;
      if (!optional(block.continued, 700)) return `"${at}.continued" must be a string`;
      return validateCells(block.cells, `${at}.cells`);
    case 'paperTable':
      if (!Array.isArray(block.columns) || block.columns.length === 0 || block.columns.length > MAX_CELLS
        || !block.columns.every((c) => isPlainObject(c) && text(c.text, 600) && width(c.width))) {
        return `"${at}.columns" must be 1-${MAX_CELLS} {text, width?}`;
      }
      if (!flag(block.start)) return `"${at}.start" must be true or false`;
      if (!Array.isArray(block.rows) || block.rows.length > MAX_ROWS) return `"${at}.rows" must be up to ${MAX_ROWS} rows`;
      for (let r = 0; r < block.rows.length; r += 1) {
        const err = validateCells(block.rows[r], `${at}.rows[${r}]`);
        if (err) return err;
        if (block.rows[r].length !== block.columns.length) return `"${at}.rows[${r}]" must have one cell for each column`;
      }
      return null;
    default:
      return null;
  }
}

/** A running band drawn like an official form's (`layout: "official"`). */
function validateOfficialBand(spec, name, validateImage) {
  const image = (value, at) => (value === undefined ? null : validateImage(value, at));
  if (name === 'header') {
    if (!optional(spec.startName, 200) || !optional(spec.endName, 200) || !optional(spec.department, 200)) {
      return '"header" must be {layout, startName?, endName?, department?, logo?}';
    }
    return image(spec.logo, 'header.logo');
  }
  if (spec.lines !== undefined && !(Array.isArray(spec.lines) && spec.lines.length <= MAX_CONTROL_LINES && spec.lines.every((l) => text(l, 200)))) {
    return `"footer.lines" must be up to ${MAX_CONTROL_LINES} strings`;
  }
  if (!optional(spec.page, 100)) return '"footer.page" must be a string';
  if (spec.marks !== undefined) {
    if (!Array.isArray(spec.marks) || spec.marks.length > MAX_BAND_MARKS) return `"footer.marks" must list up to ${MAX_BAND_MARKS} images`;
    for (const mark of spec.marks) {
      const err = validateImage(mark, 'footer.marks[]');
      if (err) return err;
    }
  }
  if (spec.qr !== undefined && (!isPlainObject(spec.qr) || !text(spec.qr.value, MAX_QR_VALUE) || spec.qr.value === '' || !optional(spec.qr.caption, 60))) {
    return `"footer.qr" must be {value: 1-${MAX_QR_VALUE} characters, caption?}`;
  }
  return image(spec.stamp, 'footer.stamp');
}

/* ---------------------------------------------------------------- drawing */

const ITEM = ' data-flow-item="1"';
const t = (value, direction) => isolateForeignRuns(String(value), direction);
const img = (image, cls) => `<img class="${cls}" src="${escapeHtml(image.src)}" alt="${escapeHtml(image.alt || '')}">`;

/** A ticked or an empty box, drawn, so it never depends on a font. */
function box(chosen) {
  const cross = chosen ? '<path d="M1.4 1.4L10.6 10.6M10.6 1.4L1.4 10.6" stroke="currentColor" stroke-width="1"/>' : '';
  return `<svg class="pf-box" viewBox="0 0 12 12" aria-hidden="true"><rect x="1" y="1" width="10" height="10" fill="none" stroke="currentColor" stroke-width="0.9"/>${cross}</svg>`;
}

function optionsHtml(cell, direction) {
  const columns = cell.columns === undefined ? 1 : cell.columns;
  const style = columns > 1 ? ` style="grid-template-columns:repeat(${columns},minmax(0,1fr))"` : '';
  const options = cell.options.map((o) =>
    `<div class="pf-opt${o.chosen ? ' pf-on' : ''}"${ITEM}>${box(o.chosen)}<span dir="auto">${t(o.text, direction)}</span></div>`).join('');
  return `<div class="pf-opts${columns === 0 ? ' pf-opts-line' : ''}"${style}>${options}</div>`;
}

function drawingHtml(cell, direction) {
  const note = cell.text ? `<p class="pf-small">${t(cell.text, direction)}</p>` : '';
  if (!cell.drawing) return note;
  const [w, h] = cell.drawing.viewBox;
  const paths = cell.drawing.paths.map((d) => `<path d="${escapeHtml(d)}"/>`).join('');
  return `<svg viewBox="0 0 ${Number(w)} ${Number(h)}" preserveAspectRatio="xMidYMid meet" aria-hidden="true">`
    + `<g fill="none" stroke="#1f2a5a" stroke-width="${Math.max(1, Number(w) / 160).toFixed(2)}" stroke-linecap="round" stroke-linejoin="round">${paths}</g></svg>${note}`;
}

function richHtml(cell, direction) {
  return cell.paragraphs.map((p) => {
    const runs = p.runs.map((run) => {
      if (run.chosen !== undefined) return box(run.chosen);
      const cls = [run.bold && 'pf-b', run.small && 'pf-s', run.answer && 'pf-a'].filter(Boolean).join(' ');
      return `<span${cls ? ` class="${cls}"` : ''}${run.answer ? ' dir="auto"' : ''}>${t(run.text, direction)}</span>`;
    }).join('');
    const only = p.runs.length > 0 && p.runs.every((run) => run.answer);
    const look = [p.bullet && 'pf-li', p.runs.length > 0 && p.runs.every((run) => run.small) && 'pf-fine'].filter(Boolean).join(' ');
    return `<p${ITEM}${look ? ` class="${look}"` : ''}${only ? ' dir="auto"' : ''}>${runs}</p>`;
  }).join('');
}

const shares = (cells) => cells.map((c) => c.width || 100 / cells.length);
const template = (widths) => {
  const total = widths.reduce((sum, w) => sum + w, 0);
  return widths.map((w) => `minmax(0,${((w / total) * 100).toFixed(3)}fr)`).join(' ');
};

function cellHtml(cell, direction) {
  let cls = `pf-${cell.kind}`;
  let inner = '';
  switch (cell.kind) {
    case 'head':
    case 'label':
      inner = `<div class="pf-t">${cell.number ? `<bdi>${escapeHtml(cell.number)}</bdi> ` : ''}${t(cell.text, direction)}</div>`
        + (cell.guidance ? `<div class="pf-guide">${t(cell.guidance, direction)}</div>` : '');
      break;
    case 'answer':
    case 'text':
      inner = cell.paragraphs.map((p) => `<p${ITEM} dir="auto">${t(p, direction)}</p>`).join('')
        + (cell.wordCount ? `<div class="pf-wc"${ITEM}>${t(cell.wordCount, direction)}</div>` : '');
      break;
    case 'options':
      cls += cell.columns === 0 ? ' pf-inline' : '';
      inner = optionsHtml(cell, direction);
      break;
    case 'rich':
      cls = `pf-${cell.look} pf-rich`;
      inner = richHtml(cell, direction);
      break;
    case 'stack':
      inner = cell.rows.map((cells) => `<div class="pf-in" style="grid-template-columns:${template(shares(cells))}">${cells.map((c) => cellHtml(c, direction)).join('')}</div>`).join('');
      break;
    case 'box':
      inner = box(cell.chosen);
      break;
    default:
      inner = drawingHtml(cell, direction);
  }
  return `<div class="pf-c ${cls}${cell.centre ? ' pf-centre' : ''}">${inner}</div>`;
}

function rowHtml(cells, widths, direction, attrs, cls) {
  const columns = template(widths);
  return `<div class="ff pf-row${cls || ''}" data-flow-unit="paperRow" style="grid-template-columns:${columns}"${attrs || ''}>`
    + `${cells.map((c) => cellHtml(c, direction)).join('')}</div>`;
}

const CHAIN = ' data-keep-with-next="1" data-flow-chain="1" data-keep-together="1"';

/** Only a row holding prose, or a long list of options, breaks across pages. */
function breaking(cells) {
  const long = cells.some((c) => ((c.kind === 'answer' || c.kind === 'text') && c.paragraphs.join(' ').length > PROSE_CHARS)
    // Only what somebody typed: the form's own words are never that long.
    || (c.kind === 'rich' && c.paragraphs.reduce((sum, p) => sum + p.runs.reduce((n, run) => n + (run.answer ? run.text.length : 0), 0), 0) > PROSE_CHARS)
    || (c.kind === 'options' && c.options.length > 12));
  return long ? ' data-flow-splits="1"' : ' data-keep-together="1"';
}

function renderPaperBlock(block, direction) {
  switch (block.type) {
    case 'formNote':
      return `<div class="ff pf-note${block.centred ? ' pf-note-mid' : ''}" data-flow-unit="formNote" data-keep-together="1">${t(block.text, direction)}</div>`;
    case 'officeBox': {
      const rows = block.rows.map((r) => `<div class="pf-ob-l"><div>${t(r.label, direction)}</div>${r.hint ? `<div>${t(r.hint, direction)}</div>` : ''}</div>`
        + `<div class="pf-ob-v"><div>${t(r.value, direction)}</div></div>`).join('');
      return '<div class="ff pf-office" data-flow-unit="officeBox" data-keep-together="1">'
        + `<div class="pf-committee">${t(block.committee || '', direction)}</div>`
        + `<div class="pf-ob"><div class="pf-ob-t" style="grid-row:span ${block.rows.length}">${t(block.label, direction)}</div>${rows}</div></div>`;
    }
    case 'paperRow': {
      const widths = shares(block.cells);
      let attrs = block.keepWithNext ? CHAIN : breaking(block.cells);
      if (block.continued) {
        const again = rowHtml([{ kind: 'head', text: block.continued }], [100], direction, '', ' pf-cont');
        attrs += ` data-flow-tail-continued="${escapeHtml(again)}"`;
      }
      return rowHtml(block.cells, widths, direction, attrs, block.start ? ' pf-start' : '');
    }
    case 'paperTable': {
      const widths = block.columns.map((c) => c.width || 100 / block.columns.length);
      const heads = block.columns.map((c, i) => ({ kind: 'label', text: c.text, centre: widths[i] <= 9 }));
      const again = ` data-flow-continued="${escapeHtml(rowHtml(heads, widths, direction, '', ' pf-th'))}"`;
      return rowHtml(heads, widths, direction, CHAIN, ` pf-th${block.start ? ' pf-start' : ''}`)
        + block.rows.map((cells) => `\n${rowHtml(cells, widths, direction, again + breaking(cells), ' pf-tr')}`).join('');
    }
    default:
      return '';
  }
}

/**
 * An official band as finished markup; {{page}} and {{pages}} are filled for
 * each page by the paginator.
 */
function renderOfficialBand(spec, name, direction, qrSvg) {
  if (name === 'header') {
    return '<div class="pf-hd"><div class="pf-hd-names">'
      + `<div class="pf-hd-name" dir="auto">${t(spec.startName || '', direction)}</div>`
      + `<div class="pf-hd-logo">${spec.logo ? img(spec.logo, 'pf-logo') : ''}</div>`
      + `<div class="pf-hd-name pf-hd-end">${t(spec.endName || '', direction)}</div></div>`
      + `<div class="pf-hd-dept">${t(spec.department || '', direction)}</div></div>`;
  }
  const marks = (spec.marks || []).map((m) => img(m, 'pf-fmark')).join('');
  const lines = (spec.lines || []).map((l) => `<div>${t(l, direction)}</div>`).join('');
  const qr = spec.qr ? `<div class="pf-fqr">${qrSvg(spec.qr.value)}${spec.qr.caption ? `<span>${t(spec.qr.caption, direction)}</span>` : ''}</div>` : '';
  return `<div class="pf-ft-row"><div class="pf-ft-marks">${marks}</div><div class="pf-ft-lines">${lines}</div>`
    + `<div class="pf-ft-end">${qr}${spec.stamp ? img(spec.stamp, 'pf-stamp') : ''}</div></div>`
    + `<div class="pf-ft-page">${escapeHtml(spec.page || '')}</div>`;
}

module.exports = {
  BAND_LAYOUT,
  PAPER_BLOCK_TYPES,
  validatePaperBlock,
  validateOfficialBand,
  renderPaperBlock,
  renderOfficialBand,
};
