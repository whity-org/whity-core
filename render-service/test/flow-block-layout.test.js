'use strict';

/**
 * Per-block LAYOUT: the space around a block, how it behaves at a page
 * boundary, and how wide it is (#1186).
 *
 * These are the properties an author reaches for once the words are right —
 * "keep this heading with its table", "this figure is half a column",
 * "start the appendix on a new page". None of them existed. Spacing was fixed
 * per block TYPE in the stylesheet, break behaviour was fixed in the
 * paginator, and every block was the full column width.
 *
 * Two things below are worth more than the rest.
 *
 * SPACING IS EMITTED AS A CUSTOM PROPERTY, NEVER AN INLINE MARGIN. The
 * stylesheet resets `margin-top` on the first unit of a page so leading air
 * does not push it below the page's own top margin, and an inline margin would
 * outrank that class rule — so every page that happened to begin with a spaced
 * block would start lower than every other page. It shows up only on the pages
 * where the break falls, which is the hardest kind of defect to see.
 *
 * WIDTH IS A PERCENTAGE, and that is the whole answer to "how should this
 * behave on narrower paper". The content column is derived from the page box,
 * so 50% is half a column on A4 and half a column on A5 with nothing restated.
 * A millimetre width would have to be re-authored per paper size and would
 * silently overflow the sizes nobody re-authored it for.
 */

const { validateFlowPayload } = require('../src/flow/document');
const { buildFlowHtml } = require('../src/flow/html');

test('a heading is in the middle only when it asks for it (WHIT-2155)', () => {
  const title = { type: 'heading', level: 2, text: 'Example Bakery', unnumbered: true };
  expect(html({ ...title, align: 'center' })).toContain('flow-heading-2 flow-align-center');
  expect(html(title)).not.toContain('flow-align-center');
});

const withBlock = (block) => ({ content: [{ type: 'paragraph', text: 'body' }, block] });

/**
 * The rendered HTML for a single-block document, WITHOUT the inlined stylesheet
 * and paginator.
 *
 * `buildFlowHtml` inlines both, and both mention every class and data attribute
 * this file asserts about — so a naive "must not contain" would match the CSS
 * rule rather than the block, and would pass whatever the block markup said.
 * Stripping them first is what makes the negative assertions mean anything.
 */
function html(block) {
  return stripSections(stripSections(rawHtml(block), 'style'), 'script');
}

/**
 * Remove every `<tag>...</tag>` section, by INDEX rather than by regex.
 *
 * The regex version of this is a textbook bad tag filter, and CodeQL flags it
 * as one — correctly, since that pattern is the classic broken HTML sanitiser.
 * It was only ever trimming known output inside a test, but keeping it meant
 * either a high-severity alert standing on the branch or a suppression comment,
 * and a suppression is a habit worth not starting over a helper this small.
 */
function stripSections(source, tag) {
  const open = `<${tag}`;
  const close = `</${tag}>`;
  let out = source;

  for (;;) {
    const start = out.indexOf(open);
    if (start === -1) break;
    const end = out.indexOf(close, start);
    if (end === -1) break;
    out = out.slice(0, start) + out.slice(end + close.length);
  }

  return out;
}

function rawHtml(block) {
  return buildFlowHtml({
    page: { widthMm: 210, heightMm: 297, margin: { top: 20, right: 20, bottom: 20, left: 20 } },
    direction: 'ltr',
    lang: 'en',
    labels: {},
    header: null,
    footer: null,
    frontMatter: [],
    content: [block],
    index: { headings: [], tables: [], figures: [] },
  });
}

