import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { main } from '../src/cli.js';
import { fakeDeps, indexOfCall } from './support.js';

/** Docker, git and a network, with what the plugin's load reports. */
function deps({ problems = [], notes = [], report, ...options } = {}) {
  const stdout = report ?? `noise\nWHITY-CHECK ${JSON.stringify({ problems, notes })}\n`;
  const fake = fakeDeps({ ...options, fail: { '/tmp/check.php': { code: 0, stdout }, ...options.fail } });
  const git = fake.git;
  return {
    ...fake,
    // As git does: no commit to name where nothing was cloned.
    git: async (args, settings) => (settings?.env?.GIT_DIR && !existsSync(settings.env.GIT_DIR) ? { code: 128, stdout: '', stderr: '' } : git(args)),
    fetch: async (url, request) => (String(url).endsWith('/sdk/composer.json')
      ? new Response(JSON.stringify({ version: String(url).includes('v0.2.41') ? '1.240.0' : '1.232.0' }))
      : fake.fetch(url, request)),
  };
}

async function product(t) {
  const root = mkdtempSync(join(tmpdir(), 'whity-cli-check-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const dir = join(root, 'learnco');
  assert.equal(await main(['new', 'Learnco', '--dir', dir, '--whity', 'v0.2.40'], deps()), 0);
  return dir;
}

const text = (dir, file) => readFileSync(join(dir, file), 'utf8');

test('check builds both images on the release and loads the plugin in between', async (t) => {
  const dir = await product(t);
  mkdirSync(join(dir, 'plugin/web/node_modules/x'), { recursive: true });
  const fake = deps({ notes: ['Ignores it.'] });
  assert.equal(await main(['check', '--dir', dir], fake), 0, fake.logs.join('\n'));
  const order = ['--branch v0.2.40', '--tag learnco-app', '/tmp/check.php Learnco', '--tag learnco-web'].map((needle) => indexOfCall(fake.calls, needle));
  assert.deepEqual(order, [...order].sort((a, b) => a - b));
  assert.match(fake.calls[order[1]], /WHITY=ghcr\.io\/whity-org\/whity-core:v0\.2\.40 /);
  assert.match(fake.calls[order[3]], /WHITY_BUILD_COMMIT=a{40} /);
  assert.match(text(dir, '.whity/app.Dockerfile'), /COPY plugin\/ \/app\/plugins\/Learnco\//);
  const screens = join(dir, '.whity/whity-v0.2.40/plugins/Learnco/web');
  assert.ok(existsSync(join(screens, 'whity-web-extension.tsx')) && !existsSync(join(screens, 'node_modules')));
  assert.match(fake.logs.join('\n'), /Ignores it\.[^]*It fits Whity v0\.2\.40\. The images are learnco-app and learnco-web/);

  const again = deps();
  await main(['check', '--dir', dir], again);
  assert.equal(again.calls.some((line) => line.includes('clone')), false, 'a release is fetched once');
});

test('what the release refuses is listed, and nothing more is built or saved', async (t) => {
  const dir = await product(t);
  const fake = deps({ problems: ['Menu entry x is left out: no route', 'Two'] });
  assert.equal(await main(['check', '--dir', dir, '--whity', '0.2.41', '--save'], fake), 1);
  assert.match(fake.logs.at(-1), /doesn't fit Whity v0\.2\.41 yet:\n  - Menu entry x is left out: no route\n  - Two$/);
  assert.equal(fake.calls.some((line) => line.includes('learnco-web')), false);
  assert.equal(JSON.parse(text(dir, 'product.json')).whity, 'v0.2.40');
});

test('a plugin that stops PHP shows what PHP said', async (t) => {
  const dir = await product(t);
  const fake = deps({ report: 'PHP Fatal error: Interface not found' });
  assert.equal(await main(['check', '--dir', dir], fake), 1);
  assert.match(fake.logs.at(-1), /The plugin loads failed\.\nPHP Fatal error: Interface not found/);
});

test('--save moves the release and its plugin SDK, and nothing else', async (t) => {
  const dir = await product(t);
  const before = [text(dir, 'product.json'), text(dir, 'composer.json')];
  assert.equal(await main(['check', '--dir', dir, '--whity', 'v0.2.41', '--save'], deps()), 0);
  assert.equal(text(dir, 'product.json'), before[0].replace('v0.2.40', 'v0.2.41'));
  assert.equal(text(dir, 'composer.json'), before[1].replaceAll('1.232.0', '1.240.0').replace('v0.2.40', 'v0.2.41'));
  assert.equal(await main(['check', '--dir', dir, '--save'], deps()), 2);
});

test('--core builds from the checkout, fetched again each time', async (t) => {
  const dir = await product(t);
  for (let time = 0; time < 2; time += 1) {
    const fake = deps();
    assert.equal(await main(['check', '--dir', dir, '--core', dir], fake), 0, fake.logs.join('\n'));
    assert.match(fake.calls[indexOfCall(fake.calls, 'clone')], /file:\/\/\//);
    assert.ok(indexOfCall(fake.calls, '--target release --tag learnco-whity') < indexOfCall(fake.calls, 'WHITY=learnco-whity'));
  }
});

test('the workflows products run are pinned, and called at a tag only a release moves', async (t) => {
  const dir = await product(t);
  const root = fileURLToPath(new URL('../../../.github/workflows/', import.meta.url));
  for (const [caller, called] of [['images.yml', 'product-images.yml'], ['whity-update.yml', 'product-update.yml']]) {
    assert.ok(text(dir, `.github/workflows/${caller}`).includes(`whity-core/.github/workflows/${called}@product-v1`), caller);
    const workflow = readFileSync(join(root, called), 'utf8');
    const uses = [...workflow.matchAll(/^\s*(?:- )?uses: (.*)$/gm)].map((match) => match[1]);
    assert.ok(uses.length > 1);
    for (const action of uses) assert.match(action, /@[0-9a-f]{40} # v/, `${called}: ${action}`);
    assert.match(workflow, /^permissions: \{\}$/m);
  }
  assert.match(readFileSync(join(root, 'release.yml'), 'utf8'), /HEAD:refs\/tags\/product-v1/);
});

test('the token for private screen libraries is passed by name, never by value', async (t) => {
  const dir = await product(t);
  const fake = { ...deps(), processEnv: { PLUGIN_NPM_TOKEN: 'not-a-real-token' } };
  assert.equal(await main(['check', '--dir', dir], fake), 0);
  assert.ok(indexOfCall(fake.calls, 'id=plugin_npm_token,env=PLUGIN_NPM_TOKEN') > 0);
  assert.equal(fake.calls.some((line) => line.includes('not-a-real-token')), false);
});
