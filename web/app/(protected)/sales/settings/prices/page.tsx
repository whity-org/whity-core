'use client';

/**
 * /sales/settings/prices (WHIT-1476, design section 44 §9, PQ.15-PQ.17): the
 * provider price book. Every price with what it is for, where it was read and
 * when it was checked; one checked more than 90 days ago, or with no price
 * yet, says so and can be listed alone. New price is the one filled button.
 */

import { useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesSettingsNav, useUnitLabel } from '@/components/proposals/bits';
import { PriceSheet } from '@/components/proposals/price-sheet';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { SearchField } from '@whity/ui/search-field';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PROPOSALS_CATALOG, PROPOSALS_READ, proposalsApi, type ProposalPriceEntry } from '@/lib/proposals/api';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

export default function PriceBookPage() {
  const t = useTranslation('admin');
  const name = useLocalName();
  const unitLabel = useUnitLabel();
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const [q, setQ] = useState('');
  const [stale, setStale] = useState(false);
  const [archived, setArchived] = useState(false);
  const [open, setOpen] = useState<ProposalPriceEntry | 'new' | null>(null);
  const prices = useFetch(() => proposalsApi.prices({ q, stale, archived }), [q, stale, archived]);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.price.area', 'the price book')} permission={PROPOSALS_READ} />;
  }

  const columns: DataTableColumn<ProposalPriceEntry>[] = [
    {
      id: 'item',
      header: t('proposals.price.item', 'What you buy'),
      cell: (row) => (
        <span className="block">
          <UserText className="block font-medium">{name(row.items as Record<string, string>, row.item)}</UserText>
          <UserText className="block text-sm text-muted-foreground">{row.provider}</UserText>
          {row.archived_at !== null && <Badge variant="outline">{t('proposals.archived', 'Archived')}</Badge>}
        </span>
      ),
    },
    {
      id: 'price', phone: 'second-end',
      header: t('proposals.price.amount', 'Price'),
      cell: (row) =>
        row.price_minor == null ? (
          <Badge variant="warning">{t('proposals.price.missing', 'No price yet')}</Badge>
        ) : (
          <span className="block">
            <Money minor={row.price_minor} currency={row.currency} /> <span className="text-sm text-muted-foreground">{unitLabel(row.unit)}</span>
            {row.renewal_price_minor != null && (
              <span className="block text-sm text-muted-foreground">
                {t('proposals.price.then', 'Then')} <Money minor={row.renewal_price_minor} currency={row.currency} />
              </span>
            )}
          </span>
        ),
    },
    {
      id: 'checked',
      header: t('proposals.price.checkedOn', 'Checked on'),
      cell: (row) => (
        <span className="block">
          {row.checked_on ? dates.date(row.checked_on) : t('proposals.price.never', 'Never')}
          {row.stale && (
            <Badge variant="warning" className="ms-2">
              {t('proposals.price.stale', 'Check it again')}
            </Badge>
          )}
        </span>
      ),
    },
    {
      id: 'source', phoneHide: (row) => !row.source_url,
      header: t('proposals.price.sourceShort', 'Read on'),
      cell: (row) =>
        row.source_url ? (
          <a href={row.source_url} target="_blank" rel="noreferrer noopener" className="text-link underline" dir="ltr" onClick={(e) => e.stopPropagation()}>
            {hostOf(row.source_url)}
          </a>
        ) : (
          <span className="text-muted-foreground">–</span>
        ),
    },
    {
      id: 'used', phoneHide: (row) => row.used_by === 0,
      header: t('proposals.price.used', 'Options using it'),
      cell: (row) => <bdi dir="ltr">{row.used_by}</bdi>,
    },
  ];
  const needs = (prices.data?.stale ?? 0) + (prices.data?.data ?? []).filter((p) => p.missing_price && !p.stale).length;

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('proposals.price.description', 'What customers pay outside providers, each with the page it was read on and the day it was checked.')}
        action={
          has(PROPOSALS_CATALOG) ? (
            <Button onClick={() => setOpen('new')} data-testid="price-new">
              <Icon name="plus" />
              {t('proposals.price.new', 'New price')}
            </Button>
          ) : undefined
        }
      />
      <SalesTabs current="settings" />
      <SalesSettingsNav current="prices" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-72">
          <SearchField
            value={q}
            onValueChange={(words) => setQ(words)}
            label={t('proposals.price.searchHint', 'Provider or what you buy')}
            placeholder={t('proposals.price.searchHint', 'Provider or what you buy')}
            clearLabel={t('tenants.searchClear', 'Clear search')}
          />
        </div>
        <Button variant="outline" aria-pressed={stale} className={stale ? 'border-primary text-primary' : undefined} onClick={() => setStale((s) => !s)} data-testid="price-stale-filter">
          <Icon name={stale ? 'check' : 'clock'} />
          {needs > 0 ? t('proposals.price.needsCheckCount', 'Needs checking ({count})', { count: needs }) : t('proposals.price.needsCheck', 'Needs checking')}
        </Button>
        <Button variant="outline" aria-pressed={archived} className={archived ? 'border-primary text-primary' : undefined} onClick={() => setArchived((a) => !a)}>
          {archived && <Icon name="check" />}
          {t('proposals.showArchived', 'Show archived')}
        </Button>
      </div>

      {prices.error ? (
        <LoadProblem forbidden={prices.forbidden} message={t('proposals.price.error', 'The price book could not be loaded.')} onRetry={prices.refetch} area={t('proposals.price.area', 'the price book')} />
      ) : (
        <DataTable
          columns={columns}
          data={prices.data?.data ?? []}
          isLoading={prices.loading && prices.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => setOpen(row)}
          emptyState={{
            title: q !== '' || stale ? t('proposals.price.emptyFiltered', 'No prices like that') : t('proposals.price.empty', 'No prices yet'),
            description: t('proposals.price.emptyHint', 'Add what customers will pay providers, such as a server, text messages or maps.'),
          }}
        />
      )}

      {open !== null && (
        <PriceSheet
          entry={open === 'new' ? undefined : open}
          canWrite={has(PROPOSALS_CATALOG)}
          onClose={() => setOpen(null)}
          onSaved={() => {
            setOpen(null);
            void prices.refetchSilent();
          }}
        />
      )}
    </div>
  );
}

function hostOf(url: string): string {
  try {
    return new URL(url).hostname.replace(/^www\./, '');
  } catch {
    return url;
  }
}
