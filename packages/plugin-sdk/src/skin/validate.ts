/**
 * Checks a skin and says what it found in plain words: what is wrong, why, and
 * what to do. Three levels:
 *
 *   - `error`: the skin is refused.
 *   - `warning`: it works, and something a customer sees will look unfinished.
 *   - `changed`: a guard rail moved a colour so people can read it. Nothing is
 *     changed silently, and the brand colour itself is never changed.
 */
import { BASE_COLOURS } from '#skin/base.generated';
import { contrast } from '#skin/colour';
import { compileSkin, weightsOf, type ResolvedSkin } from '#skin/compile';
import { MENU_IDS } from '#skin/names.generated';
import { SKIN_SCHEMA } from '#skin/schema.generated';
import { COLOUR_ROLES } from '#skin/types';
import { ARABIC_FACES, LATIN_FACES, type Picture, type PictureFiles, type Skin, type SkinFont } from '#skin/types';
import type { Adjustment, Mode } from '#skin/theme';

export interface SkinIssue {
  level: 'error' | 'warning' | 'changed';
  /** Stable, for tools: `unknown-key`, `contrast`, `font-script`, … */
  code: string;
  /** Where in the file: `typography.body.arabic`. */
  path: string;
  message: string;
  /** What to do about it. */
  fix: string;
  mode?: Mode;
  was?: string;
  now?: string;
  ratio?: number;
  needed?: number;
}

export interface SkinReport {
  /** True when there are no errors. */
  ok: boolean;
  issues: SkinIssue[];
  /** The compiled skin, when there are no errors. */
  resolved: ResolvedSkin | null;
}

export interface ValidateOptions {
  /** Says whether a file named by the skin exists. Without it files aren't checked. */
  hasAsset?: (path: string) => boolean;
  /** The skin named by `extends`, already loaded. */
  base?: Skin;
  /**
   * Whity's texts by their key, such as `admin:contacts.title`, to find keys in
   * `words` that nothing uses (SDK 1.242). Only the domains given are checked.
   */
  texts?: Readonly<Record<string, string>>;
}

type Schema = Record<string, any>;

export function validateSkin(input: unknown, options: ValidateOptions = {}): SkinReport {
  const issues: SkinIssue[] = [];
  check(input, SKIN_SCHEMA as Schema, '', issues);
  if (issues.length > 0) return { ok: false, issues, resolved: null };
  const skin = input as Skin;
  meaning(skin, options, issues);
  if (issues.some((i) => i.level === 'error')) return { ok: false, issues, resolved: null };
  const resolved = compileSkin(skin, { base: options.base });
  for (const adjustment of resolved.adjustments) issues.push(explain(adjustment));
  issues.push(...weakPairs(resolved));
  return { ok: true, issues, resolved };
}

