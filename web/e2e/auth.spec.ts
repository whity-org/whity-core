import { test, expect } from './support/fixtures';
import { LoginPage, AppShell } from './support/pages';
import { ADMIN } from './support/constants';

test.describe('Authentication flow', () => {
  test('valid login lands on the dashboard', async ({ page }) => {
    const login = new LoginPage(page);
    await login.goto();
    await login.submit(ADMIN);

    await page.waitForURL('**/dashboard');
    await expect(page.getByRole('heading', { name: /^Good (morning|afternoon|evening)/ })).toBeVisible();
    // The signed-in person is the sidebar foot's account menu; the home no longer repeats it.
    await new AppShell(page).expectLoggedInAs(ADMIN.email);
  });

  test('invalid password keeps the user on /login and shows an error (WC-98)', async ({
    page,
  }) => {
    const login = new LoginPage(page);
    await login.goto();
    await login.submit({ email: ADMIN.email, password: 'definitely-wrong-password' });

    // WHIT-1686: no technical toast with the HTTP status any more.
    await expect(page.getByText(/Login failed/)).toHaveCount(0);

    // The app must NOT navigate away from /login on bad credentials.
    await expect(page).toHaveURL(/\/login$/);
    // The dashboard heading must never appear.
    await expect(page.getByRole('heading', { name: /^Good (morning|afternoon|evening)/ })).toHaveCount(0);

    // WC-98: the login page surfaces a persistent destructive inline alert on
    // bad credentials, in the same words for every address (WHIT-1686).
    await expect(
      page.getByText('That email and password don’t match an account here.', { exact: true })
    ).toBeVisible();
    await expect(login.emailInput).toBeVisible();
  });

  test('empty fields trigger inline client-side validation (no request fired)', async ({
    page,
  }) => {
    const login = new LoginPage(page);
    await login.goto();
    // Submitting with both fields blank short-circuits client-side: the form
    // shows "Email is required" / "Password is required" and never POSTs.
    await login.signInButton.click();
    await expect(page.getByText('Email is required')).toBeVisible();
    await expect(page.getByText('Password is required')).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);
  });

  test('logout returns to /login', async ({ page }) => {
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(ADMIN);

    await new AppShell(page).logout();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible();
  });

  // WHIT-2342: a link opened signed out, on a computer and on a phone.
  for (const viewport of [{ width: 1280, height: 800 }, { width: 390, height: 844 }]) {
    test(`a page opened while signed out asks for the sign-in and then opens (${viewport.width}px)`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.goto('/admin/roles?q=member');
      await expect(page).toHaveURL(/\/login\?next=%2Fadmin%2Froles%3Fq%3Dmember$/);
      await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible();

      await new LoginPage(page).submit(ADMIN);
      await page.waitForURL(/\/admin\/roles\?q=member/);
    });
  }

  test('session survives a full page reload', async ({ page }) => {
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(ADMIN);
    await expect(page).toHaveURL(/\/dashboard$/);

    await page.reload();

    // After reload, the app re-hydrates the session from the httpOnly cookie
    // (via /api/me) and should stay on the dashboard, not bounce to /login.
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.getByRole('heading', { name: /^Good (morning|afternoon|evening)/ })).toBeVisible();
    await new AppShell(page).expectLoggedInAs(ADMIN.email);
  });
});
