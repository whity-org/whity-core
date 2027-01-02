import { test, expect, type APIRequestContext } from '@playwright/test';
import { ADMIN } from './support/constants';
import { createAuthedApi } from './support/api';
import { picture } from './support/pictures';

/**
 * E2E for "Connect an AI app" (WHIT-697), against the live stack: browser →
 * Next → backend, and then an MCP client — played here by a plain request —
 * calling /mcp with the token the wizard issued.
 *
 * The CI stack starts with MCP_ENABLED=true (e2e.yml); the tenant switch is
 * turned on for this spec and restored afterwards. The app's request goes to
 * /mcp on the Next server under test, so this also proves the web tier forwards
 * /mcp. Not to the exact URL the wizard printed: that is APP_URL + /mcp, and on
 * this stack APP_URL names :3000 while Playwright serves the frontend on its own
 * port (E2E_PORT, 3010), so the printed host is not listening here.
 */

const CONNECTION_NAME = `e2e-connect-${Date.now()}`;

async function setTenantMcp(api: APIRequestContext, enabled: boolean): Promise<void> {
  const response = await api.patch('/api/v1/settings', { data: { settings: { 'mcp.enabled': enabled ? 'true' : 'false' } } });
  expect(response.ok(), `PATCH mcp.enabled → ${response.status()} ${await response.text()}`).toBe(true);
}