/** The part of JSON Schema the skin format uses, with messages for people. */
function check(value: unknown, schema0: Schema, path: string, issues: SkinIssue[]): void {
  const schema: Schema = schema0.$ref ? (SKIN_SCHEMA as Schema).$defs[schema0.$ref.slice(8)] : schema0;
  const where = path === '' ? 'The skin' : path;
  const error = (code: string, message: string, fix: string) => issues.push({ level: 'error', code, path, message, fix });
  if (schema.anyOf) {
    const tries = (schema.anyOf as Schema[]).map((s) => {
      const found: SkinIssue[] = [];
      check(value, s, path, found);
      return found;
    });
    if (tries.some((t) => t.length === 0)) return;
    // The problems of the form that was meant: an object's, when an object was given.
    const meant = tries.findIndex((t) => !t.some((issue) => issue.code === 'type' && issue.path === path));
    issues.push(...tries[Math.max(0, meant)]);
    return;
  }
  if ('const' in schema && value !== schema.const) {
    if (path === 'schemaVersion' && typeof value === 'number' && value > schema.const) {
      return void error('newer-schema', 'This skin was made for a newer Whity.', 'Update Whity, or build the skin with this version of the SDK.');
    }
    return void error('value', `${where} must be ${JSON.stringify(schema.const)}.`, `Set it to ${JSON.stringify(schema.const)}.`);
  }
  if (schema.enum && !schema.enum.includes(value)) {
    const near = typeof value === 'string' ? closest(value, schema.enum.map(String)) : null;
    return void error('value', `${where} is ${JSON.stringify(value)}, which isn't one of the choices.`, `${near ? `Did you mean "${near}"? ` : ''}Choose one of: ${schema.enum.join(', ')}.`);
  }
  const type = Array.isArray(value) ? 'array' : value === null ? 'null' : typeof value;
  if (schema.type && type !== schema.type) {
    return void error('type', `${where} must be ${{ object: 'an object', array: 'a list', string: 'text', boolean: 'true or false' }[schema.type as string] ?? schema.type}.`, schema.type === 'boolean' ? 'Write true or false, without quotes.' : `Write it like this: ${sample(schema0)}`);
  }
  if (type === 'string') {
    const text = value as string;
    if (schema.maxLength && text.length > schema.maxLength) error('length', `${where} is longer than ${schema.maxLength} characters.`, 'Shorten it.');
    if (schema.minLength && text.trim().length < schema.minLength) error('empty', `${where} is empty.`, 'Write something, or leave the key out.');
    else if (schema.pattern && !new RegExp(schema.pattern).test(text)) error(...pattern(schema0.$ref, path, text));
  }
  if (type === 'array') {
    const list = value as unknown[];
    if (schema.minItems && list.length < schema.minItems) error('empty', `${where} needs at least ${schema.minItems}.`, 'Add one, or leave the key out.');
    if (schema.maxItems && list.length > schema.maxItems) error('length', `${where} has more than ${schema.maxItems}.`, 'Remove some.');
    list.forEach((item, i) => check(item, schema.items, `${path}[${i}]`, issues));
  }
  if (type === 'object') {
    const object = value as Record<string, unknown>;
    const join = (key: string) => (path === '' ? key : `${path}.${key}`);
    for (const key of schema.required ?? []) {
      if (object[key] === undefined) issues.push({ level: 'error', code: 'missing', path: join(key), message: `${join(key)} is missing.`, fix: `Add ${join(key)}.` });
    }
    if (schema.maxProperties && Object.keys(object).length > schema.maxProperties) error('length', `${where} has more than ${schema.maxProperties} entries.`, 'Remove some.');
    for (const [key, item] of Object.entries(object)) {
      if (item === undefined) continue;
      if (schema.properties?.[key]) check(item, schema.properties[key], join(key), issues);
      else if (schema.additionalProperties === false) {
        const near = closest(key, Object.keys(schema.properties ?? {}));
        issues.push({ level: 'error', code: 'unknown-key', path: join(key), message: `${join(key)} isn't part of a skin.`, fix: near ? `Did you mean "${near}"?` : `Remove it. Allowed here: ${Object.keys(schema.properties ?? {}).join(', ')}.` });
      } else {
        if (schema.propertyNames?.pattern && !new RegExp(schema.propertyNames.pattern).test(key)) error('key', `${where}: "${key}" isn't a name it can hold.`, 'Check the name.');
        if (typeof schema.additionalProperties === 'object') check(item, schema.additionalProperties, join(key), issues);
      }
    }
  }
}

/** What a value looks like, for somebody who has only the message: `{ "en": "…", "ar": "…" }`. */
function sample(schema0: Schema): string {
  const schema: Schema = schema0.$ref ? (SKIN_SCHEMA as Schema).$defs[schema0.$ref.slice(8)] : schema0;
  if (schema.anyOf) return sample(schema.anyOf[0]);
  if (schema.enum) return JSON.stringify(schema.enum[0]);
  if (schema.type === 'boolean') return 'true';
  if (schema.type === 'array') return `[${sample(schema.items)}]`;
  if (schema.type !== 'object') return String(schema.pattern).startsWith('^assets/') ? '"assets/…"' : '"…"';
  if (!schema.properties) return `{ "…": ${typeof schema.additionalProperties === 'object' ? sample(schema.additionalProperties) : '…'} }`;
  // A picture's versions for a language are a second step.
  const keys = Object.keys(schema.properties).filter((key) => !(schema.properties.light && (key === 'en' || key === 'ar')));
  return `{ ${keys.map((key) => `"${key}": ${sample(schema.properties[key])}`).join(', ')} }`;
}

