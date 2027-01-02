import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  artCss,
  artIn,
  bridgeCss,
  compileSkin,
  contrast,
  defineSkin,
  emptyArtCss,
  iconCss,
  skinCss,
  skinFromColour,
  skinFromLogo,
  skinJson,
  themeFromCssVariables,
  themeFromDesignTokens,
  validateSkin,
  type Picture,
  type Skin,
} from '#skin/index';
import { expectGoodSkin } from '#skin/testing';

const root = new URL('../../../', import.meta.url);
const folders = { fernlight: 'examples/skins/fernlight/', aldermoor: 'examples/skins/aldermoor/', quillhouse: 'examples/skins/quillhouse/', sunnyside: 'examples/skins/sunnyside/', comet: 'examples/plugins/CometSkin/skin/' };
const load = (name: keyof typeof folders): Skin => JSON.parse(readFileSync(new URL(`${folders[name]}skin.json`, root), 'utf8'));

/*
 * One answer from both engines. This writes nothing: `UPDATE_FIXTURES=1`
 * rewrites the file, and tests/Unit/Core/Skin/SkinCompilerTest.php compiles
 * the same skins in PHP against it.
 */
test('the samples compile to the shared fixture', () => {
  const file = new URL('tests/fixtures/skin/compiled.json', root);
  const now = Object.fromEntries(
    (Object.keys(folders) as (keyof typeof folders)[]).map((name) => {
      const { payload, theme } = compileSkin(load(name), { assetUrl: (path) => `/api/v1/skins/${load(name).id}/${path.slice(7)}?v=${load(name).version}` });
      return [name, { payload, light: theme.light, dark: theme.dark, vars: theme.vars }];
    }),
  );
  if (process.env.UPDATE_FIXTURES === '1') writeFileSync(file, `${JSON.stringify(now, null, 2)}\n`);
  assert.deepEqual(JSON.parse(JSON.stringify(now)), JSON.parse(readFileSync(file, 'utf8')));
});

test('a file written by the PHP builder is byte for byte what defineSkin writes', () => {
  const text = readFileSync(new URL(`${folders.aldermoor}skin.json`, root), 'utf8');
  const { $schema: _, schemaVersion: __, ...input } = JSON.parse(text);
  assert.equal(skinJson(defineSkin(input)), text);
});

for (const name of Object.keys(folders) as (keyof typeof folders)[]) {
  test(`${name} passes the check a plugin's own test would run`, () => {
    expectGoodSkin(load(name), { hasAsset: (path) => existsSync(fileURLToPath(new URL(folders[name] + path, root))), allowChanged: 8 });
  });
}

for (const colour of ['#ffdd00', '#ff5a1f', '#00e5ff', '#101010', '#fafafa', '#777777', '#7a00ff', '#00aa44']) {
  test(`one colour (${colour}) makes a skin that is good to use, with the colour kept exactly`, () => {
    for (const personality of ['calm', 'bold', 'formal', 'friendly'] as const) {
      const skin = defineSkin(skinFromColour(colour, { id: 'orbit.one', name: { en: 'Orbit' }, personality }));
      const report = validateSkin(skin);
      assert.equal(report.issues.filter((issue) => issue.level === 'error').length, 0, JSON.stringify(report.issues));
      const { colours } = compileSkin(skin);
      for (const mode of ['light', 'dark'] as const) {
        assert.equal(colours[mode].brand, colour);
        assert.ok(contrast(colours[mode]['brand-surface'], colours[mode]['brand-foreground']) >= 4.5, `${mode} brand-surface`);
        for (const ground of ['background', 'card']) assert.ok(contrast(colours[mode].link, colours[mode][ground]) >= 4.5, `${mode} link on ${ground}`);
      }
    }
  });
}

test('a logo gives its main colour', () => {
  const svg = '<svg><rect fill="#fff"/><path fill="#1b5e8c"/><path fill="#1b5e8c"/><path fill="#222"/></svg>';
  assert.equal(skinFromLogo(svg, { id: 'orbit.logo', name: { en: 'Orbit' } }).brand?.colour, '#1b5e8c');
});

test('a wrong value says where, why and how to fix it', () => {
  const skin = { ...load('fernlight'), components: { button: 'tonl' } } as unknown as Skin;
  const [issue] = validateSkin(skin).issues;
  assert.equal(issue.level, 'error');
  assert.equal(issue.path, 'components.button');
  assert.match(issue.fix, /tonal/);
});

