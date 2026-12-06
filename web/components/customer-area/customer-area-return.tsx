'use client';

import { useEffect } from 'react';
import { usePathname, useRouter } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { areaHref } from '@/lib/customer-area';
import { isCustomerAreaPath, takeCustomerAreaReturn } from '@/lib/customer-area-return';

/**
 * After a provider sign-in lands on the app's home, go on to the customer
 * area page the person asked for (WHIT-1416, CA.5). Renders nothing.
 *
 * WHIT-1534: a customer, and nobody else, has no staff home. Someone who is
 * only a customer in the workspace they are signed in to, and who lands on the
 * home page (a sign-in, `/`, a bookmark), goes on to that workspace's customer
 * area, `/@handle`, instead of the staff dashboard. Staff in the same
 * workspace are never moved.
 */
export function CustomerAreaReturn() {
  const router = useRouter();
  const pathname = usePathname();
  const homePath = useHomePath();
  const { user, memberships } = useAuth();
  const here = memberships.find((m) => m.tenant_id === user?.tenant_id);
  const customerHandle = here?.kind === 'customer' && typeof here.tenant_slug === 'string' ? here.tenant_slug : null;
  const onHome = pathname === homePath || pathname === '/dashboard';

  useEffect(() => {
    const path = takeCustomerAreaReturn();
    if (path !== null) {
      router.replace(path);
      return;
    }
    if (onHome && customerHandle !== null) {
      const area = areaHref(customerHandle, '');
      if (isCustomerAreaPath(area)) router.replace(area);
    }
  }, [router, onHome, customerHandle]);
  return null;
}
