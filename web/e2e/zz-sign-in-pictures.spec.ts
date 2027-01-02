import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { systemStatePath } from './support/storage';

/** WHIT-2344: temporary, for the pictures only. Invented services. */
const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const ORBIT = { provider_key: 'whity_id', display_name: 'Orbit', display_names: { en: 'Orbit', ar: 'مدار' }, icon_url: null, creates_workspace: true };
const GOOGLE = { provider_key: 'google', display_name: 'Google', display_names: {}, icon_url: null, creates_workspace: true };
const NOTE = { en: 'Used Orbit before? Use it again.', ar: 'استخدمت مدار من قبل؟ استخدمه مرة أخرى.' };
const LINK = { url: '/f/help', text: { en: 'Get help', ar: 'اطلب المساعدة' } };
const SIZES = { computer: { width: 1280, height: 800 }, phone: { width: 390, height: 844 } } as const;

async function serve(page: Page, change: Record<string, unknown>) {
  await page.route(/\/api\/v1\/auth\/sso\/providers/, (route) =>
    route.fulfill({
      json: {
        data: [ORBIT, GOOGLE], password_sign_in: false, sign_in_note: null, sign_in_link: null, email_code: false, bot_check: null,
        sign_up: { workspace: false, join_slug: null, domains: [], email_code: false }, ...change,
      },
    })
  );
}

test.describe('Sign-in services, pictures @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ storageState: { cookies: [], origins: [] }, deviceScaleFactor: 2 });

  const shots: [string, 'computer' | 'phone', 'en' | 'ar', 'light' | 'dark', Record<string, unknown>, string][] = [];
  for (const device of ['computer', 'phone'] as const)
    for (const code of ['en', 'ar'] as const) {
      shots.push([`two-${device}-${code}`, device, code, 'light', {}, '']);
      shots.push([`line-${device}-${code}`, device, code, 'light', { sign_in_note: NOTE, sign_in_link: LINK }, '']);
    }
  for (const code of ['en', 'ar'] as const) {
    shots.push([`error-phone-${code}`, 'phone', code, 'light', { sign_in_note: NOTE }, '?sso_error=denied']);
    shots.push([`password-phone-${code}`, 'phone', code, 'light', { password_sign_in: true, sign_in_note: NOTE, sign_in_link: LINK }, '']);
    shots.push([`one-phone-${code}`, 'phone', code, 'light', { data: [ORBIT] }, '']);
  }
  shots.push(['password-error-computer-en', 'computer', 'en', 'light', { password_sign_in: true }, '?sso_error=expired']);
  shots.push(['no-workspace-note-phone-en', 'phone', 'en', 'light', { data: [ORBIT, GOOGLE].map((p) => ({ ...p, creates_workspace: false })) }, '']);
  shots.push(['dark-computer-en', 'computer', 'en', 'dark', { sign_in_note: NOTE, sign_in_link: LINK }, '?sso_error=denied']);
  shots.push(['dark-phone-ar', 'phone', 'ar', 'dark', { sign_in_note: NOTE, sign_in_link: LINK }, '']);

  for (const [name, device, code, theme, change, query] of shots) {
    test(name, async ({ page }, testInfo) => {
      await page.emulateMedia({ colorScheme: theme });
      await page.setViewportSize(SIZES[device]);
      await page.addInitScript((language) => window.localStorage.setItem('i18n_language', language), code);
      await serve(page, change);
      await page.goto(`/login${query}`);
      await expect(page.locator('html')).toHaveAttribute('dir', code === 'ar' ? 'rtl' : 'ltr');
      await expect(page.getByTestId('sso-start-whity_id')).toContainText(code === 'ar' ? 'المتابعة عبر مدار' : 'Continue with Orbit');
      if (query) await expect(page.getByTestId('login-sso-problem')).toBeVisible();
      await page.waitForTimeout(800);
      await picture(page, testInfo, name);
    });
  }
});

test.describe('Linking two services, pictures @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ deviceScaleFactor: 2 });
  for (const device of ['computer', 'phone'] as const) {
    for (const linked of [false, true]) {
      test(`link-${device}-${linked ? 'one-linked' : 'none'}`, async ({ page }, testInfo) => {
        await page.setViewportSize(SIZES[device]);
        await serve(page, {});
        await page.route(/\/api\/v1\/me\/identities$/, (route) =>
          route.fulfill({ json: { data: linked ? [{ id: 1, provider_key: 'google', email: 'sara@example.test', created_at: '2027-01-02T09:00:00Z', from_workspace: false, stopped: false }] : [] } })
        );
        await page.goto(`/settings/security${linked ? '?identity_link=linked&provider=google' : ''}`);
        const button = page.getByRole('link', { name: 'Link Orbit' });
        await expect(button).toBeVisible();
        await button.evaluate((element) => element.scrollIntoView({ block: 'center' }));
        await page.waitForTimeout(600);
        await picture(page, testInfo, `link-${device}-${linked ? 'one-linked' : 'none'}`);
      });
    }
  }
});

test.describe('Sign-in services settings, pictures @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ storageState: systemStatePath, deviceScaleFactor: 2 });
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const [device, code] of [['computer', 'en'], ['phone', 'en'], ['computer', 'ar'], ['phone', 'ar']] as const) {
    test(`settings-${device}-${code}`, async ({ page }, testInfo) => {
      await page.setViewportSize({ ...SIZES[device], height: device === 'computer' ? 1000 : 844 });
      await page.request.patch('/api/v1/settings/language', { data: { language_code: code }, headers: HEADERS });
      await page.route(/\/api\/v1\/identity-providers$/, (route) =>
        route.fulfill({
          json: {
            data: [GOOGLE, ORBIT].map((p, i) => ({
              ...p, id: i + 1, client_id: 'example', has_secret: true, issuer: 'https://orbit.example.test',
              discovery_url: null, scopes: 'openid', domain: null, enabled: true,
            })),
          },
        })
      );
      await page.goto('/admin/settings/sso');
      const card = page.getByTestId('sign-in-services-card');
      await expect(card).toContainText(code === 'ar' ? 'في صفحة تسجيل الدخول' : 'On the sign-in page');
      await card.getByRole('button', { name: code === 'ar' ? 'نقل لأعلى: مدار' : 'Move up: Orbit' }).click();
      await page.locator('[id="auth.sign_in_note_en"]').fill(NOTE.en);
      await page.locator('[id="auth.sign_in_note_ar"]').fill(NOTE.ar);
      await card.evaluate((element) => element.scrollIntoView({ block: 'start' }));
      await page.waitForTimeout(500);
      await picture(page, testInfo, `settings-${device}-${code}-1`);
      await page.locator('[id="auth.sign_in_link_ar"]').evaluate((element) => element.scrollIntoView({ block: 'center' }));
      await page.waitForTimeout(300);
      await picture(page, testInfo, `settings-${device}-${code}-2`);
    });
  }
});