test('a missing file is an error at the place that names it', () => {
  const report = validateSkin(load('fernlight'), { hasAsset: (path) => path !== 'assets/empty.svg' });
  assert.ok(!report.ok);
  assert.ok(report.issues.some((issue) => issue.path === 'art.empty' && issue.level === 'error'));
});

test('CSS variables and design tokens import, and what has no place is listed', () => {
  const css = themeFromCssVariables(':root{--primary:#1b5e8c;--background:#ffffff;--wobble:3px}');
  assert.equal(css.theme.colour?.overrides?.light?.primary ?? css.theme.colour?.seeds?.primary, '#1b5e8c');
  assert.ok(css.left.some((name) => name.includes('wobble')));
  const w3c = themeFromDesignTokens({ color: { $type: 'color', primary: { $value: '#1b5e8c' }, strange: { $value: '#123456' } } });
  assert.equal(w3c.theme.colour?.overrides?.light?.primary ?? w3c.theme.colour?.seeds?.primary, '#1b5e8c');
  assert.ok(w3c.left.length > 0);
});

test('extends takes one step: objects merge and lists replace', () => {
  const base = load('fernlight');
  const child = defineSkin({ id: 'fernlight.north', version: '1.0.0', name: { en: 'Fernlight North' }, extends: base.id, components: { button: 'filled' } });
  const { payload } = compileSkin(child, { base });
  assert.equal(payload.attributes.button, 'filled');
  assert.equal(payload.attributes.table, 'cards');
  assert.equal(payload.fonts.length, base.fonts?.length);
});

test('text can never leave the style sheet it is written into', () => {
  const skin = load('comet');
  const css = skinCss(compileSkin(skin));
  assert.ok(!css.includes('</'));
  assert.match(bridgeCss('.their-kit', { '--accent': 'primary' }), /\.their-kit\s*\{[^}]*--accent:\s*var\(--primary\)/);
});

test("an unknown colour, a weak chart and quiet text are named, and nothing is changed (WHIT-2201)", () => {
  const skin = defineSkin({
    id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit', ar: 'أوربت' },
    theme: { colour: { overrides: { light: { 'sidebar-forground': '#112233', 'chart-3': '#ffe08a', muted: '#9a9a9a' } } } },
  } as unknown as Skin);
  const { ok, issues, resolved } = validateSkin(skin);
  assert.ok(ok);
  const found = (code: string) => issues.filter((issue) => issue.code === code).map((issue) => issue.path);
  assert.deepEqual(found('unknown-role'), ['theme.colour.overrides.light.sidebar-forground']);
  assert.equal(issues.find((issue) => issue.code === 'unknown-role')?.fix, 'Did you mean "sidebar-foreground"?');
  assert.deepEqual(found('chart-contrast'), ['theme.colour.overrides.light.chart-3']);
  assert.ok(found('contrast-kept').includes('theme.colour.overrides.light.muted-foreground'));
  assert.equal(resolved?.colours.light['chart-3'], '#ffe08a');
  // Whity's own chart colours are not the skin's to fix.
  const plain = validateSkin(defineSkin({ id: 'orbit.two', version: '1.0.0', name: { en: 'Orbit', ar: 'أوربت' } }));
  assert.deepEqual(plain.issues.filter((issue) => issue.code === 'chart-contrast'), []);
});

test('menu entries and texts that do not exist are named, with the nearest one', () => {
  const skin = defineSkin({
    ...skinFromColour('#1b5e8c', { id: 'orbit.one', name: { en: 'Orbit', ar: 'أوربت' } }),
    shell: { menus: [{ roles: ['*'], items: [{ id: 'contacts' }, { id: 'plugin-orbit-tours' }, { id: 'documentLibrary' }] }] },
    words: { strings: { 'admin:contacts.titel': { en: 'Guests', ar: 'الضيوف' }, 'chat:other': { en: 'Hello', ar: 'أهلا' } } },
  });
  const report = validateSkin(skin, { texts: { 'admin:contacts.title': 'Contacts' } });
  assert.equal(report.ok, true);
  assert.deepEqual(
    report.issues.filter((i) => i.level === 'warning').map((i) => [i.code, i.path]),
    [['unknown-menu-id', 'shell.menus[0].items[2].id'], ['unknown-text', 'words.strings.admin:contacts.titel']]
  );
});

const TWO_LOGOS = { light: 'assets/logo.svg', dark: 'assets/logo-dark.svg', ar: { light: 'assets/logo-ar.svg' } };

