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

async function openEasyHome(page: Page, language: 'en' | 'ar') {
  await page.route('**/api/v1/me/display-preferences', async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, data: { ...body.data, appMode: 'easy' } } });
  });
  await page.route('**/api/v1/settings/language', async (route) => {
    const response = await route.fetch();
    await route.fulfill({ response, json: { ...(await response.json()), language_code: language } });
  });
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
  }
}
