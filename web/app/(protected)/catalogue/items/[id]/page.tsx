'use client';

/**
 * /catalogue/items/[id] (WHIT-1520, design section 45 §6.1): one thing on the
 * menu, as a record page (section 21). Details are edited in place with the
 * save bar; photos, its state and its hours save on their own.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { ListingStatus, useStateLabel, useText } from '@/components/catalogue/bits';
import { HoursEditor } from '@/components/catalogue/hours-editor';
import { ListingDetails } from '@/components/catalogue/listing-details';
import { ListingHistory } from '@/components/catalogue/listing-history';
import { ListingPhotos } from '@/components/catalogue/listing-photos';
import { StepButtons } from '@/components/catalogue/step-buttons';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { CATALOGUE_READ, CATALOGUE_WRITE, catalogueApi } from '@/lib/catalogue/api';
import { useMenuBasics } from '@/lib/catalogue/use-menu-basics';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { Skeleton } from '@whity/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCatalogueErrorText } from '@/components/catalogue/use-catalogue-refusal';

export default function ListingPage({ params }: { params: Promise<{ id: string }> }) {
  const id = Number(use(params).id);
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const router = useRouter();
  const { addToast } = useToast();
  const { has, loading } = useCapabilities();
  const basics = useMenuBasics();
  const listing = useFetch(() => catalogueApi.listing(id), [id]);
  const label = useStateLabel(basics.data?.settings ?? null);
  const [removing, setRemoving] = useState(false);

  if (!loading && !has(CATALOGUE_READ)) return <NoAccess area={t('catalogue.area', 'the menu')} permission={CATALOGUE_READ} />;
  if (listing.error || basics.error) {
    return (
      <LoadProblem
        forbidden={listing.forbidden || basics.forbidden}
        message={t('catalogue.error.oneItem', 'This item could not be loaded.')}
        onRetry={() => void Promise.all([listing.refetch(), basics.refetch()])}
        area={t('catalogue.area', 'the menu')}
      />
    );
  }
  const row = listing.data;
  if (row === null || basics.data === null) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-10 w-1/2" />
        <Skeleton className="h-96 w-full" />
      </div>
    );
  }

  const canWrite = has(CATALOGUE_WRITE);
  const name = text(row.name);

  return (
    <div>
      <AdminHeader
        breadcrumb={<Breadcrumb linkComponent={Link} items={[{ label: t('catalogue.title', 'Menu'), href: '/catalogue' }, { label: name }]} />}
        title={name}
        action={
          <>
            <ListingStatus status={row.status} label={label(row.status)} />
            <StepButtons listing={row} onChanged={listing.refetchSilent} />
            {canWrite && (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="outline" size="icon" aria-label={t('catalogue.more', 'More')} data-testid="listing-more">
                    <Icon name="more" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem variant="destructive" onSelect={() => setRemoving(true)}>
                    {t('catalogue.takeOff', 'Take off the menu')}
                  </DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </>
        }
      />
      {!row.sellable && (
        <Alert className="mb-6" data-testid="listing-not-sellable">
          <AlertDescription>{t('catalogue.notSellable', 'Customers don’t see this now: its inventory item is archived, or the plugin that prices it is off.')}</AlertDescription>
        </Alert>
      )}
      <Tabs defaultValue="details">
        <TabsList className="mb-4">
          <TabsTrigger value="details">{t('catalogue.tab.details', 'Details')}</TabsTrigger>
          <TabsTrigger value="hours">{t('catalogue.tab.times', 'When it is sold')}</TabsTrigger>
          <TabsTrigger value="history">{t('catalogue.tab.history', 'History')}</TabsTrigger>
        </TabsList>
        {/* Kept while another tab shows, so what was typed is still there. */}
        <TabsContent value="details" forceMount className="data-[state=inactive]:hidden">
          <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <ListingDetails key={row.id} listing={row} basics={basics.data} canWrite={canWrite} onSaved={listing.refetchSilent} />
            <ListingPhotos listing={row} canWrite={canWrite} onChanged={listing.refetchSilent} />
          </div>
        </TabsContent>
        <TabsContent value="hours" forceMount className="data-[state=inactive]:hidden">
          <HoursEditor type="listing" id={row.id} weekStart={basics.data.settings.week_start} canWrite={canWrite} />
        </TabsContent>
        <TabsContent value="history">
          <ListingHistory id={row.id} label={label} />
        </TabsContent>
      </Tabs>
      <ConfirmAction
        open={removing}
        onOpenChange={setRemoving}
        title={t('catalogue.takeOffTitle', 'Take {name} off the menu?', { name })}
        description={t('catalogue.takeOffHint', 'Its photos, words and price here are gone. The item stays in your inventory.')}
        confirmLabel={t('catalogue.takeOff', 'Take off the menu')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          try {
            await catalogueApi.deleteListing(row.id);
            addToast(t('catalogue.tookOff', '{name} is off the menu', { name }), 'success');
            router.push('/catalogue');
          } catch (e) {
            addToast(catalogueErrorText(e), 'error');
          }
        }}
      />
    </div>
  );
}
