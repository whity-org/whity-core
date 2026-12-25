/**
 * Skins on disk (SDK 1.238), for a build script or a command line tool:
 *
 *   validateSkinFolder(folder)   check a skin and every file it names
 *   buildSkin(folder)            write skin.json from the folder's skin.ts
 *   previewSkin({ folder })      a page of every key surface that follows each save
 *
 * A skin's folder holds `skin.json`, `assets/`, and usually the `skin.ts` it
 * is written in.
 */
import * as nodeModule from 'node:module';
import { createServer, type ServerResponse } from 'node:http';
import { existsSync, readFileSync, watch, writeFileSync } from 'node:fs';
import { dirname, extname, join, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { skinJson, validateSkin, type Skin, type SkinIssue, type SkinReport } from '#skin/index';
import { previewPage } from '#skin/preview';

/** skin.css of @whity/ui, put here when the `whity` command is built (packages/cli/scripts/build-skin-tools.mjs). */
declare const BUNDLED_KIT_CSS: string | undefined;
const bundledCss = typeof BUNDLED_KIT_CSS === 'string' ? BUNDLED_KIT_CSS : null;

/** Inside the `whity` command, a skin.ts gets `defineSkin` from the command itself: the product doesn't install this package. */
function answerForThisPackage(): void {
  type Next = (name: string, context: unknown) => unknown;
  const { registerHooks } = nodeModule as unknown as { registerHooks?: (hooks: { resolve: (name: string, context: unknown, next: Next) => unknown }) => void };
  registerHooks?.({ resolve: (name, context, next) => (name === '@whity/plugin-sdk/skin' ? { url: import.meta.url, shortCircuit: true } : next(name, context)) });
}
if (bundledCss !== null) answerForThisPackage();

/** The file a skin is written in, when that isn't `skin.json` itself. */
const sourceOf = (folder: string): string | undefined => ['skin.ts', 'skin.mjs', 'skin.js'].find((name) => existsSync(join(folder, name)));

/** Reads `skin.ts` (or `.mjs`, `.js`) when there is one, else `skin.json`. Always fresh, so a watcher sees each save. */
export async function loadSkin(folder: string): Promise<Skin> {
  const name = sourceOf(folder);
  if (!name) return JSON.parse(readFileSync(join(folder, 'skin.json'), 'utf8')) as Skin;
  const module = (await import(`${pathToFileURL(join(resolve(folder), name)).href}?at=${Date.now()}`)) as { default?: Skin };
  if (!module.default) throw new Error(`${name} has no default export. End it with: export default defineSkin({ … })`);
  return module.default;
}

export interface FolderOptions {
  /** The folder of the skin named by `extends`. */
  baseFolder?: string;
  /** Whity's texts by key, to check the keys in `words` (SDK 1.242). */
  texts?: Readonly<Record<string, string>>;
}

export async function validateSkinFolder(folder: string, options: FolderOptions = {}): Promise<SkinReport> {
  try {
    const skin = await loadSkin(folder);
    const base = options.baseFolder ? await loadSkin(options.baseFolder) : undefined;
    const report = validateSkin(skin, { hasAsset: (path) => existsSync(join(folder, path)), base, texts: options.texts });
    const json = join(folder, 'skin.json');
    // Only a skin.json built from another file can fall behind it. Edited by hand, it is the skin.
    const source = sourceOf(folder);
    if (report.ok && source && existsSync(json) && readFileSync(json, 'utf8').replaceAll('\r\n', '\n') !== skinJson(skin)) {
      report.issues.push({ level: 'warning', code: 'stale-build', path: 'skin.json', message: `skin.json is older than ${source}.`, fix: `Run ${bundledCss === null ? 'whity-skin' : 'whity skin'} build.` });
    }
    return report;
  } catch (error) {
    const issue: SkinIssue = { level: 'error', code: 'unreadable', path: 'skin.json', message: (error as Error).message, fix: 'Correct the file and run it again.' };
    return { ok: false, issues: [issue], resolved: null };
  }
}

/** Checks the skin, then writes `skin.json`. Writes nothing when there are errors. */
export async function buildSkin(folder: string, options: FolderOptions = {}): Promise<SkinReport> {
  const report = await validateSkinFolder(folder, options);
  if (report.ok) {
    writeFileSync(join(folder, 'skin.json'), skinJson(await loadSkin(folder)));
    report.issues = report.issues.filter((issue) => issue.code !== 'stale-build');
  }
  return report;
}

export interface PreviewOptions extends FolderOptions {
  folder: string;
  /** Default 4400; 0 takes a free one. */
  port?: number;
}
export interface Preview {
  url: string;
  close: () => Promise<void>;
}

const TYPES: Record<string, string> = { '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.jpg': 'image/jpeg', '.woff2': 'font/woff2' };

/** Serves the preview on this computer only, and reloads it when a file in the folder changes. */
export async function previewSkin({ folder, port = 4400, ...options }: PreviewOptions): Promise<Preview> {
  const root = resolve(folder);
  const open = new Set<ServerResponse>();
  const variants = bundledCss ?? readFileSync(kitCss(), 'utf8');
  const server = createServer((request, response) => {
    void (async () => {
      const path = decodeURIComponent(new URL(request.url ?? '/', 'http://localhost').pathname);
      if (path === '/changes') {
        response.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-store' });
        response.write(': open\n\n');
        open.add(response);
        request.on('close', () => open.delete(response));
        return;
      }
      if (path.startsWith('/assets/')) {
        const file = resolve(root, `.${path}`);
        const type = TYPES[extname(file)];
        if (!file.startsWith(join(root, 'assets') + sep) || !type || !existsSync(file)) return void response.writeHead(404).end();
        response.writeHead(200, { 'Content-Type': type, 'Cache-Control': 'no-store' });
        return void response.end(readFileSync(file));
      }
      const report = await validateSkinFolder(root, options);
      response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' });
      response.end(previewPage(report, variants));
    })().catch((error: unknown) => response.writeHead(500).end(String(error)));
  });
  // Before the watcher, which would keep the command running when the port is taken.
  await new Promise<void>((done, fail) => server.once('error', fail).listen(port, '127.0.0.1', done));
  let timer: NodeJS.Timeout | undefined;
  const watcher = watch(root, { recursive: true }, () => {
    clearTimeout(timer);
    timer = setTimeout(() => open.forEach((client) => client.write('data: changed\n\n')), 80);
  });
  const address = server.address();
  return {
    url: `http://127.0.0.1:${typeof address === 'object' && address !== null ? address.port : port}/`,
    close: () =>
      new Promise((done) => {
        clearTimeout(timer);
        watcher.close();
        open.forEach((client) => client.end());
        server.close(() => done());
      }),
  };
}

/** skin.css of @whity/ui: beside this package in the repository, or installed. */
function kitCss(): string {
  const here = dirname(fileURLToPath(import.meta.url));
  const beside = join(here, '../../../ui/src/skin.css');
  return existsSync(beside) ? beside : fileURLToPath(import.meta.resolve('@whity/ui/skin.css'));
}

/** A report as lines for a terminal. */
export function formatReport(report: SkinReport): string {
  const word = { error: 'ERROR  ', warning: 'warning', changed: 'changed' };
  const lines = report.issues.flatMap((issue) => [`${word[issue.level]}  ${issue.message}`, `         ${issue.path ? `${issue.path}: ` : ''}${issue.fix}`]);
  const count = (level: SkinIssue['level'], thing: string) => {
    const found = report.issues.filter((issue) => issue.level === level).length;
    return `${found} ${thing}${found === 1 ? '' : 's'}`;
  };
  return [...lines, `${report.ok ? 'The skin is good to use' : 'The skin can’t be used yet'}: ${count('error', 'error')}, ${count('warning', 'warning')}, ${count('changed', 'colour')} adjusted.`].join('\n');
}