function pattern(ref: string | undefined, path: string, text: string): [string, string, string] {
  const name = ref?.slice(8);
  if (name === 'hex') return ['colour', `${path} is "${text}", not a colour like #0e7c66.`, 'Write six hex digits. For oklch(), hsl() or a token file use themeFromCssVariables or themeFromDesignTokens.'];
  if (name === 'asset') return ['asset-path', `${path} is "${text}", which isn't a file in the skin's assets folder.`, 'Use a path like assets/art.svg. A skin can\'t load anything from another address.'];
  if (name === 'iconFile') return ['icon-file', `${path} is "${text}", which can't be an app's icon.`, 'Use an SVG or PNG in the skin\'s assets folder, square, with its background to the edges.'];
  if (name === 'iconSvg') return ['icon-file', `${path} is "${text}", which can't be an icon.`, 'Use an SVG in the skin\'s assets folder. Only its shape is used, in the colour of the text beside it.'];
  if (name === 'face') return ['face', `${path} is "${text}", which isn't a font Whity knows.`, 'Use skin:<id> for a font listed in `fonts`, or a face Whity hosts.'];
  if (name === 'text') return ['text', `${path} has < > { or } in it.`, 'Use plain text.'];
  if (path === 'id' || path === 'extends') return ['id', `${path} is "${text}".`, 'Use vendor.name in lowercase letters, digits and hyphens.'];
  if (path === 'version') return ['version', `version is "${text}".`, 'Use a version like 1.0.0.'];
  return ['pattern', `${path} is "${text}", which doesn't fit.`, 'Check it against the schema.'];
}

