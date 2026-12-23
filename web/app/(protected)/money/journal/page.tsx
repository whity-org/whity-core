'use client';

/**
 * /money/journal (WHIT-1318, design section 32 §5.1): every entry in the
 * books, newest first. Each entry has its number, date, journal, note and
 * total. Most are made for you by invoices, bills and payments; manual
 * entries are for adjustments. Drafts of manual entries wait at the top for
 * someone who may post. Older entries load as asked.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { MoneyTabs } from '@/components/money/money-tabs';
import { Code, DateRange, accountName, thisMonth } from '@/components/money/ledger-bits';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_POST, ACCOUNTING_READ, accountingApi, type Entry, type ManualEntry } from '@/lib/accounting/api';

const ALL = '__all';

export default function JournalPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const language = useLanguageCode();
  const { has, loading: accessLoading } = useCapabilities();
  const [journal, setJournal] = useState<string>(ALL);
  const [range, setRange] = useState(thisMonth);
  const [older, setOlder] = useState<Entry[]>([]);
  const [loadingMore, setLoadingMore] = useState(false);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const journals = useFetch(() => (allowed ? accountingApi.journals() : Promise.resolve(null)), [allowed]);
  const entries = useFetch(async () => {
    if (!allowed) return null;
    setOlder([]);
    return accountingApi.entries({ journalId: journal === ALL ? undefined : Number(journal), ...range });
  }, [allowed, journal, range.from, range.to]);
  const drafts = useFetch(() => (allowed ? accountingApi.manualEntries('draft') : Promise.resolve(null)), [allowed]);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.journal.area', 'the journal')} permission={ACCOUNTING_READ} />;
  }

  const all = [...(entries.data ?? []), ...older];
  const pageFull = (entries.data?.length ?? 0) + older.length >= 50 && (older.length === 0 || older.length % 50 === 0);

  const columns: DataTableColumn<Entry>[] = [
    { id: 'number', header: t('money.column.number', 'Number'), cell: (row) => <Code>{row.number}</Code> },
    { id: 'date', header: t('money.column.date', 'Date'), cell: (row) => dates.date(row.date) ?? '' },
    { id: 'journal', header: t('money.journal.journal', 'Journal'), cell: (row) => <Code>{row.journal_code}</Code> },
    { id: 'memo', header: t('money.statement.what', 'What'), phone: 'second', cell: (row) => <UserText>{row.memo}</UserText> },
    { id: 'total', header: t('money.column.total', 'Total'), phone: 'top-end', cell: (row) => <Money minor={row.total_minor} currency={row.currency} /> },
  ];

  const draftColumns: DataTableColumn<ManualEntry>[] = [
    { id: 'date', header: t('money.column.date', 'Date'), cell: (row) => dates.date(row.date) ?? '' },
    { id: 'memo', header: t('money.statement.what', 'What'), phone: 'second', cell: (row) => <UserText>{row.memo}</UserText> },
    { id: 'total', header: t('money.journal.debit', 'Debit'), phone: 'top-end', cell: (row) => <Money minor={row.debit_minor} currency={row.currency} /> },
    {
      id: 'balanced',
      phone: 'second-end',
      header: '',
      cell: (row) =>
        row.balanced ? (
          <span className="text-sm text-muted-foreground">{t('money.journal.balanced', 'Balanced')}</span>
        ) : (
          <span className="text-sm text-destructive">{t('money.journal.notBalanced', 'Not balanced yet')}</span>
        ),
    },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.journal.description', 'Every entry in the books. Invoices, bills and payments make theirs for you; manual entries are for adjustments.')}
        action={
          has(ACCOUNTING_POST) ? (
            <Button asChild data-testid="entry-new">
              <Link href="/money/journal/new">
                <Icon name="plus" />
                {t('money.journal.new', 'New entry')}
              </Link>
            </Button>
          ) : undefined
        }
      />

      <MoneyTabs current="journal" />

      {(drafts.data ?? []).length > 0 && (
        <section className="space-y-3" data-testid="entry-drafts">
          <h2 className="font-semibold">{t('money.journal.drafts', 'Drafts waiting to be posted')}</h2>
          <DataTable
            columns={draftColumns}
            data={drafts.data ?? []}
            isLoading={false}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/money/journal/drafts/${row.id}`)}
            emptyState={{ title: '', description: '' }}
          />
        </section>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="journal-filter" className="text-sm font-medium">
            {t('money.journal.journal', 'Journal')}
          </label>
          <Select value={journal} onValueChange={setJournal}>
            <SelectTrigger id="journal-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL}>{t('money.journal.allJournals', 'All journals')}</SelectItem>
              {(journals.data ?? []).map((j) => (
                <SelectItem key={j.id} value={String(j.id)}>
                  {j.code} · {accountName(j, language)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <DateRange from={range.from} to={range.to} onChange={setRange} />
      </div>

      {entries.error ? (
        <LoadProblem forbidden={entries.forbidden} message={t('money.error.entries', 'The entries could not be loaded.')} onRetry={entries.refetch} area={t('money.journal.area', 'the journal')} />
      ) : (
        <DataTable
          columns={columns}
          data={all}
          isLoading={entries.loading && entries.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/money/journal/${row.id}`)}
          emptyState={{
            title: t('money.journal.empty', 'No entries in these dates'),
            description: t('money.journal.emptyHint', 'Issue an invoice, post a bill or record a payment, and its entry appears here.'),
          }}
        />
      )}
      {pageFull && all.length > 0 && (
        <Button
          variant="outline"
          loading={loadingMore}
          onClick={() => {
            const last = all[all.length - 1];
            if (!last) return;
            setLoadingMore(true);
            accountingApi
              .entries({ journalId: journal === ALL ? undefined : Number(journal), ...range, beforeId: last.id })
              .then((page) => setOlder((o) => [...o, ...page]))
              .finally(() => setLoadingMore(false));
          }}
        >
          {t('money.journal.older', 'Show older entries')}
        </Button>
      )}
    </div>
  );
}
