/**
 * The skin file (docs/design/50-skins.md): one versioned file that brands
 * everything a customer sees. It is data: no CSS, no scripts, no URLs. The
 * same shape as schemas/skin/v1.json and Whity\Sdk\Skin\Skin.
 *
 * STABILITY. Within schemaVersion 1 keys and values are only added. A value
 * that stops being recommended is marked `@deprecated` here for at least two
 * SDK minors and three months, keeps compiling, and `validateSkin` says what
 * to use instead.
 */
import type { MENU_IDS } from '#skin/names.generated';

export type Hex = `#${string}`;
export interface Bilingual {
  en: string;
  ar?: string;
}

export const SHAPES = ['square', 'crisp', 'whity', 'soft', 'round', 'pebble', 'cut'] as const;
export const FAMILIES = ['buttons', 'fields', 'chips', 'cards', 'dialogs', 'tables', 'navigation'] as const;
export const SCHEMES = ['calm', 'tonal', 'vibrant', 'expressive', 'monochrome'] as const;
export const NEUTRALS = ['pure', 'warm', 'cool', 'tinted'] as const;
export const FONT_PAIRS = ['noto', 'plex', 'readex', 'cairo', 'kufi', 'rubik', 'alexandria', 'naskh', 'ibm-kufi', 'source-sans'] as const;
export const LATIN_FACES = ['noto-sans', 'ibm-plex-sans', 'source-sans-3', 'readex-pro', 'cairo', 'rubik', 'alexandria', 'noto-serif'] as const;
export const ARABIC_FACES = ['noto-sans-arabic', 'ibm-plex-sans-arabic', 'noto-kufi-arabic', 'noto-naskh-arabic', 'readex-pro', 'cairo', 'rubik', 'alexandria'] as const;
export const DENSITIES = ['compact', 'standard', 'comfortable'] as const;
export const ELEVATIONS = ['plane', 'soft', 'flat', 'outline'] as const;
export const FLOATS = ['light', 'standard', 'strong'] as const;
export const MOTIONS = ['calm', 'standard', 'expressive', 'brisk'] as const;
export const SCALES = ['standard', 'roomy', 'large'] as const;

export type Shape = (typeof SHAPES)[number];
type OneOf<T extends readonly unknown[]> = T[number];

/** The theme v1 choices, unchanged (schemas/theme/v1.json without its id, version and name). */
export interface ThemeChoices {
  colour?: {
    seeds?: { primary?: Hex; secondary?: Hex; tertiary?: Hex; highlight?: Hex };
    scheme?: OneOf<typeof SCHEMES>;
    neutral?: OneOf<typeof NEUTRALS>;
    contrast?: 'standard' | 'high';
    exactSeeds?: boolean;
    darkPrimary?: 'lighter' | 'keep';
    overrides?: { light?: Partial<Record<ColourRole, Hex>>; dark?: Partial<Record<ColourRole, Hex>> };
  };
  type?: {
    family?: OneOf<typeof FONT_PAIRS>;
    headingFamily?: OneOf<typeof FONT_PAIRS> | 'same';
    faces?: { latin?: OneOf<typeof LATIN_FACES>; arabic?: OneOf<typeof ARABIC_FACES> };
    scale?: OneOf<typeof SCALES>;
    titleWeight?: 500 | 600;
    emphasis?: 'quiet' | 'expressive';
  };
  shape?: { preset?: Shape; morph?: 'off' | 'on'; components?: Partial<Record<OneOf<typeof FAMILIES>, Shape>> };
  density?: OneOf<typeof DENSITIES>;
  elevation?: { style?: OneOf<typeof ELEVATIONS>; float?: OneOf<typeof FLOATS> };
  motion?: { preset?: OneOf<typeof MOTIONS> };
  documents?: { accentUse?: 'title' | 'title-and-headings'; titleFace?: 'readex' | 'noto'; largePrint?: boolean };
}

