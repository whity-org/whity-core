'use strict';

/**
 * Two columns side by side (`{type: 'columns', columns: [blocks, blocks]}`) and
 * the code at the end of a letterhead (`letterhead.qr`), both contract 10.
 *
 * A column that would be too narrow to read prints under the one before it
 * instead, as every document did before this block existed. Deciding it here,
 * from the page the document really has, gives one answer for A4, A5 and a till
 * roll. Columns start at the reading side, so they run from the right in Arabic.
 */

/** What a column may hold: nothing that owns the page, and no columns. */
const COLUMN_BLOCK_TYPES = ['heading', 'paragraph', 'table', 'figure', 'qr', 'barcode', 'math', 'list', 'facts', 'fields', 'divider', 'spacer', 'barChart'];

const COLUMN_GAP_MM = 8;
const MIN_COLUMN_MM = 50;
const MIN_COLUMN_LARGE_PRINT_MM = 60;
/** The room one column of a table needs before its words break apart. */
const MIN_TABLE_CELL_MM = 18;

const MAX_CODE_CAPTION = 60;

/** `validateBlocks` is passed in: a column is checked by the same rules as the page. */
function validateColumns(block, at, validateBlocks) {
  if (!Array.isArray(block.columns) || block.columns.length !== 2 || !block.columns.every(Array.isArray)) {
    return `"${at}.columns" must be two lists of blocks`;
  }
  if (block.columns.every((column) => column.length === 0)) {
    return `"${at}.columns" must hold at least one block`;
  }
  for (const [c, column] of block.columns.entries()) {
    const where = `${at}.columns[${c}]`;
    const wrong = column.findIndex((inner) => inner && !COLUMN_BLOCK_TYPES.includes(inner.type));
    if (wrong !== -1) {
      return `"${where}[${wrong}].type" must be one of: ${COLUMN_BLOCK_TYPES.join(', ')}`;
    }
    const error = validateBlocks(column, 'content');
    if (error !== null) return error.replace('"content[', `"${where}[`);
  }
  return null;
}

/** The code at the end of a letterhead: `{value, caption?}`. */
function validateLetterheadCode(block, at, maxValue) {
  const { qr } = block;
  if (qr === undefined) return null;
  if (block.layout !== undefined) return `"${at}.qr" goes with the ordinary letterhead only`;
  if (qr === null || typeof qr !== 'object' || typeof qr.value !== 'string' || qr.value === '' || qr.value.length > maxValue) {
    return `"${at}.qr.value" must be 1-${maxValue} characters`;
  }
  if (qr.caption !== undefined && (typeof qr.caption !== 'string' || qr.caption.length > MAX_CODE_CAPTION)) {
    return `"${at}.qr.caption" must be at most ${MAX_CODE_CAPTION} characters`;
  }
  return null;
}

/** How many blocks a document holds, those in columns included. */
function countBlocks(content) {
  return content.reduce((n, block) => n + (block && block.type === 'columns' && Array.isArray(block.columns)
    ? block.columns.reduce((m, column) => m + (Array.isArray(column) ? column.length : 0), 1) : 1), 0);
}

function narrowestReadable(block, largePrint) {
  const cells = block.columns.flat().filter((inner) => inner.type === 'table')
    .map((table) => Math.max((table.columns || []).length, ...(table.rows || []).map((row) => row.length)));
  return Math.max(largePrint ? MIN_COLUMN_LARGE_PRINT_MM : MIN_COLUMN_MM, ...cells.map((n) => n * MIN_TABLE_CELL_MM));
}

/** The content with every pair that is too narrow here put one under the other. */
function stackNarrowColumns(content, page, largePrint) {
  const column = (page.widthMm - page.margin.left - page.margin.right - COLUMN_GAP_MM) / 2;
  return content.flatMap((block) => (block.type === 'columns' && column < narrowestReadable(block, largePrint)
    ? block.columns.flat() : [block]));
}

module.exports = { COLUMN_BLOCK_TYPES, validateColumns, validateLetterheadCode, countBlocks, stackNarrowColumns };
