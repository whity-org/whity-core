/**
 * The easy review pages (WHIT-1858, WHIT-1859): whose first page they are, where
 * the application is in every case, reading it section by section, passing it
 * on with a summary, the list, and the admin's switch.
 */
import React from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = '';
const mockRouter = { push: jest.fn(), replace: jest.fn() };
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => mockRouter }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import { EasyReviewSwitch } from '@/app/(protected)/admin/document-route-templates/[id]/easy-review-switch';
import { GuidedReview } from '@/components/guided-review/guided-review';
import { guidedRoute, numbered, readingSections, type GuidedForm, type GuidedRoute, type GuidedView } from '@/components/guided-review/model';
import { ReviewsList } from '@/components/guided-review/reviews-list';

const ME = 11;
const AUTHOR = 10;
const HEAD = 12;

type Item = GuidedRoute['recipients'][number];
const item = (over: Partial<Item>): Item =>
  ({ id: 1, route_id: 5, step_id: 21, profile_id: ME, role: 'step', open: true, created_by_event_id: 1, closed_by_event_id: null, ...over }) as Item;
const event = (over: Partial<GuidedRoute['trail'][number]>): GuidedRoute['trail'][number] => ({ id: 1, step_id: 21, action: 'issued', actor_profile_id: AUTHOR, note: null, verdict: null, occurred_at: '2026-12-20 08:00:00', ...over });
const stage = (id: number, position: number, over: Record<string, unknown> = {}) => ({ id, position, label: null, decision: false, kind: 'review', opinion_role_id: null, ...over });

function route(over: Partial<GuidedRoute> = {}): GuidedRoute {
  return {
    id: 5,
    guided: true,
    my_item: { step_id: 21, on_behalf_of: null },
    steps: [stage(21, 1, { label: 'First review', opinion_role_id: 8 }), stage(22, 2, { label: 'Final decision', decision: true, kind: 'decide' }), stage(23, 3, { label: 'Certificate', kind: 'finalise' })],
    edges: [],
    recipients: [item({})],
    trail: [event({})],
    changes: { seen_version: null, current_version: 1, changes: [] },
    finalisation: null,
    ...over,
  } as unknown as GuidedRoute;
}

const field = (field_key: string, label: string, over: Record<string, unknown> = {}) => ({ field_key, label: { en: label }, field_type: 'text', options: [], multi_valued: false, position: 1, help_text: null, is_required: false, ...over });
const form = {
  fields: [field('project_title', 'Title'), field('lead', 'Who leads it?', { field_type: 'profile_ref' }), field('minors', 'Do minors take part?'), field('paper', 'The questions', { field_type: 'file' })],
  sections: [
    { key: 'a', field_keys: ['project_title', 'lead'], title: { en: 'The project' }, description: null },
    { key: 'b', field_keys: ['minors'], title: { en: 'Minors' }, description: null },
    { key: 'c', field_keys: ['paper'], title: { en: 'Files' }, description: null },
  ],
  hidden: ['minors'],
  files: [{ id: 3, field_key: 'paper', filename: 'questions.pdf', content_type: 'application/pdf' }],
  data: { project_title: 'Orbit study', lead: '77', paper: '3' },
  headline: 'Orbit study',
  references: { profile_ref: [{ value: '77', label: 'Ibrahim Mansour' }] },
} as unknown as GuidedForm;

const view = (one: GuidedRoute, over: Partial<GuidedView> = {}) =>
  ({
    subject: { id: 14, title: 'Research request', author_profile_id: AUTHOR, form },
    routes: [one],
    people: { [AUTHOR]: 'Huda Saleh', [ME]: 'Rana Coordinator', [HEAD]: 'Lina Head' },
    my_opinions: [],
    ...over,
  }) as GuidedView & { subject: { form: GuidedForm } };

describe('whose first page it is', () => {
  it('is for people who hold or held a stage where it is turned on', () => {
    expect(guidedRoute(view(route()), ME)?.id).toBe(5);
    expect(guidedRoute(view(route({ my_item: null, recipients: [item({ open: false })] })), ME)?.id).toBe(5);
    // Standing in for somebody away: the item isn't in their own name.
    expect(guidedRoute(view(route({ recipients: [item({ profile_id: 99 })], my_item: { step_id: 21, on_behalf_of: 'Sam' } })), ME)?.id).toBe(5);
  });

  it('is nobody else’s', () => {
    expect(guidedRoute(view(route({ guided: false })), ME)).toBeNull();
    expect(guidedRoute(view(route({ my_item: null, recipients: [item({ profile_id: 99 })] })), ME)).toBeNull();
    expect(guidedRoute(view(route({ my_item: null, recipients: [item({ role: 'author' })] })), ME)).toBeNull();
    expect(guidedRoute(view(route({ superseded_by_route_id: 6 })), ME)).toBeNull();

  });
});

it('takes a question’s own number out of its words, and nothing else', () => {
  expect(numbered('3.6 Where are they recruited?')).toEqual(['3.6', 'Where are they recruited?']);
  expect(numbered('1.2a) When does it start?')).toEqual(['1.2a', 'When does it start?']);
  expect(numbered('2026 budget')).toEqual(['', '2026 budget']);
});

it('leaves out the questions that weren’t asked, and a section left empty by it', () => {
  expect(readingSections(form).map((section) => section.fields.map((one) => one.field_key))).toEqual([['project_title', 'lead'], ['paper']]);
});

const json = (body: unknown, status = 200) => Promise.resolve({ ok: status < 300, status, json: async () => body });
let answers: Record<string, (init?: RequestInit) => Promise<unknown>>;
beforeEach(() => {
  mockSearch = '';
  answers = {};
  mockFetch.mockReset();
  mockFetch.mockImplementation((url: string, init?: RequestInit) => {
    // The longest that fits: `/ask/…/remind` is not `/ask`.
    const path = Object.keys(answers).filter((one) => url.includes(one)).sort((a, b) => b.length - a.length)[0];
    return path ? answers[path](init) : json({}, 404);
  });
});

function show(one: GuidedRoute) {
  return render(<GuidedReview view={view(one)} route={one} viewerId={ME} version={0} onChanged={jest.fn()} />);
}

