import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-1856: passing a form on says where it goes, asks first, shows who has it
 * afterwards, and can be changed or taken back until somebody there acts. The app is real; what is on the route is
 * made up here, so nothing depends on what other specs left in the database.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const main = (page: Page) => page.locator('main').first();
const speak = (page: Page, language: 'en' | 'ar') => page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
const ago = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString().slice(0, 19).replace('T', ' ');

const WORDS = {
  en: { send: 'Send to Awss Haddad', confirm: 'Send', ask: 'Ask for an opinion', sent: 'Sent to Awss Haddad, Final decision', back: 'Take it back', done: 'You sent it on', change: 'Change what you sent', save: 'Save the change', askBack: 'Ask Awss Haddad to return it' },
  ar: { send: 'أرسل إلى أوس حداد', confirm: 'إرسال', ask: 'طلب رأي', sent: 'أُرسل إلى أوس حداد، القرار النهائي', back: 'استرجاع', done: 'أرسلته', change: 'تعديل ما أرسلته', save: 'حفظ التعديل', askBack: 'اطلب من أوس حداد إعادته' },
} as const;

type Scene = 'mine' | 'stale' | 'too-late' | 'theirs' | 'invited';

async function showRoute(page: Page, language: 'en' | 'ar', scene: Scene = 'mine'): Promise<void> {
  const L = (en: string, ar: string) => (language === 'ar' ? ar : en);
  const me = ((await (await page.request.get('/api/v1/me')).json()) as { user: { id: number } }).user.id;
  const name = L('Awss Haddad', 'أوس حداد');
  const final = L('Final decision', 'القرار النهائي');
  const first = L('First review', 'المراجعة الأولى');
  const title = L('Training request', 'طلب تدريب');
  let sent = scene === 'too-late';
  let stale = false;
  let note = '';
  let changedAt: string | null = null;
  let askedAt: string | null = null;
  const sender = L('Ibrahim Mansour', 'إبراهيم منصور');
  const trail: Record<string, unknown>[] = [
    { id: 1, action: 'issued', actor_profile_id: 901, note: null, verdict: null, to_author: false, occurred_at: ago(300) },
  ];
  const step = (id: number, position: number, label: string, more = {}) => ({
    id, position, rule_kind: 'role', rule_config: { role_id: 3 }, label, decision: false, decision_quorum: null, satisfied_by: 'act', rejection_count: 0, inputs: [], opinion_role_id: null, first_act_closes: false, ...more,
  });
  const item = (id: number, over: Record<string, unknown>) => ({
    id, document_id: null, route_id: 5, step_id: 11, profile_id: me, role: 'step', ou_id: null, parent_recipient_id: null, created_by_event_id: 1, closed_by_event_id: null, open: true, closed_by_delivery: false, created_at: ago(300), ...over,
  });
  const now = () =>
    sent
      ? { state: 'waiting', stage: final, position: 2, people: [name], more: 0, since: ago(0), outcome: null }
      : { state: 'waiting', stage: first, position: 1, people: [L('You', 'أنت')], more: 0, since: ago(300), outcome: null };
  const opinions = {
    can_ask: !sent, default_days: 7, undecided: 0, note: '',
    nobody: scene === 'invited' ? { reason: 'invited', role: L('Reviewer', 'مراجع'), invited: 2, invited_people: ['ahmad@example.test', 'emad@example.test'] } : null,
    reviewers: scene === 'invited' ? [] : [{ profile_id: 903, name: L('Ahmad Khalil', 'أحمد خليل') }, { profile_id: 904, name: L('Emad Nasser', 'عماد ناصر') }],
    opinions: [],
  };

  await page.route((url) => /^\/api\/v1\/routes(\/5\/(where|opinions|actions))?$/.test(url.pathname), (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path.endsWith('/where')) {
      return route.fulfill({
        json: {
          data: {
            next: sent ? null : { stage: final, position: 2, asks: 'decide', people: [{ profile_id: 902, name }], total: 1, told: 0, leaves_out: [], final_document: false, problem: null },
            return_to: null,
            now: now(),
            take_back: !sent
              ? null
              : scene === 'too-late'
                ? { can: false, event_id: 2, sent_at: ago(200), reason: 'acted', by: name, at: ago(20) }
                : { can: true, event_id: 2, sent_at: ago(0), reason: null, by: null, at: null },
            sent: sent && scene !== 'too-late' ? { step_id: 11, note, values: {}, changed_at: changedAt, can_change: true } : null,
            changed: scene === 'theirs' || stale ? { by: sender, at: ago(30), note: { before: L('The dates are open.', 'المواعيد غير محددة.'), after: L('The dates are agreed.', 'اتفقنا على المواعيد.') }, values: [] } : null,
            return_asked: scene === 'theirs' ? { by: sender, at: ago(10), mine: false } : askedAt === null ? null : { by: sender, at: askedAt, mine: true },
            can_ask_return: scene === 'too-late' && askedAt === null,
          },
        },
      });
    }
    if (path.endsWith('/opinions')) return route.fulfill({ json: { data: opinions } });
    if (path.endsWith('/actions')) {
      const body = route.request().postDataJSON() as { action: string; note?: string; seen?: number };
      const action = body.action;
      // Changed while the page was open: refused once, and right after looking.
      if (scene === 'stale' && body.seen === 1) {
        stale = true;
        return route.fulfill({ status: 409, json: { error: 'This was changed at 24 Dec 2026, 10:00 (UTC). Look at it first.', changed_at: ago(30) } });
      }
      if (action === 'return_asked') askedAt = ago(0);
      else sent = action !== 'taken_back';
      if (action === 'changed') changedAt = ago(0);
      if (action === 'changed' || action === 'forwarded') note = body.note ?? '';
      trail.push({ id: trail.length + 1, action, actor_profile_id: me, note: body.note ?? null, verdict: null, to_author: false, occurred_at: ago(0) });
      return route.fulfill({ status: 201, json: { data: trail.at(-1), resolved: 1, delivered: 1, decided: null } });
    }
    return route.fulfill({
      json: {
        data: {
          subject: {
            type: 'form_submission', id: 14, title, document_id: null, version: 1, can_send_back: true,
            form: {
              fields: [
                { field_key: 'course', field_type: 'text', label: L('What do you want to learn?', 'ماذا تريد أن تتعلم؟') },
                { field_key: 'days', field_type: 'text', label: L('How many days?', 'كم يومًا؟') },
              ],
              files: [],
              data: { course: L('Baking bread without yeast', 'خَبز الخبز بلا خميرة'), days: '3' },
            },
          },
          routes: [{
            id: 5, document_id: null, title, created_by: 901, created_at: ago(300), default_quorum: 'all', edges: [], values: [], state: stale ? 2 : 1, can_send_back: true, finalisation: null,
            steps: [step(11, 1, first, { opinion_role_id: 8, opinion_days: 7, first_act_closes: true }), step(12, 2, final, { decision: true })],
            recipients: sent ? [item(1, { open: false, closed_by_event_id: 2 }), item(2, { step_id: 12, profile_id: 902, parent_recipient_id: 1, created_by_event_id: 2 })] : [item(1, {})],
            changes: { seen_version: null, current_version: 1, changes: [] }, trail,
          }],
          people: { [String(me)]: L('Ibrahim Mansour', 'إبراهيم منصور'), 901: L('Sara Haddad', 'سارة حداد'), 902: name },
          my_opinions: [],
        },
      },
    });
  });

  // The same one, as a line in what the reader dealt with.
  await page.route((url) => url.pathname === '/api/v1/me/waiting', (route) => {
    const q = new URL(route.request().url()).searchParams;
    const rows = q.get('state') === 'done' && sent
      ? [{
          key: 'document_routing:1', kind: 'inbox', at: ago(0), source: 'document_routing',
          item: {
            id: '1', title, subtitle: null, timestamp: ago(0), status: 'done', resource_type: 'form_submission', resource_id: '14', sender: { kind: 'person', profile_id: 901, name: L('Sara Haddad', 'سارة حداد') },
            meta: { route_id: 5, step_id: 11, document_id: null, subject_type: 'form_submission', subject_id: 14, open: false, arrived_by: 'issued', decision: false, document_withdrawn: false, now: now(), sent_on: true, can_take_back: true },
          },
        }]
      : [];
    return route.fulfill({ json: { data: rows, counts: { inbox: rows.length, proposals: 0, total: rows.length }, types: [], next_cursor: null, unavailable: [], truncated: [] } });
  });
}

