import { test, expect, type Page } from '@playwright/test';

/**
 * Easy mode's cards in one group are the same size (register EZ.16): the same
 * width and height and lined up, on a phone and a computer, in English and
 * Arabic, also when one text is much longer. The tallest card sets the height
 * and no text is cut. jest can't see layout, so this measures it.
 *
 * The person's choice and language are answered here rather than saved, so the
 * shared test account stays as other specs expect it.
 */
const LONG = 'A much longer line of text than any card has today, so that it needs several lines on a phone and on a computer too';

/** Easy mode in this language, for this page only. */
async function inEasyMode(page: Page, language: 'en' | 'ar', more: Record<string, unknown> = {}) {
  await page.route('**/api/v1/me/display-preferences', async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, data: { ...body.data, appMode: 'easy', ...more } } });
  });
  await page.route('**/api/v1/settings/language', async (route) => {
    const response = await route.fetch();
    await route.fulfill({ response, json: { ...(await response.json()), language_code: language } });
  });
}

async function openEasyHome(page: Page, language: 'en' | 'ar') {
  await inEasyMode(page, language);
  await page.goto('/dashboard');
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  await expect(page.locator('[data-easy-page] ul[data-easy-group] a').first()).toBeVisible();
  await page.waitForLoadState('networkidle');
}

/** The cards' boxes, and whether any of them hides part of its text. */
async function measure(page: Page) {
  return page.locator('[data-easy-page] ul[data-easy-group]').evaluate((group) =>
    [...group.querySelectorAll('a')].map((card) => {
      const box = card.getBoundingClientRect();
      const cut = [card, ...card.querySelectorAll('span')].some(
        (part) => !part.hasAttribute('aria-hidden') && (part.scrollHeight > part.clientHeight + 1 || part.scrollWidth > part.clientWidth + 1) && getComputedStyle(part).display !== 'inline',
      );
      return { x: Math.round(box.x), y: Math.round(box.y), width: Math.round(box.width), height: Math.round(box.height), cut };
    }),
  );
}

function expectSameSize(cards: Awaited<ReturnType<typeof measure>>, columns: number) {
  expect(cards.length).toBeGreaterThan(1);
  for (const card of cards) {
    // A pixel for rounding.
    expect(Math.abs(card.width - cards[0].width)).toBeLessThanOrEqual(1);
    expect(Math.abs(card.height - cards[0].height)).toBeLessThanOrEqual(1);
    expect(card.cut).toBe(false);
  }
  expect(new Set(cards.map((card) => card.x)).size).toBe(Math.min(columns, cards.length));
  for (let i = 0; i + columns <= cards.length; i += columns) {
    expect(new Set(cards.slice(i, i + columns).map((card) => card.y)).size).toBe(1);
  }
}

for (const language of ['en', 'ar'] as const) {
  for (const { name, width, height, columns } of [
    { name: 'phone', width: 390, height: 844, columns: 1 },
    { name: 'computer', width: 1280, height: 800, columns: 2 },
  ]) {
    test(`easy Home's cards are the same size, ${language}, ${name}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await openEasyHome(page, language);
      const before = await measure(page);
      expectSameSize(before, columns);

      await page.locator('[data-easy-page] ul[data-easy-group] a').first().evaluate((card, text) => {
        const line = card.querySelector('span.grid > span:last-child');
        if (line) line.textContent = text;
      }, LONG);
      const after = await measure(page);
      expectSameSize(after, columns);
      expect(after[0].height).toBeGreaterThan(before[0].height);
    });

    test(`the question's two choices are the same size, ${language}, ${name}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await inEasyMode(page, language, { appMode: null, askAppMode: true, appModeAsked: true });
      await page.route('**/api/v1/me/after-sign-in', (route) => route.fulfill({ json: { data: { turn: true } } }));
      await page.goto('/dashboard');
      const choices = page.locator('[data-easy-question] [data-easy-group] > label');
      await expect(choices).toHaveCount(2);
      await expect(page.locator('[data-easy-question] input:checked[value]:is([value="easy"], [value="full"])')).toHaveCount(0);
      const sizes = () => choices.evaluateAll((all) => all.map((one) => one.getBoundingClientRect()).map(({ width: w, height: h }) => ({ w, h })));
      for (const long of [false, true]) {
        if (long) await choices.first().locator('> span:last-child').evaluate((line, text) => void (line.textContent = text), LONG);
        const [one, two] = await sizes();
        expect(Math.abs(one.w - two.w)).toBeLessThanOrEqual(1);
        expect(Math.abs(one.h - two.h)).toBeLessThanOrEqual(1);
      }
    });

    // Filled and outlined buttons are drawn differently, and a link isn't a button: all three are on this page.
    test(`a booking's buttons are the same size, ${language}, ${name}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await inEasyMode(page, language);
      await page.route('**/api/v1/calendar/bookings?*', async (route) => {
        const start = Date.parse(new URL(route.request().url()).searchParams.get('from') ?? '');
        const booking = {
          id: 1, service_id: 1, profile_id: 1, status: 'confirmed', source: 'staff', service_name: { en: 'Cake tasting' },
          customer: { name: 'Ibrahim Mansour', email: 'ibrahim@example.com', phone: '+962 7 9000 0000' },
          starts_at: new Date(start).toISOString(), ends_at: new Date(start + 1_800_000).toISOString(),
        };
        await route.fulfill({ json: { data: [booking] } });
      });
      await page.goto('/calendar?booking=1');
      const buttons = page.locator('[data-easy-page] [data-easy-group] > *');
      await expect(buttons).toHaveCount(5);
      const boxes = await buttons.evaluateAll((all) => all.map((one) => one.getBoundingClientRect()).map(({ x, width: w, height: h }) => ({ x, w, h })));
      for (const box of boxes) {
        expect(Math.abs(box.x - boxes[0].x)).toBeLessThanOrEqual(1);
        expect(Math.abs(box.w - boxes[0].w)).toBeLessThanOrEqual(1);
        expect(Math.abs(box.h - boxes[0].h)).toBeLessThanOrEqual(1);
      }
    });
  }
}
