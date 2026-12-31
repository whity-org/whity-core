const TOKEN_NAME_RE = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const HEX_COLOR_RE = /^#[0-9a-f]{6}$/;
const LENGTH = String.raw`-?\d+(?:px)?`;
const SHADOW = `${LENGTH} ${LENGTH} ${LENGTH} ${LENGTH} #[0-9a-f]{6}(?:[0-9a-f]{2})?`;
const SHADOW_RE = new RegExp(`^${SHADOW}(?:, ${SHADOW})?$`);
const PX_RE = /^\d+px$/;
const REM_RE = /^\d+(?:\.\d+)?rem$/;
const MS_RE = /^\d+ms$/;
const NUMBER = String.raw`-?\d+(?:\.\d+)?`;
const EASE_RE = new RegExp(`^(?:linear\\(${NUMBER}(?:, ${NUMBER})*\\)|cubic-bezier\\(${NUMBER}, ${NUMBER}, ${NUMBER}, ${NUMBER}\\))$`);
const RADII = ['control-sm', 'control', 'control-lg', 'sm', 'md', 'lg', 'xl', '2xl', 'card', 'dialog', 'control-pressed', 'control-selected'];
/** TH.21 (30-themes 14.2): ThemeValidator::COMPONENT_FAMILIES. */
const SHAPE_FAMILIES = ['buttons', 'fields', 'chips', 'cards', 'dialogs', 'tables', 'navigation'];
const FONT_STACK_RE = /^var\(--font-[a-z0-9-]+\)(?:, var\(--font-[a-z0-9-]+\))*, ui-sans-serif, system-ui, sans-serif$/;

/**
 * The theme's mode-independent values (WHIT-1225: type, shape, density and
 * motion) and the one pattern each must match. Nothing else is written.
 */
const VAR_PATTERNS: Record<string, RegExp> = {
  'font-sans': FONT_STACK_RE,
  'font-heading': FONT_STACK_RE,
  // SDK 1.257: buttons, the menu, tabs and badges.
  'font-label': FONT_STACK_RE,
  'control-h-sm': PX_RE,
  'control-h': PX_RE,
  'control-h-lg': PX_RE,
  'row-h': PX_RE,
  'dur-fast': MS_RE,
  'dur-base': MS_RE,
  'dur-slow': MS_RE,
  'ease-out': EASE_RE,
  ...Object.fromEntries(['2xs', 'xs', 'sm', 'base', 'lg', 'xl', '2xl', '3xl', '4xl'].map((s) => [`text-${s}`, REM_RE])),
  ...Object.fromEntries(
    RADII.map((s) => [`wy-radius-${s}`, PX_RE])
  ),
  // TH.17: the Cut preset's bevelled corners.
  'wy-corner-shape': /^(?:round|bevel)$/,
  // TH.21: a component family's own preset, the same set under its name.
  ...Object.fromEntries(
    SHAPE_FAMILIES.flatMap((family) => [
      ...RADII.map((s) => [`wy-${family}-radius-${s}`, PX_RE] as const),
      [`wy-${family}-corner-shape`, /^(?:round|bevel)$/] as const,
    ])
  ),
};

function isObject(raw: unknown): raw is Record<string, unknown> {
  return typeof raw === 'object' && raw !== null && !Array.isArray(raw);
}

/** One mode's colour and shadow declarations, keeping only well-formed names and values. */
function declarations(raw: unknown): string {
  if (!isObject(raw)) return '';
  return Object.entries(raw)
    .filter(
      ([key, value]) =>
        TOKEN_NAME_RE.test(key) && typeof value === 'string' && (HEX_COLOR_RE.test(value) || SHADOW_RE.test(value))
    )
    .map(([key, value]) => `--${key}:${value as string};`)
    .join('');
}

/** The type, shape, density and motion declarations: known names only, each with its own pattern. */
function varDeclarations(raw: unknown): string {
  if (!isObject(raw)) return '';
  return Object.entries(raw)
    .filter(([key, value]) => typeof value === 'string' && VAR_PATTERNS[key]?.test(value) === true)
    .map(([key, value]) => `--${key}:${value as string};`)
    .join('');
}

