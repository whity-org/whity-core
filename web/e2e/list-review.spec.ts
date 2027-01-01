import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, answer, cutOff, speak, still, withLargerText, type Language } from './support/phone';
import { sampleProposal } from './support/sample-inbox';

/**
 * WHIT-2294: a list an AI app asks for is one sentence and the facts first, then
 * one item at a time, then a check with Approve. The requests are made up here (an
 * app has to ask for one); everything around them is the real app.
 */

const LINK = 'https://example.com/northwind/plans/2027/opening-hours-0123456';
const ID = '7f3c1a52-9b0e-4d66-8a21-5c0de94b7e13';
const W = {
  en: { go: 'Go through them', short: 'See the short list', keep: 'Keep', out: 'Leave out', read: 'Read all of it', on: /^Go on: 1 of 11/, onAfter: /^Go on: 9 of 11/, eleven: 'Add 11 tasks to “Shop opening”', changed: 'Changed since you chose' },
  ar: { go: 'مراجعتها واحدًا واحدًا', short: 'عرض القائمة المختصرة', keep: 'إبقاء', out: 'استبعاد', read: 'قراءته كاملًا', on: /^متابعة: اخترت 1 من 11/, onAfter: /^متابعة: اخترت 9 من 11/, eleven: 'إضافة 11 مهمة إلى «Shop opening»', changed: 'تغيّر بعد اختيارك' },
};
const TASKS = {
  en: [
    ['Order the shop sign', 'The printer needs ten days. Ask Northwind for a sign, 2 metres wide, with the new logo. Compare the price with last year and agree on the delivery day before paying. Write down who will hang it, and ask the neighbours whether the ladder can stand in front of their door that morning.', 'high'],
    ['Count the plates and cups', 'The order depends on it. Count what is in the store room and write down what is broken.', 'high'],
    ['Choose the opening music', 'Nice to have. Pick two hours of quiet music and check the licence.', 'low'],
    ['Print the price list', 'Print 20 copies on thick paper after the prices are agreed.', 'medium'],
    ['Invite the neighbours', 'Write a short invitation and show it to Amro Saleh first.', 'medium'],
  ],
  ar: [
    ['طلب لافتة المحل', 'تحتاج المطبعة إلى عشرة أيام. اطلب لافتة بعرض مترين وعليها الشعار الجديد، وقارن السعر بسعر العام الماضي، واتفق على يوم التسليم قبل الدفع. اكتب من سيعلّقها، واسأل الجيران إن كان يمكن وضع السلم أمام بابهم في ذلك الصباح، ثم أخبر الفريق بالموعد وبمن سيكون في المحل لاستلامها، واحتفظ بالفاتورة مع أوراق الافتتاح.', 'high'],
    ['عدّ الأطباق والأكواب', 'يعتمد الطلب على ذلك. عُدّ ما في المخزن واكتب ما هو مكسور.', 'high'],
    ['اختيار موسيقى الافتتاح', 'أمر مستحسن. اختر ساعتين من الموسيقى الهادئة وتحقق من الترخيص.', 'low'],
    ['طباعة قائمة الأسعار', 'اطبع 20 نسخة على ورق سميك بعد الاتفاق على الأسعار.', 'medium'],
    ['دعوة الجيران', 'اكتب دعوة قصيرة واعرضها على Amro Saleh أولًا.', 'medium'],
  ],
};

type Fact = { money?: string; message?: string; deletes?: string; fingerprint?: string };

