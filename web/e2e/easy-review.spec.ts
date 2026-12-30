import { test, expect, type Page } from '@playwright/test';
import { CHAT, NOTE, OPINION, PLACE, QUESTION, REASON, SUMMARY, showApplication, showMine, showRoute } from './support/easy-review';
import { PICTURES, picture } from './support/pictures';

/** WHIT-1858 to WHIT-1867: an application read section by section on the easy review pages, passed on with a summary, and opinions about it. */

const main = (page: Page) => page.locator('main').first();
const speak = (page: Page, language: 'en' | 'ar') => page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
const link = (page: Page, name: string) => main(page).getByRole('link', { name, exact: true });
const title = (page: Page) => main(page).getByRole('heading', { level: 1 });

const WORDS = {
  en: { dates: 'When does it start and end?', askThem: 'Ask the applicant', sendIt: 'Send', question: 'See the question', forward: 'Forward or send back', next: 'Next section', about: 'About the project', files: 'Files', open: 'Open Room.png', all: 'Show everything', easy: 'Back to the easy pages', changed: 'What changed since you sent it back', now: 'What should happen now?', on: /Send it to Awss Haddad for the decision/, summary: 'Your summary', check: 'Check before sending', ask: 'Send it to Awss Haddad?', send: 'Send to Awss Haddad', sent: /^Sent to Awss Haddad/, got: 'Awss Haddad sent you this application', askLink: /Ask a reviewer first/, person: 'Emad Nasser', look: 'What should they look at?', askSend: 'Send to Emad Nasser', askSent: 'Sent to Emad Nasser', nextNote: 'Next note', back: /Send it back to the applicant/, leave: 'Leave it out', toMe: 'Send to Ibrahim Mansour', opinionSent: 'Your opinion was sent to Ibrahim Mansour', gotIt: 'Make the decision', approve: /^Approve/, refuse: /^Refuse/, why: 'The reason', refuseCheck: 'Check before refusing', forGood: 'Refuse for good', yes: 'Yes, approve', signed: 'Yes, printed and signed', save: 'Save', later: 'Do this later', notYet: 'Not printed yet', printing: 'A printing problem', preview: 'See the certificate first', stands: 'Not printed yet: printing problem', onPaper: 'Review on paper (PDF)', ready: 'Tell Sara Haddad it is ready', told: 'Sara Haddad is told' },
  ar: { dates: 'متى يبدأ ومتى ينتهي؟', askThem: 'اسأل مقدم الطلب', sendIt: 'أرسل', question: 'اعرض السؤال', forward: 'أرسله أو أعده', next: 'القسم التالي', about: 'عن المشروع', files: 'الملفات', open: 'افتح الغرفة.png', all: 'اعرض كل شيء', easy: 'رجوع إلى الصفحات السهلة', changed: 'ما الذي تغيّر بعد إعادته للتعديل', now: 'ما الذي يحدث الآن؟', on: /أرسله إلى أوس حداد لاتخاذ القرار/, summary: 'ملخصك', check: 'راجع قبل الإرسال', ask: 'هل ترسله إلى أوس حداد؟', send: 'أرسل إلى أوس حداد', sent: /^أُرسل إلى أوس حداد/, got: 'وصلك هذا الطلب من أوس حداد', askLink: /اطلب رأي مراجع أولًا/, person: 'عماد ناصر', look: 'ما الذي تريد النظر فيه؟', askSend: 'أرسل إلى عماد ناصر', askSent: 'أُرسل إلى عماد ناصر', nextNote: 'الملاحظة التالية', back: /أعده إلى مقدم الطلب/, leave: 'لا ترسلها', toMe: 'أرسل إلى إبراهيم منصور', opinionSent: 'أُرسل رأيك إلى إبراهيم منصور', gotIt: 'اتخذ القرار', approve: /^موافقة/, refuse: /^رفض/, why: 'السبب', refuseCheck: 'راجع قبل الرفض', forGood: 'ارفضه نهائيًا', yes: 'نعم، أوافق', signed: 'نعم، طُبعت ووُقّعت', save: 'احفظ', later: 'لاحقًا', notYet: 'لم تُطبع بعد', printing: 'مشكلة في الطباعة', preview: 'اعرض الشهادة أولًا', stands: 'لم تُطبع الشهادة بعد: مشكلة في الطباعة', onPaper: 'راجع على الورق (PDF)', ready: 'أبلغ سارة حداد أنها جاهزة', told: 'تم إبلاغ سارة حداد' },
} as const;

