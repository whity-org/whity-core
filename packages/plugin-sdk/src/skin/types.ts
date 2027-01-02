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
  /** `tonal`: a soft fill. `poster`: big, heavy, flat. `ruled`: an outline with a double foot. `flat`: a plain fill and a bold label (SDK 1.253). `bold`: the same, taller, and a thick line around the second button (SDK 1.257). */
  button: ['filled', 'tonal', 'poster', 'ruled', 'flat', 'bold'],
  /** `raised`: a shadow, no border. `tinted`: a fill, no border. `ruled`: a rule on top, no box. `outlined`: a thick line, thin again around a form, a table or long text (SDK 1.257). */
  card: ['bordered', 'raised', 'tinted', 'ruled', 'outlined'],
  /** `striped`: every other row filled. `cards`: each row its own card. `ledger`: rules, no box. */
  table: ['lines', 'striped', 'cards', 'ledger'],
  /** `filled`: a fill and a foot line. `underlined`: a foot line only. `soft`: a tint with its own edge (SDK 1.257). */
  field: ['boxed', 'filled', 'underlined', 'soft'],
  /** How the open page is marked in the menu. `raised`: on the card colour, bold, with the highlight at its start (SDK 1.253). `icon`: its icon and a strong label say it, with no fill (SDK 1.257). */
  navigation: ['tint', 'pill', 'bar', 'underline', 'raised', 'icon'],
  /** Headline numbers (SDK 1.257). `circle`: each in a ring, which grows to a pill from four characters on. `large`: a big figure in the main colour. `strip`: one row between lines. */
  /** `figure`: a large number in the text's own colour, in its box (SDK 1.297). */
  stat: ['boxed', 'circle', 'large', 'strip', 'figure'],
  /** The numbers of steps (SDK 1.257). `ring`: large, in a thick ring. `pill`: each step a pill. `line`: a figure over a line. */
  step: ['dots', 'ring', 'pill', 'line'],
  /** SDK 1.257. `pill`: the open tab is filled. `boxed`: the open tab has a line around it. `segmented`: all tabs on one soft ground, the open one raised on it (SDK 1.295). */
  tab: ['line', 'pill', 'boxed', 'segmented'],
  /** SDK 1.257. `outlined`: a line around the word. `plain`: a line under it. */
  badge: ['tint', 'outlined', 'plain'],
  /** SDK 1.257. */
  avatar: ['round', 'square'],
  /** The foot of a page's title (SDK 1.257). `rule`: a thick line. `plain`: none. */
  header: ['line', 'rule', 'plain'],
  /** A card or number tile a page marks as the one that matters most, with `featured` (SDK 1.295). `brand`: on the main colour. `ink`: on the brand's dark. `tint`: on the soft main colour. */
  featured: ['brand', 'ink', 'tint'],
  /** The main button on a featured card (SDK 1.299). `plain`: the card's two colours swapped. `highlighter`, `brand`: your highlighter or main colour, with its own words on it. Where the button can't be told from the card (3:1), in light or dark, it stays `plain`. */
  action: ['plain', 'highlighter', 'brand'],
} as const;
export type ComponentFamily = keyof typeof COMPONENT_VARIANTS;
export type SkinComponents = { [F in ComponentFamily]?: (typeof COMPONENT_VARIANTS)[F][number] };

export const SHELL_LAYOUTS = ['sidebar', 'topbar', 'rail'] as const;
export const SHELL_TONES = ['page', 'ink', 'brand'] as const;
export const SIGN_IN_LAYOUTS = ['split', 'cover', 'centred', 'letterhead'] as const;
export const HEADING_CASES = ['normal', 'upper'] as const;
export const HEADING_SCALES = ['standard', 'loud', 'poster'] as const;
/** Behind a page's title (SDK 1.257). `marker`: a highlighter along the foot of each line. `block`: behind the whole line. In the dark a marker is a thin line under the last row. A title of more than two lines has none. */
export const HEADING_MARKS = ['none', 'marker', 'block'] as const;
/** 300 and 700 to 900 need a file of your own at that weight (SDK 1.257). */
export const HEADING_WEIGHTS = [300, 400, 500, 600, 700, 800, 900] as const;
export const LABEL_WEIGHTS = [500, 600, 700, 800] as const;
export const FONT_WEIGHTS = [300, 400, 500, 600, 700, 800, 900] as const;
export const TEXT_LINES = ['standard', 'open'] as const;
/** The face of figures in tables and totals (SDK 1.253). `mono` is Whity's own, `heading` your heading face (SDK 1.257). */
export const NUMBER_FACES = ['mono', 'text', 'heading'] as const;
/** How every icon is drawn (SDK 1.257). The first of each is Whity's own. */
export const ICON_CHOICES = {
  weight: ['standard', 'light', 'bold'],
  ends: ['round', 'square'],
  /** `two-tone`: the shape is lightly filled in the icon's own colour. */
  fill: ['outline', 'two-tone'],
  /** Behind the icons of the menu. */
  container: ['none', 'tile', 'circle'],
  /** The open page's icon. `filled`: its tile takes the main colour, its circle the highlighter. */
  open: ['plain', 'filled'],
} as const;
export type IconChoice = keyof typeof ICON_CHOICES;

/** A path inside the skin's own folder, such as `assets/art.svg`. */
export type AssetPath = string;

export interface SkinFont {
  /** Named by `typography` as `skin:<id>`. */
  id: string;
  /** The family's real name, for the licence page and exports. */
  family: string;
  /** Which scripts the files cover. A skin needs both between its body faces. */
  scripts: readonly ('latin' | 'arabic')[];
  /** woff2 only. `weight` is the slot it fills: put the brand's bold at 600 if that is its strong cut. A heading font with a 700 file has its headings at 700 (SDK 1.253). 300, 800 and 900 are used only where `headingWeight` or `labelWeight` asks for them (SDK 1.257). */
  files: readonly { path: AssetPath; weight: OneOf<typeof FONT_WEIGHTS>; script?: 'latin' | 'arabic' }[];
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
  items: readonly { id: MenuId | (string & {}); label?: Bilingual; /** Its group starts open, and other groups opening don't close it (SDK 1.297). */ open?: boolean }[];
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
    /** Buttons, the menu, tabs and badges (SDK 1.257). Without it, `body`. */
    labels?: { latin?: FaceRef; arabic?: FaceRef };
    /** SDK 1.257. */
    headingWeight?: OneOf<typeof HEADING_WEIGHTS>;
    /** Of buttons, tabs, badges and the open page in the menu (SDK 1.257). */
    labelWeight?: OneOf<typeof LABEL_WEIGHTS>;
    /** A highlighter behind the page's title, and only there (SDK 1.257). Its colour is `highlighter`. */
    headingMark?: OneOf<typeof HEADING_MARKS>;
    /** `open`: more room between the lines of running text (SDK 1.257). */
    textLine?: OneOf<typeof TEXT_LINES>;
  };
  /** How icons are drawn, and your own (SDK 1.257). */
  icons?: { [C in IconChoice]?: (typeof ICON_CHOICES)[C][number] } & {
    /** Your own SVG for an icon, by its name in Whity (`home`) or in Tabler. Only its shape is used: it takes the colour of the text beside it. The rest follow the choices above. */
    files?: Readonly<Record<string, AssetPath>>;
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
