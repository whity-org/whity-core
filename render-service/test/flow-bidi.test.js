'use strict';

/**
 * Bidi isolation (#1072).
 *
 * The failure this guards is specific and it is quiet. A contents entry in an
 * Arabic document ends in a page number — a run of Latin digits at the end of
 * a right-to-left line. Everything between that number and the previous Latin
 * run in the same line (spaces, dots, dashes, an em dash) is bidi-NEUTRAL, and
 * the Unicode algorithm resolves a neutral run sitting between two
 * left-to-right runs as itself left-to-right. Label identifier, neutrals and
 * page number therefore merge into one left-to-right run and print in reverse
 * of the order they were written: "Table 34 ... 78" becomes "78 ... 34". On
 * every line. Looking typeset.
 *
 * These tests are about the ISOLATION MARKUP. That the isolation actually
 * lands the page number at the correct edge of a real laid-out line is a
 * question about a browser, and is checked in the render-tier CI job against
 * the geometry of a real render.
 */

const { isolateForeignRuns, useSignedNumbers, escapeHtml } = require('../src/flow/bidi');

describe('escapeHtml', () => {
  test('escapes every character that can change markup', () => {
    expect(escapeHtml('<a href="x">&\'</a>')).toBe('&lt;a href=&quot;x&quot;&gt;&amp;&#39;&lt;/a&gt;');
  });

  test('treats null and undefined as empty', () => {
    expect(escapeHtml(null)).toBe('');
    expect(escapeHtml(undefined)).toBe('');
  });
});

describe('isolateForeignRuns in an RTL document', () => {
  test('isolates a bare number', () => {
    expect(isolateForeignRuns('78', 'rtl')).toBe('<bdi>78</bdi>');
  });

  test('isolates each Latin run in a mixed line and leaves the Arabic alone', () => {
    const html = isolateForeignRuns('جدول 34 — TBL-034 وصف', 'rtl');
    expect(html).toBe('جدول <bdi>34</bdi> — <bdi>TBL-034</bdi> وصف');
  });

  // WHIT-843: an amount is one value. Split at its comma, "1,000.000" prints
  // as "000.000,1" in an Arabic sentence.
  test('keeps a thousands separator inside the isolate', () => {
    expect(isolateForeignRuns('راتبًا مقداره JOD 1,000.000 شهريًا', 'rtl')).toContain('<bdi>JOD 1,000.000</bdi>');
  });

  // Design 3.5.1 (CU.2): a symbol and a minus belong to the amount they lead.
  test('keeps a currency symbol and a minus inside the isolate', () => {
    expect(isolateForeignRuns('$203.00', 'rtl')).toBe('<bdi>$203.00</bdi>');
    expect(isolateForeignRuns('المبلغ −$35.00 مستحق', 'rtl')).toContain('<bdi>−$35.00</bdi>');
    expect(isolateForeignRuns('€312.00 مستحقة على INV-1042', 'rtl')).toBe('<bdi>€312.00</bdi> مستحقة على <bdi>INV-1042</bdi>');
  });

  test('keeps a range together across its en dash', () => {
    expect(isolateForeignRuns('الفترة 1–31 Oct 2026 هنا', 'rtl')).toContain('<bdi>1–31 Oct 2026</bdi>');
  });

  test('leaves a comma that ends a clause outside the isolate', () => {
    expect(isolateForeignRuns('الفاتورة INV-1042, ثم', 'rtl')).toBe('الفاتورة <bdi>INV-1042</bdi>, ثم');
  });

  test('leaves a closing bracket it never opened outside the isolate', () => {
    expect(isolateForeignRuns('حوالة (CliQ) بنكية', 'rtl')).toBe('حوالة (<bdi>CliQ</bdi>) بنكية');
  });

  test('keeps a bracket pair the run opened itself', () => {
    expect(isolateForeignRuns('الصنف Tray (large) هنا', 'rtl')).toContain('<bdi>Tray (large)</bdi>');
  });

  // #1915: a Latin run followed by a bracketed Arabic note swallowed the
  // opening bracket ("10:05 (") and printed it inside the isolate.
  test('leaves an opening bracket it never closed outside the isolate', () => {
    expect(isolateForeignRuns('الاجتماع 10:05 (بتوقيت عمّان)', 'rtl')).toBe(
      'الاجتماع <bdi>10:05</bdi> (بتوقيت عمّان)'
    );
    expect(isolateForeignRuns('CS 101 (مختبر)', 'rtl')).toBe('<bdi>CS 101</bdi> (مختبر)');
    expect(isolateForeignRuns('Ali (علي)', 'rtl')).toBe('<bdi>Ali</bdi> (علي)');
  });

  test('keeps a balanced bracket pair and drops a trailing comma (#1915)', () => {
    expect(isolateForeignRuns('المعيار ISO 9001 (2015) هنا', 'rtl')).toBe('المعيار <bdi>ISO 9001 (2015)</bdi> هنا');
    expect(isolateForeignRuns('العيّنات A-7, B-9, ثم', 'rtl')).toBe('العيّنات <bdi>A-7, B-9</bdi>, ثم');
  });

  // An identifier is one run, punctuation included: isolating "A" and "7"
  // separately would let the hyphen between them reorder.
  test('keeps identifier punctuation inside the isolate', () => {
    expect(isolateForeignRuns('المعرّف REF-A17/2 هنا', 'rtl')).toContain('<bdi>REF-A17/2</bdi>');
  });

  // An email address is one run (WHIT-1624). Split at the "@", the two halves
  // swap places in a right-to-left line: "example.edu@irb".
  test('keeps an email address whole', () => {
    expect(isolateForeignRuns('البريد: irb@example.edu · هاتف', 'rtl')).toContain('<bdi>irb@example.edu</bdi>');
  });

  test('keeps a web address with a query string whole', () => {
    expect(isolateForeignRuns('الرابط https://example.edu/f?id=7&lang=ar هنا', 'rtl')).toContain(
      '<bdi>https://example.edu/f?id=7&amp;lang=ar</bdi>'
    );
  });

  test('an email that ends an Arabic sentence leaves the full stop outside', () => {
    expect(isolateForeignRuns('راسلنا على irb@example.edu.', 'rtl')).toBe('راسلنا على <bdi>irb@example.edu</bdi>.');
  });

  // A multi-word Latin phrase must be ONE isolate. Isolating its words
  // separately is correct bidi and wrong typography: each word keeps its own
  // order while the words themselves run right-to-left.
  test('isolates a multi-word Latin phrase as a single run', () => {
    expect(isolateForeignRuns('نص Sample Label A-7 نهاية', 'rtl')).toBe(
      'نص <bdi>Sample Label A-7</bdi> نهاية'
    );
  });

  test('leaves trailing whitespace outside the isolate', () => {
    // Otherwise the gap between the isolated run and the next word collapses
    // into the isolate and the spacing reads wrong in RTL.
    expect(isolateForeignRuns('أ B ج', 'rtl')).toBe('أ <bdi>B</bdi> ج');
  });

  // The multi-word rule started life as `TOKEN(?: +TOKEN)*` — a quantifier
  // inside a quantifier, which backtracks polynomially on a long run of
  // spaces. A caption is caller-supplied text, so that made this function the
  // cheapest way to slow a render down. One character class matches the same
  // runs in linear time; this is the input that told the difference.
  test('a long run of spaces is handled in linear time and still correct', () => {
    const text = 'نص A' + ' '.repeat(50000) + 'ب';
    const started = Date.now();
    const html = isolateForeignRuns(text, 'rtl');
    expect(Date.now() - started).toBeLessThan(1000);
    expect(html).toBe('نص <bdi>A</bdi>' + ' '.repeat(50000) + 'ب');
  });

  test('escapes inside the isolate', () => {
    expect(isolateForeignRuns('نص <b>x</b>', 'rtl')).toBe('نص &lt;<bdi>b</bdi>&gt;<bdi>x</bdi>&lt;/<bdi>b</bdi>&gt;');
  });

  test('an all-Arabic string is untouched', () => {
    expect(isolateForeignRuns('نص عربي فقط', 'rtl')).toBe('نص عربي فقط');
  });
});

