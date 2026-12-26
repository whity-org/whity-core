// Opens Whity's pages in a real browser, for scripts/ci-upgrade-rehearsal.sh.
//
//   node ci-upgrade-rehearsal-pages.mjs <name> <sign-in|keep> <all|main>
//
// `keep` goes on with the sign-ins of the step before, so an update that signs
// everybody out fails. A page fails when it isn't answered, shows the error
// page, throws, or asks the API for something that answers 5xx.
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const [name, signIn, which] = process.argv.slice(2);
const { PASSWORD, OUT, PLAYWRIGHT } = process.env;
const { chromium } = createRequire(join(PLAYWRIGHT, 'package.json'))('playwright');
const ORIGIN = 'http://localhost:3100';

const MAIN = ['/dashboard', '/calendar', '/chat', '/contacts', '/tasks', '/money', '/sales/orders', '/inventory',
  '/admin/users', '/admin/roles', '/admin/document-library', '/admin/settings', '/settings/profile'];
const PEOPLE = [
  { who: 'admin', email: 'admin@example.com', pages: which },
  { who: 'user', email: 'user@example.com', pages: 'main' },
  { who: 'operator', email: 'superuser@example.com', pages: which },
];

const routes = await (await fetch(`${ORIGIN}/web-build/routes.json`)).json();
const known = routes.routes
  .filter((r) => r.kind === 'page' && r.area === 'protected' && !r.path.includes(':'))
  .map((r) => r.path);

// The store's list comes from another server, app.whity.dev by default, which may be restarting. When
// that is all a page got wrong, its second try waits a minute (WHIT-2096). It still has to work then.
const OUTSIDE = 'HTTP 502 /api/v1/plugins/store/catalog';

const problems = [];
let opened = 0;
const browser = await chromium.launch();
for (const { who, email, pages } of PEOPLE) {
  const statePath = join(OUT, `.signed-in-${who}.json`);
  const keep = signIn === 'keep';
  const context = await browser.newContext({
    baseURL: ORIGIN,
    viewport: { width: 1280, height: 900 },
    ...(keep && existsSync(statePath) ? { storageState: JSON.parse(readFileSync(statePath, 'utf8')) } : {}),
  });
  if (!keep) {
    const page = await context.newPage();
    // A signed-out page leaves the bodies of two 401s unread, and the browser counts those requests as
    // open for as long as they are `no-store`: it never goes idle. The wait gives the form time to start.
    await page.goto('/login', { waitUntil: 'load' });
    await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(PASSWORD);
    const answer = page.waitForResponse((r) => r.url().includes('/api/v1/login') && r.request().method() === 'POST');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    const status = (await answer).status();
    if (status !== 200) throw new Error(`${name}: ${who} could not sign in (HTTP ${status})`);
    await page.waitForURL((url) => url.pathname !== '/login', { timeout: 45_000 });
    if (who === 'operator') {
      // Else every page of a new installation is the set-up wizard.
      const done = await page.evaluate(async () => (await fetch('/api/v1/instance/complete-setup', {
        method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' },
      })).status);
      if (done >= 400) throw new Error(`${name}: set-up could not be completed (HTTP ${done})`);
    }
    await page.close();
  }

  const list = pages === 'all' ? known : MAIN.filter((path) => known.includes(path));
  const open = async (path, last) => {
    const page = await context.newPage();
    const found = [];
    page.on('pageerror', (error) => found.push(`threw: ${error.message.slice(0, 200)}`));
    page.on('response', (r) => {
      if (r.status() >= 500 && r.url().startsWith(ORIGIN)) found.push(`HTTP ${r.status()} ${new URL(r.url()).pathname}`);
    });
    try {
      const response = await page.goto(path, { waitUntil: 'load', timeout: 30_000 });
      if (!response || response.status() >= 400) found.push(`HTTP ${response?.status()}`);
      await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});
      if (new URL(page.url()).pathname.startsWith('/login')) found.push('asked to sign in');
      // "Loading…" alone is shorter than this.
      await page.waitForFunction(() => document.body.innerText.trim().length >= 20, null, { timeout: 15_000 })
        .catch(() => found.push('is empty'));
      if (await page.getByRole('heading', { name: /Something went wrong/i }).count()) found.push('shows the error page');
    } catch (error) {
      found.push(error.message.split('\n')[0]);
    }
    if (found.length > 0 && last) {
      await page.screenshot({ path: join(OUT, `${name}-${who}${path.replaceAll('/', '_')}.png`) }).catch(() => {});
    }
    await page.close();
    return [...new Set(found)];
  };
  for (const path of list) {
    opened += 1;
    let found = await open(path, false);
    if (found.length === 0) continue;
    // Once more: a busy runner can miss a page. What it missed is still printed.
    console.log(`  ${who} ${path}, first try: ${found.join('; ')}`);
    if (found.every((what) => what === OUTSIDE)) await new Promise((done) => setTimeout(done, 60_000));
    found = await open(path, true);
    if (found.length > 0) problems.push({ who, path, found });
  }
  if (!keep) writeFileSync(statePath, JSON.stringify(await context.storageState()), { mode: 0o600 });
  await context.close();
}
await browser.close();

console.log(`${name}: ${opened} pages opened, ${problems.length} with a problem`);
for (const { who, path, found } of problems) console.log(`  ${who} ${path}: ${found.join('; ')}`);

// What the last release got wrong too is not this upgrade's doing.
// The script that runs this keeps what it prints, in pages-<name>.txt.
const before = new Set(name === 'before' ? [] : [...readFileSync(join(OUT, 'pages-before.txt'), 'utf8').matchAll(/^ {2}(\S+ \S+): /gm)].map((line) => line[1]));
const worse = name === 'before' ? [] : problems.filter((p) => !before.has(`${p.who} ${p.path}`));
if (name === 'before' && problems.some((p) => MAIN.includes(p.path) && p.found.includes('asked to sign in'))) {
  console.error('::error::The last release itself could not be signed in to.');
  process.exit(1);
}
if (worse.length > 0) {
  console.error(`::error::${name}: ${worse.length} page(s) fail that didn't on the last release: ${worse.map((p) => `${p.who} ${p.path}`).join(', ')}`);
  process.exit(1);
}
