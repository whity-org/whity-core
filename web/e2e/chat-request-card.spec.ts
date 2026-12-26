import { test, expect, type Page } from '@playwright/test';
import { sampleProposal } from './support/sample-inbox';
import { picture, PICTURES } from './support/pictures';

/**
 * WHIT-2039: an agent's request in a chat, on a phone and in both languages, and
 * the way to it and back. The chat is a real one; the request in it is made up.
 * Pictures only: `gh workflow run e2e.yml --ref <branch> -f pictures=true`.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const WORDS = {
  en: { view: 'View', back: 'Back to the chat', waiting: 'Waiting for', chat: 'Customers', agent: 'Sales agent' },
  ar: { view: 'عرض', back: 'العودة إلى المحادثة', waiting: 'بانتظار', chat: 'الزبائن', agent: 'مساعد المبيعات' },
};
const MESSAGE = 900_001;
const REQUEST = 31;
const request = sampleProposal(REQUEST, 12, {
  tool: 'patch_api_contacts_id', summary: 'Change a contact', subject: 'Example Bakery', permissions: ['contacts:write'],
  toolInfo: { plainName: 'Change a contact', plainNameAr: 'تعديل جهة اتصال' },
  arguments: { id: 5, name: 'Northwind', phone: '06 555 0142' }, diff: [{ field: 'name', before: 'Orbit', after: 'Northwind' }, { field: 'phone', before: '06 555 0100', after: '06 555 0142' }],
});

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

/** A chat with the request at its end. */
async function open(page: Page, title: string, agent: string, canDecide: boolean): Promise<number> {
  const made = await page.request.post('/api/v1/chat/chats', { data: { type: 'group', title, people: [] }, headers: HEADERS });
  expect(made.ok(), await made.text()).toBe(true);
  const chat = ((await made.json()) as { data: { id: number } }).data.id;
  const amro = { id: 1, name: 'Amro Saleh' };
  const line = {
    id: MESSAGE, chat_id: chat, kind: 'proposal', body: 'Change a contact', author: { type: 'agent', agent_id: 1, name: agent, works_for: amro }, mentions: [], status: 'posted', waiting_for: null,
    can_decide: false, event: null, created_at: new Date().toISOString(), reply_to: null, thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null,
    pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false,
    proposal: { id: REQUEST, tool: request.tool, summary: 'Change a contact', status: 'waiting', waiting_for: amro, can_decide: canDecide, expires_at: null },
  };
  await page.route((url) => url.pathname === `/api/v1/chat/chats/${chat}`, async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { data: { messages: unknown[] } };
    await route.fulfill({ response, json: { ...body, data: { ...body.data, messages: [...body.data.messages, line] } } });
  });
  await page.route((url) => url.pathname === `/api/v1/chat/chats/${chat}/read`, (route) => route.fulfill({ json: { data: { ok: true } } }));
  await page.route((url) => url.pathname === '/api/v1/me/agent-proposals', (route) => route.fulfill({ json: { data: [request] } }));
  return chat;
}

test.describe('A request in a chat @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    const words = WORDS[language];
    for (const [device, size] of [['phone', { width: 390, height: 844 }], ['computer', { width: 1280, height: 800 }]] as const) {
      test(`the one who decides it, on a ${device} (${language})`, async ({ page }, testInfo) => {
        await page.setViewportSize(size);
        await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
        const chat = await open(page, words.chat, words.agent, true);

        await page.goto(`/chat?c=${chat}`);
        await expect(page.getByText('Example Bakery').first()).toBeVisible();
        await expect(page.getByText('Orbit').first()).toBeVisible();
        const view = page.getByRole('button', { name: words.view, exact: true });
        if (device === 'phone') expect((await view.boundingBox())!.height).toBeGreaterThanOrEqual(44);
        await picture(page, testInfo, `chat-${device}-${language}-1-card`);
        expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);

        await view.click();
        const back = page.getByRole('link', { name: words.back });
        await expect(back).toBeVisible();
        await expect(page.locator('[data-slot="action-proposal"]').first()).toBeVisible();
        await picture(page, testInfo, `chat-${device}-${language}-2-approvals`);
        await back.click();
        await expect(page).toHaveURL(new RegExp(`/chat\\?c=${chat}`));
      });
    }

    test(`somebody else in the chat, on a phone (${language})`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width: 390, height: 844 });
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      const chat = await open(page, words.chat, words.agent, false);

      await page.goto(`/chat?c=${chat}`);
      await expect(page.getByText(words.waiting).last()).toBeVisible();
      await expect(page.getByRole('button', { name: words.view, exact: true })).toHaveCount(0);
      await picture(page, testInfo, `chat-phone-${language}-3-somebody-else`);
    });
  }
});
