/**
 * Opinions on the easy review pages (WHIT-1864): the reviewer reads, writes
 * and sends once; the coordinator keeps, edits or removes one note at a time.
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

  it('starts with who asks and by when, and says who reads the notes', async () => {
    render(element());
    expect(screen.getByRole('heading', { level: 1, name: 'The project' })).toBeInTheDocument();
    expect(screen.getByText(/^Rana Saleh asks for your opinion by /)).toBeInTheDocument();
    expect(screen.getByText('Is the budget right?')).toBeInTheDocument();
    expect(await screen.findByText('Write a note beside any answer. Only Rana Saleh reads your notes, once you send them.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', `${BASE}?whole=1`);
  });

  /** From what they think to the page that shows what is sent. */
  async function toCheck(onChanged = jest.fn()) {
    const user = userEvent.setup();
    mockSearch = 'at=think';
    const shown = render(element(asked(), onChanged));
    await user.click(screen.getByRole('button', { name: 'Continue' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Choose one first.');
    await user.click(screen.getByRole('radio', { name: 'It needs changes' }));
    await user.click(screen.getByRole('button', { name: 'Continue' }));
    expect(mockRouter.push).toHaveBeenLastCalledWith(`${BASE}?at=write`);
    mockSearch = 'at=write';
    shown.rerender(element(asked(), onChanged));
    return { user, shown };
  }

  it('starts from their notes, shows exactly what is sent, and sends it once', async () => {
    const onChanged = jest.fn();
    const { user, shown } = await toCheck(onChanged);
    const budget = await screen.findByLabelText('Budget');
    await waitFor(() => expect(budget).toHaveValue('Too low.\nSay more.'));
    await user.clear(budget);
    expect(budget).toHaveValue('');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Say what or why in a few words.');
    await user.type(budget, 'Raise it.');
    await user.type(screen.getByLabelText('The application as a whole'), 'Well written.');
    await user.click(screen.getByRole('button', { name: 'Check before sending' }));
    expect(mockRouter.push).toHaveBeenLastCalledWith(`${BASE}?at=opcheck`);

    mockSearch = 'at=opcheck';
    shown.rerender(element(asked(), onChanged));
    expect(screen.getByRole('heading', { level: 1, name: 'Send your opinion to Rana Saleh?' })).toBeInTheDocument();
    for (const words of ['It needs changes', 'Budget', 'Raise it.', 'The application as a whole', 'Well written.', 'The applicant doesn’t see it, or your name.']) expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.queryByText('The project')).not.toBeInTheDocument();
    expect(posted('/answer')).toEqual([]);

    answers['/answer'] = () => json({ error: 'x', changed_at: '2026-12-22 09:00:00' }, 409);
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at .+ Look at it first\.$/);
    expect(screen.getByText('Raise it.')).toBeInTheDocument();

    answers['/answer'] = () => json({ data: { ok: true } });
    await user.click(screen.getByRole('button', { name: 'Send to Rana Saleh' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledTimes(2));
    expect(posted('/answer')[1]).toEqual({ overall: 'changes', parts: [{ part: 'budget', text: 'Raise it.' }, { part: '', text: 'Well written.' }], seen_version: 3 });

    shown.rerender(element(asked({ status: 'answered', answered_at: '2026-12-22 10:00:00', overall: 'changes', parts: [{ part: 'budget', title: { en: 'Budget' }, text: 'Raise it.' }] })));
    expect(screen.getByRole('heading', { level: 1, name: 'Your opinion was sent to Rana Saleh' })).toBeInTheDocument();
    expect(screen.getByText('Raise it.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Send/ })).not.toBeInTheDocument();
  });

  it('asks again what they think after a reload', () => {
    mockSearch = 'at=opcheck';
    render(element());
    expect(screen.getByRole('heading', { level: 1, name: 'What do you think?' })).toBeInTheDocument();
  });

  it('is told apart in the list', async () => {
    answers['/me/reviews'] = () => json({ data: [{ route_id: 5, subject_type: 'form_submission', subject_id: 14, headline: 'Orbit study', form: {}, reference: null, applicant: null, sent_at: null, since: null, state: 'give_opinion', from: 'Rana Saleh', due_at: '2026-12-28 09:00:00', opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null }] });
    render(<ReviewsList />);
    expect(await screen.findByRole('heading', { level: 1, name: '1 application waits for your opinion' })).toBeInTheDocument();
    expect(screen.getByText(/^Rana Saleh asks for your opinion by /)).toBeInTheDocument();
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

  it('opens at the first note that needs them, beside what the application says', async () => {
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('budget', 'Budget', 'Too low.', { decision: 'kept' }), part('', null, 'Well written.')]));
    render(element());
    expect(await screen.findByRole('heading', { level: 1, name: 'A note about the application as a whole' })).toBeInTheDocument();
    expect(screen.getByText('Note 2 of 2 from the reviewers')).toBeInTheDocument();
    expect(screen.getByText('Overall: It needs changes')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Previous note' })).toHaveAttribute('href', `${BASE}?at=opinions.1`);
  });

  it('keeps, edits or removes one note, and goes on', async () => {
    const user = userEvent.setup();
    mockSearch = 'at=opinions.1';
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('budget', 'Budget', 'Too low.'), part('', null, 'Well written.')]));
    render(element());
    expect(await screen.findByRole('heading', { level: 1, name: 'A note about “Budget”' })).toBeInTheDocument();
    expect(within(screen.getByText('What the application says').closest('details')!).getByText('Lamps')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Next note' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Choose Keep, Edit or Remove.');
    await user.click(screen.getByRole('radio', { name: 'Edit' }));
    const words = screen.getByLabelText('Your words');
    expect(words).toHaveValue('Too low.');
    await user.clear(words);
    await user.click(screen.getByRole('button', { name: 'Next note' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Write your words, or choose Remove.');
    await user.type(words, 'Please raise it.');
    await user.click(screen.getByRole('button', { name: 'Next note' }));
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=opinions.2`));
    expect(posted('/note')).toEqual([{ decision: 'edited', text: 'Please raise it.', part: 'budget', seen: 40 }]);
  });

  it('shows what the other coordinator chose first, and keeps the words', async () => {
    const user = userEvent.setup();
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('budget', 'Budget', 'Too low.')]));
    render(element());
    await user.click(await screen.findByRole('radio', { name: 'Edit' }));
    await user.type(screen.getByLabelText('Your words'), ' Mine.');
    answers['/note'] = () => json({ error: 'x', changed_at: '2026-12-22 09:00:00' }, 409);
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'changes', [part('budget', 'Budget', 'Too low.', { decision: 'removed', text: null })], 41));
    await user.click(screen.getByRole('button', { name: 'What should happen now?' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at /);
    await waitFor(() => expect(screen.getByRole('radio', { name: 'Remove' })).toBeChecked());
    expect(mockRouter.push).not.toHaveBeenCalled();
    await user.click(screen.getByRole('radio', { name: 'Edit' }));
    expect(screen.getByLabelText('Your words')).toHaveValue('Too low. Mine.');
    answers['/note'] = () => json({ data: { ok: true } });
    await user.click(screen.getByRole('button', { name: 'What should happen now?' }));
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=choose`));
    expect(posted('/note').map((one) => (one as { seen: number }).seen)).toEqual([40, 41]);
  });

  it('says so when nobody wrote a note', async () => {
    answers['/opinions'] = () => list(opinion(1, 'Omar Sami', 'good', []));
    render(element());
    expect(await screen.findByRole('heading', { level: 1, name: 'No note needs you' })).toBeInTheDocument();
    expect(screen.getByText('Good as it is')).toBeInTheDocument();
  });
});

describe('sending it back to the applicant', () => {
  const email = { language: 'en', subject: 'Changes needed: Research request', heading: 'Please change something first', before: 'Hello Huda Saleh, Learnco read your ', title: 'Research request', after: ' and asks for this:', button: 'Change it and send it again', footnote: 'Your answers and files are still there.', reference: null };
  const element = (over: Partial<GuidedRoute> = {}, onChanged = jest.fn()) => {
    const one = { ...collecting, can_send_back: true, state: 7, ...over } as GuidedRoute;
    return <GuidedReview view={view({ subject: { id: 14, title: 'Research request', author_profile_id: 10, form } as View['subject'], routes: [one], people: { 10: 'Huda Saleh' } })} route={one} viewerId={ME} version={0} onChanged={onChanged} />;
  };
  const LETTER = 'How much?\nIs this per month?\n\nBudget\nPlease raise it.\n\nThank you.';
  beforeEach(() => {
    mockSearch = 'at=back';
    answers['/notes'] = () => json({ data: { notes: { money: 'Is this per month?' } } });
    answers['/opinions'] = () =>
      json({ data: { can_ask: true, default_days: 7, undecided: 0, note: '', reviewers: [], opinions: [{ id: 1, status: 'answered', used: false, can_decide: true, can_cancel: false, reviewer: { profile_id: 30, name: 'Omar Sami' }, overall: 'changes', state: 40, history: [], parts: [
        { part: 'budget', title: { en: 'Budget' }, original: 'Too low.', decision: 'edited', text: 'Please raise it.' },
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
    expect(await screen.findByLabelText('How much?')).toHaveValue('Is this per month?');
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
    expect(screen.getByRole('link', { name: /Send it back to the applicant/ })).toHaveAttribute('href', `${BASE}?at=back`);
    gone();
    render(element({ my_item: { step_id: 21, on_behalf_of: 'Sam Away' } }));
    expect(screen.queryByRole('link', { name: /Send it back to the applicant/ })).not.toBeInTheDocument();
  });
});
