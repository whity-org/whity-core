import type { Page } from '@playwright/test';

/**
 * One application on the easy review pages (WHIT-1858), and the list it is in.
 * The app is real; what waits is made up here, so nothing depends on what other
 * specs left in the database, and no template has to be turned on.
 */
export type Case = 'new' | 'changed' | 'returned' | 'decide' | 'opinions' | 'giving';

export const L = (language: 'en' | 'ar') => (en: string, ar: string) => (language === 'ar' ? ar : en);
const ago = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString().slice(0, 19).replace('T', ' ');
const DAY = 24 * 60;

/** What comes back lets the applicant answer in chat; the page reads it when it is loaded again. */
export async function showApplication(page: Page, language: 'en' | 'ar', kind: Case): Promise<(words: string) => void> {
  const l = L(language);
  const me = ((await (await page.request.get('/api/v1/me')).json()) as { user: { id: number } }).user.id;
  const [author, head] = [901, 902];
  const names = { author: l('Sara Haddad', 'سارة حداد'), me: l('Ibrahim Mansour', 'إبراهيم منصور'), head: l('Awss Haddad', 'أوس حداد') };
  const title = l('Evenings and concentration in first-year students', 'الأمسيات والتركيز عند طلبة السنة الأولى');
  const formName = l('Research application', 'طلب بحث');
  const text = (key: string, en: string, ar: string, field_type = 'text') => ({
    field_key: key, field_type, label: { en, ar }, options: [], multi_valued: false, is_required: true, help_text: null, position: 1, section_key: null, validation: null,
  });
  const invite = { was: l('Their lecturer reads out an invitation at the end of a class.', 'يقرأ المحاضر الدعوة في نهاية المحاضرة.'), now: l('A notice in the library. Whoever wants to take part writes to us.', 'إعلان في المكتبة، ومن يرغب يكتب إلينا.') };
  const form = {
    headline: title,
    fields: [
      text('project_title', 'Title of the project', 'عنوان المشروع'),
      text('about', 'What is the project about?', 'ما موضوع المشروع؟', 'textarea'),
      text('dates', 'When does it start and end?', 'متى يبدأ ومتى ينتهي؟'),
      text('who', 'Who takes part?', 'من يشارك؟'),
      text('invite', 'How do you invite them?', 'كيف تدعونهم؟', 'textarea'),
      text('consent', 'The consent form', 'نموذج الموافقة', 'file'),
      text('photo', 'A picture of the room', 'صورة الغرفة', 'file'),
    ],
    sections: [
      { key: 'project', field_keys: ['project_title', 'about', 'dates'], title: { en: 'About the project', ar: 'عن المشروع' }, description: null },
      { key: 'people', field_keys: ['who', 'invite'], title: { en: 'The people taking part', ar: 'المشاركون' }, description: null },
      { key: 'files', field_keys: ['consent', 'photo'], title: { en: 'Files', ar: 'الملفات' }, description: null },
    ],
    hidden: [],
    references: { profile_ref: [], ou_ref: [] },
    files: [
      { id: 1, field_key: 'consent', filename: l('Consent form.pdf', 'نموذج الموافقة.pdf'), content_type: 'application/pdf', byte_size: 48_000 },
      { id: 2, field_key: 'photo', filename: l('Room.png', 'الغرفة.png'), content_type: 'image/png', byte_size: 900 },
    ],
    data: {
      project_title: title,
      about: l('We want to learn how first-year students spend their evenings and how well they concentrate the next morning.', 'نريد أن نعرف كيف يقضي طلبة السنة الأولى أمسياتهم، وكيف يكون تركيزهم في صباح اليوم التالي.'),
      dates: l('From 1 February to 30 May 2027.', 'من 1 شباط إلى 30 أيار 2027.'),
      who: l('120 students, 18 years old or more.', '120 طالبًا وطالبة، أعمارهم 18 سنة فأكثر.'),
      invite: kind === 'changed' ? invite.now : invite.was,
      consent: '1',
      photo: '2',
    },
  };

  const step = (id: number, position: number, label: string, more = {}) => ({
    id, position, rule_kind: 'role', rule_config: { role_id: 3 }, label, decision: false, kind: 'review', decision_quorum: null, satisfied_by: 'act', rejection_count: 0, inputs: [], opinion_role_id: null, first_act_closes: true, ...more,
  });
  const review = l('Coordinator', 'التنسيق');
  const final = l('Final decision', 'القرار النهائي');
  const event = (id: number, over: Record<string, unknown>) => ({ id, step_id: 11, action: 'issued', actor_profile_id: author, note: null, verdict: null, to_author: false, occurred_at: ago(3 * DAY), ...over });
  const item = (id: number, over: Record<string, unknown>) => ({
    id, document_id: null, route_id: 5, step_id: 11, profile_id: me, role: 'step', ou_id: null, parent_recipient_id: null, created_by_event_id: 1, closed_by_event_id: null, open: true, closed_by_delivery: false, created_at: ago(3 * DAY), ...over,
  });
  const summary = SUMMARY[language];
  const passed = event(2, { action: 'forwarded', actor_profile_id: me, occurred_at: ago(DAY) });
  const closed = item(1, { open: false, closed_by_event_id: 2 });
  const [trail, recipients] = {
    new: [[event(1, {})], [item(1, {})]],
    returned: [
      [event(1, {}), passed, event(3, { step_id: 12, action: 'returned', actor_profile_id: head, note: l('Please ask how the team will keep the list of names safe, then send it to me again.', 'يرجى سؤال الفريق كيف سيحفظ قائمة الأسماء، ثم إعادة الطلب إليّ.') })],
      [closed, item(3, { created_by_event_id: 3 })],
    ],
    changed: [
      [event(1, {}), event(2, { action: 'sent_back', actor_profile_id: me, note: l('Please find another way to invite people.', 'يرجى اختيار طريقة أخرى للدعوة.') }), event(3, { action: 'resubmitted' })],
      [closed, item(3, { created_by_event_id: 3 })],
    ],
    opinions: [[event(1, {})], [item(1, {})]],
    giving: [[], []],
    decide: [[event(1, {}), event(2, { action: 'forwarded', actor_profile_id: head, note: summary })], [item(1, { profile_id: head, open: false, closed_by_event_id: 2 }), item(2, { step_id: 12, created_by_event_id: 2 })]],
  }[kind];
  const decides = kind === 'decide';
  // WHIT-1866: approved here, then signed by hand and told.
  let approved = false;
  let place: string | null = null;
  let paper: Record<string, unknown> = { printed: false, signed: false, reason: null, note: null, at: null, by: null };

  // WHIT-1864: one answer that arrived for the coordinator, or the one the reader is asked for.
  const people = { part: 'field:invite', title: { en: 'How do you invite them?', ar: 'كيف تدعونهم؟' } };
  const answered = { overall: 'changes', state: 40, parts: [
    { ...people, original: OPINION[language], decision: null as string | null, text: OPINION[language] as string | null },
    { part: '', title: null, original: l('Well written. The dates fit.', 'مكتوب جيدًا، والمواعيد مناسبة.'), decision: null as string | null, text: l('Well written. The dates fit.', 'مكتوب جيدًا، والمواعيد مناسبة.') as string | null },
  ] };
  let mine: Record<string, unknown> = {
    id: 7, route_id: 5, status: 'waiting', requested_by: names.me, requested_at: ago(DAY), message: QUESTION[language], due_at: ago(-6 * DAY), late: false, answered_at: null, text: null, overall: null, parts: [], guided: true,
  };

  const row = (id: number, headline: string, applicant: string, more: Record<string, unknown> = {}) => ({
    route_id: id, subject_type: 'form_submission', subject_id: id, headline, form: { en: 'Research application', ar: 'طلب بحث' }, reference: null, applicant, sent_at: ago(4 * DAY), since: ago(2 * DAY), state: 'new', from: null, due_at: null, opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null, can_ask: false, message: null, answers: null, settled: null, paper: null, ...more,
  });
  // WHIT-2156: everything the reader has a part in, and how far each one is.
  const emad = l('Emad Nasser', 'عماد ناصر');
  const progress = (id: number, headline: string, applicant: string, done: number, more: Record<string, unknown>) => ({
    route_id: id, subject_type: 'form_submission', subject_id: id, headline, form: { en: 'Research application', ar: 'طلب بحث' }, applicant, sent_at: ago(4 * DAY), since: ago(2 * DAY), with: 'you', people: [], more: 0, decider: names.head, due_at: null, late: false, undecided: 0, sent_notes: 0, outcome: null, paper: null,
    progress: ['sent', 'review', 'reviewers', 'decision', 'certificate'].map((part, i) => ({ part, state: i < done ? 'done' : i === done ? 'now' : 'next' })),
    ...more,
  });
  const everything = [
    progress(14, title, names.author, 1, {}),
    progress(15, l('How people choose food in the canteen', 'كيف يختار الناس طعامهم في المقصف'), l('Yousef Adel', 'يوسف عادل'), 1, { undecided: 3 }),
    progress(19, l('Gardening and mood', 'العناية بالحديقة والمزاج'), l('Rima Odeh', 'ريما عودة'), 2, { with: 'reviewers', people: [emad], due_at: ago(2 * DAY), late: true }),
    progress(20, l('Walking to school', 'المشي إلى المدرسة'), l('Hala Zain', 'هالة زين'), 1, { with: 'applicant', sent_notes: 2 }),
    progress(21, l('Sleep before exams', 'النوم قبل الامتحانات'), l('Majd Taha', 'مجد طه'), 3, { with: 'decision', people: [names.head] }),
    progress(23, l('Drawing and memory', 'الرسم والذاكرة'), l('Lama Adnan', 'لمى عدنان'), 4, { with: 'certificate', people: [names.head], paper: { printed: false, signed: false, reason: 'printing', note: null } }),
    progress(22, l('Sharing a room', 'السكن المشترك'), l('Nour Salem', 'نور سالم'), 5, { with: 'finished', outcome: 'approved' }),
  ];
  const about = (state: { dates?: string; invite?: string; who?: string }) =>
    form.fields.flatMap(({ field_key: field, label }) => (field in state ? [{ field, title: label, notes: field === 'who' ? 0 : 1, state: state[field as keyof typeof state]! }] : []));
  const all = { dates: 'changed', who: 'chat', invite: 'left_out' };
  const settled: Record<string, unknown> = {
    new: { notes: 1, questions: 0, settled: 0, readers: 0, items: about({ dates: 'to_send' }) },
    opinions: { notes: 2, questions: 1, settled: 1, readers: 1, items: about({ ...all, dates: 'left_out', invite: 'to_send' }) },
    changed: { notes: 2, questions: 1, settled: 2, readers: 1, items: about(all) },
    decide: { notes: 2, questions: 1, settled: 2, readers: 1, items: about(all) },
  };
  const questions: (Record<string, unknown> & { messages: Record<string, unknown>[] })[] = [];

  await page.route((url) => /^\/api\/v1\/(me\/reviews(\/all|\/ask(\/people|\/take-back)?)?|routes(\/5\/.*)?|route-opinions\/7\/\w+|route-questions\/3\/\w+)$/.test(url.pathname), (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path.endsWith('/me/reviews/all')) {
      return route.fulfill({ json: { data: kind === 'giving' ? { applications: [], answered: mine.status === 'answered' ? [{ route_id: 5, subject_type: 'form_submission', subject_id: 14, headline: title, form: {}, to: names.me, answered_at: ago(0) }] : [] } : { applications: everything, answered: [] } } });
    }
    // WHIT-2173: several sent to reviewers together. The last one was taken back a moment before.
    if (path.endsWith('/me/reviews/ask/take-back')) return route.fulfill({ json: { data: { taken_back: [81, 82], left: [] } } });
    if (path.endsWith('/me/reviews/ask/people')) {
      const query = new URL(route.request().url()).searchParams;
      const days = Number(query.get('days') ?? 3);
      const routes = (query.get('routes') ?? '').split(',').map(Number);
      const until = new Date(Date.now() + days * DAY * 60_000);
      const email = (n: number) => ({
        language,
        subject: l(`Your opinion is asked for on ${n} applications`, `مطلوب رأيك في ${n} طلبات`),
        body: l(`${names.me} asks for your opinion on ${n} applications. Only the people handling them read your opinion, never the people who applied.`, `طلب منك ${names.me} رأيك في ${n} طلبات. لا يقرأ رأيك إلا من يتولى الطلبات، ولا يصل إلى مقدّميها.`),
        button: l('See the applications', 'اعرض الطلبات'),
      });
      const rest = routes.filter((id) => id !== 19);
      const person = (profile_id: number, name: string, applications: number[], more: Record<string, unknown> = {}) => ({ profile_id, name, applications, asked: [], left_out: [], reading: 0, email: applications.length === 0 ? null : email(applications.length), ...more });
      return route.fulfill({
        json: { data: { days, default_days: 3, due_at: until.toISOString().slice(0, 19).replace('T', ' '), applications: routes, people: [person(903, l('Ahmad Khalil', 'أحمد خليل'), routes), person(904, emad, rest, { asked: routes.filter((id) => id === 19) })] } },
      });
    }
    if (path.endsWith('/me/reviews/ask')) {
      if (route.request().method() === 'POST') {
        const { routes, reviewers } = route.request().postDataJSON() as { routes: number[]; reviewers: number[] };
        const last = routes[routes.length - 1];
        return route.fulfill({ json: { data: { asked: reviewers.map((reviewer_profile_id, i) => ({ id: 81 + i, route_id: routes[0], reviewer_profile_id })), skipped: [{ route_id: last, reviewer_profile_id: null, reason: 'withdrawn' }] } } });
      }
      const can = (id: number, headline: string, applicant: string, more: Record<string, unknown> = {}) => ({ route_id: id, subject_type: 'form_submission', subject_id: id, headline, form: { en: 'Research application', ar: 'طلب بحث' }, reference: null, applicant, sent_at: ago(4 * DAY), can_ask: true, reason: null, asked: [], ...more });
      return route.fulfill({
        json: { data: [
          can(14, title, names.author),
          can(16, l('Reading aloud and memory', 'القراءة بصوت مسموع والذاكرة'), l('Dina Karam', 'دينا كرم')),
          can(19, l('Gardening and mood', 'العناية بالحديقة والمزاج'), l('Rima Odeh', 'ريما عودة'), { asked: [emad] }),
          can(17, l('Music while studying', 'الموسيقى أثناء الدراسة'), l('Ziad Hatem', 'زياد حاتم')),
          can(18, l('Light in classrooms', 'الإضاءة في القاعات'), l('Faris Amin', 'فارس أمين'), { can_ask: false, reason: 'decide' }),
        ] },
      });
    }
    if (path.endsWith('/settled')) return route.fulfill({ json: { data: settled[kind] ?? { notes: 0, questions: 0, settled: 0, readers: 0, items: [] } } });
    if (path.endsWith('/questions')) {
      if (route.request().method() === 'POST') {
        const { field, text: words } = route.request().postDataJSON() as { field: string; text: string };
        questions.push({ id: 3, field, title: form.fields.find((one) => one.field_key === field)?.label ?? null, open: true, answered: false, waits_for_applicant: true, messages: [{ id: 1, mine: true, from_applicant: false, name: names.me, text: words, at: ago(0) }] });
        return route.fulfill({ status: 201, json: { data: { id: 3 } } });
      }
      return route.fulfill({ json: { data: { can_ask: true, applicant: names.author, emailed: true, questions } } });
    }
    if (path.endsWith('/route-questions/3/close')) {
      questions[0] = { ...questions[0], open: false, waits_for_applicant: false };
      return route.fulfill({ json: { data: { ok: true } } });
    }
    if (path.endsWith('/7/answer')) {
      const { overall, parts } = route.request().postDataJSON() as { overall: string; parts: { part: string; text: string }[] };
      mine = { ...mine, status: 'answered', answered_at: ago(0), overall, parts: parts.map((one) => ({ ...one, title: form.fields.find((field) => `field:${field.field_key}` === one.part)?.label ?? null })) };
      return route.fulfill({ json: { data: { ok: true } } });
    }
    if (path.endsWith('/7/note')) {
      const { decision, text: words, part } = route.request().postDataJSON() as { decision: string; text: string | null; part: string };
      answered.parts = answered.parts.map((one) => (one.part === part ? { ...one, decision, text: decision === 'edited' ? words : decision === 'kept' ? one.original : null } : one));
      answered.state += 1;
      return route.fulfill({ json: { data: { ok: true } } });
    }
    if (kind === 'giving' && path.endsWith('/me/reviews')) {
      return route.fulfill({
        json: { data: mine.status === 'answered' ? [] : [row(14, title, names.author, { applicant: null, state: 'give_opinion', from: names.me, due_at: mine.due_at, message: QUESTION[language] })] },
      });
    }
    if (kind === 'opinions' && path.endsWith('/opinions')) {
      const undecided = answered.parts.some((one) => one.decision === null) ? 1 : 0;
      const reviewer = (id: number, profile_id: number, name: string, more: Record<string, unknown>) => ({
        id, step_id: 11, reviewer: { profile_id, name }, requested_by: { profile_id: me, name: names.me }, requested_at: ago(3 * DAY), message: QUESTION[language], due_at: ago(-4 * DAY), status: 'answered', late: false, answered_at: ago(DAY), subject_version: 1, used: false, can_cancel: false, decision: null, text: null, original: null, history: [], ...more,
      });
      return route.fulfill({
        json: { data: { can_ask: true, default_days: 7, undecided, note: '', reviewers: [{ profile_id: 903, name: l('Ahmad Khalil', 'أحمد خليل') }], nobody: null, opinions: [
          reviewer(7, 904, l('Emad Nasser', 'عماد ناصر'), { ...answered, can_decide: true }),
          reviewer(8, 905, l('Rana Karam', 'رنا كرم'), { overall: 'good', parts: [], state: 0, can_decide: false }),
        ] } },
      });
    }
    if (path.endsWith('/me/reviews')) {
      return route.fulfill({
        json: {
          data: [
            row(14, title, names.author, kind === 'new' ? { can_ask: true } : kind === 'opinions' ? { state: kind, opinions: { undecided: 1, waiting: 0 }, answers: { people: [{ name: emad, overall: 'changes', notes: 2 }], sections: [{ title: { en: 'The people taking part', ar: 'المشاركون' }, notes: 1 }, { title: null, notes: 1 }] , notes: 2 } } : { state: kind, from: names.head }),
            row(16, l('Reading aloud and memory', 'القراءة بصوت مسموع والذاكرة'), l('Dina Karam', 'دينا كرم'), { state: 'changed' }),
            row(15, l('How people choose food in the canteen', 'كيف يختار الناس طعامهم في المقصف'), l('Yousef Adel', 'يوسف عادل'), { state: 'opinions', opinions: { undecided: 3, waiting: 0 }, answers: { people: [{ name: emad, overall: 'changes', notes: 3 }], sections: [{ title: { en: 'The people taking part', ar: 'المشاركون' }, notes: 3 }] , notes: 3 } }),
            row(17, l('Music while studying', 'الموسيقى أثناء الدراسة'), l('Ziad Hatem', 'زياد حاتم')),
            row(18, l('Light in classrooms', 'الإضاءة في القاعات'), l('Faris Amin', 'فارس أمين')),
            row(19, l('Gardening and mood', 'العناية بالحديقة والمزاج'), l('Rima Odeh', 'ريما عودة'), { state: 'asked', opinions: { undecided: 0, waiting: 2 }, with_reviewers: { people: [emad, l('Ahmad Khalil', 'أحمد خليل')], answered: 0, due_at: ago(-5 * DAY) } }),
          ],
        },
      });
    }
    if (path.endsWith('/where')) {
      return route.fulfill({
        json: {
          data: {
            next: decides ? null : { stage: final, position: 2, asks: 'decide', people: [{ profile_id: head, name: names.head }], total: 1, told: 0, leaves_out: [], final_document: false, problem: null },
            return_to: null,
            now: approved && place !== null ? { state: 'finished', stage: final, position: 2, people: [], more: 0, since: ago(0), outcome: 'approved' } : { state: 'waiting', stage: decides ? final : review, position: decides ? 2 : 1, people: [names.me], more: 0, since: ago(DAY), outcome: null },
            take_back: null,
          },
        },
      });
    }
    if (path.endsWith('/decide')) {
      return route.fulfill({
        json: {
          data: {
            certificate: true, passed_on_by: names.head, return_to: names.head, emailed: true, approved: null, preview: true,
            refused: {
              language,
              subject: `${l('Not approved: ', 'لم تتم الموافقة: ')}${formName}`,
              heading: l('Not approved', 'لم تتم الموافقة'),
              lines: [l(`Hello ${names.author}, Example Research Centre decided on your ${formName} on 24 December 2026.`, `مرحباً ${names.author}، أصدرت جهة المثال للأبحاث قرارها بشأن ${formName} في 24 كانون الأول 2026.`)],
              rows: [{ label: l('Decision', 'القرار'), value: l('Not approved', 'لم تتم الموافقة') }],
              button: l('See what you sent', 'اعرض ما أرسلته'),
              footnote: null,
            },
          },
        },
      });
    }
    if (path.endsWith('/certificate/preview')) return route.fulfill({ json: { data: { pages: [ONE_PICTURE] } } });
    if (path.endsWith('/5/paper')) return route.fulfill({ contentType: 'application/pdf', body: ONE_PAGE });
    if (path.endsWith('/certificate/paper')) {
      paper = { reason: null, note: null, ...(route.request().postDataJSON() as Record<string, unknown>), at: ago(0), by: names.me };
      return route.fulfill({ json: { data: paper } });
    }
    if (path.endsWith('/certificate')) {
      if (route.request().method() === 'POST') {
        place = (route.request().postDataJSON() as { place: string }).place;
        return route.fulfill({ json: { data: { emailed: true } } });
      }
      return route.fulfill({
        json: {
          data: {
            document: 'ready', place: PLACE[language], told: null, paper, emailed: true,
            email: {
              language,
              subject: `${l('Your certificate is ready: ', 'شهادتك جاهزة: ')}${title}`,
              heading: l('Your certificate is ready', 'شهادتك جاهزة'),
              before: l(`Hello ${names.author}, “`, `مرحباً ${names.author}، تمت الموافقة على «`),
              title,
              after: l('” is approved. The signed certificate waits for you here:', '». الشهادة الموقّعة بانتظارك هنا:'),
              button: l('See what you sent', 'اعرض ما أرسلته'),
            },
          },
        },
      });
    }
    if (path.endsWith('/pass-on')) {
      return route.fulfill({
        json: {
          data: {
            people: [{ profile_id: head, name: names.head, emailed: true }],
            total: 1,
            decides: true,
            problem: null,
            email: {
              language,
              subject: `${l('An application waits for your decision: ', 'طلب ينتظر قرارك، ')}${title}`,
              heading: l('An application waits for your decision', 'طلب ينتظر قرارك'),
              before: l(`${names.me} sent you this application: `, `وصلك من ${names.me} هذا الطلب: `),
              title,
              after: l(`, from ${names.author}.`, `، مقدَّم من ${names.author}.`),
              button: l('Read the application', 'اقرأ الطلب'),
            },
          },
        },
      });
    }
    if (path.endsWith('/send-back')) {
      return route.fulfill({
        json: {
          data: {
            emailed: true,
            email: {
              language,
              subject: `${l('Changes needed: ', 'مطلوب تعديل: ')}${formName}`,
              heading: l('Please change something first', 'مطلوب تعديل قبل المتابعة'),
              before: l(`Hello ${names.author}, Whity read your `, `مرحباً ${names.author}، اطلعت Whity على `),
              title: formName,
              after: l(' and asks for this:', ' وتطلب ما يلي:'),
              button: l('Change it and send it again', 'عدّل وأعد الإرسال'),
              footnote: l('Your answers and files are still there. Change only what is needed, then send it again.', 'إجاباتك وملفاتك محفوظة. عدّل المطلوب فقط ثم أرسله مرة أخرى.'),
              reference: null,
            },
          },
        },
      });
    }
    if (path.endsWith('/ask')) {
      const days = Number(new URL(route.request().url()).searchParams.get('days') ?? 7);
      const person = (profile_id: number, name: string, more = {}) => ({ profile_id, name, asked: false, reading: 0, emailed: true, language, ...more });
      return route.fulfill({
        json: {
          data: {
            days,
            default_days: 7,
            due_at: ago(-days * DAY),
            people: [person(903, l('Ahmad Khalil', 'أحمد خليل'), { reading: 2 }), person(904, l('Emad Nasser', 'عماد ناصر')), person(905, l('Rana Karam', 'رنا كرم'), { asked: true })],
            invited: [{ id: 3, address: 'sa•••@example.edu', sent_at: ago(3 * DAY), can_remind: true }],
            emails: [{
              language,
              subject: `${l('Your opinion is asked for: ', 'مطلوب رأيك: ')}${formName}`,
              body: l(`${names.me} asks for your opinion on an application: “${formName}”. The last day is 30 December 2026. Only the people handling it read your opinion, never the person who applied.`, `طلب منك ${names.me} رأيك في طلب من نموذج «${formName}». آخر يوم للرد 30 كانون الأول 2026. لا يقرأ رأيك إلا من يتولى الطلب، ولا يصل إلى مقدّمه.`),
              button: l('Read it and send your opinion', 'اقرأ وأرسل رأيك'),
            }],
          },
        },
      });
    }
    if (path.endsWith('/remind')) return route.fulfill({ json: { data: { ok: true } } });
    if (path.endsWith('/notes')) return route.fulfill({ json: { data: route.request().method() === 'PUT' ? { ok: true } : { notes: { dates: NOTE[language] } } } });
    if (path.endsWith('/actions')) {
      approved = (route.request().postDataJSON() as { verdict?: string }).verdict === 'approved';
      return route.fulfill({ json: { data: {} } });
    }
    if (path.endsWith('/opinions')) return route.fulfill({ json: { data: { can_ask: true, default_days: 7, undecided: 0, note: '', reviewers: [{ profile_id: 903, name: l('Ahmad Khalil', 'أحمد خليل') }], opinions: [] } } });
    if (/\/files\/\d+$/.test(path)) return route.fulfill({ contentType: 'image/png', body: Buffer.from(PIXELS, 'base64') });
    if (kind === 'giving') {
      return route.fulfill({ json: { data: { subject: { type: 'form_submission', id: 14, title: formName, document_id: null, version: 1, can_send_back: false, form }, routes: [], people: {}, my_opinions: [mine] } } });
    }
    return route.fulfill({
      json: {
        data: {
          subject: { type: 'form_submission', id: 14, title: formName, document_id: null, version: 1, can_send_back: true, author_profile_id: author, form },
          routes: [{
            id: 5, document_id: null, title: formName, created_by: author, created_at: ago(3 * DAY), default_quorum: 'all', edges: [], values: [], can_send_back: true, finalisation: null, superseded_by_route_id: null,
            guided: true, my_item: approved ? null : { step_id: decides ? 12 : 11, on_behalf_of: null },
            certificate: decides ? { approved, told_at: place === null ? null : ago(0), told_by: place === null ? null : me, place, can_tell: approved && place === null } : null,
            steps: [step(11, 1, review, { opinion_role_id: 8, opinion_days: 7 }), step(12, 2, final, { decision: true, kind: 'decide' }), step(13, 3, l('Certificate', 'الشهادة'), { kind: 'finalise' })],
            recipients: approved ? recipients.map((one) => ({ ...one, open: false })) : recipients,
            changes: { seen_version: kind === 'changed' ? 1 : null, current_version: 2, changes: kind === 'changed' ? [{ key: 'invite', before: invite.was, after: invite.now }] : [] },
            trail: approved ? [...trail, event(4, { step_id: 12, action: 'acknowledged', actor_profile_id: me, verdict: 'approved', occurred_at: ago(0) })] : trail,
          }],
          people: { [String(me)]: names.me, [author]: names.author, [head]: names.head },
          my_opinions: [],
        },
      },
    });
  });
  return (words) => {
    questions[0]!.messages.push({ id: 2, mine: false, from_applicant: true, name: names.author, text: words, at: ago(0) });
    Object.assign(questions[0]!, { answered: true, waits_for_applicant: false });
  };
}

