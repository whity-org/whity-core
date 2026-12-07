/**
 * WHIT-1534: a customer has no staff home. Someone who is only a customer in
 * the workspace they are signed in to, landing on the home page, goes on to
 * that workspace's customer area (`/@handle`). Staff are never moved, and no
 * other page moves anyone.
 */

import React from 'react';
import { render } from '@testing-library/react';

const replace = jest.fn();
let pathname = '/dashboard';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace }),
  usePathname: () => pathname,
}));

jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));

let kind: 'member' | 'customer' = 'customer';
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({
    user: { tenant_id: 4 },
    memberships: [
      { tenant_id: 1, tenant_name: 'Example Bakery', tenant_slug: 'example-bakery', role: 'admin', kind: 'member' },
      { tenant_id: 4, tenant_name: 'Nour Clinic', tenant_slug: 'nour-clinic', role: 'Customer', kind },
    ],
  }),
}));

import { CustomerAreaReturn } from '@/components/customer-area/customer-area-return';

describe('where a customer lands (WHIT-1534)', () => {
  beforeEach(() => {
    replace.mockClear();
    window.sessionStorage.clear();
    pathname = '/dashboard';
    kind = 'customer';
  });

  it('sends a customer from the home page to their customer area', () => {
    render(<CustomerAreaReturn />);
    expect(replace).toHaveBeenCalledWith('/@nour-clinic');
  });

  it('leaves staff on the home page', () => {
    kind = 'member';
    render(<CustomerAreaReturn />);
    expect(replace).not.toHaveBeenCalled();
  });

  it('moves nobody off another page', () => {
    pathname = '/chat';
    render(<CustomerAreaReturn />);
    expect(replace).not.toHaveBeenCalled();
  });

  it('still prefers the area page the person asked for', () => {
    window.sessionStorage.setItem('whity.customer_area.return', '/@nour-clinic/bills');
    render(<CustomerAreaReturn />);
    expect(replace).toHaveBeenCalledTimes(1);
    expect(replace).toHaveBeenCalledWith('/@nour-clinic/bills');
  });
});
