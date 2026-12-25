// Follows the public guides as someone installing Whity for the first time would,
// and fails when a step no longer works (WHIT-1912): install the previous release,
// sign in, make the first workspace, back up, update, then restore into an empty
// server. The backup, restore and clean-up commands are read from the guides
// themselves, so the guide and this check can't drift apart.
//
//   node scripts/guide-walk.mjs <previous release> <latest release>
//
// Needs Docker, Node 20, Google Chrome, `playwright-core` (NODE_PATH or beside
// the current folder) and `whity` on the PATH. It makes its installs in the
// current folder and removes only those.
import { execFileSync, spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [previous, latest] = process.argv.slice(2);
if (![previous, latest].every((v) => /^v\d+(\.\d+)+$/.test(v ?? ''))) throw new Error('Usage: guide-walk.mjs <previous release> <latest release>');

const wiki = join(dirname(fileURLToPath(import.meta.url)), '..', 'docs', 'wiki');
const work = process.cwd();
const first = join(work, 'whity');
const second = join(work, 'new-server');
const site = 'http://localhost:3100';
const owner = 'owner@example.com';
const setting = 'People create their own workspaces';
const workspace = 'Example Clinic';

const started = Date.now();
const step = (name) => console.log(`\n=== ${Math.round((Date.now() - started) / 1000)}s  ${name}`);
const check = (ok, what) => {
  if (!ok) throw new Error(`Failed: ${what}`);
  console.log(`ok  ${what}`);
};

/** The code blocks under one heading of a guide, each as its lines without comments. */
function blocks(file, heading) {
  const lines = readFileSync(join(wiki, file), 'utf8').split(/\r?\n/);
  const start = lines.indexOf(heading);
  if (start < 0) throw new Error(`${file} has no heading "${heading}"`);
  const found = [];
  let block = null;
  for (const line of lines.slice(start + 1)) {
    if (line.startsWith('```')) {
      if (block) found.push(block);
      block = block ? null : [];
    } else if (block) {
      if (line.trim() && !line.startsWith('#')) block.push(line.trim());
    } else if (/^#{1,6} /.test(line)) break;
  }
  return found;
}

/** One line of a guide at a time, as the guide asks, with nothing to read on stdin. */
function follow(commands, cwd) {
  check(commands?.length > 0, 'the guide has the commands');
  for (const command of commands) {
    console.log(`$ ${command}`);
    const run = spawnSync('bash', ['-c', command], { cwd, stdio: ['ignore', 'inherit', 'inherit'] });
    if (run.status !== 0) throw new Error(`The guide's command failed: ${command}`);
  }
}

/** The tool itself, without a shell: the versions come from outside. */
function whity(...args) {
  console.log(`$ whity ${args.join(' ')}`);
  if (spawnSync('whity', args, { cwd: work, stdio: ['ignore', 'inherit', 'inherit'] }).status !== 0) throw new Error(`whity ${args[0]} failed`);
}

const compose = (cwd, ...args) =>
  execFileSync('docker', ['compose', ...args], { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const sql = (cwd, query) => compose(cwd, 'exec', '-T', 'postgres', 'psql', '-U', 'whity', '-d', 'whity_core', '-Atc', query);
const health = async () => (await fetch('http://localhost:8100/api/health')).status;

/** Signs the owner in. `open` is the workspace to choose when sign-in asks for one. */
async function signIn(page, cwd, open) {
  const line = readFileSync(join(cwd, '.env'), 'utf8').match(/^INITIAL_SYSTEM_ADMIN_PASSWORD=(.*)$/m);
  const password = line[1].trim().replace(/^(["'])(.*)\1$/, '$2');
  await page.goto(`${site}/login`);
  await page.locator('input[type=email]').first().fill(owner);
  if (!(await page.locator('input[type=password]').count())) await page.keyboard.press('Enter');
  await page.locator('input[type=password]').first().fill(password);
  await page.keyboard.press('Enter');
  if (open) await page.getByRole('button', { name: open }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

/** Run browser steps; on a failure keep a picture of the screen. */
async function inBrowser(cwd, open, steps) {
  const { chromium } = createRequire(join(work, 'x.js'))('playwright-core');
  const browser = await chromium.launch({ channel: 'chrome' });
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  page.setDefaultTimeout(30_000);
  try {
    await signIn(page, cwd, open);
    await steps(page);
  } catch (error) {
    await page.screenshot({ path: join(work, 'failed.png') });
    console.log(`Was on ${page.url()}, which said:\n${(await page.locator('body').innerText()).slice(0, 1500)}`);
    throw error;
  } finally {
    await browser.close();
  }
}

step(`Install ${previous}`);
whity('install', previous, '--dir', './whity', '--url', site, '--email', owner);
check((await health()) === 200, 'the API answers');

step('First sign-in and setup');
await inBrowser(first, null, async (page) => {
  await page.waitForURL('**/onboarding**');
  const next = page.getByRole('button', { name: /^(Get started|Next|Continue|Save|Finish|Skip|Done|Complete)/i });
  for (let i = 0; i < 12 && page.url().includes('/onboarding'); i++) {
    await next.last().click();
    await page.waitForTimeout(2000);
  }
  check(!page.url().includes('/onboarding'), 'the setup can be finished with its defaults');

  step('First workspace');
  await page.goto(`${site}/admin/settings/signup`);
  const toggle = page.getByRole('switch', { name: setting });
  await toggle.click();
  const save = page.getByRole('button', { name: /^Save/ }).first();
  if (await save.isVisible().catch(() => false)) await save.click();
  await page.waitForTimeout(2000);
  await page.reload();
  await toggle.waitFor();
  check((await toggle.getAttribute('aria-checked')) === 'true', `"${setting}" is on`);

  await page.goto(`${site}/workspaces/new`);
  await page.locator('main input:not([type=search])').first().fill(workspace);
  await page.locator('main').getByRole('button', { name: 'Create workspace' }).last().click();
  await page.waitForURL((url) => url.pathname !== '/workspaces/new');
});
const ownsWorkspace = (cwd) => sql(cwd, `SELECT count(*) FROM tenants WHERE name = '${workspace}'`) === '1';
check(ownsWorkspace(first), 'the workspace was made');

step(`Update to ${latest}`);
whity('update', latest, '--dir', './whity');
check((await health()) === 200, 'the API answers after the update');
check(ownsWorkspace(first), 'the workspace is still there');

step('Daily clean-ups');
const cron = blocks('Cron-Operations.md', '## Overview')[0] ?? [];
follow(cron.map((line) => line.replace(/^([\d*]\S*\s+){5}/, '').replace(/^cd \S+ && /, '')), first);

step('Back up');
compose(first, 'exec', '-T', '-u', 'www-data', 'frankenphp', 'sh', '-c', 'echo kept > /app/storage/guide-walk.txt');
follow(blocks('Backups-and-Restore.md', '## Backups of a `whity install`')[0], first);

step('Restore on a new server');
compose(first, 'down', '-v');
mkdirSync(second);
for (const file of ['.env', 'docker-compose.yml']) cpSync(join(first, 'manual-backup', file), join(second, file));
cpSync(join(first, 'manual-backup'), join(second, 'manual-backup'), { recursive: true });
const [database, files] = blocks('Backups-and-Restore.md', '### Put it back');
follow(database, second);
follow(files, second);
check(ownsWorkspace(second), 'the workspace came back');
const kept = compose(second, 'exec', '-T', 'frankenphp', 'stat', '-c', '%U', '/app/storage/guide-walk.txt');
check(kept === 'www-data', 'the uploaded file came back and Whity can write to it');
check((await health()) === 200, 'the API answers after the restore');
await inBrowser(second, workspace, async (page) => {
  await page.goto(`${site}/workspaces`);
  await page.getByText(workspace).first().waitFor();
  check(true, 'the owner can sign in and sees the workspace');
});

step('Everything in the guides worked');
compose(second, 'down', '-v');
