import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { firstError, readable } from '../src/commands/dev.js';
import { main } from '../src/cli.js';
import { namesFor, newProductFiles, recordNames } from '../src/product.js';
import { fakeDeps, indexOfCall } from './support.js';

const SDK = '1.232.0';

/** A network that has the release's SDK version and a product whose list holds `rows`. */
function deps({ rows = [], refuse = false, ...options } = {}) {
  const fake = fakeDeps({ target: '0.2.40', ...options });
  const sent = [];
  const answer = (body, status = 200, headers = {}) => new Response(JSON.stringify(body), { status, headers });
  const network = fake.fetch;
  return {
    ...fake,
    sent,
    fetch: async (url, request = {}) => {
      if (String(url).endsWith('/sdk/composer.json')) return answer({ version: SDK });
      if (String(url).endsWith('/api/v1/login')) return answer({}, 200, { 'set-cookie': 'session=abc; Path=/' });
      if (String(url).includes('/api/v1/learnco/items')) {
        sent.push({ method: request.method, cookie: request.headers.Cookie, body: request.body });
        if (request.method === 'POST') return refuse ? answer({ error: 'No' }, 422) : answer({}, 201);
        return answer({ data: rows });
      }
      if (String(url).endsWith('/admin/x/learnco-items')) {
        sent.push({ method: 'PAGE', cookie: request.headers.Cookie });
        return new Response('<html>');
      }
      return network(url, request);
    },
  };
}

