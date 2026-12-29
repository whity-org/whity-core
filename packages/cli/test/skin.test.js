import assert from 'node:assert/strict';
import { once } from 'node:events';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { main } from '../src/cli.js';
import { fixedColours, ignoredBy } from '../src/commands/skin.js';
import { namesFor, newProductFiles, recordNames } from '../src/product.js';
import { validateSkin } from '../src/skin-tools.generated.js';
import { fakeDeps } from './support.js';

const TEXTS = {
  'database/i18n/admin.json': { 'contacts.title': 'Contacts', 'contacts.new': 'New contact' },
  'database/i18n/ar/admin.json': { 'contacts.title': 'جهات الاتصال' },
};

/** A release whose texts are TEXTS; `asked` holds each address read. */
function deps({ offline = false } = {}) {
  const fake = fakeDeps();
  const asked = [];
  return {
    ...fake,
    asked,
    said: () => fake.logs.join('\n'),
    fetch: async (url) => {
      asked.push(String(url));
      if (offline) throw new Error('no network');
      const [, version, path] = /whity-core\/(v[^/]+)\/(.*)$/.exec(String(url)) ?? [];
      const keys = version === 'v0.2.41' ? TEXTS[path] : undefined;
      return new Response(JSON.stringify({ keys }), { status: keys ? 200 : 404 });
    },
  };
}

function product(t) {
  const dir = mkdtempSync(join(tmpdir(), 'whity-cli-skin-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  mkdirSync(join(dir, 'plugin'));
  writeFileSync(join(dir, 'product.json'), JSON.stringify({ name: 'Learnco', plugin: 'Learnco', whity: 'v0.2.41' }));
  return dir;
}

const read = (dir) => JSON.parse(readFileSync(join(dir, 'plugin/skin/skin.json'), 'utf8'));
function change(dir, edit) {
  const skin = read(dir);
  edit(skin);
  writeFileSync(join(dir, 'plugin/skin/skin.json'), JSON.stringify(skin));
}

test('a skin that is there stays, and one beside it is made and named', async (t) => {
  const dir = product(t);
  const d = deps();
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], d);
  const before = read(dir);
  assert.equal(await main(['skin', 'make', '--colour', '#c2410c', '--dir', dir], d), 1);
  assert.deepEqual(read(dir), before);
  assert.match(d.said(), /There is a skin in .* already/);
  assert.equal(await main(['skin', 'make', 'plugin/skin-2', '--colour', '#c2410c', '--dir', dir], d), 0);
  assert.match(d.said(), /"skins": \["skin-2"\]/);
  assert.match(d.said(), /whity skin preview plugin\/skin-2/);
});

test('a preview says when its port is wrong or taken', async (t) => {
  const dir = product(t);
  const d = deps();
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], d);
  assert.equal(await main(['skin', 'preview', '--port', 'abc', '--dir', dir], d), 2);
  const taken = createServer().listen(0, '127.0.0.1');
  t.after(() => taken.close());
  await once(taken, 'listening');
  const { port } = taken.address();
  assert.equal(await main(['skin', 'preview', '--port', String(port), '--dir', dir], d), 1);
  assert.match(d.said(), new RegExp(`Port ${port} is in use`));
});

test('a colour makes a skin that passes its own check', async (t) => {
  const dir = product(t);
  const d = deps();
  assert.equal(await main(['skin', 'make', '--colour', '#1B5E8C', '--dir', dir], d), 0, d.said());
  assert.equal(read(dir).id, 'learnco.brand');
  assert.equal(read(dir).brand.colour, '#1b5e8c');
  assert.equal(await main(['skin', 'check', '--dir', dir], d), 0, d.said());
  assert.equal(await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], d), 1, 'an existing skin is never overwritten');
});