/** What the schema can't say: fonts cover their scripts, files exist, Arabic isn't forgotten. */
function meaning(skin: Skin, options: ValidateOptions, issues: SkinIssue[]): void {
  const add = (level: SkinIssue['level'], code: string, path: string, message: string, fix: string) => issues.push({ level, code, path, message, fix });
  if (skin.extends && !options.base) add('warning', 'base-not-loaded', 'extends', `${skin.extends} wasn't given, so its choices aren't checked here.`, 'Pass the base skin as `base`.');
  if (skin.extends && options.base && options.base.id !== skin.extends) add('error', 'base', 'extends', `extends names ${skin.extends}, but ${options.base.id} was given.`, 'Give the skin it names.');
  if (options.base?.extends) add('error', 'base-chain', 'extends', `${options.base.id} starts from another skin itself.`, 'Start from a complete skin. One step of inheritance keeps it clear where a value comes from.');
  const fonts = new Map<string, SkinFont>([...(options.base?.fonts ?? []), ...(skin.fonts ?? [])].map((f) => [f.id, f]));

  (skin.fonts ?? []).forEach((font, i) => {
    const at = `fonts[${i}]`;
    if (!font.files.some((f) => f.weight !== 500)) add('error', 'font-weight', `${at}.files`, `${font.family} has neither a 400 nor a 600 file.`, 'Add the regular cut as 400 or the strong cut as 600.');
    if (font.licence.id !== 'commercial' && !font.licence.file) {
      add('error', 'font-licence', `${at}.licence`, `${font.family} is open, and its licence asks for its text to travel with it.`, 'Put the licence text in `assets/` and name it in `licence.file`.');
    }
    if (font.licence.id === 'commercial' && (!font.licence.holder || font.licence.webUse !== true)) {
      add('error', 'font-licence', `${at}.licence`, `${font.family} is a commercial font, and the skin doesn't say who holds a licence that covers web use.`, 'Fill in `holder` and set `webUse: true` once you have checked the licence.');
    }
    for (const file of font.files) if (!file.path.endsWith('.woff2')) add('error', 'font-file', `${at}.files`, `${file.path} isn't a woff2 file.`, 'Convert the font to woff2.');
  });

  const own = [...fonts.values()];
  for (const [key, use, asked] of [['headingWeight', 'heading', skin.typography?.headingWeight], ['labelWeight', 'labels', skin.typography?.labelWeight]] as const) {
    if (asked === undefined || (asked >= 400 && asked <= 600)) continue;
    // What the base names counts: a child may only change the weight.
    const both = { ...skin, typography: { ...options.base?.typography, ...skin.typography } };
    if ((skin.extends && !options.base) || weightsOf(both, use, own).has(asked)) continue;
    add('error', 'font-weight', `typography.${key}`, `typography.${key} is ${asked}, but no font of yours for ${use} has a file at ${asked}. Whity's own faces have 400, 500 and 600.`, `Add the ${asked} cut to \`fonts\` and name it in \`typography.${use}\`, or choose 400, 500 or 600.`);
  }

  for (const use of ['body', 'heading', 'labels'] as const) {
    for (const script of ['latin', 'arabic'] as const) {
      const face = skin.typography?.[use]?.[script];
      if (face === undefined) continue;
      const path = `typography.${use}.${script}`;
      if (face.startsWith('skin:')) {
        const font = fonts.get(face.slice(5));
        if (!font) add('error', 'font-missing', path, `${path} names ${face}, but \`fonts\` has no "${face.slice(5)}".`, fonts.size > 0 ? `Use one of: ${[...fonts.keys()].map((id) => `skin:${id}`).join(', ')}.` : 'Add the font to `fonts`.');
        else if (!font.scripts.includes(script)) add('error', 'font-script', path, `${font.family} has no ${script === 'arabic' ? 'Arabic' : 'Latin'} letters, so that text would fall back to a system font.`, `Choose another face for ${script}, for example ${script === 'arabic' ? 'noto-sans-arabic' : 'noto-sans'}.`);
      } else if (!(script === 'arabic' ? ARABIC_FACES : LATIN_FACES).includes(face as never)) {
        add('error', 'font-script', path, `${face} isn't one of Whity's ${script === 'arabic' ? 'Arabic' : 'Latin'} faces.`, `Choose one of: ${(script === 'arabic' ? ARABIC_FACES : LATIN_FACES).join(', ')}.`);
      }
    }
  }

  if (options.hasAsset) {
    for (const [path, file] of assetsOf(skin)) if (!options.hasAsset(file)) add('error', 'asset-missing', path, `${file} isn't in the skin's folder.`, 'Add the file or correct the path.');
  }
  (skin.shell?.menus ?? []).forEach((menu, i) =>
    menu.items.forEach(({ id }, j) => {
      if (id.startsWith('plugin-') || (MENU_IDS as readonly string[]).includes(id)) return;
      const near = closest(id, MENU_IDS);
      add('warning', 'unknown-menu-id', `shell.menus[${i}].items[${j}].id`, `Whity has no menu entry "${id}", so it won't show.`, `${near ? `Did you mean "${near}"? ` : ''}A plugin's own screen is plugin-<its feature id>.`);
    })
  );
  if (options.texts) {
    const known = Object.keys(options.texts);
    const domains = new Set(known.map((key) => key.split(':')[0]));
    for (const key of Object.keys(skin.words?.strings ?? {})) {
      const domain = key.split(':')[0];
      if (!domains.has(domain) || options.texts[key] !== undefined) continue;
      const near = closest(key, known.filter((k) => k.startsWith(`${domain}:`)));
      add('warning', 'unknown-text', `words.strings.${key}`, `This Whity has no text "${key}", so these words won't show.`, near ? `Did you mean "${near}"?` : 'Find the key by its words with: whity skin words "<the words>"');
    }
  }
  walkBilingual(skin, '', (path) => add('warning', 'no-arabic', path, `${path} has no Arabic.`, 'Add `ar`. Until then Arabic readers see the English.'));
  const logo = skin.brand?.logo;
  if (logo && !logo.en && !logo.ar) {
    add('warning', 'one-language-logo', 'brand.logo', 'The logo is one file for English and Arabic, so if it has letters in it, half of your readers see the other alphabet.', 'Put the other wordmark in `brand.logo.ar` or `brand.logo.en`. If one file is right for both, name the same file there.');
  }
  for (const [path, art] of picturesOf(skin)) {
    for (const lang of ['en', 'ar'] as const) {
      if (art.dark && art[lang] && !art[lang].dark) add('warning', 'no-dark-version', `${path}.${lang}.dark`, `${path}.${lang} has no dark file, so its light one shows on dark grounds too.`, `Add \`${path}.${lang}.dark\`.`);
    }
  }
  if (skin.signIn?.layout === 'cover' && !(skin.signIn.artwork ?? options.base?.signIn?.artwork)) add('warning', 'no-artwork', 'signIn.artwork', 'The cover sign-in has no artwork, so it shows a plain brand colour.', 'Add `signIn.artwork`.');
  if (!skin.brand?.colour && !skin.theme?.colour?.seeds?.primary && !options.base) add('warning', 'no-colour', 'brand.colour', "No colour is set, so the skin keeps Whity's blue.", 'Set `brand.colour`.');
}

