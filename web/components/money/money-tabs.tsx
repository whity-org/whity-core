'use client';

/**
 * Money's tabs (`TplMoney`, MO.1; design section 32 §11): each tab is its own
 * page, so a link or a reload lands on the same one, and a person sees only
 * the tabs their permissions open. Later phases add their tabs here.
 */

import { useRouter } from 'next/navigation';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { INVOICES_READ, PAYMENTS_READ } from '@/lib/accounting/api';

export type MoneyTab = 'invoices' | 'payments';

interface TabDef {
  id: MoneyTab;
  href: string;
  permission: string;
}

const TABS: TabDef[] = [
  { id: 'invoices', href: '/money/invoices', permission: INVOICES_READ },
  { id: 'payments', href: '/money/payments', permission: PAYMENTS_READ },
];

/** The first Money page this person may open, for /money itself. */
export function useFirstMoneyTab(): { href: string | null; loading: boolean } {
  const { has, loading } = useCapabilities();
  const first = TABS.find((tab) => has(tab.permission));
  return { href: first?.href ?? null, loading };
}

export function MoneyTabs({ current }: { current: MoneyTab }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has } = useCapabilities();
  const label: Record<MoneyTab, string> = {
    invoices: t('money.tab.invoices', 'Invoices'),
    payments: t('money.tab.payments', 'Payments'),
  };
  const visible = TABS.filter((tab) => has(tab.permission) || tab.id === current);

  return (
    <Tabs
      value={current}
      onValueChange={(value) => {
        const tab = TABS.find((x) => x.id === value);
        if (tab) router.push(tab.href);
      }}
    >
      <TabsList data-testid="money-tabs">
        {visible.map((tab) => (
          <TabsTrigger key={tab.id} value={tab.id}>
            {label[tab.id]}
          </TabsTrigger>
        ))}
      </TabsList>
    </Tabs>
  );
}
