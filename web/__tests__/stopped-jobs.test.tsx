import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));

const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));

import { StoppedJobs } from '@/components/admin/stopped-jobs';

const answer = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body, headers: new Headers() });

const job = (id: string, more: object = {}) => ({
  id,
  label: { en: 'Booking reminder', ar: 'تذكير بحجز' },
  done: { en: 'Some people may have got the message already.', ar: 'ربما وصلت الرسالة إلى بعض الأشخاص.' },
  workspace: 'Example Bakery',
  times: 1,
  started_at: '2026-12-25T20:00:00Z',
  failed: false,
  can_run: true,
  ...more,
});

describe('StoppedJobs (WHIT-2033)', () => {
  beforeEach(() => {
    mockApiClient.mockReset();
    mockToast.mockReset();
  });

  it('says what stopped, for whom, and runs it again after a question', async () => {
    mockApiClient.mockResolvedValueOnce(answer({ data: [job('7', { times: 3 })] })).mockResolvedValue(answer({ data: { id: '7' } }));
    const { container } = render(<StoppedJobs />);

    expect(await screen.findByText('Booking reminder')).toBeInTheDocument();
    expect(screen.getByText('Example Bakery')).toBeInTheDocument();
    expect(screen.getByText(/3 times/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Run again' }));
    expect(mockApiClient).toHaveBeenCalledTimes(1);

    const dialog = await screen.findByRole('alertdialog');
    expect(dialog).toHaveTextContent('Some people may have got the message already.');
    fireEvent.click(Array.from(dialog.querySelectorAll('button')).find((b) => b.textContent === 'Run again') as HTMLElement);
    await waitFor(() => expect(container).toBeEmptyDOMElement());
    expect(mockApiClient.mock.calls[1][0]).toContain('/platform/stopped-jobs/7/run');
  });

  it('tells a job that failed each time from one that was cut off', async () => {
    mockApiClient.mockResolvedValue(answer({ data: [job('7'), job('9', { failed: true, started_at: null })] }));
    render(<StoppedJobs />);

    expect(await screen.findByText(/cut off$|cut off ·/)).toBeInTheDocument();
    expect(screen.getByText(/failed each time$/)).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Run again' })).toHaveLength(2);
  });

  it('leaves one, and offers no second run where that is not safe', async () => {
    mockApiClient.mockResolvedValueOnce(answer({ data: [job('8', { can_run: false })] })).mockResolvedValue(answer({ data: { id: '8' } }));
    const { container } = render(<StoppedJobs />);

    fireEvent.click(await screen.findByRole('button', { name: 'Leave it' }));
    expect(screen.queryByRole('button', { name: 'Run again' })).toBeNull();
    await waitFor(() => expect(container).toBeEmptyDOMElement());
    expect(mockApiClient.mock.calls[1][0]).toContain('/platform/stopped-jobs/8/leave');
  });

  it('shows nothing for somebody who may not read it', async () => {
    mockApiClient.mockResolvedValue(answer({ error: 'Forbidden' }, 403));
    const { container } = render(<StoppedJobs />);
    await waitFor(() => expect(mockApiClient).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });
});