/** Every picture that can have a version for a language, with where it is. */
function picturesOf(skin: Skin): [string, Picture][] {
  const drawings = Object.entries(skin.art ?? {}).map(([name, art]): [string, Picture | undefined] => [`art.${name}`, typeof art === 'string' ? undefined : art]);
  const { logo, mark, standalone, loader } = skin.brand ?? {};
  const all: [string, Picture | undefined][] = [['brand.logo', logo], ['brand.mark', mark], ['brand.standalone', standalone], ['brand.loader', loader], ['signIn.artwork', skin.signIn?.artwork], ...drawings];
  return all.filter((entry): entry is [string, Picture] => entry[1] !== undefined);
}

/** Every file a skin names, with where it names it. */
export function assetsOf(skin: Skin): [string, string][] {
  const out: [string, string][] = [];
  const pair = (path: string, art?: PictureFiles) => {
    if (art?.light) out.push([`${path}.light`, art.light]);
    if (art?.dark) out.push([`${path}.dark`, art.dark]);
  };
  for (const [path, art] of picturesOf(skin)) {
    pair(path, art);
    pair(`${path}.en`, art.en);
    pair(`${path}.ar`, art.ar);
  }
  for (const [name, art] of Object.entries(skin.art ?? {})) if (typeof art === 'string') out.push([`art.${name}`, art]);
  for (const [name, file] of Object.entries(skin.brand?.icon ?? {})) out.push([`brand.icon.${name}`, file as string]);
  for (const [name, file] of Object.entries(skin.icons?.files ?? {})) out.push([`icons.files.${name}`, file]);
  (skin.fonts ?? []).forEach((font, i) => {
    font.files.forEach((f, j) => out.push([`fonts[${i}].files[${j}].path`, f.path]));
    if (font.licence.file) out.push([`fonts[${i}].licence.file`, font.licence.file]);
  });
  return out;
}

function walkBilingual(value: unknown, path: string, found: (path: string) => void): void {
  if (typeof value !== 'object' || value === null) return;
  const object = value as Record<string, unknown>;
  if (typeof object.en === 'string') {
    if (typeof object.ar !== 'string') found(path);
    return;
  }
  for (const [key, item] of Object.entries(object)) walkBilingual(item, Array.isArray(value) ? `${path}[${key}]` : path === '' ? key : `${path}.${key}`, found);
}

const PLAIN: Record<string, string> = {
  primary: 'the main button and links', 'primary-foreground': 'the label on the main button', brand: 'the brand colour',
  'brand-foreground': 'text on the brand colour', 'primary-tint-foreground': 'text on the soft brand tint',
  'sidebar-primary-foreground': 'the open page in the menu', ring: 'the focus ring', highlight: 'the marker on the open tab',
  heading: 'headings', link: 'text links', 'muted-foreground': 'quiet text', input: 'the edge of a field', tertiary: 'the accent colour',
  'on-highlighter': 'text on the highlighter', ink: 'your ink', background: 'the page', card: 'cards', sidebar: 'the menu', foreground: 'text',
  'primary-tint': 'the soft brand tint', 'sidebar-primary': 'the open page\'s fill', 'primary-hover': 'the main button while pointed at',
  'primary-pressed': 'the main button while pressed',
  muted: 'the quiet ground', 'table-header': 'the heading row of a table', 'sidebar-accent': 'the menu row pointed at', 'sidebar-accent-foreground': 'text on the menu row pointed at',
};
const say = (role: string | undefined): string => (role ? (PLAIN[role] ?? role) : 'its background');
const upper = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);

/** Text no guard rail looks at yet. Reported first: a new guard would change the colours of skins in use. */
const REPORTED_TEXT = [['muted', 'muted-foreground'], ['table-header', 'muted-foreground'], ['sidebar-accent', 'sidebar-accent-foreground']] as const;

/**
 * Pairs that are hard to see and stay as they are: the text above, and a chart
 * colour of the skin's own on a card. Whity's own colours are not the skin's to fix.
 */
