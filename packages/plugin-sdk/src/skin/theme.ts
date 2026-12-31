/**
 * Theme choices to design tokens, in the browser and in Node. A port of
 * src/Core/Theme/ThemeCompiler.php, so a skin can be checked and previewed
 * with no server. The server's answer is the one the app uses; both are held
 * to tests/Unit/Core/Theme/fixtures/compiled-themes.json.
 */
import { BASE_COLOURS } from '#skin/base.generated';
import { HEX_RE, NEAR_BLACK, WHITE, WHITY_BLUE, bestLabel, contrast, deriveMain, lightness, moveAway, oklchHex, onDark, toOklch, type Tokens } from '#skin/colour';
import { ARABIC_FACES, COLOUR_ROLES, FAMILIES, FONT_PAIRS, LATIN_FACES, type Shape, type ThemeChoices } from '#skin/types';

export type Mode = 'light' | 'dark';

/** Something a guard rail changed, with the numbers behind it. */
export interface Adjustment {
  mode: Mode;
  role: string;
  change: string;
  /** The role it is read against. */
  against?: string;
  was?: string;
  now?: string;
  /** Contrast before, and what is needed. */
  ratio?: number;
  needed?: number;
}

export interface CompiledTheme {
  light: Tokens;
  dark: Tokens;
  vars: Tokens;
  fonts: { body: string; heading: string };
  faces?: { latin?: string; arabic?: string };
  adjustments: Adjustment[];
}

/** Background role, text role: 4.5:1, or 7:1 with higher contrast. */
export const TEXT_PAIRS: readonly (readonly [string, string])[] = [
  ['background', 'foreground'], ['card', 'card-foreground'], ['popover', 'popover-foreground'],
  ['secondary', 'secondary-foreground'], ['accent', 'accent-foreground'], ['sidebar', 'sidebar-foreground'],
  ['background', 'muted-foreground'], ['card', 'muted-foreground'], ['primary', 'primary-foreground'],
  ['brand', 'brand-foreground'], ['primary-tint', 'primary-tint-foreground'],
  ['sidebar-primary', 'sidebar-primary-foreground'], ['primary-container', 'on-primary-container'],
  ['secondary-container', 'on-secondary-container'], ['tertiary', 'tertiary-foreground'],
  ['tertiary-container', 'on-tertiary-container'], ['background', 'heading'], ['card', 'heading'],
  ['background', 'link'], ['card', 'link'], ['primary-foreground', 'primary-hover'],
  ['primary-foreground', 'primary-pressed'], ['highlighter', 'on-highlighter'],
];
/** 3:1, or 4.5:1 with higher contrast. */
export const NON_TEXT_PAIRS: readonly (readonly [string, string])[] = [
  ['card', 'input'], ['background', 'ring'], ['card', 'ring'], ['background', 'highlight'], ['card', 'highlight'], ['sidebar', 'highlight'],
];
const LABELS = ['primary-foreground', 'brand-foreground', 'tertiary-foreground'];

