/**
 * WHIT-1148: a plugin's guided setup opens at the first step its status route
 * says is not done, and Back and Next move between the steps.
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PluginSetupPage from '@/app/(protected)/admin/setup/[plugin]/page';
import { api, apiFetch } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn() },
  apiFetch: jest.fn(),
}));
let mockQuery = '';
jest.mock('next/navigation', () => ({
  useParams: () => ({ plugin: 'Salons' }),
  useSearchParams: () => new URLSearchParams(mockQuery),
}));
jest.mock('@/components/plugin/blocks/block-renderer', () => {
  const { useContext } = jest.requireActual('react');
  const { FormSavedContext } = jest.requireActual('@/components/plugin/blocks/form-saved');
  // A form that is saved when its `onSubmit` says so, as the real one is when the server does.
  const TestForm = ({ onSubmit }: { onSubmit: () => boolean }) => {
    const saved = useContext(FormSavedContext);
    return (
      <form onSubmit={(event) => { event.preventDefault(); if (onSubmit()) saved?.(); }}>
        <input aria-label="field" />
      </form>
    );
  };
  return {
    BlockRenderer: ({ blocks }: { blocks: Array<{ type: string; value?: string; onSubmit?: () => boolean }> }) =>
      blocks[0]?.onSubmit ? <TestForm onSubmit={blocks[0].onSubmit} /> : <div data-testid="blocks">{blocks.map((b) => b.value ?? b.type).join(',')}</div>,
  };
});

const mockGet = api.GET as jest.Mock;
const mockFetch = apiFetch as jest.Mock;

const SETUP = {
  plugin: 'Salons',
  title: 'Set up your salon',
  description: null,
  status: '/api/v1/salons/onboarding',
  steps: [
    { id: 'business', title: 'Your business', description: null, blocks: [{ type: 'text', value: 'business form' }] },
    { id: 'hours', title: 'Opening hours', description: null, blocks: [{ type: 'text', value: 'hours form' }] },
    { id: 'link', title: 'Your booking link', description: null, blocks: [{ type: 'text', value: 'link step' }] },
  ],
};

describe('PluginSetupPage', () => {
  beforeEach(() => {
    mockGet.mockResolvedValue({ data: { data: [SETUP] } });
    mockFetch.mockResolvedValue({ ok: true, json: async () => ({ data: { steps: { business: true, hours: false, link: false } } }) });
  });

  it('opens at the first step not done and moves with Next and Back', async () => {
    const user = userEvent.setup();
    render(<PluginSetupPage />);

    expect(await screen.findByText('hours form')).toBeInTheDocument();
    expect(mockFetch).toHaveBeenCalledWith('/api/v1/salons/onboarding');

    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByText('link step')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Finish' })).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Back' }));
    expect(await screen.findByText('hours form')).toBeInTheDocument();
  });

  it('opens the step a dashboard setup point names (SDK 1.115)', async () => {
    mockQuery = 'step=link';
    render(<PluginSetupPage />);

    expect(await screen.findByText('link step')).toBeInTheDocument();
    mockQuery = '';
  });

  it('says so when the plugin is off or has no setup here', async () => {
    mockGet.mockResolvedValue({ data: { data: [] } });
    render(<PluginSetupPage />);

    expect(await screen.findByText('Nothing to set up')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Go to Settings › Plugins' })).toHaveAttribute('href', '/admin/plugins');
  });
});

describe('going on keeps what was typed', () => {
  const submitted = jest.fn();

  beforeEach(() => {
    submitted.mockClear();
    mockGet.mockResolvedValue({
      data: {
        data: [
          {
            ...SETUP,
            steps: [
              { id: 'team', title: 'Your team', description: null, blocks: [{ type: 'testForm', onSubmit: submitted }] },
              { id: 'booking', title: 'Booking rules', description: null, blocks: [{ type: 'testForm', onSubmit: submitted }] },
              { id: 'link', title: 'Your booking link', description: null, blocks: [{ type: 'text', value: 'link step' }] },
            ],
          },
        ],
      },
    });
    mockFetch.mockResolvedValue({ ok: true, json: async () => ({ data: { steps: {} } }) });
  });

  it('saves a changed step before moving, and skips one left alone', async () => {
    const user = userEvent.setup();
    submitted.mockReturnValueOnce(false).mockReturnValue(true);
    render(<PluginSetupPage />);

    await user.type(await screen.findByLabelText('field'), 'noor@example.com');
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(submitted).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('heading', { name: 'Your team' })).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(await screen.findByRole('heading', { name: 'Booking rules' })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Back' }));
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(submitted).toHaveBeenCalledTimes(2);
  });

  it('opens the booking page before saying you are ready', async () => {
    const user = userEvent.setup();
    submitted.mockReturnValue(true);
    render(<PluginSetupPage />);

    await user.click(await screen.findByRole('button', { name: 'Next' }));
    expect(submitted).not.toHaveBeenCalled();
    await user.click(screen.getByRole('button', { name: 'Next' }));
    expect(submitted).toHaveBeenCalledTimes(1);
    expect(await screen.findByText('link step')).toBeInTheDocument();
  });
});