test("a brand's own ink, label and bold headings (SDK 1.253)", () => {
  const skin: Skin = { schemaVersion: 1, id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit' }, brand: { colour: '#0c95d4', ink: '#032230' } };
  const light = (more: Partial<Skin>) => compileSkin({ ...skin, ...more }).theme.light;
  assert.deepEqual([light({}).ink, light({})['brand-foreground']], ['#032230', '#032230']);
  assert.equal(light({ brand: { colour: '#123456', ink: '#032230' } })['brand-foreground'], '#ffffff');
  const pale = light({ brand: { colour: '#0c95d4', ink: '#88aabb' } }).ink;
  assert.ok(contrast(pale, '#ffffff') >= 7, pale);

  const own = (hex: `#${string}`) => ({ theme: { colour: { overrides: { light: { 'brand-foreground': hex } } } } });
  assert.equal(light(own('#001018'))['brand-foreground'], '#001018');
  assert.equal(light(own('#ffffff'))['brand-foreground'], '#032230');
  assert.ok(validateSkin({ ...skin, ...own('#ffffff') }).issues.some((issue) => issue.path === 'theme.colour.overrides.light.brand-foreground'));

  const fonts = (weight: 600 | 700): Partial<Skin> => ({
    fonts: [{ id: 'own', family: 'Own', scripts: ['latin'], files: [{ path: 'assets/own.woff2', weight }], licence: { id: 'OFL-1.1', file: 'assets/own.txt' } }],
    typography: { heading: { latin: 'skin:own' } },
  });
  const bold = compileSkin({ ...skin, ...fonts(700) });
  assert.equal(bold.payload.attributes['heading-weight'], 'bold');
  assert.match(skinCss(bold), /font-weight:400 700/);
  assert.equal(compileSkin({ ...skin, ...fonts(600) }).payload.attributes['heading-weight'], 'standard');
  assert.equal(compileSkin({ ...skin, typography: { headingWeight: 600 } }).payload.attributes['heading-weight'], '600');
  assert.equal(validateSkin({ ...skin, ...fonts(700) }).ok, true);
});

test('icons, labels, weights, a marked title and the new shapes (SDK 1.257)', () => {
  const heavy = { id: 'heavy', family: 'Heavy', scripts: ['latin', 'arabic'], files: [{ path: 'assets/h8.woff2', weight: 800 }, { path: 'assets/h9.woff2', weight: 900 }], licence: { id: 'OFL-1.1', file: 'assets/heavy.txt' } } as const;
  const own = { latin: 'skin:heavy', arabic: 'skin:heavy' } as const;
  const skin = defineSkin({
    id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit', ar: 'أوربت' }, brand: { colour: '#0c95d4', ink: '#032230' },
    theme: { colour: { overrides: { light: { highlighter: '#0ce466', 'on-highlighter': '#032230' } } } },
    fonts: [heavy],
    typography: { heading: own, labels: own, headingWeight: 900, labelWeight: 800, headingMark: 'marker' },
    icons: { weight: 'bold', container: 'circle', open: 'filled', files: { home: 'assets/home.svg' } },
    components: { stat: 'circle', step: 'ring', navigation: 'icon' },
  });
  const { payload, theme } = compileSkin(skin);
  const { attributes: a } = payload;
  assert.deepEqual([a['heading-weight'], a['label-weight'], a['heading-mark'], a['icon-weight'], a['icon-container'], a['icon-ends'], a.stat, a.tab], ['900', '800', 'marker', 'bold', 'circle', 'round', 'circle', 'line']);
  assert.match(theme.vars['font-label'], /^var\(--font-skin-heavy\), /);
  assert.deepEqual(payload.icons, { home: 'assets/home.svg' });
  assert.match(iconCss(payload.icons), /data-icon="home".*mask:url\("assets\/home\.svg"\)/);
  assert.equal(iconCss({ 'x"]{}': 'assets/home.svg', home: 'a") ; x' }), '');

  // Letters that can't be read half on the mark stand wholly on it.
  assert.equal(compileSkin({ ...skin, theme: { colour: { overrides: { light: { highlighter: '#10384a', 'on-highlighter': '#ffffff' } } } } }).payload.attributes['heading-mark'], 'block');

  // A weight no file has would be drawn as a smeared fake.
  const issue = (input: unknown) => validateSkin(input).issues.filter((i) => i.level === 'error').map((i) => [i.code, i.path]);
  assert.deepEqual(issue(skin), []);
  assert.deepEqual(issue({ ...skin, typography: { headingWeight: 900 } }), [['font-weight', 'typography.headingWeight']]);
  assert.deepEqual(issue({ ...skin, typography: { ...skin.typography, labelWeight: 700 } }), [['font-weight', 'typography.labelWeight']]);
  assert.deepEqual(issue({ ...skin, icons: { files: { home: 'assets/home.png' } } }), [['icon-file', 'icons.files.home']]);
  assert.ok(validateSkin(skin, { hasAsset: () => false }).issues.some((i) => i.path === 'icons.files.home'));
});

test('a picture has a version for a language, else the default, and light where there is no dark', () => {
  const skin = defineSkin({ id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit', ar: 'أوربت' }, brand: { colour: '#1b5e8c', logo: TWO_LOGOS }, art: { empty: { light: 'assets/empty.svg', ar: { light: 'assets/empty-ar.svg' } } } });
  const { payload } = compileSkin(skin, { assetUrl: (path) => `/${path}` });
  assert.deepEqual(artIn(payload.brand.logo, 'ar'), { light: '/assets/logo-ar.svg', dark: null });
  for (const other of ['en', 'fr', null]) assert.deepEqual(artIn(payload.brand.logo, other), { light: '/assets/logo.svg', dark: '/assets/logo-dark.svg' });
  assert.equal(artIn(payload.brand.mark, 'ar'), null);
  assert.equal(emptyArtCss(payload.art.empty), ':root{--skin-empty-art:url("/assets/empty.svg")}:root:lang(ar){--skin-empty-art:url("/assets/empty-ar.svg")}');

  const missing = validateSkin(skin, { hasAsset: (path) => path !== 'assets/logo-ar.svg' });
  assert.deepEqual(missing.issues.filter((i) => i.level === 'error').map((i) => i.path), ['brand.logo.ar.light']);
  const warned = validateSkin(skin, { hasAsset: () => true });
  assert.ok(warned.ok);
  assert.deepEqual(warned.issues.filter((i) => i.level === 'warning').map((i) => [i.code, i.path]), [['no-dark-version', 'brand.logo.ar.dark']]);
});

test('one logo for both alphabets is pointed out until the skin says it is meant', () => {
  const made = (logo: Picture) => validateSkin(defineSkin({ id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit', ar: 'أوربت' }, brand: { colour: '#1b5e8c', logo } })).issues.map((i) => i.code);
  assert.ok(made({ light: 'assets/logo.svg' }).includes('one-language-logo'));
  assert.ok(!made({ light: 'assets/logo.svg', ar: { light: 'assets/logo.svg' } }).includes('one-language-logo'));
});

test('a wrong file in a picture is named, not the picture', () => {
  const skin = defineSkin({ id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit' }, art: { empty: { light: 'assets/empty.svg', ar: { light: 'https://example.com/a.svg' } } } });
  assert.equal(validateSkin(skin).issues[0].path, 'art.empty.ar.light');
});

test("a child skin's logo replaces its base's whole, with its dark and Arabic files", () => {
  const base = defineSkin({ id: 'orbit.base', version: '1.0.0', name: { en: 'Orbit' }, brand: { logo: TWO_LOGOS } });
  const child = defineSkin({ id: 'orbit.child', version: '1.0.0', name: { en: 'Orbit' }, extends: 'orbit.base', brand: { logo: { light: 'assets/own.svg' } } });
  assert.deepEqual(compileSkin(child, { base }).payload.brand.logo, { light: 'assets/own.svg', dark: null });
});

test('a value of the wrong form is answered with the right one', () => {
  const wrong = { schemaVersion: 1, id: 'orbit.brand', version: '1.0.0', name: 'Orbit', brand: { loader: 'assets/loader.svg' }, fonts: [{ id: 'a', family: 'A', scripts: ['latin'], files: 'a.woff2', licence: { id: 'OFL-1.1' } }], theme: { colour: { exactSeeds: 'yes' } } };
  const fix = Object.fromEntries(validateSkin(wrong as unknown as Skin).issues.map((issue) => [issue.path, issue.fix]));
  assert.match(fix.name, /\{ "en": "…", "ar": "…" \}/);
  assert.match(fix['brand.loader'], /\{ "light": "assets\/…", "dark": "assets\/…" \}/);
  assert.match(fix['fonts[0].files'], /\[\{ "path": "assets\/…", "weight": 300, "script": "latin" \}\]/);
  assert.match(fix['theme.colour.exactSeeds'], /true or false/);
});

test('the guide lists every choice of every key', () => {
  const guide = readFileSync(new URL('docs/wiki/Brand-Your-Product.md', root), 'utf8');
  const schema = JSON.parse(readFileSync(new URL('packages/plugin-sdk/src/skin/skin.schema.json', root), 'utf8'));
  const real = (node: { $ref?: string }) => (node.$ref ? schema.$defs[node.$ref.slice(8)] : node);
  for (const group of ['components', 'typography', 'icons', 'shell', 'signIn']) {
    for (const [key, node] of Object.entries<{ $ref?: string }>(real(schema.properties[group]).properties)) {
      const choices: unknown[] | undefined = real(node).enum;
      if (choices) assert.ok(guide.includes(`| \`${group}.${key}\` | ${choices.map((choice) => `\`${choice}\``).join(', ')}`), `${group}.${key}: ${choices.join(', ')}`);
    }
  }
});

test("the app's icon, the standalone logo, a loader and drawings (SDK 1.256)", () => {
  const icon = { app: 'assets/icon.png', maskable: 'assets/icon-maskable.png' };
  const base = defineSkin({
    id: 'orbit.base',
    version: '1.0.0',
    name: { en: 'Orbit' },
    brand: { colour: '#1b5e8c', logo: TWO_LOGOS, mark: { light: 'assets/mark.svg' }, standalone: { light: 'assets/full.svg', ar: { light: 'assets/full-ar.svg' } }, icon, loader: { light: 'assets/loader.svg', dark: 'assets/loader-dark.svg' } },
    art: { error: 'assets/error.svg', home: { light: 'assets/home.svg' } },
  });
  const { brand, art } = compileSkin(base).payload;
  assert.deepEqual(brand.icon, { ...icon, tab: null });
  assert.deepEqual(artIn(brand.standalone, 'ar'), { light: 'assets/full-ar.svg', dark: null });
  assert.deepEqual([art.empty, art.error, art.home], [null, { light: 'assets/error.svg', dark: null }, { light: 'assets/home.svg', dark: null }]);
  assert.equal(artCss('loader', brand.loader), ':root{--skin-loader:url("assets/loader.svg")}:root.dark{--skin-loader:url("assets/loader-dark.svg")}');

  const lost = validateSkin(base, { hasAsset: () => false }).issues.map((issue) => issue.path);
  for (const path of ['brand.icon.app', 'brand.icon.maskable', 'brand.standalone.ar.light', 'brand.loader.dark', 'art.error', 'art.home.light']) assert.ok(lost.includes(path), path);
  const wrong = validateSkin({ ...base, brand: { ...base.brand, icon: { app: 'assets/icon.webp' } } }).issues[0];
  assert.deepEqual([wrong.code, wrong.path], ['icon-file', 'brand.icon.app']);

  // A child with its own logo and mark is not signed in to, or installed, as its base.
  const child = (own: Skin['brand']) => compileSkin(defineSkin({ id: 'orbit.child', version: '1.0.0', name: { en: 'Orbit' }, extends: 'orbit.base', brand: own }), { base }).payload.brand;
  assert.deepEqual([child({ colour: '#123456' }).standalone?.light, child({ colour: '#123456' }).icon?.app], ['assets/full.svg', 'assets/icon.png']);
  const own = child({ logo: { light: 'assets/own.svg' }, mark: { light: 'assets/own-mark.svg' } });
  assert.deepEqual([own.standalone, own.icon], [null, null]);
  assert.deepEqual(child({ icon: { app: 'assets/own.png' } }).icon, { app: 'assets/own.png', maskable: null, tab: null });
});

// SDK 1.299: the same cases as tests/Unit/Core/Skin/SkinCompilerTest.php.
test("a featured card's button takes the brand's colour only where it shows on the card", () => {
  const blush = { highlighter: '#f5d0d6', 'on-highlighter': '#032230' } as const;
  const look = (components: Skin['components']) =>
    compileSkin(defineSkin({
      id: 'orbit.one', version: '1.0.0', name: { en: 'Orbit' }, brand: { colour: '#0c95d4', ink: '#032230' },
      theme: { colour: { overrides: { light: blush, dark: blush } } }, components,
    })).payload.attributes.action;
  assert.equal(look({}), 'plain');
  assert.equal(look({ featured: 'ink', action: 'highlighter' }), 'highlighter');
  assert.equal(look({ featured: 'tint', action: 'highlighter' }), 'plain');
  assert.equal(look({ featured: 'brand', action: 'brand' }), 'plain');
});
