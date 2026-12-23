'use strict';

/**
 * The document faces the image doesn't ship (WHIT-733 part 2): Readex Pro 600
 * for document titles (3.1, E.35) and Geist Mono for codes (3.4), the same
 * OFL-licensed files and the same @font-face rules the app uses
 * (packages/tokens/generated/fonts.css). The body face, Noto Sans and Noto
 * Sans Arabic, comes from the image's fonts-noto-core.
 *
 * Embedded as data URIs: the page is built from a string, so a file: or
 * http: font URL wouldn't load, and the PDF must not depend on a network.
 * Read once at module load. The files come from RENDER_FONT_DIR (the image
 * copies them to /app/fonts), else packages/tokens/fonts in the repository.
 * A missing file is skipped with a warning, and the stacks fall back to the
 * body face and DejaVu Sans Mono as they did before.
 */

const fs = require('fs');
const path = require('path');

// The Arabic range of Readex Pro, as packages/tokens declares it.
const ARABIC_RANGE = 'U+0600-06FF,U+0750-077F,U+0870-088E,U+0890-0891,U+0897-08E1,U+08E3-08FF,U+200C-200E,U+2010-2011,U+204F,U+2E41,U+FB50-FDFF,U+FE70-FE74,U+FE76-FEFC';

// In this order, as packages/tokens declares them: the Arabic face after the
// Latin one, so its unicode-range wins for Arabic text.
const FACES = [
  { family: 'Geist Mono', weight: 400, file: 'geist-mono-400.woff2' },
  { family: 'Geist Mono', weight: 500, file: 'geist-mono-500.woff2' },
  { family: 'Readex Pro', weight: 600, file: 'readex-pro-latin-600.woff2' },
  { family: 'Readex Pro', weight: 600, file: 'readex-pro-arabic-600.woff2', range: ARABIC_RANGE },
];

function fontDir() {
  return process.env.RENDER_FONT_DIR || path.resolve(__dirname, '../../../packages/tokens/fonts');
}

/**
 * The @font-face rules for every face whose file is present.
 *
 * @param {string} [dir]
 * @returns {{css: string, missing: string[]}}
 */
function fontFaces(dir = fontDir()) {
  const rules = [];
  const missing = [];
  for (const face of FACES) {
    let bytes;
    try {
      bytes = fs.readFileSync(path.join(dir, face.file));
    } catch {
      missing.push(face.file);
      continue;
    }
    rules.push(
      '@font-face {\n'
      + `  font-family: '${face.family}';\n`
      + '  font-style: normal;\n'
      + `  font-weight: ${face.weight};\n`
      + '  font-display: block;\n'
      + `  src: url(data:font/woff2;base64,${bytes.toString('base64')}) format('woff2');\n`
      + (face.range ? `  unicode-range: ${face.range};\n` : '')
      + '}',
    );
  }

  return { css: rules.join('\n'), missing };
}

/**
 * Liberation Serif (OFL, the metrics of Times New Roman) for a form printed in
 * serif (WHIT-1708): the unmodified TrueType files the image takes from
 * Debian's fonts-liberation2. Some two megabytes, so they are embedded only in
 * the documents that ask for them. Outside the image, where they are missing,
 * the stack falls back to an installed serif.
 */
const SERIF_FACES = [
  { weight: 400, style: 'normal', file: 'LiberationSerif-Regular.ttf' },
  { weight: 600, style: 'normal', file: 'LiberationSerif-Bold.ttf' },
  { weight: 400, style: 'italic', file: 'LiberationSerif-Italic.ttf' },
  { weight: 600, style: 'italic', file: 'LiberationSerif-BoldItalic.ttf' },
];
const serifCss = new Map();

function serifFaces(dir = fontDir()) {
  if (!serifCss.has(dir)) {
    serifCss.set(dir, SERIF_FACES.map((face) => {
      try {
        const bytes = fs.readFileSync(path.join(dir, face.file)).toString('base64');
        return `@font-face { font-family: 'Liberation Serif'; font-style: ${face.style}; font-weight: ${face.weight}; font-display: block; src: url(data:font/ttf;base64,${bytes}) format('truetype'); }`;
      } catch {
        console.warn(`[flow] ${face.file} not found in ${dir}, serif forms fall back to an installed serif`);
        return '';
      }
    }).join('\n'));
  }
  return serifCss.get(dir);
}

/**
 * The heavy faces of a named look (WHIT-1827): Noto Sans and Noto Sans Arabic
 * at weight 900, normal and narrow, static subsets cut from the upstream
 * variable fonts. Under family names of their own and only in documents with a
 * look, so no other document's fallback changes.
 */
const LOOK_FACES = [
  { family: 'Noto Sans Heavy', file: 'noto-sans-latin-heavy.woff2' },
  { family: 'Noto Sans Heavy Narrow', file: 'noto-sans-latin-heavy-narrow.woff2' },
  { family: 'Noto Sans Arabic Heavy', file: 'noto-sans-arabic-heavy.woff2', range: ARABIC_RANGE },
  { family: 'Noto Sans Arabic Heavy Narrow', file: 'noto-sans-arabic-heavy-narrow.woff2', range: ARABIC_RANGE },
];
const lookCss = new Map();

function lookFaces(dir = process.env.RENDER_FONT_DIR || path.resolve(__dirname, '../../fonts')) {
  if (!lookCss.has(dir)) {
    lookCss.set(dir, LOOK_FACES.map((face) => {
      try {
        const bytes = fs.readFileSync(path.join(dir, face.file)).toString('base64');
        return `@font-face { font-family: '${face.family}'; font-style: normal; font-weight: 900; font-display: block; src: url(data:font/woff2;base64,${bytes}) format('woff2');${face.range ? ` unicode-range: ${face.range};` : ''} }`;
      } catch {
        console.warn(`[flow] ${face.file} not found in ${dir}, looks fall back to the body face`);
        return '';
      }
    }).join('\n'));
  }
  return lookCss.get(dir);
}

const loaded = fontFaces();
if (loaded.missing.length > 0) {
  console.warn(`[flow] document fonts not found in ${fontDir()}, falling back: ${loaded.missing.join(', ')}`);
}

module.exports = { FONT_FACES: loaded.css, fontFaces, FACES, serifFaces, SERIF_FACES, lookFaces, LOOK_FACES };
