import { mkdirSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { CliError } from '../errors.js';
import { m } from '../messages.js';
import { namesFor, newProductFiles, recordNames } from '../product.js';
import { latestVersion, normalizeVersion } from '../release.js';

/** The plugin SDK a release ships. */
async function sdkOf(version, deps) {
  const url = `https://raw.githubusercontent.com/whity-org/whity-core/${version}/sdk/composer.json`;
  let response;
  try {
    response = await deps.fetch(url, { signal: AbortSignal.timeout(30_000) });
  } catch (error) {
    throw new CliError(m.downloadFailed(url, error.message));
  }
  if (!response.ok) throw new CliError(m.downloadFailed(url, `HTTP ${response.status}`));
  return (await response.json()).version;
}

/** `whity new "Name"`: a product's repository, ready for `whity dev`. */
export async function create({ name, dir, version, record }, deps) {
  const names = namesFor(name);
  const target = resolve(dir ?? names.slug);
  let there = [];
  try {
    there = readdirSync(target);
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
  }
  if (there.some((file) => file !== '.git')) throw new CliError(m.folderNotEmpty(target));

  const answer = record ?? (deps.ask ? await deps.ask(m.askRecord(), m.askRecordExample()) : '');
  const records = recordNames(answer || 'Item');

  const whity = version ? normalizeVersion(version) : await latestVersion(deps);
  const sdk = await sdkOf(whity, deps);
  const values = { ...names, ...records, whity, sdk, sdkMinor: sdk.split('.').slice(0, 2).join('.') };
  for (const [path, text] of newProductFiles(values)) {
    mkdirSync(dirname(join(target, path)), { recursive: true });
    writeFileSync(join(target, path), text);
  }
  deps.log(m.done(m.productMade(names.name, whity), target));
  deps.log(m.productNext(dir ?? names.slug));
}
