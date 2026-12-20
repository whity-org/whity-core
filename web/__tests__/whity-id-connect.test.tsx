/**
 * WHIT-1623: Connect to Whity ID on the operator's single sign-on page, and the page Whity ID
 * returns the operator to.
 */

import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const GET = jest.fn();
const POST = jest.fn();
const DELETE = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...args: unknown[]) => GET(...args),
    POST: (...args: unknown[]) => POST(...args),
    DELETE: (...args: unknown[]) => DELETE(...args),
  },
}));

let search = new URLSearchParams();
const assign = jest.fn();
jest.mock('@/lib/external-navigate', () => ({ navigateExternal: (url: string) => assign(url) }));
jest.mock('next/navigation', () => ({ useSearchParams: () => search }));

import { WhityIdConnectCard } from '@/components/admin/whity-id-connect-card';
import WhityIdConnectedPage from '@/app/(protected)/admin/settings/whity-id/connected/page';

const BASE = {
  whity_id: 'https://id.whity.test',
  return_uri: 'https://bakery.example.test/admin/settings/whity-id/connected',
  set_by_environment: false,
  environment_issuer: null,
};

const CONNECTED = {
  ...BASE,
  connected: true,
  issuer: 'https://id.whity.test',
  client_id: 'inst_client_123',
  instance_id: 'inst_42',
  provider_id: 3,
  connected_at: '2026-12-15T10:00:00+00:00',
  status: 'check_failed',
  reason: "Your instance doesn't name Whity ID yet.",
  checked_at: '2026-12-15T10:00:00+00:00',
};

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  DELETE.mockReset();
  search = new URLSearchParams();
});

describe('WhityIdConnectCard', () => {
  it('offers Connect when not connected and sends the browser to Whity ID', async () => {
    GET.mockResolvedValue({ data: { data: { ...BASE, connected: false } } });
    POST.mockResolvedValue({ data: { data: { url: 'https://id.whity.test/developer/instances/connect?state=s' } } });

    render(<WhityIdConnectCard addToast={jest.fn()} />);
    fireEvent.click(await screen.findByTestId('whity-id-connect'));

    await waitFor(() => expect(assign).toHaveBeenCalledWith('https://id.whity.test/developer/instances/connect?state=s'));
    expect(POST).toHaveBeenCalledWith('/api/v1/whity-id/connect');
  });

  it('shows the last check in plain words, checks again, and asks before disconnecting', async () => {
    GET.mockResolvedValue({ data: { data: CONNECTED } });
    POST.mockResolvedValue({ data: { data: { ...CONNECTED, status: 'connected', reason: null } } });
    DELETE.mockResolvedValue({ data: { data: { ...BASE, connected: false, switched_off: true } } });
    const addToast = jest.fn();
    const onChanged = jest.fn();

    render(<WhityIdConnectCard addToast={addToast} onChanged={onChanged} />);

    expect(await screen.findByTestId('whity-id-status')).toHaveTextContent('Check failed');
    expect(screen.getByTestId('whity-id-reason')).toHaveTextContent("Your instance doesn't name Whity ID yet.");
    expect(screen.queryByText(/secret/i)).toBeNull();

    fireEvent.click(screen.getByTestId('whity-id-check'));
    await waitFor(() => expect(POST).toHaveBeenCalledWith('/api/v1/whity-id/check'));

    fireEvent.click(screen.getByTestId('whity-id-disconnect'));
    expect(DELETE).not.toHaveBeenCalled();
    fireEvent.click(screen.getByTestId('whity-id-confirm-disconnect'));
    await waitFor(() => expect(DELETE).toHaveBeenCalledWith('/api/v1/whity-id/connection'));
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
  });

  it("says when the server's configuration decides the issuer", async () => {
    GET.mockResolvedValue({
      data: { data: { ...BASE, connected: false, set_by_environment: true, environment_issuer: 'https://auth.example.test' } },
    });

    render(<WhityIdConnectCard addToast={jest.fn()} />);

    expect(await screen.findByTestId('whity-id-environment')).toHaveTextContent('https://auth.example.test');
  });
});

describe('the page Whity ID returns to', () => {
  it('sends the code and state to the server and shows the result', async () => {
    search = new URLSearchParams({ code: 'code-1', state: 'state-1' });
    POST.mockResolvedValue({ data: { data: { ...CONNECTED, status: 'connected', reason: null } } });

    render(<WhityIdConnectedPage />);

    await waitFor(() =>
      expect(POST).toHaveBeenCalledWith('/api/v1/whity-id/connect/complete', { body: { code: 'code-1', state: 'state-1' } })
    );
    expect(await screen.findByTestId('whity-id-connected-result')).toHaveTextContent('Connected.');
  });

  it('says plainly when the operator cancelled in Whity ID, and claims nothing', async () => {
    search = new URLSearchParams({ error: 'access_denied', state: 'state-1' });

    render(<WhityIdConnectedPage />);

    expect(await screen.findByRole('alert')).toHaveTextContent('Connecting was cancelled in Whity ID.');
    expect(POST).not.toHaveBeenCalled();
  });
});
