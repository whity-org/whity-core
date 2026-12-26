/** WHIT-2118: a step nobody can answer is given to somebody, or taken back. */

import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () =>
  jest.requireActual('./helpers/client-via-mock').clientVia(() => (url: string, options?: RequestInit) => mockApiClient(url, options))
);
const addToast = jest.fn();
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true, loading: false }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7 } }) }));

import { handedOnText, RouteStuck } from '@/components/documents/route-stuck';
import type { RouteWhere } from '@/components/documents/route-where';

const json = (status: number, body: unknown) =>
  Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });

function show(stuck: Partial<NonNullable<RouteWhere['stuck']>> | null) {
  const onChanged = jest.fn();
  const where = {
    next: null,
    now: null,
    take_back: null,
    stuck: stuck === null ? null : { step_id: 4, stage: 'Head', sent_back: false, can_move: false, can_take_back: false, can_end: false, ...stuck },
  } as unknown as RouteWhere;
  render(<RouteStuck routeId={5} where={where} onChanged={onChanged} />);
  return onChanged;
}

describe('A step nobody can answer', () => {
  beforeEach(() => {
    mockApiClient.mockReset();
    addToast.mockReset();
  });

  it('says nothing to somebody who can do nothing about it', () => {
    show({});
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('is moved to the chosen person, with a reason', async () => {
    mockApiClient.mockImplementation((_url: string, options?: RequestInit) =>
      options?.method === 'POST'
        ? json(200, { data: { moved: true } })
        : json(200, { data: { step_id: 4, people: [{ id: 9, name: 'Awss Haddad' }, { id: 8, name: 'Ahmad Khalil' }], more: false } })
    );
    const onChanged = show({ can_move: true });
    expect(screen.getByText('Nobody can do "Head" now')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Take it back' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Move it to somebody' }));
    const go = screen.getByRole('button', { name: 'Move it' });
    fireEvent.click(await screen.findByLabelText('Awss Haddad'));
    expect(go).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Why'), { target: { value: ' On leave ' } });
    fireEvent.click(go);
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    const [url, options] = mockApiClient.mock.calls.at(-1) as [string, RequestInit];
    expect(url).toBe('/api/v1/routes/5/move-to');
    expect(JSON.parse(String(options.body))).toEqual({ step_id: 4, profile_id: 9, reason: 'On leave' });
    expect(addToast).toHaveBeenCalledWith('Moved to Awss Haddad. They were told.', 'success');
  });

  it('keeps the reason and says why when it is refused', async () => {
    mockApiClient.mockImplementation((_url: string, options?: RequestInit) =>
      options?.method === 'POST'
        ? json(422, { error: 'Somebody can answer this now, so it stays with them.' })
        : json(200, { data: { step_id: 4, people: [{ id: 9, name: 'Awss Haddad' }], more: true } })
    );
    const onChanged = show({ can_move: true });
    fireEvent.click(screen.getByRole('button', { name: 'Move it to somebody' }));
    fireEvent.click(await screen.findByLabelText('Awss Haddad'));
    expect(screen.getByText('There are more people. Search by name to find them.')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Why'), { target: { value: 'On leave' } });
    fireEvent.click(screen.getByRole('button', { name: 'Move it' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Somebody can answer this now');
    expect(screen.getByLabelText('Why')).toHaveValue('On leave');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(onChanged).toHaveBeenCalled();
  });

  it('is taken back by whoever sent it', async () => {
    mockApiClient.mockImplementation(() => json(201, { data: {}, resolved: 0, delivered: 0 }));
    const onChanged = show({ can_take_back: true });
    expect(screen.queryByRole('button', { name: 'Move it to somebody' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Take it back' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(JSON.parse(String(mockApiClient.mock.calls[0][1].body))).toEqual({ action: 'taken_back' });
  });

  it('sent back to somebody who is gone is given to somebody else to change, or ended', async () => {
    mockApiClient.mockImplementation((_url: string, options?: RequestInit) =>
      options?.method === 'POST' ? json(200, { data: { ended: true } }) : json(200, { data: { step_id: 4, people: [], more: false } })
    );
    const onChanged = show({ sent_back: true, can_move: true, can_end: true });
    expect(screen.getByText('Whoever sent this can’t change it now')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Move it to somebody' }));
    expect(screen.getByText(/They can read and change all the answers/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('button', { name: 'End it' }));
    const end = screen.getByRole('button', { name: 'End it' });
    expect(end).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Why'), { target: { value: ' No longer needed ' } });
    fireEvent.click(end);
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    const [url, options] = mockApiClient.mock.calls.at(-1) as [string, RequestInit];
    expect(url).toBe('/api/v1/routes/5/end');
    expect(JSON.parse(String(options.body))).toEqual({ reason: 'No longer needed' });
  });

  it('says a document stays when it is ended', () => {
    show({ sent_back: true, can_end: true });
    expect(screen.queryByRole('button', { name: 'Move it to somebody' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'End it' }));
    expect(screen.getByText(/The document stays, and can be sent again. Your name/)).toBeInTheDocument();
  });

  it('reads as a sentence on the trail', () => {
    const t = (_key: string, fallback = '', vars: Record<string, string | number> = {}) =>
      fallback.replace(/\{(\w+)\}/g, (_all, name: string) => String(vars[name]));
    expect(handedOnText(t, false, ['Awss Haddad', 'Ahmad Khalil'], false)).toBe('Asked Awss Haddad, Ahmad Khalil, because nobody at this step could answer');
    expect(handedOnText(t, false, ['Awss Haddad'], true)).toBe('Moved to Awss Haddad, because nobody at this step could answer');
    expect(handedOnText(t, false, ['Awss Haddad'], true, false, ['Emad Nasser'])).toBe('Moved from Emad Nasser to Awss Haddad');
    expect(handedOnText(t, false, ['Awss Haddad'], true, true)).toBe('Given to Awss Haddad to change, because whoever sent it has no access any more');
  });
});