/** What the server answers for a list of new tasks. */
function tasks(language: Language, count: number, over: (item: number) => Fact = () => ({}), hard = false) {
  const rows = Array.from({ length: count }, (_, i) => TASKS[language][i % 5]);
  const name = (i: number) => (hard ? `${rows[i][0]} ${i + 1} ${LINK}` : rows[i][0]);
  return sampleProposal(1, 10, {
    agent: { name: 'Office assistant', nameAr: 'مساعد المكتب' },
    tool: 'taskaat_create_task', tier: 2, permissions: ['tasks:write'], undoWindowSeconds: null, summary: `Create a task in Taskaat × ${count}`, fingerprint: 'whole',
    toolInfo: {
      plainName: 'Create a task in Taskaat', plainNameAr: 'إنشاء مهمة في Taskaat', named: true, area: { id: 'taskaat', title: 'Tasks', titleAr: 'المهام' }, agentAccess: 'proposes', readOnly: false, undoWindowSeconds: null,
      counted: { en: { one: 'Add {n} task', other: 'Add {n} tasks' }, ar: { one: 'إضافة مهمة واحدة', two: 'إضافة مهمتين', few: 'إضافة {n} مهام', other: 'إضافة {n} مهمة' } },
    },
    items: rows.map(([, detail, priority], i) => ({
      item: i + 1, name: name(i), status: 'waiting', message: null, links: [],
      arguments: { project_id: 'SHOP', text: name(i), detail: hard ? `${detail} ${LINK} ${ID} ${LINK} ${ID}` : detail, priority },
      diff: [{ label: 'title', after: name(i) }, { label: 'project', after: 'Shop opening' }],
    })),
    listFacts: {
      place: 'Shop opening',
      items: rows.map(([, , priority], i) => ({ item: i + 1, money: 'no', message: 'unknown', deletes: 'no', highPriority: priority === 'high', fingerprint: `f${i + 1}`, ...over(i + 1) })),
    },
  });
}

/** Ordinary changes: nothing to warn about, and each can be undone. */
function tags(language: Language) {
  const names = language === 'ar' ? ['مورّد', 'جملة', 'موسمي', 'جديد', 'مميّز'] : ['Supplier', 'Wholesale', 'Seasonal', 'New', 'Favourite'];
  return sampleProposal(2, 4, {
    agent: { name: 'Office assistant', nameAr: 'مساعد المكتب' }, tool: 'post_api_tags', permissions: ['tags:write'], undoWindowSeconds: 86400, summary: 'Add a tag × 5', fingerprint: 'tags',
    toolInfo: { plainName: 'Add a tag', plainNameAr: 'إضافة وسم', named: true, area: { id: 'core.tags', title: 'Tags', titleAr: 'الوسوم' }, agentAccess: 'can', readOnly: false, undoWindowSeconds: 86400, counted: null },
    items: names.map((name, i) => ({ item: i + 1, name, status: 'waiting', message: null, links: [], arguments: { name }, diff: [{ label: 'name', after: name }] })),
    listFacts: { place: null, items: names.map((_, i) => ({ item: i + 1, money: 'no', message: 'no', deletes: 'no', highPriority: false, fingerprint: `t${i}` })) },
  });
}

const review = (page: Page) => page.locator('[data-slot="list-review"]');
const press = (page: Page, name: string | RegExp) => review(page).getByRole('button', { name, exact: true }).click();

async function open(page: Page, proposal: object) {
  await answer(page, { 'me/agent-proposals': [proposal] });
  await page.goto('/admin/approvals');
  await expect(review(page).getByRole('heading')).toBeVisible();
}

