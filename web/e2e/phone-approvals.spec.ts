import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, answer, speak, still, whole, type Language } from './support/phone';
import { sampleProposal } from './support/sample-inbox';

/**
 * WHIT-2299: a list an AI app asked for, whose items carry long links and
 * 36-character ids, stays inside a small phone everywhere it is shown. The page's
 * card clips what is too wide, so the page itself never scrolls sideways: this
 * looks at the words, not at the page's width.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const LINK = 'https://example.com/northwind/plans/2027/opening-hours-0123456';
const ID = '7f3c1a52-9b0e-4d66-8a21-5c0de94b7e13';
const LONG = {
  en: 'Go through the plan for the second branch with the team, write down what is missing, and say who does what before the end of the month. Keep the old opening hours until everybody has seen the new ones.',
  ar: 'راجع خطة الفرع الثاني مع الفريق، واكتب ما ينقصها، وحدد من يقوم بكل عمل قبل نهاية الشهر. أبقِ ساعات العمل القديمة إلى أن يرى الجميع الجديدة.',
};
const NOW = new Date().toISOString().slice(0, 19).replace('T', ' ');

const list = (id: number, language: Language, more: object = {}) =>
  sampleProposal(id, 12, {
    tool: 'create_task', tier: 2, permissions: ['tasks:write'], undoWindowSeconds: null,
    summary: 'Create a task in a project. Write the detail so that somebody else can do it × 11',
    toolInfo: { plainName: 'Create a task in a project', plainNameAr: 'إنشاء مهمة في مشروع' },
    items: Array.from({ length: 11 }, (_, i) => ({
      item: i + 1, name: null, diff: null, status: 'waiting', message: null,
      arguments: { project_id: ID, link: LINK, detail: `${LONG[language]} ${LINK}`, [`note_${ID.replaceAll('-', '_')}`]: ID },
    })),
    ...more,
  });
/** One request, with long values before and after. */
const one = (id: number, language: Language, more: object = {}) =>
  sampleProposal(id, 5, {
    tool: 'patch_api_contacts_id', summary: 'Change a contact', subject: `${LINK} · Northwind`, permissions: ['contacts:write'],
    toolInfo: { plainName: 'Change a contact', plainNameAr: 'تعديل جهة اتصال' }, arguments: { id: 5, website: LINK, notes: ID },
    diff: [{ field: 'website', before: LINK, after: `${LINK}/${ID}` }, { field: 'notes', before: LONG[language], after: ID }], ...more,
  });

/**
 * The words and buttons that stand outside the screen, or outside a part that cuts them off.
 * A part that scrolls cuts them off too: a page or a chat that scrolls up and down says it
 * scrolls sideways as well. Only tables and strips of tabs are meant to.
 */
const cutOff = (page: Page) =>
  page.evaluate(() => {
    const found: string[] = [];
    const walker = document.createTreeWalker(document.querySelector('main')!, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const holder = node.parentElement!;
      if (!node.textContent?.trim() || !holder.checkVisibility({ visibilityProperty: true }) || holder.closest('.sr-only, [aria-hidden="true"], script, style')) continue;
      let left = 0;
      let right = window.innerWidth;
      let skip = false;
      for (let part: Element | null = holder; part; part = part.parentElement) {
        const style = getComputedStyle(part);
        const sideways = ['auto', 'scroll'].includes(style.overflowX) && (part.matches('[role="tablist"]') || part.querySelector(':scope > table, :scope > [role="tablist"]') !== null);
        if (style.textOverflow === 'ellipsis' || sideways) skip = true;
        if (style.overflowX !== 'visible') {
          const box = part.getBoundingClientRect();
          left = Math.max(left, box.left);
          right = Math.min(right, box.right);
        }
      }
      if (skip) continue;
      const words = document.createRange();
      words.selectNodeContents(node);
      if ([...words.getClientRects()].some((box) => box.width > 1 && (box.left < left - 1 || box.right > right + 1))) found.push(node.textContent.trim().slice(0, 60));
    }
    return found;
  });

/** Approvals, one at a time, then the list, then what was decided. */
async function approvals(page: Page, language: Language, seen: (name: string) => Promise<void>) {
  await answer(page, {
    'me/agent-proposals': [
      list(1, language),
      one(2, language),
      list(3, language, { status: 'approved', decidedAt: NOW, createdAt: NOW, items: (list(3, language).items as object[]).map((item) => ({ ...item, status: 'refused', message: `${LINK}/${ID}` })) }),
      one(4, language, { status: 'declined', decidedAt: NOW, createdAt: NOW }),
    ],
  });
  await page.goto('/admin/approvals');
  const card = page.locator('[data-slot="action-proposal"]');
  await expect(card.getByRole('checkbox')).toHaveCount(11);
  await seen('card');
  const approve = card.getByRole('button', { name: /11/ }).last();
  await approve.scrollIntoViewIfNeeded();
  await seen('card-end');
  await approve.click({ trial: true });
  await card.locator('footer').getByRole('button').first().click({ trial: true });

  await page.evaluate(() => window.scrollTo(0, 0));
  await page.locator('[data-slot="approval-queue"]').getByRole('button').nth(1).click();
  await expect(card.getByRole('checkbox')).toHaveCount(0);
  await seen('one');

  await page.getByTestId('approvals-view').click();
  await page.getByRole('menuitemradio').last().click();
  await expect(page.locator('[data-slot="data-table"]').first()).toBeVisible();
  await seen('list');

  await page.getByRole('tab').nth(1).click();
  await page.getByTestId('decided-3').getByRole('button').last().click();
  await expect(page.getByTestId('decided-3').getByRole('listitem')).toHaveCount(11);
  await seen('decided');
  await page.getByRole('tab').nth(2).click();
  await seen('activity');
}

