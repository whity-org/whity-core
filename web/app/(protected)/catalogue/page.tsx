'use client';

/**
 * /catalogue, "Menu" (WHIT-1520, design section 45 §6): what the workspace
 * sells, its add-ons, its coupons, when it is open, and the page customers see.
 * The brand card is still to come; section 21's list page stands in for it.
 *
 * Each tab has its own main button in the header, and the tab is in the
 * address so a link can open it.
 */

import { useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { AddonsTab } from '@/components/catalogue/addons-tab';
import { CouponsTab } from '@/components/catalogue/coupons-tab';
import { HoursTab } from '@/components/catalogue/hours-tab';
import { ItemsTab } from '@/components/catalogue/items-tab';
import { PageTab } from '@/components/catalogue/page-tab';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { useCapabilities } from '@/hooks/useCapabilities';
import { CATALOGUE_READ, CATALOGUE_WRITE, PROMOTIONS_READ, PROMOTIONS_WRITE } from '@/lib/catalogue/api';
import { useMenuBasics } from '@/lib/catalogue/use-menu-basics';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Skeleton } from '@whity/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';

const TABS = ['items', 'addons', 'coupons', 'hours', 'page'] as const;
type Tab = (typeof TABS)[number];

export default function MenuPage() {
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const wanted = useSearchParams().get('tab');
  const [tab, setTab] = useState<Tab>(TABS.find((x) => x === wanted) ?? 'items');
  const [adding, setAdding] = useState(false);
  const basics = useMenuBasics();

  if (!loading && !has(CATALOGUE_READ)) return <NoAccess area={t('catalogue.area', 'the menu')} permission={CATALOGUE_READ} />;

  const canWrite = has(CATALOGUE_WRITE);
  const seesCoupons = has(PROMOTIONS_READ);
  const shown: Tab = tab === 'coupons' && !loading && !seesCoupons ? 'items' : tab;
  const add: Partial<Record<Tab, string>> = {
    ...(canWrite ? { items: t('catalogue.new', 'Add an item'), addons: t('catalogue.addons.new', 'New add-ons') } : {}),
    ...(has(PROMOTIONS_WRITE) ? { coupons: t('catalogue.coupon.newShort', 'New coupon') } : {}),
  };
  const open = (next: Tab) => {
    setTab(next);
    setAdding(false);
    window.history.replaceState(null, '', next === 'items' ? '/catalogue' : `/catalogue?tab=${next}`);
  };

  return (
    <div>
      <AdminHeader
        title={t('catalogue.title', 'Menu')}
        description={t('catalogue.description', 'What you sell, what it costs, and when you are open.')}
        action={
          add[shown] && basics.data ? (
            <Button onClick={() => setAdding(true)} data-testid="menu-add">
              <Icon name="plus" />
              {add[shown]}
            </Button>
          ) : undefined
        }
      />
      <Tabs value={shown} onValueChange={(v) => open(v as Tab)} className="mb-6">
        <TabsList>
          <TabsTrigger value="items">{t('catalogue.tab.items', 'Items')}</TabsTrigger>
          <TabsTrigger value="addons">{t('catalogue.tab.addons', 'Add-ons')}</TabsTrigger>
          {seesCoupons && <TabsTrigger value="coupons">{t('catalogue.tab.coupons', 'Coupons')}</TabsTrigger>}
          <TabsTrigger value="hours">{t('catalogue.tab.hours', 'Opening hours')}</TabsTrigger>
          <TabsTrigger value="page">{t('catalogue.tab.page', 'Menu page')}</TabsTrigger>
        </TabsList>
      </Tabs>
      {basics.error ? (
        <LoadProblem forbidden={basics.forbidden} message={t('catalogue.error.list', 'The menu could not be loaded.')} onRetry={basics.refetch} area={t('catalogue.area', 'the menu')} />
      ) : basics.data === null ? (
        <div className="space-y-3" aria-busy="true">
          {[0, 1, 2, 3].map((i) => (
            <Skeleton key={i} className="h-12 w-full" />
          ))}
        </div>
      ) : shown === 'items' ? (
        <ItemsTab basics={basics.data} canWrite={canWrite} adding={adding} onAdding={setAdding} onBasicsChanged={basics.refetchSilent} />
      ) : shown === 'addons' ? (
        <AddonsTab basics={basics.data} canWrite={canWrite} adding={adding} onAdding={setAdding} onChanged={basics.refetchSilent} />
      ) : shown === 'coupons' ? (
        <CouponsTab basics={basics.data} canWrite={has(PROMOTIONS_WRITE)} adding={adding} onAdding={setAdding} />
      ) : shown === 'hours' ? (
        <HoursTab basics={basics.data} canWrite={canWrite} />
      ) : (
        <PageTab basics={basics.data} canManage={has('settings:write')} onChanged={basics.refetchSilent} />
      )}
    </div>
  );
}
