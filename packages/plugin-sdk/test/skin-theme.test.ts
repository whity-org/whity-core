import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { compileTheme } from '#skin/theme';
import type { ThemeChoices } from '#skin/types';

/*
 * The TypeScript theme engine against the PHP one's own snapshot
 * (ThemeSnapshotTest): a skin checked or previewed offline must look exactly
 * as it will in the app.
 */
const root = new URL('../../../', import.meta.url);
const snapshot = JSON.parse(readFileSync(new URL('tests/Unit/Core/Theme/fixtures/compiled-themes.json', root), 'utf8'));
const themes: Record<string, ThemeChoices> = {
  'acme.tonal': { colour: { seeds: { primary: '#264c9f', secondary: '#751851', tertiary: '#daa328' }, scheme: 'tonal' } },
  'acme.vibrant': { colour: { seeds: { primary: '#252468' }, scheme: 'vibrant', neutral: 'cool' }, shape: { preset: 'crisp' }, elevation: { style: 'outline' } },
  'acme.overrides': {
    colour: {
      overrides: {
        light: { brand: '#252468', background: '#777777', 'primary-foreground': '#eeeeee' },
        dark: { primary: '#252468', card: '#101010' },
      },
    },
  },
  'acme.fonts': { type: { family: 'plex', headingFamily: 'readex', scale: 'roomy' } },
};
const dir = new URL('src/Core/Theme/themes/', root);
for (const file of readdirSync(dir)) {
  const theme = JSON.parse(readFileSync(new URL(file, dir), 'utf8'));
  themes[theme.id] = theme;
}

for (const [key, expected] of Object.entries(snapshot) as [string, Record<string, unknown>][]) {
  test(`compiles ${key} as the server does`, () => {
    const [id, seed, contrast] = key.split('|');
    const got = compileTheme(themes[id], seed === 'none' ? null : seed, contrast as 'standard' | 'high');
    const plain = (v: unknown) => (Array.isArray(v) && v.length === 0 ? {} : v);
    for (const part of ['light', 'dark', 'vars', 'fonts']) assert.deepEqual(got[part as 'light'], plain(expected[part]), part);
    assert.deepEqual(got.adjustments.map(({ mode, role, change }) => ({ mode, role, change })), expected.adjustments);
  });
}