describe('isolateForeignRuns in an LTR document', () => {
  test('isolates the Arabic run instead', () => {
    expect(isolateForeignRuns('Table 12 - نص عربي here', 'ltr')).toBe('Table 12 - <bdi>نص عربي</bdi> here');
  });

  test('an all-Latin string is untouched', () => {
    expect(isolateForeignRuns('Table 12 of 78', 'ltr')).toBe('Table 12 of 78');
  });

  test('a page number in an LTR document needs no isolate', () => {
    expect(isolateForeignRuns('78', 'ltr')).toBe('78');
  });

  // #1915, the mirror image: the Arabic run pattern allows brackets too, so an
  // Arabic run followed by a bracketed Latin note must give its "(" back.
  test('leaves an opening bracket it never closed outside the isolate', () => {
    expect(isolateForeignRuns('Meeting الاجتماع (10:05) today', 'ltr')).toBe(
      'Meeting <bdi>الاجتماع</bdi> (10:05) today'
    );
    expect(isolateForeignRuns('Lab مختبر (CS 101)', 'ltr')).toBe('Lab <bdi>مختبر</bdi> (CS 101)');
    expect(isolateForeignRuns('علي (Ali)', 'ltr')).toBe('<bdi>علي</bdi> (Ali)');
  });

  test('keeps a balanced bracket pair and drops a trailing comma (#1915)', () => {
    expect(isolateForeignRuns('Standard المعيار (الإصدار) here', 'ltr')).toBe(
      'Standard <bdi>المعيار (الإصدار)</bdi> here'
    );
    expect(isolateForeignRuns('Samples أ-٧, ب-٩, then', 'ltr')).toBe('Samples <bdi>أ-٧, ب-٩</bdi>, then');
  });
});