/** The same requests on Home and in the Inbox. */
async function homeAndInbox(page: Page, language: Language, seen: (name: string) => Promise<void>) {
  const rows = [list(1, language), one(2, language)].map((proposal) => ({ key: `proposal:${proposal.id}`, kind: 'proposal', at: NOW, source: 'agent_proposals', proposal }));
  await answer(page, {
    'me/agent-proposals': [list(1, language), one(2, language)],
    'me/waiting': whole({ data: rows, counts: { inbox: 0, proposals: 2, questions: 0, total: 2 }, types: [{ key: 'agent_proposals', label: 'Agents', count: 2 }], next_cursor: null, unavailable: [], truncated: [] }),
  });
  await page.goto('/dashboard');
  await expect(page.locator('main').getByText('Northwind').first()).toBeVisible();
  await page.locator('main').getByText('Northwind').first().scrollIntoViewIfNeeded();
  await seen('home');
  await page.goto('/admin/inbox');
  await expect(page.locator('main').getByText('Northwind').first()).toBeVisible();
  await seen('inbox');
}

/** The same requests in a real chat, whose last lines are made up. */
async function chat(page: Page, language: Language, seen: (name: string) => Promise<void>) {
  const made = await page.request.post('/api/v1/chat/chats', { data: { type: 'group', title: 'Northwind', people: [] }, headers: HEADERS });
  expect(made.ok(), await made.text()).toBe(true);
  const id = ((await made.json()) as { data: { id: number } }).data.id;
  const amro = { id: 1, name: 'Amro Saleh' };
  const requests = [list(1, language), one(2, language)];
  const lines = requests.map((request, i) => ({
    id: 900_001 + i, chat_id: id, kind: 'proposal', body: request.summary, author: { type: 'agent', agent_id: 1, name: 'Sales agent', works_for: amro }, mentions: [], status: 'posted', waiting_for: null,
    can_decide: false, event: null, created_at: new Date().toISOString(), reply_to: null, thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null,
    pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false,
    proposal: { id: request.id, tool: request.tool, summary: request.summary, status: 'waiting', waiting_for: amro, can_decide: true, expires_at: null },
  }));
  await page.route((url) => url.pathname === `/api/v1/chat/chats/${id}`, async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { data: { messages: unknown[] } };
    await route.fulfill({ response, json: { ...body, data: { ...body.data, messages: [...body.data.messages, ...lines] } } });
  });
  await page.route((url) => url.pathname === `/api/v1/chat/chats/${id}/read`, (route) => route.fulfill({ json: { data: { ok: true } } }));
  await answer(page, { 'me/agent-proposals': requests });
  await page.goto(`/chat?c=${id}`);
  await expect(page.getByText(LINK).first()).toBeVisible();
  await seen('chat');
}

const PLACES = { approvals, 'home and inbox': homeAndInbox, chat };

test.describe('Long links and ids in a request, on a small phone', () => {
  test.use({ ...PHONE, viewport: { width: 360, height: 740 } });
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [name, visit] of Object.entries(PLACES)) {
    test(`${name}, ${language}`, async ({ page }) => {
      await speak(page, language);
      await visit(page, language, async (where) => {
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        expect(await cutOff(page), `${where}: nothing is cut off`).toEqual([]);
      });
    });
  }
});

test.describe('Long links and ids in a request @pictures', () => {
  test.skip(!PICTURES, 'By hand only.');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const width of [360, 390]) test.describe(`${width}px`, () => {
    test.use({ ...PHONE, viewport: { width, height: width === 360 ? 740 : 844 }, deviceScaleFactor: 2 });
    for (const language of ['en', 'ar'] as const) for (const [name, visit] of Object.entries(PLACES)) {
      test(`${name}, ${language}`, async ({ page }, testInfo) => {
        await speak(page, language);
        await visit(page, language, async (where) => {
          await still(page);
          await picture(page, testInfo, `${where}-${width}-${language}`);
          const cut = await cutOff(page);
          if (cut.length > 0) await testInfo.attach(`cut-off-${where}-${width}-${language}`, { body: JSON.stringify(cut), contentType: 'application/json' });
        });
      });
    }
  });
});
