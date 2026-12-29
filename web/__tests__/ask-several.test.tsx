/** Sending several applications to reviewers together (WHIT-2173): choosing them, whom, the check, and what was left out. */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = 'at=together';
const mockRouter = { push: jest.fn(), replace: jest.fn() };
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/reviews', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => mockRouter }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import { ReviewsList } from '@/components/guided-review/reviews-list';

const [AHMAD, IBRAHIM] = [31, 32];
const item = (id: number, over: Record<string, unknown> = {}) => ({
  route_id: id, subject_type: 'form_submission', subject_id: id, headline: `Study ${id}`, form: { en: 'Request' }, reference: null, applicant: 'Emad Nasser', sent_at: '2026-12-21 08:00:00', can_ask: true, reason: null, asked: [], ...over,
});
const email = (n: number) => ({ language: 'en', subject: `Your opinion is asked for on ${n} applications`, body: `Awss asks about ${n}.`, button: 'See the applications' });
const person = (profile_id: number, name: string, applications: number[], over: Record<string, unknown> = {}) => ({ profile_id, name, applications, asked: [], left_out: [], reading: 0, email: email(applications.length), ...over });

const json = (body: unknown, status = 200) => Promise.resolve({ ok: status < 300, status, json: async () => body });
let items: unknown[];
let people: unknown[];
let gone: number[];
let result: () => Promise<unknown>;
let back: () => Promise<unknown>;
let posted: Record<string, unknown>[];
beforeEach(() => {
  mockSearch = 'at=together';
  mockRouter.push.mockReset();
  mockRouter.replace.mockReset();
  posted = [];
  gone = [];
  items = [item(1), item(2), item(3, { asked: ['Ibrahim Mansour'] }), item(4, { can_ask: false, reason: 'decide' })];
  people = [person(AHMAD, 'Ahmad Khalil', [1, 2, 3]), person(IBRAHIM, 'Ibrahim Mansour', [1, 2], { asked: [3] })];
  result = () => json({ data: { asked: [{ id: 71, route_id: 1, reviewer_profile_id: AHMAD }], skipped: [] } });
  back = () => json({ data: { taken_back: [71], left: [] } });
  mockFetch.mockReset();
  mockFetch.mockImplementation((url: string, init?: RequestInit) => {
    if (init?.method === 'POST') {
      posted.push(JSON.parse(String(init.body)) as Record<string, unknown>);
      return url.includes('/take-back') ? back() : result();
    }
    if (url.includes('/ask/people')) {
      const query = new URL(url, 'https://x.test').searchParams;
      const days = Number(query.get('days') ?? 3);
      return json({ data: { days, default_days: 3, due_at: `2027-01-0${days === 7 ? 5 : 1} 09:00:00`, applications: (query.get('routes') ?? '').split(',').map(Number).filter((id) => !gone.includes(id)), people } });
    }
    return url.includes('/me/reviews/ask') ? json({ data: items }) : json({}, 404);
  });
});

const user = userEvent.setup();
const show = () => {
  const { rerender } = render(<ReviewsList />);
  return (step: string) => {
    mockSearch = `at=${step}`;
    rerender(<ReviewsList />);
  };
};
const heading = (name: string) => screen.findByRole('heading', { level: 1, name });

/** To the check, for all three and both people. */
async function toCheck() {
  const go = show();
  await user.click(await screen.findByRole('button', { name: 'Choose all 3' }));
  go('reviewers');
  await user.click(await screen.findByRole('checkbox', { name: 'Ahmad Khalil' }));
  await user.click(screen.getByRole('checkbox', { name: 'Ibrahim Mansour' }));
  return go;
}

it('starts with nothing chosen, says what pressing does, and why one can’t be sent', async () => {
  show();
  await heading('Which applications do you want to send to reviewers?');
  expect(screen.getByText('Press each application you want to send. A tick means it will be sent.')).toBeInTheDocument();
  expect(screen.getAllByRole('checkbox')).toHaveLength(3);
  screen.getAllByRole('checkbox').forEach((one) => expect(one).not.toBeChecked());
  expect(screen.getByText('Nothing chosen yet')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Next: choose reviewers' })).toBeDisabled();
  expect(screen.getByText('Ibrahim Mansour was asked, no answer yet')).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'You can’t send this one' })).toBeInTheDocument();
  expect(screen.getByText('It waits for your decision, not for an opinion')).toBeInTheDocument();

  await user.click(screen.getByRole('checkbox', { name: 'Study 2' }));
  expect(screen.getByText('1 application chosen')).toBeInTheDocument();
  expect(screen.getByText('Will be sent')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Choose all 3' }));
  expect(screen.getByText('3 applications chosen')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Choose none' }));
  expect(screen.getByText('Nothing chosen yet')).toBeInTheDocument();
  await user.click(screen.getByRole('checkbox', { name: 'Study 1' }));
  await user.click(screen.getByRole('button', { name: 'Next: choose reviewers' }));
  expect(mockRouter.push).toHaveBeenCalledWith('/admin/reviews?at=reviewers');
});

