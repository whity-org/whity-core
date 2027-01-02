/**
 * Opinions on the easy review pages (WHIT-1864): the reviewer reads, writes
 * and sends once; the coordinator sends each note on, changes it or leaves it
 * out, and may ask the applicant about one answer (WHIT-2156).
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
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

import { onlyPraise } from '@/lib/only-praise';
import { GivingOpinion } from '@/components/guided-review/giving-opinion';
import { GuidedReview } from '@/components/guided-review/guided-review';
import { guidedOpinion, type GuidedForm, type GuidedRoute, type GuidedView } from '@/components/guided-review/model';
import { ReviewsList } from '@/components/guided-review/reviews-list';
import type { MyOpinion } from '@/components/documents/route-opinions';

const BASE = '/admin/routes/form_submission/14';
const ME = 11;
const field = (field_key: string, label: string) => ({ field_key, label: { en: label }, field_type: 'text', options: [], multi_valued: false, position: 1, help_text: null, is_required: false });
const form = {
  fields: [field('title', 'Title'), field('money', 'How much?'), field('why', 'Why so much?')],
  sections: [
    { key: 'about', field_keys: ['title'], title: { en: 'The project' }, description: null },
    { key: 'budget', field_keys: ['money', 'why'], title: { en: 'Budget' }, description: null },
  ],
  hidden: [],
  files: [],
  data: { title: 'Orbit study', money: '900', why: 'Lamps' },
  headline: 'Orbit study',
} as unknown as GuidedForm;
type View = GuidedView & { subject: { form: GuidedForm } };
const view = (over: Partial<GuidedView> = {}) => ({ subject: { id: 14, title: 'Research request', version: 3, author_profile_id: null, form }, routes: [], people: {}, my_opinions: [], ...over }) as View;

const json = (body: unknown, status = 200) => Promise.resolve({ ok: status < 300, status, json: async () => body });
let answers: Record<string, (init?: RequestInit) => Promise<unknown>>;
const posted = (end: string) =>
  mockFetch.mock.calls.filter(([url, init]) => String(url).endsWith(end) && (init as RequestInit | undefined)?.method === 'POST').map(([, init]) => JSON.parse(String((init as RequestInit).body)));
beforeEach(() => {
  mockSearch = '';
  mockRouter.push.mockReset();
  answers = { '/me/reviews': () => json({ data: [] }) };
  mockFetch.mockReset();
  mockFetch.mockImplementation((url: string, init?: RequestInit) => {
    const path = Object.keys(answers).filter((one) => url.includes(one)).sort((a, b) => b.length - a.length)[0];
    return path ? answers[path](init) : json({}, 404);
  });
});

/** A route whose reader asks for opinions and passes it on. */
const collecting = {
  id: 5,
  guided: true,
  my_item: { step_id: 21, on_behalf_of: null },
  steps: [{ id: 21, position: 1, label: 'Review', decision: false, kind: 'review', opinion_role_id: 8 }, { id: 22, position: 2, label: 'Decision', decision: true, kind: 'decide' }],
  edges: [],
  recipients: [{ id: 1, step_id: 21, profile_id: ME, role: 'step', open: true, created_by_event_id: 1, closed_by_event_id: null }],
  trail: [{ id: 1, step_id: 21, action: 'issued', actor_profile_id: 10, note: null, verdict: null, occurred_at: '2026-12-20 08:00:00' }],
  changes: { seen_version: null, current_version: 1, changes: [] },
  finalisation: null,
} as unknown as GuidedRoute;

