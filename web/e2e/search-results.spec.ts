import { test, expect, type Page } from '@playwright/test';
import { speak } from './support/phone';
import { picture, PICTURES } from './support/pictures';

/**
 * WHIT-2300: what search found, in the real app: the best first, why it was
 * found, and a press that leaves one kind or one time. The records are made up
 * and answered here, so the pictures are the same each time.
 *   gh workflow run e2e.yml --ref <branch> -f pictures=true
 */

type Hit = { type: string; title: string; subtitle: string; at: string; why?: { reason: string; word: string }[]; words: string[] };
const LABELS: Record<string, { en: string; ar: string }> = {
  invoice: { en: 'Invoices', ar: 'الفواتير' },
  message: { en: 'Customer messages', ar: 'رسائل الزبائن' },
  item: { en: 'Items', ar: 'الأصناف' },
};
const WORDS = {
  en: {
    typed: 'invioce nortwind', best: 'Best match', why: 'Why: close to', only: 'Only: Last month', kind: /^Only: Invoices/, nothing: 'Nothing close enough',
    hits: [
      { type: 'invoice', title: 'INV-2026-0114 · Northwind', subtitle: 'Unpaid · $522.00', at: '2026-12-08 00:00:00', why: [{ reason: 'close', word: 'northwind' }], words: ['northwind'] },
      { type: 'message', title: 'Northwind', subtitle: 'Can you send the invoice for the flour again?', at: '2026-12-12 09:00:00', why: [{ reason: 'close', word: 'northwind' }, { reason: 'inside', word: 'invoice' }], words: ['northwind', 'invoice'] },
      { type: 'invoice', title: 'INV-2026-0121 · Northwind', subtitle: 'Paid · $96.00', at: '2026-11-20 00:00:00', why: [{ reason: 'close', word: 'northwind' }], words: ['northwind'] },
      { type: 'item', title: 'Butter, 5 kg box', subtitle: 'Bought from Northwind', at: '2026-10-02 00:00:00', why: [{ reason: 'close', word: 'northwind' }], words: ['northwind'] },
    ] as Hit[],
  },
  ar: {
    typed: 'فاتوره نورثوند', best: 'الأقرب', why: 'السبب: قريب من', only: 'الشهر الماضي فقط', kind: /^الفواتير .*فقط$/, nothing: 'لا نتيجة قريبة',
    hits: [
      { type: 'invoice', title: 'INV-2026-0114 · نورثويند', subtitle: 'غير مدفوعة · $522.00', at: '2026-12-08 00:00:00', why: [{ reason: 'close', word: 'نورثويند' }], words: ['نورثويند'] },
      { type: 'message', title: 'نورثويند', subtitle: 'أرسل فاتورة JOD 312.000 إلى 079 100 0142 قبل 2027-01-05', at: '2026-12-12 09:00:00', why: [{ reason: 'close', word: 'نورثويند' }, { reason: 'inside', word: 'فاتوره' }], words: ['نورثويند', 'فاتوره'] },
      { type: 'invoice', title: 'INV-2026-0121 · نورثويند', subtitle: 'مدفوعة · $96.00', at: '2026-11-20 00:00:00', why: [{ reason: 'close', word: 'نورثويند' }], words: ['نورثويند'] },
      { type: 'item', title: 'زبدة، صندوق 5 كغ', subtitle: 'من نورثويند', at: '2026-10-02 00:00:00', why: [{ reason: 'close', word: 'نورثويند' }], words: ['نورثويند'] },
    ] as Hit[],
  },
};

async function serve(page: Page, hits: Hit[]) {
  await page.route((url) => url.pathname === '/api/v1/search', (route) => {
    const asked = new URL(route.request().url()).searchParams;
    const left = asked.get('q') === 'zzzz' ? [] : hits.map((hit, i) => ({ ...hit, id: String(i + 1), url: '/dashboard', rank: i + 1, why: hit.why ?? [] }))
      .filter((hit) => !asked.has('types') || hit.type === asked.get('types'))
      .filter((hit) => !asked.has('time') || hit.at.startsWith('2026-11'));
    const types = [...new Set(left.map((hit) => hit.type))];
    return route.fulfill({ json: { data: types.map((type) => ({ type, label: LABELS[type], results: left.filter((hit) => hit.type === type) })), times: left.length > 1 ? ['last_month'] : [] } });
  });
}

