/**
 * Tailwind builds only the classes it finds. A plugin web extension is compiled
 * into this app, so app/globals.css must point Tailwind at the plugin's files,
 * or every class only a plugin uses is missing from the stylesheet. The first
 * `@source` here ("../../plugins/*\/web") matched no file, and nothing noticed.
 *
 * This runs Tailwind's own scanner over globals.css's plugin source and checks
 * that it reaches the DemoCatalog extension this repository tracks.
 */

import { readFileSync } from 'node:fs';
import path from 'node:path';

// The scanner is a native module Tailwind's PostCSS plugin uses; Jest's
// transform must not touch it.
// eslint-disable-next-line @typescript-eslint/no-require-imports
const { Scanner } = require('@tailwindcss/oxide') as {
  Scanner: new (options: { sources: { base: string; pattern: string; negated: boolean }[] }) => {
    scan(): string[];
    files: string[];
  };
};

const APP = path.join(__dirname, '..', 'app');

function pluginSources(): string[] {
  const css = readFileSync(path.join(APP, 'globals.css'), 'utf8');
  return [...css.matchAll(/^@source\s+"([^"]*plugins[^"]*)";/gm)].map((match) => match[1]);
}

test('globals.css names the plugin web extensions for Tailwind to scan', () => {
  expect(pluginSources()).toHaveLength(1);
});

test("Tailwind's scanner reaches a plugin web extension's files through it", () => {
  const scanner = new Scanner({ sources: pluginSources().map((pattern) => ({ base: APP, pattern, negated: false })) });
  scanner.scan();
  expect(scanner.files.some((file) => file.endsWith(path.join('plugins', 'DemoCatalog', 'web', 'whity-web-extension.tsx')))).toBe(
    true
  );
});

test('a bare folder glob would scan nothing, which is the bug this pins', () => {
  const scanner = new Scanner({ sources: [{ base: APP, pattern: '../../plugins/*/web', negated: false }] });
  scanner.scan();
  expect(scanner.files.filter((file) => file.includes(`${path.sep}plugins${path.sep}`))).toEqual([]);
});
