/** The applicant's own easy page (WHIT-1867): one thing to do at a time, and nobody named. */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = 'id=14';
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/x/my-form-submissions', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => ({ push: jest.fn(), replace: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import { MyApplication } from '@/components/guided-review/my-application';

const BASE = '/admin/x/my-form-submissions?id=14';
const stage = (position: number, label: string, status: string, over = {}) => ({ position, label, status, outcome: null, ...over });
const reading = { headline: 'Orbit study', hidden: [], references: {}, sections: [{ key: 'a', field_keys: ['title'], title: { en: 'The project' }, description: null }, { key: 'b', field_keys: ['paper'], title: { en: 'Files' }, description: null }] };
const progress = {
  state: 'in progress', stages: [stage(1, 'Coordinator', 'done'), stage(2, 'Final decision', 'current'), stage(3, 'Certificate', 'waiting', { kind: 'finalise' })],
  notes: [], can_resubmit: false, resume_from: null, shows_reviewers: false, final_document: null, easy: true, certificate: null,
};
const field = (field_key: string, label: string, field_type: string) => ({ field_key, label: { en: label }, field_type, options: [], multi_valued: false, position: 1, help_text: null, is_required: false });
function show(over: Record<string, unknown> = {}, detail: Record<string, unknown> = {}) {
  mockFetch.mockResolvedValue({
    ok: true, status: 200, headers: new Headers(),
    json: async () => ({ data: { id: 14, form_id: 7, reference: 'ETH-14', form_name: { en: 'Ethics form' }, data: { title: 'Orbit study', paper: true }, fields: [field('title', 'Title', 'text'), field('paper', 'The questions', 'file')], files: [{ id: 3, field_key: 'paper', filename: 'q.pdf', content_type: 'application/pdf', byte_size: 9 }], reading, progress: { ...progress, ...over }, ...detail } }),
  });
  return render(<MyApplication id={14} otherwise={<p>The page they always had</p>} />);
}
const heading = (name: string) => screen.findByRole('heading', { level: 1, name });
const now = () => document.querySelector('[data-slot="review-line"] ol:last-of-type [aria-current="step"]')?.textContent;
beforeEach(() => {
  mockSearch = 'id=14';
});

it('says that nothing is needed while it is read', async () => {
  show();
  await heading('Your application is being read');
  expect(screen.getByText('Nothing is needed from you now. Whity tells you when there is news.')).toBeInTheDocument();
  expect(now()).toBe('Final decision');
  expect(screen.getByRole('link', { name: 'See what you sent' })).toHaveAttribute('href', `${BASE}&at=read.1`);
});

it('says how long an answer usually takes when the office said so (WHIT-1970)', async () => {
  const { unmount } = show({ stages: [stage(1, 'Coordinator', 'current')], usual_answer_days: 1 });
  expect(await screen.findByText('An answer usually takes 1 working day.')).toBeInTheDocument();
  unmount();
  show({ stages: [stage(1, 'Coordinator', 'current')], usual_answer_days: null });
  await screen.findByText(/Nothing is needed from you now/);
  expect(screen.queryByText(/usually takes/)).not.toBeInTheDocument();
});

it('says since when it is where it is, and no date it was not given', async () => {
  const { unmount } = show({ stages: [stage(1, 'Coordinator', 'done', { since: '2026-12-01 08:00:00' }), stage(2, 'Final decision', 'current', { since: '2026-12-14 08:00:00' })] });
  await heading('Your application is being read');
  expect(screen.getByText(/^It has been at “Final decision” since .*14/)).toBeInTheDocument();
  unmount();
  show();
  await heading('Your application is being read');
  expect(screen.queryByText(/It has been at/)).not.toBeInTheDocument();
});

it('asks for the change, with its words and the way there', async () => {
  show({ can_resubmit: true, stages: [stage(1, 'Coordinator', 'sent_back')], notes: [{ kind: 'sent_back', note: 'Older.', stage: null, at: '' }, { kind: 'sent_back', note: 'Say when it starts.', stage: null, at: '' }] });
  await heading('Something needs to change first');
  expect(screen.getByText('Say when it starts.')).toBeInTheDocument();
  expect(screen.queryByText('Older.')).not.toBeInTheDocument();
  expect(now()).toBe('Changes');
  expect(screen.getByRole('link', { name: 'Change it and send it again' })).toHaveAttribute('href', '/forms/7?edit=14');
});

