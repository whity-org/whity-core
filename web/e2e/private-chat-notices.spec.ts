import { test, expect, type Page } from '@playwright/test';

/**
 * WHIT-1746: what one private chat tells a person, chosen from the bell in it,
 * for a learner and for a coach in Chat. The page is the real app; the chats
 * are answered here, because no plugin in this app supplies a list. The
 * pictures are attached to the report.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const WORDS = {
  en: { bell: 'Notifications', nothing: 'Nothing', summary: 'One summary a day, at 18:00', staffNow: 'What the staff write; the rest once a day, at 18:00' },
  ar: { bell: 'الإشعارات', nothing: 'لا شيء', summary: 'ملخص واحد في اليوم، الساعة 18:00', staffNow: 'ما يكتبه الفريق؛ والباقي مرة في اليوم، الساعة 18:00' },
} as const;

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

/** Answers the calls of private chats: one group in which everyone writes. */
async function serve(page: Page, role: 'manager' | 'person', chosen: string[]) {
  const group = { id: 4, type: 'group', name: { en: 'Class 4B', ar: 'الصف 4ب' }, my_role: role, can_write: true, why_not: null, unread: 0, last_message_at: '2026-12-22T09:00:00Z' };
  const line = (id: number, name: string, by: string, body: string) => ({
    id, kind: 'message', event: null, body, author: { profile_id: id, name, role: by }, mine: false, can_edit: false, can_delete: role === 'manager', can_report: true, files: [], edited_at: null, removed: null, created_at: `2026-12-22T09:0${id}:00Z`,
  });
  const lines = [line(1, 'Carla Coach', 'manager', 'Please bring page 12 tomorrow.'), line(2, 'Lina Learner', 'person', 'Is it the blue book?'), line(3, 'Nour Learner', 'person', 'Yes, the blue one.')];
  await page.route(
    (url) => url.pathname.startsWith('/api/v1/me/private-chats'),
    (route) => {
      const path = new URL(route.request().url()).pathname.slice('/api/v1/me/private-chats'.length);
      const answers: Record<string, unknown> = {
        '': { on: true, groups: [group], lists: [], labels: { section: null, people: null } },
        '/contacts': { staff: [], lists: [] },
        '/4/messages': lines,
        '/4': {
          ...group,
          managers: [{ profile_id: 1, name: 'Carla Coach' }],
          people_count: 24,
          settings: { everyone_writes: true, reply_privately: true, show_names: true, files: true },
          paused_until: null,
          ends_on: null,
          stopped_until: null,
          notify: chosen.at(-1) ?? 'usual',
        },
      };
      if (path === '/4/notify') chosen.push((route.request().postDataJSON() as { level: string }).level);
      return route.fulfill({ json: { data: answers[path] ?? [] } });
    }
  );
}

test.describe('What a private chat tells somebody', () => {
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    for (const [device, size] of [
      ['phone', { width: 390, height: 844 }],
      ['computer', { width: 1280, height: 800 }],
    ] as const) {
      for (const [who, role, path] of [
        ['learner', 'person', '/private-chats?c=4'],
        ['coach', 'manager', '/chat?p=4'],
      ] as const) {
        test(`${who} on a ${device} (${language})`, async ({ page }, testInfo) => {
          const words = WORDS[language];
          const shot = async (name: string) => {
            await testInfo.attach(`${who}-${device}-${language}-${name}`, { body: await page.screenshot({ animations: 'disabled' }), contentType: 'image/png' });
            expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);
          };
          const chosen: string[] = [];
          await page.setViewportSize(size);
          await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
          await serve(page, role, chosen);

          await page.goto(path);
          await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
          const thread = page.getByTestId('private-thread');
          await expect(thread).toContainText('Is it the blue book?');
          await expect(thread.getByRole('textbox')).toBeInViewport();
          if (device === 'phone') {
            const people = thread.getByTestId('private-thread-people');
            await expect(people).toContainText('24');
            expect(await people.evaluate((el) => el.scrollWidth - el.clientWidth), 'the number of people is not cut').toBeLessThanOrEqual(0);
          }
          await shot('1-chat');

          await thread.getByRole('button', { name: words.bell }).click();
          await expect(page.getByRole('menuitemradio', { name: role === 'person' ? words.staffNow : words.summary })).toBeChecked();
          await expect(page.getByRole('menuitemradio', { name: words.nothing })).toBeInViewport();
          await shot('2-bell');

          await page.getByRole('menuitemradio', { name: words.nothing }).click();
          await expect.poll(() => chosen).toEqual(['nothing']);
          await thread.getByRole('button', { name: words.bell }).click();
          await expect(page.getByRole('menuitemradio', { name: words.nothing })).toBeChecked();
        });
      }
    }
  }
});
