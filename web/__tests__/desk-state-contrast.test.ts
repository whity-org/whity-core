/**
 * WHIT-2146: the words on a booking's state colour, and on the coloured parts
 * of the Money overview, read at 4.5:1 or better in every theme of ours, with
 * and without a workspace's own colour, in light and dark and with Higher
 * contrast. The themes come compiled from the PHP side's own snapshot, which
 * ThemeSnapshotTest keeps true.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { DESK_FILL, DESK_SELECTED, deskCounts, deskFill } from '@/lib/calendar/desk-state';

const ROOT = path.resolve(__dirname, '..', '..');
const json = (file: string) => JSON.parse(readFileSync(path.join(ROOT, file), 'utf8'));
type Mode = 'light' | 'dark';
type Rgb = [number, number, number];

const base = json('src/design/tokens/generated/theme.json').colors as Record<string, Record<string, string>>;
const themes = json('tests/Unit/Core/Theme/fixtures/compiled-themes.json') as Record<string, Record<Mode, Record<string, string>>>;

const rgb = (hex: string): Rgb => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)) as Rgb;
const luminance = (c: Rgb) => {
  const [r, g, b] = c.map((v) => (v / 255 <= 0.04045 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const contrast = (a: Rgb, b: Rgb) => {
  const [x, y] = [luminance(a), luminance(b)];
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
};

type Ground = { token: string; over?: string; share?: number };

/** The ground and the words of a fill, read off its classes. */
function read(classes: string): { ground: Ground; words: string } {
  const mix = /(?:^| )bg-\[color-mix\(in_srgb,var\(--([\w-]+)\)_(\d+)%,var\(--([\w-]+)\)\)\]/.exec(classes);
  const plain = /(?:^| )bg-([a-z-]+)(?: |$)/.exec(classes);
  const words = /(?:^| )text-([a-z-]+)(?: |$)/.exec(classes);
  if ((!mix && !plain) || !words) throw new Error(`No ground or no words in "${classes}"`);
  return { ground: mix ? { token: mix[1], share: Number(mix[2]) / 100, over: mix[3] } : { token: plain![1] }, words: words[1] };
}

function weakest(ground: Ground, words: string): { ratio: number; where: string } {
  let found = { ratio: Infinity, where: '' };
  for (const [name, theme] of Object.entries(themes)) for (const mode of ['light', 'dark'] as const) {
    const colour = (token: string) => {
      const hex = theme[mode][token] ?? base[token]?.[`${mode}Hex`];
      if (!/^#[0-9a-f]{6}$/.test(hex ?? '')) throw new Error(`--${token} is not a colour in ${name} ${mode}`);
      return rgb(hex);
    };
    const top = colour(ground.token);
    const under = colour(ground.over ?? ground.token);
    const share = ground.share ?? 1;
    const ratio = contrast(top.map((v, i) => v * share + under[i] * (1 - share)) as Rgb, colour(words));
    if (ratio < found.ratio) found = { ratio, where: `${name} ${mode}` };
  }
  return found;
}

it('reads all 17 of our themes', () => {
  expect(new Set(Object.keys(themes).map((key) => key.split('|')[0]).filter((id) => id.startsWith('whity.'))).size).toBeGreaterThanOrEqual(17);
});

it.each(Object.entries(DESK_FILL))('the words on %s read in every theme', (_state, classes) => {
  const { ground, words } = read(classes);
  const { ratio, where } = weakest(ground, words);
  expect({ where, reads: ratio >= 4.5 }).toEqual({ where, reads: true });
});

it.each([
  ['primary', 'primary-foreground'],
  ['card', 'card-foreground'],
  ['card', 'muted-foreground'],
  ['card', 'error-text'],
  ['error-tint', 'error-text'],
  ['info-tint', 'info-text'],
  ['muted', 'foreground'],
  ['primary-tint', 'primary-tint-foreground'],
  ['destructive', 'destructive-foreground'],
])('on %s, %s reads in every theme', (ground, words) => {
  const { ratio, where } = weakest({ token: ground }, words);
  expect({ where, reads: ratio >= 4.5 }).toEqual({ where, reads: true });
});

it('the check catches what it is meant to catch', () => {
  expect(weakest({ token: 'warning' }, 'card').ratio).toBeLessThan(4.5);
  expect(() => read('border-primary text-foreground')).toThrow();
});

it('gives every state its own fill, and an unknown one that of a booking to come', () => {
  expect(new Set(Object.values(DESK_FILL)).size).toBe(7);
  expect(deskFill('something-new')).toBe(DESK_FILL.expected);
  // Selected is a ring in the words' colour with the card between, so it shows on the main colour too.
  expect(DESK_SELECTED).toContain('ring-foreground');
  expect(DESK_SELECTED).toContain('ring-offset-card');
});

it('counts the five states always, and requests and unpaid ones only when there are some', () => {
  const day = [{ desk_status: 'done' }, { desk_status: 'done' }, { desk_status: null }, { desk_status: 'requested' }];
  expect(deskCounts(day)).toEqual([
    { state: 'expected', count: 1 },
    { state: 'arrived', count: 0 },
    { state: 'with_staff', count: 0 },
    { state: 'done', count: 2 },
    { state: 'no_show', count: 0 },
    { state: 'requested', count: 1 },
  ]);
});