describe('validating the layout keys', () => {
  test('a block with no layout keys is still fine', () => {
    expect(validateFlowPayload(withBlock({ type: 'paragraph', text: 'x' }))).toBeNull();
  });

  test('accepts spacing, break hints and a width', () => {
    expect(
      validateFlowPayload(
        withBlock({
          type: 'paragraph',
          text: 'x',
          spaceBeforeMm: 6,
          spaceAfterMm: 0,
          breakBefore: true,
          keepWithNext: true,
          keepTogether: false,
          widthPercent: 50,
        })
      )
    ).toBeNull();
  });

  test('refuses a negative or non-numeric space', () => {
    expect(validateFlowPayload(withBlock({ type: 'paragraph', text: 'x', spaceBeforeMm: -1 }))).toMatch(
      /spaceBeforeMm/
    );
    expect(validateFlowPayload(withBlock({ type: 'paragraph', text: 'x', spaceAfterMm: 'wide' }))).toMatch(
      /spaceAfterMm/
    );
  });

  /**
   * Past half a page a "space" is a page break expressed badly — and one the
   * paginator would have to fragment around on every page it touched. The
   * message points at the thing that says it exactly.
   */
  test('refuses a space larger than half a page, and says what to use instead', () => {
    const error = validateFlowPayload(withBlock({ type: 'paragraph', text: 'x', spaceBeforeMm: 200 }));
    expect(error).toMatch(/page break/i);
  });

  test('refuses a non-boolean break hint', () => {
    expect(validateFlowPayload(withBlock({ type: 'paragraph', text: 'x', keepWithNext: 'yes' }))).toMatch(
      /keepWithNext/
    );
  });

  test('refuses a width outside the readable range', () => {
    expect(validateFlowPayload(withBlock({ type: 'figure', src: 'data:image/png;base64,AA', widthPercent: 5 }))).toMatch(
      /widthPercent/
    );
    expect(validateFlowPayload(withBlock({ type: 'figure', src: 'data:image/png;base64,AA', widthPercent: 120 }))).toMatch(
      /widthPercent/
    );
    expect(validateFlowPayload(withBlock({ type: 'figure', src: 'data:image/png;base64,AA', widthPercent: 100 }))).toBeNull();
  });

  /**
   * REFUSED, NOT IGNORED. A page break is a boundary rather than a thing on the
   * page, and a spacer IS vertical space. Accepting the key and dropping it
   * would give an editor a control somebody could change forever with no
   * effect — the defect this whole line of work keeps turning up.
   */
  test('refuses layout on blocks that have no box', () => {
    expect(validateFlowPayload(withBlock({ type: 'pageBreak', spaceBeforeMm: 5 }))).toMatch(/pageBreak/);
    expect(validateFlowPayload(withBlock({ type: 'spacer', heightMm: 5, widthPercent: 50 }))).toMatch(
      /spacer/
    );
  });
});

