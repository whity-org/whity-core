/**
 * WHIT-1960: a link to a screen of a paid plugin that is off here because it is
 * not paid for says so. Any other missing screen reads as it always did.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useParams: () => ({ featureId: 'stock-count' }),
  usePathname: () => '/admin/x/stock-count',
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
}));
jest.mock('@/lib/plugin-features-context', () => ({
  usePluginFeatures: () => ({ features: [], isLoading: false }),
}));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false }) }));
const mockGet = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...args: unknown[]) => mockGet(...args) } }));

import PluginFeaturePage from '@/app/(protected)/admin/x/[featureId]/page';

const message = 'Stock counts is a paid plugin, and it is off in this workspace. You can try it free in Settings › Plugins.';

describe('a link to a paid plugin that is off', () => {
  it('shows the server’s sentence and the way to turn it on to whoever may pay', async () => {
    mockGet.mockResolvedValue({ data: { data: { plugin: 'Stock counts', message, mayTurnOn: true } } });
    render(<PluginFeaturePage />);
    expect(await screen.findByText(message)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Open Settings › Plugins/ })).toHaveAttribute('href', '/admin/plugins');
    expect(mockGet).toHaveBeenCalledWith('/api/v1/frontend/features/{id}/unpaid', { params: { path: { id: 'stock-count' } } });
  });

  it('shows the sentence without a link to anybody else', async () => {
    mockGet.mockResolvedValue({ data: { data: { plugin: 'Stock counts', message, mayTurnOn: false } } });
    render(<PluginFeaturePage />);
    expect(await screen.findByText(message)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Open Settings/ })).not.toBeInTheDocument();
  });

  it.each([
    ['nothing is known about it', () => mockGet.mockResolvedValue({ data: { data: null } })],
    ['the question fails', () => mockGet.mockRejectedValue(new Error('offline'))],
  ])('reads as before when %s', async (_why, answer) => {
    answer();
    render(<PluginFeaturePage />);
    expect(await screen.findByText(/does not exist or you do not have permission/)).toBeInTheDocument();
  });
});
