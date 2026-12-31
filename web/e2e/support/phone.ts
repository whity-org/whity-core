import { expect, type Page } from '@playwright/test';

/** What every page keeps on a phone (WHIT-1815): the size the checks use, the person's settings, and what must fit. */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };

export const PHONE = { viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true } as const;

/** Pictures show the smallest phone in use and a common one. */
export const PICTURE_PHONES = [320, 390].map((width) => ({ width, use: { ...PHONE, viewport: { width, height: width === 320 ? 640 : 844 }, deviceScaleFactor: 2 } }));

export type Language = 'en' | 'ar';
export const speak = (page: Page, language: Language) => page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });

/** The largest text, for this page only: the account stays as it is. */
export async function withLargerText(page: Page): Promise<void> {
  await page.route((url) => url.pathname === '/api/v1/me/display-preferences', async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, data: { ...body.data, textSize: 'larger' } } });
  });
}

/** The person also holds these permissions. */
export async function allow(page: Page, permissions: readonly string[]): Promise<void> {
  await page.route((url) => url.pathname === '/api/v1/me/capabilities', async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    const had: string[] = Array.isArray(body?.data?.permissions) ? body.data.permissions : [];
    await route.fulfill({ response, json: { ...body, data: { ...body.data, permissions: [...new Set([...had, ...permissions])] } } });
  });
}

const WHOLE = Symbol('the whole answer');
/** An answer with more than `data`, such as its pages. */
export const whole = (body: Record<string, unknown>) => ({ [WHOLE]: body });

/** Answers GETs under /api/v1 by path, with or without its first slash, with made-up records. */
export async function answer(page: Page, answers: Record<string, unknown>): Promise<void> {
  const byPath = new Map(Object.entries(answers).map(([path, found]) => [path.replace(/^\/?/, '/api/v1/'), found]));
  await page.route(
    (url) => byPath.has(url.pathname),
    (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const found = byPath.get(new URL(route.request().url()).pathname);
      const body = typeof found === 'object' && found !== null && WHOLE in found ? found[WHOLE] : { data: found };
      return route.fulfill({ json: body });
    },
  );
}

/** Nothing scrolls sideways: neither the page nor a part of it. Names what does. */
export async function expectNothingSideways(page: Page): Promise<void> {
  const wide = await page.evaluate(() => {
    const found = document.documentElement.scrollWidth > window.innerWidth ? [`the page: ${document.documentElement.scrollWidth}px`] : [];
    for (const part of document.querySelectorAll<HTMLElement>('main *')) {
      if (part.scrollWidth <= part.clientWidth + 1 || part.clientWidth === 0) continue;
      if (!['auto', 'scroll'].includes(getComputedStyle(part).overflowX)) continue;
      found.push(`${part.tagName.toLowerCase()}.${part.className}: ${part.scrollWidth}px in ${part.clientWidth}px`);
    }
    return found;
  });
  expect(wide).toEqual([]);
}

/** Every amount in the page is whole: inside the screen, and inside its row, from side to side. */
export async function expectAmountsWhole(page: Page): Promise<void> {
  const amounts = await page.evaluate(() =>
    [...document.querySelectorAll<HTMLElement>('main [data-slot="money"]')]
      .map((amount) => ({ text: amount.textContent, box: amount.getBoundingClientRect(), row: amount.closest('tr')?.getBoundingClientRect() }))
      .filter(({ box }) => box.width > 0)
      .map(({ text, box, row }) => ({ text, whole: box.left >= Math.max(0, row?.left ?? 0) - 1 && box.right <= Math.min(window.innerWidth, row?.right ?? window.innerWidth) + 1 })),
  );
  expect(amounts.length).toBeGreaterThan(0);
  expect(amounts.filter(({ whole }) => !whole)).toEqual([]);
}

/** Every row and every cell is inside the screen, and every amount in it whole. */
export async function expectRowsFit(page: Page): Promise<void> {
  const out = await page.evaluate(() => {
    const found: string[] = [];
    const outside = (part: Element, left: number, right: number) => {
      const box = part.getBoundingClientRect();
      return box.width > 0 && (box.left < left - 1 || box.right > right + 1);
    };
    for (const row of document.querySelectorAll('main tr')) {
      const box = row.getBoundingClientRect();
      if (outside(row, 0, window.innerWidth)) found.push(`row: ${row.textContent}`);
      for (const cell of row.querySelectorAll('td')) if (box.width > 0 && outside(cell, box.left, box.right)) found.push(`cell: ${cell.textContent}`);
      for (const amount of row.querySelectorAll('[data-slot="money"], input')) if (box.width > 0 && outside(amount, box.left, box.right)) found.push(`amount: ${amount.textContent}`);
    }
    return found;
  });
  expect(out).toEqual([]);
}

/** The same page on the smallest phone in use: nothing sideways, everything whole. */
export async function expectFitsTheSmallest(page: Page): Promise<void> {
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNothingSideways(page);
  await expectRowsFit(page);
}

/** Scrolled to the end, `last` stands above the bar at the bottom. */
export async function expectAboveTheBar(page: Page, last: ReturnType<Page['locator']>): Promise<void> {
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await last.scrollIntoViewIfNeeded();
  const [end, bar] = await Promise.all([last.boundingBox(), page.locator('[data-slot="phone-tab-bar"]').boundingBox()]);
  expect(end).not.toBeNull();
  expect(bar).not.toBeNull();
  expect(end!.y + end!.height).toBeLessThanOrEqual(bar!.y + 1);
}

/** For a picture: the page's words and records have arrived, so nothing changes any more. */
export async function still(page: Page): Promise<void> {
  let before = '';
  await expect.poll(async () => {
    const now = await page.locator('main').first().innerText();
    const same = now === before;
    before = now;
    return same;
  }, { intervals: [600] }).toBe(true);
}

/**
 * The words and buttons that stand outside the screen, or outside a part that cuts them off.
 * A part that scrolls cuts them off too: a page or a chat that scrolls up and down says it
 * scrolls sideways as well. Only tables and strips of tabs are meant to.
 */
export const cutOff = (page: Page) =>
  page.evaluate(() => {
    const found: string[] = [];
    const walker = document.createTreeWalker(document.querySelector('main')!, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const holder = node.parentElement!;
      if (!node.textContent?.trim() || !holder.checkVisibility({ visibilityProperty: true }) || holder.closest('.sr-only, [aria-hidden="true"], script, style')) continue;
      let left = 0;
      let right = window.innerWidth;
      let skip = false;
      for (let part: Element | null = holder; part; part = part.parentElement) {
        const style = getComputedStyle(part);
        const sideways = ['auto', 'scroll'].includes(style.overflowX) && (part.matches('[role="tablist"]') || part.querySelector(':scope > table, :scope > [role="tablist"]') !== null);
        if (style.textOverflow === 'ellipsis' || sideways) skip = true;
        if (style.overflowX !== 'visible') {
          const box = part.getBoundingClientRect();
          left = Math.max(left, box.left);
          right = Math.min(right, box.right);
        }
      }
      if (skip) continue;
      const words = document.createRange();
      words.selectNodeContents(node);
      if ([...words.getClientRects()].some((box) => box.width > 1 && (box.left < left - 1 || box.right > right + 1))) found.push(node.textContent.trim().slice(0, 60));
    }
    return found;
  });
