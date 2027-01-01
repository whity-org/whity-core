'use client';

/**
 * The app pages a customer shares with staff, in the customer area's frame
 * (WHIT-1619): filling in a form, what they have sent, a problem they reported
 * (WHIT-2180), and their own settings.
 * They live at staff addresses, and the staff menu around them offered a
 * customer Approvals, Inbox and other pages with nothing in them.
 *
 * Staff, every other page, and a workspace whose customer area is off get
 * `staff`, the usual frame.
 */

import type { ReactNode } from 'react';
import { usePathname } from 'next/navigation';
import { NameQuestion } from '@/components/auth/name-question';
import { TwoStepReminderBanner } from '@/components/auth/two-step-reminder-banner';
import { DataTableLabels } from '@/components/shell/data-table-labels';
import { useAuth } from '@/lib/auth-context';
import { WorkspaceBrandProvider } from '@/lib/branding-context';
import { CustomerAreaProvider, isCustomer, useCustomerArea } from '@/lib/customer-area';
import { formIdFromPath, MY_SUBMISSIONS_PATH } from '@/lib/form-return';
import { useTranslation } from '@whity/features/i18n';
import { CustomerShell } from './customer-shell';

/** Whether a customer reaches this page from their own area. */
export function isCustomerPage(pathname: string): boolean {
  return pathname === MY_SUBMISSIONS_PATH || formIdFromPath(pathname) !== null || pathname === '/settings' || pathname.startsWith('/settings/') || pathname.startsWith('/problem-reports/');
}

export function CustomerPages({ staff, children }: { staff: ReactNode; children: ReactNode }) {
  const pathname = usePathname() ?? '';
  const { user, memberships } = useAuth();
  const here = memberships.find((m) => m.tenant_id === user?.tenant_id);
  const handle = here?.kind === 'customer' && typeof here.tenant_slug === 'string' && here.tenant_slug !== '' ? here.tenant_slug : null;

  if (handle === null || !isCustomerPage(pathname)) return <>{staff}</>;

  return (
    <CustomerAreaProvider handle={handle.toLowerCase()}>
      <Frame staff={staff}>{children}</Frame>
    </CustomerAreaProvider>
  );
}

function Frame({ staff, children }: { staff: ReactNode; children: ReactNode }) {
  const t = useTranslation('common');
  const { phase } = useCustomerArea();

  if (phase.kind === 'loading') {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <p className="text-lg">{t('authGate.loading', 'Loading...')}</p>
      </div>
    );
  }
  if (phase.kind !== 'ready' || !isCustomer(phase)) return <>{staff}</>;

  return (
    <WorkspaceBrandProvider brand={phase.area.workspace.brand}>
      <CustomerShell area={phase.area}>
        <TwoStepReminderBanner />
        <NameQuestion on={MY_SUBMISSIONS_PATH} />
        <DataTableLabels>{children}</DataTableLabels>
      </CustomerShell>
    </WorkspaceBrandProvider>
  );
}
