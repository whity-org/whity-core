'use client';

/**
 * Sales' tabs (design section 42 §7.1, CR.18): Operations › Sales holds the
 * deals, the proposals, the quotes, the sales orders (WHIT-1584), loyalty (WHIT-1522) and, for people who manage deals or the proposal catalog,
 * the settings.
 * Each tab is its own page, so a link or a reload lands on the same one, and
 * a person sees only the tabs their permissions open. The board (Pipeline,
 * P2) comes first, then deals and leads (P4); reports (P5) add their tab here.
 */

import { useEffect, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { DEALS_MANAGE, DEALS_READ, LEADS_READ } from '@/lib/crm/api';
import { LOYALTY_READ } from '@/lib/loyalty/api';
import { PROPOSALS_CATALOG, PROPOSALS_READ } from '@/lib/proposals/api';
import { QUOTES_READ, SALES_ORDERS_READ } from '@/lib/sales/api';

export type SalesTab = 'pipeline' | 'deals' | 'leads' | 'proposals' | 'quotes' | 'orders' | 'loyalty' | 'reports' | 'settings';

interface TabDef {
  id: SalesTab;
  href: string;
  /** Any one of these opens it. */
  permissions: string[];
}

const TABS: TabDef[] = [
  { id: 'pipeline', href: '/sales/pipeline', permissions: [DEALS_READ] },
  { id: 'deals', href: '/sales/deals', permissions: [DEALS_READ] },
  { id: 'leads', href: '/sales/leads', permissions: [LEADS_READ] },
  { id: 'proposals', href: '/sales/proposals', permissions: [PROPOSALS_READ] },
  { id: 'quotes', href: '/sales/quotes', permissions: [QUOTES_READ] },
  { id: 'orders', href: '/sales/orders', permissions: [SALES_ORDERS_READ] },
  { id: 'loyalty', href: '/sales/loyalty', permissions: [LOYALTY_READ] },
  { id: 'reports', href: '/sales/reports', permissions: [DEALS_READ] },
  { id: 'settings', href: '/sales/settings', permissions: [DEALS_MANAGE, PROPOSALS_CATALOG] },
];

/** The first Sales page this person may open, for /sales itself. */
export function useFirstSalesTab(): { href: string | null; loading: boolean } {
  const { has, loading } = useCapabilities();
  const first = TABS.find((tab) => tab.permissions.some(has));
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
    proposals: t('sales.tab.proposals', 'Proposals'),
    quotes: t('sales.tab.quotes', 'Quotes'),
    orders: t('sales.tab.orders', 'Sales orders'),
    loyalty: t('loyalty.title', 'Loyalty'),
    reports: t('sales.tab.reports', 'Reports'),
    settings: t('sales.tab.settings', 'Settings'),
  };
  const visible = TABS.filter((tab) => tab.permissions.some(has) || tab.id === current);
  // On a phone the strip scrolls; keep the open tab whole and in view.
  const list = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const strip = list.current;
    const open = strip?.querySelector<HTMLElement>('[data-state=active]');
    if (!strip || !open) return;
    const a = strip.getBoundingClientRect();
    const b = open.getBoundingClientRect();
    if (b.left < a.left || b.right > a.right) strip.scrollLeft += b.left + b.width / 2 - (a.left + a.width / 2);
  }, [current, visible.length]);

  if (visible.length < 2) {
    return null;
  }

  return (
    <Tabs
      value={current}
      onValueChange={(value) => {
        const tab = TABS.find((x) => x.id === value);
        // Settings opens on the part this person may change.
        if (tab) router.push(tab.id === 'settings' && !has(DEALS_MANAGE) ? '/sales/settings/catalog' : tab.href);
      }}
    >
      <TabsList ref={list} data-testid="sales-tabs" className="max-w-full overflow-x-auto">
        {visible.map((tab) => (
          <TabsTrigger key={tab.id} value={tab.id}>
            {label[tab.id]}
          </TabsTrigger>
        ))}
      </TabsList>
    </Tabs>
  );
}
