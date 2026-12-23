/** A resolved skin as CSS: for the preview, for a page outside the app, and for a developer's own component kit. */
import type { Art, ResolvedSkin, SkinPayload } from '#skin/compile';
import type { Tokens } from '#skin/colour';

const ARABIC_RANGE = 'U+0600-06FF, U+0750-077F, U+0870-088E, U+0890-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC';
const LATIN_RANGE = 'U+0000-024F, U+0259, U+02BB-02DC, U+0300-036F, U+1E00-1EFF, U+2000-206F, U+20A0-20C0, U+2113, U+2122, U+2190-2193, U+2212, U+2215, U+FEFF, U+FFFD';
const URL_RE = /^[A-Za-z0-9_./:?=&-]+$/;

/** `@font-face` rules and the variables the font stacks name. Every value is checked again here. */
export function skinFontCss(fonts: SkinPayload['fonts']): string {
  let faces = '';
  let vars = '';
  for (const font of fonts) {
    if (!/^font-skin-[a-z0-9-]+$/.test(font.variable)) continue;
    const family = font.variable.slice(5);
    for (const face of font.faces) {
      if (!URL_RE.test(face.url) || ![400, 500, 600, 700].includes(face.weight)) continue;
      // A font with one cut serves every weight, so nothing is drawn as fake bold.
      const weight = font.faces.every((f) => f.weight === face.weight) ? `400 ${Math.max(600, face.weight)}` : face.weight === 600 ? '500 600' : String(face.weight);
      const range = face.script === 'arabic' ? `unicode-range:${ARABIC_RANGE};` : face.script === 'latin' ? `unicode-range:${LATIN_RANGE};` : '';
      faces += `@font-face{font-family:"${family}";src:url("${face.url}") format("woff2");font-weight:${weight};font-display:swap;${range}}`;
    }
    vars += `--${font.variable}:"${family}";`;
  }
  return faces + (vars === '' ? '' : `:root{${vars}}`);
}

/** The drawing for empty lists, as the variable skin.css shows, for the page's language and mode. */
export function emptyArtCss(art: Art | null): string {
  return artCss('empty-art', art);
}

/** A picture as `--skin-<name>`, for the page's language and mode. `loader` is what a spinner shows (SDK 1.256). */
export function artCss(name: 'empty-art' | 'loader', art: Art | null): string {
  if (art === null) return '';
  const rule = (selector: string, file: string | null) => (file !== null && URL_RE.test(file) ? `${selector}{--skin-${name}:url("${file}")}` : '');
  const one = (selector: string, files: { light: string; dark: string | null }) => rule(`:root${selector}`, files.light) + rule(`:root.dark${selector}`, files.dark);
  // A language comes after the default's dark file, so its light one wins where it has no dark.
  return one('', art) + (['en', 'ar'] as const).map((lang) => (art[lang] ? one(`:lang(${lang})`, art[lang]) : '')).join('');
}

/** The whole skin on a page that has Whity's base stylesheet. */
export function skinCss(resolved: ResolvedSkin): string {
  const block = (tokens: Tokens) => Object.entries(tokens).map(([k, v]) => `--${k}:${v};`).join('');
  return `${skinFontCss(resolved.payload.fonts)}:root{${block(resolved.theme.light)}${block(resolved.theme.vars)}}.dark{${block(resolved.theme.dark)}}`;
}

/** Whity token names a component kit's own variables can be tied to. */
export const KIT_BRIDGES = {
  /** MUI with `cssVariables: true`. */
  mui: {
    '--mui-palette-primary-main': 'primary', '--mui-palette-primary-contrastText': 'primary-foreground',
    '--mui-palette-background-default': 'background', '--mui-palette-background-paper': 'card',
    '--mui-palette-text-primary': 'foreground', '--mui-palette-text-secondary': 'muted-foreground',
    '--mui-palette-divider': 'border', '--mui-palette-error-main': 'destructive', '--mui-shape-borderRadius': 'radius-control',
    '--mui-font-inherit': 'font-sans',
  },
} as const;

/**
 * Ties a component kit's variables to the skin, so the kit follows it live,
 * in both modes, with nothing to recompute:
 *
 *   bridgeCss('.acme-kit', { '--acme-accent': 'primary', '--acme-corner': 'radius-control' })
 */
export function bridgeCss(selector: string, map: Readonly<Record<string, string>>): string {
  const rows = Object.entries(map).map(([mine, token]) => {
    if (!/^--[A-Za-z0-9_-]+$/.test(mine)) throw new Error(`bridgeCss: "${mine}" isn't a CSS variable name such as --acme-accent.`);
    if (!/^[a-z0-9-]+$/.test(token)) throw new Error(`bridgeCss: "${token}" isn't a Whity token name such as primary.`);
    return `${mine}:var(--${token});`;
  });
  return `${selector}{${rows.join('')}}`;
}