test('a logo gives the colour and is used', async (t) => {
  const dir = product(t);
  const logo = join(dir, 'brand.svg');
  writeFileSync(logo, '<svg xmlns="http://www.w3.org/2000/svg"><path fill="#1b5e8c" d="M0 0h9v9z"/></svg>');
  const d = deps();
  assert.equal(await main(['skin', 'make', '--logo', logo, '--feel', 'formal', '--dir', dir], d), 0, d.said());
  assert.equal(read(dir).brand.logo.light, 'assets/logo.svg');
  assert.equal(read(dir).signIn.layout, 'letterhead');
  assert.ok(existsSync(join(dir, 'plugin/skin/assets/logo.svg')));
  assert.match(d.said(), /brand\.logo\.ar/, 'a logo with letters needs the other alphabet too');
  const checked = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], checked), 0, 'a warning only');
  assert.match(checked.said(), /one file for English and Arabic/);
});

test('what is wrong is named, with what to do', async (t) => {
  const dir = product(t);
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], deps());
  change(dir, (skin) => {
    skin.shell = { menus: [{ roles: ['*'], items: [{ id: 'documentLibrary' }, { id: 'plugin-learnco-courses' }] }] };
    skin.words = { strings: { 'admin:contacts.titel': { en: 'Clients', ar: 'العملاء' }, 'admin:contacts.new': { en: 'New client', ar: 'عميل جديد' } } };
  });
  const d = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], d), 0, 'these are warnings');
  assert.match(d.said(), /no menu entry "documentLibrary".*\n.*Did you mean "document-library"/);
  assert.match(d.said(), /no text "admin:contacts\.titel".*\n.*Did you mean "admin:contacts\.title"/);
  assert.doesNotMatch(d.said(), /plugin-learnco-courses|contacts\.new/);
  assert.deepEqual(d.asked.map((url) => url.split('/').at(-1)), ['admin.json'], 'only the texts it uses are read');

  change(dir, (skin) => { skin.components.button = 'tonl'; });
  const refused = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], refused), 1);
  assert.match(refused.said(), /Did you mean "tonal"/);
});

test('colours written in the screens are listed, since a skin cannot change them', async (t) => {
  const dir = product(t);
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], deps());
  const write = (path, text) => { mkdirSync(join(dir, 'plugin/web', path, '..'), { recursive: true }); writeFileSync(join(dir, 'plugin/web', path), text); };
  write('screens/exam.tsx', '<div className="bg-blue-600 text-white" style={{ color: "#1b5e8c" }} /> // see issue #123 and &#8230;');
  write('screens/list.tsx', '<div className="bg-primary text-primary-foreground border-border" />');
  write('node_modules/kit/index.js', 'color("#ffffff")');
  const d = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], d), 0);
  assert.match(d.said(), /3 colours in 1 of/);
  assert.match(d.said(), /web\/screens\/exam\.tsx {2}3: bg-blue-600, text-white, #1b5e8c/);
});

test('without a network the rest is still checked', async (t) => {
  const dir = product(t);
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], deps());
  change(dir, (skin) => { skin.words = { strings: { 'admin:contacts.new': { en: 'New client', ar: 'عميل جديد' } } }; });
  const d = deps({ offline: true });
  assert.equal(await main(['skin', 'check', '--dir', dir], d), 0);
  assert.match(d.said(), /weren't checked/);
});

test('a text is found by its words in the release the product is on', async (t) => {
  const dir = product(t);
  const d = deps();
  assert.equal(await main(['skin', 'words', 'contacts', '--dir', dir], d), 0, d.said());
  assert.match(d.logs[0], /^admin:contacts\.title\n {4}Contacts/);
  const arabic = deps();
  assert.equal(await main(['skin', 'words', 'جهات', '--dir', dir], arabic), 0, 'Arabic words find it too');
  assert.equal(await main(['skin', 'words', 'zebra', '--dir', dir], deps()), 1);
});