const NEUTRAL_ROLES: Record<string, [number, number | null, number]> = {
  background: [0.95, 0.145, 1], foreground: [0.145, 0.985, 0.4], card: [0.995, 0.205, 0.6], 'card-foreground': [0.145, 0.985, 0.4],
  popover: [0.995, 0.205, 0.6], 'popover-foreground': [0.145, 0.985, 0.4], secondary: [0.97, 0.269, 1], 'secondary-foreground': [0.205, 0.985, 0.4],
  muted: [0.97, 0.269, 1], 'muted-foreground': [0.52, 0.708, 0.6], accent: [0.97, 0.269, 1], 'accent-foreground': [0.205, 0.985, 0.4],
  border: [0.922, null, 1], input: [0.66, 0.52, 0.6], sidebar: [0.985, 0.17, 1], 'sidebar-foreground': [0.145, 0.985, 0.4],
  'sidebar-accent': [0.97, 0.269, 1], 'sidebar-accent-foreground': [0.205, 0.985, 0.4], 'sidebar-border': [0.922, null, 1],
  divider: [0.94, null, 1], 'table-header': [0.975, 0.23, 1],
};
const SURFACES: readonly [number, number][] = [[1, 0.19], [0.985, 0.215], [0.97, 0.24], [0.955, 0.265], [0.94, 0.29]];
const CHARTS = { light: ['#f7a224', '#91dbf2', '#9d2398', '#35aa76'], dark: ['#f7a224', '#91dbf2', '#d25bcb', '#53c48e'] };
const DENSITY = { compact: [32, 36, 40, 44], standard: [32, 40, 44, 48], comfortable: [36, 44, 48, 52] } as const;
const SHAPE: Record<Shape, readonly number[]> = {
  square: [0, 0, 0, 0, 0, 0, 0, 0], crisp: [0.125, 2, 4, 5, 6, 8, 6, 8], whity: [0.25, 4, 7, 10, 12, 16, 12, 16],
  soft: [1 / 3, 6, 10, 14, 16, 24, 16, 24], round: [-1, 8, 12, 16, 20, 28, 20, 28], pebble: [-1, 6, 10, 14, 16, 24, 16, 24],
  cut: [0.125, 2, 4, 5, 6, 8, 6, 8],
};
const SCALE: Record<string, Record<string, number>> = {
  roomy: { '2xs': 14, xs: 14, sm: 16, base: 17, lg: 19, xl: 22, '2xl': 26, '3xl': 32, '4xl': 38 },
  large: { '2xs': 15, xs: 15, sm: 17, base: 18, lg: 20, xl: 24, '2xl': 30, '3xl': 36, '4xl': 42 },
};
type Spring = readonly [number, number];
const SPRINGS: Record<string, readonly [Spring, Spring, Spring]> = {
  standard: [[0.9, 1400], [0.9, 700], [0.9, 300]],
  expressive: [[0.6, 800], [0.8, 380], [0.8, 200]],
  brisk: [[0.9, 1400], [0.9, 700], [0.9, 300]],
};
const PAIRS: Record<string, { latin: string; arabic: string; headingArabic?: string }> = {
  noto: { latin: 'noto-sans', arabic: 'noto-sans-arabic' }, plex: { latin: 'ibm-plex-sans', arabic: 'ibm-plex-sans-arabic' },
  readex: { latin: 'readex-pro', arabic: 'readex-pro' }, cairo: { latin: 'cairo', arabic: 'cairo' },
  kufi: { latin: 'noto-sans', arabic: 'noto-kufi-arabic' }, rubik: { latin: 'rubik', arabic: 'rubik' },
  alexandria: { latin: 'alexandria', arabic: 'alexandria' }, naskh: { latin: 'noto-serif', arabic: 'noto-naskh-arabic' },
  'ibm-kufi': { latin: 'ibm-plex-sans', arabic: 'ibm-plex-sans-arabic', headingArabic: 'noto-kufi-arabic' },
  'source-sans': { latin: 'source-sans-3', arabic: 'noto-sans-arabic' },
};

const has = <T>(list: readonly T[], value: unknown): value is T => list.includes(value as T);
const hex = (value: unknown): value is string => typeof value === 'string' && HEX_RE.test(value);

/** The Latin and Arabic faces a theme's type choices name, before a skin's own. */
export function themeFaces(theme: ThemeChoices, heading: boolean): { latin: string; arabic: string } {
  const type = theme.type ?? {};
  const body = has(FONT_PAIRS, type.family) ? type.family : 'noto';
  const pair = PAIRS[heading && has(FONT_PAIRS, type.headingFamily) ? type.headingFamily : body];
  return {
    latin: has(LATIN_FACES, type.faces?.latin) ? type.faces.latin : pair.latin,
    arabic: has(ARABIC_FACES, type.faces?.arabic) ? type.faces.arabic : heading && pair.headingArabic ? pair.headingArabic : pair.arabic,
  };
}

export function fontStack(faces: { latin: string; arabic: string }): string {
  return `${[...new Set([faces.latin, faces.arabic])].map((f) => `var(--font-${f})`).join(', ')}, ui-sans-serif, system-ui, sans-serif`;
}