describe('giving an opinion', () => {
  const asked = (over: Partial<MyOpinion> = {}) =>
    ({ id: 9, route_id: 5, status: 'waiting', requested_by: 'Rana Saleh', requested_at: '2026-12-20 08:00:00', message: 'Is the budget right?', due_at: '2026-12-28 09:00:00', late: false, answered_at: null, text: null, overall: null, parts: [], guided: true, ...over }) as MyOpinion;
  const element = (one = asked(), onChanged = jest.fn(), over: Partial<GuidedView> = {}) => <GivingOpinion view={view(over)} opinion={one} onChanged={onChanged} />;
  beforeEach(() => {
    answers['/notes'] = () => json({ data: { notes: { money: 'Too low.', why: 'Say more.' } } });
  });

  it('is the first page while it is waited for, and afterwards only when nothing else is theirs', () => {
    const waiting = asked();
    const sent = asked({ id: 8, status: 'answered' });
    const route = { id: 5 } as GuidedRoute;
    expect(guidedOpinion(view({ my_opinions: [sent, waiting] }), route)).toBe(waiting);
    expect(guidedOpinion(view({ my_opinions: [sent] }), route)).toBeNull();
    expect(guidedOpinion(view({ my_opinions: [sent] }), null)).toBe(sent);
    // Where the easy pages are off it is today's page.
    expect(guidedOpinion(view({ my_opinions: [asked({ guided: false })] }), null)).toBeNull();
  });

  it('starts with who asks and by when, and says under each note who reads it', async () => {
    render(element());
    expect(screen.getByRole('heading', { level: 1, name: 'The project' })).toBeInTheDocument();
    expect(screen.getByText(/^Rana Saleh asks for your opinion by /)).toBeInTheDocument();
    expect(screen.getByText('Is the budget right?')).toBeInTheDocument();
    expect(await screen.findByText('2 notes written')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Budget, 2 notes' })).toHaveAttribute('href', `${BASE}?at=read.2`);
    expect(screen.getByRole('link', { name: 'Next section' })).toHaveAttribute('href', `${BASE}?at=read.2`);
    expect(screen.getByRole('link', { name: 'Give your opinion' })).toHaveAttribute('href', `${BASE}?at=think`);
    await userEvent.setup().click(within(screen.getByRole('group', { name: 'Title' })).getByRole('button', { name: 'Add a note' }));
    expect(screen.getByText('Only Rana Saleh reads it, after you send it.')).toBeInTheDocument();
    // A reviewer asks the applicant nothing.
    expect(screen.queryByRole('button', { name: 'Ask the applicant' })).not.toBeInTheDocument();
    expect(mockFetch.mock.calls.some(([url]) => String(url).includes('/questions'))).toBe(false);
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', `${BASE}?whole=1`);
  });

  it('is one page: what they think, their notes and anything else, sent once', async () => {
    const user = userEvent.setup();
    const onChanged = jest.fn();
    mockSearch = 'at=think';
    const shown = render(element(asked(), onChanged));
    expect(await screen.findByRole('heading', { name: 'Your 2 notes go with it' })).toBeInTheDocument();
    for (const words of ['How much?', 'Too low.', 'Why so much?', 'Say more.', 'Only Rana Saleh reads this. The applicant does not see your name. You send it once.']) expect(screen.getByText(words)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Choose one first.');
    expect(posted('/answer')).toEqual([]);
    await user.click(screen.getByRole('radio', { name: 'It needs changes' }));
    await user.type(screen.getByLabelText('Anything else?'), 'Well written.');

    answers['/answer'] = () => json({ error: 'x', changed_at: '2026-12-22 09:00:00' }, 409);
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at .+ Look at it first\.$/);
    expect(screen.getByLabelText('Anything else?')).toHaveValue('Well written.');

    answers['/answer'] = () => json({ data: { ok: true } });
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledTimes(2));
    expect(posted('/answer')[1]).toEqual({ overall: 'changes', parts: [{ part: 'field:money', text: 'Too low.' }, { part: 'field:why', text: 'Say more.' }, { part: '', text: 'Well written.' }], seen_version: 3 });

    mockSearch = '';
    shown.rerender(element(asked({ status: 'answered', answered_at: '2026-12-22 10:00:00', overall: 'changes', parts: [{ part: 'field:money', title: { en: 'How much?' }, text: 'Too low.' }] })));
    expect(screen.getByRole('heading', { level: 1, name: 'Your opinion was sent to Rana Saleh' })).toBeInTheDocument();
    expect(screen.getByText('Too low.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Send/ })).not.toBeInTheDocument();
  });

  it('needs a word about what or why, unless nothing has to change', async () => {
    const user = userEvent.setup();
    answers['/notes'] = () => json({ data: { notes: {} } });
    answers['/answer'] = () => json({ data: { ok: true } });
    mockSearch = 'at=think';
    render(element());
    await user.click(screen.getByRole('radio', { name: 'It should not go ahead' }));
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Say what or why in a few words.');
    await user.click(screen.getByRole('radio', { name: 'No changes needed' }));
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    await waitFor(() => expect(posted('/answer')).toEqual([{ overall: 'good', parts: [], seen_version: 3 }]));
  });

  it('does not send “Good” as a note', async () => {
    const user = userEvent.setup();
    answers['/notes'] = () => json({ data: { notes: { money: 'Good', why: ' جيد. ' } } });
    answers['/answer'] = () => json({ data: { ok: true } });
    mockSearch = 'at=think';
    render(element());
    expect(await screen.findByText(/^A note that only says “Good” is not sent/)).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: /with it$/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('radio', { name: 'It needs changes' }));
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Say what or why in a few words.');
    await user.click(screen.getByRole('radio', { name: 'No changes needed' }));
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    await waitFor(() => expect(posted('/answer')).toEqual([{ overall: 'good', parts: [], seen_version: 3 }]));
  });

  it.each([
    ['Yes, it needs changes', 'changes'],
    ['No, send it as it is', 'good'],
  ])('asks which it is when nothing has to change and there are notes: %s', async (button, overall) => {
    const user = userEvent.setup();
    answers['/notes'] = () => json({ data: { notes: { money: 'Too low.' } } });
    answers['/answer'] = () => json({ data: { ok: true } });
    mockSearch = 'at=think';
    render(element());
    expect(await screen.findByText('Too low.')).toBeInTheDocument();
    await user.click(screen.getByRole('radio', { name: 'No changes needed' }));
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(screen.getByRole('group', { name: 'Does the applicant have to change something?' })).toBeInTheDocument();
    expect(posted('/answer')).toEqual([]);
    await user.click(screen.getByRole('button', { name: button }));
    await waitFor(() => expect(posted('/answer')).toEqual([{ overall, parts: [{ part: 'field:money', text: 'Too low.' }], seen_version: 3 }]));
  });

  it.each(['Good, but shorten it', 'Not good', 'No signature', 'جيد لكن ينقصه التوقيع'])('keeps “%s” as a note', (text) => {
    expect(onlyPraise(text)).toBe(false);
  });

  it('is told apart in the list', async () => {
    answers['/me/reviews'] = () => json({ data: [{ route_id: 5, subject_type: 'form_submission', subject_id: 14, headline: 'Orbit study', form: {}, reference: null, applicant: null, sent_at: null, since: null, state: 'give_opinion', from: 'Rana Saleh', due_at: '2026-12-28 09:00:00', opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null, can_ask: false, message: 'Is the budget right?', answers: null, settled: null }] });
    render(<ReviewsList />);
    expect(await screen.findByRole('heading', { level: 1, name: '1 application waits for your opinion' })).toBeInTheDocument();
    expect(screen.getByText('Rana Saleh asks for your opinion')).toBeInTheDocument();
    expect(screen.getByText(/^Answer by /)).toBeInTheDocument();
    expect(screen.getByText('Is the budget right?')).toBeInTheDocument();
    // They hold no applications of their own: one list, no tabs.
    expect(screen.queryByRole('tablist')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Read it' })).toHaveAttribute('href', BASE);
  });
});

describe('reading the opinions', () => {
  const route = collecting;
  const element = () => <GuidedReview view={view({ routes: [route] })} route={route} viewerId={ME} version={0} onChanged={jest.fn()} />;
  const part = (key: string, title: string | null, original: string, over: Record<string, unknown> = {}) => ({ part: key, title: title === null ? null : { en: title }, original, decision: null, text: original, ...over });
  const opinion = (id: number, name: string, overall: string, parts: ReturnType<typeof part>[], state = 40) => ({ id, status: 'answered', used: false, can_decide: parts.length > 0, can_cancel: false, reviewer: { profile_id: id, name }, overall, parts, state, history: [] });
  const list = (...some: ReturnType<typeof opinion>[]) => json({ data: { can_ask: true, default_days: 7, undecided: 1, note: '', reviewers: [], opinions: some } });
  beforeEach(() => {
    mockSearch = 'at=opinions';
    answers['/note'] = () => json({ data: { ok: true } });
  });

  const two = (first: Record<string, unknown> = {}, state = 40) => list(opinion(1, 'Omar Sami', 'changes', [part('field:why', 'Why so much?', 'Say more.'), part('', null, 'Well written.', first)], state));
  const current = () => document.querySelector<HTMLElement>('[data-slot="reviewer-note"][aria-current="true"]')!;

  it('opens at the first note that needs them, under the answer it is about', async () => {
    answers['/opinions'] = () => two({ decision: 'kept' });
    render(element());
    // The whole application's stands first, and was chosen about.
    expect(await screen.findByRole('heading', { level: 1, name: 'Budget' })).toBeInTheDocument();
    const asked = screen.getByRole('group', { name: 'Why so much?' });
    expect(within(asked).getByText('Lamps')).toBeInTheDocument();
    expect(within(asked).getByText('Say more.')).toBeInTheDocument();
    expect(asked).toContainElement(current());
    expect(within(current()).getByText('Note 2 of 2')).toBeInTheDocument();
    // The address says which, so choosing about it doesn't move them on.
    expect(mockRouter.replace).toHaveBeenCalledWith(`${BASE}?at=opinions.2`, { scroll: false });
    await waitFor(() => expect(current()).toHaveFocus());
    expect(screen.getByText('Omar Sami answered: It needs changes.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Previous note' })).toHaveAttribute('href', `${BASE}?at=opinions.1`);
    // It was the last one.
    expect(screen.getByRole('link', { name: 'Forward or send back' })).toHaveAttribute('href', `${BASE}?at=choose`);
  });

  it('goes from note to note, also while the sections are read', async () => {
    answers['/opinions'] = () => two();
    const { unmount } = render(element());
    expect(await screen.findByRole('link', { name: 'Next note' })).toHaveAttribute('href', `${BASE}?at=opinions.2`);
    expect(screen.getByRole('heading', { level: 1, name: 'The project' })).toBeInTheDocument();
    expect(within(current()).getByText('The application as a whole')).toBeInTheDocument();
    unmount();
    mockSearch = 'at=read.1';
    render(element());
    expect(await screen.findByRole('link', { name: 'First note' })).toHaveAttribute('href', `${BASE}?at=opinions.1`);
  });

  it('sends a note on, changes its words or leaves it out, in place', async () => {
    const user = userEvent.setup();
    mockSearch = 'at=opinions.2';
    answers['/opinions'] = () => two();
    render(element());
    await user.click(within(await screen.findByRole('region', { name: 'Note from Omar Sami' })).getByRole('button', { name: 'Change the words' }));
    const words = screen.getByLabelText('Your words');
    expect(words).toHaveValue('Say more.');
    await user.clear(words);
    await user.click(screen.getByRole('button', { name: 'Save and send to the applicant' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Write your words, or choose “Leave it out”.');
    await user.type(words, 'Please say more.');
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('field:why', 'Why so much?', 'Say more.', { decision: 'edited', text: 'Please say more.' }), part('', null, 'Well written.')], 41));
    await user.click(screen.getByRole('button', { name: 'Save and send to the applicant' }));
    expect(await screen.findByText('Goes to the applicant')).toBeInTheDocument();
    expect(screen.getByText('Please say more.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Choose something else' }));
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('field:why', 'Why so much?', 'Say more.', { decision: 'removed', text: null }), part('', null, 'Well written.')], 42));
    await user.click(screen.getByRole('button', { name: 'Leave it out' }));
    expect(await screen.findByText('Left out')).toBeInTheDocument();
    expect(posted('/note')).toEqual([
      { decision: 'edited', text: 'Please say more.', part: 'field:why', seen: 40 },
      { decision: 'removed', text: null, part: 'field:why', seen: 41 },
    ]);
  });

  it('shows what the other coordinator chose first, and keeps the words', async () => {
    const user = userEvent.setup();
    const one = (over: Record<string, unknown> = {}, state = 40) => list(opinion(1, 'Omar Sami', 'changes', [part('field:why', 'Why so much?', 'Say more.', over)], state));
    answers['/opinions'] = () => one();
    render(element());
    await user.click(await screen.findByRole('button', { name: 'Change the words' }));
    await user.type(screen.getByLabelText('Your words'), ' Mine.');
    answers['/note'] = () => json({ error: 'x', changed_at: '2026-12-22 09:00:00' }, 409);
    answers['/opinions'] = () => one({ decision: 'removed', text: null }, 41);
    await user.click(screen.getByRole('button', { name: 'Save and send to the applicant' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at /);
    expect(screen.getByLabelText('Your words')).toHaveValue('Say more. Mine.');
    answers['/note'] = () => json({ data: { ok: true } });
    await user.click(screen.getByRole('button', { name: 'Save and send to the applicant' }));
    await waitFor(() => expect(screen.queryByLabelText('Your words')).not.toBeInTheDocument());
    expect(posted('/note').map((one) => (one as { seen: number }).seen)).toEqual([40, 41]);
  });

  it('goes to what happens next when nobody wrote a note', async () => {
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'good', []));
    render(element());
    expect(await screen.findByRole('heading', { level: 1, name: 'What should happen now?' })).toBeInTheDocument();
  });
});