it('shows what each gets word for word, sends once, and says what was left out', async () => {
  const go = await toCheck();
  expect(screen.getByText('Already asked about 1 of these. Only the others are sent.')).toBeInTheDocument();
  await user.click(screen.getByRole('radio', { name: '7 days' }));
  await user.type(screen.getByRole('textbox', { name: 'What should they look at?' }), 'The cost first.');
  await user.click(screen.getByRole('button', { name: 'Next: check before sending' }));
  expect(mockRouter.push).toHaveBeenCalledWith('/admin/reviews?at=send');
  go('send');

  await heading('Send to Ahmad Khalil and Ibrahim Mansour?');
  expect(screen.getByText('3 applications, one email')).toBeInTheDocument();
  expect(screen.getByText('2 applications, one email')).toBeInTheDocument();
  expect(screen.getByText('Not “Study 3”: already asked, no answer yet.')).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'The email to Ahmad Khalil' })).toBeInTheDocument();
  expect(screen.getByText('Your opinion is asked for on 3 applications')).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'The email to Ibrahim Mansour' })).toBeInTheDocument();
  expect(screen.getByText('The cost first.')).toBeInTheDocument();
  expect(posted).toEqual([]);

  result = () =>
    json({ data: { asked: [{ id: 71, route_id: 1, reviewer_profile_id: AHMAD }, { id: 72, route_id: 1, reviewer_profile_id: IBRAHIM }], skipped: [{ route_id: 2, reviewer_profile_id: null, reason: 'withdrawn' }, { route_id: 3, reviewer_profile_id: IBRAHIM, reason: 'asked' }] } });
  await user.click(screen.getByRole('button', { name: 'Send' }));
  expect(posted).toEqual([{ routes: [1, 2, 3], reviewers: [AHMAD, IBRAHIM], days: 7, message: 'The cost first.' }]);
  await waitFor(() => expect(mockRouter.replace).toHaveBeenCalledWith('/admin/reviews?at=sent'));
  go('sent');
  await heading('Sent to Ahmad Khalil and Ibrahim Mansour');
  expect(screen.getByText('1 application was skipped')).toBeInTheDocument();
  expect(screen.getByText('“Study 2” was taken back by the person who sent it, so nobody was asked about it.')).toBeInTheDocument();
  expect(screen.getByText('Ibrahim Mansour was not asked about “Study 3” again: already asked, no answer yet.')).toBeInTheDocument();

  back = () => json({ data: { taken_back: [71], left: [72] } });
  await user.click(screen.getByRole('button', { name: 'Take it back' }));
  await heading('Taken back');
  expect(posted[1]).toEqual({ opinions: [71, 72] });
  expect(screen.getByText('1 request stays: it was answered, or it ended.')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Back to the list' })).toHaveAttribute('href', '/admin/reviews');
});

it('needs somebody to ask, and leaves out who can read none of them', async () => {
  people = [person(AHMAD, 'Ahmad Khalil', [1]), person(IBRAHIM, 'Ibrahim Mansour', [], { asked: [1], email: null })];
  const go = show();
  await user.click(await screen.findByRole('checkbox', { name: 'Study 1' }));
  go('reviewers');
  await heading('Who should read this application?');
  expect(screen.queryByRole('checkbox', { name: 'Ibrahim Mansour' })).not.toBeInTheDocument();
  expect(within(screen.getByRole('list', { name: 'Reviewers' })).getByText('Already asked. No answer yet.')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Next: check before sending' }));
  expect(screen.getByRole('alert')).toHaveTextContent('Choose at least one person.');
  expect(mockRouter.push).not.toHaveBeenCalled();
});

it('keeps everything when sending fails, and says so', async () => {
  const go = await toCheck();
  gone = [2];
  people = [person(AHMAD, 'Ahmad Khalil', [1, 3], { email: null })];
  go('send');
  await heading('Send to Ahmad Khalil?');
  expect(screen.getByText('Left out, because it can’t be sent any more: “Study 2”.')).toBeInTheDocument();
  expect(screen.getByText('No email goes to Ahmad Khalil. It waits for them in Whity.')).toBeInTheDocument();
  result = () => json({}, 503);
  await user.click(screen.getByRole('button', { name: 'Send' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('It was not sent. Try again.');
  expect(mockRouter.replace).not.toHaveBeenCalled();
  expect(screen.getByRole('button', { name: 'Send' })).toBeEnabled();
});

it('says so when nothing went, and starts again after a reload', async () => {
  const go = await toCheck();
  go('send');
  result = () => json({ data: { asked: [], skipped: [1, 2, 3].map((route_id) => ({ route_id, reviewer_profile_id: null, reason: 'gone' })) } });
  await user.click(await screen.findByRole('button', { name: 'Send' }));
  await waitFor(() => expect(mockRouter.replace).toHaveBeenCalled());
  go('sent');
  await heading('Nothing was sent');
  expect(screen.getByText('3 applications were skipped')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Take it back' })).not.toBeInTheDocument();
});

it.each(['reviewers', 'send', 'sent'])('shows the first step when nothing is chosen at %s', async (step) => {
  mockSearch = `at=${step}`;
  show();
  await heading('Which applications do you want to send to reviewers?');
});

it('has a page for nothing to send, and one for not loading', async () => {
  items = [item(4, { can_ask: false, reason: 'nobody' })];
  const { unmount } = render(<ReviewsList />);
  await heading('There is nothing to send to reviewers now');
  expect(screen.queryByRole('button', { name: 'Next: choose reviewers' })).not.toBeInTheDocument();
  unmount();
  mockFetch.mockImplementation(() => json({}, 503));
  render(<ReviewsList />);
  expect(await screen.findByRole('button', { name: 'Try again' })).toBeInTheDocument();
});
