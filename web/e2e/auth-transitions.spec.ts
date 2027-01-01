import type { Page } from '@playwright/test';
import { test, expect } from './support/fixtures';
import { LoginPage, AppShell } from './support/pages';
import { ADMIN, REGULAR_USER } from './support/constants';

/**
 * Auth/session TRANSITION coverage (WC-173). Runs in the `authflow` project
 * (no stored auth state) because every test exercises a transition the
 * storage-state projects can never reach: what the SPA shows BETWEEN
 * authentication states in one browser context — fresh-login feature
 * resolution, logout -> re-login role switches, and reload on a sub-page.
 *
 * auth.spec.ts owns the basic login/logout/redirect/reload-on-dashboard
 * behaviour; nothing here duplicates it.
 */
test.describe('Auth transitions', () => {
  test('admin login resolves the plugin screen via pure SPA navigation (WC-169)', async ({
    page,
  }) => {
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(ADMIN);

    // WITHOUT any reload: the login itself must refresh the plugin feature
    // list, so the Greetings nav link appears and the feature id resolves.
    // (A stale pre-login fetch — the WC-169 staleness regression — would
    // leave the list empty and render "Feature unavailable" instead.)
    // NOTE: the dev stack may also carry an Announcements feature; assert on
    // Greetings only, which ships in the repo and exists in every environment.
    const shell = new AppShell(page);
    await shell.clickNav('Greetings');
    await page.waitForURL('**/admin/x/hello-greetings');

    // The schema-driven CRUD screen renders the feature label as its heading.
    await expect(page.getByRole('heading', { name: 'Greetings' })).toBeVisible();
    await expect(
      page.getByRole('heading', { name: 'Feature unavailable' })
    ).toHaveCount(0);
    // Which plugin it comes from shows only with Show technical details on.
    await expect(page.getByText('Provided by the HelloWorld plugin')).toHaveCount(0);
  });

  test('logout then user login in the same context swaps identity and data gating', async ({
    page,
  }) => {
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(ADMIN);
    const shell = new AppShell(page);
    await shell.expectLoggedInAs(ADMIN.email);

    // Switch roles WITHOUT a fresh context: logout, then log in as the plain
    // user in the same SPA session.
    await shell.logout();
    await login.loginExpectingSuccess(REGULAR_USER);
    await shell.expectLoggedInAs(REGULAR_USER.email);

    // The sidebar must re-filter to the NEW session immediately (WC-175 #191:
    // /api/navigation is now RBAC-filtered per caller). The plain user lacks
    // delegation:manage, so the gated Delegations link is hidden outright —
    // the account link in the user row survives the identity swap.
    await expect(shell.navLink('Delegations')).toHaveCount(0);
    await expect(shell.accountMenuButton).toBeVisible();
  });

  test('what one person wrote in a private chat is not there for the next one, in either tab (WHIT-1791)', async ({ page, context }) => {
    // No plugin in this app supplies a list, so the chats are answered here. The sessions are real.
    const group = { id: 4, type: 'group', name: { en: 'Class 4B', ar: null }, my_role: 'person', can_write: true, why_not: null, unread: 0, last_message_at: '2026-12-22T09:00:00Z' };
    await context.route(
      (url) => url.pathname.startsWith('/api/v1/me/private-chats'),
      (route) => {
        const answers: Record<string, unknown> = {
          '': { on: true, groups: [group], lists: [], labels: { section: null, people: null } },
          '/contacts': { staff: [], lists: [] },
          '/4': { ...group, managers: [], people_count: 24, settings: { everyone_writes: true, reply_privately: true, show_names: false, files: true }, paused_until: null, ends_on: null, stopped_until: null, notify: 'usual' },
        };
        return route.fulfill({ json: { data: answers[new URL(route.request().url()).pathname.slice('/api/v1/me/private-chats'.length)] ?? [] } });
      }
    );
    const box = (tab: Page) => tab.getByTestId('private-thread').getByRole('textbox');
    // As a link does: a page that loads again would have forgotten the words anyway.
    const follow = (tab: Page) =>
      tab.evaluate(() => {
        const next = (window as unknown as { next: { router: { push: (href: string) => void } } }).next;
        next.router.push('/private-chats?c=4');
      });
    const marked = (tab: Page) => tab.evaluate(() => (window as unknown as { __noReload?: boolean }).__noReload === true);

    const login = new LoginPage(page);
    const shell = new AppShell(page);
    await login.loginExpectingSuccess(ADMIN);
    const other = await context.newPage();
    await other.goto('/private-chats?c=4');
    await follow(page);
    for (const tab of [page, other]) {
      await tab.evaluate(() => {
        (window as unknown as { __noReload?: boolean }).__noReload = true;
      });
      await box(tab).fill('Only for me');
    }
    // Kept while they look elsewhere: the words really are in the page.
    await shell.clickNav('Dashboard');
    await page.waitForURL('**/dashboard');
    await follow(page);
    await expect(box(page)).toHaveValue('Only for me');

    await shell.logout();
    await other.waitForURL('**/login');
    // Not loginExpectingSuccess(): it opens /login anew, and that forgets the words.
    await login.submit(REGULAR_USER);
    await page.waitForURL('**/dashboard');
    await other.waitForURL((url) => !url.pathname.startsWith('/login'));
    for (const tab of [page, other]) {
      await follow(tab);
      await expect(box(tab)).toHaveValue('');
      expect(await marked(tab), 'the same page all along').toBe(true);
    }
  });

  test('the sidebar re-filters on identity switch: Delegations link hidden for user, restored for admin', async ({
    page,
  }) => {
    // Arrange a user session first: with the RBAC-filtered nav (WC-175 #191),
    // the plain user simply has no Delegations link — there is nothing to
    // navigate to, and no stale forbidden state can be left behind.
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(REGULAR_USER);
    const shell = new AppShell(page);
    await expect(shell.navLink('Delegations')).toHaveCount(0);

    // Role switch back to admin in the same context.
    await shell.logout();
    await login.loginExpectingSuccess(ADMIN);

    // The sidebar must RE-FILTER on the identity switch: the gated link that
    // was hidden for the user REAPPEARS for the admin, and navigating to it now
    // resolves the full management view (no stale denied state survives).
    //
    // Delegations sits in the ACCESS group, which is closed unless the current
    // page is in it (#1007) — so open the groups before asserting visibility.
    // The count-0 assertions above need no such step: navLink is a CSS locator
    // and counts a hidden link, so absence there still means RBAC removed it.
    await shell.revealNavLink('Delegations');
    await expect(shell.navLink('Delegations')).toBeVisible();
    await shell.clickNav('Delegations');
    await page.waitForURL('**/admin/delegations');
    await expect(
      page.getByRole('button', { name: 'New delegation' })
    ).toBeVisible();
    await expect(
      page.getByRole('heading', { name: 'Access denied' })
    ).toHaveCount(0);
  });

  test('the session survives a reload on a sub-page reached by SPA navigation', async ({
    page,
  }) => {
    // auth.spec.ts covers reload on /dashboard right after login; this covers
    // the deeper case — reload on an admin SUB-PAGE the SPA navigated to.
    const login = new LoginPage(page);
    await login.loginExpectingSuccess(ADMIN);
    const shell = new AppShell(page);
    await shell.clickNav('Users');
    await page.waitForURL('**/admin/users');
    await expect(page.getByRole('heading', { name: 'Users' })).toBeVisible();

    await page.reload();

    // The session re-hydrates from the httpOnly cookie and stays put.
    await expect(page).toHaveURL(/\/admin\/users$/);
    await expect(page.getByRole('heading', { name: 'Users' })).toBeVisible();
    // Named: the users page also renders a pending-invitations table.
    const usersTable = page.getByRole('table', { name: 'Users' });
    await expect(usersTable).toBeVisible();
    // The ROW is the assertion that carries this test's meaning (#967). A
    // `table` element on its own is rendered by DataTable's loading skeleton —
    // before any request is made — so asserting only that was satisfied by a
    // table that was still empty, and stayed green even when the users request
    // came back 500. Waiting for a row instead waits for the one thing a
    // surviving session is needed for: the authenticated GET /api/v1/users
    // after the reload actually returned this admin's own record.
    await expect(usersTable.getByRole('cell', { name: ADMIN.email })).toBeVisible();
    await new AppShell(page).expectLoggedInAs(ADMIN.email);
  });
});
