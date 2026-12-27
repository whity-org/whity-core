import type { APIRequestContext } from '@playwright/test';
import { createAuthedApi, ensureUser } from './support/api';
import { test, expect } from './support/fixtures';
import { PHONE, expectNothingSideways } from './support/phone';
import { PICTURES, picture } from './support/pictures';
import { computeTotp } from './support/totp';

/**
 * WHIT-1923 against the real server: somebody whose workspace asks for two-step
 * sign-in sets it up on an Arabic phone before their first sign-in, and gets in.
 */
const SUFFIX = Date.now().toString(36);
const OMAR = { email: `omar-${SUFFIX}@example.com`, password: `Sunrise-${SUFFIX}-walk-8` };
const POLICIES = '/api/v1/2fa-policies';

test.describe('two-step sign-in, set up before the first sign-in', () => {
  let api: APIRequestContext;
  let policy = 0;

  test.beforeAll(async ({ baseURL }) => {
    api = await createAuthedApi(baseURL!);
    const omar = await ensureUser(api, { ...OMAR, role: 'user' });
    const made = await api.post(POLICIES, { data: { scope_type: 'user', scope_id: omar, grace_period_days: 0 } });
    expect(made.ok(), await made.text()).toBe(true);
    policy = ((await made.json()) as { data: { id: number } }).data.id;
  });

  test.afterAll(async () => {
    await api.delete(`${POLICIES}/${policy}`);
    await api.dispose();
  });

  test('on an Arabic phone: the long key, the code app, the number keys, and in @pictures', async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const context = await browser.newContext({ baseURL: baseURL!, storageState: { cookies: [], origins: [] }, locale: 'ar-JO', ...PHONE });
    // The sign-in page speaks the language this browser last used, not the phone's.
    await context.addInitScript(() => localStorage.setItem('i18n_language', 'ar'));
    const page = await context.newPage();
    await page.goto('/login');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');

    const signIn = async () => {
      await page.locator('#password').fill(OMAR.password);
      await page.locator('form button[type="submit"]').first().click();
    };
    await page.locator('input[type="email"]').first().fill(OMAR.email);
    await signIn();

    const dialog = page.getByRole('dialog');
    const app = dialog.getByRole('link', { name: 'افتح تطبيق الرموز' });
    await expect(app).toHaveAttribute('href', /^otpauth:\/\//);
    const secret = (await dialog.locator('code').textContent())!.trim();
    expect(secret.length, 'the real, long key').toBeGreaterThan(60);
    await expectNothingSideways(page);
    const box = (await dialog.boundingBox())!;
    // A sheet across the whole phone, not a window pushed to one side.
    expect(Math.round(box.x)).toBe(0);
    expect(Math.round(box.width)).toBe(375);
    expect(box.y).toBeGreaterThanOrEqual(0);
    if (PICTURES) await picture(page, testInfo, 'two-step-setup-ar-phone');

    // A stray tap keeps the setup, and its key.
    await page.touchscreen.tap(4, 4);
    await expect(dialog.locator('code')).toHaveText(secret);

    // Until the app was opened from here, going on says that it was added (WHIT-2089).
    await dialog.getByRole('button', { name: 'أضفته، تابع' }).click();
    const code = dialog.locator('#two-step-setup-code');
    await expect(code).toHaveAttribute('inputmode', 'numeric');
    await expect(code).toBeFocused();
    await code.fill('000000');
    await code.press('Enter');
    await expect(dialog.getByRole('alert')).toContainText('الرمز غير مطابق');
    if (PICTURES) await picture(page, testInfo, 'two-step-wrong-code-ar-phone');
    await code.fill(await computeTotp(secret));
    await code.press('Enter');

    await expect(page.getByTestId('login-just-enrolled')).toBeVisible();
    await expect(page.locator('input[type="email"]').first()).toHaveValue(OMAR.email);
    await expect(page.locator('#password')).toHaveValue('');
    if (PICTURES) await picture(page, testInfo, 'two-step-then-sign-in-ar-phone');
    await signIn();
    await expect(page.getByText('الرمز من التطبيق على هاتفك').first()).toBeVisible();
    await context.close();
  });
});