const box = (page: Page) => page.getByTestId('command-palette-input');
const results = (page: Page) => page.getByTestId('command-palette');
const records = (page: Page) => results(page).locator('[data-testid^="command-item-record-"]');

async function open(page: Page, phone: boolean) {
  await page.goto('/dashboard');
  if (phone) await page.getByTestId('phone-search').tap();
  else {
    // Search may start to listen a moment after the page is drawn. The keys close it too, so never twice once it is open.
    await expect(async () => {
      if (!(await box(page).isVisible())) await page.keyboard.press('Control+k');
      await expect(box(page)).toBeVisible({ timeout: 1000 });
    }).toPass({ timeout: 12_000 });
  }
  await expect(box(page)).toBeFocused();
}

/** Whether each letter of a text stands to the right of the one before it. */
const inOrder = (page: Page, written: string) =>
  results(page).evaluate((root, text) => {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const places: { letter: string; left: number; top: number }[] = [];
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      for (let i = 0; i < (node.textContent ?? '').length; i++) {
        const range = document.createRange();
        range.setStart(node, i);
        range.setEnd(node, i + 1);
        const at = range.getBoundingClientRect();
        places.push({ letter: node.textContent![i], left: at.left, top: at.top });
      }
    }
    const from = places.map((place) => place.letter).join('').indexOf(text);
    if (from < 0) return null;
    // A line may end within it.
    return places.slice(from + 1, from + text.length).every((place, i) => place.left > places[from + i].left || place.top > places[from + i].top + 4);
  }, written);

const DEVICES = {
  'small-phone': { viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true },
  phone: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true },
  computer: { viewport: { width: 1280, height: 800 } },
} as const;

for (const [device, use] of Object.entries(DEVICES)) {
  test.describe(`What search found, on a ${device} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.afterEach(async ({ page }) => {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await speak(page, 'en');
    });

    for (const language of ['en', 'ar'] as const) {
      test(`the best first, why, and narrowed with a press (${language})`, async ({ page }, testInfo) => {
        const words = WORDS[language];
        const phone = device !== 'computer';
        const shot = (name: string) => picture(page, testInfo, `search-results-${device}-${language}-${name}`);
        await speak(page, language);
        await serve(page, words.hits);
        await open(page, phone);
        // The keyboard takes this much of a phone.
        if (phone) await page.setViewportSize({ width: use.viewport.width, height: use.viewport.height - 300 });
        await box(page).fill(words.typed);
        await expect(records(page)).toHaveCount(4);
        await expect(records(page).first()).toContainText(words.best);
        await expect(records(page).first()).toContainText(words.why);
        await expect(records(page).first()).toBeInViewport({ ratio: 1 });
        await expect(records(page).first().locator('mark')).toHaveCount(1);
        for (const written of language === 'ar' ? ['$522.00', 'JOD 312.000', '079 100 0142', '2027-01-05'] : ['$522.00']) {
          expect(await inOrder(page, written), `${written} reads from left to right`).toBe(true);
        }
        await shot('1-found');

        await results(page).getByRole('button', { name: words.kind }).click();
        await expect(records(page)).toHaveCount(2);
        await expect(box(page), 'the keyboard stays').toBeFocused();
        const month = results(page).getByRole('button', { name: words.only });
        await month.click();
        await expect(records(page)).toHaveCount(1);
        await expect(month).toHaveAttribute('aria-pressed', 'true');
        await expect(results(page).getByTestId(/^command-item-agent-/)).toHaveCount(phone ? 0 : 1);
        await shot('2-narrowed');
        // Once more, and everything is back.
        await month.click();
        await results(page).getByRole('button', { name: words.kind }).click();
        await expect(records(page)).toHaveCount(4);

        await box(page).fill('zzzz');
        await expect(results(page).getByText(words.nothing)).toBeInViewport();
        await expect(results(page).getByTestId('search-narrow')).toHaveCount(0);
        await shot('3-nothing');
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      });
    }

    test('in the dark', async ({ page }, testInfo) => {
      test.skip(!PICTURES, 'Pictures are taken on request.');
      await page.emulateMedia({ colorScheme: 'dark' });
      await serve(page, WORDS.en.hits);
      await open(page, device !== 'computer');
      await box(page).fill(WORDS.en.typed);
      await expect(records(page)).toHaveCount(4);
      await picture(page, testInfo, `search-results-${device}-dark`);
    });
  });
}