/** Every colour a skin may set by hand, per mode (ThemeCompiler::overridableRoles). */
export const COLOUR_ROLES = [
  'background', 'foreground', 'card', 'card-foreground', 'popover', 'popover-foreground', 'secondary',
  'secondary-foreground', 'muted', 'muted-foreground', 'accent', 'accent-foreground', 'border', 'input', 'sidebar',
  'sidebar-foreground', 'sidebar-accent', 'sidebar-accent-foreground', 'sidebar-border', 'divider', 'table-header',
  'primary', 'primary-foreground', 'brand', 'brand-foreground', 'ring', 'primary-tint', 'primary-tint-foreground',
  'sidebar-primary', 'sidebar-primary-foreground', 'plane-deep', 'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5',
  'primary-container', 'on-primary-container', 'secondary-container', 'on-secondary-container', 'tertiary',
  'tertiary-foreground', 'tertiary-container', 'on-tertiary-container', 'surface-1', 'surface-2', 'surface-3',
  'surface-4', 'surface-5', 'highlight', 'heading', 'link', 'primary-hover', 'primary-pressed', 'highlighter',
  'on-highlighter', 'float-border',
] as const;
export type ColourRole = (typeof COLOUR_ROLES)[number];

/** The variants of each component family. The first of each is Whity's own look. */
export const COMPONENT_VARIANTS = {
  /** `tonal`: a soft fill. `poster`: big, heavy, flat. `ruled`: an outline with a double foot. `flat`: a plain fill and a bold label (SDK 1.253). */
  button: ['filled', 'tonal', 'poster', 'ruled', 'flat'],
  /** `raised`: a shadow, no border. `tinted`: a fill, no border. `ruled`: a rule on top, no box. */
  card: ['bordered', 'raised', 'tinted', 'ruled'],
  /** `striped`: every other row filled. `cards`: each row its own card. `ledger`: rules, no box. */
  table: ['lines', 'striped', 'cards', 'ledger'],
  /** `filled`: a fill and a foot line. `underlined`: a foot line only. */
  field: ['boxed', 'filled', 'underlined'],
  /** How the open page is marked in the menu. `raised`: on the card colour, bold, with the highlight at its start (SDK 1.253). */
  navigation: ['tint', 'pill', 'bar', 'underline', 'raised'],
} as const;
export type ComponentFamily = keyof typeof COMPONENT_VARIANTS;
export type SkinComponents = { [F in ComponentFamily]?: (typeof COMPONENT_VARIANTS)[F][number] };

export const SHELL_LAYOUTS = ['sidebar', 'topbar', 'rail'] as const;
export const SHELL_TONES = ['page', 'ink', 'brand'] as const;
export const SIGN_IN_LAYOUTS = ['split', 'cover', 'centred', 'letterhead'] as const;
export const HEADING_CASES = ['normal', 'upper'] as const;
export const HEADING_SCALES = ['standard', 'loud'] as const;
/** The face of figures in tables and totals (SDK 1.253). `mono` is Whity's own. */
export const NUMBER_FACES = ['mono', 'text'] as const;

/** A path inside the skin's own folder, such as `assets/art.svg`. */
export type AssetPath = string;

export interface SkinFont {
  /** Named by `typography` as `skin:<id>`. */
  id: string;
  /** The family's real name, for the licence page and exports. */
  family: string;
  /** Which scripts the files cover. A skin needs both between its body faces. */
  scripts: readonly ('latin' | 'arabic')[];
  /** woff2 only. `weight` is the slot it fills: put the brand's bold at 600 if that is its strong cut. A heading font with a 700 file has its headings at 700 (SDK 1.253); nothing else is. */
  files: readonly { path: AssetPath; weight: 400 | 500 | 600 | 700; script?: 'latin' | 'arabic' }[];
  licence: {
    /** `OFL-1.1`, `Apache-2.0`, or `commercial` with `holder`. */
    id: 'OFL-1.1' | 'Apache-2.0' | 'UFL-1.0' | 'commercial';
    /** The licence text, shipped with the skin. Needed for an open licence; leave a commercial one out, files here are public. */
    file?: AssetPath;
    /** Commercial fonts: who holds the licence. */
    holder?: string;
    /** Commercial fonts: that it covers self-hosted web use. */
    webUse?: boolean;
  };
}

/** `skin:<id>` for one of the skin's own fonts, or a face Whity already hosts. */
export type FaceRef = `skin:${string}` | OneOf<typeof LATIN_FACES> | OneOf<typeof ARABIC_FACES>;

