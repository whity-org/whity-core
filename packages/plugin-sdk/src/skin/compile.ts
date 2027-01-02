/**
 * A skin resolved: what the web app, a plugin screen, an email and a document
 * read. The PHP side is Whity\Core\Skin\SkinCompiler; test/fixtures holds one
 * answer both must give.
 */
import { BASE_COLOURS } from '#skin/base.generated';
import { bestLabel, contrast, moveAway, NEAR_BLACK, WHITE, type Tokens } from '#skin/colour';
import { compileTheme, fontStack, themeFaces, type Adjustment, type Mode } from '#skin/theme';
import { COMPONENT_VARIANTS, ICON_CHOICES, type AppIcon, type AssetPath, type Bilingual, type FaceRef, type Picture, type Skin, type SkinMenu, type ThemeChoices } from '#skin/types';

/** What the app needs beside the theme's tokens. Every value comes from a closed list, a checked text or a file of the skin's. */
export interface SkinPayload {
  id: string;
  version: string;
  name: Bilingual;
  /** `data-skin-<name>` attributes on the page: component variants, shell tone, heading case. */
  attributes: Record<string, string>;
  fonts: { variable: string; family: string; faces: { url: string; weight: number; script: 'latin' | 'arabic' | null }[] }[];
  brand: { name: Bilingual | null; logo: Art | null; mark: Art | null; standalone: Art | null; icon: { app: string; maskable: string | null; tab: string | null } | null; loader: Art | null };
  shell: { layout: string; tone: string; menus: SkinMenu[] };
  signIn: { layout: string; artwork: Art | null; headline: Bilingual | null; message: Bilingual | null };
  art: { empty: Art | null; error: Art | null; home: Art | null };
  /** The skin's own icons: a name to its file's address (SDK 1.257). */
  icons: Record<string, string>;
  words: { strings: Record<string, Bilingual> };
}
export interface ArtFiles {
  light: string;
  dark: string | null;
}
/** A picture's addresses. A language is there only when it has files of its own; {@link artIn} chooses. */
export interface Art extends ArtFiles {
  en?: ArtFiles;
  ar?: ArtFiles;
}

/** The files of a picture for a reading language: its own, else the default ones. */
export function artIn(art: Art | null | undefined, language: string | null): ArtFiles | null {
  const own = language === 'ar' ? art?.ar : language === 'en' ? art?.en : undefined;
  return own ?? (art ? { light: art.light, dark: art.dark } : null);
}

export interface ResolvedSkin {
  payload: SkinPayload;
  /** Only the colours that differ from Whity's, per mode, as the app's stylesheet takes them. */
  theme: { light: Tokens; dark: Tokens; vars: Tokens };
  /** Every colour per mode, Whity's filled in: what a canvas, a chart or an email reads. */
  colours: { light: Tokens; dark: Tokens };
  adjustments: Adjustment[];
}

export interface CompileOptions {
  /** Turns a path in the skin into an address. Default: the path itself. */
  assetUrl?: (path: AssetPath) => string;
  base?: Skin;
}

/** One step of inheritance: objects merge key by key; lists, values and whole pictures replace. */
export function resolveSkin(skin: Skin, base?: Skin): Skin {
  if (!base) return skin;
  const merge = (low: unknown, high: unknown): unknown => {
    if (high === undefined) return low;
    const plain = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
    // A child's logo never shows its base's dark or Arabic one, nor its icon its base's other shapes.
    if (!plain(low) || !plain(high) || typeof high.light === 'string' || typeof high.app === 'string') return high;
    return Object.fromEntries([...new Set([...Object.keys(low), ...Object.keys(high)])].map((k) => [k, merge(low[k], high[k])]));
  };
  const { extends: _done, description: _d, author: _a, ...rest } = base;
  const merged = merge(rest, skin) as Skin;
  // Nor does a child with its own logo or mark sign people in under its base's.
  if (merged.brand) {
    const brand = { ...merged.brand };
    if (skin.brand?.logo && !skin.brand.standalone) delete brand.standalone;
    if (skin.brand?.mark && !skin.brand.icon) delete brand.icon;
    merged.brand = brand;
  }
  // Both lists of fonts: the child may use its base's.
  const fonts = [...(base.fonts ?? []).filter((f) => !skin.fonts?.some((g) => g.id === f.id)), ...(skin.fonts ?? [])];
  return { ...merged, ...(fonts.length > 0 ? { fonts } : {}) };
}

/** The label for a ground: the brand's ink where it reads at least as well as white, else black or white. */
function labelOn(ground: string, ink: string | undefined): string {
  const enough = Math.max(contrast(WHITE, ground), Math.min(4.5, contrast(NEAR_BLACK, ground)));
  return ink !== undefined && contrast(ink, ground) >= enough ? ink : bestLabel(ground);
}

