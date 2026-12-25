/** @jest-environment node */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { warnAboutStaleInstall } from '../jest.stale-install.mjs';

/** A folder with one version locked and one installed. */
function folder(locked: string | null, installed: string | null): string {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'whity-stale-'));
  if (locked !== null) fs.writeFileSync(path.join(root, 'package-lock.json'), JSON.stringify({ packages: { 'node_modules/jsdom': { version: locked } } }));
  if (installed !== null) {
    fs.mkdirSync(path.join(root, 'node_modules', 'jsdom'), { recursive: true });
    fs.writeFileSync(path.join(root, 'node_modules', 'jsdom', 'package.json'), JSON.stringify({ version: installed }));
  }
  return root;
}
const said = (root: string): string[] => {
  const warn = jest.fn();
  warnAboutStaleInstall(root, warn);
  return warn.mock.calls.map(([message]) => String(message));
};

it('names both versions and what to run when the installed packages are behind', () => {
  const [message] = said(folder('31.3.0', '26.1.0'));
  expect(message).toContain('jsdom is 26.1.0, and it should be 31.3.0');
  expect(message).toContain('npm ci');
});

it('says nothing when they match, or when it cannot tell', () => {
  expect(said(folder('31.3.0', '31.3.0'))).toEqual([]);
  expect(said(folder(null, '31.3.0'))).toEqual([]);
});