describe('reading', () => {
  it('shows one section, with names for people, and the way on', async () => {
    show(route());
    expect(screen.getByRole('heading', { level: 1, name: 'The project' })).toHaveFocus();
    expect(screen.getByText('Section 1 of 2', { selector: 'p' })).toBeInTheDocument();
    expect(screen.getByText('Ibrahim Mansour')).toBeInTheDocument();
    expect(screen.queryByText('77')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Next section' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=read.2');
    // The way on is there from the first section.
    expect(screen.getByRole('link', { name: 'Forward or send back' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=choose');
    expect(screen.getByText('Orbit study', { selector: '[data-slot="review-head"] *' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', '/admin/routes/form_submission/14?whole=1');
    await waitFor(() => expect(mockFetch).toHaveBeenCalled());
  });

  it('ends at what happens with it, or at the decision', () => {
    mockSearch = 'at=read.2';
    show(route()).unmount();
    show(route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22 })] }));
    expect(screen.getByRole('link', { name: 'Make the decision' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=decide');
  });

  it('starts with the question when it was returned, and says for whom somebody stands in', async () => {
    show(route({ my_item: { step_id: 21, on_behalf_of: 'Sam Away' }, recipients: [item({ created_by_event_id: 3 })], trail: [event({}), event({ id: 3, step_id: 22, action: 'returned', actor_profile_id: HEAD, note: 'What about storage?' })] }));
    expect(await screen.findByText('Returned by Lina Head:')).toBeInTheDocument();
    expect(screen.getByText('What about storage?')).toBeInTheDocument();
    expect(screen.getByText('Sam Away is away, so this waits for you.')).toBeInTheDocument();
  });

  it('opens on what to do with it when it was returned, sending it back first', async () => {
    const back = { can_send_back: true, recipients: [item({ created_by_event_id: 3 })], trail: [event({}), event({ id: 3, step_id: 22, action: 'returned', actor_profile_id: HEAD, note: 'What about storage?' })] } as Partial<GuidedRoute>;
    show(route(back));
    expect(await screen.findByRole('heading', { level: 1, name: 'What should happen now?' })).toBeInTheDocument();
    expect(screen.getByText('What about storage?')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: /Send it/ })[0]).toHaveAttribute('href', '/admin/routes/form_submission/14?at=back');
    expect(screen.getByRole('link', { name: 'Back to the application' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=read.1');
  });

  it('starts with what changed when it came back from the applicant', () => {
    show(
      route({
        recipients: [item({ created_by_event_id: 4 })],
        trail: [event({}), event({ id: 3, action: 'sent_back', actor_profile_id: ME, note: 'Say who leads it.' }), event({ id: 4, action: 'resubmitted' })],
        changes: { seen_version: 1, current_version: 2, changes: [{ key: 'lead', before: '78', after: '77' }] },
      }),
    );
    expect(screen.getByRole('heading', { level: 1, name: 'What changed since you sent it back' })).toBeInTheDocument();
    expect(screen.getByText('Say who leads it.')).toBeInTheDocument();
    expect(screen.getByText('A former member')).toBeInTheDocument();
    expect(screen.getByText('Ibrahim Mansour')).toBeInTheDocument();
  });

  it('says who has it when it is no longer theirs', async () => {
    answers['/where'] = () => json({ data: { next: null, now: { state: 'waiting', stage: 'Final decision', position: 2, people: ['Lina Head'], more: 0, since: null, outcome: null }, take_back: null, return_to: null } });
    show(route({ my_item: null, recipients: [item({ open: false })] }));
    expect(await screen.findByText('With Lina Head, Final decision')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Forward or send back' })).not.toBeInTheDocument();
  });
});

describe('notes beside the answers', () => {
  const sent = () => mockFetch.mock.calls.filter(([url, init]) => String(url).endsWith('/notes') && (init as RequestInit | undefined)?.method === 'PUT').map(([, init]) => JSON.parse(String((init as RequestInit).body)));
  const reading = (one: GuidedRoute = route()) => <GuidedReview view={view(one)} route={one} viewerId={ME} version={0} onChanged={jest.fn()} />;
  beforeEach(() => {
    mockSearch = 'at=read.1';
    let kept: Record<string, string> = { lead: 'Is this the right person?' };
    answers['/notes'] = (init?: RequestInit) => {
      if (init?.method !== 'PUT') return json({ data: { notes: kept } });
      const { field: key, text } = JSON.parse(String(init.body)) as { field: string; text: string };
      kept = { ...kept, [key]: text };
      return json({ data: { ok: true } });
    };
  });

  it('are saved when the writer leaves them, and are there on the next page and back', async () => {
    const user = userEvent.setup();
    const { rerender } = render(reading());
    const title = await screen.findByRole('group', { name: 'Title' });
    expect(await within(screen.getByRole('group', { name: 'Who leads it?' })).findByLabelText('Your note')).toHaveValue('Is this the right person?');

    await user.click(within(title).getByRole('button', { name: 'Add a note' }));
    const box = within(title).getByLabelText('Your note');
    expect(box).toHaveFocus();
    await user.type(box, 'Clear.');
    await user.tab();
    expect(await within(title).findByText('Saved. The applicant reads it when you send the application back.')).toBeInTheDocument();
    expect(sent()).toEqual([{ field: 'project_title', text: 'Clear.' }]);

    mockSearch = 'at=read.2';
    rerender(reading());
    mockSearch = 'at=read.1';
    rerender(reading());
    expect(within(screen.getByRole('group', { name: 'Title' })).getByLabelText('Your note')).toHaveValue('Clear.');
  });

  it('say when they are not saved, and can be saved again', async () => {
    const user = userEvent.setup();
    render(reading());
    const lead = await screen.findByRole('group', { name: 'Who leads it?' });
    const works = answers['/notes'];
    answers['/notes'] = () => json({}, 503);
    await user.type(await within(lead).findByLabelText('Your note'), ' Yes');
    await user.tab();
    expect(await within(lead).findByRole('alert')).toHaveTextContent('This note is not saved.');
    answers['/notes'] = works;
    await user.click(within(lead).getByRole('button', { name: 'Try again' }));
    expect(await within(lead).findByText('Saved. The applicant reads it when you send the application back.')).toBeInTheDocument();
    expect(sent().at(-1)).toEqual({ field: 'lead', text: 'Is this the right person? Yes' });
  });

  it('are not for whoever decides, nor for somebody it is no longer with', async () => {
    const { unmount } = render(reading(route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22 })] })));
    unmount();
    render(reading(route({ my_item: null, recipients: [item({ open: false })] })));
    await screen.findByText('Orbit study', { selector: '[data-slot="answer"] *' });
    expect(screen.queryByRole('button', { name: 'Add a note' })).not.toBeInTheDocument();
    expect(mockFetch.mock.calls.filter(([url]) => String(url).endsWith('/notes'))).toEqual([]);
  });
});

describe('passing it on', () => {
  const BASE = '/admin/routes/form_submission/14';
  const next = { stage: 'Final decision', position: 2, asks: 'decide', people: [{ profile_id: HEAD, name: 'Lina Head' }], total: 1, told: 0, leaves_out: [], final_document: false, problem: null };
  const email = { language: 'en', subject: 'An application waits for your decision: Orbit study', heading: 'An application waits for your decision', before: 'Rana sent you this application: ', title: 'Orbit study', after: ', from Huda Saleh.', button: 'Read the application' };
  const plan = (over: Record<string, unknown> = {}) => ({ data: { people: [{ profile_id: HEAD, name: 'Lina Head', emailed: true }], total: 1, decides: true, problem: null, email, ...over } });
  const acted = () => mockFetch.mock.calls.filter(([url]) => String(url).includes('/actions'));
  const open = (at: string) => {
    mockSearch = `at=${at}`;
  };
  beforeEach(() => {
    mockRouter.push.mockReset();
    mockRouter.replace.mockReset();
    answers['/where'] = () => json({ data: { next, now: null, take_back: null, return_to: null } });
    answers['/opinions'] = () => json({ data: { can_ask: true, default_days: 7, undecided: 1, note: '', reviewers: [], opinions: [{ id: 1, status: 'waiting', reviewer: { profile_id: 30, name: 'Reviewer 1' } }] } });
    answers['/pass-on'] = () => json(plan());
    answers['/me/reviews'] = () => json({ data: [{ route_id: 5, subject_type: 'form_submission', subject_id: 14 }, { route_id: 6, subject_type: 'form_submission', subject_id: 15 }] });
    answers['/actions'] = () => json({ data: {} });
  });
  const element = (onChanged = jest.fn(), one = route({ can_send_back: true })) => <GuidedReview view={view(one)} route={one} viewerId={ME} version={0} onChanged={onChanged} />;

  it('names who hears what on every choice, and what is still open', async () => {
    open('choose');
    answers['/questions'] = () => json({ data: { can_ask: true, applicant: 'Huda Saleh', emailed: true, questions: [] } });
    render(element());
    expect(await screen.findByRole('link', { name: /Send it to Lina Head for the decision.*You add a short summary\..*Lina Head gets an email/ })).toHaveAttribute('href', `${BASE}?at=final`);
    expect(screen.getByRole('link', { name: /Ask another reviewer/ })).toHaveAttribute('href', `${BASE}?at=ask`);
    expect(await screen.findByRole('link', { name: /Send it back to the applicant.*Huda Saleh gets an email/ })).toHaveAttribute('href', `${BASE}?at=back`);
    expect(screen.getByText(/No answer yet from Reviewer 1\./)).toBeInTheDocument();
    expect(screen.queryByText(/The day has passed/)).toBeNull();
    expect(screen.getByRole('link', { name: 'Take a request back' })).toHaveAttribute('href', `${BASE}?at=ask`);
    expect(screen.getByText('Nothing is sent when you press one of these. You check it first.')).toBeInTheDocument();
  });

  it('says on top how many notes there are and on what, and which were not sent', async () => {
    open('choose');
    answers['/settled'] = () =>
      json({ data: { notes: 2, questions: 1, settled: 1, readers: 1, items: [
        { field: 'project_title', title: { en: '1.1 Title' }, notes: 1, state: 'to_send' },
        { field: 'lead', title: { en: '1.2 Who leads it?' }, notes: 1, state: 'undecided' },
        { field: 'paper', title: { en: '3.6 The questions' }, notes: 0, state: 'chat' },
      ] } });
    render(element());
    expect(await screen.findByText('1 note for the applicant is not sent yet.')).toBeInTheDocument();
    const summary = document.querySelector<HTMLElement>('[data-slot="settled"]')!;
    for (const about of [/1\.1/, /1\.2/, /3\.6/]) expect(summary).toHaveTextContent(about);
    expect(within(summary).getByRole('link')).toHaveAttribute('href', `${BASE}?at=opinions`);
    expect(screen.getByRole('link', { name: /Send it back to the applicant.*With the note you chose/ })).toBeInTheDocument();
  });

  it('asks for what the stage needs, and sends it with the summary', async () => {
    const user = userEvent.setup();
    const inputs = [{ key: 'room', label: 'Room', label_ar: null, type: 'text', required: true, max_length: 20 }];
    const one = route({ can_send_back: true });
    one.steps[0] = { ...one.steps[0], inputs } as never;
    open('final');
    const shown = render(element(jest.fn(), one));
    await user.type(await screen.findByLabelText('Your summary'), 'Checked it.');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Fill in “Room” first.');
    expect(mockRouter.push).not.toHaveBeenCalled();
    await user.type(screen.getByLabelText('Room'), 'B 4');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    open('check');
    shown.rerender(element(jest.fn(), one));
    expect(await screen.findByText('B 4')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Send to Lina Head' }));
    await screen.findByRole('heading', { level: 1, name: 'Sent to Lina Head' });
    expect(JSON.parse(String((acted()[0][1] as RequestInit).body))).toEqual({ action: 'forwarded', note: 'Checked it.', values: { room: 'B 4' } });
  });

  it('says whose answer is late', async () => {
    answers['/opinions'] = () => json({ data: { can_ask: true, default_days: 7, undecided: 0, note: '', reviewers: [], opinions: [{ id: 1, status: 'waiting', late: true, reviewer: { profile_id: 30, name: 'Reviewer 1' } }] } });
    open('choose');
    render(element());
    expect(await screen.findByText(/The day has passed for Reviewer 1\./)).toBeInTheDocument();
  });

  it('offers only what the stage allows, and a decider nothing here', async () => {
    open('choose');
    answers['/opinions'] = () => json({}, 404);
    const one = route({ can_send_back: true });
    one.steps[0].allow_send_back = false;
    const { unmount } = render(element(jest.fn(), one));
    await screen.findByRole('link', { name: /Send it to Lina Head/ });
    expect(screen.queryByRole('link', { name: /Send it back/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Ask a/ })).not.toBeInTheDocument();
    unmount();
    render(element(jest.fn(), route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22 })] })));
    expect(screen.queryByRole('heading', { name: 'What should happen now?' })).not.toBeInTheDocument();
  });

  /** Writes the summary and goes on to the page that checks it. */
  async function toCheck(onChanged = jest.fn()) {
    const user = userEvent.setup();
    open('final');
    const shown = render(element(onChanged));
    await user.click(await screen.findByRole('button', { name: 'Check before sending' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Write at least one sentence.');
    expect(mockRouter.push).not.toHaveBeenCalled();
    await user.type(screen.getByLabelText('Your summary'), 'Checked it.');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=check`);
    open('check');
    shown.rerender(element(onChanged));
    return { user, shown };
  }

  it('shows the email word for word, sends once, and can be taken back', async () => {
    const onChanged = jest.fn();
    const { user, shown } = await toCheck(onChanged);
    expect(await screen.findByRole('heading', { level: 1, name: 'Send it to Lina Head?' })).toBeInTheDocument();
    for (const words of [email.subject, email.heading, 'Checked it.', email.button]) expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.getByText('The applicant is told nothing yet.')).toBeInTheDocument();
    expect(acted()).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: 'Send to Lina Head' }));
    expect(await screen.findByRole('heading', { level: 1, name: 'Sent to Lina Head' })).toBeInTheDocument();
    expect(acted()).toHaveLength(1);
    expect(JSON.parse(String((acted()[0][1] as RequestInit).body))).toEqual({ action: 'forwarded', note: 'Checked it.' });
    expect(onChanged).toHaveBeenCalledTimes(1);
    // Not this one again.
    expect(await screen.findByRole('link', { name: 'Next application' })).toHaveAttribute('href', '/admin/routes/form_submission/15');

    shown.rerender(element(onChanged, route({ my_item: null, recipients: [item({ open: false })] })));
    await user.click(screen.getByRole('button', { name: 'Take it back' }));
    await waitFor(() => expect(mockRouter.replace).toHaveBeenCalledWith(`${BASE}?at=choose`));
  });

  it('shows what was changed after it was read, keeps the summary, and can then be sent', async () => {
    answers['/actions'] = () => json({ error: 'x', changed_at: '2026-12-20 09:00:00' }, 409);
    const user = userEvent.setup();
    const onChanged = jest.fn();
    const page = (state: number) => element(onChanged, route({ state }));
    open('final');
    const shown = render(page(4));
    await user.type(await screen.findByLabelText('Your summary'), 'Checked it.');
    open('check');
    shown.rerender(page(4));
    await user.click(await screen.findByRole('button', { name: 'Send to Lina Head' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at .+ Look at it first\.$/);
    expect(onChanged).toHaveBeenCalledTimes(1);

    answers['/actions'] = () => json({ data: {} });
    shown.rerender(page(5));
    await user.click(screen.getByRole('button', { name: 'Send to Lina Head' }));
    expect(await screen.findByRole('heading', { level: 1, name: 'Sent to Lina Head' })).toBeInTheDocument();
    expect(acted().map(([, init]) => JSON.parse(String((init as RequestInit).body)))).toEqual([4, 5].map((seen) => ({ action: 'forwarded', note: 'Checked it.', seen })));
  });

  it('says why when somebody else was first, and reads it again', async () => {
    answers['/actions'] = () => json({ error: 'Somebody else has passed it on.' }, 409);
    const onChanged = jest.fn();
    const { user } = await toCheck(onChanged);
    await user.click(await screen.findByRole('button', { name: 'Send to Lina Head' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Somebody else has passed it on.');
    expect(onChanged).toHaveBeenCalled();
  });

  it('names who was first, and keeps what was written', async () => {
    answers['/actions'] = () => json({ error: 'x' }, 422);
    const { user, shown } = await toCheck();
    await user.click(await screen.findByRole('button', { name: 'Send to Lina Head' }));
    const after = (over: Partial<GuidedRoute['trail'][number]>) =>
      route({ my_item: null, recipients: [item({ open: false, closed_by_event_id: 2 })], trail: [event({}), event({ id: 2, action: 'forwarded', actor_profile_id: 13, ...over })] });
    const named = (over: Partial<GuidedRoute['trail'][number]>) => {
      const one = after(over);
      return <GuidedReview view={view(one, { people: { 13: 'Sam Coordinator', [ME]: 'Rana Coordinator' } })} route={one} viewerId={ME} version={1} onChanged={jest.fn()} />;
    };
    const heading = () => screen.getByRole('heading', { level: 1 });
    shown.rerender(named({}));
    expect(heading()).toHaveTextContent('Sam Coordinator already sent this on');
    expect(screen.getByRole('heading', { name: 'What you wrote was not sent' }).parentElement).toHaveTextContent('Checked it.');
    shown.rerender(named({ action: 'sent_back' }));
    expect(heading()).toHaveTextContent('Sam Coordinator already sent this back to the applicant');
    shown.rerender(named({ action: 'acknowledged', verdict: 'rejected' }));
    expect(heading()).toHaveTextContent('Sam Coordinator already decided this');
    shown.rerender(named({ action: 'taken_back' }));
    expect(heading()).toHaveTextContent('Sam Coordinator took this back');
    // Their own act is not somebody else's.
    shown.rerender(named({ actor_profile_id: ME }));
    expect(heading()).toHaveTextContent('This is not waiting for you');
  });

  it('can’t be sent to nobody, and says when no email goes out', async () => {
    answers['/pass-on'] = () => json(plan({ people: [], total: 0 }));
    const { shown } = await toCheck();
    expect(await screen.findByRole('alert')).toHaveTextContent('Nobody is at the next stage yet');
    expect(screen.queryByRole('button', { name: /^Send/ })).not.toBeInTheDocument();
    shown.unmount();
    mockRouter.push.mockReset();

    answers['/pass-on'] = () => json(plan({ people: [{ profile_id: HEAD, name: 'Lina Head', emailed: false }] }));
    await toCheck();
    expect(await screen.findByText('No email goes to Lina Head. It waits for them in Whity.')).toBeInTheDocument();
    expect(screen.queryByText(email.subject)).not.toBeInTheDocument();
  });

  it('asks for the summary again after a reload', async () => {
    open('check');
    render(element());
    expect(await screen.findByLabelText('Your summary')).toHaveValue('');
  });

  it('shows a summary that was changed after it was sent, and a wish to have it back', async () => {
    answers['/where'] = () => json({ data: { next: null, now: null, take_back: null, return_to: null, return_asked: { by: 'Rana Coordinator', at: '2026-12-20 09:00:00', mine: false } } });
    render(element(jest.fn(), route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22, created_by_event_id: 2 })], trail: [event({}), event({ id: 2, action: 'forwarded', actor_profile_id: HEAD, note: 'Fine to approve.' }), event({ id: 3, action: 'changed', actor_profile_id: HEAD, note: 'Wait with this one.' })] })));
    expect(await screen.findByText('Wait with this one.')).toBeInTheDocument();
    expect(screen.queryByText('Fine to approve.')).not.toBeInTheDocument();
    expect(await screen.findByText('Rana Coordinator asks you to return it')).toBeInTheDocument();
  });

  it('waits for the list of notes, so no button moves after it is shown', async () => {
    let answer: ((value: unknown) => void) | null = null;
    answers['/settled'] = () => new Promise((resolve) => (answer = resolve));
    open('choose');
    render(element());
    expect(screen.getByRole('status')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'What should happen now?' })).not.toBeInTheDocument();
    await waitFor(() => expect(answer).not.toBeNull());
    await act(async () => answer!(json({}, 500)));
    expect(await screen.findByRole('heading', { name: 'What should happen now?' })).toBeInTheDocument();
  });

  it('starts with the summary for whoever gets it', async () => {
    render(element(jest.fn(), route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22, created_by_event_id: 2 })], trail: [event({}), event({ id: 2, action: 'forwarded', actor_profile_id: HEAD, note: 'Fine to approve.' })] })));
    expect(await screen.findByRole('heading', { level: 1, name: 'Lina Head sent you this application' })).toBeInTheDocument();
    expect(screen.getByText('Fine to approve.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Make the decision' })).toHaveAttribute('href', `${BASE}?at=decide`);
  });
});

describe('asking reviewers', () => {
  const BASE = '/admin/routes/form_submission/14';
  const email = { language: 'en', subject: 'Your opinion is asked for: Orbit study', body: 'Rana asks for your opinion on “Orbit study” by 28 December 2026.', button: 'Read it and send your opinion' };
  const person = (profile_id: number, name: string, over: Record<string, unknown> = {}) => ({ profile_id, name, asked: false, reading: 0, emailed: true, language: 'en', ...over });
  const asks = (over: Record<string, unknown> = {}) => ({
    data: { days: 7, default_days: 7, due_at: '2026-12-28 09:00:00', people: [person(30, 'Omar Sami'), person(31, 'Dana Nasser', { asked: true }), person(32, 'Emad Adel', { reading: 2 })], invited: [], emails: [email], ...over },
  });
  const opinion = (id: number, profile_id: number) => ({ id, status: 'waiting', can_cancel: true, reviewer: { profile_id, name: 'x' } });
  const listed = (...some: unknown[]) => ({ data: { can_ask: true, default_days: 7, undecided: 0, note: '', reviewers: [], opinions: some } });
  const posted = (end: string) =>
    mockFetch.mock.calls.filter(([url, init]) => String(url).endsWith(end) && (init as RequestInit | undefined)?.method === 'POST').map(([, init]) => ((init as RequestInit).body ? JSON.parse(String((init as RequestInit).body)) : null));
  const element = (onChanged = jest.fn(), one = route({ state: 7 } as Partial<GuidedRoute>)) => <GuidedReview view={view(one)} route={one} viewerId={ME} version={0} onChanged={onChanged} />;
  beforeEach(() => {
    mockRouter.push.mockReset();
    mockRouter.replace.mockReset();
    mockSearch = 'at=ask';
    answers['/ask'] = () => json(asks());
    answers['/me/reviews'] = () => json({ data: [] });
    answers['/routes/5/opinions'] = (init) => json(init?.method === 'POST' ? listed(opinion(3, 31), opinion(4, 30), opinion(5, 32)) : listed(opinion(3, 31)), init?.method === 'POST' ? 201 : 200);
  });

  /** Chooses two people and a question, and goes on to the page that checks it. */
  async function toCheck(onChanged = jest.fn()) {
    const user = userEvent.setup();
    const shown = render(element(onChanged));
    await user.click(await screen.findByRole('button', { name: 'Check before sending' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Choose at least one person.');
    expect(screen.getByRole('checkbox', { name: 'Emad Adel' })).toHaveAccessibleDescription('2 other applications to read');
    await user.click(screen.getByRole('checkbox', { name: 'Omar Sami' }));
    await user.click(screen.getByRole('checkbox', { name: 'Emad Adel' }));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.getByRole('radio', { name: '7 days' })).toBeChecked();
    await user.click(screen.getByRole('radio', { name: '3 days' }));
    await user.type(screen.getByLabelText('What should they look at?'), 'The budget?');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=askcheck`);
    answers['/ask'] = () => json(asks({ days: 3 }));
    mockSearch = 'at=askcheck';
    shown.rerender(element(onChanged));
    return { user, shown };
  }

  it('shows whom, the email word for word, asks once, and can be taken back', async () => {
    const onChanged = jest.fn();
    const { user } = await toCheck(onChanged);
    expect(await screen.findByRole('heading', { name: 'Ask Omar Sami, Emad Adel?' })).toBeInTheDocument();
    expect(screen.getByText(email.body)).toBeInTheDocument();
    // What they wrote is shown, and not as part of the email.
    expect(screen.getByText('The budget?')).toBeInTheDocument();
    expect(document.querySelector('[data-slot="review-email"]')).not.toHaveTextContent('The budget?');
    expect(screen.getByText(/not in the email/)).toBeInTheDocument();
    expect(screen.getByText('The applicant is told nothing.')).toBeInTheDocument();
    expect(mockFetch.mock.calls.some(([url]) => String(url).includes('/ask?days=3'))).toBe(true);
    expect(posted('/routes/5/opinions')).toEqual([]);

    await user.click(screen.getByRole('button', { name: 'Send to Omar Sami, Emad Adel' }));
    expect(await screen.findByRole('heading', { name: 'Sent to Omar Sami, Emad Adel' })).toBeInTheDocument();
    expect(posted('/routes/5/opinions')).toEqual([{ reviewers: [30, 32], days: 3, message: 'The budget?', seen: 7 }]);
    expect(onChanged).toHaveBeenCalledTimes(1);

    answers['/cancel'] = () => json({ data: { ok: true } });
    await user.click(screen.getByRole('button', { name: 'Take it back' }));
    await waitFor(() => expect(mockRouter.replace).toHaveBeenCalledWith(`${BASE}?at=choose`));
    // Only the requests just made, not the one from before.
    expect([posted('/route-opinions/3/cancel').length, posted('/route-opinions/4/cancel').length, posted('/route-opinions/5/cancel').length]).toEqual([0, 1, 1]);
  });

  it('shows what changed first when the application was changed after it was read', async () => {
    const onChanged = jest.fn();
    const { user } = await toCheck(onChanged);
    answers['/routes/5/opinions'] = () => json({ error: 'Changed', changed_at: '2026-12-22T09:00:00Z' }, 409);
    await user.click(await screen.findByRole('button', { name: 'Send to Omar Sami, Emad Adel' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/This was changed at .*Look at it first\./);
    expect(onChanged).toHaveBeenCalledTimes(1);
    expect(screen.getByText('The budget?')).toBeInTheDocument();
  });

  it('can take one request back, and says when it was too late', async () => {
    const user = userEvent.setup();
    const onChanged = jest.fn();
    render(element(onChanged));
    answers['/cancel'] = () => json({ error: 'Dana has already answered.' }, 409);
    await user.click(await screen.findByRole('button', { name: 'Take it back from Dana Nasser' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Dana has already answered.');
    expect(onChanged).toHaveBeenCalled();
    expect(screen.queryByRole('checkbox', { name: 'Dana Nasser' })).not.toBeInTheDocument();
  });

  it('can remind somebody invited, once a day', async () => {
    const user = userEvent.setup();
    answers['/ask'] = () => json(asks({ people: [], invited: [{ id: 9, address: 'da•••@example.test', sent_at: '2026-12-18 09:00:00', can_remind: true }, { id: 10, address: 'sa•••@example.test', sent_at: '2026-12-21 09:00:00', can_remind: false }] }));
    answers['/invitations/9/remind'] = () => json({ error: 'This workspace can’t send emails right now.' }, 409);
    render(element());
    expect(await screen.findByText(/Nobody can be asked yet/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Check before sending' })).not.toBeInTheDocument();
    const remind = screen.getByRole('button', { name: 'Remind them' });
    await user.click(remind);
    expect(await screen.findByRole('alert')).toHaveTextContent('can’t send emails');
    answers['/invitations/9/remind'] = () => json({ data: { ok: true } });
    await user.click(remind);
    await waitFor(() => expect(screen.getAllByText(/^Emailed today\./)).toHaveLength(2));
    expect(posted('/routes/5/ask/invitations/9/remind')).toHaveLength(2);
    expect(screen.queryByRole('button', { name: 'Remind them' })).not.toBeInTheDocument();
  });

  it('asks whom again after a reload, and says when nobody is left', async () => {
    mockSearch = 'at=askcheck';
    const { unmount } = render(element());
    expect(await screen.findByRole('heading', { name: 'Who should read it first?' })).toBeInTheDocument();
    unmount();
    mockSearch = 'at=ask';
    const { user } = await toCheck();
    expect(user).toBeDefined();
    await screen.findByRole('heading', { name: 'Ask Omar Sami, Emad Adel?' });
  });

  it('shows the email in each language somebody chosen reads', async () => {
    const arabic = { language: 'ar', subject: 'مطلوب رأيك: طلب بحث', body: 'طلب منك Rana رأيك.', button: 'اقرأ وأرسل رأيك' };
    answers['/ask'] = () => json(asks({ emails: [email, arabic], people: [person(30, 'Omar Sami'), person(32, 'Emad Adel', { language: 'ar' })] }));
    const user = userEvent.setup();
    const shown = render(element());
    await user.click(await screen.findByRole('checkbox', { name: 'Emad Adel' }));
    mockSearch = 'at=askcheck';
    shown.rerender(element());
    expect(await screen.findByText(arabic.body)).toBeInTheDocument();
    expect(screen.queryByText(email.body)).not.toBeInTheDocument();
  });

  it('says when no email goes out', async () => {
    answers['/ask'] = () => json(asks({ emails: [], people: [person(30, 'Omar Sami', { emailed: false, language: null }), person(31, 'Dana Nasser', { asked: true }), person(32, 'Emad Adel', { reading: 2, emailed: false, language: null })] }));
    const user = userEvent.setup();
    const shown = render(element());
    await user.click(await screen.findByRole('checkbox', { name: 'Omar Sami' }));
    mockSearch = 'at=askcheck';
    shown.rerender(element());
    expect(await screen.findByText('No email goes to Omar Sami. It waits for them in Whity.')).toBeInTheDocument();
  });
});

describe('the admin’s switch', () => {
  const turned = jest.fn();
  const shown = (over: Partial<React.ComponentProps<typeof EasyReviewSwitch>> = {}) => render(<EasyReviewSwitch templateId={3} on={false} problems={[]} unsaved={false} finalises byHand={false} onTurned={turned} onByHand={turned} {...over} />);
  beforeEach(() => turned.mockReset());

  it('is off until it is turned on', async () => {
    answers['/document-route-templates/3'] = () => json({ data: {} });
    shown();
    expect(screen.getByRole('switch', { name: 'Easy review' })).not.toBeChecked();
    await userEvent.setup().click(screen.getByRole('switch'));
    await waitFor(() => expect(turned).toHaveBeenCalledWith(true));
    expect(JSON.parse(String((mockFetch.mock.calls[0][1] as RequestInit).body))).toEqual({ guided_review: true });
  });

  it('stays as it was when the server refuses', async () => {
    answers['/document-route-templates/3'] = () => json({ error: 'No.' }, 422);
    shown();
    await userEvent.setup().click(screen.getByRole('switch'));
    await waitFor(() => expect(mockFetch).toHaveBeenCalled());
    expect(turned).not.toHaveBeenCalled();
  });

  it('says why it can’t, and can always be turned off', () => {
    const problems = [{ code: 'signs', position: 1 }, { code: 'signs', position: 2 }];
    const { unmount } = shown({ problems });
    expect(screen.getAllByText(/asks for a signature or a stamp/)).toHaveLength(1);
    expect(screen.getByRole('switch')).toBeDisabled();
    unmount();
    shown({ problems, on: true });
    expect(screen.getByRole('switch', { name: 'Easy review' })).toBeEnabled();
  });

  it('asks whether the document is signed by hand, once it is on and there is one', async () => {
    const { unmount } = shown();
    expect(screen.getAllByRole('switch')).toHaveLength(1);
    unmount();
    answers['/document-route-templates/3'] = () => json({ data: {} });
    const { unmount: gone } = shown({ on: true });
    await userEvent.setup().click(screen.getByRole('switch', { name: 'The final document is signed by hand' }));
    await waitFor(() => expect(turned).toHaveBeenCalledWith(true));
    expect(JSON.parse(String((mockFetch.mock.calls[0][1] as RequestInit).body))).toEqual({ certificate_by_hand: true });
    gone();
    shown({ on: true, finalises: false });
    expect(screen.getAllByRole('switch')).toHaveLength(1);
  });

  it('waits for the route to be saved', () => {
    shown({ unsaved: true });
    expect(screen.getByRole('switch')).toBeDisabled();
    expect(screen.getByText('Save the route first, then you can change this.')).toBeInTheDocument();
  });
});

describe('a file', () => {
  const opened = { location: { href: '' }, close: jest.fn() };
  beforeEach(() => {
    mockSearch = 'at=read.2';
    URL.createObjectURL = jest.fn(() => 'blob:copy');
    URL.revokeObjectURL = jest.fn();
    opened.location.href = '';
    opened.close.mockReset();
    window.open = jest.fn(() => opened as unknown as Window);
    answers['/files/3'] = () => Promise.resolve({ ok: true, status: 200, arrayBuffer: async () => new ArrayBuffer(2) });
  });
  const reader = (has: boolean) => {
    Object.defineProperty(navigator, 'pdfViewerEnabled', { configurable: true, value: has });
    window.matchMedia = jest.fn(() => ({ matches: has, addEventListener: jest.fn(), removeEventListener: jest.fn() })) as never;
  };

  it('opens on the page where the browser can read it', async () => {
    reader(true);
    const user = userEvent.setup();
    show(route());
    await user.click(screen.getByRole('button', { name: 'Open questions.pdf' }));
    expect(await screen.findByTitle('questions.pdf')).toHaveAttribute('src', 'blob:copy');
    expect(window.open).not.toHaveBeenCalled();
    await user.click(screen.getByRole('button', { name: 'Close' }));
    expect(screen.queryByTitle('questions.pdf')).not.toBeInTheDocument();
  });

  it('opens by itself on a phone', async () => {
    reader(false);
    const user = userEvent.setup();
    show(route());
    await user.click(screen.getByRole('button', { name: 'Open questions.pdf' }));
    await waitFor(() => expect(opened.location.href).toBe('blob:copy'));
  });

  it('says when it did not open, and can still be downloaded', async () => {
    reader(false);
    answers['/files/3'] = () => json({}, 503);
    const user = userEvent.setup();
    show(route());
    await user.click(screen.getByRole('button', { name: 'Open questions.pdf' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('The file did not open.');
    expect(opened.close).toHaveBeenCalled();
    expect(screen.getByRole('link', { name: /Download/ })).toHaveAttribute('href', '/api/v1/routes/5/files/3');
  });
});

describe('the lists', () => {
  const review = (id: number, over: Record<string, unknown> = {}) => ({
    route_id: id, subject_type: 'form_submission', subject_id: id, headline: `Study ${id}`, form: { en: 'Research request' }, reference: null, applicant: 'Huda Saleh', sent_at: '2026-12-20 08:00:00', since: '2026-12-20 08:00:00', state: 'new', from: null, due_at: null, opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null, can_ask: false, message: null, answers: null, settled: null, ...over,
  });
  const parts = (...states: string[]) => ['sent', 'review', 'reviewers', 'decision', 'certificate'].map((part, i) => ({ part, state: states[i] }));
  const application = (id: number, over: Record<string, unknown> = {}) => ({
    route_id: id, subject_type: 'form_submission', subject_id: id, headline: `Study ${id}`, form: { en: 'Research request' }, applicant: 'Huda Saleh', sent_at: '2026-12-20 08:00:00', since: '2026-12-20 08:00:00', with: 'you', people: [], more: 0, decider: 'the head', due_at: null, late: false, undecided: 0, sent_notes: 0, outcome: null, progress: parts('done', 'now', 'next', 'next', 'next'), ...over,
  });
  const serve = (waiting: unknown[], applications: unknown[] = [], answered: unknown[] = []) => {
    answers['/me/reviews'] = () => json({ data: waiting });
    answers['/me/reviews/all'] = () => json({ data: { applications, answered } });
  };

  it('puts the next one first and folds the rest', async () => {
    serve([review(1), ...[2, 3, 4, 5, 6, 7, 8, 9, 10, 11].map((id) => review(id, id === 11 ? { headline: null } : {}))]);
    const user = userEvent.setup();
    render(<ReviewsList />);
    expect(await screen.findByRole('heading', { level: 1, name: '11 applications wait for you' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Read it' })).toHaveAttribute('href', '/admin/routes/form_submission/1');
    // One kind of thing waits, so there is nothing to choose between.
    expect(screen.queryByRole('group', { name: 'Show' })).not.toBeInTheDocument();
    const others = () => within(screen.getByRole('list', { name: 'Or choose another' })).getAllByRole('listitem');
    expect(others()).toHaveLength(8);
    await user.click(screen.getByRole('button', { name: 'Show the other 2' }));
    expect(others()).toHaveLength(10);
    // A form that asks for no title is named by the form.
    expect(others()[9]).toHaveTextContent('Research request');
    expect(screen.getByRole('link', { name: 'See everything else in the Inbox' })).toHaveAttribute('href', '/admin/inbox?tab=todo');
  });

  it('shows what came back before what is new, and only one of them when asked', async () => {
    serve([
      review(1, { state: 'returned', from: 'Lina Head' }),
      review(2, { state: 'returned', from: 'Lina Head' }),
      review(3, { state: 'changed' }),
      review(4),
      review(5),
    ]);
    const user = userEvent.setup();
    render(<ReviewsList />);
    expect(await screen.findByRole('link', { name: 'See the question' })).toHaveAttribute('href', '/admin/routes/form_submission/1');
    expect(screen.getAllByRole('heading', { level: 3 }).map((one) => one.textContent)).toEqual(['Returned to you', 'Changed by the applicant', 'New']);
    expect(within(screen.getByRole('list', { name: 'Returned to you' })).getAllByRole('listitem')).toHaveLength(1);
    expect(within(screen.getByRole('group', { name: 'Show' })).getAllByRole('button').map((one) => one.textContent)).toEqual(['All 5', 'Returned to you 2', 'Changed by the applicant 1', 'New 2']);

    await user.click(screen.getByRole('button', { name: 'Returned to you 2' }));
    expect(screen.getByRole('button', { name: 'Returned to you 2' })).toHaveAttribute('aria-pressed', 'true');
    // Both, the next one too.
    expect(screen.getAllByRole('listitem').map((one) => one.textContent)).toEqual([expect.stringContaining('Study 1'), expect.stringContaining('Study 2')]);
    await user.click(screen.getByRole('button', { name: 'All 5' }));
    expect(screen.getByRole('link', { name: 'See the question' })).toBeInTheDocument();
  });

  it('finds an application by its title, its number or a name, in both lists', async () => {
    serve(
      [review(1), review(2, { headline: 'أثر النوم', applicant: 'أحمد سلامة' }), review(3, { reference: 'GR-77', state: 'changed' })],
      [application(1, { reference: null }), application(2, { reference: null, headline: 'أثر النوم', applicant: 'أحمد سلامة' }), application(9, { reference: null, with: 'reviewers', people: ['Omar Sami'] })],
    );
    const user = userEvent.setup();
    render(<ReviewsList />);
    const box = await screen.findByRole('searchbox', { name: 'Search the applications' });
    const rows = () => screen.getAllByRole('listitem').map((one) => one.textContent);
    await user.type(box, 'gr-77');
    expect(rows()).toEqual([expect.stringContaining('Study 3')]);
    expect(screen.getByRole('tab', { name: 'Waiting for you 1' })).toBeInTheDocument();
    // Without the hamza and the right last letter, as people type it.
    await user.clear(box);
    await user.type(box, 'سلامه احمد');
    expect(rows()).toEqual([expect.stringContaining('أثر النوم')]);
    await user.clear(box);
    await user.type(box, 'omar');
    expect(screen.getByRole('status')).toHaveTextContent('No application here matches “omar”.');
    // It is with a reviewer of that name, in the other list.
    await user.click(screen.getByRole('tab', { name: 'All applications 1' }));
    expect(rows()).toEqual([expect.stringContaining('Study 9')]);
    await user.click(screen.getByRole('button', { name: 'Clear the search' }));
    expect(rows()).toHaveLength(3);
  });

  it('offers a reviewer first, and says what one answered', async () => {
    serve([review(1, { can_ask: true })]);
    const { unmount } = render(<ReviewsList />);
    expect(await screen.findByRole('link', { name: 'Ask a reviewer first' })).toHaveAttribute('href', '/admin/routes/form_submission/1?at=ask');
    unmount();
    serve([review(1, { state: 'opinions', opinions: { undecided: 3, waiting: 0 }, answers: { people: [{ name: 'Omar Sami', overall: 'changes', notes: 3 }], sections: [{ title: { en: 'Budget' }, notes: 2 }, { title: null, notes: 1 }] } })]);
    render(<ReviewsList />);
    expect(await screen.findByText('A reviewer answered')).toBeInTheDocument();
    expect(screen.getByText('Omar Sami: It needs changes, 3 notes')).toBeInTheDocument();
    expect(screen.getByText('Budget: 2 notes')).toBeInTheDocument();
    expect(screen.getByText('The application as a whole: 1 note')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Read it all' })).toHaveAttribute('href', '/admin/routes/form_submission/1?at=read.1');
  });

  it('sets apart what waits for a reviewer, until one is late (WHIT-2355)', async () => {
    const waited = { people: ['Omar Sami'], answered: 1, due_at: '2027-01-05 08:00:00' };
    serve([review(1, { state: 'late', with_reviewers: waited }), review(2, { state: 'asked', opinions: { undecided: 1, waiting: 1 }, with_reviewers: waited })]);
    render(<ReviewsList />);
    const group = await screen.findByTestId('reviews-with-reviewer');
    expect(within(group).getAllByRole('listitem')).toHaveLength(1);
    expect(group).toHaveTextContent(/Study 2.*With Omar Sami, due .*1 of 2 answered/);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('1 application waits for you');
    expect(screen.getByText(/A reviewer is late\. With Omar Sami/)).toBeInTheDocument();
  });

  it('shows every application, how far it is and who has it', async () => {
    const user = userEvent.setup();
    // Asked of a reviewer: it does not wait for them, and is among all.
    serve([review(1), review(2, { state: 'asked' })], [
      application(1),
      application(2, { with: 'reviewers', people: ['Omar Sami'], due_at: '2026-12-21 08:00:00', late: true, progress: parts('done', 'done', 'now', 'next', 'next') }),
      application(3, { with: 'applicant', sent_notes: 2, progress: parts('done', 'now', 'next', 'next', 'next') }),
      application(4, { with: 'finished', outcome: 'approved', progress: parts('done', 'done', 'done', 'done', 'done') }),
    ]);
    render(<ReviewsList />);
    expect(await screen.findByRole('tab', { name: 'Waiting for you 1' })).toHaveAttribute('aria-selected', 'true');
    await user.click(screen.getByRole('tab', { name: 'All applications 4' }));
    const rows = () => within(screen.getByRole('tabpanel')).getAllByRole('listitem');
    expect(rows()).toHaveLength(4);
    expect(within(rows()[1]).getByRole('img', { name: 'Part 3 of 5' })).toBeInTheDocument();
    expect(rows()[1]).toHaveTextContent(/With Omar Sami, .*late/);
    expect(rows()[1]).toHaveTextContent('Answer was due');
    expect(rows()[2]).toHaveTextContent('Sent back with 2 notes');
    expect(rows()[3]).toHaveTextContent(/Finished on .*Approved/);
    expect(within(rows()[3]).getByRole('link')).toHaveAttribute('href', '/admin/routes/form_submission/4');
    await user.click(screen.getByRole('button', { name: 'With reviewers 1' }));
    expect(rows()).toHaveLength(1);
    expect(screen.getByRole('button', { name: 'With reviewers 1' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.queryByRole('button', { name: /With the head/ })).not.toBeInTheDocument();
  });

  it('keeps what a reviewer answered, to be read again', async () => {
    serve([], [], [{ route_id: 8, subject_type: 'form_submission', subject_id: 8, headline: 'Study 8', form: {}, to: 'Rana Coordinator', answered_at: '2026-12-22 08:00:00' }]);
    render(<ReviewsList />);
    const list = await screen.findByRole('list', { name: 'You answered' });
    expect(within(list).getByRole('link', { name: /Study 8.*Sent to Rana Coordinator on / })).toHaveAttribute('href', '/admin/routes/form_submission/8');
  });

  it('offers to send several together when more than one can be', async () => {
    serve([review(1, { can_ask: true }), review(2, { state: 'decide' })]);
    const { unmount } = render(<ReviewsList />);
    expect(await screen.findByRole('link', { name: 'Ask a reviewer first' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Choose applications' })).not.toBeInTheDocument();
    unmount();
    serve([review(1, { can_ask: true }), review(2, { can_ask: true })]);
    render(<ReviewsList />);
    expect(await screen.findByRole('link', { name: 'Choose applications' })).toHaveAttribute('href', '/admin/reviews?at=together');
  });

  it('has a page for nothing, and one for not loading', async () => {
    serve([]);
    const { unmount } = render(<ReviewsList />);
    expect(await screen.findByRole('heading', { name: 'No application is waiting for you' })).toBeInTheDocument();
    unmount();
    answers['/me/reviews'] = () => json({}, 503);
    render(<ReviewsList />);
    expect(await screen.findByRole('button', { name: 'Try again' })).toBeInTheDocument();
  });
});