function folder(t) {
  const root = mkdtempSync(join(tmpdir(), 'whity-cli-product-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  return join(root, 'learnco');
}

async function made(t) {
  const dir = folder(t);
  assert.equal(await main(['new', 'Learnco', '--dir', dir, '--whity', 'v0.2.40'], deps()), 0);
  return dir;
}

test('names come from the name people see', () => {
  assert.deepEqual(namesFor('Bright desk'), { name: 'Bright desk', slug: 'bright-desk', table: 'bright_desk', plugin: 'BrightDesk' });
  for (const bad of ['', '2go', 'x', 'مدرسة', 'a'.repeat(40)]) assert.throws(() => namesFor(bad), /can't name a product/);
});

test('a new product has every name filled in', () => {
  const values = { ...namesFor('Bright desk'), ...recordNames('Study plan'), whity: 'v0.2.40', sdk: SDK, sdkMinor: '1.232' };
  const files = new Map(newProductFiles(values).map(([path, text]) => [path.replaceAll('\\', '/'), text]));
  for (const path of ['product.json', '.gitignore', '.github/workflows/tests.yml', 'plugin/BrightDeskPlugin.php', 'plugin/Api/StudyPlansApi.php', 'plugin/web/screens/study-plans.tsx', 'plugin/web/whity-web-extension.tsx']) {
    assert.ok(files.has(path), path);
  }
  for (const [path, text] of files) {
    assert.doesNotMatch(path + text, /\{\{\w+\}\}/, path);
    if (path.endsWith('.json')) JSON.parse(text);
  }
});

test('the names the plugin, screen, theme and product file share agree', async (t) => {
  const dir = await made(t);
  const product = JSON.parse(readFileSync(join(dir, 'product.json'), 'utf8'));
  const plugin = readFileSync(join(dir, 'plugin', `${product.plugin}Plugin.php`), 'utf8');
  const theme = JSON.parse(readFileSync(join(dir, 'plugin/themes/brand.json'), 'utf8'));
  const screen = readFileSync(join(dir, 'plugin/web/whity-web-extension.tsx'), 'utf8');
  const feature = product.home.replace('/admin/x/', '');
  assert.equal(product.theme, theme.id);
  assert.ok(plugin.includes(`'id' => '${feature}'`) && screen.includes(`'${feature}'`));
  assert.ok(plugin.includes("return '^1.232'"));
});

test('the record names the table, API and screen, and no variable', () => {
  assert.deepEqual(recordNames('Study plan'), {
    recordLabel: 'study plan', recordsLabel: 'Study plans', Records: 'StudyPlans', recordsSlug: 'study-plans', recordsTable: 'study_plans',
  });
  assert.equal(recordNames('Category').Records, 'Categories');
  assert.equal(recordNames('Class').Records, 'Classes');
  assert.equal(recordNames('Person/People').recordsTable, 'people');
  for (const bad of ['x', '9 lives', 'a/b/c', "Course'", 'دورة']) assert.throws(() => recordNames(bad), /can't name a record/);

  const values = { ...namesFor('Learnco'), ...recordNames('Class'), whity: 'v0.2.40', sdk: SDK, sdkMinor: '1.232' };
  for (const [path, text] of newProductFiles(values)) assert.doesNotMatch(text, /\bItems?\b/, path);
});

test('new asks for the record on a terminal, and takes Item for an answer left empty', async (t) => {
  for (const [answer, file] of [['Course', 'CoursesApi.php'], ['', 'ItemsApi.php']]) {
    const dir = folder(t);
    await main(['new', 'Learnco', '--dir', dir, '--whity', 'v0.2.40'], { ...deps(), ask: async () => answer });
    assert.ok(existsSync(join(dir, 'plugin/Api', file)), file);
  }
});

test('new refuses a folder with files in it', async (t) => {
  const dir = await made(t);
  const again = deps();
  assert.equal(await main(['new', 'Learnco', '--dir', dir, '--whity', 'v0.2.40'], again), 1);
  assert.match(again.logs.join('\n'), /isn't empty/);
});

test('dev starts the real stack in order and signs in to add the sample data', async (t) => {
  const dir = await made(t);
  const fake = deps();
  assert.equal(await main(['dev', '--dir', dir], fake), 0, fake.logs.join('\n'));
  const order = [' build', 'up -d --wait postgres', 'migrate run', 'whity-cli seed', 'up -d worker'].map((needle) => indexOfCall(fake.calls, needle));
  assert.deepEqual(order, [...order].sort((a, b) => a - b));
  assert.equal(fake.sent.filter(({ method }) => method === 'POST').length, 3);
  assert.ok(fake.sent.every(({ cookie }) => cookie === 'session=abc'));
  assert.equal(fake.sent.at(-1).method, 'PAGE', 'the home page is compiled before saying it is ready');
  assert.match(fake.logs.join('\n'), /Learnco is running\.\n +Open +http:\/\/localhost:3200/);

  const compose = JSON.parse(readFileSync(join(dir, '.whity/docker-compose.json'), 'utf8'));
  assert.equal(compose.name, 'learnco-dev');
  assert.equal(compose.services.app.image, 'ghcr.io/whity-org/whity-core:v0.2.40');
  assert.match(compose.services.web.build.context, /whity-core\.git#v0\.2\.40$/);
  assert.deepEqual(compose.services.web.ports, ['127.0.0.1:3200:3000']);
  assert.equal(readFileSync(join(dir, '.whity/sync.sh'), 'utf8').includes('\r'), false);
});

test('dev keeps its secrets and port, and leaves a list with rows alone', async (t) => {
  const dir = await made(t);
  await main(['dev', '--dir', dir, '--port', '3333'], deps());
  const before = readFileSync(join(dir, '.whity/.env'), 'utf8');
  const fake = { ...deps({ rows: [{ id: 1 }] }), portIsFree: async () => false };
  assert.equal(await main(['dev', '--dir', dir], fake), 0);
  assert.equal(readFileSync(join(dir, '.whity/.env'), 'utf8'), before);
  assert.equal(fake.sent.some(({ method }) => method === 'POST'), false);
});

test('dev --core builds from the checkout', async (t) => {
  const dir = await made(t);
  assert.equal(await main(['dev', '--dir', dir, '--core', dir], deps()), 0);
  const { services } = JSON.parse(readFileSync(join(dir, '.whity/docker-compose.json'), 'utf8'));
  assert.deepEqual(services.app.build, { context: dir, target: 'release' });
  assert.equal(services.web.build.context, dir);
});

test('dev --stop only stops, and --reset is what deletes the data', async (t) => {
  const dir = await made(t);
  const stopped = deps();
  await main(['dev', '--dir', dir, '--stop'], stopped);
  assert.equal(stopped.calls.some((line) => /down|up -d/.test(line)), false);
  const reset = deps();
  await main(['dev', '--dir', dir, '--reset'], reset);
  assert.ok(indexOfCall(reset.calls, 'down --volumes') < indexOfCall(reset.calls, 'migrate run'));
});

test('a syntax error in the plugin stops dev and is shown', async (t) => {
  const dir = await made(t);
  const fake = deps({ fail: { 'migrate run': { code: 0, stderr: "Container x\n[whity dev] Not loaded until it is fixed: PHP Parse error: Unclosed '{'\n" } } });
  assert.equal(await main(['dev', '--dir', dir], fake), 1);
  assert.match(fake.logs.at(-1), /Not loaded until it is fixed: PHP Parse error: Unclosed '\{'$/);
});

test('--logs shows the message, not the JSON around it', () => {
  assert.equal(readable('app-1  | {"level":"info","msg":"[FrankenPHP Worker] Request start"}'), null);
  assert.equal(readable('app-1  | {"level":"error","msg":"PHP Parse error: x"}'), 'app  PHP Parse error: x');
  assert.equal(readable('web-1  |  GET /login 200'), 'web   GET /login 200');
});

test('what dev cannot use is named', async (t) => {
  const nowhere = deps();
  assert.equal(await main(['dev', '--dir', folder(t)], nowhere), 1);
  assert.match(nowhere.logs.join('\n'), /no product\.json/);

  const dir = await made(t);
  const refused = deps({ refuse: true });
  assert.equal(await main(['dev', '--dir', dir], refused), 1);
  assert.match(refused.logs.join('\n'), /but POST \/api\/v1\/learnco\/items answered HTTP 422/);

  writeFileSync(join(dir, 'product.json'), '{ "plugin": "Learnco", }');
  const broken = deps();
  assert.equal(await main(['dev', '--dir', dir], broken), 1);
  assert.match(broken.logs.join('\n'), /product\.json can't be used/);
  assert.ok(existsSync(dir));
});

test('a start that fails shows the first error of the log, with its file', async (t) => {
  const log = 'app-1  | {"level":"info","msg":"ready"}\nweb-1  | \u001b[31m⨯\u001b[0m ./plugins/Learnco/web/screens/items.tsx:3:1\n'
    + "web-1  | Module not found: Can't resolve 'left-pad'\nweb-1  | Module not found: Can't resolve 'left-pad'\n";
  const dir = await made(t);
  const fake = deps({ fail: { '--wait-timeout 420': { code: 1, stderr: 'container learnco-dev-web-1 is unhealthy' }, 'logs --no-color': { code: 0, stdout: log } } });
  assert.equal(await main(['dev', '--dir', dir], fake), 1);
  const said = fake.logs.at(-1);
  assert.match(said, /items\.tsx:3:1\nweb {2}Module not found: Can't resolve 'left-pad'\ncontainer learnco-dev-web-1 is unhealthy/);
  assert.equal(said.match(/Module not found/g).length, 1);
  assert.equal(firstError('web-1  |  GET /login 200\n'), null);
});
