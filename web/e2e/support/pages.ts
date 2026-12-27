import { type Locator, type Page, expect } from '@playwright/test';
import { type Credentials, SIDEBAR_SECTIONS } from './constants';

/**
 * Page object for the login screen and the auth lifecycle.
 */
export class LoginPage {
  readonly page: Page;
  readonly emailInput: Locator;
  readonly passwordInput: Locator;
  readonly signInButton: Locator;

  constructor(page: Page) {
    this.page = page;
    this.emailInput = page.locator('#email');
    this.passwordInput = page.locator('#password');
    this.signInButton = page.getByRole('button', { name: 'Sign in' });
  }

  async goto(): Promise<void> {
    // The login form is disabled while the auth context resolves its initial
    // /api/me check (`isLoading`), and the inputs flap between disabled/enabled
    // across those renders. A disabled click is a silent no-op (no /api/login
    // ever fires), so we must interact only AFTER that check settles. Race the
    // navigation against the /api/me response to get a deterministic settle
    // point, then assert the form is interactable.
    const mePromise = this.page
      .waitForResponse((res) => res.url().includes('/api/v1/me'), { timeout: 15_000 })
      .catch(() => null);
    await this.page.goto('/login');
    await expect(this.emailInput).toBeVisible();
    await mePromise;
    await expect(this.signInButton).toBeEnabled();
    await expect(this.emailInput).toBeEditable();
  }

  /** Fill and submit the login form without asserting the outcome. */
  async submit(creds: Credentials): Promise<void> {
    // Re-assert enabled immediately before each interaction: the auth context
    // can briefly toggle isLoading, disabling the inputs mid-flow.
    await expect(this.emailInput).toBeEditable();
    await this.emailInput.fill(creds.email);
    await this.passwordInput.fill(creds.password);
    await expect(this.signInButton).toBeEnabled();
    await this.signInButton.click();
  }

  /**
   * Log in and assert we land on the dashboard.
   *
   * The login page submits, awaits the auth state refresh, then client-side
   * navigates to /dashboard. We wait on the /api/login response first so the
   * subsequent navigation wait is not racing the network round-trip, then give
   * the SPA navigation a generous window (the redirect is driven by React
   * state, not a server redirect).
   */
  async loginExpectingSuccess(creds: Credentials): Promise<void> {
    await this.goto();
    const loginResponse = this.page.waitForResponse(
      (res) => res.url().includes('/api/v1/login') && res.request().method() === 'POST'
    );
    await this.submit(creds);
    const res = await loginResponse;
    expect(res.status(), 'login should succeed (200)').toBe(200);
    await this.page.waitForURL('**/dashboard', { timeout: 45_000 });
    await expect(
      this.page.getByRole('heading', { name: /^Good (morning|afternoon|evening)/ })
    ).toBeVisible();
  }

  // --- 2FA login challenge ---------------------------------------------------

  /** The 2FA challenge heading text that appears once /api/login returns 202. */
  get twoFactorHeading(): Locator {
    return this.page.getByRole('heading', { name: 'One more code' });
  }

  /** The authenticator-code input shown after a 202 challenge. */
  get twoFactorCodeInput(): Locator {
    return this.page.getByRole('group', { name: /Code from the app on your phone/ }).locator('input').first();
  }

  /** The recovery-code input shown after switching to backup-code mode. */
  get recoveryCodeInput(): Locator {
    return this.page.locator('#recoveryCode');
  }

  /**
   * Submit credentials and assert the app enters the 2FA challenge (202),
   * without completing it. Use when the account under test has 2FA enabled.
   */
  async submitExpecting2fa(creds: Credentials): Promise<void> {
    const loginResponse = this.page.waitForResponse(
      (res) => res.url().includes('/api/v1/login') && res.request().method() === 'POST'
    );
    await this.submit(creds);
    const res = await loginResponse;
    expect(res.status(), 'login with 2FA should return 202 (challenge)').toBe(202);
    await expect(this.twoFactorHeading).toBeVisible();
  }

