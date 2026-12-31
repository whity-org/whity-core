import { test, expect, chromium, type Page } from '@playwright/test';
import { mkdtempSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { adminStatePath } from './support/storage';
import { picture, PICTURES } from './support/pictures';

/**
 * Chat on a phone (UC.13, WHIT-2295) in the real app: an open conversation has
 * the whole screen, Back goes thread, conversation, list, out, and at least five
 * chats show. The chats are answered here, so the pictures are the same each time.
 *   gh workflow run e2e.yml --ref <branch> -f pictures=true
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const PHONE = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true } as const;
/** What is left of a 844px phone over its keyboard, on Android, which makes the page smaller. */
const OVER_KEYBOARD = { width: 390, height: 508 };

const EN = {
  back: 'Back to chats',
  title: 'Bakery team',
  names: { amro: 'Amro Saleh', awss: 'Awss Haddad', ibrahim: 'Ibrahim Mansour', emad: 'Emad Nasser' },
  lines: ['Good morning. The flour comes at 9 today, not at 8.', 'I’ve called the technician about oven 2. He’s coming at 10.', 'Thanks Ibrahim! I moved the croissants to oven 1 until then.', 'Can someone check the order for Example Café? They asked for 24 butter croissants and a box of maamoul.', 'Done, it is packed and by the door.', 'Oven 2 is fixed 🎉'],
  replies4: ['Thanks Ibrahim!', 'Can he also look at the mixer?', 'He’s here now.', 'The mixer is fine too.'],
  draft: 'Great, I’ll tell the team',
  others: ['Can we meet at 3?', 'I’ll bring the new labels.', 'I drafted 3 payment reminders', 'See you tomorrow'],
  group: 'Opening the second shop',
};
const AR: typeof EN = {
  back: 'العودة إلى المحادثات',
  title: 'فريق المخبز',
  names: { amro: 'عمرو صالح', awss: 'أوس حداد', ibrahim: 'إبراهيم منصور', emad: 'عماد ناصر' },
  lines: ['صباح الخير. الطحين يصل اليوم في التاسعة وليس الثامنة.', 'اتصلت بالفني بخصوص الفرن 2، وسيأتي في العاشرة.', 'شكرًا إبراهيم! نقلت الكرواسون إلى الفرن 1 حتى ذلك الوقت.', 'هل يمكن لأحد مراجعة طلب مقهى المثال؟ طلبوا 24 قطعة كرواسون بالزبدة وعلبة معمول.', 'تم، الطلب مغلّف وعند الباب.', 'تم إصلاح الفرن 2 🎉'],
  replies4: ['شكرًا إبراهيم!', 'هل يمكنه فحص العجّانة أيضًا؟', 'وصل الآن.', 'العجّانة سليمة أيضًا.'],
  draft: 'رائع، سأخبر الفريق',
  others: ['هل نلتقي في الثالثة؟', 'سأحضر الملصقات الجديدة.', 'جهّزت 3 تذكيرات بالدفع', 'أراك غدًا'],
  group: 'افتتاح المحل الثاني',
};

const TEAM = 9_004;
const ROOT = 9_102;
const minutesAgo = (n: number) => new Date(Date.now() - n * 60_000).toISOString();

async function serve(page: Page, words: typeof EN) {
  const my = ((await (await page.request.get('/api/v1/me')).json()) as { user: { id: number } }).user.id;
  const people = { amro: my, awss: 9_002, ibrahim: 9_003, emad: 9_005 };
  const by = (who: keyof typeof people) => ({ type: 'person', profile_id: people[who], name: words.names[who] });
  const line = (id: number, who: keyof typeof people, body: string, ago: number, over: Record<string, unknown> = {}) => ({
    id, chat_id: TEAM, kind: 'message', body, author: by(who), mentions: [], status: 'posted', waiting_for: null, can_decide: false, proposal: null, event: null, created_at: minutesAgo(ago), reply_to: null,
    thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null, preview: null, pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false, ...over,
  });
  const lines = [
    line(ROOT - 1, 'awss', words.lines[0], 58),
    line(ROOT, 'ibrahim', words.lines[1], 55, { thread: { count: 4, last_at: minutesAgo(12), people: [words.names.emad, words.names.awss] } }),
    line(ROOT + 1, 'awss', words.lines[2], 40),
    line(ROOT + 2, 'amro', words.lines[3], 31),
    line(ROOT + 3, 'emad', words.lines[4], 22),
    line(ROOT + 4, 'awss', words.lines[5], 6, { reactions: [{ emoji: '🎉', count: 2, mine: true, people: [words.names.amro, words.names.emad] }] }),
  ];
  const replies = (['emad', 'awss', 'ibrahim', 'ibrahim'] as const).map((who, i) => line(ROOT + 20 + i, who, words.replies4[i], 50 - i * 12, { thread_root_id: ROOT, in_chat: false }));
  const team = (id: number, title: string, ago: number, over: Record<string, unknown> = {}) => ({
    id, kind: 'team', type: 'group', title, with: null, people_count: 4, agents_count: 0, link: null, unread: 0, pinned: false, muted: false, notify: 'all', last_message: null, last_message_at: minutesAgo(ago), created_at: minutesAgo(9_000), channel_info: null, ...over,
  });
  const direct = (id: number, who: 'awss' | 'ibrahim' | 'emad', body: string, ago: number, over = {}) =>
    team(id, words.names[who], ago, { type: 'direct', with: { member_id: id, type: 'person', profile_id: people[who], name: words.names[who], added_by: null, joined_at: null }, last_message: { ...line(id, who, body, ago), chat_id: id }, ...over });
  const own = team(TEAM, words.title, 6, { pinned: true, unread: 1, last_message: lines[5] });
  const inbox = [
    own,
    direct(9_010, 'awss', words.others[0], 9, { unread: 2 }),
    direct(9_011, 'ibrahim', words.others[1], 25),
    team(9_013, words.group, 70, { last_message: { ...line(9_013, 'emad', words.others[1], 70), chat_id: 9_013 } }),
    direct(9_012, 'emad', words.others[3], 200),
    ...Array.from({ length: 14 }, (_, i) => team(9_020 + i, `${words.group} ${i + 2}`, 400 + i * 60)),
  ];
  const members = [people.amro, people.awss, people.ibrahim, people.emad].map((id, i) => ({ member_id: id, type: 'person', profile_id: id, name: Object.values(words.names)[i], added_by: i > 1 ? { id: people.awss, name: words.names.awss } : null, started: i === 1, joined_at: null }));
  await page.route(
    (url) => url.pathname.startsWith('/api/v1/chat/'),
    (route) => {
      const path = new URL(route.request().url()).pathname.slice('/api/v1/chat'.length);
      const give = (data: unknown) => route.fulfill({ json: { data } });
      if (path === '/inbox') return route.fulfill({ json: { data: inbox, customers: true, threads: { unread: 0 }, later: { due: 0, not_sent: 0, saved: [], drafts: [] } } });
      if (path === `/chats/${TEAM}`) return give({ ...own, members, messages: lines, has_earlier: false, my_member_id: my, last_read_message_id: ROOT + 3 });
      if (path === `/chats/${TEAM}/state`) return give({ messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: null });
      if (path === `/messages/${ROOT}/thread`) return give({ root: lines[1], replies, following: true });
      if (path.startsWith(`/chats/${TEAM}`)) return give([]);
      return route.fallback();
    },
  );
}

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const at = (page: Page) => page.evaluate(() => location.pathname + location.search);
const still = (page: Page) => expect(page.locator('[data-chat-screen="still"]')).toHaveCount(1);
/** The rows seen whole between the header and the tab bar. */
const wholeRows = (page: Page) =>
  page.locator('[data-chat-phone] nav li > button').evaluateAll((rows) => {
    const list = rows[0]?.closest('.overflow-y-auto')?.getBoundingClientRect();
    return list ? rows.filter((r) => r.getBoundingClientRect().top >= list.top && r.getBoundingClientRect().bottom <= list.bottom + 1).length : 0;
  });

async function language(page: Page, code: 'en' | 'ar') {
  await page.request.patch('/api/v1/settings/language', { data: { language_code: code }, headers: HEADERS });
}

test.describe('Chat on a phone', () => {
  test.use(PHONE);
  test.afterEach(({ page }) => language(page, 'en'));

  for (const [code, width] of [['en', 390], ['ar', 360]] as const) {
    test(`Back goes thread, conversation, list, out (${code}, ${width})`, async ({ page }) => {
      const words = code === 'en' ? EN : AR;
      await page.setViewportSize({ width, height: 844 });
      await language(page, code);
      await serve(page, words);
      await page.goto('/dashboard');
      await page.locator('[data-testid="phone-tab-chat"]').click();
      const row = (name: string) => page.locator('[data-chat-phone] nav li > button').filter({ hasText: name }).first();
      await expect(row(words.title)).toBeVisible();
      if (width === 390) expect(await wholeRows(page)).toBeGreaterThanOrEqual(5);
      expect(await sideways(page)).toBeLessThanOrEqual(0);

      const list = page.locator('[data-chat-phone] nav .overflow-y-auto');
      await list.evaluate((el) => el.scrollTo(0, 60));
      await row(words.title).evaluate((el: HTMLElement) => el.click());
      await still(page);
      const box = page.locator('[data-chat-screen] textarea').first();
      await expect(box).toBeVisible();
      // The whole screen is the conversation's.
      await expect(page.locator('[data-slot="phone-tab-bar"]')).toBeHidden();
      await expect(page.locator('[data-top-bar]')).toBeHidden();
      expect(await page.locator('[data-chat-screen="still"]').boundingBox()).toEqual({ x: 0, y: 0, width, height: 844 });

      await page.locator('[data-chat-screen] section').getByRole('button').filter({ hasText: '4' }).first().click();
      await expect.poll(() => at(page)).toBe(`/chat?c=${TEAM}&t=${ROOT}`);
      await expect(page.locator('[data-chat-pane="still"]')).toBeVisible();
      await expect(page.getByText(words.replies4[3]), 'opens at the newest reply').toBeInViewport({ ratio: 1 });
      await expect
        .poll(() => page.evaluate(() => {
          const last = [...document.querySelectorAll('[id^="chat-reply-"]')].at(-1)?.getBoundingClientRect().bottom ?? Infinity;
          return last - (document.querySelector('[data-thread-reply]')?.getBoundingClientRect().top ?? 0);
        }), { message: 'the reply box covers none of it' })
        .toBeLessThanOrEqual(1);

      await page.goBack();
      await expect(page.locator('[data-chat-pane]')).toHaveCount(0);
      expect(await at(page)).toBe(`/chat?c=${TEAM}`);
      await expect(box).toBeVisible();
      await page.goBack();
      await expect(page.locator('[data-chat-screen]')).toHaveCount(0);
      expect(await at(page)).toBe('/chat');
      await expect(page.locator('[data-slot="phone-tab-bar"]')).toBeVisible();
      expect(await list.evaluate((el) => el.scrollTop), 'the list is where it was left').toBe(60);
      await page.goBack();
      await expect(page).toHaveURL(/\/dashboard/);
    });
  }

  test('a notification opens the conversation, and Back shows the list, also after a reload', async ({ page }) => {
    await serve(page, EN);
    await page.goto(`/chat?c=${TEAM}`);
    await expect(page.locator('[data-chat-screen="still"] textarea')).toBeVisible();
    await page.reload();
    await expect(page.locator('[data-chat-screen="still"] textarea')).toBeVisible();
    await page.getByRole('button', { name: EN.back }).click();
    await expect(page.locator('[data-chat-screen]')).toHaveCount(0);
    expect(await at(page)).toBe('/chat');
    await expect(page.getByText(EN.names.ibrahim).first()).toBeVisible();
  });

  test('the message box stands on the keyboard', async ({ page }) => {
    await serve(page, EN);
    await page.goto(`/chat?c=${TEAM}`);
    const box = page.locator('[data-chat-screen="still"] textarea');
    // Two lines, and the keyboard at the same moment: both take room from the messages.
    await box.fill(EN.draft);
    await page.setViewportSize(OVER_KEYBOARD);
    await expect.poll(async () => { const b = (await box.boundingBox())!; return OVER_KEYBOARD.height - b.y - b.height; }).toBeLessThan(80);
    await page.waitForTimeout(500);
    await expect(page.locator('[data-chat-screen="still"]').getByText(EN.lines[5])).toBeInViewport({ ratio: 1 });
    await expect(page.getByRole('button', { name: 'Jump to latest' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: EN.back })).toBeInViewport();
  });
});

test.describe('Chat on a phone, pictures @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.afterEach(({ page }) => language(page, 'en'));

  for (const theme of ['light', 'dark'] as const) {
    test.describe(theme, () => {
      test.use({ ...PHONE, deviceScaleFactor: 2, colorScheme: theme });
      for (const code of ['en', 'ar'] as const) {
        test(code, async ({ page }, testInfo) => {
          const words = code === 'en' ? EN : AR;
          const shot = (name: string) => picture(page, testInfo, `chat-${code}-${theme}-${name}`);
          await language(page, code);
          await serve(page, words);
          await page.goto('/chat');
          await expect(page.getByText(words.names.ibrahim).first()).toBeVisible();
          // The app's own words can arrive after the chats do.
          await expect(page.locator('[data-testid="phone-tab-chat"]')).toContainText(code === 'en' ? 'Chat' : 'المحادثات');
          await expect(page.locator('[data-chat-phone]')).toContainText(code === 'en' ? 'All chats' : 'كل المحادثات');
          await shot('1-list');
          await page.goto(`/chat?c=${TEAM}`);
          const box = page.locator('[data-chat-screen="still"] textarea');
          await expect(box).toBeVisible();
          await page.waitForTimeout(600);
          await shot('2-conversation');
          await box.fill(words.draft);
          await page.setViewportSize(OVER_KEYBOARD);
          await page.waitForTimeout(600);
          await shot('3-keyboard');
          await page.setViewportSize(PHONE.viewport);
          await page.goto(`/chat?c=${TEAM}&t=${ROOT}`);
          await expect(page.getByText(words.replies4[3])).toBeVisible();
          await page.waitForTimeout(600);
          await shot('4-thread');
          await page.goto(`/chat?c=${TEAM}&pane=details`);
          await expect(page.locator('[data-chat-pane="still"]')).toBeVisible();
          await page.waitForTimeout(600);
          await shot('5-details');
        });
      }
    });
  }

  test('in a window of its own, as the installed app has', async ({ baseURL }, testInfo) => {
    const cookies = (JSON.parse(readFileSync(adminStatePath, 'utf8')) as { cookies: Parameters<Awaited<ReturnType<typeof chromium.launchPersistentContext>>['addCookies']>[0] }).cookies;
    // Emulating a phone's browser (isMobile) would take the window's own mode away.
    const app = await chromium.launchPersistentContext(mkdtempSync(join(tmpdir(), 'chat-app-')), { channel: 'chrome', headless: true, args: [`--app=${baseURL}/login`], viewport: PHONE.viewport, hasTouch: true, baseURL });
    try {
      await app.addCookies(cookies);
      const page = app.pages()[0] ?? (await app.waitForEvent('page'));
      await serve(page, EN);
      await page.goto('/chat');
      expect(await page.evaluate(() => matchMedia('(display-mode: standalone)').matches), 'a window of its own').toBe(true);
      await page.locator('[data-chat-phone] nav li > button').first().click();
      await expect(page.locator('[data-chat-screen="still"] textarea')).toBeVisible();
      await picture(page, testInfo, 'chat-installed-conversation');
      await page.goBack();
      await expect(page.locator('[data-chat-screen]')).toHaveCount(0);
      expect(await at(page)).toBe('/chat');
      await picture(page, testInfo, 'chat-installed-list');
    } finally {
      await app.close();
    }
  });
});