test('skin.ts needs nothing installed', async (t) => {
  if (!('registerHooks' in await import('node:module')) || !process.features.typescript) return t.skip('this Node runs no TypeScript');
  const dir = product(t);
  mkdirSync(join(dir, 'plugin/skin'));
  writeFileSync(join(dir, 'plugin/skin/skin.ts'), "import { defineSkin } from '@whity/plugin-sdk/skin';\nexport default defineSkin({ id: 'learnco.brand', version: '1.0.0', name: { en: 'Learnco', ar: 'ليرنكو' }, brand: { colour: '#1b5e8c' } });\n");
  const d = deps();
  assert.equal(await main(['skin', 'build', '--dir', dir], d), 0, d.said());
  assert.equal(read(dir).schemaVersion, 1);

  // Then the TypeScript changes and nobody builds.
  change(dir, (skin) => { skin.brand.colour = '#0f766e'; });
  const behind = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], behind), 0);
  assert.match(behind.said(), /skin\.json is older than skin\.ts\.\n.*Run whity skin build\./);
  assert.match(behind.said(), /0 errors, 1 warning, /);
});

test('a skin.json edited by hand is the skin, not an old build', async (t) => {
  const dir = product(t);
  await main(['skin', 'make', '--colour', '#1b5e8c', '--dir', dir], deps());
  change(dir, (skin) => { skin.brand.colour = '#0f766e'; });
  const d = deps();
  assert.equal(await main(['skin', 'check', '--dir', dir], d), 0, d.said());
  assert.doesNotMatch(d.said(), /older/);
});

test('a new product gets a skin where the release has them, and a theme before', () => {
  const files = (sdk) => new Map(newProductFiles({ ...namesFor('Bright desk'), ...recordNames('Study plan'), whity: 'v0.2.41', sdk, sdkMinor: '1.242' })
    .map(([path, text]) => [path.replaceAll('\\', '/'), text]));
  const [now, before] = [files('1.242.0'), files('1.232.0')];
  const skin = JSON.parse(now.get('plugin/skin/skin.json'));
  assert.deepEqual(validateSkin(skin).issues.filter((issue) => issue.level !== 'changed'), []);
  assert.equal(JSON.parse(now.get('product.json')).skin, skin.id);
  assert.match(now.get('plugin/BrightDeskPlugin.php'), /PluginSkinsInterface\n\{/);
  assert.doesNotMatch(now.get('plugin/BrightDeskPlugin.php'), /Themes/);
  assert.ok(!now.has('plugin/themes/brand.json') && !before.has('plugin/skin/skin.json'));
  assert.equal(JSON.parse(before.get('product.json')).theme, 'bright-desk.brand');
  assert.match(before.get('plugin/BrightDeskPlugin.php'), /PluginThemesInterface\n\{/);
  for (const [path, text] of [...now, ...before]) assert.doesNotMatch(text, /skins\}\}/, path);
});

test('the skin tools are the SDK as it is now', async (t) => {
  let built;
  try {
    built = await (await import('../scripts/build-skin-tools.mjs')).skinTools();
  } catch (error) {
    if (error.code !== 'ERR_MODULE_NOT_FOUND') throw error;
    return t.skip('esbuild is not installed'); // the publish job; CI checks it
  }
  const kept = readFileSync(new URL('../src/skin-tools.generated.js', import.meta.url), 'utf8').replaceAll('\r\n', '\n');
  assert.ok(kept === built, 'Run: npm run skin-tools --workspace packages/cli');
});

test('what web/.gitignore names is built code, not the product’s own colours', (t) => {
  const dir = mkdtempSync(join(tmpdir(), 'whity-cli-ignored-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  mkdirSync(join(dir, 'app'));
  mkdirSync(join(dir, 'screens'));
  for (const file of ['app/bundle.js', 'screens/items.tsx']) writeFileSync(join(dir, file), "const c = '#ff0000';");
  assert.equal(fixedColours(dir).length, 2);
  writeFileSync(join(dir, '.gitignore'), '# built\n/app/\n');
  assert.deepEqual(fixedColours(dir).map((file) => file.path), ['screens/items.tsx']);

  const ignored = ignoredBy('*.min.js\ndist\n/lib/**/made\n!keep.min.js\n');
  for (const path of ['a.min.js', 'x/a.min.js', 'x/dist/a.ts', 'lib/a/b/made/c.ts', 'lib/made/c.ts']) assert.equal(ignored(path), true, path);
  for (const path of ['a.js', 'x/keep.min.js', 'distance/a.ts', 'x/lib/made/c.ts', 'aminxjs']) assert.equal(ignored(path), false, path);
});