function weakPairs(resolved: ResolvedSkin): SkinIssue[] {
  return (['light', 'dark'] as const).flatMap((mode) => {
    const own = resolved.colours[mode];
    const whitys = BASE_COLOURS[mode];
    const weak = (on: string, role: string, needed: number, code: string, fix: string): SkinIssue[] => {
      const [ground, ink] = [own[on], own[role]];
      if (!ground || !ink || (ground === whitys[on] && ink === whitys[role])) return [];
      const ratio = Math.floor(contrast(ground, ink) * 100) / 100;
      return ratio >= needed
        ? []
        : [{ level: 'warning', code, path: `theme.colour.overrides.${mode}.${role}`, mode, was: ink, ratio, needed, message: `${upper(say(role))} (${ink}) is hard to see on ${say(on)} in ${mode} mode (contrast ${ratio}, needs ${needed}). Whity leaves it as it is.`, fix }];
    };
    return [
      ...REPORTED_TEXT.flatMap(([on, role]) => weak(on, role, 4.5, 'contrast-kept', `Choose a ${role} further from ${say(on)}.`)),
      ...['chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5']
        .filter((role) => own[role] !== whitys[role])
        .flatMap((role) => weak('card', role, 3, 'chart-contrast', 'Fine for a light step in a range from light to dark. Otherwise choose a stronger colour.')),
    ];
  });
}

/** A guard rail's change as a sentence a developer can act on. */
export function explain(a: Adjustment): SkinIssue {
  const numbers = a.ratio !== undefined ? ` (contrast ${a.ratio}, needs ${a.needed})` : '';
  const base = { path: `theme.colour.overrides.${a.mode}.${a.role}`, mode: a.mode, was: a.was, now: a.now, ratio: a.ratio, needed: a.needed };
  const against = say(a.against);
  switch (a.change) {
    case 'unknown-role': {
      const near = closest(a.role, COLOUR_ROLES);
      return { ...base, level: 'warning', code: 'unknown-role', message: `${a.role} isn't a colour a skin can set, so ${a.was} is left out in ${a.mode} mode.`, fix: near ? `Did you mean "${near}"?` : 'Remove it.' };
    }
    case 'seed-kept':
      return { ...base, level: 'warning', code: 'contrast-kept', message: `${upper(say(a.role))} stays ${a.was}, as you asked, but it is hard to see on ${against} in ${a.mode} mode${numbers}.`, fix: 'Leave out `exactSeeds` to let Whity adjust it, or use the colour only as a surface.' };
    case 'brand-large-text':
      return { ...base, path: 'brand.colour', level: 'warning', code: 'brand-large-text', message: `Your brand colour ${a.was} is kept exactly. Small text can't reach ${a.needed} on it in black or white (best is ${a.ratio}), so large titles and artwork use it as it is, and menus and buttons use the nearest shade that can be read.`, fix: 'Nothing to do.' };
    case 'chart-colours-kept':
      return { ...base, level: 'changed', code: 'chart-colours', message: `Charts use your main colour first and Whity's for the rest in ${a.mode} mode: all of yours together would look alike to people who are colour-blind.`, fix: 'Give `seeds.secondary` and `seeds.tertiary` hues further apart.' };
    case 'override-dropped':
      return { ...base, level: 'changed', code: 'contrast', message: `${upper(say(a.role))} can't be ${a.was} in ${a.mode} mode: it is too close to ${against}${numbers}. Whity used ${a.now ?? 'its own colour'} instead.`, fix: `Choose a ${a.role} further from ${against}, or remove the override.` };
    default:
      return { ...base, level: 'changed', code: 'contrast', message: `${upper(say(a.role))}: ${a.was} is hard to read against ${against} in ${a.mode} mode${numbers}. Whity uses ${a.now}.`, fix: `Set ${`theme.colour.overrides.${a.mode}.${a.role}`} yourself if you want a different one. Your brand colour is not changed.` };
  }
}

/** The closest known word, for "did you mean". */
export function closest(word: string, known: readonly string[]): string | null {
  let best: [string, number] | null = null;
  for (const k of known) {
    const d = distance(word.toLowerCase(), k.toLowerCase());
    if (d <= Math.max(1, Math.floor(k.length / 3)) && (best === null || d < best[1])) best = [k, d];
  }
  return best?.[0] ?? null;
}

function distance(a: string, b: string): number {
  let row = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const next = [i];
    for (let j = 1; j <= b.length; j++) next[j] = Math.min(next[j - 1] + 1, row[j] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    row = next;
  }
  return row[b.length];
}
