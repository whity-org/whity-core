import { test, expect } from './support/fixtures';
import { ADMIN, uniqueSuffix } from './support/constants';
import { toastWithText } from './support/pages';
import {
  createAuthedApi,
  deleteUser,
  ensureUser,
  revokeDelegationsFor,
} from './support/api';

/**
 * WC-173 role matrix — Delegations admin area (/admin/delegations).
 *
 * LIVE-VERIFIED access map (WC-175 #191: the nav link is RBAC-filtered on
 * requiredPermission delegation:manage, and GET /api/delegations enforces it):
 *   admin    -> link shown, 200 (full management UI)
 *   user     -> link HIDDEN (delegation:manage is admin-role-gated; the link is
 *               filtered out server-side, so the page is not reachable via nav)
 *   delegate -> link HIDDEN (delegation:manage is NOT in the delegated set —
 *               holding delegated permissions grants no access to the
 *               delegation management area itself)
 *
 * DATA HYGIENE: the admin lifecycle delegates to a THROWAWAY user created per
 * run — never to the seeded accounts and never to the delegate fixture account
 * (delegate@example.com's grants ARE the matrix fixture and must not be
 * touched). Cleanup revokes any leftover live grants and deletes the account.
 */

// Shared with the cleanup hook so a mid-test failure still gets cleaned up.
let throwawayUserId: number | null = null;

test.describe('Delegations (role matrix)', () => {
  test.afterEach(async ({ baseURL, role }) => {
    if (role !== 'admin' || throwawayUserId === null || baseURL === undefined) {
      return;
    }
    // Best-effort: revoke anything still live for the throwaway grantee, then
    // delete the account (revoked rows are list-hidden and harmless).
    const api = await createAuthedApi(baseURL, ADMIN);
    await revokeDelegationsFor(api, 'user', throwawayUserId);
    await deleteUser(api, throwawayUserId);
    await api.dispose();
    throwawayUserId = null;
  });

  test('page surface follows the role access map', async ({
    roleSession,
    role,
    page,
  }) => {
    if (role !== 'admin') {
      // user AND delegate: the Delegations nav link is filtered out server-side
      // (neither holds delegation:manage), so the page is not reachable from
      // the sidebar — the old in-page denied card surface is gone.
      await expect(roleSession.shell.navLink('Delegations')).toHaveCount(0);
      return;
    }

    const listResponse = page.waitForResponse(
      (res) =>
        res.url().includes('/api/v1/delegations') &&
        res.request().method() === 'GET'
    );
    await roleSession.shell.clickNav('Delegations');
    await page.waitForURL('**/admin/delegations');
    expect((await listResponse).status()).toBe(200);

    await expect(
      page.getByRole('heading', { name: 'Delegations' })
    ).toBeVisible();
    await expect(
      page.getByRole('button', { name: 'New delegation' })
    ).toBeVisible();
    await expect(
      page.getByRole('heading', { name: 'Access denied' })
    ).toHaveCount(0);
  });

  test('admin can create a delegation and revoking removes it from the live list', async ({
    roleSession,
    role,
    page,
    baseURL,
  }) => {
    test.skip(
      role !== 'admin',
      'Admin-only lifecycle; the user/delegate denial surface is pinned above.'
    );
    if (baseURL === undefined) {
      throw new Error('baseURL is required for API-backed setup');
    }

    // Arrange a throwaway grantee account through the admin API.
    const granteeEmail = `matrix-delegation-${uniqueSuffix()}@example.com`;
    const api = await createAuthedApi(baseURL, ADMIN);
    try {
      throwawayUserId = await ensureUser(api, {
        email: granteeEmail,
        password: 'Matrix-e2e-pass1',
        role: 'user',
      });
    } finally {
      await api.dispose();
    }

    await roleSession.shell.clickNav('Delegations');
    await page.waitForURL('**/admin/delegations');
    await expect(
      page.getByRole('heading', { name: 'Delegations' })
    ).toBeVisible();

    // Open the create modal; its pickers load from /api/permissions,
    // /api/roles, /api/users and /api/ous before the form renders.
    await page.getByRole('button', { name: 'New delegation' }).click();
    const dialog = page.getByRole('dialog');
    await expect(
      dialog.getByText('Grant a subset of your own permissions')
    ).toBeVisible();
    await expect(dialog.getByText('Delegate to')).toBeVisible();

    // Grantee type: Role (default) -> User.
    await dialog.getByRole('combobox').first().click();
    await page.getByRole('option', { name: 'User', exact: true }).click();

    // Grantee: the throwaway user, listed by email.
    await dialog.getByRole('combobox').nth(1).click();
    await page.getByRole('option', { name: granteeEmail }).click();

    // One permission the admin grantor holds (the subset invariant is
    // enforced server-side; a non-held permission would 422).
    await dialog
      .locator('label[data-permission="relations:read"]')
      .locator('input[type="checkbox"]')
      .check();

    // An end date, picked for real: next month, so it is never in the past. A
    // picked date that did not reach the server saved a delegation that never ends.
    await dialog.getByLabel('Until (optional)').click();
    const calendar = page.locator('[data-slot="popover-content"]').last();
    const nextMonth = calendar.getByRole('button', { name: 'Next month' });
    await nextMonth.click();
    // On to a month of six weeks, the tallest the calendar gets: all of it stays on screen.
    for (let i = 0; i < 12 && (await calendar.locator('.grid > button').count()) < 42; i++) {
      await nextMonth.click();
    }
    await expect(calendar.locator('.grid > button')).toHaveCount(42);
    await expect(nextMonth).toBeInViewport({ ratio: 1 });
    await expect(calendar.getByRole('button', { name: 'Today' })).toBeInViewport({ ratio: 1 });
    await page.getByRole('button', { name: '15', exact: true }).click();

    const created = page.waitForResponse(
      (res) =>
        res.url().endsWith('/api/v1/delegations') &&
        res.request().method() === 'POST'
    );
    await dialog.getByRole('button', { name: 'Create Delegation' }).click();
    const saved = await created;
    expect(saved.status()).toBe(201);
    expect(await saved.text()).toMatch(/"expiresAt":"\d{4}-/);
    await expect(
      toastWithText(page, 'Delegation created successfully')
    ).toBeVisible();

    // The refetched list shows the new row: the grantee is NAMED (the email's
    // local part), never "User #id"; the permission is in words; status Active.
    const granteeName = granteeEmail.split('@')[0];
    const row = page.getByRole('row').filter({ hasText: granteeName });
    await expect(row).toBeVisible();
    await expect(row).toContainText('Relations read');
    await expect(row).toContainText('Active');
    await expect(row).not.toContainText('No end date');

    // Revoke happens at once, and the toast offers Undo (tier 1).
    await row.getByRole('button', { name: 'Revoke' }).click();
    await expect(
      toastWithText(page, 'Delegation revoked. They lost this access straight away.')
    ).toBeVisible();

    // The default view is what is live, so the row leaves it. All keeps it, for the
    // record.
    await expect(row).toHaveCount(0);
  });
});
