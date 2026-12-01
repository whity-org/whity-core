'use client';

/**
 * Sales' tabs (design section 42 §7.1, CR.18): Operations › Sales holds the
 * deals, the quotes and, for people who manage deals, the pipeline settings.
 * Each tab is its own page, so a link or a reload lands on the same one, and
 * a person sees only the tabs their permissions open. The board (Pipeline,
 * P2) comes first, then deals and leads (P4); reports (P5) add their tab here.
 */

import { useRouter } from 'next/navigation';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { DEALS_MANAGE, DEALS_READ, LEADS_READ } from '@/lib/crm/api';
import { QUOTES_READ } from '@/lib/sales/api';

export type SalesTab = 'pipeline' | 'deals' | 'leads' | 'quotes' | 'reports' | 'settings';

interface TabDef {
  id: SalesTab;
  href: string;
  permission: string;
}

const TABS: TabDef[] = [
  { id: 'pipeline', href: '/sales/pipeline', permission: DEALS_READ },
  { id: 'deals', href: '/sales/deals', permission: DEALS_READ },
  { id: 'leads', href: '/sales/leads', permission: LEADS_READ },
  { id: 'quotes', href: '/sales/quotes', permission: QUOTES_READ },
  { id: 'reports', href: '/sales/reports', permission: DEALS_READ },
  { id: 'settings', href: '/sales/settings', permission: DEALS_MANAGE },
];

/** The first Sales page this person may open, for /sales itself. */
export function useFirstSalesTab(): { href: string | null; loading: boolean } {
  const { has, loading } = useCapabilities();
  const first = TABS.find((tab) => has(tab.permission));
  return { href: first?.href ?? null, loading };
}

export function SalesTabs({ current }: { current: SalesTab }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has } = useCapabilities();
  const label: Record<SalesTab, string> = {
    pipeline: t('sales.tab.pipeline', 'Pipeline'),
    deals: t('sales.tab.deals', 'Deals'),
    leads: t('sales.tab.leads', 'Leads'),
    quotes: t('sales.tab.quotes', 'Quotes'),
    reports: t('sales.tab.reports', 'Reports'),
    settings: t('sales.tab.settings', 'Settings'),
  };
  const visible = TABS.filter((tab) => has(tab.permission) || tab.id === current);
  if (visible.length < 2) {
    return null;
  }

  return (
    <Tabs
      value={current}
      onValueChange={(value) => {
        const tab = TABS.find((x) => x.id === value);
        if (tab) router.push(tab.href);
      }}
    >
      <TabsList data-testid="sales-tabs" className="max-w-full overflow-x-auto">
        {visible.map((tab) => (
          <TabsTrigger key={tab.id} value={tab.id}>
            {label[tab.id]}
          </TabsTrigger>
        ))}
      </TabsList>
    </Tabs>
  );
}