/** One of Whity's menu entries, or `plugin-<feature id>` for a plugin's screen (SDK 1.242). */
export type MenuId = (typeof MENU_IDS)[number] | `plugin-${string}`;

/** One picture: `dark` is used on dark grounds, else `light`. */
export interface PictureFiles {
  light: AssetPath;
  dark?: AssetPath;
}
/**
 * A picture and, where it carries words, its version for a language (SDK
 * 1.248). A language without its own shows the default, and a version without
 * a dark file shows its light one.
 */
export interface Picture extends PictureFiles {
  en?: PictureFiles;
  ar?: PictureFiles;
}

export interface AppIcon {
  /** The icon as a phone or computer shows it. */
  app: AssetPath;
  /** For a phone that cuts icons to its own shape: the same, with the symbol inside the central 80% circle. */
  maskable?: AssetPath;
  /** For a browser tab, where 16 pixels must read. Without it, `app`. */
  tab?: AssetPath;
}

export interface SkinMenu {
  /** Role names this menu is for, or `*` for everyone else. */
  roles: readonly string[];
  /** Menu entries by navigation id, in order, with the brand's own words. */
  items: readonly { id: MenuId | (string & {}); label?: Bilingual }[];
  /** What happens to entries not listed. Hiding is tidiness, never security. */
  rest?: 'after' | 'more';
}

export interface Skin {
  $schema?: string;
  schemaVersion: 1;
  /** `vendor.name`, lowercase. */
  id: string;
  version: string;
  name: Bilingual;
  description?: Bilingual;
  author?: { name: string };
  /** The id of a skin this one starts from. Keys it doesn't set come from there. */
  extends?: string;
  brand?: {
    /** What the product is called until a workspace names itself. */
    name?: Bilingual;
    /** The brand colour, kept exactly as given wherever `brand` is used. */
    colour?: Hex;
    /** The brand's own near-black (SDK 1.253): text on the brand colour where it reads, and an ink-toned menu. Kept dark enough to carry white text. */
    ink?: Hex;
    /** The wide logo. Give an Arabic wordmark as `ar`. */
    logo?: Picture;
    mark?: Picture;
    /** The logo where the product stands alone: signing in, an error, offline (SDK 1.256). Without it, `logo`. */
    standalone?: Picture;
    /** The app's icon with its own background, edge to edge and square, as SVG or PNG (SDK 1.256). Without it, `mark` on white. */
    icon?: AppIcon;
    /** Shown while something loads, in place of Whity's spinner (SDK 1.256). An animated SVG; slow it down itself under `prefers-reduced-motion`. */
    loader?: Picture;
  };
  theme?: ThemeChoices;
  fonts?: readonly SkinFont[];
  typography?: {
    body?: { latin?: FaceRef; arabic?: FaceRef };
    heading?: { latin?: FaceRef; arabic?: FaceRef };
    headingCase?: OneOf<typeof HEADING_CASES>;
    headingScale?: OneOf<typeof HEADING_SCALES>;
    /** Figures in tables and totals: Whity's fixed-width face, or your text face (SDK 1.253). */
    numbers?: OneOf<typeof NUMBER_FACES>;
  };
  components?: SkinComponents;
  shell?: { layout?: OneOf<typeof SHELL_LAYOUTS>; tone?: OneOf<typeof SHELL_TONES>; menus?: readonly SkinMenu[] };
  signIn?: {
    layout?: OneOf<typeof SIGN_IN_LAYOUTS>;
    artwork?: Picture;
    headline?: Bilingual;
    message?: Bilingual;
  };
  /** Drawings, each one file or a picture. */
  art?: {
    /** On empty lists, and on error pages without `error`. */
    empty?: AssetPath | Picture;
    /** On error pages, a page that isn't there and the offline page (SDK 1.256). */
    error?: AssetPath | Picture;
    /** Beside the greeting on Home (SDK 1.256). */
    home?: AssetPath | Picture;
  };
  words?: { strings?: Readonly<Record<string, Bilingual>> };
}

/** What a caller types: `schemaVersion` is filled in by `defineSkin`. */
export type SkinInput = Omit<Skin, 'schemaVersion' | '$schema'>;
