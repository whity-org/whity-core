/**
 * The skin in the branding answer (WHIT-1722, docs/design/50-skins.md),
 * checked again here before any of it reaches the page: closed lists for
 * variants, one address pattern for files, plain text for words.
 */
import {
  COMPONENT_VARIANTS,
  HEADING_CASES,
  HEADING_MARKS,
  HEADING_SCALES,
  HEADING_WEIGHTS,
  ICON_CHOICES,
  LABEL_WEIGHTS,
  NUMBER_FACES,
  SHELL_LAYOUTS,
  SHELL_TONES,
  SIGN_IN_LAYOUTS,
  TEXT_LINES,
  artCss,
  artIn,
  iconCss,
  skinFontCss,
  type Art,
  type ArtFiles,
  type Bilingual,
  type SkinMenu,
  type SkinPayload,
} from '@whity/plugin-sdk/skin';

/** Only a type: branding.ts reads this module. */
type Branding = import('@/lib/branding').Branding;

const ASSET_RE = /^\/api\/v1\/skins\/[a-z0-9.-]+\/[A-Za-z0-9_-]+\.(?:svg|png|webp|jpg|woff2)\?v=[0-9A-Za-z.+%-]+$/;
const ATTRIBUTES: Record<string, readonly string[]> = {
  ...COMPONENT_VARIANTS,
  tone: SHELL_TONES,
  'heading-case': HEADING_CASES,
  'heading-scale': HEADING_SCALES,
  'heading-weight': ['standard', 'bold', ...HEADING_WEIGHTS.map(String)],
  numbers: NUMBER_FACES,
  'label-weight': ['standard', ...LABEL_WEIGHTS.map(String)],
  'heading-mark': HEADING_MARKS,
  'text-line': TEXT_LINES,
  ...Object.fromEntries(Object.entries(ICON_CHOICES).map(([name, values]) => [`icon-${name}`, values])),
};

type Raw = Record<string, unknown>;
const object = (raw: unknown): Raw => (typeof raw === 'object' && raw !== null && !Array.isArray(raw) ? (raw as Raw) : {});
const url = (raw: unknown): string | null => (typeof raw === 'string' && ASSET_RE.test(raw) ? raw : null);
const oneOf = (list: readonly string[], raw: unknown): string => (typeof raw === 'string' && list.includes(raw) ? raw : list[0]);

function words(raw: unknown): Bilingual | null {
  const { en, ar } = object(raw);
  return typeof en === 'string' ? { en, ...(typeof ar === 'string' ? { ar } : {}) } : null;
}

function files(raw: unknown): ArtFiles | null {
  const light = url(object(raw).light);
  return light === null ? null : { light, dark: url(object(raw).dark) };
}

function art(raw: unknown): Art | null {
  const own = files(raw);
  const en = files(object(raw).en);
  const ar = files(object(raw).ar);
  return own === null ? null : { ...own, ...(en ? { en } : {}), ...(ar ? { ar } : {}) };
}

function icon(raw: unknown): SkinPayload['brand']['icon'] {
  const app = url(object(raw).app);
  return app === null ? null : { app, maskable: url(object(raw).maskable), tab: url(object(raw).tab) };
}

const list = (raw: unknown): Raw[] => (Array.isArray(raw) ? raw.map(object) : []);

/** The branding answer's `skin`, or null when there is none or it is malformed. */
export function parseSkin(raw: unknown): SkinPayload | null {
  const skin = object(raw);
  const name = words(skin.name);
  if (typeof skin.id !== 'string' || typeof skin.version !== 'string' || name === null) return null;
  const attributes = object(skin.attributes);
  const brand = object(skin.brand);
  const shell = object(skin.shell);
  const signIn = object(skin.signIn);
  return {
    id: skin.id,
    version: skin.version,
    name,
    attributes: Object.fromEntries(Object.entries(ATTRIBUTES).map(([key, values]) => [key, oneOf(values, attributes[key])])),
    fonts: list(skin.fonts).map((font) => ({
      variable: String(font.variable),
      family: String(font.family),
      faces: list(font.faces).flatMap((face) => {
        const at = url(face.url);
        return at === null ? [] : [{ url: at, weight: Number(face.weight), script: face.script === 'arabic' || face.script === 'latin' ? face.script : null }];
      }),
    })),
    brand: { name: words(brand.name), logo: art(brand.logo), mark: art(brand.mark), standalone: art(brand.standalone), icon: icon(brand.icon), loader: art(brand.loader) },
    shell: {
      layout: oneOf(SHELL_LAYOUTS, shell.layout),
      tone: oneOf(SHELL_TONES, shell.tone),
      menus: list(shell.menus).map(
        (menu): SkinMenu => ({
          roles: Array.isArray(menu.roles) ? menu.roles.map(String) : [],
          items: list(menu.items).map((item) => ({ id: String(item.id), label: words(item.label) ?? undefined, ...(item.open === true ? { open: true } : {}) })),
          rest: menu.rest === 'more' ? 'more' : 'after',
        })
      ),
    },
    signIn: { layout: oneOf(SIGN_IN_LAYOUTS, signIn.layout), artwork: art(signIn.artwork), headline: words(signIn.headline), message: words(signIn.message) },
    art: { empty: art(object(skin.art).empty), error: art(object(skin.art).error), home: art(object(skin.art).home) },
    icons: Object.fromEntries(Object.entries(object(skin.icons)).flatMap(([icon, file]) => {
      const at = url(file);
      return at === null ? [] : [[icon, at]];
    })),
    words: {
      strings: Object.fromEntries(Object.entries(object(object(skin.words).strings)).flatMap(([key, value]) => {
        const text = words(value);
        return text === null ? [] : [[key, text]];
      })),
    },
  };
}

