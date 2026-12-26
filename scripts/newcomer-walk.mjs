// Follows the pages somebody new to Whity reads first, and fails when a step no
// longer works (WHIT-1992). Every command and code sample comes from the page.
//
//   node scripts/newcomer-walk.mjs readme    README quick start, then steps 1-7 of Plugin-Development.md
//   node scripts/newcomer-walk.mjs install   Whity-CLI.md, answering the installer's questions
//   node scripts/newcomer-walk.mjs product   Build-Your-Product.md, up to starting the images it ships as
//
// With WALK_THIS_CHECKOUT=1 (pull requests) it clones this checkout and installs
// the `whity` command from it. Without it, everything is what a visitor gets.
// Needs Docker, Node 22, Google Chrome and `playwright-core` beside the current
// folder, which should be empty: everything is made in there.
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { mkdirSync, openSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { blocks, check, code, copied, finishSetup, firstWorkspace, follow, inBrowser, ownerPassword, root, says, signIn, step } from './guide-pages.mjs';

const work = process.cwd();
const thisCheckout = process.env.WALK_THIS_CHECKOUT === '1';

const pause = (seconds) => new Promise((done) => setTimeout(done, seconds * 1000));
async function until(what, seconds, ready) {
  for (let i = 0; i < seconds / 2; i++) {
    if (await ready()) return console.log(`ok  ${what}`);
    await pause(2);
  }
  throw new Error(`Waited ${seconds} s and not yet: ${what}`);
}
const answers = async (url, status = 200) => (await fetch(url).catch(() => null))?.status === status;
const the = (text, pattern, what) => {
  const found = text.match(pattern);
  if (!found) throw new Error(`Can't find ${what}`);
  return found.slice(1);
};

/** On a pull request: the same command, with this code in place of the published one. */
function ours(commands) {
  if (!thisCheckout) return commands;
  return commands.map((command) => {
    if (command.includes('npm install -g @whity/cli')) {
      const packed = execFileSync('npm', ['pack', '--silent', join(root, 'packages', 'cli')], { cwd: work, encoding: 'utf8' });
      process.env.WALK_TOOL = join(work, packed.trim().split('\n').pop());
      return command.replace('@whity/cli', '"$WALK_TOOL"');
    }
    process.env.WALK_SOURCE = pathToFileURL(root).href;
    return command.replace(/^git clone https:\S+$/, 'git clone "$WALK_SOURCE" whity-core');
  });
}

// A page and its translation give the same commands, in the same order. The
// Arabic plugin guide holds only the tutorial, so it may leave English blocks out.
function sameInArabic() {
  step('The Arabic pages have the same commands');
  for (const [file, whole] of [['Whity-CLI', true], ['Build-Your-Product', true], ['Plugin-Development', false]]) {
    const [english, arabic] = [copied(`${file}.md`), copied(`${file}-ar.md`)];
    let next = 0;
    for (const block of arabic) {
      const at = english.indexOf(block, next);
      if (at < 0 || (whole && at !== next)) throw new Error(`${file}-ar.md has a block that ${file}.md does not have there:\n${block}`);
      next = at + 1;
    }
    if (arabic.length === 0 || (whole && next !== english.length)) throw new Error(`${file}-ar.md misses:\n${english[next]}`);
    check(true, `${file}: ${arabic.length} blocks`);
  }
}

async function readme() {
  step('README: quick start');
  const [quick] = blocks('README.md', '## Quick start', 'bash');
  const enter = quick.indexOf('cd whity-core');
  const web = quick.at(-1);
  check(enter >= 0 && web.endsWith('npm run dev'), 'the quick start clones, enters the folder and ends with the web app');
  follow(ours(quick.slice(0, enter)), work);
  const core = join(work, 'whity-core');
  follow(quick.slice(enter + 1, -1), core);

  console.log(`$ ${web}`);
  const log = join(work, 'web.log');
  const out = openSync(log, 'w');
  const server = spawn('bash', ['-c', web], { cwd: core, detached: true, stdio: ['ignore', out, out] });
  says('README.md', 'When it says `Ready`, open <http://localhost:3000>');
  try {
    await until('the web app says Ready', 600, () => readFileSync(log, 'utf8').includes('Ready'));
    const [email, password] = the(readFileSync(join(root, 'README.md'), 'utf8'), /sign in as `(\S+)` with the password `(\S+)`/, 'the demo account in the README');
    await inBrowser(work, async (page) => {
      await signIn(page, 'http://localhost:3000', email, password);
      await page.getByText('Dashboard').first().waitFor({ timeout: 120_000 });
      check(true, 'the demo account opens the dashboard');
    });
  } finally {
    process.kill(-server.pid);
  }

  step('README: stop, and start again');
  says('README.md', 'run `docker compose stop`', 'run `docker compose up -d`');
  follow(['docker compose stop', 'docker compose up -d'], core);
  await until('the API answers again', 120, () => answers('http://localhost:8000/api/health'));

  const guide = 'Plugin-Development.md';
  step('Plugin tutorial: write the plugin');
  follow(blocks(guide, '# Plugin Development', 'bash')[0], core);
  follow(blocks(guide, '## Step 1 — Scaffold the plugin directory and namespace', 'bash')[0], core);
  for (const file of ['plugins/HelloWorld/HelloWorldPlugin.php', 'plugins/HelloWorld/Migrations/CreateHelloGreetingsTable.php']) {
    writeFileSync(join(core, file), code(guide, `Create \`${file}\``, 'php'));
  }

  step('Plugin tutorial: see it work');
  const [start, call] = blocks(guide, '### See it work', 'bash');
  follow(start, core);
  check(follow(call, core).includes('Hello, World!'), 'the plugin answers');

  step('Plugin tutorial: test it');
  writeFileSync(join(core, 'tests/Plugins/HelloWorldPluginTest.php'), code(guide, 'Replace what is in it with this shorter test', 'php'));
  const [test, analyse] = blocks(guide, '## Step 6 — Test the plugin', 'bash');
  check(/^OK \(/m.test(follow(test, core)), 'the test ends with OK');
  follow(analyse, core);

  step('Plugin tutorial: turn it off and on, and put the finished plugin back');
  const [system, manage] = blocks(guide, '## Step 7 — Enable / disable via the plugin management API', 'bash');
  follow(system, core);
  const managed = follow(manage, core);
  check(managed.includes('Plugin HelloWorld disabled') && managed.includes('Plugin HelloWorld enabled'), 'the plugin goes off and on');
  follow(blocks(guide, '### Put the finished plugin back', 'bash')[0], core);
  const left = execFileSync('git', ['status', '--porcelain', 'plugins', 'tests'], { cwd: core, encoding: 'utf8' });
  check(left === '', `nothing of the tutorial is left behind ${left}`);
}

/** `whity install` on a terminal, answering the two questions as the page says. */
function installByHand(email) {
  return new Promise((done, failed) => {
    // util-linux's script gives it a terminal.
    const run = spawn('script', ['-qefc', 'whity install', '/dev/null'], { cwd: work, stdio: ['pipe', 'pipe', 'inherit'] });
    const questions = [['Web address', '\r'], ['Your email', `${email}\r`]];
    let seen = '';
    run.stdout.on('data', (data) => {
      process.stdout.write(data);
      seen += data;
      if (questions.length && seen.includes(questions[0][0])) {
        const [, answer] = questions.shift();
        setTimeout(() => run.stdin.write(answer), 1000);
      }
    });
    run.on('error', failed);
    run.on('close', (status) => (status === 0 ? done(seen) : failed(new Error('whity install failed'))));
  });
}

async function install() {
  const guide = 'Whity-CLI.md';
  const site = 'http://localhost:3100';
  const owner = 'owner@example.com';
  step('Install page: step 4');
  const commands = blocks(guide, '## Install', 'bash').find((block) => block.includes('whity install'));
  check(commands?.at(-1) === 'whity install', 'step 4 ends with whity install');
  says(guide, 'leave the web address empty', 'it says "Whity is ready."');
  follow(ours(commands.slice(0, -1)), work);
  console.log('$ whity install');
  const printed = await installByHand(owner);
  check(printed.includes('Whity is ready.') && printed.includes(site), 'it says Whity is ready, and where');

  step('Install page: the password, stop and start');
  // Not printed: the page's command shows the password.
  const show = blocks(guide, '## Install', 'bash').find((block) => block[0].startsWith('grep '));
  const shown = spawnSync('bash', ['-c', show.join('\n')], { cwd: work, encoding: 'utf8' }).stdout.trim();
  check(shown.endsWith(ownerPassword(join(work, 'whity'))), 'the command shows the password');
  says(guide, '`docker compose stop` in the `whity` folder', 'start it again with `docker compose up -d`');
  follow(['docker compose stop', 'docker compose up -d'], join(work, 'whity'));
  await until('the sign-in page opens again', 180, () => answers(`${site}/login`));

  step('Install page: after you sign in');
  says(guide, 'choose **My settings**, and fill in the new and the current password on the **Profile** page',
    'Two-step sign-in is on the page after it, **Password and two-step**');
  await inBrowser(work, async (page) => {
    await signIn(page, site, owner, ownerPassword(join(work, 'whity')));
    await finishSetup(page);
    await page.goto(`${site}/dashboard`);
    await page.locator('aside, nav').getByRole('button').last().click();
    await page.getByText('My settings', { exact: true }).last().click();
    await page.waitForURL('**/settings/profile');
    await page.getByLabel('New Password', { exact: true }).waitFor();
    await page.getByLabel('Current Password', { exact: true }).waitFor();
    check(true, 'the password is changed where the page says');
    await page.getByText('Password and two-step', { exact: true }).first().click();
    await page.waitForURL('**/settings/security');
    check(true, 'two-step sign-in is where the page says');
  });
}

async function product() {
  const guide = 'Build-Your-Product.md';
  step('Product guide: make it');
  const make = blocks(guide, '## 1. Make it', 'bash')[0];
  const [folder] = the(make.at(-1), /^cd (\S+)$/, 'the last command of step 1, which enters the folder');
  follow(ours(make.slice(0, -1)), work);
  const dir = join(work, folder);

  step('Product guide: run it');
  const running = follow(blocks(guide, '## 2. Run it', 'bash')[0], dir);
  const [site] = the(running, /(http:\/\/localhost:\d+)/, 'the address whity dev prints');
  const [email, password] = the(running, /(\S+@\S+) \/ (\S+)/, 'the sign-in whity dev prints');
  says(guide, `\`${site}\` for your first product`);
  const [before, after] = the(readFileSync(join(root, 'docs/wiki', guide), 'utf8').replace(/\s+/g, ' '),
    /open `plugin\/LearncoPlugin\.php`, find `([^`]+)`, make it `([^`]+)`/, 'the first change of step 3');
  await inBrowser(work, async (page) => {
    await signIn(page, site, email, password);
    await page.getByText('First example').first().waitFor({ timeout: 120_000 });
    check(true, 'the product opens on its own screen, with its example records');

    step('Product guide: change it');
    const plugin = join(dir, 'plugin/LearncoPlugin.php');
    const source = readFileSync(plugin, 'utf8');
    check(source.includes(before), `the plugin has ${before}`);
    writeFileSync(plugin, source.replace(before, after));
    const [name] = the(after, /=> '(.+)'$/, 'the new name');
    for (let i = 0; i < 10 && !(await page.getByText(name).count()); i++) {
      await pause(3);
      await page.reload();
      await page.getByText('First example').first().waitFor();
    }
    check((await page.getByText(name).count()) > 0, `after a reload the menu says ${name}`);
  });

  step('Product guide: test it');
  check(/^OK/m.test(follow(blocks(guide, '## 4. Test it', 'bash')[0], dir)), 'the tests end with OK');
  says(guide, '`whity dev --stop`');
  follow(['whity dev --stop'], dir);

  step('Product guide: check it');
  says(guide, 'It is done when it says `It fits Whity`');
  check(follow(blocks(guide, '## 5. Check it', 'bash')[0], dir).includes('It fits Whity'), 'it fits');

  // GitHub pushes the images and the server pulls them. Here they stay on this
  // computer under the same names: only the push and the pull are left out.
  step('Product guide: ship it, without a registry');
  const [repository, , runIt] = blocks(guide, '## 6. Ship it', 'bash');
  follow(repository.filter((command) => !/^git (remote|push|commit)/.test(command)), dir);
  const override = code(guide, 'put this `docker-compose.override.yml` beside its compose file', 'yaml');
  const [app] = the(override, /^ +image: (\S+)\nservices:/m, 'the app image in the override file');
  const [web] = the(override, /^ +web:\n +image: (\S+)/m, 'the web image in the override file');
  follow([`docker tag ${folder}-app ${app}`, `docker tag ${folder}-web ${web}`], dir);

  const { whity } = JSON.parse(readFileSync(join(dir, 'product.json'), 'utf8'));
  const server = join(work, 'server');
  mkdirSync(server);
  const owner = 'owner@example.com';
  const home = 'http://localhost:3100';
  follow([`whity install ${whity} --url ${home} --email ${owner}`], server);
  const installed = join(server, 'whity');
  writeFileSync(join(installed, 'docker-compose.override.yml'), override);
  check(runIt[0] === 'docker compose pull', 'the images are pulled first');
  follow(runIt.slice(1), installed);
  await until('the product answers', 180, () => answers(`${home}/login`));
  await until('the API answers', 180, () => answers('http://localhost:8100/api/health'));
  const images = execFileSync('docker', ['compose', 'ps', '--format', '{{.Service}} {{.Image}}'], { cwd: installed, encoding: 'utf8' });
  console.log(images);
  check(images.includes(`frankenphp ${app}`) && images.includes(`web ${web}`), "the product's own images are running");

  await inBrowser(work, async (page) => {
    await signIn(page, home, owner, ownerPassword(installed));
    await finishSetup(page);
    says(guide, 'make a workspace for the people who will use your product', 'Open your screen in that workspace.');
    await firstWorkspace(page, home, 'Example Bakery');
  });
  await inBrowser(work, async (page) => {
    await signIn(page, home, owner, ownerPassword(installed), 'Example Bakery');
    const { home: screen, name } = JSON.parse(readFileSync(join(dir, 'product.json'), 'utf8'));
    await page.goto(`${home}${screen}`);
    const made = await page.evaluate(async () => (await fetch('/api/v1/learnco/courses', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ name: 'Made on the server' }),
    })).status);
    check(made === 201, `a record can be saved (${made})`);
    await page.reload();
    await page.getByText('Made on the server').first().waitFor();
    check((await page.title()).includes(name), `${name}'s screen shows it, under ${name}'s name`);
  });
}

const parts = { readme, install, product };
const part = parts[process.argv[2]];
if (!part) throw new Error(`Usage: newcomer-walk.mjs ${Object.keys(parts).join(' | ')}`);
sameInArabic();
await part();
step('Every step on the page worked');
