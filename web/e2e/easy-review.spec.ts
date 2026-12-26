import { test, expect, type Page } from '@playwright/test';
import { NOTE, OPINION, PLACE, QUESTION, REASON, SUMMARY, showApplication, showMine, showRoute } from './support/easy-review';
import { PICTURES, picture } from './support/pictures';

/** WHIT-1858 to WHIT-1867: an application read section by section on the easy review pages, passed on with a summary, and opinions about it. */

const main = (page: Page) => page.locator('main').first();
const speak = (page: Page, language: 'en' | 'ar') => page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
const link = (page: Page, name: string) => main(page).getByRole('link', { name, exact: true });
const title = (page: Page) => main(page).getByRole('heading', { level: 1 });

const WORDS = {
  en: { question: 'See the question', next: 'Next section', about: 'About the project', files: 'Files', open: 'Open Room.png', all: 'Show everything', easy: 'Back to the easy pages', changed: 'What changed since you sent it back', now: 'What should happen now?', on: /Send it to Awss Haddad for the decision/, summary: 'Your summary', check: 'Check before sending', ask: 'Send it to Awss Haddad?', send: 'Send to Awss Haddad', sent: /^Sent to Awss Haddad/, got: 'Awss Haddad sent you this application', askLink: /Ask reviewers/, person: 'Emad Nasser', look: 'What should they look at?', askSend: 'Send to Emad Nasser', askSent: 'Sent to Emad Nasser', read: 'Read them', nextNote: 'Next note', back: /Send it back to the applicant/, goOn: 'Continue', toMe: 'Send to Ibrahim Mansour', opinionSent: 'Your opinion was sent to Ibrahim Mansour', gotIt: 'I’ve read it', approve: /^Approve/, refuse: /^Refuse/, why: 'The reason', refuseCheck: 'Check before refusing', forGood: 'Refuse for good', yes: 'Yes, approve', signed: 'I signed the printed certificate by hand', ready: 'Tell the applicant it’s ready', tell: 'Tell Sara Haddad', told: 'Sara Haddad is told' },
  ar: { question: 'اعرض السؤال', next: 'القسم التالي', about: 'عن المشروع', files: 'الملفات', open: 'افتح الغرفة.png', all: 'اعرض كل شيء', easy: 'رجوع إلى الصفحات السهلة', changed: 'ما الذي تغيّر بعد إعادته للتعديل', now: 'ما الذي يحدث الآن؟', on: /أرسله إلى أوس حداد لاتخاذ القرار/, summary: 'ملخصك', check: 'راجع قبل الإرسال', ask: 'هل ترسله إلى أوس حداد؟', send: 'أرسل إلى أوس حداد', sent: /^أُرسل إلى أوس حداد/, got: 'وصلك هذا الطلب من أوس حداد', askLink: /اطلب رأي المراجعين/, person: 'عماد ناصر', look: 'ما الذي تريد النظر فيه؟', askSend: 'أرسل إلى عماد ناصر', askSent: 'أُرسل إلى عماد ناصر', read: 'اقرأها', nextNote: 'الملاحظة التالية', back: /أعده إلى مقدم الطلب للتعديل/, goOn: 'متابعة', toMe: 'أرسل إلى إبراهيم منصور', opinionSent: 'أُرسل رأيك إلى إبراهيم منصور', gotIt: 'قرأته، تابع', approve: /^موافقة/, refuse: /^رفض/, why: 'السبب', refuseCheck: 'راجع قبل الرفض', forGood: 'ارفضه نهائيًا', yes: 'نعم، أوافق', signed: 'وقّعت الشهادة المطبوعة باليد', ready: 'أبلغ مقدم الطلب أنها جاهزة', tell: 'أبلغ سارة حداد', told: 'تم إبلاغ سارة حداد' },
} as const;