  /** Enter a 6-digit authenticator code and go on. */
  async submitTwoFactorCode(code: string): Promise<void> {
    await this.twoFactorCodeInput.click();
    // Six boxes: typing moves on to the next one.
    await this.page.keyboard.type(code);
    await this.page.getByRole('button', { name: 'Continue', exact: true }).click();
  }

  /** Switch the challenge form to recovery-code mode. */
  async useRecoveryCode(): Promise<void> {
    await this.page
      .getByRole('button', { name: 'I don’t have my phone' })
      .click();
  }

  /** Enter a full XXXX-XXXX-XXXX recovery code and click Verify Recovery Code. */
  async submitRecoveryCode(code: string): Promise<void> {
    await this.recoveryCodeInput.fill(code);
    await this.page
      .getByRole('button', { name: 'Verify Recovery Code' })
      .click();
  }
}

/**
 * Page object for the authenticated app shell (sidebar + common chrome).
 */
export class AppShell {
  readonly page: Page;
  readonly sidebar: Locator;
  /** The person's row at the foot of the sidebar; it opens the account menu. */
  readonly accountMenuButton: Locator;
  /** The name under the avatar, shown only while the sidebar is expanded. */
  readonly accountName: Locator;

  constructor(page: Page) {
    this.page = page;
    this.sidebar = page.getByRole('complementary');
    this.accountMenuButton = this.sidebar.getByTestId('account-menu');
    this.accountName = this.sidebar.getByTestId('account-name');
  }

  navLink(label: string): Locator {
    // Resolve nav items within the sidebar's <nav> landmark only. Two
    // disambiguations matter: (1) the footer "Account settings" link ALSO
    // points at /settings, so a sidebar-wide href match is ambiguous — scoping
    // to the navigation region excludes it; (2) within the nav, a section's
    // href is unique (/settings vs /admin/settings), so "Settings" and
    // "Website Settings" (both end in "Settings") never collide under strict mode.
    //
    // BOTH branches are CSS/text locators, deliberately not getByRole. Since
    // the sidebar groups collapsed (#1007), a link in a group the user has not
    // opened carries `hidden` — correct for a disclosure, but it also leaves
    // the accessibility tree, so a role query reports count 0 for it. Several
    // specs assert count 0 as PROOF that RBAC filtered a link out for a role
    // (matrix-*.spec.ts, auth-transitions.spec.ts); a role query would satisfy
    // them whether or not that filtering still works. A CSS/text locator counts
    // the hidden link, so absence keeps meaning what those specs read it to
    // mean. VISIBILITY is a separate question and still needs the group open —
    // call revealNavLink() before asserting it.
    // Settings is pinned at the foot, outside the scrolling list (PwShortSidebar),
    // so the pinned area counts as part of the nav here.
    const nav = this.sidebar.locator('[data-slot="app-sidebar-nav"], [data-slot="app-sidebar-pinned"]');
    const section = SIDEBAR_SECTIONS.find((s) => s.label === label);
    if (section) {
      return nav.locator(`a[href="${section.href}"]`);
    }
    return nav.locator('a').filter({ hasText: new RegExp(`\\b${escapeRegExp(label)}$`) });
  }

  /**
   * Open the group that holds a link, so it can be seen or clicked.
   *
   * The sidebar keeps ONLY the current group open (design 2.9, section 21):
   * opening one folds the others, so "open every group" no longer exists. A link
   * elsewhere is present and hidden until its own group is opened, which is what
   * this does. Idempotent: a group already open is left alone.
   */
  async revealNavLink(label: string): Promise<void> {
    // Wait for the nav to RENDER before looking for the link. `/api/navigation`
    // is fetched client-side, so on a freshly loaded page the sidebar chrome
    // exists and holds no items yet; acting then is a silent no-op.
    const link = this.navLink(label);
    await link.waitFor({ state: 'attached' });

    // The group body carries the id its toggle's `aria-controls` names.
    const bodyId = await link.evaluate((el) => {
      let node: Element | null = el.parentElement;
      while (node !== null) {
        if (node.id !== '' && document.querySelector(`[aria-controls="${node.id}"]`)) {
          return node.id;
        }
        node = node.parentElement;
      }
      return null;
    });
    if (bodyId === null) return; // ungrouped link: always visible

    const toggle = this.sidebar.locator(`[aria-controls="${bodyId}"]`);
    if ((await toggle.getAttribute('aria-expanded')) === 'false') {
      await toggle.click();
    }
    await link.waitFor({ state: 'visible' });
  }

