// What the guide walks share: the commands and code are read from the pages
// themselves, so a page and its check can't drift apart (WHIT-1912, WHIT-1992).
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const root = join(dirname(fileURLToPath(import.meta.url)), '..');
/** A page's text. The README is at the root; every other page is in docs/wiki. */
const page = (file) => readFileSync(file === 'README.md' ? join(root, file) : join(root, 'docs', 'wiki', file), 'utf8').replaceAll('\r\n', '\n');

const started = Date.now();
export const step = (name) => console.log(`\n=== ${Math.round((Date.now() - started) / 1000)}s  ${name}`);
export const check = (ok, what) => {
  if (!ok) throw new Error(`Failed: ${what}`);
  console.log(`ok  ${what}`);
};

/** The code blocks under one heading, each as its lines without comments; of one language if named. */
export function blocks(file, heading, language) {
  const lines = page(file).split('\n');
  const start = lines.indexOf(heading);
  if (start < 0) throw new Error(`${file} has no heading "${heading}"`);
  const found = [];
  let block = null;
  let wanted = false;
  for (const line of lines.slice(start + 1)) {
    if (line.trim().startsWith('```')) {
      if (block && wanted) found.push(block);
      wanted = !language || line.trim() === `\`\`\`${language}`;
      block = block ? null : [];
    } else if (block) {
      if (line.trim() && !line.startsWith('#')) block.push(line.trim());
    } else if (/^#{1,6} /.test(line)) break;
  }
  return found;
}

/** The first code block of a language after a sentence, exactly as the page has it. */
export function code(file, after, language) {
  const text = page(file);
  const start = text.indexOf(after);
  if (start < 0) throw new Error(`${file} no longer says "${after}"`);
  const block = text.slice(start).match(new RegExp(`^\`\`\`${language}\\n(.*?)^\`\`\``, 'ms'));
  if (!block) throw new Error(`${file} has no ${language} after "${after}"`);
  return block[1];
}

/** Fails when a page stops saying something this check does on its reader's behalf. */
export function says(file, ...texts) {
  const text = page(file).replace(/\s+/g, ' ');
  for (const wanted of texts) if (!text.includes(wanted)) throw new Error(`${file} no longer says "${wanted}"`);
}

/** Every block a reader copies, for comparing a page with its translation. */
export const copied = (file) => [...page(file).matchAll(/^ *```(bash|powershell|php|yaml)\n(.*?)^ *```/gms)]
  .map(([, language, text]) => `${language}\n${text.replace(/^ +/gm, '')}`);

/** One command of a guide at a time, as the guide asks, with nothing to read on stdin. */
export function follow(commands, cwd) {
  check(commands?.length > 0, 'the guide has the commands');
  let printed = '';
  for (const command of commands.join('\n').replace(/\\\n/g, '').split('\n')) {
    console.log(`$ ${command}`);
    const run = spawnSync('bash', ['-c', command], { cwd, encoding: 'utf8', maxBuffer: 2 ** 28, stdio: ['ignore', 'pipe', 'inherit'] });
    process.stdout.write((run.stdout ?? '').replace(/[^\n]$/, '$&\n'));
    if (run.status !== 0) throw new Error(`The guide's command failed: ${command}`);
    printed += run.stdout;
  }
  return printed;
}

/** Run browser steps; on a failure keep a picture of the screen. */
export async function inBrowser(work, steps) {
  const { chromium } = createRequire(join(work, 'x.js'))('playwright-core');
  const browser = await chromium.launch({ channel: 'chrome' });
  const page = await browser.newPage({ locale: 'en-US', viewport: { width: 1280, height: 900 } });
  page.setDefaultTimeout(30_000);
  try {
    await steps(page);
  } catch (error) {
    await page.screenshot({ path: join(work, 'failed.png') });
    console.log(`Was on ${page.url()}, which said:\n${(await page.locator('body').innerText()).slice(0, 1500)}`);
    throw error;
  } finally {
    await browser.close();
  }
}

/** Signs in. `open` is the workspace to choose when sign-in asks for one. */
export async function signIn(page, site, email, password, open) {
  await page.goto(`${site}/login`, { timeout: 120_000 });
  await page.locator('input[type=email]').first().fill(email);
  if (!(await page.locator('input[type=password]').count())) await page.keyboard.press('Enter');
  await page.locator('input[type=password]').first().fill(password);
  await page.keyboard.press('Enter');
  if (open) await page.getByRole('button', { name: open }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 120_000 });
}

/** The short setup after an install's first sign-in, with its defaults. */
export async function finishSetup(page) {
  await page.waitForURL('**/onboarding**');
  const next = page.getByRole('button', { name: /^(Get started|Next|Continue|Save|Finish|Skip|Done|Complete)/i });
  for (let i = 0; i < 12 && page.url().includes('/onboarding'); i++) {
    await next.last().click();
    await page.waitForTimeout(2000);
  }
  check(!page.url().includes('/onboarding'), 'the setup can be finished with its defaults');
}

/** Makes the first workspace, as Whity-CLI.md says under "After you sign in". */
export async function firstWorkspace(page, site, workspace) {
  const setting = 'People create their own workspaces';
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
}

/** The first owner's password, from the .env file of an install. */
export const ownerPassword = (folder) =>
  readFileSync(join(folder, '.env'), 'utf8').match(/^INITIAL_SYSTEM_ADMIN_PASSWORD=(.*)$/m)[1].trim().replace(/^(["'])(.*)\1$/, '$2');
