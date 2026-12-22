/** WHIT-1762: mail systems open links by themselves, so only the button stops the reminders. */
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const post = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { POST: (...args: unknown[]) => post(...args) } }));
jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
jest.mock('@/components/proposals/public-proposal', () => ({
  ...jest.requireActual('@/components/proposals/public-proposal'),
  useStartInLanguage: jest.fn(),
}));

import StopRemindersPage from '@/app/stop-reminders/[token]/page';

const TOKEN = 'a'.repeat(64);

async function open(token = TOKEN) {
  await act(async () => {
    render(<StopRemindersPage params={Promise.resolve({ token })} searchParams={Promise.resolve({ lang: 'en' })} />);
  });
}

beforeEach(() => post.mockReset());

it('changes nothing when it is only opened', async () => {
  const before = globalThis.fetch;
  const fetched = jest.fn();
  globalThis.fetch = fetched;
  await open();
  expect(screen.getAllByRole('button')).toHaveLength(1);
  expect(post).not.toHaveBeenCalled();
  expect(fetched).not.toHaveBeenCalled();
  globalThis.fetch = before;
});

it('stops them on the press', async () => {
  post.mockResolvedValue({ response: { ok: true, status: 200 } });
  await open();
  await userEvent.click(screen.getByRole('button', { name: 'Stop reminders about this form' }));
  expect(post).toHaveBeenCalledTimes(1);
  expect(await screen.findByText('No more reminders about this form')).toBeInTheDocument();
});

it('asks nothing of the server for a broken link', async () => {
  await open('short');
  expect(screen.getByText('This link doesn’t work any more')).toBeInTheDocument();
  expect(post).not.toHaveBeenCalled();
});