  /** The nav's filter box (#1007), present only when the sidebar is expanded. */
  get navSearch(): Locator {
    return this.sidebar.locator('[data-slot="app-sidebar-search"]');
  }

  /** The disclosure button for one nav group, by its server-side group id. */
  navGroupToggle(groupId: string): Locator {
    return this.sidebar.locator(
      `[data-slot="app-sidebar-group-toggle"][data-group-id="${groupId}"]`
    );
  }

  /**
   * The personal account page's link: the user row in the sidebar footer
   * (WHIT-806 took it out of the nav; owner decision D1 keeps the account in
   * the user menu).
   */
  get accountLink(): Locator {
    return this.page.getByRole('menuitem', { name: 'My settings' });
  }

  /** "Sign out", inside the account menu (open it first). */
  get logoutButton(): Locator {
    return this.page.getByRole('menuitem', { name: 'Sign out' });
  }

  /** Opens the account menu from the person's row, if it isn't open already. */
  async openAccountMenu(): Promise<void> {
    if ((await this.accountMenuButton.getAttribute('aria-expanded')) !== 'true') {
      await this.accountMenuButton.click();
    }
    await expect(this.page.getByRole('menu')).toBeVisible();
  }

  async openAccountSettings(): Promise<void> {
    await this.openAccountMenu();
    await this.accountLink.click();
  }

  /** Chooses an interface language in the account menu, by its own name ("English", "العربية"). */
  async chooseLanguage(name: string): Promise<void> {
    await this.openAccountMenu();
    // Language is a row that opens the languages beside it (PwShortSidebar).
    await this.page.getByTestId('language-switcher').click();
    await this.page.getByRole('menuitemradio', { name }).click();
  }

  /** The desktop collapse/expand toggle in the sidebar header (title attr). */
  get collapseToggle(): Locator {
    return this.sidebar.getByRole('button', {
      name: /Collapse sidebar|Expand sidebar/,
    });
  }

  /** The "Whity" brand (not a heading: each page's title is its one h1), hidden when the sidebar is collapsed. */
  get brandHeading(): Locator {
    return this.sidebar.locator('[data-slot="sidebar-brand"]').getByRole('img', { name: 'Whity' });
  }

  async expectLoggedInAs(email: string): Promise<void> {
    await this.openAccountMenu();
    await expect(this.page.getByRole('menu').getByText(email, { exact: true })).toBeVisible();
    await this.page.keyboard.press('Escape');
    await expect(this.page.getByRole('menu')).toBeHidden();
  }

  async clickNav(label: string): Promise<void> {
    // Wait for the nav to exist before expanding. `/api/navigation` is fetched
    // client-side, so on a fresh page there is a window where no group toggle
    // has rendered yet: revealNavLink() would find nothing to click, and
    // the click below would then wait for a link that is present but sits in a
    // closed group — never becoming visible, so it times out rather than
    // resolving. Waiting for the link to attach first closes that window.
    await this.navLink(label).waitFor({ state: 'attached' });
    // The target link may sit in a group this page did not open.
    await this.revealNavLink(label);
    await this.navLink(label).click();
  }

