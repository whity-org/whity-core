/** Design token files from other tools, as theme choices, with what was kept and what wasn't. */
import { toHex } from '#skin/derive';
import { COLOUR_ROLES, type ColourRole, type Hex, type Shape, type ThemeChoices } from '#skin/types';

export interface Imported {
  theme: ThemeChoices;
  /** `button.primary → primary`. */
  kept: string[];
  /** Tokens with no place in a skin, with the reason. */
  left: string[];
}

/** Names other systems use for the roles Whity has. */
const ALIASES: Record<string, ColourRole> = {
  accent: 'primary', brand: 'primary', main: 'primary', action: 'primary', bg: 'background', canvas: 'background', page: 'background',
  surface: 'card', paper: 'card', text: 'foreground', body: 'foreground', 'on-background': 'foreground', 'on-surface': 'card-foreground',
  'on-primary': 'primary-foreground', subtle: 'muted-foreground', 'text-muted': 'muted-foreground', outline: 'border', focus: 'ring',
  title: 'heading', headings: 'heading', links: 'link',
};
const STATUS = /^(success|warning|error|danger|info|destructive)/;

type Draft = { light: Record<string, Hex>; dark: Record<string, Hex>; radius: number | null; kept: string[]; left: string[] };

function place(draft: Draft, name: string, value: string, mode: 'light' | 'dark'): void {
  const short = name.toLowerCase().replace(/^(color|colour|colors)[-.]/, '').replaceAll('.', '-').replace(/-(default|base|500)$/, '');
  const last = short.split('-').at(-1) ?? short;
  const role = COLOUR_ROLES.find((r) => r === short) ?? ALIASES[short] ?? COLOUR_ROLES.find((r) => r === last) ?? ALIASES[last];
  if (STATUS.test(short) || STATUS.test(last)) return void draft.left.push(`${name}: status colours stay Whity's, so a warning always looks like one`);
  const hex = toHex(value);
  if (!hex) return void draft.left.push(`${name}: "${value}" isn't a colour Whity can read`);
  if (!role) return void draft.left.push(`${name}: no such colour in Whity`);
  if (draft[mode][role] !== undefined) return void draft.left.push(`${name}: ${role} was already set`);
  draft[mode][role] = hex;
  draft.kept.push(`${name} → ${role}${mode === 'dark' ? ' (dark)' : ''}`);
}

function finish(draft: Draft): Imported {
  const { primary, ...light } = draft.light;
  const preset = (px: number): Shape => (px <= 0 ? 'square' : px <= 6 ? 'crisp' : px <= 11 ? 'whity' : px <= 15 ? 'soft' : 'round');
  const overrides = { ...(Object.keys(light).length > 0 ? { light } : {}), ...(Object.keys(draft.dark).length > 0 ? { dark: draft.dark } : {}) };
  return {
    theme: {
      colour: { ...(primary ? { seeds: { primary } } : {}), ...(Object.keys(overrides).length > 0 ? { overrides } : {}) },
      ...(draft.radius !== null ? { shape: { preset: preset(draft.radius) } } : {}),
    },
    kept: draft.kept,
    left: draft.left,
  };
}

const empty = (): Draft => ({ light: {}, dark: {}, radius: null, kept: [], left: [] });
const px = (value: string): number | null => {
  const m = /^([\d.]+)(px|rem)?$/.exec(value.trim());
  return m ? +m[1] * (m[2] === 'rem' ? 16 : 1) : null;
};

/** CSS variables: a `:root` block and, for dark, `.dark` or `[data-theme="dark"]` (shadcn, Tailwind v4 `@theme`, or your own). */
export function themeFromCssVariables(css: string): Imported {
  const draft = empty();
  for (const [, selector, body] of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
    const mode = /dark/.test(selector) ? 'dark' : 'light';
    const own = new Map([...body.matchAll(/--([\w-]+)\s*:\s*([^;]+)/g)].map((m) => [m[1], m[2].trim()]));
    for (const [name, raw] of own) {
      const value = /^var\(--([\w-]+)\)$/.exec(raw) ? (own.get(raw.slice(6, -1)) ?? raw) : raw;
      if (/^(radius|rounded|corner)/.test(name)) {
        draft.radius ??= px(value);
        draft.kept.push(`${name} → shape`);
      } else if (/^(color|colour)-|^(primary|secondary|accent|background|foreground|card|border|ring|muted|brand|text|link|heading|input|sidebar)/.test(name) || toHex(value)) place(draft, name, value, mode);
      else draft.left.push(`${name}: no place in a skin`);
    }
  }
  return finish(draft);
}

/**
 * The W3C Design Tokens format (Figma, Tokens Studio, Style Dictionary):
 * nested groups with `$value` and `$type`, aliases as `{group.name}`. A group
 * named `dark` holds the dark colours.
 */
export function themeFromDesignTokens(file: Record<string, unknown>): Imported {
  const draft = empty();
  const all = new Map<string, { type: string; value: unknown }>();
  const walk = (node: unknown, path: string[], inherited: string) => {
    if (typeof node !== 'object' || node === null) return;
    const group = node as Record<string, unknown>;
    const type = typeof group.$type === 'string' ? group.$type : inherited;
    if ('$value' in group) return void all.set(path.join('.'), { type, value: group.$value });
    for (const [key, child] of Object.entries(group)) if (!key.startsWith('$')) walk(child, [...path, key], type);
  };
  walk(file, [], '');
  const read = (value: unknown, depth = 0): string => {
    if (typeof value === 'string') {
      const alias = /^\{([^}]+)\}$/.exec(value);
      return alias && depth < 8 ? read(all.get(alias[1])?.value, depth + 1) : value;
    }
    if (typeof value === 'object' && value !== null) {
      const v = value as { hex?: string; components?: number[]; colorSpace?: string; value?: number; unit?: string };
      if (v.hex) return v.hex;
      if (v.colorSpace === 'srgb' && v.components) return `rgb(${v.components.map((c) => c * 255).join(' ')})`;
      if (v.colorSpace === 'oklch' && v.components) return `oklch(${v.components.join(' ')})`;
      if (v.value !== undefined) return `${v.value}${v.unit ?? ''}`;
    }
    return String(value ?? '');
  };
  for (const [name, token] of all) {
    const parts = name.split('.');
    const mode = parts.some((p) => p.toLowerCase() === 'dark') ? 'dark' : 'light';
    const clean = parts.filter((p) => !/^(dark|light)$/i.test(p)).join('.');
    if (token.type === 'color') place(draft, clean, read(token.value), mode);
    else if (token.type === 'dimension' && /radius|corner|rounded/i.test(name)) {
      draft.radius ??= px(read(token.value));
      draft.kept.push(`${name} → shape`);
    } else draft.left.push(`${name}: ${token.type || 'untyped'} tokens have no place in a skin`);
  }
  return finish(draft);
}