describe('asking the applicant about one answer', () => {
  const message = (id: number, mine: boolean, text: string) => ({ id, mine, from_applicant: !mine, name: mine ? 'Rana Saleh' : 'Huda Saleh', text, at: '2026-12-27 10:12:00' });
  const question = (over: Record<string, unknown> = {}) => ({ id: 3, field: 'why', title: { en: 'Why so much?' }, open: true, answered: false, waits_for_applicant: true, messages: [message(1, true, 'One lamp or more?')], ...over });
  const serve = (...questions: unknown[]) => json({ data: { can_ask: true, applicant: 'Huda Saleh', emailed: true, questions } });
  const element = () => <GuidedReview view={view({ routes: [collecting] })} route={collecting} viewerId={ME} version={0} onChanged={jest.fn()} />;
  beforeEach(() => {
    mockSearch = 'at=read.2';
    answers['/notes'] = () => json({ data: { notes: {} } });
    answers['/routes/5/questions'] = () => serve();
  });

  it('is written and read under that answer, and closed there', async () => {
    const user = userEvent.setup();
    render(element());
    const why = await screen.findByRole('group', { name: 'Why so much?' });
    await user.click(await within(why).findByRole('button', { name: 'Ask the applicant' }));
    const box = within(why).getByLabelText('Write to Huda Saleh');
    expect(box).toHaveFocus();
    expect(within(why).getByText(/Only you and Huda Saleh see this\. The answer in the form does not change\. Huda Saleh gets an email\./)).toBeInTheDocument();
    expect(within(why).getByRole('button', { name: 'Send' })).toBeDisabled();
    await user.type(box, 'One lamp or more?');
    answers['/routes/5/questions'] = (init) => (init?.method === 'POST' ? json({ data: { id: 3 } }, 201) : serve(question()));
    await user.click(within(why).getByRole('button', { name: 'Send' }));
    expect(await within(why).findByText('One lamp or more?', { selector: 'li span' })).toBeInTheDocument();
    expect(posted('/routes/5/questions')).toEqual([{ field: 'why', text: 'One lamp or more?' }]);
    // One conversation about an answer at a time.
    expect(within(why).queryByRole('button', { name: 'Ask the applicant' })).not.toBeInTheDocument();

    answers['/route-questions/3/close'] = () => json({ data: { ok: true } });
    answers['/routes/5/questions'] = () => serve(question({ open: false, answered: true, waits_for_applicant: false, messages: [message(1, true, 'One lamp or more?'), message(2, false, 'Four lamps.')] }));
    await user.click(within(why).getByRole('button', { name: 'Close the question' }));
    expect(await within(why).findByText('Answered in chat')).toBeInTheDocument();
    expect(within(why).getByText('Four lamps.')).toBeInTheDocument();
    expect(within(why).getByRole('button', { name: 'Ask the applicant' })).toBeInTheDocument();
  });

  it('can become a note, and keeps the words when it is not sent', async () => {
    const user = userEvent.setup();
    render(element());
    const why = await screen.findByRole('group', { name: 'Why so much?' });
    await user.click(await within(why).findByRole('button', { name: 'Ask the applicant' }));
    await user.type(within(why).getByLabelText('Write to Huda Saleh'), 'Say how many lamps.');
    answers['/routes/5/questions'] = (init) => (init?.method === 'POST' ? json({ error: 'It is not with you any more.' }, 409) : serve());
    await user.click(within(why).getByRole('button', { name: 'Send' }));
    expect(await within(why).findByRole('alert')).toHaveTextContent('It is not with you any more.');
    await user.click(within(why).getByRole('button', { name: 'Make it a note' }));
    expect(within(why).getByLabelText('Your note')).toHaveValue('Say how many lamps.');
  });
});