test.describe('A list an AI app asks for, on a small phone', () => {
  test.use({ ...PHONE, viewport: { width: 360, height: 740 } });
  test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => sessionStorage.getItem('begun') ?? (sessionStorage.setItem('begun', '1'), Object.keys(localStorage).filter((k) => k.startsWith('whity:list-review:')).forEach((k) => localStorage.removeItem(k))));
  });
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) {
    test(`eleven items with a hidden risk, stopped halfway, one changed, ${language}`, async ({ page }) => {
      const w = W[language];
      await speak(page, language);
      const risky = (item: number): Fact => (item === 9 ? { money: 'yes' } : {});
      await open(page, tasks(language, 11, risky, true));
      const fits = async (where: string) => {
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        expect(await cutOff(page), `${where}: nothing is cut off`).toEqual([]);
      };

      await expect(review(page).getByRole('heading')).toHaveText(w.eleven);
      await expect(review(page).getByRole('listitem').filter({ hasText: `${TASKS[language][3][0]} 9` })).toBeVisible();
      await fits('first screen');

      // Nothing here can be approved from the short list before it was opened.
      await press(page, w.short);
      await expect(review(page).getByRole('checkbox', { disabled: true })).toHaveCount(11);
      await fits('short list');

      await page.reload();
      await press(page, w.go);
      await expect(review(page).getByRole('button', { name: w.keep, exact: true })).toBeDisabled();
      await fits('item');
      await press(page, w.read);
      await fits('all of an item');
      await press(page, w.keep);

      // Stopped after one, and opened again.
      await page.reload();
      await press(page, w.on);
      for (let item = 2; item <= 11; item += 1) {
        await expect(review(page).getByRole('heading')).toContainText(` ${item} ${LINK}`);
        await press(page, w.read);
        await press(page, item === 2 ? w.out : w.keep);
      }
      await expect(review(page).getByRole('checkbox', { checked: true })).toHaveCount(10);
      await fits('last check');

      // Two of them changed since.
      await answer(page, { 'me/agent-proposals': [tasks(language, 11, (item) => ({ ...risky(item), ...(item === 5 || item === 9 ? { fingerprint: 'other' } : {}) }), true)] });
      await page.reload();
      await expect(review(page).getByRole('status')).toContainText(w.changed);
      await fits('changed');
      await press(page, w.onAfter);
      for (const item of [5, 9]) {
        await expect(review(page).getByRole('heading')).toContainText(` ${item} ${LINK}`);
        await press(page, w.read);
        await press(page, w.keep);
      }

      let sent: unknown;
      await page.route((url) => url.pathname === '/api/v1/me/agent-proposals/1/approve', async (route) => {
        sent = route.request().postDataJSON();
        await route.fulfill({ status: 409, json: { error: 'This changed. Read it again.', details: { code: 'changed' } } });
      });
      await press(page, language === 'ar' ? 'وافِق على 10' : 'Approve 10');
      await expect.poll(() => sent).toEqual({ items: [1, 3, 4, 5, 6, 7, 8, 9, 10, 11], fingerprint: 'whole' });
    });

    test(`with Larger text, Keep and Leave out stand clear of both bars, ${language}`, async ({ page }) => {
      const w = W[language];
      await speak(page, language);
      await withLargerText(page);
      await open(page, tasks(language, 11, undefined, true));
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await press(page, w.go);
      for (const where of ['folded', 'all of it']) {
        if (where === 'all of it') await press(page, w.read);
        for (const name of [w.out, w.keep]) {
          const button = review(page).getByRole('button', { name, exact: true });
          await button.evaluate((one) => one.scrollIntoView({ block: 'center' }));
          const [box, top, bottom] = await Promise.all([button.boundingBox(), page.locator('[data-top-bar]').boundingBox(), page.locator('[data-slot="phone-tab-bar"]').boundingBox()]);
          expect(box!.y, `${name}, ${where}: below the search bar`).toBeGreaterThanOrEqual(top!.y + top!.height);
          expect(box!.y + box!.height, `${name}, ${where}: above the bottom bar`).toBeLessThanOrEqual(bottom!.y);
        }
        expect(await cutOff(page), `${where}: nothing is cut off`).toEqual([]);
      }
    });
  }
});

test.describe('A list an AI app asks for @pictures', () => {
  test.skip(!PICTURES, 'By hand only.');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  const SCREENS = { phone: { ...PHONE, viewport: { width: 360, height: 740 }, deviceScaleFactor: 2 }, computer: { viewport: { width: 1280, height: 860 } } };
  for (const [screen, use] of Object.entries(SCREENS)) test.describe(screen, () => {
    test.use(use);
    for (const language of ['en', 'ar'] as const) {
      test(language, async ({ page }, testInfo) => {
        const w = W[language];
        const take = async (where: string) => {
          await still(page);
          await picture(page, testInfo, `list-${where}-${screen}-${language}`);
        };
        const top = () => review(page).evaluate((card) => card.scrollIntoView({ block: 'start' }));
        await speak(page, language);
        await open(page, tasks(language, 5));
        await top();
        await take('1-first');
        await press(page, w.short);
        await top();
        await take('2-short-list');
        await page.reload();
        await press(page, w.go);
        await top();
        await take('3-item');
        await press(page, w.read);
        await top();
        await take('4-item-read');
        for (const button of [w.keep, w.keep, w.out, w.keep, w.keep]) await press(page, button);
        await top();
        await take('5-check');

        await answer(page, { 'me/agent-proposals': [tasks(language, 5, (item) => (item === 2 ? { fingerprint: 'other' } : {}))] });
        await page.reload();
        await expect(review(page).getByRole('status')).toBeVisible();
        await top();
        await take('6-changed');

        await open(page, tasks(language, 5, (item) => (item === 4 ? { money: 'yes', deletes: 'yes' } : {})));
        await top();
        await take('7-risk');
        await open(page, tags(language));
        await top();
        await take('8-ordinary');
        await press(page, w.short);
        await top();
        await take('9-ordinary-check');
      });
    }
  });
});
