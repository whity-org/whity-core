import { fullColours, skinFontCss, type Art, type SkinPayload } from '@whity/plugin-sdk/skin';
import type { ThemeTokens } from '@/lib/skin';

/** What the worker needs to draw the offline page in the skin (WHIT-1754) or the theme (WHIT-2271). */
export type OfflineSkin = {
  css: string;
  logo: Art | null;
  art: Art | null;
  /** The skin's public files the page shows, which the worker keeps. */
  files: string[];
};

const ROLES = { bg: 'background', card: 'card', fg: 'foreground', muted: 'muted-foreground', line: 'border', brand: 'primary', on: 'primary-foreground' } as const;

const colours = (tokens: ThemeTokens, mode: 'light' | 'dark'): string => {
  const all = fullColours(tokens[mode], mode);
  // Whity's own dark border is see-through and not among these colours: a quarter of the quiet text's.
  return Object.entries(ROLES).map(([name, role]) => `--${name}:${all[role] ?? `${all['muted-foreground']}40`};`).join('');
};

/** The first of these corners that is a plain length: a button's or a card's own, then the skin's for everything. */
const px = (values: (string | undefined)[], fallback: string): string => values.find((value) => value !== undefined && /^\d{1,4}(?:\.\d+)?px$/.test(value)) ?? fallback;

/**
 * The offline page is drawn without the network and without the app's
 * stylesheet, so its colours, corners and fonts are worked out here. A font
 * from Whity's own catalogue is part of the app's build and isn't there
 * offline: the device's font stands in. Every address passed `parseSkin`.
 * A theme on its own dresses the page too; it has no logo or drawing.
 */
export function offlineSkin(skin: SkinPayload | null, tokens: ThemeTokens): OfflineSkin | null {
  if (skin === null && Object.keys({ ...tokens.light, ...tokens.dark, ...tokens.vars }).length === 0) return null;
  const family = (token: string): { css: string; used: string | null } => {
    const own = /^var\(--(font-skin-[a-z0-9-]+)\)/.exec(tokens.vars[token] ?? '')?.[1] ?? null;
    return { css: `${own === null ? '' : `"${own.slice(5)}",`}"Noto Sans","Noto Sans Arabic",system-ui,sans-serif`, used: own };
  };
  const body = family('font-sans');
  const heading = tokens.vars['font-heading'] === undefined ? body : family('font-heading');
  const fonts = (skin?.fonts ?? []).filter((font) => font.variable === body.used || font.variable === heading.used);
  const logo = skin?.brand.standalone ?? skin?.brand.logo ?? null;
  const art = skin?.art.error ?? skin?.art.empty ?? null;
  return {
    css:
      skinFontCss(fonts) +
      `:root{color-scheme:light dark;${colours(tokens, 'light')}--body:${body.css};--heading:${heading.css};--control:${px([tokens.vars['wy-buttons-radius-control'], tokens.vars['wy-radius-control']], '10px')};--corner:${px([tokens.vars['wy-cards-radius-card'], tokens.vars['wy-radius-card']], '16px')}}` +
      `@media (prefers-color-scheme:dark){:root{${colours(tokens, 'dark')}}}`,
    logo,
    art,
    files: [...new Set([...[logo, art].flatMap((one) => [one, one?.en, one?.ar].flatMap((files) => [files?.light, files?.dark])), ...fonts.flatMap((font) => font.faces.map((face) => face.url))])].filter((file): file is string => typeof file === 'string'),
  };
}