describe('what reaches the HTML', () => {
  test('a plain block carries no layout of any kind', () => {
    const out = html({ type: 'paragraph', text: 'body' });
    expect(out).not.toMatch(/flow-space-before|flow-space-after|flow-width/);
    expect(out).not.toMatch(/data-keep-with-next|data-keep-together|data-break-before/);
  });

  /**
   * THE ONE THAT MATTERS. A custom property, not `style="margin-top:6mm"`.
   * An inline margin beats `.flow-page-content > :first-child { margin-top: 0 }`
   * on specificity, so the reset that keeps a page starting where every other
   * page starts would stop working — on exactly the pages where a spaced block
   * lands first.
   */
  test('spacing is a custom property and never an inline margin', () => {
    const out = html({ type: 'paragraph', text: 'body', spaceBeforeMm: 6 });

    expect(out).toContain('--flow-space-before:6mm');
    expect(out).toContain('flow-space-before');
    expect(out).not.toMatch(/style="[^"]*margin-top/);
  });

  test('space after is emitted the same way', () => {
    const out = html({ type: 'paragraph', text: 'body', spaceAfterMm: 4 });
    expect(out).toContain('--flow-space-after:4mm');
    expect(out).not.toMatch(/style="[^"]*margin-bottom/);
  });

  test('zero spacing emits nothing rather than a rule that changes nothing', () => {
    const out = html({ type: 'paragraph', text: 'body', spaceBeforeMm: 0 });
    expect(out).not.toContain('flow-space-before');
  });

  test('a width is emitted as the percentage it was given', () => {
    const out = html({ type: 'figure', src: 'data:image/png;base64,AA', widthPercent: 50, anchorId: 'f-1' });
    expect(out).toContain('--flow-width:50%');
    expect(out).toContain('flow-width');
  });

  /** Full width is the default, so saying it explicitly would add a rule that does nothing. */
  test('a hundred per cent emits no width', () => {
    const out = html({ type: 'figure', src: 'data:image/png;base64,AA', widthPercent: 100, anchorId: 'f-1' });
    expect(out).not.toContain('flow-width');
  });

  test('break hints reach the paginator as data attributes', () => {
    const out = html({
      type: 'paragraph',
      text: 'body',
      breakBefore: true,
      keepWithNext: true,
      keepTogether: true,
    });

    expect(out).toContain('data-break-before="1"');
    expect(out).toContain('data-keep-with-next="1"');
    expect(out).toContain('data-keep-together="1"');
  });

  test('a false hint is absent rather than emitted as zero', () => {
    const out = html({ type: 'paragraph', text: 'body', keepWithNext: false });
    expect(out).not.toContain('data-keep-with-next');
  });

  test('layout works on every block type that has a box', () => {
    for (const block of [
      { type: 'heading', level: 1, text: 'H', anchorId: 'h-1' },
      { type: 'paragraph', text: 'p' },
      { type: 'table', rows: [['a']], columns: ['A'], anchorId: 't-1' },
      { type: 'figure', src: 'data:image/png;base64,AA', anchorId: 'f-1' },
    ]) {
      const out = html({ ...block, spaceBeforeMm: 3, keepWithNext: true });
      expect(out).toContain('--flow-space-before:3mm');
      expect(out).toContain('data-keep-with-next="1"');
    }
  });

  /** A figure's own height must survive alongside the layout custom properties. */
  test('a figure keeps its height when it also carries layout', () => {
    const out = html({
      type: 'figure',
      src: 'data:image/png;base64,AA',
      heightMm: 40,
      spaceBeforeMm: 5,
      anchorId: 'f-1',
    });

    expect(out).toContain('height:40mm');
    expect(out).toContain('--flow-space-before:5mm');
  });
});

describe('a divider that prints only if it fits (WHIT-1717)', () => {
  const doc = require('../src/flow/document');
  const { buildFlowHtml: html } = require('../src/flow/html');
  const end = (extra) => ({ content: [{ type: 'paragraph', text: 'x' }, { type: 'divider', text: 'End', ...extra }] });

  test('says so to the paginator, and only when asked', () => {
    const body = (p) => html(doc.normaliseFlowDocument(p)).split('</style>').pop();
    expect(body(end({ onlyIfFits: true }))).toMatch(/data-flow-unit="divider"[^>]*data-only-if-fits="1"/);
    expect(body(end({}))).not.toMatch(/data-flow-unit="divider"[^>]*data-only-if-fits/);
  });

  test('refuses anything but true or false', () => {
    expect(doc.validateFlowPayload(end({ onlyIfFits: 'yes' }))).toMatch(/onlyIfFits/);
    expect(doc.validateFlowPayload(end({ onlyIfFits: true }))).toBeNull();
  });
});

describe('a question note under its text (notePosition)', () => {
  const doc = require('../src/flow/document');
  const { buildFlowHtml: html } = require('../src/flow/html');
  const question = (extra) => ({
    content: [{ type: 'question', number: '1', text: 'Pick one', note: 'Second-language line', choices: { columns: 2, items: [{ label: 'A', text: 'one' }, { label: 'B', text: 'two' }] }, ...extra }],
  });
  const body = (p) => stripSections(stripSections(html(doc.normaliseFlowDocument(p)), 'style'), 'script');
  const order = (markup) => [markup.indexOf('flow-question-note'), markup.indexOf('flow-choices')];

  test('by default the note stays after the choices, as before', () => {
    const [note, choices] = order(body(question({})));
    expect(choices).toBeGreaterThan(-1);
    expect(note).toBeGreaterThan(choices);
  });

  test('"afterText" puts it before the choices, straight under the text', () => {
    const [note, choices] = order(body(question({ notePosition: 'afterText' })));
    expect(note).toBeGreaterThan(-1);
    expect(note).toBeLessThan(choices);
  });

  test('refuses an unknown position', () => {
    expect(doc.validateFlowPayload(question({ notePosition: 'top' }))).toMatch(/notePosition/);
    expect(doc.validateFlowPayload(question({ notePosition: 'afterText' }))).toBeNull();
    expect(doc.validateFlowPayload(question({ notePosition: 'end' }))).toBeNull();
  });
});

