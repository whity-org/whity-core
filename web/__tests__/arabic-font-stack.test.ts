/**
 * WHIT-1727: a Latin-only web font must not bring its Arial-based fallback.
 * next/font puts that face right behind the font, before the Arabic one, and
 * Arial has Arabic letters: on Windows every Arabic word was drawn in Arial.
 */
import { readFileSync } from 'fs';
import { join } from 'path';

const source = readFileSync(join(__dirname, '../app/layout.tsx'), 'utf8');
const fonts = [...source.matchAll(/^const \w+ = [A-Z]\w+\(\{([\s\S]*?)^\}\);/gm)].map(([, options]) => ({
  name: /variable: "--font-([a-z0-9-]+)"/.exec(options)?.[1] ?? '',
  arabic: /subsets: \[[^\]]*"arabic"/.test(options),
  options,
}));

it('finds the fonts the app loads', () => {
  expect(fonts.length).toBeGreaterThanOrEqual(13);
  expect(fonts.every((font) => font.name !== '')).toBe(true);
});

it('gives no Latin-only text font an Arial fallback, which would answer for Arabic', () => {
  // Geist Mono has no Arabic face behind it to hide.
  const latin = fonts.filter((font) => !font.arabic && font.name !== 'geist-mono');
  expect(latin.map((font) => font.name)).toEqual(expect.arrayContaining(['noto-sans', 'ibm-plex-sans', 'noto-serif', 'source-sans-3']));
  expect(latin.filter((font) => !font.options.includes('adjustFontFallback: false')).map((font) => font.name)).toEqual([]);
});
