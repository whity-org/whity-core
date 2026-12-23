/**
 * @whity/plugin-sdk/skin (SDK 1.238): make, check and read skins.
 *
 *   import { defineSkin } from '@whity/plugin-sdk/skin';
 *   export default defineSkin({ id: 'acme.harbour', version: '1.0.0', name: { en: 'Harbour', ar: 'الميناء' }, brand: { colour: '#0e7c66' } });
 *
 * Runs in the browser and in Node; nothing here needs a server. Reading and
 * previewing files is in `@whity/plugin-sdk/skin/node`.
 */
import type { Skin, SkinInput } from '#skin/types';

export * from '#skin/types';
export { validateSkin, assetsOf, type SkinIssue, type SkinReport, type ValidateOptions } from '#skin/validate';
export { artIn, compileSkin, resolveSkin, fullColours, type ResolvedSkin, type SkinPayload, type Art, type ArtFiles, type CompileOptions } from '#skin/compile';
export { artCss, emptyArtCss, iconCss, skinCss, skinFontCss, bridgeCss, KIT_BRIDGES } from '#skin/css';
export { skinFromColour, skinFromLogo, coloursFromSvg, rankColours, canCarryText, PERSONALITIES, type Personality, type DeriveOptions } from '#skin/derive';
export { themeFromCssVariables, themeFromDesignTokens, type Imported } from '#skin/import';
export { contrast, bestLabel } from '#skin/colour';
export { TEXT_PAIRS, NON_TEXT_PAIRS, type Adjustment } from '#skin/theme';
export { BASE_COLOURS } from '#skin/base.generated';
export { MENU_IDS } from '#skin/names.generated';

/** The address of the schema, so an editor completes and checks a skin.json as it is typed. */
export const SKIN_SCHEMA_URL = 'https://whity.dev/schema/skin/v1.json';

/**
 * A typed skin. The compiler catches a misspelt key or value; `validateSkin`
 * catches the rest (a font with no Arabic, a colour that can't be read).
 */
export function defineSkin(skin: SkinInput): Skin {
  return { $schema: SKIN_SCHEMA_URL, schemaVersion: 1, ...skin };
}

/** The key order of the file, so the TypeScript and PHP builders write the same bytes. */
const ORDER = ['$schema', 'schemaVersion', 'id', 'version', 'name', 'description', 'author', 'extends', 'brand', 'theme', 'fonts', 'typography', 'icons', 'components', 'shell', 'signIn', 'art', 'words'];

export function skinJson(skin: Skin): string {
  const ordered = Object.fromEntries(ORDER.filter((k) => skin[k as keyof Skin] !== undefined).map((k) => [k, skin[k as keyof Skin]]));
  return `${JSON.stringify(ordered, null, 2)}\n`;
}
