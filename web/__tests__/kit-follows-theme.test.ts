/**
 * The kit's controls and surfaces take their size, corner and colour from the
 * theme (WHIT-2202): a fixed class here is a setting an administrator changes
 * and nobody sees.
 */

import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const read = (file: string) => readFileSync(join(__dirname, '../../packages/ui/src', file), 'utf8');

it.each(['button.tsx', 'input.tsx', 'select.tsx', 'table.tsx', 'date-picker.tsx'])('%s takes its height from the density', (file) => {
  // A height or a square of 32, 40 or 44px; the round picture in the file field is no control.
  const fixed = read(file).match(/(?<![\w-])(?:h|min-h|size)-(?:8|10|11)(?![\w.])(?! items-center justify-center rounded-full)/g);
  expect(fixed).toBeNull();
});

it.each(['alert.tsx', 'dropdown-menu.tsx', 'checkbox.tsx', 'route-flow/editor.tsx'])('%s has no colour or corner of its own', (file) => {
  expect(read(file).match(/(?:blue|amber|emerald|red|rose|green)-\d{2,3}|rounded-\[\d+px\]/g)).toBeNull();
});
