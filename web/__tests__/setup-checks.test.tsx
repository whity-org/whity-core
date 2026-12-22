import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));

const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));

import { SetupChecks } from '@/components/admin/setup-checks';

const answer = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body, headers: new Headers() });

const check = (key: string) => ({
  key,
  problem: 'Server words for the problem.',
  fix: 'Server words for the fix.',
  values: { people: 5, address: '172.18.0.4' },
});

describe('SetupChecks (WHIT-1760)', () => {
  beforeEach(() => mockApiClient.mockReset());

  it('says who is affected and what to set', async () => {
    mockApiClient.mockResolvedValue(answer({ data: [check('visitor_address.not_trusted')] }));
    render(<SetupChecks />);

    expect(await screen.findByText(/from 5 people.*172\.18\.0\.4/)).toBeInTheDocument();
    expect(screen.getByText(/WHITY_TRUSTED_PROXIES/)).toBeInTheDocument();
  });

  it('turns error collecting on in one click', async () => {
    mockApiClient.mockResolvedValue(answer({ data: [check('errors.not_collected')] }));
    const { container } = render(<SetupChecks />);
    fireEvent.click(await screen.findByRole('button', { name: 'Turn on' }));

    await waitFor(() => expect(container).toBeEmptyDOMElement());
    const [url, init] = mockApiClient.mock.calls[1];
    expect(url).toContain('/settings/global');
    expect(JSON.parse(init.body).settings).toEqual({
      'error_tracking.enabled': 'true',
      'error_tracking.provider': 'internal',
    });
  });

  it('uses the server words for a check it does not know', async () => {
    mockApiClient.mockResolvedValue(answer({ data: [check('something.new')] }));
    render(<SetupChecks />);

    expect(await screen.findByText('Server words for the fix.')).toBeInTheDocument();
  });

  it.each([
    ['nothing to change', { data: [] }, 200],
    ['somebody who may not read it', { error: 'Forbidden' }, 403],
  ])('shows nothing for %s', async (_name, body, status) => {
    mockApiClient.mockResolvedValue(answer(body, status as number));
    const { container } = render(<SetupChecks />);

    await waitFor(() => expect(mockApiClient).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });
});
