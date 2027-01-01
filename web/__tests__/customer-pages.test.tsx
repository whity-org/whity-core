import React from 'react';
import { render, screen } from '@testing-library/react';

let pathname = '/forms/5';
jest.mock('next/navigation', () => ({ usePathname: () => pathname }));

let kind: 'member' | 'customer' = 'customer';
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { tenant_id: 4 }, memberships: [{ tenant_id: 4, tenant_slug: 'nour-clinic', kind }] }),
}));
jest.mock('@/lib/branding-context', () => ({ WorkspaceBrandProvider: ({ children }: { children: React.ReactNode }) => <>{children}</> }));

let phase: unknown;
jest.mock('@/lib/customer-area', () => ({
  CustomerAreaProvider: ({ children }: { children: React.ReactNode }) => <>{children}</>,
  useCustomerArea: () => ({ phase }),
  isCustomer: (p: { area?: { enabled?: boolean } }) => p.area?.enabled === true,
}));
jest.mock('@/components/customer-area/customer-shell', () => ({
  CustomerShell: ({ children }: { children: React.ReactNode }) => <div data-testid="customer">{children}</div>,
}));
jest.mock('@/components/shell/data-table-labels', () => ({ DataTableLabels: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
jest.mock('@/components/auth/two-step-reminder-banner', () => ({ TwoStepReminderBanner: () => null }));
jest.mock('@/components/auth/name-question', () => ({ NameQuestion: () => null }));

import { CustomerPages, isCustomerPage } from '@/components/customer-area/customer-pages';

const show = () => render(<CustomerPages staff={<p>staff menu</p>}>page</CustomerPages>);

describe('the frame around the pages a customer shares with staff (WHIT-1619)', () => {
  beforeEach(() => {
    pathname = '/forms/5';
    kind = 'customer';
    phase = { kind: 'ready', area: { enabled: true, workspace: { brand: {} } } };
  });

  it("shows a customer's form, submissions and settings in the customer area", () => {
    show();
    expect(screen.getByTestId('customer')).toHaveTextContent('page');
    expect(screen.queryByText('staff menu')).toBeNull();
    for (const path of ['/forms/5', '/admin/x/my-form-submissions', '/settings', '/settings/profile', '/problem-reports/1042']) expect(isCustomerPage(path)).toBe(true);
    for (const path of ['/forms', '/admin/approvals', '/admin/settings', '/admin/problem-reports/1042', '/dashboard']) expect(isCustomerPage(path)).toBe(false);
  });

  it('keeps the usual frame for staff, for other pages, and where the customer area is off', () => {
    kind = 'member';
    show().unmount();
    kind = 'customer';
    pathname = '/admin/approvals';
    const other = show();
    expect(screen.getByText('staff menu')).toBeInTheDocument();
    other.unmount();
    pathname = '/forms/5';
    phase = { kind: 'ready', area: { enabled: false } };
    show();
    expect(screen.getByText('staff menu')).toBeInTheDocument();
  });
});
