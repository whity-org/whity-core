import { test, expect } from '@playwright/test';
import { picture, PICTURES } from './support/pictures';

/**
 * WHIT-2301: a person picks a pattern, uses a photo and removes it, on a phone.
 * The photo goes through the real browser, proxy and server.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const WORDS = {
  en: { first: 'Your first pattern', shuffle: 'Shuffle', save: 'Save picture', use: 'Use a photo', place: 'Use this photo', turn: 'Turn', remove: 'Remove photo' },
  ar: { first: 'نقشك الأول', shuffle: 'نقوش أخرى', save: 'احفظ الصورة', use: 'استخدم صورة لك', place: 'استخدم هذه الصورة', turn: 'تدوير', remove: 'أزل الصورة' },
};

test.describe('My own picture @pictures', () => {
  test.afterEach(async ({ page }) => {
    await page.request.put('/api/v1/me/picture', { data: { seed: null }, headers: HEADERS });
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of PICTURES ? (['en', 'ar'] as const) : (['en'] as const)) {
    test(`a pattern, a photo, and back (${language})`, async ({ page }, testInfo) => {
      const words = WORDS[language];
      const chosen = async () => ((await (await page.request.get('/api/v1/me/picture')).json()) as { data: { seed: string | null; photo: string | null } }).data;
      const button = (name: string) => page.getByRole('button', { name, exact: true });
      const show = async (name: string) => {
        if (PICTURES) await picture(page, testInfo, `own-picture-${language}-${name}`);
      };
      await page.setViewportSize({ width: 390, height: 844 });
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      await page.request.put('/api/v1/me/picture', { data: { seed: null }, headers: HEADERS });
      await page.goto('/settings/profile');

      await expect(button(words.first)).toHaveAttribute('aria-pressed', 'true');
      await show('1-patterns');
      await button(words.shuffle).click();
      await button(words.save).click();
      await expect.poll(async () => (await chosen()).seed).toMatch(/^own-/);

      const photo = await page.screenshot({ type: 'jpeg' });
      await page.locator('input[type="file"][accept="image/*"]').setInputFiles({ name: 'me.jpg', mimeType: 'image/jpeg', buffer: photo });
      await expect(button(words.place)).toBeVisible();
      await button(words.turn).click();
      await show('2-place');
      await button(words.place).click();
      await expect(button(words.remove)).toBeVisible();
      const mine = page.locator('[data-slot="avatar"] img').first();
      await expect.poll(() => mine.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(400);
      await show('3-photo');

      await button(words.remove).click();
      await expect(button(words.use)).toBeVisible();
      expect(await chosen()).toEqual({ seed: expect.stringMatching(/^own-/), photo: null });
    });
  }
});