export function compileTheme(theme: ThemeChoices, primarySeed: string | null = null, contrastLevel: 'standard' | 'high' = 'standard'): CompiledTheme {
  const colour = theme.colour ?? {};
  const seeds: Record<string, string | undefined> = { ...colour.seeds };
  if (hex(primarySeed)) seeds.primary = primarySeed;
  const scheme = colour.scheme ?? 'calm';
  const high = contrastLevel === 'high' || colour.contrast === 'high';
  const merged: Record<Mode, Tokens> = { light: {}, dark: {} };
  const unknown: Adjustment[] = [];
  for (const mode of ['light', 'dark'] as const) {
    for (const [role, value] of Object.entries(colour.overrides?.[mode] ?? {})) {
      if (has(COLOUR_ROLES, role) && hex(value)) merged[mode][role] = value.toLowerCase();
      else if (!has(COLOUR_ROLES, role)) unknown.push({ mode, role, change: 'unknown-role', was: String(value) });
    }
  }
  const adjustments: Adjustment[] = [...unknown];
  const out: Record<Mode, Tokens> = { light: {}, dark: {} };
  const hasSeed = Boolean(seeds.primary ?? seeds.secondary ?? seeds.tertiary);
  const neutral = neutralOf(colour.neutral, scheme, seeds.primary ?? WHITY_BLUE);
  const exact = colour.exactSeeds === true && scheme !== 'monochrome';
  const keepDark = colour.darkPrimary === 'keep' && scheme !== 'monochrome';
  const highlight = hex(seeds.highlight) ? seeds.highlight.toLowerCase() : null;
  const changed =
    hasSeed || scheme !== 'calm' || neutral[1] > 0 || high || Object.keys(merged.light).length > 0 ||
    Object.keys(merged.dark).length > 0 || keepDark || highlight !== null;

  if (changed) {
    const primary = (seeds.primary ?? WHITY_BLUE).toLowerCase();
    const derived = deriveMain(primary);
    const [, pc, ph] = toOklch(derived.colour);
    const second = seed(seeds.secondary, pc, ph, { calm: [0, 0.05], tonal: [0, 0.05], monochrome: [0, 0], vibrant: [60, 0.12], expressive: [45, 0.14] }[scheme] as [number, number]);
    const third = seed(seeds.tertiary, pc, ph, { calm: [60, 0.08], tonal: [60, 0.08], monochrome: [0, 0], vibrant: [120, 0.14], expressive: [180, 0.16] }[scheme] as [number, number]);
    const exactPrimary = exact && seeds.primary !== undefined;
    const exactTertiary = exact && seeds.tertiary !== undefined ? seeds.tertiary.toLowerCase() : null;
    const lightPrimary = merged.light.primary ?? (exactPrimary ? primary : derived.colour);
    const lightBrand = merged.light.brand ?? lightPrimary;

    for (const mode of ['light', 'dark'] as const) {
      const dark = mode === 'dark';
      const pick = (l: number, d: number) => (dark ? d : l);
      const t: Tokens = { ...derived[mode] };
      if (scheme === 'monochrome') {
        const ink = dark ? '#ededed' : NEAR_BLACK;
        const tint = dark ? '#262626' : '#f0f0f0';
        const label = dark ? NEAR_BLACK : WHITE;
        Object.assign(t, {
          primary: ink, brand: ink, ring: ink, 'primary-foreground': label, 'brand-foreground': label, 'primary-tint': tint,
          'primary-tint-foreground': ink, 'sidebar-primary': tint, 'sidebar-primary-foreground': ink,
        });
      }
      if (neutral[1] > 0) {
        for (const [role, [l, d, share]] of Object.entries(NEUTRAL_ROLES)) {
          const at = dark ? d : l;
          if (at !== null) t[role] = oklchHex(at, neutral[1] * share, neutral[0]);
        }
      }
      SURFACES.forEach(([l, d], i) => (t[`surface-${i + 1}`] = oklchHex(pick(l, d), neutral[1], neutral[0])));
      t['primary-container'] = oklchHex(pick(0.9, 0.32), Math.min(pc, pick(0.06, 0.08)), ph);
      t['on-primary-container'] = oklchHex(pick(0.25, 0.92), Math.min(pc, pick(0.1, 0.04)), ph);
      t['secondary-container'] = oklchHex(pick(0.92, 0.3), Math.min(second[0], pick(0.05, 0.06)), second[1]);
      t['on-secondary-container'] = oklchHex(pick(0.25, 0.92), Math.min(second[0], 0.06), second[1]);
      t.tertiary = oklchHex(pick(0.5, 0.75), Math.min(third[0], pick(0.16, 0.14)), third[1]);
      t['tertiary-foreground'] = dark ? NEAR_BLACK : bestLabel(t.tertiary);
      t['tertiary-container'] = oklchHex(pick(0.92, 0.3), Math.min(third[0], pick(0.05, 0.06)), third[1]);
      t['on-tertiary-container'] = oklchHex(pick(0.25, 0.92), Math.min(third[0], 0.06), third[1]);

      if (scheme === 'vibrant' || scheme === 'expressive') {
        const two = oklchHex(pick(0.65, 0.72), Math.min(Math.max(second[0], 0.1), 0.16), second[1]);
        const three = oklchHex(pick(0.7, 0.78), Math.min(Math.max(third[0], 0.1), 0.16), third[1]);
        if (seriesTellApart([t['chart-1'], two, three, CHARTS[mode][2], CHARTS[mode][3]])) {
          t['chart-2'] = two;
          t['chart-3'] = three;
        } else adjustments.push({ mode, role: 'chart-2', change: 'chart-colours-kept' });
      }
      let kept: string[] = [];
      if (!dark && exactPrimary) {
        const label = bestLabel(primary);
        Object.assign(t, { primary, brand: primary, 'chart-1': primary, 'primary-foreground': label, 'brand-foreground': label });
      }
      if (!dark && exactTertiary !== null) {
        t.tertiary = exactTertiary;
        t['tertiary-foreground'] = bestLabel(exactTertiary);
      }
      if (!dark && exact) {
        kept = [...(exactPrimary ? ['primary', 'brand'] : []), ...(exactTertiary !== null ? ['tertiary'] : []), ...(highlight !== null ? ['highlight'] : [])];
      }
      if (dark && keepDark) {
        const p = merged.dark.primary ?? lightPrimary;
        const b = merged.dark.brand ?? lightBrand;
        Object.assign(t, { primary: p, brand: b, 'chart-1': p, 'primary-foreground': bestLabel(p), 'brand-foreground': bestLabel(b) });
        kept = ['primary', 'brand'];
      }
      if (highlight !== null) t.highlight = dark ? onDark(highlight) : highlight;
      const lightOnly = (role: string) => dark && merged.light[role] !== undefined && merged.dark[role] === undefined;
      if (lightOnly('heading')) t.heading = t.foreground ?? BASE_COLOURS.dark.foreground;
      if (highlight === null && lightOnly('highlight')) t.highlight = t.primary;
      for (const role of ['link', 'primary-hover', 'primary-pressed']) if (lightOnly(role)) t[role] = t.primary;
      if (lightOnly('float-border')) {
        const border = t.border ?? BASE_COLOURS.dark.border;
        if (border !== undefined) t['float-border'] = border;
        else delete t['float-border'];
      }
      for (const role of ['highlighter', 'on-highlighter']) if (lightOnly(role)) t[role] = merged.light[role];
      if (high) {
        t['muted-foreground'] = oklchHex(pick(0.4, 0.82), neutral[1] * 0.6, neutral[0]);
        t.input = oklchHex(pick(0.45, 0.7), neutral[1] * 0.6, neutral[0]);
      }
      const over = { ...merged[mode] };
      if (keepDark && dark) {
        delete over.primary;
        delete over.brand;
      }
      const guarded = guard({ ...t, ...over }, t, Object.keys(merged[mode]), mode, high, adjustments, high ? [] : kept);
      Object.assign(guarded, elevation(theme, guarded.primary, guarded['plane-deep'], mode, guarded['float-border']));
      out[mode] = onlyChanged(guarded, mode, hasSeed ? Object.keys(derived[mode]) : []);
    }
  } else {
    for (const mode of ['light', 'dark'] as const) out[mode] = onlyChanged(elevation(theme, null, null, mode), mode, []);
  }

  const body = has(FONT_PAIRS, theme.type?.family) ? theme.type.family : 'noto';
  const heading = has(FONT_PAIRS, theme.type?.headingFamily) ? theme.type.headingFamily : body;
  const faces = {
    ...(has(LATIN_FACES, theme.type?.faces?.latin) ? { latin: theme.type.faces.latin } : {}),
    ...(has(ARABIC_FACES, theme.type?.faces?.arabic) ? { arabic: theme.type.faces.arabic } : {}),
  };
  const ownFaces = Object.keys(faces).length > 0;
  return {
    light: out.light,
    dark: out.dark,
    vars: varsOf(theme, body, heading, ownFaces),
    fonts: { body, heading },
    adjustments,
    ...(ownFaces ? { faces } : {}),
  };
}