describe('a running band that shares its width by content (slotWidths)', () => {
  const doc = require('../src/flow/document');
  const withFooter = (footer) => ({ footer, content: [{ type: 'paragraph', text: 'x' }] });

  test('is off unless asked for, and kept when asked for', () => {
    expect(doc.normaliseFlowDocument(withFooter({ start: 'A-LONG-CODE' })).footer.slotWidths).toBeUndefined();
    expect(doc.normaliseFlowDocument(withFooter({ start: 'A-LONG-CODE', slotWidths: 'content' })).footer.slotWidths).toBe('content');
  });

  test('refuses an unknown value', () => {
    expect(doc.validateFlowPayload(withFooter({ start: 'x', slotWidths: 'wide' }))).toMatch(/slotWidths/);
    expect(doc.validateFlowPayload(withFooter({ start: 'x', slotWidths: 'equal' }))).toBeNull();
    expect(doc.validateFlowPayload(withFooter({ start: 'x', slotWidths: 'content' }))).toBeNull();
  });
});

describe('blocks that print together (keepChain) and choices that are pictures (WHIT-1826)', () => {
  const doc = require('../src/flow/document');
  const { buildFlowHtml: html } = require('../src/flow/html');
  const src = 'data:image/png;base64,iVBORw0KGgo=';
  const question = (item, extra) => ({ content: [{ type: 'question', number: '1', text: 'Which?', choices: { columns: 2, items: [item] }, ...extra }] });
  const body = (p) => stripSections(stripSections(html(doc.normaliseFlowDocument(p)), 'style'), 'script');

  test('keepChain reaches the paginator, and only when asked for', () => {
    expect(body(question({ text: 'a' }, { keepChain: true }))).toContain('data-keep-chain="1"');
    expect(body(question({ text: 'a' }))).not.toContain('data-keep-chain');
    expect(doc.validateFlowPayload(question({ text: 'a' }, { keepChain: 'yes' }))).toMatch(/keepChain/);
  });

  test('a choice without a picture is written as before', () => {
    expect(body(question({ label: 'A', text: 'one' }))).toMatch(
      /<span class="flow-choice" data-flow-item="1"><span class="flow-choice-mark">.*?<\/span><span class="flow-choice-text" dir="auto">.*?<\/span><\/span><\/div>/
    );
  });

  test('a picture prints inside its choice', () => {
    const out = body(question({ label: 'A', text: '', image: { src, heightMm: 30, alt: 'A "shape"' } }));
    expect(out).toContain(`<img src="${src}" alt="A &quot;shape&quot;" style="height:30mm">`);
  });

  test.each([
    [{ src: 'https://example.com/a.png', heightMm: 30 }, /src/],
    [{ src: 'data:text/html;base64,AAAA', heightMm: 30 }, /src/],
    [{ src }, /heightMm/],
    [{ src, heightMm: 300 }, /heightMm/],
    [{ src, heightMm: 30, alt: 5 }, /alt/],
    ['a.png', /src/],
  ])('refuses %j', (image, why) => {
    expect(doc.validateFlowPayload(question({ text: 'a', image }))).toMatch(why);
  });
});

