/**
 * Record slots: a plugin adds a tab to a core record page (Minutes on a
 * meeting) or a link on a core record (Members on a committee). Pinned here:
 * the contract refuses malformed entries; tabs and links show only for people
 * with the feature and permission; a tab gets the record's id and the host;
 * a tab that throws is dropped; and the meeting pages render the slots.
 */

import React from 'react';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fireEvent, render, screen } from '@testing-library/react';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { defineWebExtension, useWhityHost, type WebExtensionRecordTabProps } from '@whity/plugin-sdk/web';
import type { PluginFeature } from '@/lib/plugin-features';

jest.mock('next/navigation', () => ({
  usePathname: () => '/calendar/meetings/11',
  useSearchParams: () => new URLSearchParams(''),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
}));
let features: PluginFeature[] = [];
jest.mock('@/lib/plugin-features-context', () => ({
  useOptionalPluginFeatures: () => ({ features, isLoading: false }),
  usePluginFeatures: () => ({ features, isLoading: false }),
}));
let held = new Set<string>();
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => held.has(p) }) }));
jest.mock('@/lib/capabilities-context', () => ({ useCapabilitiesContext: () => ({ has: (p: string) => held.has(p) }) }));
jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn() }, apiFetch: jest.fn() }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 7, email: 'amro@example.com', display_name: 'Amro Saleh', role: 'admin', tenant_id: 3 } }),
}));

import {
  ExtensionRecordLinks,
  ExtensionRecordTabContents,
  ExtensionRecordTabTriggers,
  registerWebExtension,
  resetWebExtensionsForTests,
  webExtensionRecordLinkHref,
} from '@/lib/plugin-web-extensions';

const feature = (id: string): PluginFeature => ({ id, title: { en: id, ar: id } }) as unknown as PluginFeature;
const Screen = () => null;

function Minutes({ recordId }: WebExtensionRecordTabProps) {
  const host = useWhityHost();
  return <p data-testid="minutes">minutes of {recordId} at {host.basePath}</p>;
}
function Broken(): React.ReactNode {
  throw new Error('tab broke');
}

const base = { plugin: 'LearnCo', screens: { 'learnco-meetings': Screen } };

function MeetingPage() {
  return (
    <Tabs defaultValue="agenda">
      <TabsList>
        <TabsTrigger value="agenda">Agenda</TabsTrigger>
        <ExtensionRecordTabTriggers record="meeting" />
      </TabsList>
      <TabsContent value="agenda">core agenda</TabsContent>
      <ExtensionRecordTabContents record="meeting" recordId={11} />
    </Tabs>
  );
}

beforeEach(() => {
  resetWebExtensionsForTests();
  features = [feature('learnco-meetings')];
  held = new Set(['learnco_meetings:view']);
});

describe('defineWebExtension record slots', () => {
  it('refuses an unknown record, a label without both languages, a duplicate id, or a link with no path', () => {
    const tab = { id: 'minutes', feature: 'learnco-meetings', record: 'meeting' as const, label: { en: 'Minutes', ar: 'المحضر' }, component: Minutes };
    expect(() => defineWebExtension({ ...base, recordTabs: [{ ...tab, record: 'invoice' as never }] })).toThrow(/record must be one of/);
    expect(() => defineWebExtension({ ...base, recordTabs: [{ ...tab, label: { en: 'Minutes', ar: '' } }] })).toThrow(/both English and Arabic/);
    expect(() => defineWebExtension({ ...base, recordTabs: [tab, tab] })).toThrow(/unique/);
    expect(() =>
      defineWebExtension({
        ...base,
        recordLinks: [{ id: 'members', feature: 'learnco-meetings', record: 'meeting-body', label: { en: 'Members', ar: 'الأعضاء' }, to: '' }],
      })
    ).toThrow(/to must be a path/);
  });
});

describe('record tabs', () => {
  const register = (tabs: Parameters<typeof defineWebExtension>[0]['recordTabs']) =>
    registerWebExtension(defineWebExtension({ ...base, recordTabs: tabs }));

  it('adds the tab after core’s, and its panel gets the record id and the host', () => {
    register([{ id: 'minutes', feature: 'learnco-meetings', record: 'meeting', label: { en: 'Minutes', ar: 'المحضر' }, component: Minutes, permission: 'learnco_meetings:view' }]);
    render(<MeetingPage />);

    const tabs = screen.getAllByRole('tab').map((tab) => tab.textContent);
    expect(tabs).toEqual(['Agenda', 'Minutes']);
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'Minutes' }));
    expect(screen.getByTestId('minutes')).toHaveTextContent('minutes of 11 at /admin/x/learnco-meetings');
  });

  it('shows nothing to someone without the feature or the permission', () => {
    register([{ id: 'minutes', feature: 'learnco-meetings', record: 'meeting', label: { en: 'Minutes', ar: 'المحضر' }, component: Minutes, permission: 'learnco_meetings:view' }]);
    held = new Set();
    render(<MeetingPage />);
    expect(screen.getAllByRole('tab')).toHaveLength(1);
  });

  it('drops a tab that throws and keeps the page', () => {
    const error = jest.spyOn(console, 'error').mockImplementation(() => {});
    register([{ id: 'broken', feature: 'learnco-meetings', record: 'meeting', label: { en: 'Broken', ar: 'معطل' }, component: Broken }]);
    render(<MeetingPage />);
    fireEvent.mouseDown(screen.getByRole('tab', { name: 'Broken' }));
    expect(screen.getAllByRole('tab')).toHaveLength(2);
    error.mockRestore();
  });
});

describe('record links', () => {
  it('fills {id} and goes relative to the feature or to an app address', () => {
    const link = { id: 'members', feature: 'learnco-meetings', record: 'meeting-body' as const, label: { en: 'Members', ar: 'الأعضاء' } };
    expect(webExtensionRecordLinkHref({ ...link, to: 'committees/{id}' }, 12)).toBe('/admin/x/learnco-meetings/committees/12');
    expect(webExtensionRecordLinkHref({ ...link, to: '/inbox?body={id}' }, 12)).toBe('/inbox?body=12');
  });

  it('renders a button only for people who may see it', () => {
    registerWebExtension(
      defineWebExtension({
        ...base,
        recordLinks: [{ id: 'members', feature: 'learnco-meetings', record: 'meeting-body', label: { en: 'Members', ar: 'الأعضاء' }, to: 'committees/{id}', icon: 'users' }],
      })
    );
    const { unmount } = render(<ExtensionRecordLinks record="meeting-body" recordId={12} />);
    expect(screen.getByRole('link', { name: 'Members' })).toHaveAttribute('href', '/admin/x/learnco-meetings/committees/12');
    unmount();

    features = [];
    render(<ExtensionRecordLinks record="meeting-body" recordId={12} />);
    expect(screen.queryByRole('link', { name: 'Members' })).toBeNull();
  });
});

describe('the meeting pages', () => {
  it('render the slots', () => {
    const read = (file: string) => readFileSync(path.join(__dirname, '..', 'components', 'meetings', file), 'utf8');
    const meeting = read('meeting-screen.tsx');
    expect(meeting).toContain('<ExtensionRecordTabTriggers record="meeting" />');
    expect(meeting).toContain('<ExtensionRecordTabContents record="meeting"');
    expect(meeting).toContain('<ExtensionRecordLinks record="meeting"');
    expect(read('bodies-screen.tsx')).toContain('<ExtensionRecordLinks record="meeting-body" recordId={body.id} />');
  });
});
