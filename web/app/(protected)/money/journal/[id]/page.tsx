'use client';

/**
 * /money/journal/[id] (WHIT-1318, design section 32 §5.1, `TplLedger` "a
 * journal entry"): one posted entry. Its lines, debit first at the start
 * side in both languages (§9.5), with Balanced at the foot; where it came
 * from (an invoice, a bill, a payment or by hand); and the entry that
 * reversed it, or that it reverses. An entry never changes once posted: it is
 * corrected by reversing it, which posts the mirror and can't be undone, so
 * it asks first, with a note.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { UserText } from '@/components/ui/user-text';
import { Amount, Code } from '@/components/money/ledger-bits';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_POST, ACCOUNTING_READ, accountingApi, type Entry } from '@/lib/accounting/api';

/** Where an entry's source record lives on the web, when it has a page. */
function sourceHref(e: Entry): string | null {
  if (!e.source_id) return null;
  switch (e.source_type) {
    case 'invoice':
    case 'credit_note':
      return `/money/invoices/${e.source_id}`;
    case 'bill':
    case 'supplier_credit':
      return `/money/bills/${e.source_id}`;
    case 'payment':
    case 'transfer':
    case 'cheque_deposit':
    case 'cheque_bounce':
      return `/money/payments/${e.source_id}`;
    case 'manual':
    case 'opening':
      return `/money/journal/drafts/${e.source_id}`;
    default:
      return null;
  }
}

