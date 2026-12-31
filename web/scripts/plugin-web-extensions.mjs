#!/usr/bin/env node
/**
 * Plugin web extensions: find them, and write the registrations the app renders.
 *
 *   node web/scripts/plugin-web-extensions.mjs           write lib/generated/plugin-web-extensions.tsx
 *   node web/scripts/plugin-web-extensions.mjs --check   fail if that file disagrees with plugins/ (CI)
 *   node web/scripts/plugin-web-extensions.mjs --install install each plugin web package's own
 *                                                        libraries (the web image build runs it)
 *   node web/scripts/plugin-web-extensions.mjs --list [dir]
 *                                                        print what it found, one per line
 *                                                        (in `dir` instead of plugins/, for tests)
 *
 * An extension is `plugins/<Plugin>/web/whity-web-extension.tsx` (or `.ts`)
 * whose default export is `defineWebExtension({...})` from
 * `@whity/plugin-sdk/web`. Plugins are dropped into `plugins/` at deploy time,
 * so this runs before every build and dev server (`prebuild`, `predev`): the
 * web image built for a deployment compiles exactly the extensions of the
 * plugins that deployment ships.
 *
 * The file it writes is checked in with the extensions of the plugins this
 * repository tracks, so a plain checkout builds without running it. A product
 * build (core plus its own plugins) overwrites it; that file is never committed
 * back.
 *
 * A plugin's own libraries (an editor, a PDF reader) go in
 * `plugins/<Plugin>/web/package.json` with its `package-lock.json`. `--install`
 * runs `npm ci` there, so the compiler finds them beside the plugin's code.
 * React, Next and `@whity/*` are the host's and may only be peer
 * dependencies: a second React breaks every hook. The generate step refuses a
 * package that lists them, and the install never pulls peers.
 *
 * A plugin's static files (a worker's WASM, fonts, images) go in
 * `plugins/<Plugin>/web/public/` and are copied to
 * `web/public/plugin-assets/<Plugin>/`; a screen links them with
 * `host.asset('file.wasm')`. A worker written as code needs no copy: the
 * compiler bundles `new Worker(new URL('./scan.worker.ts', import.meta.url))`.
 *
 * WHY GENERATED IMPORTS rather than a runtime loader: the extension is compiled
 * with the app, against the app's own React and `@whity/ui`, and nothing is
 * fetched or evaluated at run time (VERIFIED-PLUGINS-SECURITY.md decision 1).
 */
