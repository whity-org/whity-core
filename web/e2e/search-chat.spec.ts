import { test, expect, type Page } from '@playwright/test';
import { speak } from './support/phone';
import { picture } from './support/pictures';

/**
 * WHIT-2300: a chat result opens the message it found, on a small phone and in
 * both languages. The team chat and the search over it are real; the customer's
 * conversation is made up, because nobody writes to this workspace.
 * The pictures: `gh workflow run e2e.yml --ref <branch> -f pictures=true`.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const SIZE = { width: 360, height: 740 };
const WORDS = {
  en: { group: 'Bakers', word: 'walnut', found: 'The walnut cake is for Example Café', reply: 'No walnut in the second one', other: 'The flour comes at nine today, and the butter an hour later.', customer: 'Maya', asks: 'Can I have it without walnut?', early: 'stopped before it looked everywhere', failed: 'didn’t work just now' },
  ar: { group: 'الخبازون', word: 'الجوز', found: 'كيك الجوز لمقهى المثال', reply: 'الثانية بدون الجوز', other: 'يصل الطحين اليوم في التاسعة، والزبدة بعده بساعة.', customer: 'مايا', asks: 'هل يمكن أن تكون بدون الجوز؟', early: 'توقف البحث قبل أن يكتمل', failed: 'تعذّر البحث الآن' },
};
const CUSTOMER = 9_300;
const ASKED = 9_401;

const box = (page: Page) => page.getByTestId('command-palette-input');
const results = (page: Page) => page.getByTestId('command-palette');

async function searchFor(page: Page, words: string) {
  await page.goto('/admin/users');
  // Once Everywhere was chosen, the field on the page is the way there.
  const own = page.getByTestId('page-search').filter({ visible: true });
  const all = page.getByTestId('phone-search');
  await expect(own.or(all)).toBeVisible();
  if (await all.isVisible()) await all.tap();
  else {
    await own.tap();
    await page.locator('[data-search-anchor]').getByRole('group').getByRole('button').filter({ visible: true }).nth(1).tap();
  }
  await box(page).fill(words);
}

/** Whole on the screen, which is then no wider than the phone. */
async function isShown(page: Page, id: string) {
  await expect(page.locator(`#${id}`)).toBeInViewport({ ratio: 1 });
  await page.waitForTimeout(600);
  await expect(page.locator(`#${id}`), 'and it stays there').toBeInViewport({ ratio: 1 });
  expect((await page.locator(`#${id}`).boundingBox())!.x).toBeGreaterThanOrEqual(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
}

async function write(page: Page, chat: number, body: string, threadRoot?: number): Promise<number> {
  const made = await page.request.post(`/api/v1/chat/chats/${chat}/messages`, { data: { body, mentions: [], ...(threadRoot ? { thread_root: threadRoot } : {}) }, headers: HEADERS });
  expect(made.ok(), await made.text()).toBe(true);
  return ((await made.json()) as { data: { id: number } }).data.id;
}

test.describe('A chat result on a phone @pictures', () => {
  test.use({ viewport: SIZE, hasTouch: true, isMobile: true, deviceScaleFactor: 2 });
  test.afterEach(async ({ page }) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) {
    const words = WORDS[language];

    test(`opens the message in a group, and the answer in its thread (${language})`, async ({ page }, testInfo) => {
      await speak(page, language);
      const mark = `${language}${testInfo.retry}${Date.now().toString(36)}`;
      const made = await page.request.post('/api/v1/chat/chats', { data: { type: 'group', title: `${words.group} ${mark}`, people: [] }, headers: HEADERS });
      expect(made.ok(), await made.text()).toBe(true);
      const chat = ((await made.json()) as { data: { id: number } }).data.id;
      const message = await write(page, chat, `${words.found} ${mark}`);
      const reply = await write(page, chat, `${words.reply} ${mark}`, message);
      for (let i = 0; i < 16; i++) await write(page, chat, `${i + 1}. ${words.other}`);

      await searchFor(page, `${words.word} ${mark}`);
      const row = results(page).getByTestId(`command-item-record-chat-${message}`);
      await expect(row).toBeInViewport();
      await expect(row).toContainText(words.found);
      await picture(page, testInfo, `search-chat-${language}-1-results`);
      await row.tap();
      await expect(page).toHaveURL(new RegExp(`/chat\\?c=${chat}&m=${message}$`));
      await isShown(page, `chat-msg-${message}`);
      await picture(page, testInfo, `search-chat-${language}-2-message`);

      await searchFor(page, `${words.word} ${mark}`);
      await results(page).getByTestId(`command-item-record-chat-${reply}`).tap();
      await isShown(page, `chat-reply-${reply}`);
      await picture(page, testInfo, `search-chat-${language}-3-thread`);
    });

    test(`opens the message a customer wrote (${language})`, async ({ page }, testInfo) => {
      await speak(page, language);
      const line = (id: number, body: string) => ({
        id, conversation_id: CUSTOMER, kind: 'inbound', body, has_html: false, author: null, by_agent: false, source: 'email', status: 'received', status_detail: null, attachments_not_shown: 0, send_after: null, sent_at: null, created_at: '2026-11-11 08:00:00',
      });
      await page.route((url) => url.pathname === '/api/v1/search', (route) =>
        route.fulfill({ json: { data: [{ type: 'message', label: { en: 'Customer messages', ar: 'رسائل الزبائن' }, results: [{ type: 'message', id: String(ASKED), title: words.customer, subtitle: words.asks, url: `/chat?c=${CUSTOMER}&k=customer&m=${ASKED}` }] }] } })
      );
      await page.route((url) => url.pathname === `/api/v1/messages/conversations/${CUSTOMER}`, (route) =>
        route.fulfill({
          json: {
            data: {
              id: CUSTOMER, channel: 'email', subject: null, status: 'open', contact: { name: words.customer, address: 'maya@example.com' }, customer: null, assignee: null,
              last_message_at: '2026-11-11 08:00:00', last_inbound_at: '2026-11-11 08:00:00', preview: null, created_at: '2026-11-11 08:00:00', closed_at: null,
              messages: [line(ASKED - 1, words.other), line(ASKED, words.asks), ...Array.from({ length: 16 }, (_, i) => line(ASKED + 1 + i, `${i + 1}. ${words.other}`))],
            },
          },
        })
      );
      await searchFor(page, words.word);
      await results(page).getByTestId(`command-item-record-message-${ASKED}`).tap();
      await isShown(page, `chat-msg-${ASKED}`);
      await picture(page, testInfo, `search-chat-${language}-4-customer`);
    });

    test(`a search that stopped early says so (${language})`, async ({ page }, testInfo) => {
      await speak(page, language);
      const found = { type: 'chat', label: { en: 'Chat', ar: 'الدردشة' }, results: [{ type: 'chat', id: '1', title: words.group, subtitle: words.found, url: '/chat?c=1&m=1' }] };
      let answer: Record<string, unknown> | null = { data: [found], incomplete: true };
      await page.route((url) => url.pathname === '/api/v1/search', (route) => (answer === null ? route.fulfill({ status: 500, json: {} }) : route.fulfill({ json: answer })));
      await searchFor(page, words.word);
      await expect(results(page).getByText(words.found)).toBeInViewport();
      await expect(results(page).getByText(words.early)).toBeInViewport();
      await picture(page, testInfo, `search-chat-${language}-5-stopped-early`);

      answer = { data: [], incomplete: true };
      await box(page).fill(`${words.word} 2`);
      await expect(results(page).getByText(words.early)).toBeInViewport();
      await picture(page, testInfo, `search-chat-${language}-6-stopped-with-nothing`);

      answer = null;
      await box(page).fill(`${words.word} 3`);
      await expect(results(page).getByText(words.failed)).toBeInViewport();
    });
  }
});
