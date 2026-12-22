/**
 * The colour maths of the theme engine: OKLCH, WCAG contrast and the main
 * colour's own derivation (register 2.8). A port of
 * src/Core/Branding/TenantTheme.php; test/skin-theme.test.ts holds both to the
 * same snapshot.
 */
export const WHITE = '#ffffff';
export const NEAR_BLACK = '#171717';
export const HEX_RE = /^#[0-9a-f]{6}$/i;

function linear(hex: string): [number, number, number] {
  const at = (i: number) => {
    const v = parseInt(hex.slice(i, i + 2), 16) / 255;
    return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  };
  return [at(1), at(3), at(5)];
}

function luminance(hex: string): number {
  const [r, g, b] = linear(hex);
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** WCAG contrast ratio between two #rrggbb colours. */
export function contrast(a: string, b: string): number {
  const x = luminance(a);
  const y = luminance(b);
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

/** Lightness, chroma, hue. */
export function toOklch(hex: string): [number, number, number] {
  const [r, g, b] = linear(hex);
  const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
  const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
  const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
  const a = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
  const bb = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;
  return [
    0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s,
    Math.sqrt(a * a + bb * bb),
    ((Math.atan2(bb, a) * 180) / Math.PI + 360) % 360,
  ];
}

function toLinear(l: number, c: number, h: number): [number, number, number] {
  const a = c * Math.cos((h * Math.PI) / 180);
  const b = c * Math.sin((h * Math.PI) / 180);
  const ll = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
  const m = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
  const s = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
  return [
    4.0767416621 * ll - 3.3077115913 * m + 0.2309699292 * s,
    -1.2684380046 * ll + 2.6097574011 * m - 0.3413193965 * s,
    -0.0041960863 * ll - 0.7034186147 * m + 1.707614701 * s,
  ];
}

/** OKLCH to #rrggbb, lowering the chroma until it fits in sRGB. */
export function oklchHex(l: number, c0: number, h: number): string {
  const out = (rgb: readonly number[]) => rgb.some((x) => x < -0.0001 || x > 1.0001);
  let c = c0;
  let rgb = toLinear(l, c, h);
  while (c > 0 && out(rgb)) {
    c -= 0.002;
    rgb = toLinear(l, Math.max(c, 0), h);
  }
  return `#${rgb
    .map((x0) => {
      const x = Math.min(1, Math.max(0, x0));
      const v = x <= 0.0031308 ? 12.92 * x : 1.055 * x ** (1 / 2.4) - 0.055;
      return Math.round(v * 255).toString(16).padStart(2, '0');
    })
    .join('')}`;
}

export const lightness = (hex: string): number => toOklch(hex)[0];

export function bestLabel(bg: string): string {
  return contrast(WHITE, bg) >= contrast(NEAR_BLACK, bg) ? WHITE : NEAR_BLACK;
}

/** The colour on dark (2.8b): its hue at L 0.70. */
export function onDark(hex: string): string {
  const [, c, h] = toOklch(hex);
  return oklchHex(0.7, Math.min(c, 0.15), h);
}

/** Steps a colour's lightness away from another until the pair reaches `min`, keeping hue and chroma. */
export function moveAway(hex: string, from: string, min: number): string {
  const [l0, c, h] = toOklch(hex);
  let l = l0;
  const down = lightness(from) > 0.6;
  let colour = hex;
  while (contrast(colour, from) < min && (down ? l > 0 : l < 1)) {
    l = down ? Math.max(0, l - 0.01) : Math.min(1, l + 0.01);
    colour = oklchHex(l, c, h);
  }
  return colour;
}

export type Tokens = Record<string, string>;

/** Whity Blue, what a skin with no colour keeps. */
export const WHITY_BLUE = oklchHex(0.5, 0.16, 255);

/** One main colour, the rest derived from its hue (2.8). */
export function deriveMain(hex: string): { colour: string; light: Tokens; dark: Tokens } {
  const [l0, c, h] = toOklch(hex);
  let l = l0;
  let main = hex.toLowerCase();
  if (contrast(WHITE, main) < 4.5 && contrast(NEAR_BLACK, main) < 4.5) {
    while (l > 0.05 && contrast(WHITE, main) < 4.5) {
      l -= 0.01;
      main = oklchHex(l, c, h);
    }
  }
  const mode = (dark: boolean): Tokens => {
    const colour = dark ? oklchHex(0.7, Math.min(c, 0.15), h) : main;
    const label = dark ? NEAR_BLACK : contrast(WHITE, colour) >= 4.5 ? WHITE : NEAR_BLACK;
    const tint = dark ? oklchHex(0.3, Math.min(c, 0.06), h) : oklchHex(0.96, Math.min(c, 0.03), h);
    const plane = dark ? oklchHex(0.42, Math.min(c, 0.13), h) : oklchHex(0.3, Math.min(c, 0.1), h);
    return {
      primary: colour,
      brand: colour,
      ring: colour,
      'chart-1': colour,
      'primary-foreground': label,
      'brand-foreground': label,
      'primary-tint': tint,
      'primary-tint-foreground': colour,
      'sidebar-primary': tint,
      'sidebar-primary-foreground': colour,
      'plane-deep': plane,
      'plane-rest': `-3px 3px 0 0 ${colour}`,
      'plane-hover': `-5px 5px 0 0 ${colour}`,
      'plane-primary-rest': `-3px 3px 0 0 ${plane}`,
      'plane-primary-hover': `-5px 5px 0 0 ${plane}`,
    };
  };
  return { colour: main, light: mode(false), dark: mode(true) };
}
