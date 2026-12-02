'use client';

/**
 * /sales/settings/catalog (WHIT-1476, design section 44 §4, PQ.3): the
 * proposal catalogs, one for each line of business, with their currency and
 * how many options each has. New catalog is the one filled button.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesSettingsNav } from '@/components/proposals/bits';
import { CatalogDialog } from '@/components/proposals/catalog-dialogs';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PROPOSALS_CATALOG, PROPOSALS_READ, proposalsApi } from '@/lib/proposals/api';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

export default function ProposalCatalogsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const name = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const catalogs = useFetch(() => proposalsApi.catalogs(true), []);
  const [adding, setAdding] = useState(false);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.area', 'the proposal catalog')} permission={PROPOSALS_READ} />;
  }
  const list = catalogs.data ?? [];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('proposals.catalogs.description', 'What you offer in proposals, with what each option includes and how long it takes.')}
        action={
          has(PROPOSALS_CATALOG) ? (
            <Button onClick={() => setAdding(true)} data-testid="catalog-new">
              <Icon name="plus" />
              {t('proposals.catalog.new', 'New catalog')}
            </Button>
          ) : undefined
        }
      />
      <SalesTabs current="settings" />
      <SalesSettingsNav current="catalog" />

      {catalogs.error ? (
        <LoadProblem forbidden={catalogs.forbidden} message={t('proposals.catalogs.error', 'The catalogs could not be loaded.')} onRetry={catalogs.refetch} area={t('proposals.area', 'the proposal catalog')} />
      ) : list.length === 0 ? (
        <div className="rounded-lg border border-border p-8 text-center" data-testid="catalogs-empty">
          <p className="font-medium">{catalogs.loading ? t('proposals.loading', 'Loading…') : t('proposals.catalogs.empty', 'No catalog yet')}</p>
          {!catalogs.loading && (
            <p className="mt-1 text-sm text-muted-foreground">{t('proposals.catalogs.emptyHint', 'Add one for a line of business, then add its options by hand or from a spreadsheet.')}</p>
          )}
        </div>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {list.map((catalog) => (
            <li key={catalog.id}>
              <Link href={`/sales/settings/catalog/${catalog.id}`} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-muted/40" data-testid={`catalog-${catalog.id}`}>
                <span className="flex flex-wrap items-center gap-2 font-medium">
                  <UserText>{name(catalog.names as Record<string, string>, catalog.name)}</UserText>
                  {catalog.archived_at !== null && <Badge variant="outline">{t('proposals.archived', 'Archived')}</Badge>}
                </span>
                <span className="flex items-center gap-4 text-sm text-muted-foreground">
                  <bdi dir="ltr" className="font-mono">
                    {catalog.currency}
                  </bdi>
                  {t('proposals.catalogs.count', 'Options: {count}', { count: catalog.option_count ?? 0 })}
                  <Icon name="chevron-right" className="rtl:rotate-180" />
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}

      {adding && (
        <CatalogDialog
          onClose={() => setAdding(false)}
          onSaved={(catalog) => {
            // Closed first, so a slow page can't be answered with a second click.
            setAdding(false);
            router.push(`/sales/settings/catalog/${catalog.id}`);
          }}
        />
      )}
    </div>
  );
}
