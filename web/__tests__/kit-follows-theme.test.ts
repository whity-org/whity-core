/**
 * The kit's controls and surfaces take their size, corner and colour from the
 * theme (WHIT-2202): a fixed class here is a setting an administrator changes
 * and nobody sees.
 */

import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const read = (file: string) => readFileSync(join(__dirname, '../../packages/ui/src', file), 'utf8');

it.each(['button.tsx', 'input.tsx', 'select.tsx', 'table.tsx', 'date-picker.tsx', 'phone-input.tsx', 'search-field.tsx', 'money/money-input.tsx'])('%s takes its height from the density', (file) => {
  // A height or a square of 32, 40 or 44px; the round picture in the file field is no control.
  const fixed = read(file).match(/(?<![\w-])(?:h|min-h|size)-(?:8|10|11)(?![\w.])(?! items-center justify-center rounded-full)/g);
  expect(fixed).toBeNull();
});

it.each(['select.tsx', 'menu-bar.tsx', 'sheet.tsx', 'alert-dialog.tsx', 'date-picker.tsx', 'time-picker.tsx', 'color-picker.tsx', 'top-nav.tsx', 'popover.tsx', 'dropdown-menu.tsx', 'dialog.tsx'])('%s floats with the shadow of the theme', (file) => {
  expect(read(file).match(/(?<![\w-])shadow-(?:sm|md|lg|xl|2xl)(?![\w-])/g)).toBeNull();
});

it.each(['filled', 'underlined', 'soft'])('a %s field style reaches every kind of field', (style) => {
  const rule = read('skin.css').split('\n').find((line) => line.startsWith(`[data-skin-field="${style}"] :is(`) && line.includes('otp-digit')) ?? '';
  for (const slot of ['input', 'textarea', 'select-trigger', 'date-picker-trigger', 'time-picker-trigger', 'phone-input', 'money-input', 'otp-digit', 'search-field']) {
    expect(rule).toContain(`[data-slot="${slot}"]`);
  }
});

it('gives headings and the browser\'s own controls the look of the theme', () => {
  const css = readFileSync(join(__dirname, '../app/globals.css'), 'utf8');
  expect(css).toMatch(/:where\(h1, h2, h3, h4\) \{[^}]*font-family: var\(--font-heading\)/);
  expect(css).toMatch(/input\[type="checkbox"\][^{]*\{ accent-color: var\(--primary\)/);
});

it.each(['alert.tsx', 'dropdown-menu.tsx', 'checkbox.tsx', 'route-flow/editor.tsx'])('%s has no colour or corner of its own', (file) => {
  expect(read(file).match(/(?:blue|amber|emerald|red|rose|green)-\d{2,3}|rounded-\[\d+px\]/g)).toBeNull();
});
