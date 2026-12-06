'use client';

/**
 * Money's tabs (`TplMoney`, MO.1; design section 32 §11): each tab is its own
 * page, so a link or a reload lands on the same one, and a person sees only
 * the tabs their permissions open (any one of a tab's permissions opens it).
 * Later phases add their tabs here.
 */

import { useRouter } from 'next/navigation';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { ACCOUNTING_READ, BILLS_READ, EXPENSES_SUBMIT, INVOICES_READ, PAYMENTS_READ } from '@/lib/accounting/api';

export type MoneyTab = 'overview' | 'invoices' | 'takings' | 'payments' | 'bills' | 'expenses' | 'accounts' | 'journal' | 'reports';

interface TabDef {
  id: MoneyTab;
  href: string;
  permissions: string[];
}

const TABS: TabDef[] = [
  { id: 'overview', href: '/money', permissions: [ACCOUNTING_READ] },
  { id: 'invoices', href: '/money/invoices', permissions: [INVOICES_READ] },
  { id: 'payments', href: '/money/payments', permissions: [PAYMENTS_READ] },
  { id: 'takings', href: '/money/takings', permissions: [PAYMENTS_READ] },
  { id: 'bills', href: '/money/bills', permissions: [BILLS_READ] },
  { id: 'expenses', href: '/money/expenses', permissions: [EXPENSES_SUBMIT, BILLS_READ, PAYMENTS_READ] },
  { id: 'accounts', href: '/money/accounts', permissions: [ACCOUNTING_READ] },
  { id: 'journal', href: '/money/journal', permissions: [ACCOUNTING_READ] },
  { id: 'reports', href: '/money/reports', permissions: [ACCOUNTING_READ] },
];

/** The first Money page this person may open, for /money itself. */
export function useFirstMoneyTab(): { href: string | null; loading: boolean } {
  const { has, loading } = useCapabilities();
  const first = TABS.find((tab) => tab.permissions.some((p) => has(p)));
  return { href: first?.href ?? null, loading };
}

export function MoneyTabs({ current }: { current: MoneyTab }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has } = useCapabilities();
  const label: Record<MoneyTab, string> = {
    overview: t('money.tab.overview', 'Overview'),
    invoices: t('money.tab.invoices', 'Invoices'),
    takings: t('money.tab.takings', 'Takings'),
    payments: t('money.tab.payments', 'Payments'),
    bills: t('money.tab.bills', 'Bills'),
    expenses: t('money.tab.expenses', 'Expenses'),
    accounts: t('money.tab.accounts', 'Accounts'),
    journal: t('money.tab.journal', 'Journal'),
    reports: t('money.tab.reports', 'Reports'),
  };
  const visible = TABS.filter((tab) => tab.permissions.some((p) => has(p)) || tab.id === current);

  return (
    <Tabs
      value={current}
      onValueChange={(value) => {
        const tab = TABS.find((x) => x.id === value);
        if (tab) router.push(tab.href);
      }}
    >
      <TabsList data-testid="money-tabs" className="max-w-full overflow-x-auto">
        {visible.map((tab) => (
          <TabsTrigger key={tab.id} value={tab.id}>
            {label[tab.id]}
          </TabsTrigger>
        ))}
      </TabsList>
    </Tabs>
  );
}