test.describe('Connect an AI app', () => {
  let api: APIRequestContext;

  test.beforeAll(async ({ baseURL }) => {
    api = await createAuthedApi(baseURL ?? '', ADMIN);
    await setTenantMcp(api, true);
  });

  test.afterAll(async () => {
    const list = await api.get('/api/v1/mcp/tokens');
    if (list.ok()) {
      const { tokens } = (await list.json()) as { tokens: { jti: string; name: string }[] };
      for (const token of tokens.filter((t) => t.name.startsWith(CONNECTION_NAME))) {
        await api.delete(`/api/v1/mcp/tokens/${encodeURIComponent(token.jti)}`);
      }
    }
    await setTenantMcp(api, false);
    await api.dispose();
  });

  test('issues a connection, hands out working setup, and sees the app connect', async ({ page, request, baseURL }) => {
    await page.goto('/admin/ai-principals');
    await page.getByRole('button', { name: 'Connect an AI app' }).click();

    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('AI apps are turned off')).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Another app' }).click();

    await dialog.getByRole('radio', { name: /Read only/ }).click();
    await expect(dialog.getByText(/Actions the app will be able to use: \d+\./)).toBeVisible();
    await dialog.getByLabel('Name this connection').fill(CONNECTION_NAME);
    await dialog.getByRole('button', { name: 'Create connection' }).click();

    await expect(dialog.getByText('Waiting for Another app to connect…')).toBeVisible();

    // The generic config carries the endpoint and the header, exactly as an app would read them.
    const config = JSON.parse(
      (await dialog.locator('pre code').filter({ hasText: 'mcpServers' }).first().textContent()) ?? '{}'
    ) as { mcpServers: Record<string, { url: string; headers: { Authorization: string } }> };
    const server = Object.values(config.mcpServers)[0];
    const endpoint = new URL(server.url);
    expect(endpoint.pathname).toBe('/mcp');
    expect(server.headers.Authorization).toMatch(/^Bearer \S+$/);
    // WHIT-754: the wizard hands out the plain `/mcp` (search and call)
    // unless the user asks for every action. Called exactly as handed out.
    expect(endpoint.search).toBe('');

    const response = await request.post(`${baseURL}${endpoint.pathname}${endpoint.search}`, {
      headers: { Authorization: server.headers.Authorization, 'Content-Type': 'application/json' },
      data: { jsonrpc: '2.0', method: 'tools/list', id: 1 },
    });
    expect(response.status(), await response.text()).toBe(200);
    const body = (await response.json()) as { result?: { tools: { name: string }[] } };
    expect(Array.isArray(body.result?.tools)).toBe(true);
    // WHIT-750: the bare URL lists init_session and the always-on tools
    // first, then search, call, call for a list (WHIT-1766) and the person's questions (WHIT-2274).
    const names = body.result?.tools.map((tool) => tool.name) ?? [];
    expect(names[0]).toBe('init_session');
    expect(names.slice(-5)).toEqual(['search_operations', 'call_operation', 'call_operation_for_list', 'ask_person', 'read_answers']);

    await expect(dialog.getByText('Connected', { exact: true })).toBeVisible({ timeout: 15_000 });
    await dialog.getByRole('button', { name: 'Done' }).click();

    await expect(page.getByRole('cell', { name: CONNECTION_NAME }).first()).toBeVisible();
  });

  /**
   * WHIT-1892: a new connection asks before it changes anything, in Whity when it
   * can't show the question in its chat (WHIT-2352). On a phone,
   * in both languages: connect, let the app ask, approve, and only then is it done.
   */
  const WORDS = {
    en: {
      connect: 'Connect an AI app', other: 'Another app', ask: /^Ask me in the app’s chat/, name: 'Name this connection',
      create: 'Create connection', close: 'Done', approve: 'Approve', asks: 'Asks in its chat', order: 'Default order',
    },
    ar: {
      connect: 'ربط تطبيق ذكاء اصطناعي', other: 'تطبيق آخر', ask: /^اسألني في محادثة التطبيق/, name: 'سمِّ هذا الاتصال',
      create: 'إنشاء الاتصال', close: 'تم', approve: 'موافقة', asks: 'يسأل في محادثته', order: 'الترتيب الافتراضي',
    },
  };

  for (const language of ['en', 'ar'] as const) {
    test(`an app asks, the person approves on a phone, and it runs once (${language})`, async ({ page, request, baseURL }, testInfo) => {
      test.setTimeout(90_000);
      const words = WORDS[language];
      const key = `asked_${language}_${Date.now().toString(36)}`;
      const forms = async (): Promise<{ id: number; form_key: string }[]> => {
        const response = await api.get('/api/v1/forms?per_page=100');
        expect(response.ok()).toBe(true);
        return ((await response.json()) as { data: { id: number; form_key: string }[] }).data.filter((form) => form.form_key === key);
      };
      await page.setViewportSize({ width: 390, height: 844 });
      await api.patch('/api/v1/settings/language', { data: { language_code: language } });
      try {
        await page.goto('/admin/ai-principals');
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        await page.getByRole('button', { name: words.connect }).first().click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('button', { name: words.other }).click();

        const ask = dialog.getByRole('radio', { name: words.ask });
        await expect(ask).toBeChecked();
        // The circle stands where the line starts: on the right in Arabic.
        const circle = await ask.boundingBox();
        const title = await dialog.locator('label[for="mcp-asks-chat"] > span').boundingBox();
        expect(circle !== null && title !== null).toBe(true);
        expect((circle?.x ?? 0) > (title?.x ?? 0)).toBe(language === 'ar');
        await ask.scrollIntoViewIfNeeded();
        await picture(page, testInfo, `${language}-1-connect`);

        await dialog.getByLabel(words.name).fill(`${CONNECTION_NAME}-${language}`);
        await dialog.getByRole('button', { name: words.create }).click();
        const config = JSON.parse(
          (await dialog.locator('pre code').filter({ hasText: 'mcpServers' }).first().textContent()) ?? '{}'
        ) as { mcpServers: Record<string, { headers: { Authorization: string } }> };
        const authorization = Object.values(config.mcpServers)[0].headers.Authorization;

        const call = async (operationId: string, args: Record<string, unknown>): Promise<string> => {
          const response = await request.post(`${baseURL}/mcp`, {
            headers: { Authorization: authorization, 'Content-Type': 'application/json' },
            data: { jsonrpc: '2.0', method: 'tools/call', id: 1, params: { name: 'call_operation', arguments: { operationId, arguments: args } } },
          });
          expect(response.status(), await response.text()).toBe(200);
          const body = (await response.json()) as { result?: { isError?: boolean; content: { text: string }[] } };
          expect(body.result?.isError ?? false, JSON.stringify(body)).toBe(false);
          return body.result?.content[0].text ?? '';
        };
        await call('get_api_forms', {});
        const asked = JSON.parse(await call('post_api_forms', { form_key: key, name: { en: 'Cake order', ar: 'طلب كعكة' } })) as {
          message: string;
          proposal: { id: number; status: string };
        };
        expect(asked.message).toContain('Not done yet');
        expect(asked.message).toContain('approved in Whity');
        expect(asked.proposal.status).toBe('waiting');
        expect(await forms()).toHaveLength(0);

        await dialog.getByRole('button', { name: words.close, exact: true }).last().click({ timeout: 15_000 });
        await expect(page.getByText(`${CONNECTION_NAME}-${language}`).filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByText(words.asks, { exact: true }).filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByTestId('data-table-phone-sort')).toContainText(words.order);
        await picture(page, testInfo, `${language}-2-my-apps`);

        await page.goto(`/admin/approvals?proposal=${asked.proposal.id}`);
        const approve = page.getByRole('button', { name: words.approve, exact: true }).first();
        await expect(approve).toBeEnabled();
        await picture(page, testInfo, `${language}-3-approve`);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
        await approve.click();
        await expect.poll(async () => (await forms()).length).toBe(1);
        await picture(page, testInfo, `${language}-4-approved`);

        // Approving again runs nothing.
        expect((await api.post(`/api/v1/me/agent-proposals/${asked.proposal.id}/approve`)).status()).toBe(409);
        expect(await forms()).toHaveLength(1);
      } finally {
        await api.patch('/api/v1/settings/language', { data: { language_code: 'en' } });
        for (const form of await forms()) await api.delete(`/api/v1/forms/${form.id}`);
      }
    });
  }
});