describe('the full stop that ends an Arabic sentence (WHIT-1481)', () => {
  test('stays with the sentence, not with the number before it', () => {
    expect(isolateForeignRuns('حتى 12 كانون الأول 2026.', 'rtl')).toBe('حتى <bdi>12</bdi> كانون الأول <bdi>2026</bdi>.');
    expect(isolateForeignRuns('في متجر Google Play.', 'rtl')).toBe('في متجر <bdi>Google Play</bdi>.');
  });

  test('a name keeps its own, alone or before more words', () => {
    expect(isolateForeignRuns('Example Co.', 'rtl')).toBe('<bdi>Example Co.</bdi>');
    expect(isolateForeignRuns('شركة Example Co. للتجارة', 'rtl')).toBe('شركة <bdi>Example Co.</bdi> للتجارة');
  });
});

describe('the same rule is available to the browser', () => {
  // src/flow/html.js ships this module's SOURCE into the page so the
  // paginator's generated front matter and running heads isolate identically.
  // Two copies of the rule would be two chances to isolate a page number in
  // one place and not the other.
  test('the module exposes itself on window when there is one', () => {
    const source = require('node:fs').readFileSync(require.resolve('../src/flow/bidi.js'), 'utf8');
    expect(source).toMatch(/window\.__flowBidi/);
    const sandbox = { window: {} };
    // eslint-disable-next-line no-new-func
    new Function('window', source)(sandbox.window);
    expect(typeof sandbox.window.__flowBidi.isolateForeignRuns).toBe('function');
    expect(sandbox.window.__flowBidi.isolateForeignRuns('نص A-7', 'rtl')).toBe('نص <bdi>A-7</bdi>');
  });
});

describe('a colon inside an Arabic sentence (WHIT-1827)', () => {
  test('stays with the sentence, not with the number before it', () => {
    expect(isolateForeignRuns('السؤال رقم 1: ما الوحدة؟', 'rtl')).toBe('السؤال رقم <bdi>1</bdi>: ما الوحدة؟');
  });

  test('so does the full stop of a number that opens an Arabic line', () => {
    expect(isolateForeignRuns('1. الجدول النهائي', 'rtl')).toBe('<bdi>1</bdi>. الجدول النهائي');
    expect(isolateForeignRuns('1. Rooms', 'rtl')).toBe('<bdi>1. Rooms</bdi>');
  });

  test('a time and a label of its own keep theirs', () => {
    expect(isolateForeignRuns('الساعة 10:30 صباحًا', 'rtl')).toContain('<bdi>10:30</bdi>');
    expect(isolateForeignRuns('Note: نص', 'rtl')).toContain('<bdi>Note:</bdi>');
  });
});

// WHIT-2198: what leads a number, or sits inside a name, stays with it.
describe('isolateForeignRuns with signed numbers', () => {
  beforeAll(() => useSignedNumbers(true));
  afterAll(() => useSignedNumbers(false));

  test.each([
    ['هاتف +962 6 000 0000 هنا', 'هاتف <bdi>+962 6 000 0000</bdi> هنا'],
    ['هاتف (06) 555 0000 هنا', 'هاتف <bdi>(06) 555 0000</bdi> هنا'],
    ['الفرق -5 دنانير', 'الفرق <bdi>-5</bdi> دنانير'],
    ['الفرق (-5) دنانير', 'الفرق (<bdi>-5</bdi>) دنانير'],
    ['رقم #12 هنا', 'رقم <bdi>#12</bdi> هنا'],
    ["السيد O'Brien هنا", 'السيد <bdi>O&#39;Brien</bdi> هنا'],
    ['مطعم Café Rio هنا', 'مطعم <bdi>Café Rio</bdi> هنا'],
    ['مقاس 5 × 10 سم', 'مقاس <bdi>5 × 10</bdi> سم'],
    ['حرارة 25° هنا', 'حرارة <bdi>25°</bdi> هنا'],
    ['مقاومة 5 Ω هنا', 'مقاومة <bdi>5 Ω</bdi> هنا'],
  ])('keeps %s together', (text, html) => {
    expect(isolateForeignRuns(text, 'rtl')).toBe(html);
  });

  test.each([
    ['البند-5 هنا', 'البند-<bdi>5</bdi> هنا'],
    ["قال 'Rio' ثم", 'قال &#39;<bdi>Rio</bdi>&#39; ثم'],
    ['العدد 5 × عدد الأيام', 'العدد <bdi>5</bdi> × عدد الأيام'],
    ['حوالة (CliQ) بنكية', 'حوالة (<bdi>CliQ</bdi>) بنكية'],
  ])('leaves what belongs to the Arabic of %s outside', (text, html) => {
    expect(isolateForeignRuns(text, 'rtl')).toBe(html);
  });

  test('a document that does not ask prints as before', () => {
    useSignedNumbers(false);
    expect(isolateForeignRuns('الفرق -5 دنانير', 'rtl')).toBe('الفرق -<bdi>5</bdi> دنانير');
    useSignedNumbers(true);
  });
});
