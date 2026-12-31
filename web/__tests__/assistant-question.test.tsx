/** WHIT-2274: one question from an assistant, on its page. */

import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QuestionView } from '@/components/inbox/question-view';
import { questionAsker } from '@/lib/question-asker';
import { laterChoices } from '@/lib/later-choices';

const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => mockGet(...a), POST: (...a: unknown[]) => mockPost(...a) } }));

const asked = {
  id: 7, agent: { name: 'Website assistant', nameAr: 'مساعد الموقع' }, askedAs: null, status: 'open', question: 'Which photo?', reason: 'The page waits.',
  options: ['The oven', 'The bread shelf'], suggested: 1, suggestedWhy: 'It stays clear.', notChecked: 'The print.', against: 'The oven feels warmer.',
  link: null, dueAt: null, urgent: false, answer: null, note: null, answeredAt: null, readAt: null, laterUntil: null, createdAt: '2026-12-31T08:00:00Z',
};
const ok = (data: unknown) => Promise.resolve({ data: { data }, response: { ok: true, status: 200 } });
let now: Record<string, unknown>;

beforeEach(() => {
  now = { ...asked };
  mockGet.mockReset().mockImplementation(() => ok(now));
  mockPost.mockReset().mockImplementation((path: string, { body }: { body: Record<string, unknown> }) => {
    now = path.endsWith('/answer') ? { ...now, status: 'answered', answer: body.option, note: body.note } : { ...now, laterUntil: body.until };
    return ok(now);
  });
});

test('says the doubts, puts the suggested answer first, and sends the answer with a note', async () => {
  render(<QuestionView id={7} />);
  expect(await screen.findByRole('heading', { name: 'Which photo?' })).toBeInTheDocument();
  for (const said of ['The bread shelf. It stays clear.', 'The print.', 'The oven feels warmer.']) expect(screen.getByText(said)).toBeInTheDocument();
  expect(screen.getAllByRole('button').map((b) => b.textContent)).toEqual(['The bread shelf', 'The oven', 'Later']);

  await userEvent.type(screen.getByRole('textbox'), 'Tuesday’s');
  await userEvent.click(screen.getByRole('button', { name: 'The bread shelf' }));
  expect(mockPost.mock.calls[0][1].body).toEqual({ option: 1, note: 'Tuesday’s' });
  expect(await screen.findByText('Sent: The bread shelf')).toBeInTheDocument();

  await userEvent.click(screen.getByRole('button', { name: 'Change my answer' }));
  await userEvent.click(screen.getByRole('button', { name: 'The oven' }));
  expect(await screen.findByText('Sent: The oven')).toBeInTheDocument();
});

test('the name an assistant gave itself stands in quotation marks after the real app', async () => {
  now = { ...asked, agent: { name: 'Claude', nameAr: null }, askedAs: 'Marketing' };
  render(<QuestionView id={7} />);
  expect(await screen.findByText('Claude (“\u2068Marketing\u2069”)')).toBeInTheDocument();
  expect(questionAsker({ agent: { name: null, nameAr: null }, askedAs: 'التسويق' }, true, 'مساعد')).toBe('\u200fمساعد («\u2068التسويق\u2069»)');
  expect(questionAsker({ agent: { name: 'Claude', nameAr: null }, askedAs: null }, false, 'Assistant')).toBe('Claude');
});

test('an answer the assistant has read can not be changed', async () => {
  now = { ...asked, status: 'answered', answer: 0, readAt: '2026-12-31T09:00:00Z' };
  render(<QuestionView id={7} />);
  expect(await screen.findByText(/The assistant (has )?read it/)).toBeInTheDocument();
  expect(screen.queryByRole('button')).toBeNull();
});

test('read in the meantime, the page says so instead of failing', async () => {
  now = { ...asked, status: 'answered', answer: 0 };
  render(<QuestionView id={7} />);
  await userEvent.click(await screen.findByRole('button', { name: 'Change my answer' }));
  mockPost.mockImplementation(() => {
    now = { ...now, readAt: '2026-12-31T09:00:00Z' };
    return Promise.resolve({ error: {}, response: { ok: false, status: 409 } });
  });
  await userEvent.click(screen.getByRole('button', { name: 'The bread shelf' }));
  expect(await screen.findByText('Sent: The oven')).toBeInTheDocument();
  expect(screen.queryByRole('button')).toBeNull();
});

test('Later puts it off, and it can still be answered', async () => {
  render(<QuestionView id={7} />);
  await userEvent.click(await screen.findByRole('button', { name: 'Later' }));
  await userEvent.click(screen.getByRole('button', { name: 'Tomorrow' }));
  expect(await screen.findByText(/It comes back/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Answer now' }));
  expect(screen.getByRole('button', { name: 'The bread shelf' })).toBeInTheDocument();
});

test('this evening is offered only while it is still some time away', () => {
  expect(laterChoices(new Date(2026, 11, 31, 10, 30)).map((c) => [c.key, c.until])).toEqual([
    ['evening', new Date(2026, 11, 31, 19)],
    ['tomorrow', new Date(2027, 0, 1, 8)],
    ['week', new Date(2027, 0, 7, 8)],
  ]);
  expect(laterChoices(new Date(2026, 11, 31, 18, 5)).map((c) => c.key)).toEqual(['tomorrow', 'week']);
});
