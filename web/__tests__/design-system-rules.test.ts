/**
 * CI gate for the design-system rules editor milestone M1 makes true
 * (docs/design/PLAN.md, CLAUDE.md):
 *  - no font weight 700 anywhere in the product code (decision 3.6; bold is 600);
 *  - the components the editor reuses use tokens only: no Tailwind palette
 *    classes and no hard-coded colours;
 *  - the curated icon map matches docs/design/handoff/icons/icons.json.
 * The scanners report what they found, and fail when they find nothing to
 * scan, so a rename can't turn this into a test that always passes.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(__dirname, '..', '..');
const UI = path.join(ROOT, 'packages', 'ui', 'src');

/** The components milestone M1 brings to their cards. */
const M1_COMPONENTS = [
  'actor-chip.tsx',
  'agent-run-status.tsx',
  'avatar.tsx',
  'badge.tsx',
  'button.tsx',
  'dialog.tsx',
  'dropdown-menu.tsx',
  'icon-button.tsx',
  'icon.tsx',
  'mark.tsx',
  'popover.tsx',
  'toggle-group.tsx',
  'tooltip.tsx',
];

const PALETTE =
  /\b(?:bg|text|border|ring|fill|stroke|outline|decoration|from|to|via|shadow|divide|accent|caret)-(?:red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|slate|gray|zinc|neutral|stone)-\d{2,3}\b|\b(?:bg|text|border)-(?:white|black)\b/;
