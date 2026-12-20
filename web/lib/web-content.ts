/**
 * A fingerprint of what the browser runs (WHIT-1622).
 *
 * The app's worker used to take its version from the commit, so every merge
 * to develop asked open apps to reload, even a change to PHP or to tests that
 * left the web bundle exactly as it was. This hashes the files the web image
 * builds from instead (the same list web/Dockerfile copies), leaving out what
 * never reaches the bundle: tests, stories, build output and installed
 * modules. Two builds of the same web files get the same fingerprint, so the
 * worker, and the "new version" notice, only change when the web does.
 *
 * Runs in next.config.ts at build time; null when none of the inputs exist.
 */
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';

/** Paths from the repository root, as web/Dockerfile copies them. */
export const WEB_CONTENT_INPUTS = [
  'package-lock.json',
  'packages',
  'templates',
  'web',
  'src/Core/CoreVersion.php',
] as const;

const SKIP_DIRS = new Set([
  'node_modules',
  '.next',
  'dist',
  '.turbo',
  'coverage',
  '__tests__',
  'e2e',
  '.storybook',
  'storybook-static',
  'test-results',
  'playwright-report',
]);

const SKIP_FILE = /\.(test|spec|stories)\.[cm]?[jt]sx?$|^tsconfig\.tsbuildinfo$|^next-env\.d\.ts$/;

function collect(root: string, rel: string, out: string[]): void {
  const abs = path.join(root, rel);
  let stat;
  try {
    stat = statSync(abs);
  } catch {
    return;
  }
  if (stat.isFile()) {
    if (!SKIP_FILE.test(path.basename(rel))) out.push(rel);
    return;
  }
  if (!stat.isDirectory()) return;
  for (const entry of readdirSync(abs)) {
    if (SKIP_DIRS.has(entry)) continue;
    collect(root, rel === '' ? entry : `${rel}/${entry}`, out);
  }
}

/** The fingerprint of the web inputs under `repoRoot`, 16 hex characters. */
export function webContentId(repoRoot: string): string | null {
  const files: string[] = [];
  for (const input of WEB_CONTENT_INPUTS) {
    if (existsSync(path.join(repoRoot, input))) collect(repoRoot, input, files);
  }
  // Plugin web extensions are compiled in too (web/Dockerfile copies each
  // plugin's web/ folder), so a changed extension is a changed web.
  const plugins = path.join(repoRoot, 'plugins');
  if (existsSync(plugins)) {
    for (const plugin of readdirSync(plugins).sort()) {
      if (existsSync(path.join(plugins, plugin, 'web'))) collect(repoRoot, `plugins/${plugin}/web`, files);
    }
  }
  if (files.length === 0) return null;

  files.sort();
  const hash = createHash('sha256');
  for (const rel of files) {
    // Line endings are the checkout's, not the content's.
    const body = readFileSync(path.join(repoRoot, rel)).toString('latin1').replace(/\r\n/g, '\n');
    hash.update(rel).update('\0').update(body, 'latin1').update('\0');
  }
  return hash.digest('hex').slice(0, 16);
}
