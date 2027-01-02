import { test, expect } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';

/** WHIT-2347: temporary, for the pictures only. Invented names. */
const SIZES = { computer: { width: 1280, height: 900 }, phone: { width: 390, height: 844 } } as const;
const SLUG = 'ab12'.repeat(16);
const ORBIT = { provider_key: 'whity_id', display_name: 'Orbit', display_names: { en: 'Orbit', ar: 'مدار' }, icon_url: null };
const FORM = {
  slug: SLUG, name: 'Course request', description: null, fields: [], sections: [], accepts_submissions: true, opens_at: null,
  closes_at: null, sign_in_required: true, form_id: 5, allowed_domains: [], join_slug: null, email_code: true, bot_check: null,
  workspace_name: 'Learnco',
};

test.describe('Waiting for an emailed code, pictures @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ storageState: { cookies: [], origins: [] }, deviceScaleFactor: 2 });

  for (const where of ['sign-in', 'form'] as const)
    for (const device of ['computer', 'phone'] as const)
      for (const code of ['en', 'ar'] as const)
        test(`${where}-${device}-${code}`, async ({ page }, testInfo) => {
          await page.setViewportSize(SIZES[device]);
          await page.addInitScript((language) => window.localStorage.setItem('i18n_language', language), code);
          await page.route(/\/api\/v1\/auth\/sso\/providers/, (route) =>
            route.fulfill({
              json: {
                data: [ORBIT], password_sign_in: true, email_code: true, bot_check: null,
                sign_up: { workspace: false, join_slug: null, domains: [], email_code: false },
              },
            })
          );
          await page.route(new RegExp(`/api/v1/public/forms/${SLUG}`), (route) => route.fulfill({ json: { data: FORM } }));
          await page.route(/\/api\/v1\/auth\/email-code$/, (route) =>
            route.fulfill({ status: 202, json: { data: { challenge: 'c1', expires_in: 600, message: '', outside_domains: false, watch: false } } })
          );
          await page.goto(where === 'form' ? `/f/${SLUG}` : '/login');
          await expect(page.locator('html')).toHaveAttribute('dir', code === 'ar' ? 'rtl' : 'ltr');
          await page.locator('#email-code-email').fill('sara@example.com');
          await page.getByTestId('email-code-request').locator('button[type=submit]').click();
          const line = page.getByTestId('email-code-other-way');
          await expect(line).toContainText(code === 'ar' ? 'سجّل الدخول بالطريقة نفسها' : 'Sign in the way you did before');
          await line.evaluate((element) => element.scrollIntoView({ block: 'center' }));
          await page.waitForTimeout(800);
          await picture(page, testInfo, `${where}-${device}-${code}`);
        });
});