function guard(tokens: Tokens, generated: Tokens, overridden: string[], mode: Mode, high: boolean, adjustments: Adjustment[], kept: string[]): Tokens {
  const base = BASE_COLOURS[mode];
  const at = (role: string): string | undefined => tokens[role] ?? base[role];
  const pairs = [
    ...TEXT_PAIRS.map(([b, f]) => [b, f, high ? 7 : 4.5] as const),
    ...NON_TEXT_PAIRS.map(([b, f]) => [b, f, high ? 4.5 : 3] as const),
  ];
  for (const [bgRole, fgRole, needed] of pairs) {
    let bg = at(bgRole);
    let fg = at(fgRole);
    if (bg === undefined || fg === undefined || contrast(bg, fg) >= needed) continue;
    const ratio = Math.round(contrast(bg, fg) * 100) / 100;
    const note = (role: string, change: string, was: string | undefined, now: string | undefined) =>
      adjustments.push({ mode, role, change, against: role === fgRole ? bgRole : fgRole, was, now, ratio, needed });
    if (kept.includes(fgRole)) {
      note(fgRole, 'seed-kept', fg, fg);
      continue;
    }
    for (const role of [fgRole, bgRole]) {
      if (kept.includes(role)) continue;
      if (overridden.includes(role) && tokens[role] !== generated[role]) {
        const was = tokens[role];
        if (generated[role] !== undefined) tokens[role] = generated[role];
        else delete tokens[role];
        note(role, 'override-dropped', was, at(role));
      }
    }
    bg = at(bgRole);
    fg = at(fgRole);
    if (bg === undefined || fg === undefined || contrast(bg, fg) >= needed) continue;
    if (LABELS.includes(fgRole) && contrast(bg, bestLabel(bg)) >= needed) {
      tokens[fgRole] = bestLabel(bg);
      note(fgRole, 'label', fg, tokens[fgRole]);
      continue;
    }
    const moved = moveAway(fg, bg, needed);
    if (contrast(bg, moved) >= needed) {
      tokens[fgRole] = moved;
      note(fgRole, lightness(moved) < lightness(fg) ? 'darkened' : 'lightened', fg, moved);
      continue;
    }
    tokens[fgRole] = bestLabel(bg);
    if (kept.includes(bgRole)) {
      note(bgRole, 'seed-kept', bg, bg);
      continue;
    }
    let movedBg = moveAway(bg, tokens[fgRole], needed);
    if (contrast(movedBg, tokens[fgRole]) < needed) movedBg = lightness(tokens[fgRole]) > 0.5 ? NEAR_BLACK : WHITE;
    tokens[bgRole] = movedBg;
    note(bgRole, lightness(movedBg) < lightness(bg) ? 'darkened' : 'lightened', bg, movedBg);
  }
  return tokens;
}