const HEX = /#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![0-9a-zA-Z])/;
const RAW_COLOUR = /\b(?:rgb|rgba|hsl|hsla)\(/;

function walk(dir: string, out: string[] = []): string[] {
  for (const name of readdirSync(dir)) {
    // Build output is not product code: a local `build-storybook` leaves storybook-static/ behind.
    if (name === 'node_modules' || name === '.next' || name === 'dist' || name === 'storybook-static' || name.startsWith('.')) continue;
    const p = path.join(dir, name);
    if (statSync(p).isDirectory()) walk(p, out);
    else if (/\.(tsx?|css|mjs|js)$/.test(name)) out.push(p);
  }
  return out;
}

describe('no font weight 700 (decision 3.6)', () => {
  const files = [
    ...walk(path.join(ROOT, 'web', 'app')),
    ...walk(path.join(ROOT, 'web', 'components')),
    ...walk(path.join(ROOT, 'packages')),
    ...walk(path.join(ROOT, 'render-service', 'src')),
  ].filter((f) => !f.includes(`${path.sep}generated${path.sep}`));

  it('scans the product code', () => {
    expect(files.length).toBeGreaterThan(200);
  });

  it.each(['font-bold', 'font-extrabold', 'font-black'])('uses no %s class', (cls) => {
    const hits = files.filter((f) => new RegExp(`\\b${cls}\\b`).test(readFileSync(f, 'utf8')));
    expect(hits.map((f) => path.relative(ROOT, f))).toEqual([]);
  });

  it('declares no CSS font-weight of 700 or more', () => {
    // A brand's own heading font may be bold in headings (docs/design/50-skins.md, question 6): that one rule is let through.
    const read = (f: string) => readFileSync(f, 'utf8').replace(/^\[data-skin-heading-weight="bold"\] .*$/m, '');
    const hits = files.filter((f) => /font-weight:\s*(?:bold|bolder|[7-9]00)\b|fontWeight:\s*['"]?(?:[7-9]00)/.test(read(f)));
    expect(hits.map((f) => path.relative(ROOT, f))).toEqual([]);
  });
});

describe('M1 components use tokens only', () => {
  it('finds every M1 component', () => {
    for (const name of M1_COMPONENTS) expect(statSync(path.join(UI, name)).isFile()).toBe(true);
  });

  it.each(M1_COMPONENTS)('%s has no palette classes or raw colours', (name) => {
    const lines = readFileSync(path.join(UI, name), 'utf8').split('\n');
    const hits = lines
      .map((line, i) => ({ line: i + 1, text: line.trim() }))
      .filter(({ text }) => PALETTE.test(text) || HEX.test(text) || RAW_COLOUR.test(text));
    expect(hits).toEqual([]);
  });

  it('the scanner catches what it is meant to catch', () => {
    expect(PALETTE.test('bg-blue-500')).toBe(true);
    expect(PALETTE.test('text-emerald-600/40')).toBe(true);
    expect(HEX.test('color: #0961bb')).toBe(true);
    expect(PALETTE.test('bg-primary-tint text-success-text')).toBe(false);
  });
});

describe('curated icons', () => {
  it('icon-map.ts matches handoff/icons/icons.json', () => {
    const { icons } = JSON.parse(
      readFileSync(path.join(ROOT, 'docs', 'design', 'handoff', 'icons', 'icons.json'), 'utf8')
    ) as { icons: { name: string; tabler: string; mirrorsInRtl: boolean }[] };
    const map = readFileSync(path.join(UI, 'icon-map.ts'), 'utf8');
    expect(icons).toHaveLength(163);
    for (const icon of icons) {
      expect(map).toContain(`${JSON.stringify(icon.name)}: {`);
      expect(map).toMatch(new RegExp(`${JSON.stringify(icon.name)}: \\{ icon: \\w+, mirror: ${icon.mirrorsInRtl} \\}`));
    }
  });
});

/**
 * Ease of use (decision A.1): nothing a person reads below 13px, and Whity selects
 * instead of native dropdowns. The screens still holding a native select are named
 * here and leave with their milestone. Fixing one fails until it's removed from the
 * list, so the list only shrinks.
 */
describe('ease of use (A.1)', () => {
  const product = [
    ...walk(path.join(ROOT, 'web', 'app')),
    ...walk(path.join(ROOT, 'web', 'components')),
    ...walk(path.join(ROOT, 'packages', 'ui', 'src')),
    ...walk(path.join(ROOT, 'packages', 'features', 'src')),
  ].filter((f) => f.endsWith('.tsx') && !f.includes('.stories.'));

  const TOO_SMALL = /\btext-\[(?:\d|1[0-2])(?:\.\d+)?px\]|\btext-\[0?\.(?:[0-7]\d*|80\d*)rem\]/;
  const NATIVE_SELECT = /<select\b/;

  const NATIVE_SELECT_ALLOWED = [
    'packages/features/src/demo-catalog/demo-catalog-detail.tsx',
    'packages/features/src/i18n/EXAMPLE.tsx',
    'packages/features/src/i18n/LanguageSwitcher.tsx',
    'packages/ui/src/editor/block-toolbar.tsx',
    // WHIT-1181: the PhoneInput card's country picker is a transparent native
    // select laid over the +code (docs/design/components/PhoneInput), so a
    // phone opens its own picker; what shows is the styled +code.
    'packages/ui/src/phone-input.tsx',
  ];

  const relative = (f: string) => path.relative(ROOT, f).split(path.sep).join('/');

  it('scans the product code', () => {
    expect(product.length).toBeGreaterThan(200);
  });

  it('sets no fixed text size below 13px', () => {
    expect(product.filter((f) => TOO_SMALL.test(readFileSync(f, 'utf8'))).map(relative)).toEqual([]);
  });

  it('the size scanner catches what it is meant to catch', () => {
    for (const bad of ['text-[10px]', 'text-[12.5px]', 'text-[0.75rem]', 'text-[0.6875rem]', 'text-[.75rem]']) {
      expect(TOO_SMALL.test(bad)).toBe(true);
    }
    for (const good of ['text-[13px]', 'text-[0.8125rem]', 'text-[0.9375rem]', 'text-xs', 'text-[15px]']) {
      expect(TOO_SMALL.test(good)).toBe(false);
    }
  });

  it('holds native selects only in the files named, and each named file still has one', () => {
    const found = product.filter((f) => NATIVE_SELECT.test(readFileSync(f, 'utf8'))).map(relative).sort();
    expect(found).toEqual([...NATIVE_SELECT_ALLOWED].sort());
  });
});

/**
 * Spacing around dividers (04-layout). Tailwind v4 puts `space-y-*`'s gap and
 * `divide-y`'s line both on the bottom of each child, so together they draw the
 * line straight under a group's last control: a button at the end of a group
 * sits on the line. Use `stack-divided-*` (globals.css), which keeps the gap on
 * both sides of the line.
 */
describe('dividers keep their spacing', () => {
  const product = [
    ...walk(path.join(ROOT, 'web', 'app')),
    ...walk(path.join(ROOT, 'web', 'components')),
    ...walk(path.join(ROOT, 'packages', 'ui', 'src')),
    ...walk(path.join(ROOT, 'packages', 'features', 'src')),
    ...walk(path.join(ROOT, 'plugins')),
  ].filter((f) => f.endsWith('.tsx'));

  // One class string (quotes or backticks) holding both.
  const SPACE_AND_DIVIDE = /["'`][^"'`]*(?:\bspace-y-[\w.[\]]+\b[^"'`]*\bdivide-y\b|\bdivide-y\b[^"'`]*\bspace-y-[\w.[\]]+)[^"'`]*["'`]/;

  it('scans the product code', () => {
    expect(product.length).toBeGreaterThan(200);
  });

  it('never puts space-y and divide-y on one element', () => {
    const hits = product
      .filter((f) => SPACE_AND_DIVIDE.test(readFileSync(f, 'utf8')))
      .map((f) => path.relative(ROOT, f).split(path.sep).join('/'));
    expect(hits).toEqual([]);
  });

  it('the scanner catches what it is meant to catch', () => {
    expect(SPACE_AND_DIVIDE.test('className="space-y-6 divide-y divide-border"')).toBe(true);
    expect(SPACE_AND_DIVIDE.test("cn('divide-y', 'space-y-4')")).toBe(false);
    expect(SPACE_AND_DIVIDE.test('className="divide-y divide-border space-y-2"')).toBe(true);
    expect(SPACE_AND_DIVIDE.test('className="stack-divided-6"')).toBe(false);
    expect(SPACE_AND_DIVIDE.test('className="divide-y divide-border"')).toBe(false);
  });
});
