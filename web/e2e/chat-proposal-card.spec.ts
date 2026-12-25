import { test, expect, type Page } from '@playwright/test';
import { sampleProposal } from './support/sample-inbox';
import { picture, PICTURES } from './support/pictures';

/**
 * WHIT-1768: an agent's request in a chat, on a phone. One button opens that
 * very request in Approvals, and going back returns to the same message. The
 * chat is real; two of its messages are answered here as requests.
 * Pictures only: `gh workflow run e2e.yml --ref <branch> -f pictures=true`.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const WORDS = {
  en: { look: 'Look and decide', back: 'Back to the chat', name: 'Change a form', other: 'Remove a form' },
  ar: { look: 'اطّلع وقرّر', back: 'العودة إلى المحادثة', name: 'تعديل نموذج', other: 'حذف نموذج' },
};
const info = { plainName: WORDS.en.name, plainNameAr: WORDS.ar.name };
const waiting = [
  sampleProposal(8, 90, { summary: WORDS.en.other, toolInfo: { plainName: WORDS.en.other, plainNameAr: WORDS.ar.other }, arguments: { name: 'Old form' } }),
  sampleProposal(9, 12, { summary: WORDS.en.name, toolInfo: info, arguments: { name: 'Cake order' } }),
];

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe('An agent’s request in a chat @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ viewport: { width: 390, height: 844 } });
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    const L = WORDS[language];
    test(`from the chat to the request and back (${language})`, async ({ page }, testInfo) => {
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      const made = await page.request.post('/api/v1/chat/chats', {
        data: { type: 'channel', title: `Example Bakery ${language} ${Date.now()}`, topic: '', visibility: 'public', people: [] },
        headers: HEADERS,
      });
      expect(made.ok(), await made.text()).toBe(true);
      const chat = (await made.json()).data.id as number;
      const say = async (body: string) => {
        const sent = await page.request.post(`/api/v1/chat/chats/${chat}/messages`, { data: { body }, headers: HEADERS });
        expect(sent.ok(), await sent.text()).toBe(true);
      };
      await say('request: decided');
      await say('request: waiting');
      for (let n = 1; n <= 14; n++) await say(`Tray ${n} is ready.`);

      const rana = { id: 7, name: 'Rana Example' };
      const card = { tool: 'patch_api_forms_id', summary: WORDS.en.name, toolInfo: info, waiting_for: rana, can_decide: true, expires_at: null, decided_at: null, decided_by: null };
      await page.route(
        (url) => url.pathname === `/api/v1/chat/chats/${chat}`,
        async (route) => {
          const response = await route.fetch();
          const body = await response.json();
          for (const message of body.data?.messages ?? []) {
            if (message.body === 'request: waiting') Object.assign(message, { kind: 'proposal', body: '', proposal: { ...card, id: 9, status: 'waiting' } });
            if (message.body === 'request: decided')
              Object.assign(message, { kind: 'proposal', body: '', proposal: { ...card, id: 7, status: 'approved', decided_at: '2026-12-25T11:01:00Z', decided_by: rana } });
          }
          await route.fulfill({ response, json: body });
        },
      );
      await page.route((url) => url.pathname === '/api/v1/me/agent-proposals', (route) => route.fulfill({ json: { data: waiting } }));

      await page.goto(`/chat?c=${chat}`);
      const look = page.getByRole('button', { name: L.look });
      await expect(look).toHaveCount(1);
      await look.scrollIntoViewIfNeeded();
      expect((await look.boundingBox())!.height).toBeGreaterThanOrEqual(44);
      await picture(page, testInfo, `chat-request-${language}-1`);
      expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);

      await look.click();
      await expect(page.locator('[data-slot="action-proposal"]').first().getByText('Cake order')).toBeVisible();
      await expect(page.getByRole('link', { name: L.back })).toBeVisible();
      await picture(page, testInfo, `chat-request-${language}-2-opened`);

      await page.goBack();
      await expect(look).toBeInViewport();
      await picture(page, testInfo, `chat-request-${language}-3-back`);
    });
  }
});
