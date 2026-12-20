/**
 * #2887: a plugin names its own nav groups and places them.
 *
 * The server puts `groupLabel` (already in the reader's language) and
 * `groupAfter` on each item of a group a plugin declared
 * (PluginNavigationBridge). The shell uses the label instead of prettifying the
 * id, and places the group after the one it names instead of under Settings.
 */

import { renderHook, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { tenant_id: 1 }, memberships: [] }) }));

type Item = {
  id: string;
  label: string;
  href: string;
  group?: string;
  icon?: string;
  order?: number;
  groupLabel?: string;
  groupAfter?: string;
};
let mockItems: Item[] = [];
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: mockItems }) }));
jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn().mockResolvedValue({ data: { data: [] } }) } }));

import { groupOrderWithPluginGroups, useShellNav } from '@/components/shell/use-shell-nav';

const BASE = ['overview', 'work', 'people', 'settings', 'plugins'];

describe('groupOrderWithPluginGroups', () => {
  it('places a plugin group after the group it names', () => {
    expect(groupOrderWithPluginGroups(BASE, [{ group: 'assessment', groupAfter: 'overview' }])).toEqual([
      'overview',
      'assessment',
      'work',
      'people',
      'settings',
      'plugins',
    ]);
  });

  it('keeps declaration order for two groups after the same one, and chains a group after another plugin group', () => {
    const order = groupOrderWithPluginGroups(BASE, [
      { group: 'assessment', groupAfter: 'overview' },
      { group: 'curriculum', groupAfter: 'overview' },
      { group: 'office', groupAfter: 'curriculum' },
    ]);
    expect(order.slice(0, 4)).toEqual(['overview', 'assessment', 'curriculum', 'office']);
  });

  it('leaves a group naming nothing that exists, a cycle, or a core group where they were', () => {
    expect(groupOrderWithPluginGroups(BASE, [{ group: 'lost', groupAfter: 'nowhere' }])).toEqual(BASE);
    expect(
      groupOrderWithPluginGroups(BASE, [
        { group: 'a', groupAfter: 'b' },
        { group: 'b', groupAfter: 'a' },
      ])
    ).toEqual(BASE);
    expect(groupOrderWithPluginGroups(BASE, [{ group: 'people', groupAfter: 'overview' }])).toEqual(BASE);
  });
});

describe('the sidebar', () => {
  it('shows a plugin group under its declared heading, right after Home', async () => {
    mockItems = [
      { id: 'dashboard', label: 'Dashboard', href: '/dashboard', group: 'overview' },
      { id: 'tasks', label: 'Tasks', href: '/tasks', group: 'work', order: 1 },
      {
        id: 'plugin-learnco-questions',
        label: 'الأسئلة',
        href: '/admin/x/learnco-questions',
        group: 'assessment',
        order: 10,
        groupLabel: 'التقييم',
        groupAfter: 'overview',
      },
      // A group nobody named keeps the old fallback heading and place.
      { id: 'plugin-acme', label: 'Acme', href: '/admin/x/acme', group: 'acme-tools', order: 5 },
    ];

    const { result } = renderHook(() => useShellNav());
    await waitFor(() => expect(result.current.groups.length).toBeGreaterThan(0));

    const ids = result.current.groups.map((group) => group.id);
    expect(ids.indexOf('assessment')).toBe(ids.indexOf('overview') + 1);
    expect(ids.indexOf('acme-tools')).toBeGreaterThan(ids.indexOf('work'));
    expect(result.current.groups.find((group) => group.id === 'assessment')?.label).toBe('التقييم');
    expect(result.current.groups.find((group) => group.id === 'acme-tools')?.label).toBe('Acme Tools');
  });
});