/** WHIT-1867: the same application, as the person who sent it reads it. */
export async function showMine(page: Page, language: 'en' | 'ar', kind: 'reading' | 'asked' | 'change' | 'refused' | 'certificate'): Promise<void> {
  const l = L(language);
  const text = (field_key: string, en: string, ar: string, field_type = 'text') => ({ field_key, field_type, label: { en, ar }, options: [], multi_valued: false, is_required: true, help_text: null, position: 1, visible_when: null });
  const [first, second, third] = ({ reading: ['done', 'current', 'waiting'], asked: ['current', 'waiting', 'waiting'], change: ['sent_back', 'waiting', 'waiting'], refused: ['done', 'not_approved', 'waiting'], certificate: ['done', 'done', 'done'] } as const)[kind];
  const stage = (position: number, label: string, status: string, more = {}) => ({ position, label, status, outcome: null, ...more });
  const note = kind === 'change' ? { kind: 'sent_back', note: `${l('When does it start and end?', 'متى يبدأ ومتى ينتهي؟')}\n${l('Please start after the exams.', 'يرجى البدء بعد الامتحانات.')}` } : kind === 'refused' ? { kind: 'not_approved', note: REASON[language] } : null;
  const title = l('Evenings and concentration in first-year students', 'الأمسيات والتركيز عند طلبة السنة الأولى');
  await showAsked(page, language, kind === 'asked');
  await page.route((url) => url.pathname === '/api/v1/me/form-submissions/14', (route) =>
    route.fulfill({
      json: {
        data: {
          id: 14, tenant_id: 1, form_id: 7, form_version: 1, form_version_now: 1, form_key: 'research', form_name: { en: 'Research application', ar: 'طلب بحث' }, submitted_by_profile_id: 901, document_id: null, reference: 'R-0014', submitted_at: ago(3 * DAY),
          state: kind === 'refused' ? 'not approved' : kind === 'certificate' ? 'completed' : kind === 'change' ? 'sent back' : 'in progress',
          data: { project_title: title, dates: l('From 1 February to 30 May 2027.', 'من 1 شباط إلى 30 أيار 2027.'), consent: true },
          fields: [text('project_title', 'Title of the project', 'عنوان المشروع'), text('dates', 'When does it start and end?', 'متى يبدأ ومتى ينتهي؟'), text('consent', 'Consent form', 'نموذج الموافقة', 'file')],
          files: [{ id: 1, field_key: 'consent', filename: l('Consent form.pdf', 'نموذج الموافقة.pdf'), content_type: 'application/pdf', byte_size: 48_000 }],
          reading: { headline: title, hidden: [], references: {}, sections: [{ key: 'project', title: { en: 'About the project', ar: 'عن المشروع' }, description: null, field_keys: ['project_title', 'dates'] }, { key: 'files', title: { en: 'Files', ar: 'الملفات' }, description: null, field_keys: ['consent'] }] },
          progress: {
            state: kind === 'refused' ? 'not approved' : kind === 'certificate' ? 'completed' : kind === 'change' ? 'sent back' : 'in progress',
            stages: [stage(1, l('Coordinator', 'التنسيق'), first), stage(2, l('Final decision', 'القرار النهائي'), second), stage(3, l('Certificate', 'الشهادة'), third, { kind: 'finalise' })],
            notes: note === null ? [] : [{ ...note, stage: null, at: ago(DAY) }],
            can_resubmit: kind === 'change', resume_from: null, shows_reviewers: false, final_document: null, easy: true, route_id: 5,
            certificate: kind === 'certificate' ? { told_at: ago(DAY), place: PLACE[language] } : null,
          },
        },
      },
    }),
  );
}