import { cpSync, existsSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync, mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const WEB = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const REPO = path.resolve(WEB, '..');
const PLUGINS = path.join(REPO, 'plugins');
const OUT_DIR = path.join(WEB, 'lib', 'generated');
const OUT = path.join(OUT_DIR, 'plugin-web-extensions.tsx');
const OUT_CSS = path.join(OUT_DIR, 'plugin-web-extensions.css');
const ASSETS_OUT = path.join(WEB, 'public', 'plugin-assets');
/** Packages that are the host's: a plugin may name them only as peer dependencies. */
const HOST_PACKAGE = /^(react|react-dom|next|@whity\/.+)$/;
const ENTRY_NAMES = ['whity-web-extension.tsx', 'whity-web-extension.ts'];
/** A plugin folder name, as PluginLoader accepts it: letters and digits, starting with a letter. */
const PLUGIN_DIR = /^[A-Za-z][A-Za-z0-9]*$/;

/** The extensions under `pluginsDir`, sorted by plugin, each with its entry file. */
export function findExtensions(pluginsDir = PLUGINS) {
  if (!existsSync(pluginsDir)) return [];
  const found = [];
  for (const name of readdirSync(pluginsDir).sort()) {
    if (!PLUGIN_DIR.test(name)) continue;
    const webDir = path.join(pluginsDir, name, 'web');
    if (!existsSync(webDir) || !statSync(webDir).isDirectory()) continue;
    const entry = ENTRY_NAMES.find((file) => existsSync(path.join(webDir, file)));
    if (entry === undefined) continue;
    found.push({ plugin: name, entry: `plugins/${name}/web/${entry}` });
  }
  return found;
}

/**
 * What is wrong with `plugins/<plugin>/web/package.json`, as messages; empty
 * when it is fine or absent.
 */
export function webPackageProblems(webDir, plugin) {
  let raw;
  try {
    raw = readFileSync(path.join(webDir, 'package.json'), 'utf8');
  } catch (error) {
    if (error?.code === 'ENOENT') return [];
    throw error;
  }
  let pkg;
  try {
    pkg = JSON.parse(raw);
  } catch {
    return [`plugins/${plugin}/web/package.json is not valid JSON.`];
  }
  const problems = [];
  for (const field of ['dependencies', 'devDependencies', 'optionalDependencies']) {
    for (const name of Object.keys(pkg[field] ?? {})) {
      if (HOST_PACKAGE.test(name)) {
        problems.push(
          `plugins/${plugin}/web/package.json lists ${name} in ${field}: it is the host's, so name it in peerDependencies only.`
        );
      }
    }
  }
  if (!existsSync(path.join(webDir, 'package-lock.json'))) {
    problems.push(`plugins/${plugin}/web/package.json has no package-lock.json beside it (the build installs with npm ci).`);
  }
  return problems;
}

/** Every web package problem under `pluginsDir`. */
export function allWebPackageProblems(pluginsDir = PLUGINS) {
  return findExtensions(pluginsDir).flatMap(({ plugin }) => webPackageProblems(path.join(pluginsDir, plugin, 'web'), plugin));
}

/** Copy each extension's `web/public/` to `web/public/plugin-assets/<Plugin>/`, replacing the last copy. */
export function copyAssets(found, pluginsDir = PLUGINS, outDir = ASSETS_OUT) {
  rmSync(outDir, { recursive: true, force: true });
  for (const { plugin } of found) {
    const from = path.join(pluginsDir, plugin, 'web', 'public');
    if (!existsSync(from) || !statSync(from).isDirectory()) continue;
    cpSync(from, path.join(outDir, plugin), { recursive: true, dereference: false, verbatimSymlinks: true });
  }
}

/** `npm ci` in every extension that has its own package.json. */
function install(found) {
  for (const { plugin } of found) {
    const dir = path.join(PLUGINS, plugin, 'web');
    if (!existsSync(path.join(dir, 'package.json'))) continue;
    console.log(`plugin web extensions: installing ${plugin}'s libraries`);
    execFileSync(
      'npm',
      ['ci', '--omit=dev', '--legacy-peer-deps', '--ignore-scripts', '--no-audit', '--no-fund'],
      { cwd: dir, stdio: 'inherit' }
    );
  }
}

/** The registrations file's text for these extensions. */
export function render(found) {
  const identifier = (plugin) => `${plugin.charAt(0).toLowerCase()}${plugin.slice(1)}Extension`;
  const imports = found
    .map(({ plugin, entry }) => {
      const spec = path.posix.relative('web/lib/generated', entry.replace(/\.tsx?$/, ''));
      return `import ${identifier(plugin)} from '${spec}';`;
    })
    .join('\n');
  const calls = found
    .map(({ plugin }) => `registerWebExtension(${identifier(plugin)}, { folder: '${plugin}' });`)
    .join('\n');

  return `'use client';

/**
 * GENERATED by web/scripts/plugin-web-extensions.mjs from each plugin's web/ folder.
 * Do not edit: run \`npm run extensions:generate --workspace web\`.
 *
 * Rendered by app/layout.tsx (<PluginWebExtensionRegistrations />) for the same
 * reason as lib/plugin-screens.tsx: the registrations must run in the
 * browser's module graph (#964).
 */

import { registerWebExtension } from '@/lib/plugin-web-extensions';
${imports}
${calls === '' ? '' : `\n${calls}\n`}
/** The extensions this build compiled, by plugin name. */
export const COMPILED_WEB_EXTENSIONS: readonly string[] = ${JSON.stringify(found.map(({ plugin }) => plugin))};

export function PluginWebExtensionRegistrations(): null {
  return null;
}
`;
}

/**
 * One explicit Tailwind source per plugin. A `plugins/*` pattern skips folders
 * git ignores, and an installed plugin is one, so classes only it uses were
 * never built (WHIT-1722). Naming the folder gets past that.
 */
export function renderSources(found) {
  return `/* GENERATED by web/scripts/plugin-web-extensions.mjs. Do not edit. */\n${found
    .map(({ plugin }) => `@source "../../../plugins/${plugin}/web";\n`)
    .join('')}`;
}

/**
 * A warning for each extension whose own `web/.gitignore` names files, besides
 * node_modules: Tailwind skips those, so classes only they use lose their styles.
 */
export function ignoredFileWarnings(found, pluginsDir = PLUGINS) {
  return found.flatMap(({ plugin }) => {
    const file = path.join(pluginsDir, plugin, 'web', '.gitignore');
    if (!existsSync(file)) return [];
    const named = readFileSync(file, 'utf8')
      .split(/\r?\n/)
      .map((line) => line.trim())
      .filter((line) => line !== '' && !/^[#!]/.test(line) && !/^\/?node_modules\/?$/.test(line));
    return named.length === 0
      ? []
      : [`Warning: plugins/${plugin}/web/.gitignore names ${named.join(', ')}. Styles used only in those files are left out of the page. Leave the file out of the build if they hold screens.`];
  });
}

function main(argv) {
  const listAt = argv.indexOf('--list');
  if (listAt !== -1) {
    const dir = argv[listAt + 1];
    for (const { plugin, entry } of findExtensions(dir ? path.resolve(dir) : PLUGINS)) console.log(`${plugin}\t${entry}`);
    return 0;
  }
  const found = findExtensions();
  const problems = allWebPackageProblems();
  if (problems.length > 0) {
    for (const problem of problems) console.error(problem);
    return 1;
  }
  if (argv.includes('--install')) {
    install(found);
    return 0;
  }
  const files = [
    [OUT, render(found)],
    [OUT_CSS, renderSources(found)],
  ];
  // Read, not stat-then-read: one call, so nothing can change between them.
  const read = (file) => {
    try {
      return readFileSync(file, 'utf8');
    } catch (error) {
      if (error?.code !== 'ENOENT') throw error;
      return null;
    }
  };
  if (argv.includes('--check')) {
    const old = files.filter(([file, text]) => read(file) !== text).map(([file]) => path.basename(file));
    if (old.length > 0) {
      console.error(
        `web/lib/generated/${old.join(', ')} is out of date with plugins/*/web.\n` +
          'Run: npm run extensions:generate --workspace web'
      );
      return 1;
    }
    return 0;
  }
  mkdirSync(OUT_DIR, { recursive: true });
  for (const [file, text] of files) if (read(file) !== text) writeFileSync(file, text);
  copyAssets(found);
  for (const warning of ignoredFileWarnings(found)) console.warn(warning);
  console.log(`plugin web extensions: ${found.length === 0 ? 'none' : found.map((f) => f.plugin).join(', ')}`);
  return 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  process.exit(main(process.argv.slice(2)));
}