/** WCAG relative luminance of a #rrggbb colour. */
function luminance(hex: string): number {
  const [r, g, b] = [1, 3, 5].map((i) => {
    const v = parseInt(hex.slice(i, i + 2), 16) / 255;
    return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/**
 * A dark menu beside light pages (WHIT-1726). The menu's own colours come from
 * the theme, but what sits in it (the logo, group headings, the workspace
 * switcher, the account row) is drawn in the page's colours, dark on dark
 * here. So inside the menu those follow the menu's text, the workspace's dark
 * logo is used when it has one, and a logo with no dark version keeps a white
 * plate. Fixed text: no theme value is written here.
 */
const DARK_MENU_CSS =
  ':root:not(.dark) [data-slot="app-sidebar"]{' +
  '--foreground:var(--sidebar-foreground);' +
  '--muted-foreground:color-mix(in oklab,var(--sidebar-foreground) 82%,var(--sidebar));' +
  '--card:var(--sidebar-accent);--card-foreground:var(--sidebar-foreground);--background:var(--sidebar-accent);' +
  '--muted:var(--sidebar-accent);--accent:var(--sidebar-border);--accent-foreground:var(--sidebar-foreground);' +
  '--border:var(--sidebar-border);--input:color-mix(in oklab,var(--sidebar-foreground) 55%,var(--sidebar));' +
  '--ring:var(--sidebar-foreground);color:var(--sidebar-foreground);}' +
  ':root:not(.dark)[data-contrast="high"] [data-slot="app-sidebar"]{--muted-foreground:var(--sidebar-foreground);}' +
  ':root:not(.dark) [data-sidebar-logo="light"]{display:none;}' +
  ':root:not(.dark) [data-sidebar-logo="dark"]{display:block;}' +
  ':root:not(.dark) [data-sidebar-logo="only"]{background:#ffffff;border-radius:6px;padding:3px 6px;}';

/**
 * A menu in a light brand colour (issue 3049): its text is dark in both modes,
 * so it shows the logo drawn for light ground in both. The kit's own rule
 * (skin.css) takes a menu in the brand colour for a dark one.
 */
const LIGHT_BRAND_MENU_CSS =
  ':root[data-skin-tone="brand"][data-skin-tone] [data-sidebar-logo="light"][data-sidebar-logo]{display:block;}' +
  ':root[data-skin-tone="brand"][data-skin-tone] [data-sidebar-logo="dark"][data-sidebar-logo]{display:none;}';

function hasLightBrand(light: unknown): boolean {
  const label = isObject(light) ? light['brand-foreground'] : undefined;
  return typeof label === 'string' && HEX_COLOR_RE.test(label) && luminance(label) < 0.179;
}

/**
 * A theme without the offset plane (elevation soft, flat or outline): the main
 * button has no shadow to leave room for, so it neither stands 3px in nor moves
 * (WHIT-2202). Only the plane is drawn down and to the left.
 */
function planeOffset(light: unknown): string {
  const plane = isObject(light) ? light['plane-rest'] : undefined;
  return typeof plane === 'string' && SHADOW_RE.test(plane) && !plane.startsWith('-') ? '--plane-offset:0px;' : '';
}

const SHADOW_SIZES = ['2xs', 'xs', 'sm', 'md', 'lg'];

/**
 * Elevation outline draws no shadows, so the kit's plain ones go too; the
 * largest, on what floats, become the 1px line `shadow-float` has there.
 * Fixed text: no theme value is written here.
 */
const OUTLINE_CSS =
  `:is(${SHADOW_SIZES.map((s) => `.shadow-${s},.hover\\:shadow-${s}:hover,.active\\:shadow-${s}:active`).join(',')}){--tw-shadow:0 0 #0000;}` +
  '.shadow-lg{--tw-shadow:0 0 0 1px var(--border);}';

function isOutline(light: unknown): boolean {
  const float = isObject(light) ? light['shadow-float'] : undefined;
  return typeof float === 'string' && SHADOW_RE.test(float) && float.startsWith('0 0 0 1px');
}

function hasDarkMenu(light: unknown): boolean {
  const ground = isObject(light) ? light.sidebar : undefined;
  // The luminance where white text and black text read equally well.
  return typeof ground === 'string' && HEX_COLOR_RE.test(ground) && luminance(ground) < 0.179;
}

/**
 * The workspace's theme as CSS (decision 2.8, WHIT-1225): the light colours
 * in light mode only (`:where` keeps the weight of `:root`), the type, shape, density and motion
 * values on `:root`, the dark colours on `.dark`, and a person's Higher
 * contrast (TH.12) under `[data-contrast="high"]`. Empty for Whity's own look.
 *
 * Light only, because the server leaves out a dark value equal to Whity's own:
 * on plain `:root` the theme's light border then stayed on in dark mode, and
 * Desert drew near-white lines at night.
 *
 * The server compiles these (ThemeCompiler); this re-validates every name and
 * value before it reaches a `<style>` tag, so plain concatenation is safe:
 * nothing that passes the patterns can hold a quote, brace or semicolon.
 */
export function brandThemeCss(theme: unknown, high?: unknown): string {
  let css = '';
  if (isObject(theme)) {
    const light = declarations(theme.light);
    const vars = varDeclarations(theme.vars) + planeOffset(theme.light);
    const dark = declarations(theme.dark);
    if (light !== '') css += `:root:where(:not(.dark)){${light}}`;
    if (vars !== '') css += `:root{${vars}}`;
    if (dark !== '') css += `.dark{${dark}}`;
    if (hasDarkMenu(theme.light)) css += DARK_MENU_CSS;
    if (hasLightBrand(theme.light)) css += LIGHT_BRAND_MENU_CSS;
    if (isOutline(theme.light)) css += OUTLINE_CSS;
  }
  if (isObject(high)) {
    const highLight = declarations(high.light);
    const highDark = declarations(high.dark);
    if (highLight !== '') css += `:root:where(:not(.dark))[data-contrast="high"]{${highLight}}`;
    if (highDark !== '') css += `.dark[data-contrast="high"]{${highDark}}`;
  }
  return css;
}

/**
 * The theme editor's preview (TH.25): a draft's colours and values on two
 * elements, `[data-theme-preview="light"]` and `[data-theme-preview="dark"]`,
 * so light and dark sit side by side whatever mode the page is in. The same
 * name and value checks as the workspace's theme; nothing reaches `:root`.
 * A scope (lowercase letters and hyphens) lets a page hold several, such as
 * `before-light` and `after-light` in a comparison.
 */
export function previewThemeCss(preview: unknown, scope = ''): string {
  if (!/^[a-z-]*$/.test(scope)) return '';
  if (!isObject(preview)) return '';
  const vars = varDeclarations(preview.vars) + planeOffset(preview.light);
  let css = '';
  for (const mode of ['light', 'dark'] as const) {
    const body = declarations(preview[mode]) + vars;
    if (body !== '') css += `[data-theme-preview="${scope}${mode}"]{${body}}`;
  }
  return css;
}
