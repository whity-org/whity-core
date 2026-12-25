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
import { cpSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { blocks, check, finishSetup, follow, inBrowser, ownerPassword, signIn, step } from './guide-pages.mjs';

const [previous, latest] = process.argv.slice(2);
if (![previous, latest].every((v) => /^v\d+(\.\d+)+$/.test(v ?? ''))) throw new Error('Usage: guide-walk.mjs <previous release> <latest release>');

const work = process.cwd();
const first = join(work, 'whity');
const second = join(work, 'new-server');
const site = 'http://localhost:3100';
const owner = 'owner@example.com';
const setting = 'People create their own workspaces';
const workspace = 'Example Clinic';

/** The tool itself, without a shell: the versions come from outside. */
function whity(...args) {
  console.log(`$ whity ${args.join(' ')}`);
  if (spawnSync('whity', args, { cwd: work, stdio: ['ignore', 'inherit', 'inherit'] }).status !== 0) throw new Error(`whity ${args[0]} failed`);
}

const compose = (cwd, ...args) =>
  execFileSync('docker', ['compose', ...args], { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] }).trim();
const sql = (cwd, query) => compose(cwd, 'exec', '-T', 'postgres', 'psql', '-U', 'whity', '-d', 'whity_core', '-Atc', query);
const health = async () => (await fetch('http://localhost:8100/api/health')).status;

step(`Install ${previous}`);
whity('install', previous, '--dir', './whity', '--url', site, '--email', owner);
check((await health()) === 200, 'the API answers');

step('First sign-in and setup');
await inBrowser(work, async (page) => {
  await signIn(page, site, owner, ownerPassword(first));
  await finishSetup(page);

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
await inBrowser(work, async (page) => {
  await signIn(page, site, owner, ownerPassword(second), workspace);
  await page.goto(`${site}/workspaces`);
  await page.getByText(workspace).first().waitFor();
  check(true, 'the owner can sign in and sees the workspace');
});

step('Everything in the guides worked');
compose(second, 'down', '-v');