export default function EntryPage({ params }: { params: Promise<{ id: string }> }) {
  const accountingErrorText = useAccountingErrorText();
  const { id } = use(params);
  const entryId = Number(id);
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const { data: entry, error, forbidden, refetch } = useFetch(() => (allowed ? accountingApi.entry(entryId) : Promise.resolve(null)), [allowed, entryId]);
  const [reversing, setReversing] = useState(false);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.journal.area', 'the journal')} permission={ACCOUNTING_READ} />;
  }
  const crumbs = (label: string) => (
    <Breadcrumb
      linkComponent={Link}
      items={[
        { label: t('money.title', 'Money'), href: '/money' },
        { label: t('money.tab.journal', 'Journal'), href: '/money/journal' },
        { label },
      ]}
    />
  );
  if (error) {
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs(t('money.journal.entry', 'Entry'))} title={t('money.journal.entry', 'Entry')} />
        <LoadProblem forbidden={forbidden} message={t('money.error.entry', 'The entry could not be loaded.')} onRetry={refetch} area={t('money.journal.area', 'the journal')} />
      </div>
    );
  }
  if (!entry) return null;

  const lines = entry.lines ?? [];
  const debit = lines.reduce((sum, l) => sum + l.debit_minor, 0);
  const credit = lines.reduce((sum, l) => sum + l.credit_minor, 0);
  const href = sourceHref(entry);
  const canReverse = has(ACCOUNTING_POST) && !entry.reversed_by_entry_id && !entry.reverses_entry_id;

  const reverse = async () => {
    setBusy(true);
    setProblem(null);
    try {
      const mirror = await accountingApi.reverseEntry(entry.id, note.trim() ? { note: note.trim() } : {});
      setReversing(false);
      toast.addToast(t('money.journal.reversed', 'Reversed by {number}.', { number: mirror.number }), 'success');
      refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs(entry.number)}
        title={entry.memo || entry.number}
        description={[entry.number, dates.date(entry.date) ?? '', entry.journal_code].join(' · ')}
        action={
          canReverse ? (
            <Button variant="outline" onClick={() => setReversing(true)} data-testid="entry-reverse">
              {t('money.journal.reverse', 'Reverse')}
            </Button>
          ) : undefined
        }
      />

      {entry.reversed_by_entry_id && (
        <Alert>
          <AlertDescription>
            {t('money.journal.reversedBy', 'This entry was reversed.')}{' '}
            <Link href={`/money/journal/${entry.reversed_by_entry_id}`} className="text-link hover:underline">
              {t('money.journal.openReversal', 'Open the reversal')}
            </Link>
          </AlertDescription>
        </Alert>
      )}
      {entry.reverses_entry_id && (
        <Alert>
          <AlertDescription>
            {t('money.journal.reverses', 'This entry reverses another.')}{' '}
            <Link href={`/money/journal/${entry.reverses_entry_id}`} className="text-link hover:underline">
              {t('money.journal.openOriginal', 'Open the original')}
            </Link>
          </AlertDescription>
        </Alert>
      )}
      {href && (
        <p className="text-sm">
          {t('money.journal.from', 'Made by')}{' '}
          <Link href={href} className="text-link hover:underline">
            {t('money.journal.openSource', 'the record it came from')}
          </Link>
        </p>
      )}

      <div className="overflow-x-auto rounded-lg border border-border">
        <table className={`w-full text-sm ${phoneTable}`} data-testid="entry-lines">
          <thead className={`bg-muted/50 ${phoneHead}`}>
            <tr>
              <th className="px-4 py-3 text-start font-medium">{t('money.accounts.account', 'Account')}</th>
              <th className="px-4 py-3 text-start font-medium">{t('money.journal.note', 'Note')}</th>
              <th className="px-4 py-3 text-end font-medium">{t('money.journal.debit', 'Debit')}</th>
              <th className="px-4 py-3 text-end font-medium">{t('money.journal.credit', 'Credit')}</th>
            </tr>
          </thead>
          <tbody className={`divide-y divide-border ${phoneBody}`}>
            {lines.map((l) => (
              <tr key={l.id} className={`h-12 ${phoneRow}`}>
                <td className={`px-4 ${phoneName}`}>
                  <Link href={`/money/accounts/${l.account_id}`} className="hover:underline">
                    <span className="me-2">
                      <Code>{l.account_code}</Code>
                    </span>
                    <UserText>{l.account_name}</UserText>
                  </Link>
                </td>
                <td className={cn('px-4 max-sm:px-0', !l.description && 'max-sm:hidden')}>
                  <UserText>{l.description}</UserText>
                </td>
                <FigureCell label={t('money.journal.debit', 'Debit')} empty={l.debit_minor === 0}>
                  <Amount minor={l.debit_minor} currency={entry.currency} />
                </FigureCell>
                <FigureCell label={t('money.journal.credit', 'Credit')} empty={l.credit_minor === 0}>
                  <Amount minor={l.credit_minor} currency={entry.currency} />
                </FigureCell>
              </tr>
            ))}
          </tbody>
          <tfoot className={`border-t border-border ${phoneBody}`}>
            <tr className={`h-12 font-semibold ${phoneRow}`}>
              <td className={`px-4 ${phoneName}`} colSpan={2}>
                {debit === credit ? t('money.journal.balanced', 'Balanced') : t('money.journal.notBalanced', 'Not balanced yet')}
              </td>
              <FigureCell label={t('money.journal.debit', 'Debit')} empty={debit === 0}>
                <Amount minor={debit} currency={entry.currency} strong />
              </FigureCell>
              <FigureCell label={t('money.journal.credit', 'Credit')} empty={credit === 0}>
                <Amount minor={credit} currency={entry.currency} strong />
              </FigureCell>
            </tr>
          </tfoot>
        </table>
      </div>

      <p className="text-sm text-muted-foreground">
        {t('money.journal.chain', 'Fingerprint')}{' '}
        <bdi dir="ltr" className="font-mono">
          {entry.hash.slice(0, 16)}
        </bdi>
      </p>

      {reversing && (
        <Dialog open onOpenChange={setReversing}>
          <DialogContent data-testid="reverse-dialog">
            <DialogHeader>
              <DialogTitle>{t('money.journal.reverseTitle', 'Reverse this entry?')}</DialogTitle>
              <DialogDescription>
                {t('money.journal.reverseBody', 'A new entry posts the mirror of every line, so together they come to nothing. Both stay in the books; this can’t be undone.')}
              </DialogDescription>
            </DialogHeader>
            <div className="space-y-1.5">
              <label htmlFor="reverse-note" className="text-sm font-medium">
                {t('money.credit.reason', 'Why')}
              </label>
              <Textarea id="reverse-note" dir="auto" rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
            </div>
            {problem && (
              <Alert variant="destructive">
                <AlertDescription>{problem}</AlertDescription>
              </Alert>
            )}
            <DialogFooter>
              <Button variant="outline" onClick={() => setReversing(false)} disabled={busy}>
                {t('action.cancel', 'Cancel')}
              </Button>
              <Button variant="destructive" loading={busy} onClick={() => void reverse()} data-testid="reverse-confirm">
                {t('money.journal.reverse', 'Reverse')}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  );
}