/** `data-skin-*` for the root element; none without a skin, so skin.css stays silent. */
export function skinAttributes(skin: SkinPayload | null | undefined): Record<string, string> {
  if (!skin) return {};
  return {
    'data-skin': skin.id,
    ...Object.fromEntries(Object.entries(skin.attributes).map(([name, value]) => [`data-skin-${name}`, value])),
    ...(skin.art.empty ? { 'data-skin-empty-art': '' } : {}),
    ...(skin.brand.loader ? { 'data-skin-loader': '' } : {}),
  };
}

/** The skin's own fonts and pictures as CSS. Every address passed {@link parseSkin}. */
export function skinStyleCss(skin: SkinPayload | null): string {
  if (skin === null) return '';
  return skinFontCss(skin.fonts) + artCss('empty-art', skin.art.empty) + artCss('loader', skin.brand.loader) + iconCss(skin.icons);
}

/** The menu for a person's roles: one naming a role of theirs, else the `*` one. */
export function menuForRoles(skin: SkinPayload | null | undefined, roles: readonly string[]): SkinMenu | null {
  const held = roles.map((role) => role.toLowerCase());
  const menus = skin?.shell.menus ?? [];
  return menus.find((menu) => menu.roles.some((role) => held.includes(role.toLowerCase()))) ?? menus.find((menu) => menu.roles.includes('*')) ?? null;
}

/** A bilingual text in the reading language, falling back to English. */
export function inLanguage(text: Bilingual | null | undefined, language: string | null): string | null {
  return text ? ((language === 'ar' ? text.ar : undefined) ?? text.en) : null;
}

/**
 * The branding with the skin's pictures for one reading language. A logo set
 * by hand is untouched: the server leaves the skin's out when there is one.
 */
export function brandingIn(branding: Branding, language: string | null): Branding {
  const { skin } = branding;
  if (!skin) return branding;
  const logo = artIn(skin.brand.logo, language);
  const mark = artIn(skin.brand.mark, language);
  return {
    ...branding,
    ...(logo ? { logoWideUrl: logo.light, logoWideDarkUrl: logo.dark } : {}),
    ...(mark ? { logoSquareUrl: mark.light, logoSquareDarkUrl: mark.dark } : {}),
    skin: {
      ...skin,
      brand: { ...skin.brand, logo, mark, standalone: artIn(skin.brand.standalone, language) },
      signIn: { ...skin.signIn, artwork: artIn(skin.signIn.artwork, language) },
      art: { empty: artIn(skin.art.empty, language), error: artIn(skin.art.error, language), home: artIn(skin.art.home, language) },
    },
  };
}

export interface ThemeTokens {
  light: Record<string, string>;
  dark: Record<string, string>;
  vars: Record<string, string>;
}

/** The theme's colours and values as plain text, for `host.skin`. */
/**
 * The one colour a brand is known by (an installed app's bar and icon): the
 * main colour set by hand, else the chosen theme's or skin's own, else null
 * for Whity Blue. The same rule as Branding::brandColour().
 */
export function brandColour(mainColor: unknown, theme: ThemeTokens): string | null {
  const found = [mainColor, theme.light.brand, theme.light.primary].find((value) => typeof value === 'string' && /^#[0-9a-fA-F]{6}$/.test(value));
  return typeof found === 'string' ? found.toLowerCase() : null;
}

export function parseTokens(raw: unknown): ThemeTokens {
  const strings = (value: unknown) =>
    Object.fromEntries(Object.entries(object(value)).filter((entry): entry is [string, string] => typeof entry[1] === 'string'));
  const theme = object(raw);
  return { light: strings(theme.light), dark: strings(theme.dark), vars: strings(theme.vars) };
}
