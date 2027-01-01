#!/usr/bin/env node
/**
 * Writes schemas/skin/v1.json and its two copies (the PHP SDK's resource and
 * this package's TypeScript module) from the lists in src/skin/types.ts and
 * from schemas/theme/v1.json, whose choices a skin's `theme` takes unchanged.
 * Menu ids come from web/lib/routes/stable-ids.json, the list whose ids keep
 * their meaning across releases.
 * One source, so the editor's autocomplete, the PHP check and the TypeScript
 * check can't disagree. `--check` fails when a copy is stale.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import * as T from '../src/skin/types.ts';

const root = new URL('../../../', import.meta.url);
const theme = JSON.parse(readFileSync(new URL('schemas/theme/v1.json', root), 'utf8'));
const menuIds = Object.keys(JSON.parse(readFileSync(new URL('web/lib/routes/stable-ids.json', root), 'utf8')).nav).sort();
const object = (properties, required = [], extra = {}) => ({
  type: 'object',
  additionalProperties: false,
  ...(required.length > 0 ? { required } : {}),
  ...extra,
  properties,
});
const ref = (name) => ({ $ref: `#/$defs/${name}` });
const variants = object(Object.fromEntries(Object.entries(T.COMPONENT_VARIANTS).map(([k, v]) => [k, { enum: [...v] }])));
variants.description = 'How each kind of component is drawn. The first value of each is Whity\'s own.';
const themeKeys = ['colour', 'type', 'shape', 'density', 'elevation', 'motion', 'documents'];
const art = ref('picture');
const faces = object({ latin: ref('face'), arabic: ref('face') });

const schema = {
  $schema: 'https://json-schema.org/draft/2020-12/schema',
  $id: 'https://whity.dev/schema/skin/v1.json',
  title: 'Whity skin',
  description: 'One file that brands everything a customer sees (docs/design/50-skins.md). Choices, words and files, never CSS, scripts or URLs. `theme` is the theme v1 format, unchanged.',
  ...object(
    {
      $schema: { type: 'string', maxLength: 200 },
      schemaVersion: { const: 1 },
      id: theme.properties.id,
      version: theme.properties.version,
      name: ref('bilingual'),
      description: ref('bilingual'),
      author: theme.properties.author,
      extends: { ...theme.properties.id, description: 'A skin this one starts from. Keys not set here come from it.' },
      brand: object({
        name: { ...ref('bilingual'), description: 'What the product is called until a workspace names itself.' },
        colour: { ...ref('hex'), description: 'Kept exactly as given wherever the brand colour is a surface: the sign-in panel, a brand-toned menu, the app icon.' },
        ink: { ...ref('hex'), description: 'Your near-black (SDK 1.253): text on the brand colour where it reads, and an ink-toned menu.' },
        logo: art,
        mark: art,
        standalone: { ...art, description: 'The logo where the product stands alone: signing in, an error, offline (SDK 1.256). Without it, logo.' },
        icon: { ...object({ app: ref('iconFile'), maskable: ref('iconFile'), tab: ref('iconFile') }, ['app']), description: 'The app\'s icon with its own background, square and to the edges (SDK 1.256). maskable: the symbol inside the central 80% circle. tab: for a browser tab.' },
        loader: { ...art, description: 'Shown while something loads (SDK 1.256): an animated SVG that slows down by itself under prefers-reduced-motion.' },
      }),
      theme: object(Object.fromEntries(themeKeys.map((k) => [k, theme.properties[k]]))),
      fonts: { type: 'array', maxItems: 4, items: ref('font') },
      typography: object({
        body: faces,
        heading: faces,
        headingCase: { enum: [...T.HEADING_CASES], description: 'upper: Latin headings in capitals. Arabic has none, so it is unchanged.' },
        headingScale: { enum: [...T.HEADING_SCALES] },
        headingWeight: { enum: [...T.HEADING_WEIGHTS], description: '300 and 700 to 900 need a file of your own at that weight (SDK 1.257).' },
        headingMark: { enum: [...T.HEADING_MARKS], description: 'A highlighter behind the page\'s title: marker along the foot of each line, block behind the whole line (SDK 1.257).' },
        labels: { ...faces, description: 'Buttons, the menu, tabs and badges (SDK 1.257). Without it, body.' },
        labelWeight: { enum: [...T.LABEL_WEIGHTS], description: '700 and 800 need a file of your own at that weight (SDK 1.257).' },
        textLine: { enum: [...T.TEXT_LINES], description: 'open: more room between the lines of running text (SDK 1.257).' },
        numbers: { enum: [...T.NUMBER_FACES], description: 'Figures in tables and totals: mono is a fixed-width face, text is your own (SDK 1.253), heading your heading face (SDK 1.257).' },
      }),
      icons: {
        ...object({
          ...Object.fromEntries(Object.entries(T.ICON_CHOICES).map(([k, v]) => [k, { enum: [...v] }])),
          files: {
            type: 'object',
            maxProperties: 80,
            description: 'Your own SVG for an icon, by its name in Whity (home) or in Tabler. Only its shape is used, in the colour of the text beside it.',
            propertyNames: { pattern: '^[a-z][a-z0-9-]{0,60}$' },
            additionalProperties: ref('iconSvg'),
          },
        }),
        description: 'How every icon is drawn, and what stands behind the menu\'s (SDK 1.257).',
      },
      components: variants,
      shell: object({
        layout: { enum: [...T.SHELL_LAYOUTS] },
        tone: { enum: [...T.SHELL_TONES], description: 'page: the page\'s greys. ink: near-black, or brand.ink, in both modes. brand: the brand colour.' },
        menus: { type: 'array', maxItems: 20, items: ref('menu') },
      }),
      signIn: object({ layout: { enum: [...T.SIGN_IN_LAYOUTS] }, artwork: art, headline: ref('bilingual'), message: ref('bilingual') }),
      art: object({
        empty: { description: 'On empty lists, and on error pages without error. One file, or a picture with a dark or language version.', anyOf: [ref('asset'), art] },
        error: { description: 'On error pages, a page that isn\'t there and the offline page (SDK 1.256).', anyOf: [ref('asset'), art] },
        home: { description: 'Beside the greeting on Home (SDK 1.256).', anyOf: [ref('asset'), art] },
      }),
      words: object({
        strings: {
          type: 'object',
          maxProperties: 400,
          description: 'Your words for an interface string, by its key: "common:sidebar.item.contacts".',
          propertyNames: { pattern: '^[a-z0-9_-]+:[A-Za-z0-9_.-]+$' },
          additionalProperties: ref('bilingual'),
        },
      }),
    },
    ['schemaVersion', 'id', 'version', 'name']
  ),
  $defs: {
    ...theme.$defs,
    asset: { type: 'string', pattern: '^assets/[A-Za-z0-9][A-Za-z0-9_-]{0,100}[.](svg|png|webp|jpg|woff2|txt)$', description: 'A file directly inside the skin\'s own assets folder.' },
    iconFile: { type: 'string', pattern: '^assets/[A-Za-z0-9][A-Za-z0-9_-]{0,100}[.](svg|png)$', description: 'An SVG or PNG directly inside the skin\'s own assets folder.' },
    iconSvg: { type: 'string', pattern: '^assets/[A-Za-z0-9][A-Za-z0-9_-]{0,100}[.]svg$', description: 'An SVG directly inside the skin\'s own assets folder.' },
    pictureFiles: object({ light: ref('asset'), dark: ref('asset') }, ['light']),
    picture: {
      description: 'light and dark are the default. en and ar replace them for that language: use them for a picture with words in it. One without dark shows its light file.',
      ...object({ light: ref('asset'), dark: ref('asset'), en: ref('pictureFiles'), ar: ref('pictureFiles') }, ['light']),
    },
    face: { type: 'string', pattern: `^(skin:[a-z0-9]+(-[a-z0-9]+)*|${[...new Set([...T.LATIN_FACES, ...T.ARABIC_FACES])].join('|')})$`, description: 'skin:<font id> for your own font, or a face Whity hosts.' },
    font: object(
      {
        id: { type: 'string', pattern: '^[a-z0-9]+(-[a-z0-9]+)*$', maxLength: 40 },
        family: ref('text'),
        scripts: { type: 'array', minItems: 1, maxItems: 2, items: { enum: ['latin', 'arabic'] } },
        files: {
          type: 'array',
          minItems: 1,
          maxItems: 12,
          items: object({ path: ref('asset'), weight: { enum: [...T.FONT_WEIGHTS] }, script: { enum: ['latin', 'arabic'] } }, ['path', 'weight']),
        },
        licence: object(
          { id: { enum: ['OFL-1.1', 'Apache-2.0', 'UFL-1.0', 'commercial'] }, file: ref('asset'), holder: ref('text'), webUse: { type: 'boolean' } },
          ['id']
        ),
      },
      ['id', 'family', 'scripts', 'files', 'licence']
    ),
    menuId: {
      description: 'A menu entry of Whity\'s, or plugin-<feature id> for a plugin\'s screen.',
      anyOf: [{ type: 'string', minLength: 1, maxLength: 80 }, { enum: menuIds }],
    },
    menu: object(
      {
        roles: { type: 'array', minItems: 1, maxItems: 20, items: { type: 'string', maxLength: 60 } },
        items: { type: 'array', minItems: 1, maxItems: 30, items: object({ id: ref('menuId'), label: ref('bilingual'), open: { type: 'boolean', description: 'Its group starts open (SDK 1.297).' } }, ['id']) },
        rest: { enum: ['after', 'more'] },
      },
      ['roles', 'items']
    ),
  },
};

const json = `${JSON.stringify(schema, null, 2)}\n`;
const files = {
  'schemas/skin/v1.json': json,
  'sdk/resources/skin.schema.json': json,
  'packages/plugin-sdk/src/skin/skin.schema.json': json,
  'packages/plugin-sdk/src/skin/schema.generated.ts': `// Generated by scripts/generate-skin-schema.mjs. Do not edit.\nexport const SKIN_SCHEMA: Record<string, unknown> = ${JSON.stringify(schema, null, 2)};\n`,
  'packages/plugin-sdk/src/skin/names.generated.ts': `// Generated by scripts/generate-skin-schema.mjs. Do not edit.\n/** The ids of Whity's own menu entries (SDK 1.242). */\nexport const MENU_IDS = [\n${menuIds.map((id) => `  '${id}',\n`).join('')}] as const;\n`,
};
let stale = false;
for (const [name, body] of Object.entries(files)) {
  const file = fileURLToPath(new URL(name, root));
  if (process.argv.includes('--check')) {
    let now = '';
    try {
      now = readFileSync(file, 'utf8').replaceAll('\r\n', '\n');
    } catch {
      // Missing counts as stale.
    }
    if (now !== body) {
      console.error(`${name} is stale. Run: node packages/plugin-sdk/scripts/generate-skin-schema.mjs`);
      stale = true;
    }
  } else {
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, body);
  }
}
process.exit(stale ? 1 : 0);
