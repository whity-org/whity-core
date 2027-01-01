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

const fs = require('fs');
const path = require('path');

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

/** A box label: a dark band, the code beside the facts, and a line at the foot (contract 9). */
function bandLabels(direction) {
  const t = (arabic, english) => (direction === 'rtl' ? arabic : english);
  return {
    direction,
    layout: 'band',
    sheet: { widthMm: 80, heightMm: 50 },
    grid: { columns: 1, rows: 1, widthMm: 80, heightMm: 50, gapXMm: 0, gapYMm: 0 },
    labels: [[
      { type: 'heading', level: 3, text: t('مخبز المثال', 'Example Bakery') },
      { type: 'heading', level: 3, text: 'EXB-1047' },
      { type: 'facts', items: [{ label: t('الزبون', 'Customer'), value: 'Northwind' }, { label: t('الصنف', 'Item'), value: t('خبز الشعير', 'Sourdough') }] },
      { type: 'qr', value: 'https://example.com/EXB-1047' },
      { type: 'divider' },
      { type: 'paragraph', text: t('التسليم الجمعة', 'Due Friday') },
    ]],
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

/** A shared text and its question that no page holds together (WHIT-1827): the heading goes on with the text. */
function longSharedText() {
  const chain = { keepWithNext: true, keepChain: true };
  const text = 'A bakery sells three kinds of bread. '.repeat(33).trim();
  return {
    title: 'A long shared text',
    direction: 'ltr',
    page: A4,
    content: [
      { type: 'question', number: '1', text: 'Explain.', answer: { kind: 'lines', lines: 14 } },
      { type: 'heading', level: 3, unnumbered: true, text: 'Read this first', ...chain },
      ...Array.from({ length: 5 }, () => ({ type: 'paragraph', text, ...chain })),
      { type: 'question', number: '2', text: 'Which bread sells best?', answer: { kind: 'lines', lines: 3 } },
    ],
  };
}

/** The same pair side by side (contract 10), and as a service from before it is sent them. */
function columnsDocument(direction, { stacked = false } = {}) {
  const t = (arabic, english) => (direction === 'rtl' ? arabic : english);
  const first = [
    { type: 'heading', level: 3, unnumbered: true, inContents: false, text: t('المخبوزات', 'The order') },
    { type: 'table', columns: [t('الصنف', 'Item'), t('الكمية', 'Number')], rows: [[t('خبز الشعير', 'Sourdough'), '12'], [t('كعك', 'Bagel'), '40']] },
    { type: 'figure', src: LOGO, heightMm: 25 },
  ];
  const second = [
    { type: 'heading', level: 3, unnumbered: true, inContents: false, text: t('الخطوات', 'Steps') },
    { type: 'list', tone: 'plain', items: t(['العجن', 'الخَبز', 'التغليف'], ['Mixing', 'Baking', 'Packing']) },
    { type: 'paragraph', text: t('يُسلَّم الطلب صباح الجمعة قبل الساعة 9:00 إلى باب الاستلام الخلفي.', 'The order goes to the back door on Friday morning, before 9:00.') },
  ];
  const head = { type: 'letterhead', start: { name: 'Example Bakery', lines: [t('عمّان', 'Amman')] }, end: { title: t('أمر عمل', 'Job order'), lines: ['EXB-1047'] } };
  const code = { value: 'https://example.com/EXB-1047', caption: t('امسح لمعرفة الحالة', 'Scan for status') };
  return {
    title: 'Job order',
    direction,
    page: A4,
    content: [
      ...(stacked ? [head, { type: 'qr', value: code.value, reference: code.caption }, ...first, ...second]
        : [{ ...head, qr: code }, { type: 'columns', columns: [first, second] }]),
      { type: 'paragraph', text: t('شكرًا لكم.', 'Thank you.') },
    ],
  };
}

const LOGO = `data:image/svg+xml;base64,${Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" width="40" height="40"><circle cx="20" cy="20" r="18" fill="none" stroke="#000" stroke-width="3"/></svg>').toString('base64')}`;

/** An example of a caller's own heading font: heavy Noto Sans files kept for tests, never shipped in the image. */
const OWN_FONTS = ['latin', 'arabic'].flatMap((script) => [false, true].map((narrow) => ({
  script,
  narrow,
  src: `data:font/woff2;base64,${fs.readFileSync(path.join(__dirname, `../test/fonts/noto-sans-${script}-heavy${narrow ? '-narrow' : ''}.woff2`)).toString('base64')}`,
})));

/** The blocks a named look sets (WHIT-1827): a paper with its first page, or a letter. */
function lookPaper(direction, look) {
  const ar = direction === 'rtl';
  const t = (arabic, english) => (ar ? arabic : english);
  const chain = { keepWithNext: true, keepChain: true };
  const marks = look === 'poster' ? { marks: '5', marksLabel: t('الدرجة', 'marks') } : { marks: t('5 درجات', '5 marks') };
  return {
    title: t('اختبار', 'Test'),
    direction,
    lang: t('ar', 'en'),
    page: { preset: 'a4', margin: { topMm: 36, rightMm: 17, bottomMm: 25, leftMm: 17 }, firstTopMm: 15 },
    theme: { look, lookFor: 'paper', highlight: '#ffd400', headingFonts: OWN_FONTS },
    header: { fromPage: 2, slotWidths: 'content', start: { text: t('مؤسسة المثال', 'Example Institute'), subtext: t('مساق المثال', 'Example course') }, end: { badge: { label: t('النموذج', 'Form'), value: t('أ', 'A') } } },
    footer: { start: 'EX-1', center: t('صفحة {{page}} من {{pages}}', 'Page {{page}} of {{pages}}') },
    content: [
      { type: 'letterhead', start: { image: { src: LOGO, heightMm: 20 }, name: t('مؤسسة المثال', 'Example Institute'), lines: [t('قسم المثال', 'Example department')] }, end: { title: t('أ', 'A'), name: t('النموذج', 'Form') } },
      { type: 'heading', level: 1, unnumbered: true, text: t('مساق المثال', 'Example course') },
      { type: 'paragraph', lookRole: 'subtitle', text: t('الاختبار النهائي', 'Final test') },
      { type: 'facts', items: [{ label: t('14 كانون الثاني 2027', '14 January 2027'), value: '9:00' }, { label: t('دقيقة', 'minutes'), value: '120' }, { label: t('أسئلة', 'questions'), value: '2' }] },
      { type: 'fields', title: t('بيانات الطالب', 'Student'), fields: [{ label: t('الاسم', 'Name'), kind: 'line', span: 'full' }, { label: t('الرقم', 'Number'), kind: 'boxes', boxes: 8 }] },
      { type: 'list', tone: 'tint', ordered: true, title: t('قبل أن تبدأ', 'Before you begin'), items: [t('أجب عن جميع الأسئلة.', 'Answer every question.')] },
      { type: 'heading', level: 3, unnumbered: true, text: t('للمصحح فقط', 'For the marker'), ...chain },
      { type: 'table', lookRole: 'marks-table', columns: [t('السؤال', 'Question'), '1', '2'], rows: [[t('من', 'Out of'), '5', '5'], [t('الدرجة', 'Mark'), '', '']] },
      { type: 'pageBreak' },
      { type: 'question', number: '1', text: t('كم 2 + 2؟', 'What is 2 + 2?'), ...marks, choices: { columns: 2, items: [{ label: t('أ', 'A'), text: '3' }, { label: t('ب', 'B'), text: '4' }] } },
      { type: 'question', number: '2', text: t('صف الجدول.', 'Describe the table.'), ...marks, ...chain },
      { type: 'table', lookRole: 'question-part', columns: ['x', '1', '2'], rows: [['y', '3', '4']], ...chain },
      { type: 'question', text: '\u200b', answer: { kind: 'lines', lines: 3 } },
      // A part of a question with words of its own: they stand above its options (WHIT-1827).
      { type: 'question', text: t('(1) الناتج زوجي.', '(1) The result is even.'), choices: { columns: 2, items: [{ text: t('صح', 'True') }, { text: t('خطأ', 'False') }] } },
    ],
  };
}

/** No font of its own, so everything stays at 600. */
function lookLetter(direction, look) {
  const t = (arabic, english) => (direction === 'rtl' ? arabic : english);
  return {
    title: t('خطاب', 'Letter'),
    direction,
    lang: t('ar', 'en'),
    page: { preset: 'a4', margin: { topMm: 36, rightMm: 17, bottomMm: 25, leftMm: 17 }, firstTopMm: 15 },
    theme: { look, lookFor: 'letter', highlight: '#ffd400' },
    footer: { start: 'EX/14', center: t('صفحة {{page}} من {{pages}}', 'Page {{page}} of {{pages}}') },
    content: [
      { type: 'letterhead', start: { name: t('مؤسسة المثال', 'Example Institute'), lines: [t('قسم المثال', 'Example department')] } },
      { type: 'letterhead', lookRole: 'address', start: { name: t('رئيس القسم', 'The Head of Department') }, end: { lines: [t('الرقم: EX/14', 'Ref: EX/14')] } },
      { type: 'heading', level: 1, unnumbered: true, text: t('موعد الاجتماع', 'Meeting date') },
      { type: 'paragraph', text: t('يُعقد الاجتماع يوم الخميس الساعة 9:00.', 'The meeting is on Thursday at 9:00.') },
      { type: 'signByHand', signature: t('التوقيع', 'Signature'), date: t('التاريخ', 'Date'), signers: [{ role: t('المدير', 'Director') }] },
      { type: 'list', tone: 'plain', title: t('نسخة إلى', 'Copies to'), items: [t('التسجيل', 'Registration')] },
    ],
  };
}

const flow = (payload) => ({ route: '/render/flow', payload });

/** The certificate of the cover fixture, with a reference of our own. */
const certificate = (options) => flow(JSON.parse(
  JSON.stringify(cover.build(options)).replace(/[A-Z]+-[A-Z]+ (\d+\/\d+\/\d{4}-\d{4})/g, 'NW-SUN $1')
));

/** The formal certificate (WHIT-2254): a page in one block, here as a cover. */
function formalCertificate(direction, extra = {}) {
  const t = (arabic, english) => (direction === 'rtl' ? arabic : english);
  return {
    title: t('شهادة', 'Certificate'),
    direction,
    lang: t('ar', 'en'),
    page: { widthMm: 210, heightMm: 297, margin: { topMm: 22, rightMm: 20, bottomMm: 22, leftMm: 20 } },
    coverPages: 1,
    coverMargin: { topMm: 15.75, bottomMm: 14.5 },
    content: [
      {
        type: 'certificate',
        ...extra,
        logo: { src: LOGO, alt: '' },
        lines: [t('مؤسسة المثال', 'Example Institute'), t('قسم المثال', 'Example department'), t('لجنة المثال', 'Example Committee')],
        title: t('شهادة موافقة', 'CERTIFICATE OF APPROVAL'),
        rows: [{ label: t('المرجع', 'Reference'), value: 'EX 14/3/2027' }, { label: t('مقدّم الطلب', 'Applicant'), value: t('أحمد خليل', 'Ahmad Khalil') }, { label: t('القسم', 'Department'), value: t('المخبز', 'Bakery'), plain: true }],
        subject: { title: t('العنوان:', 'Title:'), text: t('«الخبز في المساء»', '“Baking in the evening”') },
        outcome: [{ label: t('القرار', 'Decision'), value: t('تمت الموافقة', 'APPROVED') }, { label: t('التاريخ', 'Date'), value: t('3 نوفمبر 2026', '03-Nov-2026') }],
        statement: { title: t('بيان', 'STATEMENT'), paragraphs: [t('اطّلعت اللجنة على الطلب ووافقت عليه.', 'The committee has reviewed the application and approved it.')] },
        conditions: { title: t('الشروط', 'Conditions'), text: t('لا يوجد', 'None') },
        signatures: { title: t('التوقيعات', 'SIGNATURES'), name: t('الاسم:', 'Name:'), signature: t('التوقيع:', 'Signature:'), signers: [{ role: t('عضو', 'Member') }, { role: t('الرئيس', 'Chair'), name: t('أوس حداد', 'Awss Haddad') }] },
      },
      { type: 'pageBreak' },
      { type: 'paragraph', text: t('الطلب.', 'The application.') },
    ],
  };
}

module.exports = {
  PAYLOADS: {
    'machine-read-sheet': flow(machineReadSheet()),
    labels: { route: '/render/labels', payload: labels() },
    'labels-band-en': { route: '/render/labels', payload: bandLabels('ltr') },
    'labels-band-ar': { route: '/render/labels', payload: bandLabels('rtl') },
    'document-en': flow(document('ltr')),
    'document-ar': flow(document('rtl')),
    // `<name>-older` is what an older print service prints for `<name>` (check-across-contracts.js).
    'columns-en': flow(columnsDocument('ltr')),
    'columns-en-older': flow(columnsDocument('ltr', { stacked: true })),
    'columns-ar': flow(columnsDocument('rtl')),
    'columns-ar-older': flow(columnsDocument('rtl', { stacked: true })),
    'form-response': flow(formResponse()),
    'question-paper-en': flow(questionPaper('ltr')),
    'question-paper-ar': flow(questionPaper('rtl')),
    'long-shared-text': flow(longSharedText()),
    'look-framed-paper-en': flow(lookPaper('ltr', 'framed')),
    'look-framed-paper-ar': flow(lookPaper('rtl', 'framed')),
    'look-poster-paper-en': flow(lookPaper('ltr', 'poster')),
    'look-poster-paper-ar': flow(lookPaper('rtl', 'poster')),
    'look-framed-letter-en': flow(lookLetter('ltr', 'framed')),
    'look-poster-letter-ar': flow(lookLetter('rtl', 'poster')),
    'certificate-en': certificate({ direction: 'ltr', variant: 'signed' }),
    'certificate-ar': certificate({ direction: 'rtl', variant: 'fit' }),
    'formal-certificate-en': flow(formalCertificate('ltr')),
    'formal-certificate-ar': flow(formalCertificate('rtl')),
    'formal-certificate-qr-ar': flow(formalCertificate('rtl', { qr: { value: 'https://example.com/verify/abc', caption: 'امسح للتحقق', reference: 'ABC-123' } })),
  },
};