test.describe('Easy review', () => {
  test('from the list, through every section, to today’s page and back', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'returned');
    await page.goto('/admin/reviews');
    await expect(title(page)).toHaveText('6 applications wait for you');
    await link(page, words.question).click();

    await expect(title(page)).toHaveText(words.about);
    await expect(main(page)).toContainText('Returned by Awss Haddad:');
    await expect(main(page).locator('[data-slot="review-line"] [aria-current="step"]:visible')).toContainText('Ibrahim Mansour (you)');
    await link(page, words.next).click();
    await expect(title(page)).toHaveText('The people taking part');
    await link(page, words.next).click();
    await expect(title(page)).toHaveText(words.files);
    await main(page).getByRole('button', { name: words.open }).click();
    await expect(main(page).getByRole('img', { name: 'Room.png' })).toBeVisible();
    await page.goBack();
    await expect(title(page)).toHaveText('The people taking part');

    await link(page, words.all).click();
    await expect(main(page).getByRole('button', { name: 'Send back for changes' })).toBeVisible();
    await link(page, words.easy).click();
    await expect(title(page)).toHaveText(words.about);
  });

  test('is passed on with a summary, after the email was read', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'new');
    const sent: unknown[] = [];
    page.on('request', (request) => {
      if (request.url().endsWith('/routes/5/actions')) sent.push(request.postDataJSON());
    });
    await page.goto('/admin/routes/form_submission/14?at=read.3');
    await link(page, words.now).click();
    await main(page).getByRole('link', { name: words.on }).click();
    await main(page).getByLabel(words.summary).fill(SUMMARY.en);
    await main(page).getByRole('button', { name: words.check }).click();
    await expect(title(page)).toHaveText(words.ask);
    await expect(main(page).locator('[data-slot="review-email"]')).toContainText(SUMMARY.en);
    // Back keeps what was written.
    await page.goBack();
    await expect(main(page).getByLabel(words.summary)).toHaveValue(SUMMARY.en);
    await main(page).getByRole('button', { name: words.check }).click();
    expect(sent).toEqual([]);
    await main(page).getByRole('button', { name: words.send }).click();
    await expect(title(page)).toHaveText(words.sent);
    expect(sent).toEqual([{ action: 'forwarded', note: SUMMARY.en }]);
    await expect(link(page, 'Next application')).toBeVisible();
  });

  test('keeps a note beside an answer, and it is still there on the way back', async ({ page }) => {
    await showApplication(page, 'en', 'new');
    await page.goto('/admin/routes/form_submission/14?at=read.1');
    await expect(main(page).getByRole('group', { name: 'When does it start and end?' }).getByLabel('Your note')).toHaveValue(NOTE.en);
    const about = main(page).getByRole('group', { name: 'What is the project about?' });
    await about.getByRole('button', { name: 'Write a note' }).click();
    const saved = page.waitForRequest((request) => request.url().endsWith('/routes/5/notes') && request.method() === 'PUT');
    await about.getByLabel('Your note').fill('Clear.');
    await link(page, 'Next section').click();
    expect((await saved).postDataJSON()).toEqual({ field: 'about', text: 'Clear.' });
    await expect(title(page)).toHaveText('The people taking part');
    await page.goBack();
    await expect(about.getByLabel('Your note')).toHaveValue('Clear.');
  });

  test('asks a reviewer, after the email was read, and reminds somebody invited', async ({ page }) => {
    await showApplication(page, 'en', 'new');
    await page.goto('/admin/routes/form_submission/14?at=choose');
    await main(page).getByRole('link', { name: /Ask reviewers for their opinion/ }).click();
    await main(page).getByRole('button', { name: 'Remind them' }).click();
    await expect(main(page)).toContainText('Emailed today.');
    await main(page).getByText('Emad Nasser').click();
    await main(page).getByText('3 days').click();
    await main(page).getByLabel('What should they look at?').fill(QUESTION.en);
    await main(page).getByRole('button', { name: 'Check before sending' }).click();
    await expect(title(page)).toHaveText('Ask Emad Nasser?');
    // What they wrote is on the page the email opens, not in the email.
    await expect(main(page)).toContainText(QUESTION.en);
    await expect(main(page).locator('[data-slot="review-email"]')).not.toContainText(QUESTION.en);
    const sent = page.waitForRequest((request) => request.url().endsWith('/routes/5/opinions') && request.method() === 'POST');
    await main(page).getByRole('button', { name: 'Send to Emad Nasser' }).click();
    expect((await sent).postDataJSON()).toEqual({ reviewers: [904], days: 3, message: QUESTION.en });
    await expect(title(page)).toHaveText('Sent to Emad Nasser');
    await link(page, 'Go on with this application').click();
    await expect(title(page)).toHaveText('What should happen now?');
  });

  test('is read by a reviewer, who sends one opinion', async ({ page }) => {
    await showApplication(page, 'en', 'giving');
    await page.goto('/admin/reviews');
    await expect(title(page)).toHaveText('1 application waits for your opinion');
    await link(page, 'Read it').click();
    await expect(main(page)).toContainText('Ibrahim Mansour asks for your opinion by');
    await expect(main(page)).not.toContainText('Sara Haddad');
    await link(page, 'Next section').click();
    await link(page, 'Next section').click();
    await link(page, 'What do you think?').click();
    await main(page).getByText('It needs changes').click();
    await main(page).getByRole('button', { name: 'Continue' }).click();
    // The note made beside an answer is here already.
    await expect(main(page).getByLabel('About the project')).toHaveValue(NOTE.en);
    await main(page).getByLabel('The people taking part').fill(OPINION.en);
    await main(page).getByRole('button', { name: 'Check before sending' }).click();
    await expect(title(page)).toHaveText('Send your opinion to Ibrahim Mansour?');
    const sent = page.waitForRequest((request) => request.url().endsWith('/route-opinions/7/answer'));
    await main(page).getByRole('button', { name: 'Send to Ibrahim Mansour' }).click();
    expect((await sent).postDataJSON()).toEqual({ overall: 'changes', parts: [{ part: 'project', text: NOTE.en }, { part: 'people', text: OPINION.en }], seen_version: 1 });
    await expect(title(page)).toHaveText('Your opinion was sent to Ibrahim Mansour');
    await expect(main(page)).toContainText(OPINION.en);
  });

  test('shows each opinion by itself, to keep, edit or remove', async ({ page }) => {
    await showApplication(page, 'en', 'opinions');
    await page.goto('/admin/routes/form_submission/14?at=opinions');
    await expect(title(page)).toHaveText('A note about “The people taking part”');
    await main(page).getByText('Edit', { exact: true }).click();
    await main(page).getByLabel('Your words').fill('Please find another way to invite people.');
    await main(page).getByRole('button', { name: 'Next note' }).click();
    await expect(title(page)).toHaveText('A note about the application as a whole');
    await main(page).getByText('Remove', { exact: true }).click();
    await main(page).getByRole('button', { name: 'What should happen now?' }).click();
    await expect(title(page)).toHaveText('What should happen now?');
    await expect(main(page)).toContainText('What the reviewers think');
    await link(page, 'Read their notes again').click();
    await expect(main(page).getByRole('radio', { name: 'Edit' })).toBeChecked();
    await expect(title(page)).toHaveText('A note about “The people taking part”');

    // Sent back: their own note and the one they changed are in the letter.
    await main(page).getByRole('button', { name: 'Next note' }).click();
    await main(page).getByRole('button', { name: 'What should happen now?' }).click();
    await main(page).getByRole('link', { name: /Send it back to the applicant/ }).click();
    await expect(main(page).getByLabel('The people taking part')).toHaveValue('Please find another way to invite people.');
    await main(page).getByLabel('Anything else?').fill('Thank you.');
    await main(page).getByRole('button', { name: 'Check before sending' }).click();
    await expect(title(page)).toHaveText('Send it back to Sara Haddad?');
    await expect(main(page).locator('[data-slot="review-email"]')).not.toContainText('Emad Nasser');
    const back = page.waitForRequest((request) => request.url().endsWith('/routes/5/actions'));
    await main(page).getByRole('button', { name: 'Send back to Sara Haddad' }).click();
    expect((await back).postDataJSON()).toEqual({ action: 'sent_back', note: `When does it start and end?\n${NOTE.en}\n\nThe people taking part\nPlease find another way to invite people.\n\nThank you.` });
    await expect(title(page)).toHaveText('Sent to Sara Haddad');
  });

  test('is approved, then the certificate is signed and the applicant told', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'decide');
    await page.goto('/admin/routes/form_submission/14');
    await link(page, words.gotIt).click();
    await expect(title(page)).toHaveText('What is your decision?');
    await main(page).getByRole('link', { name: words.approve }).click();
    const acted = page.waitForRequest((request) => request.url().endsWith('/routes/5/actions'));
    await main(page).getByRole('button', { name: words.yes }).click();
    expect((await acted).postDataJSON()).toEqual({ action: 'acknowledged', verdict: 'approved' });
    await expect(title(page)).toHaveText('Print the certificate and sign it');
    await expect(main(page).locator('[data-slot="review-line"] [aria-current="step"]:visible')).toContainText('Certificate');
    await main(page).getByRole('button', { name: words.ready }).click();
    await expect(main(page).getByRole('alert')).toHaveText('Print it, sign it, then tick the box.');
    await main(page).getByText(words.signed).click();
    await main(page).getByRole('button', { name: words.ready }).click();
    await expect(main(page).locator('[data-slot="review-email"]')).toContainText(PLACE.en);
    const told = page.waitForRequest((request) => request.url().endsWith('/routes/5/certificate') && request.method() === 'POST');
    await main(page).getByRole('button', { name: words.tell }).click();
    expect((await told).postDataJSON()).toEqual({ place: PLACE.en });
    await expect(title(page)).toHaveText(words.told);
  });

  test('tells the applicant what is needed, and nobody’s name', async ({ page }) => {
    await showMine(page, 'en', 'change');
    await page.goto('/admin/x/my-form-submissions?id=14');
    await expect(title(page)).toHaveText('Something needs to change first');
    await expect(link(page, 'Change it and send it again')).toHaveAttribute('href', '/forms/7?edit=14');
    await link(page, 'See what you sent').click();
    await expect(title(page)).toHaveText('About the project');
    await link(page, 'Next section').click();
    await expect(main(page).getByRole('link', { name: 'Download Consent form.pdf' })).toBeVisible();
    await page.unrouteAll();
    await showMine(page, 'en', 'certificate');
    await page.goto('/admin/x/my-form-submissions?id=14');
    await expect(main(page)).toContainText(PLACE.en);
  });

  test('is turned on by an administrator, for one route', async ({ page }) => {
    const turned = await showRoute(page, 'en');
    await page.goto('/admin/document-route-templates/9');
    const easy = main(page).getByRole('switch', { name: 'Easy review' });
    await expect(easy).not.toBeChecked();
    await easy.click();
    await expect(easy).toBeChecked();
    expect(turned).toEqual([{ guided_review: true }]);
  });

  for (const width of [320, 390]) test.describe(`on a ${width}px phone`, () => {
    test.use({ viewport: { width, height: 780 }, hasTouch: true, isMobile: true });
    test('fits, with text and buttons large enough', async ({ page }) => {
      await showApplication(page, 'en', 'changed');
      for (const address of ['/admin/reviews', '/admin/routes/form_submission/14', '/admin/routes/form_submission/14?at=read.1', '/admin/routes/form_submission/14?at=read.3', '/admin/routes/form_submission/14?at=choose', '/admin/routes/form_submission/14?at=final', '/admin/routes/form_submission/14?at=ask']) {
        await page.goto(address);
        await expect(title(page)).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        const small = await main(page).locator('[data-easy-sizes]').evaluate((root) =>
          [...root.querySelectorAll('a, button, summary')]
            .filter((one) => one.getBoundingClientRect().height > 0 && one.getBoundingClientRect().height < 48)
            .map((one) => one.textContent),
        );
        expect(small).toEqual([]);
        expect(await main(page).locator('[data-easy-sizes] p').first().evaluate((one) => parseFloat(getComputedStyle(one).fontSize))).toBeGreaterThanOrEqual(18);
      }
      for (const [kind, at] of [['opinions', 'opinions'], ['giving', 'read.1'], ['giving', 'think'], ['decide', 'decide'], ['decide', 'refuse']] as const) {
        await page.unrouteAll();
        await showApplication(page, 'en', kind);
        await page.goto(`/admin/routes/form_submission/14?at=${at}`);
        await expect(title(page)).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
      }
    });
  });
});

