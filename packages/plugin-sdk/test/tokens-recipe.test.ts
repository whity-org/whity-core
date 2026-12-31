/**
 * The one-colour block in packages/tokens/README.md (WHIT-2281): it must name
 * every token core derives from a main colour, land on core's values, and stay
 * readable for any colour.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { contrast, oklchHex, toOklch } from '../src/skin/colour.ts';
import { compileTheme } from '../src/skin/theme.ts';

const readme = readFileSync(new URL('../../tokens/README.md', import.meta.url), 'utf8').replaceAll('\r\n', '\n');
const block = /```css\n(:root \{\n {2}--my-colour[\s\S]*?)```/.exec(readme)![1];
type Mode = 'light' | 'dark';
const declared = (selector: string): Record<string, string> => {
  const body = block.slice(block.indexOf(`${selector} {`)).split('}')[0];
  return Object.fromEntries([...body.matchAll(/^ {2}--([\w-]+): ([^;]+);/gm)].map((m) => [m[1], m[2]]));
};
const RECIPE: Record<Mode, Record<string, string>> = { light: declared('.light'), dark: declared('.dark') };

/** The block's own small part of CSS: relative oklch, var() and plain colours. */
function read(mode: Mode, token: string, colour: string, label: string): string {
  const value = RECIPE[mode][token];
  const [l, c, h] = toOklch(colour);
  const channel = (text: string): number => {
    const least = /^min\(([lch]), ([\d.]+)\)$/.exec(text);
    if (least) return Math.min({ l, c, h }[least[1] as 'l' | 'c' | 'h'], Number(least[2]));
    if (text === 'calc(h + 60)') return (h + 60) % 360;
    if (text === 'c' || text === 'h') return { c, h }[text];
    assert.match(text, /^[\d.]+$/, `${token}: ${text}`);
    return Number(text);
  };
  const relative = /^oklch\(from var\(--my-colour\) (\S+|min\([^)]+\)) (\S+|min\([^)]+\)) (h|calc\(h \+ 60\))\)$/.exec(value);
  if (relative) return oklchHex(channel(relative[1]), channel(relative[2]), channel(relative[3]));
  if (value === 'var(--my-colour)') return colour;
  if (value === 'var(--my-label)') return label;
  assert.match(value, /^#[0-9a-f]{6}$/, token);
  return value;
}

const near = (a: string, b: string): boolean =>
  [1, 3, 5].every((i) => Math.abs(parseInt(a.slice(i, i + 2), 16) - parseInt(b.slice(i, i + 2), 16)) <= 2);

test('the block names every token core derives from a main colour', () => {
  const core = compileTheme({}, '#0e7c66');
  for (const mode of ['light', 'dark'] as const) {
    assert.deepEqual(Object.keys(core[mode]).filter((token) => !(token in RECIPE[mode])), [], mode);
  }
});

test('the block lands on the colours core gives a workspace', () => {
  for (const colour of ['#0b5c4b', '#7a1f3d', '#4b2e83']) {
    const core = compileTheme({}, colour);
    for (const mode of ['light', 'dark'] as const) {
      for (const [token, value] of Object.entries(core[mode])) {
        if (token.startsWith('plane-') && token !== 'plane-deep') continue;
        const ours = read(mode, token, colour, '#ffffff');
        assert.ok(near(ours, value), `${mode} ${token} of ${colour}: ${ours}, core ${value}`);
      }
    }
  }
});

test('what the block derives can be read, whatever the colour', () => {
  const text = [
    ['primary-tint', 'primary-tint-foreground'], ['sidebar-primary', 'sidebar-primary-foreground'],
    ['primary-container', 'on-primary-container'], ['secondary-container', 'on-secondary-container'],
    ['tertiary-container', 'on-tertiary-container'],
  ];
  for (let l = 0.2; l <= 0.95; l += 0.15) {
    for (let c = 0; c <= 0.3; c += 0.1) {
      for (let h = 0; h < 360; h += 20) {
        const colour = oklchHex(l, c, h);
        for (const mode of ['light', 'dark'] as const) {
          const at = (token: string) => read(mode, token, colour, '#ffffff');
          for (const [back, front] of text) assert.ok(contrast(at(back), at(front)) >= 4.5, `${mode} ${front} of ${colour}`);
          assert.ok(contrast(at('ring'), mode === 'light' ? '#ffffff' : '#171717') >= 3, `${mode} ring of ${colour}`);
          if (mode === 'dark') assert.ok(contrast(at('primary'), at('primary-foreground')) >= 4.5, `dark label of ${colour}`);
        }
      }
    }
  }
});