/** The weights of the skin's own files in the faces a use names; labels and headings without a face use the body's. */
export function weightsOf(skin: Skin, use: 'heading' | 'labels', fonts = skin.fonts): Set<number> {
  const type = skin.typography ?? {};
  const refs = (['latin', 'arabic'] as const).map((script) => type[use]?.[script] ?? type.body?.[script]);
  return new Set((fonts ?? []).filter((f) => refs.includes(`skin:${f.id}`)).flatMap((f) => f.files.map((file) => file.weight)));
}

/** The theme choices of a skin with its brand colour as the main one. */
export function themeOf(skin: Skin): ThemeChoices {
  const theme = skin.theme ?? {};
  const colour = skin.brand?.colour;
  if (!colour || theme.colour?.seeds?.primary) return theme;
  return { ...theme, colour: { ...theme.colour, seeds: { ...theme.colour?.seeds, primary: colour } } };
}

export function compileSkin(input: Skin, options: CompileOptions = {}): ResolvedSkin {
  const skin = resolveSkin(input, options.base);
  const url = options.assetUrl ?? ((path: string) => path);
  const files = (a: { light: AssetPath; dark?: AssetPath }): ArtFiles => ({ light: url(a.light), dark: a.dark ? url(a.dark) : null });
  const art = (a?: Picture | AssetPath): Art | null => {
    if (!a) return null;
    const all: Picture = typeof a === 'string' ? { light: a } : a;
    return { ...files(all), ...(all.en ? { en: files(all.en) } : {}), ...(all.ar ? { ar: files(all.ar) } : {}) };
  };
  const icon = (a?: AppIcon) => (a ? { app: url(a.app), maskable: a.maskable ? url(a.maskable) : null, tab: a.tab ? url(a.tab) : null } : null);
  const theme = themeOf(skin);
  const compiled = compileTheme(theme);
  const adjustments = [...compiled.adjustments];

  // The brand colour is a surface in both modes and is never changed.
  const exact = skin.brand?.colour?.toLowerCase();
  // White text sits on the ink, so it stays dark.
  const asked = skin.brand?.ink?.toLowerCase();
  const ink = asked ? moveAway(asked, WHITE, 7) : undefined;
  if (ink) {
    for (const mode of ['light', 'dark'] as const) compiled[mode].ink = ink;
    if (ink !== asked) adjustments.push({ mode: 'light', role: 'ink', change: 'darkened', was: asked, now: ink });
  }
  if (exact) {
    const best = labelOn(exact, ink);
    for (const mode of ['light', 'dark'] as const) {
      const own = theme.colour?.overrides?.[mode]?.['brand-foreground']?.toLowerCase();
      const reads = own !== undefined && contrast(own, exact) >= 4.5;
      if (own !== undefined && !reads) adjustments.push({ mode, role: 'brand-foreground', change: 'override-dropped', against: 'brand', was: own, now: best, ratio: Math.round(contrast(own, exact) * 100) / 100, needed: 4.5 });
      const label = reads ? own : best;
      // For small text on the brand (a brand-toned menu): the same colour, a step darker or lighter only where it must be.
      Object.assign(compiled[mode], { brand: exact, 'brand-foreground': label, 'brand-surface': moveAway(exact, label, 4.5) });
    }
    const ratio = Math.round(contrast(exact, best) * 100) / 100;
    if (ratio < 4.5) adjustments.push({ mode: 'light', role: 'brand', change: 'brand-large-text', was: exact, now: exact, ratio, needed: 4.5 });
  }

  // Text in the main colour: readable on the page, on cards and on the soft tint.
  for (const mode of ['light', 'dark'] as const) {
    if (compiled[mode].link !== undefined) continue;
    const all = { ...BASE_COLOURS[mode], ...compiled[mode] };
    let link = all.primary;
    for (const ground of ['background', 'card', 'primary-tint']) link = moveAway(link, all[ground], 4.5);
    // Always written: dark would otherwise inherit light's value through `:root`.
    compiled[mode].link = link;
    if (link !== all.primary) {
      const ratio = Math.round(Math.min(contrast(all.primary, all.background), contrast(all.primary, all.card)) * 100) / 100;
      adjustments.push({ mode, role: 'link', change: 'darkened', against: 'background', was: all.primary, now: link, ratio, needed: 4.5 });
    }
  }

  const type = skin.typography ?? {};
  const vars = { ...compiled.vars };
  const face = (ref: FaceRef | undefined, fallback: string) => (ref ? (ref.startsWith('skin:') ? `skin-${ref.slice(5)}` : ref) : fallback);
  const body = themeFaces(theme, false);
  const heading = themeFaces(theme, true);
  if (type.body) vars['font-sans'] = fontStack({ latin: face(type.body.latin, body.latin), arabic: face(type.body.arabic, body.arabic) });
  if (type.body || type.heading) {
    vars['font-heading'] = fontStack({
      latin: face(type.heading?.latin ?? type.body?.latin, heading.latin),
      arabic: face(type.heading?.arabic ?? type.body?.arabic, heading.arabic),
    });
  }

  if (type.labels) {
    vars['font-label'] = fontStack({
      latin: face(type.labels.latin ?? type.body?.latin, body.latin),
      arabic: face(type.labels.arabic ?? type.body?.arabic, body.arabic),
    });
  }

  // A heading font's own 700 is used without asking, in headings only (docs/design/50-skins.md, question 6).
  // A weight the brand names is used as it is, 600 too; "standard" is Whity's own, lighter on card titles.
  const headingWeight = type.headingWeight ?? (weightsOf(skin, 'heading').has(700) ? 700 : 'standard');

  // Half a marker leaves letters half on the page: they must read on both, or the whole line is marked.
  const all = fullColours(compiled.light, 'light');
  const mark = type.headingMark === 'marker' && contrast(all.heading ?? all.foreground, all.highlighter ?? all['primary-tint']) < 4.5 ? 'block' : (type.headingMark ?? 'none');

  const components = Object.fromEntries(Object.entries(COMPONENT_VARIANTS).map(([family, all]) => [family, skin.components?.[family as 'button'] ?? all[0]]));
  // Its words come with its colour; the button itself must show on the card.
  const action = components.action === 'plain' ? null : components.action;
  if (action && (['light', 'dark'] as const).some((mode) => {
    const colours: Tokens = { ...BASE_COLOURS[mode], ...compiled[mode] };
    const ground = { brand: colours.primary, ink: colours.ink ?? '#171717', tint: colours['primary-tint'] }[components.featured as 'brand'];
    return contrast(action === 'brand' ? colours.primary : (colours.highlighter ?? colours['primary-tint']), ground) < 3;
  })) components.action = 'plain';
  const icons = Object.fromEntries(Object.entries(ICON_CHOICES).map(([name, all]) => [`icon-${name}`, skin.icons?.[name as 'weight'] ?? all[0]]));
  const shell = { layout: skin.shell?.layout ?? 'sidebar', tone: skin.shell?.tone ?? 'page', menus: [...(skin.shell?.menus ?? [])] };
  return {
    payload: {
      id: skin.id,
      version: skin.version,
      name: skin.name,
      attributes: { ...components, tone: shell.tone, 'heading-case': type.headingCase ?? 'normal', 'heading-scale': type.headingScale ?? 'standard', 'heading-weight': headingWeight === 700 ? 'bold' : String(headingWeight), numbers: type.numbers ?? 'mono',
        'label-weight': type.labelWeight === undefined ? 'standard' : String(type.labelWeight), 'heading-mark': mark, 'text-line': type.textLine ?? 'standard', ...icons },
      fonts: (skin.fonts ?? []).map((font) => ({
        variable: `font-skin-${font.id}`,
        family: font.family,
        faces: font.files.map((f) => ({ url: url(f.path), weight: f.weight, script: f.script ?? null })),
      })),
      brand: { name: skin.brand?.name ?? null, logo: art(skin.brand?.logo), mark: art(skin.brand?.mark), standalone: art(skin.brand?.standalone), icon: icon(skin.brand?.icon), loader: art(skin.brand?.loader) },
      shell,
      signIn: { layout: skin.signIn?.layout ?? 'split', artwork: art(skin.signIn?.artwork), headline: skin.signIn?.headline ?? null, message: skin.signIn?.message ?? null },
      art: { empty: art(skin.art?.empty), error: art(skin.art?.error), home: art(skin.art?.home) },
      icons: Object.fromEntries(Object.entries(skin.icons?.files ?? {}).map(([name, file]) => [name, url(file)])),
      words: { strings: { ...skin.words?.strings } },
    },
    theme: { light: compiled.light, dark: compiled.dark, vars },
    colours: { light: fullColours(compiled.light, 'light'), dark: fullColours(compiled.dark, 'dark') },
    adjustments,
  };
}

/** Every colour role of a mode as #rrggbb: Whity's own, with the theme's on top. */
export function fullColours(changed: Tokens, mode: Mode): Tokens {
  return { ...BASE_COLOURS[mode], ...Object.fromEntries(Object.entries(changed).filter(([, value]) => /^#[0-9a-f]{6}$/.test(value))) };
}