test.describe('Pictures of easy review', { tag: '@pictures' }, () => {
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
      const shot = (name: string) => picture(page, testInfo, `review-${device}-${theme}-${language}-${name}`);
      await speak(page, language);
      await showApplication(page, language, 'returned');
      await page.goto('/admin/reviews');
      await expect(link(page, words.question)).toBeVisible();
      await shot('1-list');
      await link(page, words.question).click();
      await expect(title(page)).toHaveText(words.about);
      await shot('2-returned');
      if (device === 'phone') {
        await main(page).locator('summary').click();
        await shot('3-line-open');
      }
      await page.goto('/admin/routes/form_submission/14?at=read.3');
      await expect(title(page)).toHaveText(words.files);
      await shot('4-files');
      await page.unrouteAll();
      await showApplication(page, language, 'changed');
      await page.goto('/admin/routes/form_submission/14');
      await expect(title(page)).toHaveText(words.changed);
      await shot('5-changed');
      await page.goto('/admin/routes/form_submission/14?at=choose');
      await expect(main(page).getByRole('link', { name: words.on })).toBeVisible();
      await shot('6-what-now');
      await main(page).getByRole('link', { name: words.askLink }).click();
      await main(page).getByText(words.person).click();
      await main(page).getByLabel(words.look).fill(QUESTION[language]);
      await shot('6b-whom');
      await main(page).getByRole('button', { name: words.check }).click();
      await expect(main(page).locator('[data-slot="review-email"]')).toBeVisible();
      await shot('6c-ask-check');
      await main(page).getByRole('button', { name: words.askSend }).click();
      await expect(title(page)).toHaveText(words.askSent);
      await shot('6d-asked');
      await page.goto('/admin/routes/form_submission/14?at=choose');
      await main(page).getByRole('link', { name: words.on }).click();
      await main(page).getByLabel(words.summary).fill(SUMMARY[language]);
      await shot('7-summary');
      await main(page).getByRole('button', { name: words.check }).click();
      await expect(title(page)).toHaveText(words.ask);
      await expect(main(page).locator('[data-slot="review-email"]')).toBeVisible();
      await shot('8-check');
      await main(page).getByRole('button', { name: words.send }).click();
      await expect(title(page)).toHaveText(words.sent);
      await shot('9-sent');
      await page.unrouteAll();
      await showApplication(page, language, 'opinions');
      await page.goto('/admin/routes/form_submission/14?at=opinions');
      await expect(main(page).getByText(OPINION[language])).toBeVisible();
      await main(page).locator('label:has(input[type="radio"])').nth(1).click();
      // Choosing scrolls the page itself at most, never the app around it.
      expect(await main(page).evaluate((element) => {
        let moved = 0;
        for (let up = element.parentElement; up !== null; up = up.parentElement) moved += up.scrollTop;
        return moved;
      })).toBe(0);
      await shot('13-opinion');
      await page.goto('/admin/routes/form_submission/14?at=choose');
      await expect(link(page, words.read)).toBeVisible();
      await shot('14-they-think');
      await page.goto('/admin/routes/form_submission/14?at=opinions');
      await main(page).locator('label:has(input[type="radio"])').nth(0).click();
      await main(page).getByRole('button', { name: words.nextNote }).click();
      await main(page).locator('label:has(input[type="radio"])').nth(2).click();
      await main(page).getByRole('button', { name: words.now }).click();
      await main(page).getByRole('link', { name: words.back }).click();
      await expect(main(page).getByRole('textbox').nth(1)).toHaveValue(OPINION[language]);
      await shot('14b-send-back');
      await main(page).getByRole('button', { name: words.check }).click();
      await expect(main(page).locator('[data-slot="review-email"]')).toBeVisible();
      await shot('14c-letter');
      await page.unrouteAll();
      await showApplication(page, language, 'giving');
      await page.goto('/admin/routes/form_submission/14');
      await expect(main(page)).toContainText(QUESTION[language]);
      await shot('15-asked');
      await page.goto('/admin/routes/form_submission/14?at=think');
      await main(page).locator('label:has(input[type="radio"])').nth(1).click();
      await shot('16-think');
      await main(page).getByRole('button', { name: words.goOn }).click();
      await main(page).getByRole('textbox').nth(1).fill(OPINION[language]);
      await shot('17-write');
      await main(page).getByRole('button', { name: words.check }).click();
      await expect(main(page).getByText(OPINION[language])).toBeVisible();
      await shot('18-opinion-check');
      await main(page).getByRole('button', { name: words.toMe }).click();
      await expect(title(page)).toHaveText(words.opinionSent);
      await shot('19-opinion-sent');
      await page.unrouteAll();
      await showApplication(page, language, 'decide');
      await page.goto('/admin/routes/form_submission/14');
      await expect(title(page)).toHaveText(words.got);
      await shot('10-received');
      await link(page, words.gotIt).click();
      await expect(main(page).getByRole('link', { name: words.refuse })).toBeVisible();
      await shot('20-decide');
      await main(page).getByRole('link', { name: words.refuse }).click();
      await main(page).getByLabel(words.why).fill(REASON[language]);
      await main(page).getByRole('button', { name: words.refuseCheck }).click();
      await expect(main(page).getByRole('button', { name: words.forGood })).toBeVisible();
      await shot('21-refuse-check');
      await page.goto('/admin/routes/form_submission/14?at=approve');
      await expect(main(page).getByRole('button', { name: words.yes })).toBeVisible();
      await shot('22-approve');
      await main(page).getByRole('button', { name: words.yes }).click();
      await main(page).getByText(words.signed).click();
      await shot('23-certificate');
      await main(page).getByRole('button', { name: words.ready }).click();
      await expect(main(page).locator('[data-slot="review-email"]')).toBeVisible();
      await shot('24-tell');
      await main(page).getByRole('button', { name: words.tell }).click();
      await expect(title(page)).toHaveText(words.told);
      await shot('25-told');
      for (const kind of ['reading', 'change', 'refused', 'certificate'] as const) {
        await page.unrouteAll();
        await showMine(page, language, kind);
        await page.goto('/admin/x/my-form-submissions?id=14');
        await expect(title(page)).toBeVisible();
        await shot(`30-mine-${kind}`);
      }
      if (device === 'computer') {
        await showRoute(page, language, [{ code: 'all_must_act', position: 1 }]);
        await page.goto('/admin/document-route-templates/9');
        await expect(main(page).getByRole('switch')).toBeDisabled();
        await shot('11-switch-why-not');
        await page.unrouteAll();
        await showRoute(page, language);
        await page.goto('/admin/document-route-templates/9');
        await main(page).getByRole('switch').click();
        await expect(main(page).getByRole('switch')).toBeChecked();
        await shot('12-switch-on');
      }
    });
  });
});
