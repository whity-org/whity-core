/**
 * A6: the tenants list searches on the server and deleting a workspace asks for
 * its name (tier 3); plan prices are typed in normal units and sent as minor
 * units; a promotion's fixed amount is the same.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn() }) }));

const apiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient }) }));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => apiClient));

const hasPermission = jest.fn<boolean, [string]>();
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission, loading: false, permissions: [] }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

import TenantsPage from '@/app/(protected)/admin/tenants/page';
import BillingPage from '@/app/(protected)/admin/billing/page';

const ok = (data: unknown) => ({ ok: true, status: 200, json: async () => ({ data }) });

const TENANTS = [
  { id: 7, name: 'Example Bakery', slug: 'example-bakery', userCount: 3, createdAt: '2026-01-01T00:00:00Z', closesAt: null, plan: null, status: { state: 'active', daysLeft: null } },
];

beforeEach(() => {
  jest.clearAllMocks();
  hasPermission.mockReturnValue(true);
});

describe('tenants list', () => {
  it('sends what is typed to the server as q, after a short pause', async () => {
    apiClient.mockResolvedValue(ok(TENANTS));
    render(<TenantsPage />);
    await screen.findByText('Example Bakery');
    expect(apiClient).toHaveBeenLastCalledWith('/api/v1/tenants?per_page=100');

    await userEvent.type(screen.getByRole('searchbox', { name: 'Search tenants' }), 'bak');
    await waitFor(() => expect(apiClient).toHaveBeenLastCalledWith('/api/v1/tenants?per_page=100&q=bak'));
  });

  it('says so when nothing matches, and offers to clear', async () => {
    apiClient.mockResolvedValueOnce(ok(TENANTS)).mockResolvedValue(ok([]));
    render(<TenantsPage />);
    await screen.findByText('Example Bakery');
    await userEvent.type(screen.getByRole('searchbox', { name: 'Search tenants' }), 'zzz');
    expect(await screen.findByText(/No workspaces match/)).toBeInTheDocument();
  });

  it('says why a deletion waits, since when, and names the table or file beneath', async () => {
    const waiting = (over: object) => ({ id: 3, name: 'Northwind', nameLanguage: 'en', names: { en: 'Northwind' }, closesAt: '2026-12-20T09:00:00Z', since: '2026-12-20T10:00:00Z', ahead: false, reasons: [], ...over });
    apiClient.mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => ({
        data: TENANTS,
        waitingDeletions: [
          waiting({ reasons: [{ code: 'files', details: ['tenants/3/documents/a.pdf'], more: 4 }, { code: 'refund', details: [], more: 0 }] }),
          waiting({ id: 4, name: 'Orbit', names: { en: 'Orbit' }, ahead: true, closesAt: '2027-01-03T09:00:00Z', reasons: [{ code: 'plugin_table', details: ['acme_orders'], more: 0 }] }),
        ],
      }),
    });
    render(<TenantsPage />);
    await screen.findByRole('heading', { name: 'Deleting Northwind is waiting' });
    const [now, later] = within(screen.getByRole('region', { name: 'Deletions that are waiting' })).getAllByRole('status');
    expect(within(now).getByRole('heading', { name: 'Deleting Northwind is waiting' })).toBeInTheDocument();
    expect(now).toHaveTextContent(/Since .*2026/);
    expect(now).toHaveTextContent('Some files can’t be deleted from the file storage.');
    expect(now).toHaveTextContent('A refund is still in progress.');
    expect(now).toHaveTextContent(/For whoever fixes it:\s*tenants\/3\/documents\/a\.pdf\s*and 4 more/);
    expect(within(later).getByRole('heading', { name: 'Something has to be fixed before Orbit can be deleted' })).toBeInTheDocument();
    expect(later).toHaveTextContent(/The 14 days end on .*2027/);
    expect(later).toHaveTextContent('acme_orders');
  });

  it('leads to the workspace when only the operator can end its subscription (WHIT-2130)', async () => {
    apiClient.mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => ({
        data: TENANTS,
        waitingDeletions: [{ id: 3, name: 'Northwind', nameLanguage: 'en', names: { en: 'Northwind' }, closesAt: null, since: '2026-12-20T10:00:00Z', ahead: false, reasons: [{ code: 'subscription', details: [], more: 0 }] }],
      }),
    });
    render(<TenantsPage />);
    expect(await screen.findByText(/no payment plugin is on that could stop it/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open Northwind' })).toHaveAttribute('href', '/admin/tenants/3');
  });

  it('keeps Delete disabled until the workspace name is typed, then asks who it is, then deletes', async () => {
    apiClient.mockImplementation(async (url: string, init?: { method?: string }) =>
      url.endsWith('/identity-check') ? ok({ method: 'totp', email_hint: null }) : init?.method === 'DELETE' ? ok({ id: 7 }) : ok(TENANTS)
    );
    render(<TenantsPage />);
    await screen.findByText('Example Bakery');
    await userEvent.click(screen.getByRole('button', { name: 'Row actions' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete' }));

    const confirm = await screen.findByRole('button', { name: 'Delete workspace' });
    expect(confirm).toBeDisabled();
    await userEvent.type(screen.getByLabelText('Type Example Bakery to confirm'), 'Example Bakery');
    expect(confirm).toBeEnabled();
    await act(async () => {
      await userEvent.click(confirm);
    });
    expect(apiClient).toHaveBeenCalledWith('/api/v1/tenants/7/deletion/identity-check', { method: 'POST' });
    expect(apiClient.mock.calls.some((c) => c[1]?.method === 'DELETE')).toBe(false);

    const dialog = await screen.findByRole('dialog', { name: 'Confirm it’s you' });
    fireEvent.change(within(dialog).getAllByRole('textbox')[0], { target: { value: '123456' } });
    await waitFor(() =>
      expect(apiClient).toHaveBeenCalledWith('/api/v1/tenants/7', expect.objectContaining({ method: 'DELETE', body: '{"code":"123456"}' }))
    );
  });
});

describe('plan prices', () => {
  it('shows an amount in normal units and sends minor units', async () => {
    apiClient.mockImplementation(async (url: string, init?: { method?: string }) => {
      if (url === '/api/v1/plans') return ok([{ id: 1, plan_key: 'plus', name: 'Plus', description: null, is_active: true }]);
      if (url === '/api/v1/plans/1/prices' && init?.method === 'POST') return ok({});
      if (url === '/api/v1/plans/1/prices')
        return ok([{ id: 9, plan_id: 1, currency: 'JOD', unit_amount: 49000, billing_period: 'month', is_per_seat: false, is_active: true }]);
      return ok([]);
    });
    render(<BillingPage />);
    expect(await screen.findByTestId('price-9')).toHaveTextContent('JOD 49.000');

    await userEvent.click(screen.getByTestId('add-price-1'));
    // A new price starts in the workspace currency, USD by default (CU.1): 12.5 is 1250 cents.
    await userEvent.type(screen.getByTestId('price-amount'), '12.5');
    await userEvent.click(screen.getByTestId('price-save'));
    await waitFor(() =>
      expect(apiClient).toHaveBeenCalledWith(
        '/api/v1/plans/1/prices',
        expect.objectContaining({ method: 'POST', body: expect.stringContaining('"unit_amount":1250') })
      )
    );
    expect(JSON.parse((apiClient.mock.calls.find((c) => c[1]?.method === 'POST') as [string, { body: string }])[1].body).currency).toBe('USD');
  });
});

describe('who sees a plan (WHIT-2186)', () => {
  const plan = { id: 1, plan_key: 'special', name: 'Special', description: null, is_active: true, is_private: false };
  const patches = () => apiClient.mock.calls.filter((c) => c[1]?.method === 'PATCH').map((c) => JSON.parse(c[1].body));

  type Named = { id: number; name: string };
  const answer = (over: { is_private?: boolean; offered_to?: Named[]; on_it_now?: Named[] } = {}) =>
    apiClient.mockImplementation(async (url: string) => {
      if (url === '/api/v1/plans') return ok([{ ...plan, ...over }]);
      if (url === '/api/v1/plans/1') return ok({ ...plan, offered_to: [], on_it_now: [], ...over });
      if (url.startsWith('/api/v1/tenants')) return ok([...TENANTS, { ...TENANTS[0], id: 8, name: 'Northwind' }]);
      return ok([]);
    });

  it('makes a plan private for the workspaces ticked', async () => {
    answer();
    render(<BillingPage />);
    await userEvent.click(await screen.findByTestId('audience-1'));
    expect(screen.queryByRole('checkbox', { name: 'Northwind' })).not.toBeInTheDocument();
    await userEvent.click(screen.getByTestId('audience-chosen'));
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Northwind' }));
    await userEvent.click(screen.getByTestId('audience-save'));
    await waitFor(() => expect(patches()).toEqual([{ is_private: true, offered_to: [8] }]));
  });

  it('keeps who it was offered to, and says a private plan is private', async () => {
    answer({ is_private: true, offered_to: [{ id: 7, name: 'Example Bakery' }] });
    render(<BillingPage />);
    expect(await screen.findByText('Private')).toBeInTheDocument();
    await userEvent.click(screen.getByTestId('audience-1'));
    expect(await screen.findByRole('checkbox', { name: 'Example Bakery' })).toBeChecked();
    await userEvent.click(screen.getByRole('checkbox', { name: 'Northwind' }));
    await userEvent.click(screen.getByTestId('audience-save'));
    await waitFor(() => expect(patches()).toEqual([{ is_private: true, offered_to: [7, 8] }]));
  });

  it('says when only the people who manage plans will see it', async () => {
    answer();
    render(<BillingPage />);
    await userEvent.click(await screen.findByTestId('audience-1'));
    await userEvent.click(screen.getByTestId('audience-chosen'));
    expect(await screen.findByText('With none chosen, only the people who manage plans see it.')).toBeInTheDocument();
    expect(screen.queryByTestId('audience-on-it')).not.toBeInTheDocument();
  });

  it('shows who is on the plan now and adds them when asked', async () => {
    answer({ on_it_now: [{ id: 7, name: 'Example Bakery' }] });
    render(<BillingPage />);
    await userEvent.click(await screen.findByTestId('audience-1'));
    await userEvent.click(screen.getByTestId('audience-chosen'));
    expect(await screen.findByTestId('audience-on-it')).toHaveTextContent('On this plan now: Example Bakery');
    await userEvent.click(screen.getByTestId('audience-add-on-it'));
    expect(screen.getByRole('checkbox', { name: 'Example Bakery' })).toBeChecked();
    expect(screen.queryByTestId('audience-add-on-it')).not.toBeInTheDocument();
    await userEvent.click(screen.getByTestId('audience-save'));
    await waitFor(() => expect(patches()).toEqual([{ is_private: true, offered_to: [7] }]));
  });
});