function neutralOf(setting: string | undefined, scheme: string, primary: string): [number, number] {
  const use = setting ?? (scheme === 'calm' || scheme === 'monochrome' ? 'pure' : 'tinted');
  if (use === 'pure') return [0, 0];
  if (use === 'warm') return [70, 0.01];
  if (use === 'cool') return [250, 0.01];
  return [toOklch(primary)[2], scheme === 'vibrant' || scheme === 'expressive' ? 0.018 : 0.01];
}

function seed(value: string | undefined, pc: number, ph: number, rule: readonly [number, number]): [number, number] {
  if (hex(value)) {
    const [, c, h] = toOklch(value);
    return [c, h];
  }
  return [Math.min(pc, rule[1]), (ph + rule[0]) % 360];
}

function elevation(theme: ThemeChoices, primary: string | null, plane: string | null | undefined, mode: Mode, floatBorder?: string): Tokens {
  const style = theme.elevation?.style ?? 'plane';
  let out: Tokens = {};
  if (primary !== null && plane) {
    if (style === 'soft') {
      out = {
        'plane-rest': `0 2px 6px 0 ${primary}40`, 'plane-hover': `0 6px 16px 0 ${primary}4d`,
        'plane-primary-rest': `0 2px 6px 0 ${plane}59`, 'plane-primary-hover': `0 6px 16px 0 ${plane}66`,
      };
    } else if (style === 'flat' || style === 'outline') {
      out = {
        'plane-rest': `0 0 0 2px ${plane}`, 'plane-hover': `0 0 0 2px ${primary}`,
        'plane-primary-rest': `0 0 0 2px ${plane}`, 'plane-primary-hover': `0 0 0 2px ${primary}`,
      };
    } else {
      out = {
        'plane-rest': `-3px 3px 0 0 ${primary}`, 'plane-hover': `-5px 5px 0 0 ${primary}`,
        'plane-primary-rest': `-3px 3px 0 0 ${plane}`, 'plane-primary-hover': `-5px 5px 0 0 ${plane}`,
      };
    }
  } else if (style !== 'plane') {
    return elevation(theme, BASE_COLOURS[mode].primary, BASE_COLOURS[mode]['plane-deep'], mode, floatBorder);
  }
  if (style === 'outline') {
    out['shadow-float'] = `0 0 0 1px ${floatBorder ?? BASE_COLOURS[mode].border ?? (mode === 'dark' ? '#333333' : '#e5e5e5')}`;
    return out;
  }
  const strength = { light: [['1f', '0f'], ['66', '40']], strong: [['42', '24'], ['b3', '73']], standard: null }[theme.elevation?.float ?? 'standard'];
  if (strength) {
    const [a, b] = strength[mode === 'dark' ? 1 : 0];
    out['shadow-float'] = `0 8px 24px -6px #000000${a}, 0 2px 6px -2px #000000${b}`;
  }
  return out;
}

