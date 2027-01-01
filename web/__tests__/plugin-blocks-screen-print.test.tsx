/**
 * #2864: a `screen: 'blocks'` feature offers "Print or save as PDF" in its
 * header, unless its plugin opted out with `printable: false`.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';
import type { PluginFeature } from '@whity/plugin-sdk';

let features: PluginFeature[] = [];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false }) }));
jest.mock('next/navigation', () => ({
  useParams: () => ({ featureId: 'orders-board' }),
  useRouter: () => ({ push: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));
jest.mock('@/lib/plugin-features-context', () => ({
  usePluginFeatures: () => ({ features, isLoading: false }),
}));
jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

import PluginFeaturePage from '@/app/(protected)/admin/x/[featureId]/page';

function blocksFeature(print?: PluginFeature['print']): PluginFeature {
  return {
    id: 'orders-board',
    plugin: 'Orders',
    label: 'Orders board',
    icon: null,
    group: 'plugins',
    order: 10,
    screen: 'blocks',
    resource: null,
    action: null,
    embed: null,
    requiredPermission: 'orders:read',
    capabilities: { canCreate: false, canEdit: false, canDelete: false },
    blocks: [{ type: 'heading', level: 2, text: 'Today' }],
    ...(print ? { print } : {}),
  };
}

describe('a blocks screen', () => {
  it('offers Print or save as PDF', () => {
    features = [blocksFeature({ printable: true, orientation: 'portrait' })];
    render(<PluginFeaturePage />);

    expect(screen.getByText('Today')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Print or save as PDF' })).toBeInTheDocument();
  });

  it('offers it when an older host says nothing about printing', () => {
    features = [blocksFeature()];
    render(<PluginFeaturePage />);

    expect(screen.getByRole('button', { name: 'Print or save as PDF' })).toBeInTheDocument();
  });

  it('does not offer it when the plugin opted out', () => {
    features = [blocksFeature({ printable: false, orientation: 'portrait' })];
    render(<PluginFeaturePage />);

    expect(screen.getByText('Today')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Print or save as PDF' })).not.toBeInTheDocument();
  });
});