/** What the office asked the applicant about one of their answers. */
async function showAsked(page: Page, language: 'en' | 'ar', open: boolean): Promise<void> {
  const messages = [{ id: 1, mine: false, from_applicant: false, name: null, text: CHAT[language].asked, at: ago(40) }];
  const questions = [{ id: 3, field: 'dates', title: { en: 'When does it start and end?', ar: 'متى يبدأ ومتى ينتهي؟' }, open: true, answered: false, waits_for_applicant: true, messages }];
  await page.route((url) => url.pathname === '/api/v1/routes/5/questions', (route) => route.fulfill({ json: { data: { can_ask: false, applicant: null, emailed: false, questions: open ? questions : [] } } }));
}

/** One route template in the editor. What was sent to change it is in the list it returns. */
export async function showRoute(page: Page, language: 'en' | 'ar', problems: { code: string; position: number | null }[] = []): Promise<unknown[]> {
  const l = L(language);
  const step = (position: number, label: string, decision: boolean) => ({
    position, rule_kind: 'role', rule_config: { role_id: 1 }, label, decision, decision_quorum: null, satisfied_by: 'act', allow_send_back: !decision, inputs: [], exclude_named_in: [], opinion_role_id: null, opinion_days: 7, first_act_closes: true, canvas_x: 0, canvas_y: position * 160,
  });
  const template = {
    id: 9, name: l('Research applications', 'طلبات البحث'), description: null, step_count: 2, usage_count: 0, created_by: null, created_at: ago(DAY), updated_at: ago(DAY),
    default_quorum: 'all', max_steps: 20, steps: [step(1, l('Coordinator', 'التنسيق'), false), step(2, l('Final decision', 'القرار النهائي'), true)], edges: [], guided_review: false, guided_problems: problems,
  };
  const changes: unknown[] = [];
  await page.route((url) => url.pathname === '/api/v1/document-route-templates/9', (route) => {
    if (route.request().method() === 'PATCH') changes.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: template } });
  });
  return changes;
}