test.describe('Easy review', () => {
  test('from the list, through every section, to today’s page and back', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'returned');
    await page.goto('/admin/reviews');
    await expect(title(page)).toHaveText('5 applications wait for you');
    await link(page, words.question).click();

    // What can be done with it, under the question it was returned with.
    await expect(title(page)).toHaveText(words.now);
    await expect(main(page)).toContainText('Returned by Awss Haddad:');
    await main(page).getByRole('link', { name: words.back }).click();
    await main(page).getByRole('button', { name: 'Add it to the letter' }).click();
    await expect(main(page).getByLabel('Anything else?')).toHaveValue(/list of names safe/);
    await link(page, 'Back to the choices').click();
    await link(page, 'Back to the application').click();
    await expect(title(page)).toHaveText(words.about);
    await expect(main(page)).toContainText('Returned by Awss Haddad:');
    await expect(main(page).locator('[data-slot="review-head"]')).toContainText('With you now.');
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
    await expect(title(page)).toHaveText(words.now);
  });

  test('the list shows what came back first, and finds one by name', async ({ page }) => {
    await showApplication(page, 'en', 'returned');
    await page.goto('/admin/reviews');
    await expect(main(page).getByRole('group', { name: 'Show' }).getByRole('button')).toHaveText(['All 5', 'Returned to you 1', 'Changed by the applicant 1', 'Reviewers answered 1', 'New 2']);
    await expect(main(page).getByRole('heading', { level: 3 })).toHaveText(['Changed by the applicant', 'Reviewers answered', 'New']);
    await main(page).getByRole('button', { name: 'New 2' }).click();
    await expect(main(page).getByRole('listitem')).toHaveCount(2);
    await main(page).getByRole('searchbox', { name: 'Search the applications' }).fill('dina');
    await expect(main(page).getByRole('listitem')).toHaveCount(1);
    await expect(main(page).getByRole('listitem')).toContainText('Dina Karam');
  });

  test('several are sent to reviewers together, checked first, and taken back', async ({ page }) => {
    await showApplication(page, 'en', 'new');
    const sent: unknown[] = [];
    page.on('request', (request) => {
      if (request.method() === 'POST' && request.url().endsWith('/me/reviews/ask')) sent.push(request.postDataJSON());
    });
    await page.goto('/admin/reviews');
    await link(page, 'Choose applications').click();
    await expect(title(page)).toHaveText('Which applications do you want to send to reviewers?');
    const next = main(page).getByRole('button', { name: 'Next: choose reviewers' });
    await expect(next).toBeDisabled();
    await expect(next).toBeInViewport();
    await main(page).getByRole('button', { name: 'Choose all 4' }).click();
    await expect(main(page)).toContainText('4 applications chosen');
    await next.click();
    await expect(title(page)).toHaveText('Who should read the 4 applications?');
    await main(page).getByText('Ahmad Khalil', { exact: true }).click();
    await main(page).getByText('Emad Nasser', { exact: true }).click();
    await main(page).getByRole('button', { name: 'Next: check before sending' }).click();
    await expect(title(page)).toHaveText('Send to Ahmad Khalil and Emad Nasser?');
    await expect(main(page)).toContainText('Not “Gardening and mood”: already asked, no answer yet.');
    expect(sent).toEqual([]);
    // Back keeps what was chosen.
    await page.goBack();
    await expect(main(page).getByRole('checkbox', { name: 'Ahmad Khalil' })).toBeChecked();
    await main(page).getByRole('button', { name: 'Next: check before sending' }).click();
    await main(page).getByRole('button', { name: 'Send', exact: true }).click();
    await expect(title(page)).toHaveText('Sent to Ahmad Khalil and Emad Nasser');
    expect(sent).toEqual([{ routes: [14, 16, 19, 17], reviewers: [903, 904], days: 3, message: null }]);
    await expect(main(page)).toContainText('“Music while studying” was taken back by the person who sent it');
    await main(page).getByRole('button', { name: 'Take it back' }).click();
    await expect(title(page)).toHaveText('Taken back');
    await link(page, 'Back to the list').click();
    await expect(title(page)).toHaveText('5 applications wait for you');
  });

  test('is passed on with a summary, after the email was read', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'new');
    const sent: unknown[] = [];
    page.on('request', (request) => {
      if (request.url().endsWith('/routes/5/actions')) sent.push(request.postDataJSON());
    });
    await page.goto('/admin/routes/form_submission/14?at=read.3');
    await link(page, words.forward).click();
    await expect(title(page)).toHaveText(words.now);
    // How many notes there are, and that they would not go with it.
    await expect(main(page).locator('[data-slot="settled"]')).toContainText('This application has 1 note');
    await expect(main(page)).toContainText('1 note for the applicant is not sent yet.');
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
    await about.getByRole('button', { name: 'Add a note' }).click();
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
    await main(page).getByRole('link', { name: /Ask a reviewer first/ }).click();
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

  test('is read by a reviewer, who sends one opinion with the notes made on the way', async ({ page }) => {
    await showApplication(page, 'en', 'giving');
    await page.goto('/admin/reviews');
    await expect(title(page)).toHaveText('1 application waits for your opinion');
    await link(page, 'Read it').click();
    await expect(main(page)).toContainText('Ibrahim Mansour asks for your opinion by');
    await expect(main(page)).not.toContainText('Sara Haddad');
    await expect(main(page).getByRole('button', { name: 'Ask the applicant' })).toHaveCount(0);
    await link(page, 'Give your opinion').click();
    await expect(title(page)).toHaveText('What do you think?');
    await main(page).getByText('It needs changes').click();
    // The note made beside an answer goes with it.
    await expect(main(page)).toContainText(NOTE.en);
    await main(page).getByLabel('Anything else?').fill(OPINION.en);
    const sent = page.waitForRequest((request) => request.url().endsWith('/route-opinions/7/answer'));
    await main(page).getByRole('button', { name: 'Send to Ibrahim Mansour' }).click();
    expect((await sent).postDataJSON()).toEqual({ overall: 'changes', parts: [{ part: 'field:dates', text: NOTE.en }, { part: '', text: OPINION.en }], seen_version: 1 });
    await expect(title(page)).toHaveText('Your opinion was sent to Ibrahim Mansour');
    await expect(main(page)).toContainText(OPINION.en);
  });

  test('goes from note to note beside the answers, and sends the chosen ones back', async ({ page }) => {
    await showApplication(page, 'en', 'opinions');
    // The Inbox leads to the first note that needs them, and stays there once it is decided.
    await page.goto('/admin/routes/form_submission/14?at=opinions');
    await expect(page).toHaveURL(/at=opinions\.1$/);
    const note = main(page).locator('[data-slot="reviewer-note"][aria-current="true"]');
    await expect(note).toContainText('Note 1 of 2');
    await expect(note).toContainText('Well written. The dates fit.');
    await note.getByRole('button', { name: 'Leave it out' }).click();
    await expect(note).toContainText('Left out');
    await link(page, 'Next note').click();
    await expect(title(page)).toHaveText('The people taking part');
    // Under the answer it is about.
    const invite = main(page).getByRole('group', { name: 'How do you invite them?' });
    await expect(invite.locator('[data-slot="reviewer-note"]')).toContainText(OPINION.en);
    await invite.getByRole('button', { name: 'Change the words' }).click();
    await invite.getByLabel('Your words').fill('Please find another way to invite people.');
    await invite.getByRole('button', { name: 'Save and send to the applicant' }).click();
    await expect(invite).toContainText('Goes to the applicant');

    // Sent back: their own note and the one they changed are in the letter.
    await link(page, 'Forward or send back').click();
    await main(page).getByRole('link', { name: /Send it back to the applicant/ }).click();
    await expect(title(page)).toHaveText('Send it back to Sara Haddad');
    await expect(main(page).getByLabel('How do you invite them?')).toHaveValue('Please find another way to invite people.');
    await main(page).getByLabel('Anything else?').fill('Thank you.');
    await main(page).getByRole('button', { name: 'Check before sending' }).click();
    await expect(title(page)).toHaveText('Send it back to Sara Haddad?');
    await expect(main(page).locator('[data-slot="review-email"]')).not.toContainText('Emad Nasser');
    const back = page.waitForRequest((request) => request.url().endsWith('/routes/5/actions'));
    await main(page).getByRole('button', { name: 'Send back to Sara Haddad' }).click();
    expect((await back).postDataJSON()).toEqual({ action: 'sent_back', note: `When does it start and end?\n${NOTE.en}\n\nHow do you invite them?\nPlease find another way to invite people.\n\nThank you.` });
    await expect(title(page)).toHaveText('Sent to Sara Haddad');
  });

  test('asks the applicant about one answer without sending it back', async ({ page }) => {
    await showApplication(page, 'en', 'new');
    await page.goto('/admin/routes/form_submission/14?at=read.2');
    const who = main(page).getByRole('group', { name: 'Who takes part?' });
    await who.getByRole('button', { name: 'Ask the applicant' }).click();
    await who.getByLabel('Write to Sara Haddad').fill('Are they all from one faculty?');
    const asked = page.waitForRequest((request) => request.url().endsWith('/routes/5/questions') && request.method() === 'POST');
    await who.getByRole('button', { name: 'Send', exact: true }).click();
    expect((await asked).postDataJSON()).toEqual({ field: 'who', text: 'Are they all from one faculty?' });
    await expect(who.getByRole('listitem')).toContainText('Are they all from one faculty?');
    await who.getByRole('button', { name: 'Close the question' }).click();
    await expect(who.getByRole('button', { name: 'Ask the applicant' })).toBeVisible();
  });

  test('shows every application, how far it is and who has it, from the Inbox', async ({ page }) => {
    await showApplication(page, 'en', 'new');
    await page.goto('/admin/inbox');
    await main(page).getByRole('tab', { name: 'All applications (7)' }).click();
    const rows = main(page).getByRole('tabpanel').getByRole('listitem');
    await expect(rows).toHaveCount(7);
    await expect(rows.nth(5)).toContainText(WORDS.en.stands);
    await expect(rows.nth(2)).toContainText('Emad Nasser');
    await expect(rows.nth(2)).toContainText('2 days late');
    await main(page).getByRole('button', { name: /^With the applicant/ }).click();
    await expect(rows).toHaveCount(1);
    await expect(rows).toContainText('Sent back with 2 notes');
    // The ordinary Inbox is one press away, and stays when it is loaded again.
    await main(page).getByRole('tab', { name: 'Waiting for you (5)' }).click();
    await link(page, 'See everything else in the Inbox').click();
    await expect(page).toHaveURL(/tab=todo/);
    await expect(main(page).getByRole('tab', { name: /^To do/ })).toBeVisible();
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
    await expect(main(page).locator('[data-slot="review-head"]')).toContainText('The certificate is ready to print.');
    await main(page).getByRole('button', { name: words.ready }).click();
    // Only an answer closes it.
    const ask = page.getByRole('alertdialog', { name: 'Is the certificate printed and signed?' });
    await expect(ask).toBeVisible();
    await page.keyboard.press('Escape');
    await page.mouse.click(5, 5);
    await expect(ask).toBeVisible();
    await ask.getByText(words.signed).click();
    await ask.getByRole('button', { name: words.save }).click();
    await expect(ask).toBeHidden();
    await expect(main(page)).toContainText('The certificate is printed and signed.');
    await expect(main(page).getByLabel('3. Where can the applicant collect it?')).toHaveValue(PLACE.en);
    const told = page.waitForRequest((request) => request.url().endsWith('/routes/5/certificate') && request.method() === 'POST');
    await main(page).getByRole('button', { name: words.ready }).click();
    expect((await told).postDataJSON()).toEqual({ place: PLACE.en });
    await expect(title(page)).toHaveText(words.told);
  });

  test('asks why the certificate waits, and goes back to the list', async ({ page }) => {
    const words = WORDS.en;
    await showApplication(page, 'en', 'decide');
    await page.goto('/admin/routes/form_submission/14?at=approve');
    await main(page).getByRole('button', { name: words.yes }).click();
    await main(page).getByRole('button', { name: words.later }).click();
    const ask = page.getByRole('alertdialog');
    await ask.getByText(words.notYet).click();
    await ask.getByRole('button', { name: words.save }).click();
    await expect(ask.getByRole('alert')).toHaveText('Choose why first.');
    await ask.getByText(words.printing).click();
    const said = page.waitForRequest((request) => request.url().endsWith('/routes/5/certificate/paper'));
    await ask.getByRole('button', { name: words.save }).click();
    expect((await said).postDataJSON()).toEqual({ printed: false, signed: false, reason: 'printing' });
    await expect(page).toHaveURL(/\/admin\/reviews$/);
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
      for (const address of ['/admin/reviews', '/admin/reviews?at=together', '/admin/routes/form_submission/14', '/admin/routes/form_submission/14?at=read.1', '/admin/routes/form_submission/14?at=read.3', '/admin/routes/form_submission/14?at=choose', '/admin/routes/form_submission/14?at=final', '/admin/routes/form_submission/14?at=ask']) {
        await page.goto(address);
        await expect(title(page)).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        const small = await main(page).locator('[data-easy-sizes]').first().evaluate((root) =>
          [...root.querySelectorAll('a, button, summary')]
            .filter((one) => one.getBoundingClientRect().height > 0 && one.getBoundingClientRect().height < 48)
            .map((one) => one.textContent),
        );
        expect(small).toEqual([]);
        // Both lists are in sight, not in a menu.
        if (address === '/admin/reviews') await expect(main(page).getByRole('tab')).toHaveCount(2);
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
      // Some forty pages in one go.
      test.setTimeout(240_000);
      const words = WORDS[language];
      const shot = (name: string) => picture(page, testInfo, `review-${device}-${theme}-${language}-${name}`);
      await speak(page, language);
      await showApplication(page, language, 'returned');
      await page.goto('/admin/reviews');
      await expect(link(page, words.question)).toBeVisible();
      await shot('1-list');
      await main(page).getByRole('tab').nth(1).click();
      await shot('1b-all');
      const box = main(page).getByRole('searchbox');
      await box.fill(language === 'ar' ? 'دينا' : 'dina');
      await main(page).getByRole('tab').nth(0).click();
      await expect(main(page).getByRole('listitem')).toHaveCount(1);
      await shot('1e-found');
      await box.fill('');
      await main(page).getByRole('tab').nth(0).click();
      await main(page).locator('a[href="/admin/reviews?at=together"]').click();
      const boxes = main(page).getByRole('checkbox');
      await expect(boxes).toHaveCount(4);
      await shot('1c-together-start');
      for (const n of [0, 1, 2, 3]) await main(page).locator('label', { has: page.getByRole('checkbox') }).nth(n).click();
      await shot('1d-together-chosen');
      await main(page).locator('[data-phone-dock] button').first().click();
      await expect(boxes).toHaveCount(2);
      for (const n of [0, 1]) await main(page).locator('label', { has: page.getByRole('checkbox') }).nth(n).click();
      await main(page).getByRole('textbox').fill(QUESTION[language]);
      await shot('1e-together-reviewers');
      await main(page).locator('[data-easy-group] button').first().click();
      await expect(main(page).locator('[data-slot="review-email"]')).toHaveCount(2);
      await shot('1f-together-check');
      await main(page).locator('[data-easy-group] button').first().click();
      await expect(main(page).locator('blockquote')).toHaveCount(0);
      await shot('1g-together-sent');
      await main(page).locator('a[href="/admin/reviews"]').first().click();
      await link(page, words.question).click();
      await expect(title(page)).toHaveText(words.now);
      await shot('2-returned');
      await main(page).getByRole('link', { name: words.back }).click();
      await expect(main(page).locator('blockquote').first()).toBeVisible();
      await shot('2a-send-back');
      await page.goto('/admin/routes/form_submission/14?at=read.1');
      await expect(title(page)).toHaveText(words.about);
      await expect(link(page, words.forward)).toBeVisible();
      await shot('2b-reading');
      if (device === 'phone') {
        await main(page).locator('summary').first().click();
        await shot('3-sections-open');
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
      const answer = await showApplication(page, language, 'new');
      await page.goto('/admin/routes/form_submission/14?at=read.1');
      const dates = main(page).getByRole('group', { name: words.dates });
      await dates.getByRole('button', { name: words.askThem }).click();
      await dates.getByLabel(/^(Write to|اكتب إلى)/).fill(CHAT[language].asked);
      await dates.getByRole('button', { name: words.sendIt, exact: true }).click();
      await expect(dates.getByRole('listitem')).toHaveCount(1);
      answer(CHAT[language].answer);
      await page.reload();
      await expect(dates.getByRole('listitem')).toHaveCount(2);
      await dates.locator('[data-slot="question-chat"]').scrollIntoViewIfNeeded();
      await shot('12-chat');
      await page.unrouteAll();
      await showApplication(page, language, 'opinions');
      await page.goto('/admin/reviews');
      await expect(main(page).getByRole('tab').first()).toBeVisible();
      await shot('13-list-answered');
      await page.goto('/admin/routes/form_submission/14?at=opinions');
      await expect(main(page).locator('[data-slot="reviewer-note"][aria-current="true"]')).toBeVisible();
      // Going to a note scrolls the page itself at most, never the app around it.
      expect(await main(page).evaluate((element) => {
        let moved = 0;
        for (let up = element.parentElement; up !== null; up = up.parentElement) moved += up.scrollTop;
        return moved;
      })).toBe(0);
      await main(page).getByRole('button', { name: words.leave }).click();
      await link(page, words.nextNote).click();
      await expect(main(page).getByText(OPINION[language])).toBeVisible();
      await shot('13-note-in-place');
      await main(page).locator('[data-slot="reviewer-note"][aria-current="true"]').getByRole('button').first().click();
      await link(page, words.forward).click();
      await expect(title(page)).toHaveText(words.now);
      await shot('14-what-now');
      await main(page).getByRole('link', { name: words.back }).click();
      await expect(main(page).getByRole('textbox').first()).toBeVisible();
      await shot('14b-send-back');
      await main(page).getByRole('button', { name: words.check }).click();
      await expect(main(page).locator('[data-slot="review-email"]')).toBeVisible();
      await shot('14c-letter');
      await page.unrouteAll();
      await showApplication(page, language, 'giving');
      await page.goto('/admin/reviews');
      await expect(main(page)).toContainText(QUESTION[language]);
      await shot('15-list-asked');
      await page.goto('/admin/routes/form_submission/14');
      await expect(main(page)).toContainText(QUESTION[language]);
      await shot('15-asked');
      await page.goto('/admin/routes/form_submission/14?at=think');
      await main(page).locator('label:has(input[type="radio"])').nth(1).click();
      await shot('16-think');
      await main(page).getByRole('textbox').first().fill(OPINION[language]);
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
      await expect(main(page).getByRole('button', { name: words.preview })).toBeVisible();
      await expect(main(page).getByRole('button', { name: words.onPaper })).toBeVisible();
      await shot('22-approve');
      await main(page).getByRole('button', { name: words.yes }).click();
      await main(page).getByRole('button', { name: words.later }).click();
      const ask = page.getByRole('alertdialog');
      await ask.getByText(words.notYet).click();
      await ask.getByText(words.printing).click();
      await shot('22b-not-yet');
      await ask.getByText(words.signed).click();
      await shot('22c-signed');
      await ask.getByRole('button', { name: words.save }).click();
      await expect(ask).toBeHidden();
      await shot('23-certificate');
      await main(page).getByRole('button', { name: words.ready }).click();
      await expect(title(page)).toHaveText(words.told);
      await shot('25-told');
      for (const kind of ['reading', 'asked', 'change', 'refused', 'certificate'] as const) {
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

/** Signing in with the email alone (WHIT-2156). What the server says is made up, so no email is sent. */
test.describe('Pictures of signing in', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  for (const language of ['en', 'ar'] as const) for (const [device, use] of [
    ['phone', { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }],
    ['computer', { viewport: { width: 1280, height: 900 } }],
  ] as const) test(`${device} ${language}`, async ({ browser, baseURL }, testInfo) => {
    const context = await browser.newContext({ baseURL: baseURL!, storageState: { cookies: [], origins: [] }, deviceScaleFactor: 2, ...use });
    await context.addInitScript((code) => localStorage.setItem('i18n_language', code), language);
    const page = await context.newPage();
    await page.route('**/api/v1/auth/sso/providers*', (route) => route.fulfill({ json: { data: [], password_sign_in: true, email_code: true, bot_check: null, sign_up: { workspace: false, join_slug: null, domains: ['example.com'], email_code: true } } }));
    await page.route('**/api/v1/auth/email-code', (route) => route.fulfill({ json: { data: { challenge: 'made-up' } } }));
    await page.route('**/api/v1/auth/email-code/verify', (route) => route.fulfill({ status: 202, json: { requires_2fa: true } }));
    const shot = (name: string) => picture(page, testInfo, `review-${device}-light-${language}-${name}`);
    await page.goto('/login');
    const email = page.locator('#email-code-email');
    await expect(email).toBeVisible();
    await expect(page.locator('#password')).toHaveCount(0);
    await shot('0a-sign-in');
    await email.fill('sara.haddad@example.com');
    await email.press('Enter');
    await expect(page.getByTestId('email-code-verify')).toBeVisible();
    await shot('0b-email-code');
    await page.getByTestId('email-code-verify').locator('input').first().pressSequentially('123456');
    await expect(page.getByTestId('email-code-verify')).toHaveCount(0);
    await shot('0c-app-code');
    await context.close();
  });
});