describe('sending it back to the applicant', () => {
  const email = { language: 'en', subject: 'Changes needed: Research request', heading: 'Please change something first', before: 'Hello Huda Saleh, Learnco read your ', title: 'Research request', after: ' and asks for this:', button: 'Change it and send it again', footnote: 'Your answers and files are still there.', reference: null };
  const element = (over: Partial<GuidedRoute> = {}, onChanged = jest.fn()) => {
    const one = { ...collecting, can_send_back: true, state: 7, ...over } as GuidedRoute;
    return <GuidedReview view={view({ subject: { id: 14, title: 'Research request', author_profile_id: 10, form } as View['subject'], routes: [one], people: { 10: 'Huda Saleh' } })} route={one} viewerId={ME} version={0} onChanged={onChanged} />;
  };
  const LETTER = 'Budget\nPlease raise it.\n\nHow much?\nToo low.\n\nIs this per month?\n\nThank you.';
  beforeEach(() => {
    mockSearch = 'at=back';
    answers['/notes'] = () => json({ data: { notes: { money: 'Is this per month?' } } });
    answers['/opinions'] = () =>
      json({ data: { can_ask: true, default_days: 7, undecided: 0, note: '', reviewers: [], opinions: [{ id: 1, status: 'answered', used: false, can_decide: true, can_cancel: false, reviewer: { profile_id: 30, name: 'Omar Sami' }, overall: 'changes', state: 40, history: [], parts: [
        { part: 'budget', title: { en: 'Budget' }, original: 'Too low.', decision: 'edited', text: 'Please raise it.' },
        { part: 'field:money', title: { en: 'How much?' }, original: 'Too low.', decision: 'kept', text: 'Too low.' },
        { part: 'about', title: { en: 'The project' }, original: 'Not clear.', decision: 'removed', text: null },
        { part: '', title: null, original: 'Well written.', decision: 'kept', text: 'Well written.' },
      ] }] } });
    answers['/send-back'] = () => json({ data: { emailed: true, email } });
    answers['/actions'] = () => json({ data: {} });
  });

  async function toCheck(onChanged = jest.fn()) {
    const user = userEvent.setup();
    const shown = render(element({}, onChanged));
    // The reader's notes and the ones they kept, where the form asks about them.
    expect(await screen.findByRole('heading', { level: 1, name: 'Send it back to Huda Saleh' })).toBeInTheDocument();
    expect(screen.getByText('Huda Saleh does not see who wrote a note.')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByLabelText('How much?').map((box) => (box as HTMLTextAreaElement).value)).toEqual(['Too low.', 'Is this per month?']));
    expect(await screen.findByLabelText('Budget')).toHaveValue('Please raise it.');
    expect(screen.queryByLabelText('The project')).not.toBeInTheDocument();
    await user.clear(screen.getByLabelText('The application as a whole'));
    await user.type(screen.getByLabelText('Anything else?'), 'Thank you.');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=backcheck`);
    mockSearch = 'at=backcheck';
    shown.rerender(element({}, onChanged));
    return { user, shown };
  }

  it('shows what it was returned with, and puts it in the letter only when asked', async () => {
    const user = userEvent.setup();
    render(element({
      recipients: [{ id: 3, route_id: 5, step_id: 21, profile_id: ME, role: 'step', open: true, created_by_event_id: 9, closed_by_event_id: null }],
      trail: [{ id: 9, step_id: 22, action: 'returned', actor_profile_id: 10, note: 'Say how the names are kept safe.', verdict: null, occurred_at: '2026-12-20 08:00:00' }],
    } as unknown as Partial<GuidedRoute>));
    expect(await screen.findByText('Say how the names are kept safe.')).toBeInTheDocument();
    expect(screen.getByText('Huda Saleh does not see this unless you add it.')).toBeInTheDocument();
    expect(screen.getByLabelText('Anything else?')).toHaveValue('');
    await user.type(screen.getByLabelText('Anything else?'), 'Hello.');
    await user.click(screen.getByRole('button', { name: 'Add it to the letter' }));
    expect(screen.getByLabelText('Anything else?')).toHaveValue('Hello.\n\nSay how the names are kept safe.');
    expect(screen.queryByRole('button', { name: 'Add it to the letter' })).not.toBeInTheDocument();
  });

  it('starts from the notes, shows the email word for word, and names no reviewer', async () => {
    const onChanged = jest.fn();
    const { user, shown } = await toCheck(onChanged);
    expect(await screen.findByRole('heading', { level: 1, name: 'Send it back to Huda Saleh?' })).toBeInTheDocument();
    for (const words of [email.subject, email.heading, email.button, email.footnote]) expect(screen.getByText(words)).toBeInTheDocument();
    expect(document.querySelector('blockquote')?.textContent).toBe(LETTER);
    expect(document.querySelector('[data-slot="review-email"]')).not.toHaveTextContent('Omar Sami');
    expect(posted('/actions')).toEqual([]);

    await user.click(screen.getByRole('button', { name: 'Send back to Huda Saleh' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledTimes(1));
    expect(posted('/actions')).toEqual([{ action: 'sent_back', note: LETTER, seen: 7 }]);
    shown.rerender(element({ my_item: null }, onChanged));
    expect(await screen.findByRole('heading', { level: 1, name: 'Sent to Huda Saleh' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Take it back' })).not.toBeInTheDocument();
  });

  it('keeps the words when it changed after it was read', async () => {
    const { user } = await toCheck();
    answers['/actions'] = () => json({ error: 'x', changed_at: '2026-12-22 09:00:00' }, 409);
    await user.click(await screen.findByRole('button', { name: 'Send back to Huda Saleh' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at /);
    expect(document.querySelector('blockquote')?.textContent).toBe(LETTER);
  });

  it('needs a few words, and is not for somebody standing in', async () => {
    const user = userEvent.setup();
    answers['/notes'] = () => json({ data: { notes: {} } });
    answers['/opinions'] = () => json({}, 404);
    const { unmount } = render(element());
    expect(await screen.findByLabelText('What to change')).toHaveValue('');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Say what to change in a few words.');
    unmount();
    mockSearch = 'at=choose';
    const { unmount: gone } = render(element());
    expect(await screen.findByRole('link', { name: /Send it back to the applicant/ })).toHaveAttribute('href', `${BASE}?at=back`);
    gone();
    render(element({ my_item: { step_id: 21, on_behalf_of: 'Sam Away' } }));
    expect(await screen.findByRole('heading', { name: 'What should happen now?' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Send it back to the applicant/ })).not.toBeInTheDocument();
  });
});
