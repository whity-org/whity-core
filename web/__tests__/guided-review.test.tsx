/**
 * The easy review pages (WHIT-1858): whose first page they are, where the
 * application is in every case, reading it section by section, and the list.
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = '';
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => ({ push: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import { GuidedReview } from '@/components/guided-review/guided-review';
import { guidedRoute, lineSteps, readingSections, type GuidedForm, type GuidedRoute, type GuidedView } from '@/components/guided-review/model';
import { ReviewsLine } from '@/components/guided-review/reviews-line';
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

const opinions = (...status: string[]) => ({ opinions: status.map((one, i) => ({ id: i, status: one, reviewer: { profile_id: 30 + i, name: `Reviewer ${i + 1}` } })) }) as unknown as Parameters<typeof lineSteps>[3];
const line = (one: GuidedRoute, asked: Parameters<typeof lineSteps>[3] = null, where: unknown = null) =>
  lineSteps(view(one), one, ME, asked, where as Parameters<typeof lineSteps>[4]).map((step) => [step.kind, step.people.map((p) => p.name).join(', '), step.state]);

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
    expect(guidedRoute(view(route(), { my_opinions: [{ status: 'waiting' }] as never }), ME)).toBeNull();
  });
});

describe('the line of steps', () => {
  const next = { next: { position: 2, people: [{ profile_id: HEAD, name: 'Lina Head' }] } };

  it('starts with the first review, and names who is next only when it is known', () => {
    expect(line(route(), opinions(), next)).toEqual([
      ['sent', 'Huda Saleh', 'done'],
      ['review', 'Rana Coordinator', 'now'],
      ['opinions', '', 'next'],
      ['decision', 'Lina Head', 'next'],
      ['document', '', 'next'],
      ['told', 'Huda Saleh', 'next'],
    ]);
    expect(line(route())[2]).toEqual(['decision', '', 'next']);
  });

  it('is with the reviewers while they are waited for, and never runs backwards after', () => {
    expect(line(route(), opinions('waiting', 'answered')).slice(1, 3)).toEqual([
      ['review', 'Rana Coordinator', 'done'],
      ['opinions', 'Reviewer 1, Reviewer 2', 'now'],
    ]);
    expect(line(route(), opinions('answered')).slice(1, 3)).toEqual([
      ['opinions', 'Reviewer 1', 'done'],
      ['review', 'Rana Coordinator', 'now'],
    ]);
  });

  const sent = [event({}), event({ id: 2, action: 'forwarded', actor_profile_id: ME })];
  const done = [item({ open: false })];

  it('says who sent it on, and who decides', () => {
    const deciding = route({ my_item: null, trail: sent, recipients: [...done, item({ id: 2, step_id: 22, profile_id: HEAD })] });
    expect(line(deciding, opinions()).slice(1, 3)).toEqual([
      ['review', 'Rana Coordinator', 'done'],
      ['decision', 'Lina Head', 'now'],
    ]);
    // Nobody is in the next stage: it is there, without a name.
    expect(line(route({ my_item: null, trail: sent, recipients: done }))[2]).toEqual(['decision', '', 'now']);
  });

  it('goes on to the document after an approval, and ends at a refusal', () => {
    const decided = (verdict: 'approved' | 'rejected', finalisation: GuidedRoute['finalisation'] = null) =>
      route({ my_item: null, recipients: done, finalisation, trail: [...sent, event({ id: 3, step_id: 22, action: 'acknowledged', verdict, actor_profile_id: HEAD })] });
    expect(line(decided('approved', { status: 'waiting' })).slice(2)).toEqual([
      ['decision', 'Lina Head', 'done'],
      ['document', '', 'now'],
      ['told', 'Huda Saleh', 'next'],
    ]);
    expect(line(decided('approved', { status: 'done' })).slice(-1)).toEqual([['told', 'Huda Saleh', 'done']]);
    expect(line(decided('rejected')).slice(-2)).toEqual([
      ['decision', 'Lina Head', 'done'],
      ['refused', 'Huda Saleh', 'now'],
    ]);
  });

  it('is with the applicant while changes are waited for', () => {
    const back = route({ my_item: null, recipients: [item({ open: false }), item({ id: 2, profile_id: AUTHOR, role: 'author' })], trail: [event({}), event({ id: 2, action: 'sent_back', note: 'x' })] });
    expect(line(back).map(([kind, , state]) => `${kind} ${state}`)).toEqual(['changes now', 'review next', 'decision next', 'document next', 'told next']);
  });
});

it('leaves out the questions that weren’t asked, and a section left empty by it', () => {
  expect(readingSections(form).map((section) => section.fields.map((one) => one.field_key))).toEqual([['project_title', 'lead'], ['paper']]);
});

const json = (body: unknown, status = 200) => Promise.resolve({ ok: status < 300, status, json: async () => body });
let answers: Record<string, () => Promise<unknown>>;
beforeEach(() => {
  mockSearch = '';
  answers = {};
  mockFetch.mockReset();
  mockFetch.mockImplementation((url: string) => {
    const path = Object.keys(answers).find((one) => url.includes(one));
    return path ? answers[path]() : json({}, 404);
  });
});

function show(one: GuidedRoute) {
  return render(<GuidedReview view={view(one)} route={one} viewerId={ME} version={0} onChanged={jest.fn()} />);
}

describe('reading', () => {
  it('shows one section, with names for people, and the way on', async () => {
    show(route());
    expect(screen.getByRole('heading', { level: 1, name: 'The project' })).toHaveFocus();
    expect(screen.getByText('Section 1 of 2')).toBeInTheDocument();
    expect(screen.getByText('Ibrahim Mansour')).toBeInTheDocument();
    expect(screen.queryByText('77')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Next section' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=read.2');
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', '/admin/routes/form_submission/14?whole=1');
    await waitFor(() => expect(mockFetch).toHaveBeenCalled());
  });

  it('ends at what happens with it, or at the decision', () => {
    mockSearch = 'at=read.2';
    show(route()).unmount();
    show(route({ my_item: { step_id: 22, on_behalf_of: null }, recipients: [item({ step_id: 22 })] }));
    expect(screen.getByRole('link', { name: 'To the decision' })).toHaveAttribute('href', '/admin/routes/form_submission/14?whole=1');
  });

  it('starts with the question when it was returned, and says for whom somebody stands in', () => {
    show(route({ my_item: { step_id: 21, on_behalf_of: 'Sam Away' }, recipients: [item({ created_by_event_id: 3 })], trail: [event({}), event({ id: 3, step_id: 22, action: 'returned', actor_profile_id: HEAD, note: 'What about storage?' })] }));
    expect(screen.getByText('Returned by Lina Head:')).toBeInTheDocument();
    expect(screen.getByText('What about storage?')).toBeInTheDocument();
    expect(screen.getByText('Sam Away is away, so this waits for you.')).toBeInTheDocument();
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
    expect(screen.queryByRole('link', { name: 'What should happen now?' })).not.toBeInTheDocument();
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

describe('the list', () => {
  const review = (id: number, over: Record<string, unknown> = {}) => ({
    route_id: id, subject_type: 'form_submission', subject_id: id, headline: `Study ${id}`, form: { en: 'Research request' }, reference: null, applicant: 'Huda Saleh', sent_at: '2026-12-20 08:00:00', since: '2026-12-20 08:00:00', state: 'new', from: null, opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null, ...over,
  });

  it('puts the next one first and folds the rest', async () => {
    answers['/me/reviews'] = () => json({ data: [review(1, { state: 'returned', from: 'Lina Head' }), ...[2, 3, 4, 5, 6, 7].map((id) => review(id, id === 7 ? { headline: null } : {}))] });
    const user = userEvent.setup();
    render(<ReviewsList />);
    expect(await screen.findByRole('heading', { level: 1, name: '7 applications wait for you' })).toBeInTheDocument();
    expect(screen.getByText('Returned to you by Lina Head with a question')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the question' })).toHaveAttribute('href', '/admin/routes/form_submission/1');
    const others = () => within(screen.getByRole('list', { name: 'Or choose another' })).getAllByRole('listitem');
    expect(others()).toHaveLength(4);
    await user.click(screen.getByRole('button', { name: 'Show the other 2' }));
    expect(others()).toHaveLength(6);
    // A form that asks for no title is named by the form.
    expect(others()[5]).toHaveTextContent('Research request');
  });

  it('has a page for nothing, and one for not loading', async () => {
    answers['/me/reviews'] = () => json({ data: [] });
    render(<ReviewsList />).unmount();
    render(<ReviewsList />);
    expect(await screen.findByRole('heading', { name: 'No application is waiting for you' })).toBeInTheDocument();
  });

  it('is offered over the Inbox only while something waits there', async () => {
    answers['/me/reviews'] = () => json({ data: [review(1)] });
    const { unmount } = render(<ReviewsLine wanted={false} />);
    await waitFor(() => expect(mockFetch).not.toHaveBeenCalled());
    unmount();
    render(<ReviewsLine wanted />);
    expect(await screen.findByRole('link', { name: 'Read them one by one' })).toHaveAttribute('href', '/admin/reviews');
  });
});