describe('named looks (theme.look, WHIT-1827)', () => {
  const doc = require('../src/flow/document');
  const { buildFlowHtml: html } = require('../src/flow/html');
  const css = require('fs').readFileSync(require('path').join(__dirname, '../src/flow/assets/looks.css'), 'utf8');
  const own = [{ script: 'arabic', src: 'data:font/woff2;base64,d09GMgABAAAA' }, { script: 'latin', narrow: true, src: 'data:font/woff2;base64,d09GMgABAAAA' }];
  const paper = (theme, extra) => ({ theme, content: [{ type: 'heading', level: 1, text: 'Title', unnumbered: true }], ...extra });
  const page = (p) => html(doc.normaliseFlowDocument(p));

  test('a document without a look carries nothing of one', () => {
    const out = page(paper({ accent: '#0c95d4' }));
    expect(out).not.toMatch(/flow-look|Look Heading|flow-title-words/);
  });

  test('a look brings its sheet and its highlight', () => {
    const out = page(paper({ look: 'poster', lookFor: 'paper', highlight: '#ffd400' }));
    expect(out).toContain('<body class="flow-look flow-look-poster flow-for-paper');
    expect(out).toContain('--look-highlight: #ffd400');
  });

  test("without a font of its own a look stays at 600: no heavy face, no false one (SK.6)", () => {
    const out = page(paper({ look: 'poster', lookFor: 'paper' }));
    expect(out).not.toMatch(/<body class="[^"]*flow-own-heading-font/);
    expect(out).not.toContain("font-family: 'Look Heading");
    // Every weight above 600 in the sheet hangs on the class of an own font.
    const heavy = css.split('}').filter((rule) => /font-weight:\s*(?:bold|bolder|[7-9]\d\d)|:\s*[7-9]00\b/.test(rule));
    expect(heavy).toHaveLength(1);
    const selectors = heavy[0].split('*/').pop().split('{')[0].trim();
    expect(selectors.replace(/:is\([^()]*(?:\([^()]*\)[^()]*)*\)/g, ':is()').split(',').every((s) => s.trim().startsWith('.flow-own-heading-font'))).toBe(true);
    // Titles, labels and big numbers; never what a person reads as text.
    expect(selectors).not.toMatch(/flow-paragraph|flow-question-text|flow-question-note|flow-choice-text|flow-letterhead-line|flow-field|:is\(th, td\)(?!:first-child)|li(?!st|::before)/);
    expect(css).toContain('font-synthesis: none');
  });

  test('its own heading font is embedded, Latin first, and asked for by a class', () => {
    const out = page(paper({ look: 'poster', lookFor: 'paper', headingFonts: own }));
    expect(out).toMatch(/<body class="[^"]*flow-own-heading-font/);
    expect(out.indexOf("font-family: 'Look Heading Narrow'")).toBeLessThan(out.indexOf("font-family: 'Look Heading';"));
    // Fonts without a look change nothing.
    expect(page(paper({ headingFonts: own }))).not.toContain('Look Heading');
  });

  test('a long title takes the smaller size', () => {
    const long = { content: [{ type: 'heading', level: 1, unnumbered: true, text: 'Advanced Integrated Circuit Design and Applications' }] };
    expect(page(paper({ look: 'framed' }, long))).toMatch(/<body class="[^"]*flow-long-title/);
    expect(page(paper({ look: 'framed' }))).not.toMatch(/<body class="[^"]*flow-long-title/);
  });

  test.each([
    [{ theme: { look: 'fancy' } }, /theme.look/],
    [{ theme: { look: 'framed', lookFor: 'poster' } }, /theme.lookFor/],
    [{ theme: { look: 'framed', highlight: 'red' } }, /theme.highlight/],
    [{ theme: { look: 'framed', headingFonts: [] } }, /headingFonts/],
    [{ theme: { look: 'framed', headingFonts: [{ script: 'latin', src: 'https://example.com/a.woff2' }] } }, /src/],
    [{ theme: { look: 'framed', headingFonts: [{ script: 'latin', src: 'data:font/woff2;base64,d09GMg);}x{' }] } }, /src/],
    [{ theme: { look: 'framed', headingFonts: [{ script: 'greek', src: 'data:font/woff2;base64,d09GMgAB' }] } }, /script/],
    [{ theme: { look: 'framed', headingFonts: [own[0], own[0]] } }, /two arabic/],
    [{ page: { preset: 'a4', firstTopMm: 2 } }, /firstTopMm/],
    [{ content: [{ type: 'paragraph', text: 'a', lookRole: 'x" onload="' }] }, /lookRole/],
    [{ content: [{ type: 'question', text: 'a', marksLabel: 5 }] }, /marksLabel/],
  ])('refuses %j', (extra, why) => {
    expect(doc.validateFlowPayload({ ...paper(undefined, {}), ...extra })).toMatch(why);
  });
});
