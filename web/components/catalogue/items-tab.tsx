'use client';

/**
 * The menu's items (design section 45 §6.1, register MK.9): search, the
 * section and the state as filters, and the one thing done many times a day,
 * marking something sold out or back on sale, as a button on its row. With one
 * section chosen the order customers see is changed here too.
 */

import { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { catalogueApi, quantityText, type Listing } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { EmptyFiltered, EmptyFirstTime } from '@whity/ui/page-states';
import { SearchField } from '@whity/ui/search-field';
import { useTranslation } from '@whity/features/i18n';
import { ListingPhoto, ListingStatus, useStateLabel, useText } from './bits';
import { NewListingDialog } from './new-listing-dialog';
import { SectionsDialog } from './sections-dialog';
import { useCatalogueErrorText } from './use-catalogue-refusal';

const ALL = 'all';

export function ItemsTab({
  basics,
  canWrite,
  adding,
  onAdding,
  onBasicsChanged,
}: {
  basics: MenuBasics;
  canWrite: boolean;
  adding: boolean;
  onAdding: (open: boolean) => void;
  onBasicsChanged: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const router = useRouter();
  const { addToast } = useToast();
  const label = useStateLabel(basics.settings);
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [section, setSection] = useState(ALL);
  const [status, setStatus] = useState(ALL);
  const [page, setPage] = useState(1);
  const [busy, setBusy] = useState<number | null>(null);
  const [sectionsOpen, setSectionsOpen] = useState(false);

  useEffect(() => {
    const id = setTimeout(() => {
      setQ(search.trim());
      setPage(1);
    }, 300);
    return () => clearTimeout(id);
  }, [search]);

  const sectionId = section === ALL ? null : Number(section);
  const list = useFetch(() => catalogueApi.listings({ q, status: status === ALL ? null : status, section: sectionId, page }), [q, status, sectionId, page]);
  const rows = list.data?.data ?? [];
  const pagination = list.data?.pagination;
  const filtered = q !== '' || section !== ALL || status !== ALL;

  const clear = () => {
    setSearch('');
    setQ('');
    setSection(ALL);
    setStatus(ALL);
    setPage(1);
  };

  const run = async (row: Listing, work: () => Promise<unknown>, done?: string, undo?: () => void) => {
    setBusy(row.id);
    try {
      await work();
      await list.refetchSilent();
      if (done) addToast(done, 'success', undefined, undo ? { label: t('action.undo', 'Undo'), onClick: undo } : undefined);
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
    } finally {
      setBusy(null);
    }
  };
  const mark = (row: Listing, to: 'live' | 'sold_out') => {
    const name = text(row.name);
    const back = to === 'live' ? 'sold_out' : 'live';
    void run(
      row,
      () => catalogueApi.step(row.id, to),
      to === 'live' ? t('catalogue.backOnSale', '{name} is on sale again', { name }) : t('catalogue.markedSoldOut', '{name} is marked sold out', { name }),
      () => void run(row, () => catalogueApi.step(row.id, back))
    );
  };

  // Only the whole section in its own order can be moved around.
  const canMove = canWrite && sectionId !== null && q === '' && status === ALL && (pagination?.totalPages ?? 1) <= 1;

  const columns: DataTableColumn<Listing>[] = [
    {
      id: 'name',
      header: t('catalogue.column.item', 'Item'),
      cell: (row) => (
        <span className="flex min-w-0 items-center gap-3">
          <ListingPhoto listing={row} />
          <span className="min-w-0">
            <span className="block truncate font-medium text-foreground">{text(row.name)}</span>
            {!row.sellable && <span className="block text-sm text-warning-text">{t('catalogue.notForSale', 'Not shown: it can’t be sold now')}</span>}
          </span>
        </span>
      ),
    },
    {
      id: 'section',
      phone: 'second',
      header: t('catalogue.column.section', 'Section'),
      cell: (row) => {
        const found = basics.sections.find((s) => s.id === row.category_id);
        return found ? text(found.name) : <span className="text-muted-foreground">–</span>;
      },
    },
    {
      id: 'price',
      phone: 'second-end',
      header: t('catalogue.column.price', 'Price'),
      cell: (row) => (
        <span className="whitespace-nowrap">
          <Money minor={row.price_minor} currency={row.currency} />
          {row.sell_by === 'weight' && <span className="text-muted-foreground"> / {text(row.unit.name, row.unit.code)}</span>}
        </span>
      ),
    },
    {
      id: 'stock',
      phoneHide: (row) => row.on_hand === null,
      header: t('catalogue.column.stock', 'In stock'),
      cell: (row) =>
        row.on_hand === null ? (
          <span className="text-muted-foreground">–</span>
        ) : (
          <bdi dir="ltr" className="font-mono tabular-nums">
            {quantityText(row.on_hand)}
          </bdi>
        ),
    },
    { id: 'status', phone: 'top-end', header: t('catalogue.column.status', 'Status'), cell: (row) => <ListingStatus status={row.status} label={label(row.status)} /> },
    ...(canWrite
      ? [
          {
            id: 'act',
            header: '',
            cell: (row: Listing) => {
              const i = rows.indexOf(row);
              const name = text(row.name);
              return (
                <span className="flex justify-end gap-1">
                  {canMove && (
                    <>
                      <Button variant="ghost" size="icon" disabled={busy !== null || i === 0} aria-label={t('catalogue.moveUp', 'Move {name} up', { name })} onClick={() => void run(row, () => catalogueApi.updateListing(row.id, { position: i - 1 }))}>
                        <Icon name="arrow-up" />
                      </Button>
                      <Button variant="ghost" size="icon" disabled={busy !== null || i === rows.length - 1} aria-label={t('catalogue.moveDown', 'Move {name} down', { name })} onClick={() => void run(row, () => catalogueApi.updateListing(row.id, { position: i + 1 }))}>
                        <Icon name="arrow-down" />
                      </Button>
                    </>
                  )}
                  {row.status === 'live' && (
                    <Button variant="outline" loading={busy === row.id} disabled={busy !== null} onClick={() => mark(row, 'sold_out')} data-testid={`listing-sold-out-${row.id}`}>
                      {t('catalogue.soldOut', 'Sold out')}
                    </Button>
                  )}
                  {row.status === 'sold_out' && (
                    <Button variant="outline" loading={busy === row.id} disabled={busy !== null} onClick={() => mark(row, 'live')} data-testid={`listing-back-${row.id}`}>
                      {t('catalogue.backOnSaleShort', 'Back on sale')}
                    </Button>
                  )}
                </span>
              );
            },
          },
        ]
      : []),
  ];

  const first = !filtered && list.data !== null && pagination?.total === 0;

  return (
    <div className="space-y-4">
      {!first && (
        <div className="flex flex-wrap items-center gap-3">
          <SearchField
            className="w-full sm:w-72"
            value={search}
            onValueChange={setSearch}
            label={t('catalogue.search', 'Search the menu')}
            placeholder={t('catalogue.search', 'Search the menu')}
            clearLabel={t('catalogue.clearSearch', 'Clear the search')}
          />
          <div className="min-w-36 flex-1 sm:w-48 sm:flex-none">
            <label htmlFor="menu-section" className="sr-only">
              {t('catalogue.field.section', 'Section')}
            </label>
            <FieldSelect
              id="menu-section"
              value={section}
              onChange={(v) => {
                setSection(v);
                setPage(1);
              }}
              options={[{ value: ALL, label: t('catalogue.allSections', 'All sections') }, ...basics.sections.map((s) => ({ value: String(s.id), label: text(s.name) }))]}
            />
          </div>
          <div className="min-w-36 flex-1 sm:w-48 sm:flex-none">
            <label htmlFor="menu-status" className="sr-only">
              {t('catalogue.column.status', 'Status')}
            </label>
            <FieldSelect
              id="menu-status"
              value={status}
              onChange={(v) => {
                setStatus(v);
                setPage(1);
              }}
              options={[{ value: ALL, label: t('catalogue.anyStatus', 'Any status') }, ...basics.settings.states.map((s) => ({ value: s.key, label: label(s.key) }))]}
            />
          </div>
          {canWrite && (
            <Button variant="outline" onClick={() => setSectionsOpen(true)} data-testid="menu-sections">
              {t('catalogue.sections.title', 'Sections')}
            </Button>
          )}
        </div>
      )}

      {list.error ? (
        <LoadProblem forbidden={list.forbidden} message={t('catalogue.error.list', 'The menu could not be loaded.')} onRetry={list.refetch} area={t('catalogue.area', 'the menu')} />
      ) : first ? (
        <EmptyFirstTime
          icon="store"
          title={t('catalogue.empty.title', 'Your menu is empty')}
          description={t('catalogue.empty.hint', 'Add what you sell, with a price and a photo. Customers see it on your menu page once you put it on sale.')}
          action={
            canWrite ? (
              <Button variant="outline" onClick={() => onAdding(true)}>
                {t('catalogue.empty.add', 'Add the first item')}
              </Button>
            ) : undefined
          }
        />
      ) : !list.loading && filtered && rows.length === 0 ? (
        <EmptyFiltered title={t('catalogue.emptyFiltered', 'Nothing on the menu like that')} clearLabel={t('catalogue.clearFilters', 'Clear filters')} onClear={clear} />
      ) : (
        <>
          <DataTable columns={columns} data={rows} isLoading={list.loading && list.data === null} getRowId={(row) => String(row.id)} onRowClick={(row) => router.push(`/catalogue/items/${row.id}`)} />
          <Pages page={page} pages={pagination?.totalPages ?? 1} onPage={setPage} />
        </>
      )}

      {adding && (
        <NewListingDialog
          sections={basics.sections}
          currency={basics.settings.currency}
          section={sectionId}
          onClose={() => onAdding(false)}
          onSaved={(listing) => router.push(`/catalogue/items/${listing.id}`)}
        />
      )}
      {sectionsOpen && <SectionsDialog sections={basics.sections} onChanged={async () => void (await Promise.all([onBasicsChanged(), list.refetchSilent()]))} onClose={() => setSectionsOpen(false)} />}
    </div>
  );
}

/** Previous and next, when there is more than one page. */
export function Pages({ page, pages, onPage }: { page: number; pages: number; onPage: (page: number) => void }) {
  const t = useTranslation('admin');
  if (pages <= 1) return null;
  return (
    <div className="flex items-center justify-between gap-3 text-sm">
      <span className="text-muted-foreground">{t('catalogue.page', 'Page {page} of {pages}', { page, pages })}</span>
      <div className="flex gap-2">
        <Button variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>
          {t('action.previous', 'Previous')}
        </Button>
        <Button variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>
          {t('action.next', 'Next')}
        </Button>
      </div>
    </div>
  );
}
