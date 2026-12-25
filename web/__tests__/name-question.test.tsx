import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/** WHIT-1980: one quiet question about the name, answered or skipped, and the name in the profile. */
let mockQuestion: { kind: 'ask' | 'confirm'; name: string } | null = null;
const mockRefresh = jest.fn(() => Promise.resolve());
let mockPath = '/dashboard';
jest.mock('next/navigation', () => ({ usePathname: () => mockPath }));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ nameQuestion: mockQuestion, refreshAuth: mockRefresh, user: { display_name: 'sara.h' } }),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
const PUT = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { PUT: (...a: unknown[]) => PUT(...a) } }));

import { NameQuestion } from '@/components/auth/name-question';
import { MyNameSettings } from '@/components/settings/my-name-settings';

const answers = (status: number) => PUT.mockResolvedValue({ response: new Response(null, { status }) });

describe('the question about a name', () => {
  beforeEach(() => {
    PUT.mockReset();
    mockRefresh.mockClear();
    mockPath = '/dashboard';
  });

  it('stays out of the way of a chat, a form or a payment', () => {
    mockQuestion = { kind: 'ask', name: '' };
    mockPath = '/chat';
    render(<NameQuestion on="/dashboard" />);
    expect(screen.queryByTestId('name-question')).toBeNull();
  });

  it('shows nothing when there is nothing to ask', () => {
    mockQuestion = null;
    render(<NameQuestion on="/dashboard" />);
    expect(screen.queryByTestId('name-question')).toBeNull();
  });

  it('takes the name of somebody nobody has named', async () => {
    mockQuestion = { kind: 'ask', name: '' };
    answers(200);
    render(<NameQuestion on="/dashboard" />);
    expect(screen.getByRole('button', { name: 'Use this name' })).toBeDisabled();
    await userEvent.type(screen.getByLabelText('What do you want to be called?'), 'Sara');
    await userEvent.click(screen.getByRole('button', { name: 'Use this name' }));
    expect(PUT).toHaveBeenCalledWith('/api/v1/me/name', { body: { name: 'Sara' } });
    await waitFor(() => expect(mockRefresh).toHaveBeenCalled());
  });

  it('lets them confirm the name their sign-in brought with one press, or skip', async () => {
    mockQuestion = { kind: 'confirm', name: 'Sara Haddad' };
    answers(200);
    render(<NameQuestion on="/dashboard" />);
    expect(screen.getByLabelText('Is this what you want to be called?')).toHaveValue('Sara Haddad');
    await userEvent.click(screen.getByRole('button', { name: 'Use this name' }));
    expect(PUT).toHaveBeenLastCalledWith('/api/v1/me/name', { body: { name: 'Sara Haddad' } });
    await userEvent.click(screen.getByRole('button', { name: 'Not now' }));
    expect(PUT).toHaveBeenLastCalledWith('/api/v1/me/name', { body: { skip: true } });
  });

  it('says so when it was not saved', async () => {
    mockQuestion = { kind: 'ask', name: '' };
    answers(500);
    render(<NameQuestion on="/dashboard" />);
    await userEvent.click(screen.getByRole('button', { name: 'Not now' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('wasn’t saved');
    expect(mockRefresh).not.toHaveBeenCalled();
  });

  it('is changed in the profile at any time', async () => {
    answers(200);
    render(<MyNameSettings />);
    const field = screen.getByLabelText('What you want to be called');
    expect(field).toHaveValue('sara.h');
    await userEvent.clear(field);
    await userEvent.type(field, 'Sara');
    await userEvent.click(screen.getByRole('button', { name: 'Save name' }));
    expect(PUT).toHaveBeenCalledWith('/api/v1/me/name', { body: { name: 'Sara' } });
    await waitFor(() => expect(mockRefresh).toHaveBeenCalled());
  });
});