const controlRadius = (share: number, height: number): number => (share < 0 ? Math.floor(height / 2) : Math.round(height * share));

function radii(shape: Shape, small: number, control: number, large: number, morph: boolean): Tokens {
  const [share, sm, md, lg, xl, xxl, card, dialog] = SHAPE[shape];
  const r = controlRadius(share, control);
  return {
    'radius-control-sm': `${controlRadius(share, small)}px`, 'radius-control': `${r}px`, 'radius-control-lg': `${controlRadius(share, large)}px`,
    'radius-sm': `${sm}px`, 'radius-md': `${md}px`, 'radius-lg': `${lg}px`, 'radius-xl': `${xl}px`, 'radius-2xl': `${xxl}px`,
    'radius-card': `${card}px`, 'radius-dialog': `${dialog}px`,
    'radius-control-pressed': `${morph ? Math.floor(r / 2) : r}px`,
    'radius-control-selected': `${morph ? Math.round(small * 0.25) : controlRadius(share, small)}px`,
    'corner-shape': shape === 'cut' ? 'bevel' : 'round',
  };
}

function varsOf(theme: ThemeChoices, body: string, heading: string, ownFaces: boolean): Tokens {
  const vars: Tokens = {};
  if (body !== 'noto' || ownFaces) vars['font-sans'] = fontStack(themeFaces(theme, false));
  if (heading !== body || body !== 'noto' || ownFaces) vars['font-heading'] = fontStack(themeFaces(theme, true));
  for (const [step, px] of Object.entries(SCALE[theme.type?.scale ?? 'standard'] ?? {})) vars[`text-${step}`] = `${Number((px / 16).toFixed(4))}rem`;

  const density = theme.density ?? 'standard';
  const [small, control, large, row] = DENSITY[density];
  if (density !== 'standard') Object.assign(vars, { 'control-h-sm': `${small}px`, 'control-h': `${control}px`, 'control-h-lg': `${large}px`, 'row-h': `${row}px` });
  const shape = theme.shape?.preset ?? 'whity';
  const morphs = (preset: Shape) => (theme.shape?.morph ?? (preset === 'round' || preset === 'pebble' ? 'on' : 'off')) === 'on';
  const own = radii(shape, small, control, large, morphs(shape));
  if (shape !== 'whity' || density !== 'standard') {
    for (const [name, value] of Object.entries(own)) {
      if (name !== 'corner-shape' && !name.endsWith('pressed') && !name.endsWith('selected')) vars[`wy-${name}`] = value;
    }
    if (shape === 'cut') vars['wy-corner-shape'] = 'bevel';
  }
  if (morphs(shape)) {
    vars['wy-radius-control-pressed'] = own['radius-control-pressed'];
    vars['wy-radius-control-selected'] = own['radius-control-selected'];
  }
  for (const family of FAMILIES) {
    const preset = theme.shape?.components?.[family];
    if (preset === undefined || preset === shape) continue;
    for (const [name, value] of Object.entries(radii(preset, small, control, large, morphs(preset)))) vars[`wy-${family}-${name}`] = value;
  }
  const springs = SPRINGS[theme.motion?.preset ?? 'calm'];
  if (springs) {
    const pace = theme.motion?.preset === 'brisk' ? 0.8 : 1;
    const settle = ([d, s]: Spring) => Math.round(((-Math.log(0.002) / (d * Math.sqrt(s))) * 1000) / 10) * 10;
    const paced = (cap: number, spring: Spring) => `${Math.round((Math.min(cap, settle(spring)) * pace) / 10) * 10}ms`;
    vars['dur-fast'] = paced(200, springs[0]);
    vars['dur-base'] = paced(350, springs[1]);
    vars['dur-slow'] = paced(500, springs[2]);
    const [d, s] = springs[1];
    const omega = Math.sqrt(s);
    const damped = omega * Math.sqrt(1 - d * d);
    const points = Array.from({ length: 21 }, (_, i) => {
      const at = ((settle(springs[1]) / 1000) * i) / 20;
      const x = 1 - Math.exp(-d * omega * at) * (Math.cos(damped * at) + ((d * omega) / damped) * Math.sin(damped * at));
      return String(Number((i === 20 ? 1 : x).toFixed(3)));
    });
    vars['ease-out'] = `linear(${points.join(', ')})`;
  }
  return vars;
}