it('says where the certificate is collected', async () => {
  show({ state: 'completed', stages: [stage(1, 'Coordinator', 'done'), stage(3, 'Certificate', 'done', { kind: 'finalise' })], certificate: { told_at: '2026-12-22 08:00:00', place: 'Room 4.' }, final_document: { status: 'ready', can_open: false, to_applicant: false } });
  await heading('Approved. Your certificate is ready');
  expect(screen.getByText('Room 4.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Open/ })).not.toBeInTheDocument();
});

it('gives the document, or says that it is being made', async () => {
  const { unmount } = show({ state: 'completed', final_document: { status: 'ready', can_open: true, to_applicant: true } });
  await heading('It is approved');
  expect(screen.getByRole('button', { name: 'Open your document' })).toBeInTheDocument();
  unmount();
  show({ state: 'completed', final_document: { status: 'waiting', can_open: false, to_applicant: true } });
  expect(await screen.findByText('Your document is being made. It appears here when it is ready.')).toBeInTheDocument();
});

it('says why it was not approved', async () => {
  show({ state: 'not approved', stages: [stage(1, 'Coordinator', 'done'), stage(2, 'Final decision', 'not_approved')], notes: [{ kind: 'not_approved', note: 'The risk is too high.', stage: null, at: '' }] });
  await heading('It was not approved');
  expect(screen.getByText('The risk is too high.')).toBeInTheDocument();
  expect(now()).toBe('Not approved');
});

it('shows what was sent, section by section, with its files from their own address', async () => {
  mockSearch = 'id=14&at=read.2';
  show();
  await heading('Files');
  expect(screen.getByRole('link', { name: 'Download q.pdf' })).toHaveAttribute('href', '/api/v1/me/form-submissions/14/files/3');
  expect(screen.getByRole('link', { name: 'Previous section' })).toHaveAttribute('href', `${BASE}&at=read.1`);
  expect(screen.queryByRole('button', { name: 'Add a note' })).not.toBeInTheDocument();
});

it('is the page they always had where easy review is off', async () => {
  show({ easy: false }, { reading: null });
  expect(await screen.findByText('The page they always had')).toBeInTheDocument();
});

describe('a question about one answer (WHIT-2156)', () => {
  const message = (id: number, mine: boolean, text: string) => ({ id, mine, from_applicant: mine, name: mine ? 'Huda Saleh' : null, text, at: '2026-12-27 10:12:00' });
  let questions: unknown[];
  let refuse = false;
  beforeEach(() => {
    refuse = false;
    questions = [{ id: 3, field: 'title', title: { en: '1.1 Title' }, open: true, answered: false, waits_for_applicant: true, messages: [message(1, false, 'Is this its full title?')] }];
    show({ route_id: 5 });
    const application = mockFetch.getMockImplementation()!;
    mockFetch.mockReset();
    mockFetch.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url.endsWith('/routes/5/questions')) return { ok: true, status: 200, headers: new Headers(), json: async () => ({ data: { can_ask: false, applicant: 'Huda Saleh', emailed: true, questions } }) };
      if (url.endsWith('/route-questions/3/messages') && init?.method === 'POST') {
        if (refuse) return { ok: false, status: 409, headers: new Headers(), json: async () => ({ error: 'This question is closed.' }) };
        questions = [{ ...(questions[0] as object), answered: true, waits_for_applicant: false, messages: [message(1, false, 'Is this its full title?'), message(2, true, 'Yes, it is.')] }];
        return { ok: true, status: 201, headers: new Headers(), json: async () => ({ data: { id: 2 } }) };
      }
      return application(url, init);
    });
  });

  it('is answered on their own page, without sending the application again', async () => {
    const user = userEvent.setup();
    expect(await screen.findByRole('heading', { name: 'You have a question to answer' })).toBeInTheDocument();
    expect(screen.getByText('Is this its full title?')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See your answer in the form' })).toHaveAttribute('href', `${BASE}&at=read.1`);
    expect(screen.queryByRole('button', { name: 'Close the question' })).not.toBeInTheDocument();
    await user.type(screen.getByLabelText('Your answer'), 'Yes, it is.');
    await user.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByText('Yes, it is.', { selector: 'li span' })).toBeInTheDocument();
    expect(screen.getByLabelText('Your answer')).toHaveValue('');
    expect(screen.getByRole('heading', { name: 'Questions about your answers' })).toBeInTheDocument();
    const sent = mockFetch.mock.calls.filter(([url]) => String(url).endsWith('/route-questions/3/messages'));
    expect(sent.map(([, init]) => JSON.parse(String((init as RequestInit).body)))).toEqual([{ text: 'Yes, it is.' }]);
  });

  it('keeps the words when it could not be sent', async () => {
    refuse = true;
    const user = userEvent.setup();
    await user.type(await screen.findByLabelText('Your answer'), 'Yes, it is.');
    await user.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('This question is closed.');
    await waitFor(() => expect(screen.getByLabelText('Your answer')).toHaveValue('Yes, it is.'));
  });
});
