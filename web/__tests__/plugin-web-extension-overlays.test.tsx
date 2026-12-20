/**
 * Plugin overlays: what a plugin shows over every page, core pages included,
 * such as a guided tour's step card. Pinned here:
 *
 *   - the contract refuses a malformed overlay at build time;
 *   - an overlay mounts only for people who have its feature and permission;
 *   - it gets the host, with every page's pathname;
 *   - it sits in the shell chrome (hidden for printing and focus mode);
 *   - one that throws is dropped, and the page carries on.
 */

import React from 'react';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { render, screen } from '@testing-library/react';
import { defineWebExtension, useWhityHost } from '@whity/plugin-sdk/web';
import type { PluginFeature } from '@/lib/plugin-features';

let pathname = '/admin/settings';
jest.mock('next/navigation', () => ({
  usePathname: () => pathname,
  useSearchParams: () => new URLSearchParams(''),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
}));

let features: PluginFeature[] = [];
jest.mock('@/lib/plugin-features-context', () => ({
  useOptionalPluginFeatures: () => ({ features, isLoading: false }),
  usePluginFeatures: () => ({ features, isLoading: false }),
}));
jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn() }, apiFetch: jest.fn() }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 7, email: 'amro@example.com', display_name: 'Amro Saleh', role: 'admin', tenant_id: 3 } }),
}));
let held = new Set<string>(['learnco_tours:view']);
jest.mock('@/lib/capabilities-context', () => ({
  useCapabilitiesContext: () => ({ has: (permission: string) => held.has(permission) }),
}));

import {
  WebExtensionOverlays,
  registerWebExtension,
  resetWebExtensionsForTests,
} from '@/lib/plugin-web-extensions';

const feature = (id: string): PluginFeature => ({ id, title: { en: id, ar: id } }) as unknown as PluginFeature;

function TourCard() {
  const host = useWhityHost();
  return (
    <div data-testid="tour">
      {host.pathname} | {host.basePath}
    </div>
  );
}

function Broken(): React.ReactNode {
  throw new Error('tour broke');
}

const Screen = () => null;

beforeEach(() => {
  resetWebExtensionsForTests();
  features = [feature('learnco-tours')];
  held = new Set(['learnco_tours:view']);
  pathname = '/admin/settings';
});

describe('defineWebExtension overlays', () => {
  it('keeps a well-formed overlay', () => {
    const ext = defineWebExtension({
      plugin: 'LearnCo',
      screens: { 'learnco-tours': Screen },
      overlays: [{ id: 'tours', feature: 'learnco-tours', component: TourCard }],
    });
    expect(ext.overlays).toHaveLength(1);
  });

  it('refuses a duplicate id, a bad feature id, or no component', () => {
    const base = { plugin: 'LearnCo', screens: { 'learnco-tours': Screen } };
    expect(() =>
      defineWebExtension({
        ...base,
        overlays: [
          { id: 'tours', feature: 'learnco-tours', component: TourCard },
          { id: 'tours', feature: 'learnco-tours', component: TourCard },
        ],
      })
    ).toThrow(/unique/);
    expect(() =>
      defineWebExtension({ ...base, overlays: [{ id: 'tours', feature: 'Learn Co', component: TourCard }] })
    ).toThrow(/feature id/);
    expect(() =>
      defineWebExtension({
        ...base,
        overlays: [{ id: 'tours', feature: 'learnco-tours', component: undefined as unknown as typeof TourCard }],
      })
    ).toThrow(/component/);
  });
});

describe('WebExtensionOverlays', () => {
  const register = (overlays: Parameters<typeof defineWebExtension>[0]['overlays']) =>
    registerWebExtension(defineWebExtension({ plugin: 'LearnCo', screens: { 'learnco-tours': Screen }, overlays }));

  it('mounts on a core page with the host and that page’s pathname, inside the shell chrome', () => {
    register([{ id: 'tours', feature: 'learnco-tours', component: TourCard, permission: 'learnco_tours:view' }]);
    const { container } = render(<WebExtensionOverlays />);

    expect(screen.getByTestId('tour')).toHaveTextContent('/admin/settings | /admin/x/learnco-tours');
    expect(container.querySelector('[data-shell-chrome][data-plugin-overlays]')).not.toBeNull();
  });

  it('stays out for someone without the feature or the permission', () => {
    register([{ id: 'tours', feature: 'learnco-tours', component: TourCard, permission: 'learnco_tours:view' }]);

    features = [];
    const first = render(<WebExtensionOverlays />);
    expect(screen.queryByTestId('tour')).toBeNull();
    first.unmount();

    features = [feature('learnco-tours')];
    held = new Set();
    render(<WebExtensionOverlays />);
    expect(screen.queryByTestId('tour')).toBeNull();
  });

  it('drops an overlay that throws and keeps the others', () => {
    const error = jest.spyOn(console, 'error').mockImplementation(() => {});
    register([
      { id: 'broken', feature: 'learnco-tours', component: Broken },
      { id: 'tours', feature: 'learnco-tours', component: TourCard },
    ]);
    render(<WebExtensionOverlays />);

    expect(screen.getByTestId('tour')).toBeInTheDocument();
    expect(error).toHaveBeenCalled();
    error.mockRestore();
  });

  it('is mounted once by the staff shell', () => {
    const layout = readFileSync(path.join(__dirname, '..', 'app', '(protected)', 'layout.tsx'), 'utf8');
    expect(layout.match(/<WebExtensionOverlays \/>/g)).toHaveLength(1);
  });
});
