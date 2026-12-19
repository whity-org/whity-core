'use strict';

/**
 * A chart on paper (#2864): the `barChart` block.
 *
 * The register decides how a chart prints, and it is not how it looks on
 * screen: "Charts on paper are grey with the one bar that matters in ink,
 * values on the bars and no legend, because 6.3 keeps the tenant colour on the
 * title only" (decision register, section 6). So this block takes no colour at
 * all. Every bar is grey, the one the caller marks as `highlight` is ink, each
 * bar carries its value, and there is no legend to read: one chart is one
 * series, and its title says which.
 *
 * Bars run along the line (horizontal), not up the page. A label of any length
 * then sits on its own line beside its bar instead of being cut or turned on
 * its side, an Arabic chart mirrors with the page (logical properties only),
 * and a chart is a stack of rows the paginator keeps together like any other
 * unit.
 *
 * The caller decides every word and every number's text: `display` is the
 * value as the screen showed it (a currency, a percentage), and only `value`
 * is used to measure the bar. A negative value draws no bar and still prints
 * its value; a chart that needs a baseline in the middle is a table on paper.
 */

const { isolateForeignRuns } = require('./bidi');

const CHART_BLOCK_TYPES = ['barChart'];

/** More bars than this stop being readable on one A4 page and stop fitting on it. */
const MAX_BARS = 40;
const MAX_TEXT = 200;
/** Percent of the track the longest bar may take; its value prints after it. */
const BAR_ROOM = 80;

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function shortString(value) {
  return typeof value === 'string' && value.length <= MAX_TEXT;
}

function optionalShortString(value) {
  return value === undefined || shortString(value);
}

/** The block's own checks; null when it is fine. */
function validateChartBlock(block, i) {
  if (block.type !== 'barChart') return null;
  const at = `content[${i}]`;
  if (!optionalShortString(block.title) || !optionalShortString(block.valueLabel) || !optionalShortString(block.note)) {
    return `"${at}.title", "${at}.valueLabel" and "${at}.note" must be strings of at most ${MAX_TEXT} characters`;
  }
  if (!Array.isArray(block.bars) || block.bars.length === 0 || block.bars.length > MAX_BARS) {
    return `"${at}.bars" must list 1-${MAX_BARS} bars`;
  }
  for (let j = 0; j < block.bars.length; j += 1) {
    const bar = block.bars[j];
    if (!isPlainObject(bar) || !shortString(bar.label) || typeof bar.value !== 'number' || !Number.isFinite(bar.value)
      || !optionalShortString(bar.display)) {
      return `"${at}.bars[${j}]" must be {label, value: a finite number, display?}`;
    }
  }
  if (block.highlight !== undefined
    && (!Number.isInteger(block.highlight) || block.highlight < 0 || block.highlight >= block.bars.length)) {
    return `"${at}.highlight" must be the index of one of its bars`;
  }
  return null;
}

/** The value as printed: the caller's own text, else the number in Western digits. */
function shown(bar) {
  if (typeof bar.display === 'string' && bar.display !== '') return bar.display;
  return String(bar.value);
}

function renderChartBlock(block, direction) {
  if (block.type !== 'barChart') return '';
  const largest = block.bars.reduce((max, bar) => Math.max(max, bar.value), 0);
  const rows = block.bars
    .map((bar, j) => {
      // The longest bar takes BAR_ROOM of the track, leaving the rest for its value.
      const share = largest > 0 && bar.value > 0 ? Math.min(1, bar.value / largest) * BAR_ROOM : 0;
      const ink = j === block.highlight ? ' flow-bar-ink' : '';
      return (
        `<div class="flow-bar-row" data-flow-item="1">` +
        `<span class="flow-bar-label">${isolateForeignRuns(bar.label, direction)}</span>` +
        `<span class="flow-bar-track">` +
        `<span class="flow-bar${ink}" style="inline-size:${share.toFixed(2)}%"></span>` +
        `<span class="flow-bar-value"><bdi dir="ltr">${isolateForeignRuns(shown(bar), 'ltr')}</bdi></span>` +
        `</span></div>`
      );
    })
    .join('');
  const title = block.title ? `<div class="flow-chart-title">${isolateForeignRuns(block.title, direction)}</div>` : '';
  const valueLabel = block.valueLabel
    ? `<div class="flow-chart-axis">${isolateForeignRuns(block.valueLabel, direction)}</div>`
    : '';
  const note = block.note ? `<div class="flow-chart-note">${isolateForeignRuns(block.note, direction)}</div>` : '';
  return (
    `<div class="flow-bar-chart" data-flow-unit="barChart" data-keep-together="1">` +
    `${title}${valueLabel}<div class="flow-bar-rows">${rows}</div>${note}</div>`
  );
}

module.exports = {
  CHART_BLOCK_TYPES,
  MAX_BARS,
  validateChartBlock,
  renderChartBlock,
};