function onlyChanged(tokens: Tokens, mode: Mode, keep: string[]): Tokens {
  const base = BASE_COLOURS[mode];
  return Object.fromEntries(Object.entries(tokens).filter(([role, value]) => base[role] !== value || keep.includes(role)));
}

/** Under deuteranopia and protanopia every two series stay 0.08 apart in OKLab (2.7). */
function seriesTellApart(series: string[]): boolean {
  const M = {
    deutan: [[0.367322, 0.860646, -0.227968], [0.280085, 0.672501, 0.047413], [-0.01182, 0.04294, 0.968881]],
    protan: [[0.152286, 1.052583, -0.204868], [0.114503, 0.786281, 0.099216], [-0.003882, -0.048116, 1.051998]],
  };
  return Object.values(M).every((m) => {
    const labs = series.map((h) => {
      const rgb = [1, 3, 5].map((i) => {
        const v = parseInt(h.slice(i, i + 2), 16) / 255;
        return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
      });
      const [r, g, b] = m.map((row) => Math.min(1, Math.max(0, row[0] * rgb[0] + row[1] * rgb[1] + row[2] * rgb[2])));
      const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
      const mm = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
      const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
      return [
        0.2104542553 * l + 0.793617785 * mm - 0.0040720468 * s,
        1.9779984951 * l - 2.428592205 * mm + 0.4505937099 * s,
        0.0259040371 * l + 0.7827717662 * mm - 0.808675766 * s,
      ];
    });
    return labs.every((a, i) => labs.slice(i + 1).every((b) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]) >= 0.08));
  });
}
