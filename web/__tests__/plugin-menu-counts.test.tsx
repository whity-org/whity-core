/**
 * A plugin's menu entry shows how much waits behind it (`count`, SDK 1.296):
 * one read per route, red when something is urgent, nothing when the route fails.
 */
import { renderHook, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, tenant_id: 1 }, memberships: [] }) }));
const item = (id: string, countPath?: string) => ({ id, label: id, href: `/admin/x/${id}`, group: 'work', icon: 'box', order: 1, countPath });
const mockItems = [
  item('plugin-orders', '/api/v1/orders/waiting'),
  item('plugin-late', '/api/v1/orders/waiting'),
  item('plugin-labels', '/api/v1/labels/waiting'),
  item('plugin-broken', '/api/v1/broken/waiting'),
  item('plugin-plain'),
];
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: mockItems }) }));
const mockFetch = jest.fn(async (path: string) => ({
  ok: !path.includes('broken'),
  json: async () => (path.includes('orders') ? { data: { count: 3, urgent: true } } : { count: 2 }),
}));
jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn().mockResolvedValue({ data: { data: [] } }) },
  apiFetch: (path: string) => mockFetch(path),
}));

import { useShellNav } from '@/components/shell/use-shell-nav';

it('shows each route’s number once read, and reads a shared route once', async () => {
  const { result } = renderHook(() => useShellNav());
  const of = (id: string) => result.current.groups.flatMap((group) => group.items).find((entry) => entry.id === id);

  await waitFor(() => expect(of('plugin-orders')?.count).toBe(3));
  expect(of('plugin-orders')).toMatchObject({ countUrgent: true, countLabel: '3 waiting, some urgent' });
  expect(of('plugin-late')?.count).toBe(3);
  expect(of('plugin-labels')).toMatchObject({ count: 2, countUrgent: false, countLabel: '2 waiting' });
  expect(of('plugin-broken')?.count).toBeUndefined();
  expect(of('plugin-plain')?.count).toBeUndefined();
  expect(mockFetch.mock.calls.filter(([path]) => path === '/api/v1/orders/waiting')).toHaveLength(1);
});
