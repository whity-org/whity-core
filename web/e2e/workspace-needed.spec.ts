import { join } from 'node:path';
import { test, expect, type APIRequestContext } from '@playwright/test';
import { SYSTEM_ADMIN } from './support/constants';
import { createAuthedApi } from './support/api';
import { LoginPage } from './support/pages';
import { zipPluginDir } from './support/plugin-zip';

/**
 * WHIT-2000: a plugin's screen that needs a workspace, opened in System on the
 * real server. This is where a newcomer's first product broke (WHIT-1994).
 */
const NAME = 'NeedsWorkspaceFixture';
let operator: APIRequestContext;

test.describe.configure({ mode: 'serial' });

const uninstall = () => operator.post(`/api/v1/plugins/${NAME}/uninstall`, { data: { force: true, now: true } });

test.beforeAll(async ({ baseURL }) => {
  operator = await createAuthedApi(baseURL!, SYSTEM_ADMIN);
  await uninstall();
  const buffer = await zipPluginDir(join(__dirname, 'fixtures', 'plugin-upload', NAME));
  const uploaded = await operator.post('/api/v1/plugins/upload', { multipart: { package: { name: `${NAME}.zip`, mimeType: 'application/zip', buffer } } });
  expect(uploaded.ok(), await uploaded.text()).toBeTruthy();
  const enabled = await operator.post(`/api/v1/plugins/${NAME}/enable`);
  expect(enabled.ok(), await enabled.text()).toBeTruthy();
  // Each server process loads the plugin in its own time.
  let inARow = 0;
  await expect.poll(async () => {
    const answer = await operator.get('/api/v1/needsworkspacefixture/records');
    inARow = answer.status() === 409 ? inARow + 1 : 0;
    return inARow;
  }, { timeout: 60_000, intervals: [200] }).toBeGreaterThanOrEqual(20);
});

test.afterAll(async () => {
  await uninstall();
  await operator.dispose();
});

for (const { language, title, button } of [
  { language: 'en', title: 'Open this in a workspace', button: 'My workspaces' },
  { language: 'ar', title: 'افتح هذا في مساحة عمل', button: 'مساحات عملي' },
]) {
  test(`in System the screen shows the way to a workspace (${language})`, async ({ browser, baseURL }, info) => {
    const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const page = await context.newPage();
    try {
      // Answered here, not saved: the account stays as other specs expect it.
      await page.route('**/api/v1/settings/language', async (route) => {
        const response = await route.fetch();
        if (!response.ok()) return route.fulfill({ response });
        await route.fulfill({ response, json: { ...(await response.json()), language_code: language } });
      });
      const login = new LoginPage(page);
      await login.goto();
      await login.submit(SYSTEM_ADMIN);
      await page.waitForURL((url) => !url.pathname.startsWith('/login'));
      await page.goto('/admin/x/needs-workspace-fixture');

      await expect(page.getByRole('heading', { name: title })).toBeVisible();
      await info.attach(`workspace-needed-${language}`, { body: await page.screenshot(), contentType: 'image/png' });
      await page.getByRole('link', { name: button }).last().click();
      await page.waitForURL('**/workspaces');
    } finally {
      await context.close();
    }
  });
}