const open = (page: Page) => page.goto('/admin/routes/form_submission/14');
const button = (page: Page, name: string) => main(page).getByRole('button', { name, exact: true });

test.describe('Passing a form on', () => {
  test('says where it goes, asks first, and can be taken back from its page and from Done', async ({ page }) => {
    await showRoute(page, 'en');
    await open(page);
    const words = WORDS.en;

    await button(page, words.send).click();
    const dialog = page.getByRole('dialog', { name: words.send });
    await expect(dialog).toContainText('Awss Haddad');
    await expect(dialog).toContainText('They approve or reject it.');
    await expect(dialog).toContainText('You haven’t asked anybody for an opinion.');
    await dialog.getByRole('button', { name: words.ask }).click();
    await expect(page.getByRole('dialog', { name: words.ask })).toBeVisible();
    await page.keyboard.press('Escape');

    await button(page, words.send).click();
    await dialog.getByRole('button', { name: words.confirm, exact: true }).click();
    const line = main(page).locator('[data-slot="route-where"]');
    await expect(line).toContainText(words.sent);

    await page.goto('/admin/inbox?tab=done');
    const row = main(page).locator('[data-row]').first();
    await expect(row).toContainText('With Awss Haddad, Final decision');
    await row.getByRole('button', { name: /^Take it back/ }).click();
    await expect(page.getByText('It is back with you.')).toBeVisible();

    await open(page);
    await expect(button(page, words.send)).toBeEnabled();
    await expect(main(page)).toContainText('Taken back');
  });

  test('the sender can change their note, and it stays changed', async ({ page }) => {
    await showRoute(page, 'en');
    await open(page);
    await button(page, WORDS.en.send).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Send', exact: true }).click();
    await button(page, WORDS.en.change).click();
    const dialog = page.getByRole('dialog', { name: WORDS.en.change });
    await expect(dialog.getByRole('button', { name: WORDS.en.save })).toBeDisabled();
    await dialog.getByLabel('Your note').fill('The dates are agreed.');
    await dialog.getByRole('button', { name: WORDS.en.save }).click();
    await expect(dialog).toBeHidden();
    await expect(main(page).locator('[data-slot="route-where"]')).toContainText('You changed it at');
    await expect(main(page)).toContainText('Changed what they sent');
  });

  test('a page left open shows what changed before anything is decided, and keeps the note', async ({ page }) => {
    await showRoute(page, 'en', 'stale');
    await open(page);
    const note = main(page).getByRole('textbox').first();
    await note.fill('Ready to go.');
    await button(page, WORDS.en.send).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Send', exact: true }).click();
    await expect(main(page).locator('[data-slot="route-act-refusal"]')).toContainText('Look at it first.');
    const news = main(page).locator('[data-slot="route-news"]');
    await expect(news.locator('del')).toHaveText('The dates are open.');
    await expect(news.locator('ins')).toHaveText('The dates are agreed.');
    await expect(note).toHaveValue('Ready to go.');

    await button(page, WORDS.en.send).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Send', exact: true }).click();
    await expect(main(page).locator('[data-slot="route-where"]')).toContainText(WORDS.en.sent);
  });

  test('once somebody has worked on it, the sender asks for it back, once', async ({ page }) => {
    await showRoute(page, 'en', 'too-late');
    await open(page);
    await expect(button(page, WORDS.en.change)).toHaveCount(0);
    await button(page, WORDS.en.askBack).click();
    await expect(main(page).locator('[data-slot="route-where"]')).toContainText('You asked for it back at');
    await expect(button(page, WORDS.en.askBack)).toHaveCount(0);
  });

  for (const width of [320, 390]) test.describe(`on a ${width}px phone`, () => {
    test.use({ viewport: { width, height: 780 }, hasTouch: true, isMobile: true });
    test('fits, with buttons big enough to press', async ({ page }) => {
      await showRoute(page, 'en');
      await open(page);
      for (const name of [WORDS.en.send, 'Send back for changes']) {
        const box = await button(page, name).boundingBox();
        expect(box?.height ?? 0).toBeGreaterThanOrEqual(name === WORDS.en.send ? 48 : 40);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    });
  });
});

test.describe('Pictures of passing a form on', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [device, theme, use] of [
    ['phone', 'light', { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }],
    ['phone', 'dark', { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }],
    ['computer', 'light', { viewport: { width: 1280, height: 900 } }],
    ['computer', 'dark', { viewport: { width: 1280, height: 900 } }],
  ] as const) test.describe(`${device} ${theme}`, () => {
    test.use({ ...use, colorScheme: theme, deviceScaleFactor: 2 });
    test(language, async ({ page }, testInfo) => {
      const words = WORDS[language];
      const shot = (name: string) => picture(page, testInfo, `send-${device}-${theme}-${language}-${name}`);
      await showRoute(page, language);
      await speak(page, language);
      await open(page);
      const send = button(page, words.send);
      await expect(send).toBeVisible();
      await send.scrollIntoViewIfNeeded();
      await shot('1-before');
      await send.click();
      const dialog = page.getByRole('dialog');
      await expect(dialog).toBeVisible();
      await shot('2-confirm');
      await dialog.getByRole('button', { name: words.confirm, exact: true }).click();
      const line = main(page).locator('[data-slot="route-where"]');
      await expect(line).toContainText(words.sent);
      await line.scrollIntoViewIfNeeded();
      await shot('3-after');
      await page.goto('/admin/inbox?tab=done');
      await expect(main(page).locator('[data-row]').first()).toContainText(words.done);
      await shot('4-done');

      await open(page);
      await button(page, words.change).click();
      await dialog.getByRole('textbox').fill(language === 'ar' ? 'اتفقنا على المواعيد.' : 'The dates are agreed.');
      await shot('5-change');
      await dialog.getByRole('button', { name: words.save }).click();
      await expect(dialog).toBeHidden();
      await line.scrollIntoViewIfNeeded();
      await shot('6-changed');
      for (const [scene, slot] of [['too-late', 'route-where'], ['theirs', 'route-news'], ['invited', 'route-opinions']] as const) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await showRoute(page, language, scene);
        await open(page);
        const part = main(page).locator(`[data-slot="${slot}"]`).first();
        await expect(part).toBeVisible();
        await part.scrollIntoViewIfNeeded();
        await shot(`7-${scene}`);
      }
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await showRoute(page, language, 'stale');
      await open(page);
      await main(page).getByRole('textbox').first().fill(language === 'ar' ? 'جاهز للإرسال.' : 'Ready to go.');
      await send.click();
      await dialog.getByRole('button', { name: words.confirm, exact: true }).click();
      const news = main(page).locator('[data-slot="route-news"]');
      await expect(news).toBeVisible();
      await news.scrollIntoViewIfNeeded();
      await shot('8-stale');
    });
  });
});
