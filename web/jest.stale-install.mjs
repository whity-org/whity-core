/**
 * Say so when the installed packages are older than package-lock.json.
 *
 * Several worktrees can share one `node_modules`, and nothing notices when it falls
 * behind: with jsdom 26 installed and 31 locked, three inbox tests failed on one
 * computer and passed on GitHub, looking like a broken page (WHIT-1957). jsdom is the
 * one compared, because it is the browser every page test runs in.
 *
 * It warns and goes on, once for a run: most tests are still right, and stopping would
 * leave everybody sharing the folder with none.
 */
import fs from 'node:fs';
import path from 'node:path';

const readJson = (file) => {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch {
    return null;
  }
};

/** The nearest installed version, looking upwards as Node does. */
function installedVersion(name, from) {
  for (let folder = from; ; folder = path.dirname(folder)) {
    const version = readJson(path.join(folder, 'node_modules', name, 'package.json'))?.version;
    if (version) return version;
    if (path.dirname(folder) === folder) return null;
  }
}

/** What to say, or null when the two agree or either is unknown. */
export function staleInstallMessage({ installed, locked }) {
  if (!installed || !locked || installed === locked) return null;

  return `The installed packages don't match package-lock.json: jsdom is ${installed}, and it should be ${locked}. Tests can fail here and pass on GitHub. Run \`npm ci\` where they are installed. If other worktrees share that folder, make a new install and link to it instead: \`npm ci\` empties the folder first.`;
}

export function warnAboutStaleInstall(root, warn = console.warn) {
  const locked = readJson(path.join(root, 'package-lock.json'))?.packages?.['node_modules/jsdom']?.version ?? null;
  const message = staleInstallMessage({ installed: installedVersion('jsdom', root), locked });
  if (message !== null) warn(`\n${message}\n`);
}
