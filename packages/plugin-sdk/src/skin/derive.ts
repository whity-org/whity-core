/** From very little to a whole skin: one colour, or a logo. Every value it sets can be overridden. */
import { HEX_RE, contrast, oklchHex, toOklch } from '#skin/colour';
import type { Bilingual, Hex, SkinInput } from '#skin/types';

/** The character of a brand, in one word. Each sets shape, type, spacing, motion and component variants that belong together. */
export const PERSONALITIES = {
  calm: {
    theme: { colour: { scheme: 'tonal' }, shape: { preset: 'soft' }, density: 'comfortable', elevation: { style: 'soft', float: 'light' }, motion: { preset: 'calm' }, type: { family: 'plex' } },
    components: { button: 'tonal', card: 'raised', table: 'cards', field: 'filled', navigation: 'pill' },
    signIn: { layout: 'split' },
  },
  bold: {
    theme: { colour: { scheme: 'vibrant' }, shape: { preset: 'crisp' }, elevation: { style: 'flat', float: 'strong' }, motion: { preset: 'expressive' }, type: { family: 'rubik' } },
    components: { button: 'poster', card: 'tinted', table: 'striped', field: 'boxed', navigation: 'underline' },
    typography: { headingCase: 'upper', headingScale: 'loud' },
    shell: { layout: 'topbar', tone: 'brand' },
    signIn: { layout: 'cover' },
  },
  formal: {
    theme: { colour: { scheme: 'calm', neutral: 'warm' }, shape: { preset: 'square' }, elevation: { style: 'outline' }, motion: { preset: 'calm' }, type: { family: 'naskh' } },
    components: { button: 'ruled', card: 'ruled', table: 'ledger', field: 'underlined', navigation: 'bar' },
    signIn: { layout: 'letterhead' },
  },
  friendly: {
    theme: { colour: { scheme: 'expressive' }, shape: { preset: 'pebble' }, elevation: { style: 'soft' }, motion: { preset: 'expressive' }, type: { family: 'cairo' } },
    components: { button: 'filled', card: 'raised', table: 'lines', field: 'filled', navigation: 'pill' },
    signIn: { layout: 'split' },
  },
} as const satisfies Record<string, Omit<SkinInput, 'id' | 'version' | 'name'>>;
export type Personality = keyof typeof PERSONALITIES;

export interface DeriveOptions {
  id: string;
  name: Bilingual;
  personality?: Personality;
}

export function skinFromColour(colour: string, { id, name, personality = 'calm' }: DeriveOptions): SkinInput {
  if (!HEX_RE.test(colour)) throw new Error(`skinFromColour: "${colour}" isn't a colour like #0e7c66.`);
  return { id, version: '1.0.0', name, brand: { name, colour: colour as Hex }, ...structuredClone(PERSONALITIES[personality]) };
}

/**
 * The brand colours in an SVG logo, most prominent first: solid fills,
 * strokes and gradient stops, greys last. For a PNG, read the pixels with a
 * canvas and pass the hex values to `rankColours`.
 */
export function coloursFromSvg(svg: string): Hex[] {
  const found: string[] = [];
  for (const [, value] of svg.matchAll(/(?:fill|stroke|stop-color|color)\s*[:=]\s*["']?\s*(#[0-9a-f]{3,8}\b|rgb\([^)]*\))/gi)) {
    const hex = toHex(value);
    if (hex) found.push(hex);
  }
  return rankColours(found);
}

export function rankColours(colours: readonly string[]): Hex[] {
  const score = new Map<string, number>();
  for (const c of colours) {
    const hex = c.toLowerCase();
    const [l, chroma] = toOklch(hex);
    // A colour counts for how vivid it is as well as how often it appears.
    score.set(hex, (score.get(hex) ?? 0) + (chroma < 0.03 || l > 0.97 ? 0.01 : 0.3 + chroma * 4));
  }
  return [...score.entries()].sort((a, b) => b[1] - a[1]).map(([hex]) => hex as Hex);
}

export function skinFromLogo(svg: string, options: DeriveOptions & { path?: string }): SkinInput {
  const colours = coloursFromSvg(svg);
  const vivid = colours.filter((c) => toOklch(c)[1] >= 0.03);
  const main = vivid[0] ?? colours[0];
  if (!main) throw new Error('skinFromLogo: no solid colour in this SVG. Give the brand colour yourself with skinFromColour.');
  const skin = skinFromColour(main, options);
  const second = vivid.find((c) => c !== main && hueApart(c, main) > 25);
  return {
    ...skin,
    brand: { ...skin.brand, logo: { light: options.path ?? 'assets/logo.svg' } },
    ...(second ? { theme: { ...skin.theme, colour: { ...skin.theme?.colour, seeds: { tertiary: second } } } } : {}),
  };
}

const hueApart = (a: string, b: string): number => {
  const d = Math.abs(toOklch(a)[2] - toOklch(b)[2]);
  return Math.min(d, 360 - d);
};

/** Any CSS colour a design file is likely to hold, as #rrggbb; null for anything else. Alpha is dropped. */
export function toHex(value: string): Hex | null {
  const v = value.trim().toLowerCase();
  let m = /^#([0-9a-f]{3,8})$/.exec(v);
  if (m) {
    const d = m[1];
    if (d.length === 3 || d.length === 4) return `#${[...d.slice(0, 3)].map((c) => c + c).join('')}`;
    return d.length === 6 || d.length === 8 ? `#${d.slice(0, 6)}` : null;
  }
  const byte = (n: number) => Math.round(Math.min(255, Math.max(0, n))).toString(16).padStart(2, '0');
  m = /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/.exec(v);
  if (m) return `#${byte(+m[1])}${byte(+m[2])}${byte(+m[3])}`;
  m = /^(?:hsla?\()?\s*([\d.]+)(?:deg)?[\s,]+([\d.]+)%[\s,]+([\d.]+)%/.exec(v);
  if (m) {
    const [h, s, l] = [+m[1], +m[2] / 100, +m[3] / 100];
    const f = (n: number) => {
      const k = (n + h / 30) % 12;
      return 255 * (l - s * Math.min(l, 1 - l) * Math.max(-1, Math.min(k - 3, 9 - k, 1)));
    };
    return `#${byte(f(0))}${byte(f(8))}${byte(f(4))}`;
  }
  m = /^oklch\(\s*([\d.]+)(%?)\s+([\d.]+)\s+([\d.]+)/.exec(v);
  if (m) return oklchHex(m[2] ? +m[1] / 100 : +m[1], +m[3], +m[4]) as Hex;
  return null;
}

/** Whether a colour can carry small text, in words: for a colour picker in a developer's own tool. */
export function canCarryText(colour: string): boolean {
  return Math.max(contrast(colour, '#ffffff'), contrast(colour, '#171717')) >= 4.5;
}
