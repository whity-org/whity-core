import { copyFileSync, existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { basename, extname, join, resolve } from 'node:path';
import { CliError } from '../errors.js';
import { readIfPresent } from '../files.js';
import { m } from '../messages.js';
import { namesFor } from '../product.js';
import { releaseTexts, textDomains } from '../release.js';
import * as tools from '../skin-tools.generated.js';

const FEELS = Object.keys(tools.PERSONALITIES);

/** `whity skin make|check|preview|build|words`: the brand of a product, without starting Whity. */
export async function skin({ action, args, dir, core, port, colour, logo, feel }, deps) {
  const product = JSON.parse(readIfPresent(join(dir, 'product.json')) ?? '{}');
  // The product's own release, so a key that is right here is right there.
  const source = core ? { core: resolve(core) } : { version: product.whity };

  if (action === 'words') {
    if (args.length === 0) throw new CliError(m.skinWordsNeeded(), 2);
    await words(args.join(' '), source, deps);
    return;
  }
  if (args.length > 1) throw new CliError(m.unexpectedArgument(args[1]), 2);
  const folder = resolve(dir, args[0] ?? 'plugin/skin');

  if (action === 'make') {
    make(folder, { product, colour, logo, feel: feel ?? 'calm' }, deps);
    return;
  }
  if (!existsSync(join(folder, 'skin.json')) && !existsSync(join(folder, 'skin.ts'))) throw new CliError(m.skinMissing(folder));
  if (action === 'preview') {
    const wanted = Number(port ?? 4400);
    if (!Number.isInteger(wanted) || wanted < 0 || wanted > 65535) throw new CliError(m.badPort('--port'), 2);
    try {
      deps.log(m.skinPreview((await tools.previewSkin({ folder, port: wanted })).url));
    } catch (error) {
      if (error.code !== 'EADDRINUSE') throw error;
      throw new CliError(m.skinPreviewPort(wanted));
    }
    return;
  }
  const texts = await textsFor(folder, source, deps);
  const report = await tools[action === 'build' ? 'buildSkin' : 'validateSkinFolder'](folder, { texts });
  deps.log(m.verbatim(tools.formatReport(report)));
  const fixed = fixedColours(join(folder, '..', 'web'));
  if (fixed.length > 0) deps.log(m.skinFixedColours(fixed.reduce((sum, file) => sum + file.count, 0), fixed.length, fixed.slice(0, 15)));
  if (!report.ok) throw new CliError(m.skinRefused());
}

const PALETTE = 'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';
const FIXED = new RegExp(`#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3})(?=["'\`\\]);,])|\\b(?:rgba?|hsla?|oklch)\\(|\\b(?:bg|text|border|ring|from|via|to|fill|stroke|outline|divide|decoration|accent|shadow)-(?:(?:${PALETTE})-\\d{2,3}|white|black)\\b`, 'gi');

/**
 * Whether a folder's own .gitignore names a file: what git ignores there is
 * built, not written. The common patterns only: names, folders, `*`, `**`, `!`.
 */
export function ignoredBy(text) {
  const rules = text.split(/\r?\n/).map((line) => line.trim()).filter((line) => line !== '' && !line.startsWith('#')).map((line) => {
    const keep = line.startsWith('!');
    const pattern = line.slice(keep ? 1 : 0).replace(/\/$/, '');
    const body = pattern.replace(/^\//, '')
      .replace(/[.+^${}()|[\]\\]/g, '\\$&')
      .replace(/\*\*\/|\*\*|\*|\?/g, (star) => ({ '**/': '(?:.*/)?', '**': '.*', '*': '[^/]*', '?': '[^/]' })[star]);
    return { keep, test: new RegExp(`${pattern.includes('/') ? '^' : '(?:^|/)'}${body}(?:/|$)`) };
  });
  return (path) => rules.reduce((ignored, { keep, test }) => (test.test(path) ? !keep : ignored), false);
}

/** Colours a plugin's own screens write in place, by file, most first. They stay as they are whatever the skin says. */
export function fixedColours(folder) {
  if (!existsSync(folder)) return [];
  const built = ignoredBy(readIfPresent(join(folder, '.gitignore')) ?? '');
  return readdirSync(folder, { recursive: true })
    .map((path) => String(path).replaceAll('\\', '/'))
    .filter((path) => /\.(tsx?|jsx?|css)$/.test(path) && !/(^|\/)(node_modules|public|__tests__)\/|\.test\./.test(path) && !built(path))
    .map((path) => {
      const found = readFileSync(join(folder, path), 'utf8').match(FIXED) ?? [];
      return { path, count: found.length, some: [...new Set(found.map((one) => one.toLowerCase()))].slice(0, 3) };
    })
    .filter((file) => file.count > 0)
    .sort((a, b) => b.count - a.count || a.path.localeCompare(b.path));
}

/** What `whity dev` says about the skin before it starts: nothing when it is good. */
export async function skinProblems(folder) {
  if (!existsSync(join(folder, 'skin.json'))) return null;
  const report = await tools.validateSkinFolder(folder);
  const issues = report.issues.filter((issue) => issue.level !== 'changed');
  return issues.length === 0 ? null : tools.formatReport({ ...report, issues });
}

/** Whity's texts for the keys a skin changes; undefined when there are none, or no way to read them. */
async function textsFor(folder, source, deps) {
  let strings = {};
  try {
    strings = (await tools.loadSkin(folder)).words?.strings ?? {};
  } catch {
    return undefined; // The check itself says why.
  }
  const domains = [...new Set(Object.keys(strings).map((key) => key.split(':')[0]))];
  if (domains.length === 0 || (!source.core && !source.version)) return undefined;
  try {
    return await releaseTexts(source, domains, 'en', deps);
  } catch (error) {
    if (!(error instanceof CliError)) throw error;
    deps.log(m.skinTextsUnchecked(error.message));
    return undefined;
  }
}

async function words(looked, source, deps) {
  if (!source.core && !source.version) throw new CliError(m.skinWordsNoRelease());
  const [en, ar] = await Promise.all(['en', 'ar'].map((language) => releaseTexts(source, textDomains(), language, deps)));
  const wanted = looked.toLowerCase();
  const found = Object.entries(en)
    .filter(([key, text]) => [key, text, ar[key] ?? ''].some((value) => value.toLowerCase().includes(wanted)))
    // The words alone first, then the shorter ones.
    .sort((a, b) => Number(b[1].toLowerCase() === wanted) - Number(a[1].toLowerCase() === wanted) || a[1].length - b[1].length || a[0].localeCompare(b[0]));
  if (found.length === 0) throw new CliError(m.skinNoWords(looked));
  for (const [key, text] of found.slice(0, 30)) deps.log(m.skinWord(key, text, ar[key]));
  if (found.length > 30) deps.log(m.skinMoreWords(found.length - 30));
}

function make(folder, { product, colour, logo, feel }, deps) {
  if (!colour === !logo) throw new CliError(m.skinColourOrLogo(), 2);
  if (!FEELS.includes(feel)) throw new CliError(m.skinFeels(FEELS), 2);
  if (existsSync(folder) && readdirSync(folder).length > 0) throw new CliError(m.skinThere(folder));
  const name = product.name ?? basename(resolve(folder, '../..'));
  const options = { id: `${namesFor(product.plugin ?? name).slug}.brand`, name: { en: name }, personality: feel };
  let made;
  if (logo) {
    const svg = readIfPresent(logo);
    if (svg === null || extname(logo).toLowerCase() !== '.svg') throw new CliError(m.skinLogoSvg(logo), 2);
    try {
      made = tools.skinFromLogo(svg, options);
    } catch {
      throw new CliError(m.skinLogoNoColour(logo), 2);
    }
  } else {
    if (!/^#[0-9a-f]{6}$/i.test(colour)) throw new CliError(m.skinBadColour(colour), 2);
    made = tools.skinFromColour(colour.toLowerCase(), options);
  }
  mkdirSync(join(folder, 'assets'), { recursive: true });
  if (logo) copyFileSync(logo, join(folder, 'assets', 'logo.svg'));
  writeFileSync(join(folder, 'skin.json'), tools.skinJson(tools.defineSkin(made)));
  deps.log(m.done(m.skinMade(folder)));
  deps.log(m.skinMadeNext(options.id, basename(folder), readFileSync(join(folder, 'skin.json'), 'utf8').includes('"cover"'), Boolean(logo)));
}