export const SUMMARY = {
  en: 'The consent form and the way people are invited are clear. I suggest approving it.',
  ar: 'نموذج الموافقة وطريقة الدعوة واضحان. أقترح الموافقة.',
};

export const REASON = { en: 'The lecturer still invites the students. They can’t say no freely.', ar: 'ما زال المحاضر يدعو الطلبة، ولا يستطيعون الرفض بحرية.' };
export const PLACE = { en: 'The committee’s office, Sunday to Thursday, 9 to 2.', ar: 'مكتب اللجنة، من الأحد إلى الخميس، من 9 إلى 2.' };
export const QUESTION = { en: 'Is the way they invite people fair?', ar: 'هل طريقة دعوة المشاركين منصفة؟' };
export const OPINION = { en: 'The lecturer reads out the invitation. Students may feel they have to say yes.', ar: 'يقرأ المحاضر الدعوة، وقد يشعر الطلبة بأن عليهم القبول.' };
export const CHAT = {
  en: { asked: 'Can it start after the exams?', answer: 'Yes, in the second week of February.' },
  ar: { asked: 'هل يمكن البدء بعد الامتحانات؟', answer: 'نعم، في الأسبوع الثاني من شباط.' },
};
export const NOTE = { en: 'Ask if it can start after the exams.', ar: 'أسأل إن كان يمكن البدء بعد الامتحانات.' };

/** Two by two pixels, which a browser draws as a picture. */
const PIXELS = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGP4//8/AwMDAAv+Af8xqR3rAAAAAElFTkSuQmCC';

/** An empty page. */
const ONE_PICTURE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
const ONE_PAGE = '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 595 842]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF';
