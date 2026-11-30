'use client';

/**
 * /money/months (WHIT-1318, design section 32 §3.4): the year's months in the
 * books, each open, closed or locked. Closing a month stops anything new
 * being dated in it, so it asks first. Reopening needs a reason and goes
 * through the workspace's reopening route when there is one. Both need
 * `accounting:close`. Phase A5 adds the month-end checklist.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_CLOSE, ACCOUNTING_READ, accountingApi, accountingErrorText, type Period } from '@/lib/accounting/api';

export default function MonthsPage() {
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const periods = useFetch(() => (allowed ? accountingApi.periods(year) : Promise.resolve(null)), [allowed, year]);
  const [closing, setClosing] = useState<Period | null>(null);
  const [reopening, setReopening] = useState<Period | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.accounts.area', 'the accounts')} permission={ACCOUNTING_READ} />;
  }
  const canClose = has(ACCOUNTING_CLOSE);

  const statusBadge = (p: Period) =>
    p.status === 'open' ? (
      <Badge variant="info">{t('money.months.open', 'Open')}</Badge>
    ) : p.status === 'closed' ? (
      <Badge variant="outline">{t('money.months.closed', 'Closed')}</Badge>
    ) : (
      <Badge variant="outline">{t('money.months.locked', 'Locked')}</Badge>
    );

  // Midday UTC: the month a plain YYYY-MM-01 names, in any time zone.
  // @date-display-ignore: starts_on is a period's calendar date (YYYY-MM-DD), not a record timestamp; midday UTC names its month in any time zone.
  const monthName = (p: Period) => dates.calendarLabel(`${p.starts_on}T12:00:00Z`, 'monthYear') ?? '';

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('money.title', 'Money'), href: '/money' },
              { label: t('money.tab.accounts', 'Accounts'), href: '/money/accounts' },
              { label: t('money.months.title', 'Months') },
            ]}
          />
        }
        title={t('money.months.title', 'Months')}
        description={t('money.months.description', 'Close a month once its books are right, so nothing new is dated in it by mistake.')}
      />

      <div className="w-40 space-y-1.5">
        <label htmlFor="months-year" className="text-sm font-medium">
          {t('money.months.year', 'Year')}
        </label>
        <Select value={String(year)} onValueChange={(v) => setYear(Number(v))}>
          <SelectTrigger id="months-year" className="w-full">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {[thisYear + 1, thisYear, thisYear - 1, thisYear - 2].map((y) => (
              <SelectItem key={y} value={String(y)}>
                {y}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {periods.error ? (
        <LoadProblem forbidden={periods.forbidden} message={t('money.error.months', 'The months could not be loaded.')} onRetry={periods.refetch} area={t('money.accounts.area', 'the accounts')} />
      ) : (periods.data ?? []).length === 0 && periods.data !== null ? (
        <p className="text-sm text-muted-foreground">{t('money.months.none', 'No months in the books for this year yet. They are made when the first entry is dated in them.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border" data-testid="months">
          {(periods.data ?? []).map((p) => (
            <li key={p.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <span className="font-medium">{monthName(p)}</span>
              <span className="flex items-center gap-3">
                {statusBadge(p)}
                {canClose && p.status === 'open' && (
                  <Button variant="outline" size="sm" onClick={() => setClosing(p)} data-testid={`month-close-${p.id}`}>
                    {t('money.months.close', 'Close the month')}
                  </Button>
                )}
                {canClose && p.status === 'closed' && (
                  <Button variant="outline" size="sm" onClick={() => setReopening(p)} data-testid={`month-reopen-${p.id}`}>
                    {t('money.months.reopen', 'Reopen')}
                  </Button>
                )}
              </span>
            </li>
          ))}
        </ul>
      )}

      {closing && (
        <ConfirmAction
          open
          onOpenChange={(open) => !open && setClosing(null)}
          title={t('money.months.closeTitle', 'Close {month}?', { month: monthName(closing) })}
          description={t('money.months.closeBody', 'Nothing new can be dated in it: invoices, bills, payments and entries for those days are refused until it is reopened.')}
          confirmLabel={t('money.months.close', 'Close the month')}
          cancelLabel={t('action.cancel', 'Cancel')}
          variant="default"
          onConfirm={async () => {
            setProblem(null);
            try {
              await accountingApi.closePeriod(closing.id);
              toast.addToast(t('money.months.closedToast', 'Month closed.'), 'success');
              periods.refetch();
            } catch (e) {
              setProblem(accountingErrorText(e));
            } finally {
              setClosing(null);
            }
          }}
        />
      )}
      {reopening && (
        <Dialog open onOpenChange={(open) => !open && setReopening(null)}>
          <DialogContent data-testid="reopen-dialog">
            <DialogHeader>
              <DialogTitle>{t('money.months.reopenTitle', 'Reopen {month}?', { month: monthName(reopening) })}</DialogTitle>
              <DialogDescription>{t('money.months.reopenBody', 'Say why. When your workspace approves reopening, it waits for that approval.')}</DialogDescription>
            </DialogHeader>
            <Textarea id="reopen-reason" dir="auto" rows={2} aria-label={t('money.credit.reason', 'Why')} value={reason} onChange={(e) => setReason(e.target.value)} />
            <DialogFooter>
              <Button variant="outline" onClick={() => setReopening(null)} disabled={busy}>
                {t('action.cancel', 'Cancel')}
              </Button>
              <Button
                loading={busy}
                disabled={reason.trim() === ''}
                data-testid="reopen-confirm"
                onClick={async () => {
                  setBusy(true);
                  setProblem(null);
                  try {
                    await accountingApi.reopenPeriod(reopening.id, reason.trim());
                    toast.addToast(t('money.months.reopened', 'Month reopened.'), 'success');
                    periods.refetch();
                  } catch (e) {
                    setProblem(accountingErrorText(e));
                  } finally {
                    setBusy(false);
                    setReopening(null);
                    setReason('');
                  }
                }}
              >
                {t('money.months.reopen', 'Reopen')}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  );
}