  async logout(): Promise<void> {
    // The sidebar's logout handler fires POST /api/auth/logout and pushes to
    // /login WITHOUT awaiting the request, so the URL changes while the
    // httpOnly cookie may still be valid. Wait for the logout RESPONSE (which
    // carries the cookie-clearing headers), not just the URL — otherwise an
    // immediate follow-up (e.g. re-login in a role-switch flow) races the
    // in-flight logout and /login bounces straight back to /dashboard.
    const logoutResponse = this.page.waitForResponse(
      (res) =>
        res.url().includes('/api/v1/auth/logout') &&
        res.request().method() === 'POST'
    );
    await this.openAccountMenu();
    await this.logoutButton.click();
    await this.page.waitForURL('**/login');
    await logoutResponse;
  }
}

/**
 * Page object for the Settings page Security section, which hosts the
 * TwoFactorSettings component (status panel + enable wizard + regenerate /
 * disable controls). The wizard and the destructive confirms are driven via
 * window.confirm (a native dialog), so callers must pre-accept it on the page.
 */
export class SettingsPage {
  readonly page: Page;

  constructor(page: Page) {
    this.page = page;
  }

  async goto(): Promise<void> {
    // Two-step sign-in is My settings › Password and two-step (WHIT-1081).
    await this.page.goto('/settings/security');
    await expect(this.page.getByRole('heading', { name: 'Password and two-step', level: 1 })).toBeVisible();
  }

  /** The 2FA status chip — "Enabled" (green) or "Not Enabled". */
  statusChip(state: 'Enabled' | 'Not Enabled'): Locator {
    return this.page.getByText(state, { exact: true });
  }

  get enableButton(): Locator {
    return this.page.getByRole('button', { name: 'Enable 2FA' });
  }

  get disableButton(): Locator {
    return this.page.getByRole('button', { name: /Disable 2FA/ });
  }

  get regenerateButton(): Locator {
    return this.page.getByRole('button', { name: /Regenerate Backup Codes/ });
  }

  /** The 2FA setup wizard dialog (Enable Two-Factor Authentication). */
  get wizard(): Locator {
    return this.page.getByRole('dialog');
  }

  /**
   * The base32 secret rendered in the wizard's "enter this code manually"
   * <code> element. Returned trimmed so it can be fed to computeTotp().
   */
  async readWizardSecret(): Promise<string> {
    const code = this.wizard.locator('code').first();
    await expect(code).toBeVisible();
    // The secret arrives with the async POST /api/auth/2fa/setup response, so
    // the styled (padded -> non-empty bounding box -> "visible") <code> block
    // can render before its text exists. Wait for actual base32 content with a
    // retrying assertion instead of racing a one-shot innerText read.
    await expect(code).toHaveText(/[A-Z2-7]{10,}=*/);
    // The dev server runs React StrictMode, which double-mounts the wizard's
    // setup effect: TWO POST /api/auth/2fa/setup calls race and the LAST
    // response wins the secret the wizard later submits to confirm. Reading
    // the first-rendered value can capture the LOSER — a TOTP computed from
    // it can never verify (live-reproduced: the displayed secret swapped
    // shortly after first paint). Only trust the secret once it has been
    // stable across a settle window.
    let secret = (await code.innerText()).trim();
    await expect(async () => {
      await this.page.waitForTimeout(750);
      const again = (await code.innerText()).trim();
      const stable = again === secret;
      secret = again;
      expect(stable, 'wizard secret should stop changing').toBe(true);
    }).toPass({ timeout: 15_000 });
    return secret;
  }
}

/**
 * A toast is a transient banner rendered bottom-right; success toasts are
 * green, error toasts are red. They auto-dismiss after ~3s, so assert with
 * web-first expectations immediately after the triggering action.
 */
export function toastWithText(page: Page, text: string | RegExp): Locator {
  return page.getByText(text);
}

/**
 * Choose an option in a design-system select (a Radix combobox, not a native
 * `<select>`): open it, then click the option by its visible label.
 */
export async function chooseOption(page: Page, trigger: Locator, label: string | RegExp): Promise<void> {
  await trigger.click();
  await page.getByRole('option', { name: label, exact: typeof label === 'string' }).click();
}

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
