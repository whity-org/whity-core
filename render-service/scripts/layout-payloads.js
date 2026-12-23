'use strict';

/**
 * The payloads whose printed layout the render contract promises (WHIT-1720):
 * one of each thing apps print. scripts/check-render-layout.js prints them on a
 * real renderer and compares positions and page counts with
 * test/layout-expectations.json.
 *
 * Changing a payload here changes what is checked, not what is promised: the
 * expectations are then recorded again with --record. Keep each small; the
 * large documents have their own checks.
 */

const cover = require('./generate-flow-cover-fixture');

const A4 = { preset: 'a4', margin: { topMm: 25, rightMm: 20, bottomMm: 25, leftMm: 20 } };

/**
 * A sheet people mark by hand and a machine reads: four corner marks and rows
 * of bubbles, drawn by a plugin as one picture. It is read back by POSITION, so a fraction of a
 * millimetre is a wrong answer.
 */
function machineReadSheet() {
  const marks = [[0, 0], [182, 0], [0, 262], [182, 262]]
    .map(([x, y]) => `<rect x="${x}" y="${y}" width="8" height="8"/>`);
  const bubbles = [];
  for (let row = 0; row < 10; row += 1) {
    for (let choice = 0; choice < 4; choice += 1) {
      bubbles.push(`<circle cx="${30 + choice * 9}" cy="${50 + row * 9}" r="2.5" fill="none" stroke="#000" stroke-width="0.3"/>`);
    }
  }
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="190mm" height="270mm" viewBox="0 0 190 270">${marks.join('')}${bubbles.join('')}</svg>`;
  return {
    title: 'Answer sheet',
    direction: 'ltr',
    page: { preset: 'a4', margin: { topMm: 10, rightMm: 10, bottomMm: 10, leftMm: 10 } },
    content: [{ type: 'figure', src: `data:image/svg+xml;base64,${Buffer.from(svg).toString('base64')}`, heightMm: 270 }],
  };
}

function labels() {
  const products = ['Sourdough', 'Rye', 'Baguette', 'خبز الشعير', 'Focaccia', 'Bagel', 'كعك', 'Brioche'];
  return {
    direction: 'ltr',
    sheet: { preset: 'a4' },
    grid: { columns: 2, rows: 3, widthMm: 90, heightMm: 60, gapXMm: 5, gapYMm: 5 },
    labels: products.map((name, i) => [
      { type: 'heading', level: 3, text: name },
      { type: 'paragraph', text: 'Example Bakery' },
      { type: 'barcode', symbology: 'code128', value: `EXB-${1000 + i}`, showText: true },
    ]),
  };
}

const WORDS = {
  ltr: {
    title: 'Delivery agreement', section: 'Terms', sub: 'Payment', item: 'Item', amount: 'Amount', page: 'Page {{page}} of {{pages}}',
    para: 'Northwind delivers the goods listed below to Sunrise every week, and Sunrise pays for them within thirty days of the invoice.',
    goods: ['Flour', 'Sugar', 'Yeast'], points: ['Goods are checked on arrival.', 'A missing item is reported the same day.'], caption: 'Weekly delivery',
  },
  rtl: {
    title: 'اتفاقية توريد', section: 'الشروط', sub: 'الدفع', item: 'الصنف', amount: 'المبلغ', page: 'صفحة {{page}} من {{pages}}',
    para: 'تورّد شركة Northwind البضائع المذكورة أدناه إلى شركة Sunrise كل أسبوع، وتدفع شركة Sunrise ثمنها خلال 30 يومًا من تاريخ الفاتورة.',
    goods: ['طحين', 'سكر', 'خميرة'], points: ['تُفحص البضائع عند وصولها.', 'يُبلَّغ عن أي صنف ناقص في اليوم نفسه.'], caption: 'التوريد الأسبوعي',
  },
};

function document(direction) {
  const w = WORDS[direction];
  const paragraphs = (n) => Array.from({ length: n }, () => ({ type: 'paragraph', text: w.para }));
  return {
    title: w.title,
    direction,
    lang: direction === 'rtl' ? 'ar' : 'en',
    page: A4,
    header: { start: w.title, end: '{{section}}' },
    footer: { center: w.page },
    frontMatter: [{ kind: 'contents' }],
    content: [
      { type: 'heading', level: 1, text: w.section },
      ...paragraphs(6),
      { type: 'table', caption: w.caption, columns: [w.item, w.amount], rows: w.goods.map((name, i) => [name, `$${(i + 1) * 12}.00`]) },
      { type: 'heading', level: 2, text: w.sub },
      { type: 'list', ordered: true, items: w.points },
      ...paragraphs(10),
      { type: 'math', tex: 'T = \\sum_{i=1}^{n} p_i q_i' },
      { type: 'qr', value: 'https://app.example/verify/7f82e40c5f9a', reference: '7F82-E40C-5F9A' },
    ],
  };
}

/** A response as core prints it, and the same as an organisation's paper form. */
function formResponse() {
  return {
    title: 'Supplier registration',
    direction: 'ltr',
    page: { preset: 'a4', margin: { topMm: 22, rightMm: 16, bottomMm: 22, leftMm: 16 } },
    theme: { accent: '#1f3a93' },
    footer: { start: 'Supplier registration', end: '{{page}}/{{pages}}' },
    content: [
      { type: 'letterhead', layout: 'centred', start: { name: 'Sunrise', lines: ['Purchasing'] } },
      { type: 'heading', level: 1, unnumbered: true, inContents: false, text: 'Supplier registration' },
      { type: 'facts', items: [{ label: 'Reference', value: 'SUP-0042' }, { label: 'Sent', value: '18 Nov 2026' }, { label: 'By', value: 'Northwind' }] },
      { type: 'fields', title: 'Office use', fields: [{ label: 'Checked by', kind: 'line', span: 'full' }, { label: 'Supplier number', kind: 'boxes', boxes: 8 }] },
      { type: 'question', number: '1', text: 'What do you supply?', choices: { columns: 2, items: ['Flour', 'Sugar', 'Yeast', 'Salt'].map((text, i) => ({ label: 'ABCD'[i], text })) } },
      { type: 'question', number: '2', text: 'Describe your delivery area.', answer: { kind: 'lines', lines: 3 } },
      { type: 'paperRow', keepWithNext: true, cells: [{ kind: 'head', number: '3', text: 'Trading name', guidance: 'As registered' }] },
      { type: 'paperRow', cells: [{ kind: 'answer', paragraphs: ['Northwind Traders, wholesale flour and baking goods for shops and restaurants. '.repeat(6).trim()] }] },
      { type: 'paperTable', columns: [{ text: 'Document' }, { text: 'Attached' }], rows: [[{ kind: 'text', paragraphs: ['Trade licence'] }, { kind: 'box', chosen: true }], [{ kind: 'text', paragraphs: ['Tax certificate'] }, { kind: 'box', chosen: false }]] },
    ],
  };
}

/**
 * A paper whose question is several blocks (WHIT-1826): the text it is about,
 * its words, a table and its choices go to page 2 together, with choices that
 * are pictures side by side.
 */
function questionPaper(direction) {
  const picture = (shape) => ({
    src: `data:image/svg+xml;base64,${Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 60 30" width="60" height="30">${shape}</svg>`).toString('base64')}`,
    heightMm: 25,
    alt: 'A shape',
  });
  const chain = { keepWithNext: true, keepChain: true };
  return {
    title: 'Question paper',
    direction,
    page: A4,
    content: [
      { type: 'question', number: '1', text: 'Explain.', answer: { kind: 'lines', lines: 20 } },
      { type: 'heading', level: 3, unnumbered: true, text: 'Read this first', ...chain },
      { type: 'paragraph', text: 'A bakery sells three kinds of bread.', ...chain },
      { type: 'question', number: '2', text: 'Which shape has the largest area?', marks: '5', ...chain },
      { type: 'table', columns: ['Shape', 'Sides'], rows: [['Square', '4'], ['Triangle', '3']], ...chain },
      {
        type: 'question',
        text: '\u200b',
        choices: {
          columns: 2,
          items: ['<rect x="15" y="2" width="26" height="26"/>', '<path d="M30 2 45 28H15Z"/>', '<rect x="2" y="8" width="56" height="14"/>', '<rect x="25" y="10" width="10" height="10"/>']
            .map((shape, i) => ({ label: 'ABCD'[i], text: i === 2 ? 'Long' : '', image: picture(shape) })),
        },
      },
    ],
  };
}

const flow = (payload) => ({ route: '/render/flow', payload });

/** The certificate of the cover fixture, with a reference of our own. */
const certificate = (options) => flow(JSON.parse(
  JSON.stringify(cover.build(options)).replace(/[A-Z]+-[A-Z]+ (\d+\/\d+\/\d{4}-\d{4})/g, 'NW-SUN $1')
));

module.exports = {
  PAYLOADS: {
    'machine-read-sheet': flow(machineReadSheet()),
    labels: { route: '/render/labels', payload: labels() },
    'document-en': flow(document('ltr')),
    'document-ar': flow(document('rtl')),
    'form-response': flow(formResponse()),
    'question-paper-en': flow(questionPaper('ltr')),
    'question-paper-ar': flow(questionPaper('rtl')),
    'certificate-en': certificate({ direction: 'ltr', variant: 'signed' }),
    'certificate-ar': certificate({ direction: 'rtl', variant: 'fit' }),
  },
};
