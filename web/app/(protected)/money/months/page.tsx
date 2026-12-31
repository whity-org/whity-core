'use client';

/**
 * /money/months (WHIT-1318, design section 32 §3.4, A5 "close a month",
 * "close a year"): the year's months in the books, each open, closed or
 * locked, and the years.
 *
 * - Close the month opens its checklist first: drafts dated in it still
 *   waiting and whether the books balance to its end must be clear; cheques
 *   whose date has come and stock waiting for a cost are listed to look at.
 *   Closing stops anything new being dated in it.
 * - Reopening needs a reason and goes through the workspace's reopening route
 *   when there is one.
 * - Close the year, once it has ended: its checklist, the profit (or loss)
 *   that moves to Profit kept from past years, and a confirmation, because
 *   it posts the closing entry and locks the year's months.
 * - Reopen a closed year (WHIT-1462): owners of the workspace only, with a
 *   reason and a warning that figures already given to an accountant or a
 *   tax office change. The closing entry is reversed, the months stay
 *   closed, and the year can be closed again.
 *
 * Closing and reopening need `accounting:close`.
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
import { useAuth } from '@/lib/auth-context';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_CLOSE, ACCOUNTING_READ, accountingApi, type ChecklistItem, type Period, type Year } from '@/lib/accounting/api';

export default function MonthsPage() {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const periods = useFetch(() => (allowed ? accountingApi.periods(year) : Promise.resolve(null)), [allowed, year]);
  const years = useFetch(() => (allowed ? accountingApi.years() : Promise.resolve(null)), [allowed]);
  const [closing, setClosing] = useState<Period | null>(null);
  const [closingYear, setClosingYear] = useState<Year | null>(null);
  const [reopeningYear, setReopeningYear] = useState<Year | null>(null);
  const { user, memberships } = useAuth();
  const isOwner = memberships.some((m) => m.tenant_id === user?.tenant_id && m.is_owner === true);
  const [reopening, setReopening] = useState<Period | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.accounts.area', 'the accounts')} permission={ACCOUNTING_READ} />;
  }
  const canClose = has(ACCOUNTING_CLOSE);

  const statusBadge = (status: string) =>
    status === 'open' ? (
      <Badge variant="info">{t('money.months.open', 'Open')}</Badge>
    ) : status === 'closed' ? (
      <Badge variant="outline">{t('money.months.closed', 'Closed')}</Badge>
    ) : (
      <Badge variant="outline">{t('money.months.locked', 'Locked')}</Badge>
    );

  // Midday UTC: the month a plain YYYY-MM-01 names, in any time zone.
  // @date-display-ignore: starts_on is a period's calendar date (YYYY-MM-DD), not a record timestamp; midday UTC names its month in any time zone.
  const monthName = (p: Period) => dates.calendarLabel(`${p.starts_on}T12:00:00Z`, 'monthYear') ?? '';
  const yearName = (y: Year) => (y.starts_on.slice(5) === '01-01' ? y.starts_on.slice(0, 4) : `${dates.date(y.starts_on) ?? ''} – ${dates.date(y.ends_on) ?? ''}`);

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
                {statusBadge(p.status)}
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

      <section className="space-y-3" data-testid="years">
        <h2 className="font-semibold">{t('money.years.title', 'Years')}</h2>
        <p className="text-sm text-muted-foreground">
          {t('money.years.hint', 'Closing a year moves its profit to Profit kept from past years and locks its months. Reports still show the year.')}
        </p>
        <ul className="divide-y divide-border rounded-lg border border-border">
          {(years.data ?? []).map((y) => (
            <li key={y.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <span className="font-medium">{yearName(y)}</span>
              <span className="flex items-center gap-3">
                {y.status === 'closed' ? (
                  <>
                    <Badge variant="outline">{t('money.years.closed', 'Closed')}</Badge>
                    {y.closing_entry_id && (
                      <Link href={`/money/journal/${y.closing_entry_id}`} className="text-sm text-link hover:underline">
                        {t('money.years.closingEntry', 'Closing entry')}
                      </Link>
                    )}
                  </>
                ) : (
                  <Badge variant="info">{t('money.months.open', 'Open')}</Badge>
                )}
                {canClose && y.status === 'open' && (
                  <Button variant="outline" size="sm" onClick={() => setClosingYear(y)} data-testid={`year-close-${y.id}`}>
                    {t('money.years.close', 'Close the year')}
                  </Button>
                )}
                {canClose && isOwner && y.status === 'closed' && (
                  <Button variant="outline" size="sm" onClick={() => setReopeningYear(y)} data-testid={`year-reopen-${y.id}`}>
                    {t('money.years.reopen', 'Reopen the year')}
                  </Button>
                )}
              </span>
            </li>
          ))}
        </ul>
      </section>

      {closing && (
        <MonthCloseDialog
          period={closing}
          monthName={monthName(closing)}
          onOpenChange={(open) => !open && setClosing(null)}
          onClosed={() => {
            setClosing(null);
            toast.addToast(t('money.months.closedToast', 'Month closed.'), 'success');
            periods.refetch();
          }}
        />
      )}
      {closingYear && (
        <YearCloseDialog
          year={closingYear}
          name={yearName(closingYear)}
          onOpenChange={(open) => !open && setClosingYear(null)}
          onClosed={() => {
            setClosingYear(null);
            toast.addToast(t('money.years.closedToast', 'Year closed.'), 'success');
            years.refetch();
            periods.refetch();
          }}
        />
      )}
      {reopeningYear && (
        <YearReopenDialog
          year={reopeningYear}
          name={yearName(reopeningYear)}
          onOpenChange={(open) => !open && setReopeningYear(null)}
          onReopened={() => {
            setReopeningYear(null);
            toast.addToast(t('money.years.reopenedToast', 'Year reopened. Its months stay closed until you reopen one.'), 'success');
            years.refetch();
            periods.refetch();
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

/**
 * Reopening a closed year: a warning first, because the year's figures may
 * already be with an accountant or a tax office, then the reason, which goes
 * to the activity log. Typing the year's name is not asked; the reason is
 * the deliberate step.
 */
function YearReopenDialog({ year, name, onOpenChange, onReopened }: { year: Year; name: string; onOpenChange: (open: boolean) => void; onReopened: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="year-reopen-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.years.reopenTitle', 'Reopen {year}?', { year: name })}</DialogTitle>
          <DialogDescription>
            {t('money.years.reopenBody', 'The closing entry is reversed, so the year’s profit leaves Profit kept from past years and the year is open again. Its months stay closed: reopen a month to post in it, then close the year again.')}
          </DialogDescription>
        </DialogHeader>
        <Alert variant="destructive">
          <AlertDescription>
            {t('money.years.reopenWarning', 'If you’ve already given this year’s figures to your accountant or a tax office, anything you change will no longer match them. Only owners can do this, and it is recorded with your reason.')}
          </AlertDescription>
        </Alert>
        <div className="space-y-1.5">
          <label htmlFor="year-reopen-reason" className="text-sm font-medium">
            {t('money.years.reopenReason', 'Why are you reopening it?')}
          </label>
          <Textarea id="year-reopen-reason" dir="auto" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} data-testid="year-reopen-reason" />
        </div>
        {problem && <p className="text-sm text-destructive">{problem}</p>}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            variant="destructive"
            loading={busy}
            disabled={reason.trim() === ''}
            data-testid="year-reopen-confirm"
            onClick={async () => {
              setBusy(true);
              setProblem(null);
              try {
                await accountingApi.reopenYear(year.id, reason.trim());
                onReopened();
              } catch (e) {
                setProblem(accountingErrorText(e));
              } finally {
                setBusy(false);
              }
            }}
          >
            {t('money.years.reopen', 'Reopen the year')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** One line of a checklist, in plain words, with its count; blocking lines say so. */
function ChecklistLine({ item }: { item: ChecklistItem }) {
  const t = useTranslation('admin');
  const text: Record<string, string> = {
    drafts: item.ok
      ? t('money.check.draftsOk', 'No drafts waiting.')
      : item.count === 1
        ? t('money.check.draftsOne', '1 draft dated in it is still waiting: issue, post or cancel it.')
        : t('money.check.drafts', '{count} drafts dated in it are still waiting: issue, post or cancel them.', { count: item.count }),
    trial_balance: item.ok ? t('money.check.balancedOk', 'The books balance.') : t('money.check.balanced', 'The books don’t balance. Ask your accountant first.'),
    cheques_due: item.ok
      ? t('money.check.chequesOk', 'No cheques waiting past their date.')
      : item.count === 1
        ? t('money.check.chequesOne', '1 cheque to collect has reached its date: deposit it or record a bounce.')
        : t('money.check.cheques', '{count} cheques to collect have reached their date: deposit them or record a bounce.', { count: item.count }),
    stock_without_cost: item.ok
      ? t('money.check.stockOk', 'All stock moves are in the books.')
      : item.count === 1
        ? t('money.check.stockOne', '1 stock move posted nothing for want of a cost: give it one in Money settings.')
        : t('money.check.stock', '{count} stock moves posted nothing for want of a cost: give them one in Money settings.', { count: item.count }),
    year_ended: item.ok ? t('money.check.endedOk', 'The year has ended.') : t('money.check.ended', 'The year hasn’t ended yet.'),
    earlier_years: item.ok ? t('money.check.earlierOk', 'Earlier years are closed.') : t('money.check.earlier', 'Close the earlier years first.'),
  };
  return (
    <li className="flex items-start gap-2 text-sm" data-testid={`check-${item.key}`}>
      <Icon name={item.ok ? 'check' : item.blocking ? 'close' : 'alert'} size={18} className={item.ok ? 'text-success-text' : item.blocking ? 'text-destructive' : 'text-warning-text'} />
      <span>
        {text[item.key] ?? item.key}
        {!item.ok && !item.blocking && <span className="ms-1 text-muted-foreground">{t('money.check.notBlocking', '(worth a look; it doesn’t stop closing)')}</span>}
      </span>
    </li>
  );
}

function MonthCloseDialog({ period, monthName, onOpenChange, onClosed }: { period: Period; monthName: string; onOpenChange: (open: boolean) => void; onClosed: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const check = useFetch(() => accountingApi.monthChecklist(period.id), [period.id]);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="month-close-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.months.closeTitle', 'Close {month}?', { month: monthName })}</DialogTitle>
          <DialogDescription>{t('money.months.closeBody', 'Nothing new can be dated in it: invoices, bills, payments and entries for those days are refused until it is reopened.')}</DialogDescription>
        </DialogHeader>
        {check.data && (
          <ul className="space-y-2" data-testid="month-checklist">
            {check.data.items.map((i) => (
              <ChecklistLine key={i.key} item={i} />
            ))}
          </ul>
        )}
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            disabled={!check.data?.can_close}
            data-testid="month-close-confirm"
            onClick={async () => {
              setBusy(true);
              setProblem(null);
              try {
                await accountingApi.closePeriod(period.id);
                onClosed();
              } catch (e) {
                setProblem(accountingErrorText(e));
              } finally {
                setBusy(false);
              }
            }}
          >
            {t('money.months.close', 'Close the month')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function YearCloseDialog({ year, name, onOpenChange, onClosed }: { year: Year; name: string; onOpenChange: (open: boolean) => void; onClosed: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const check = useFetch(() => accountingApi.yearChecklist(year.id), [year.id]);
  const books = useFetch(() => accountingApi.books(), []);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const profit = check.data?.profit_minor ?? 0;
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="year-close-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.years.closeTitle', 'Close {year}?', { year: name })}</DialogTitle>
          <DialogDescription>
            {t('money.years.closeBody', 'One closing entry moves the year’s income and costs to Profit kept from past years, and every month of the year is locked. This can’t be undone here.')}
          </DialogDescription>
        </DialogHeader>
        {check.data && (
          <>
            <ul className="space-y-2" data-testid="year-checklist">
              {check.data.items.map((i) => (
                <ChecklistLine key={i.key} item={i} />
              ))}
            </ul>
            {books.data && (
              <p className="text-sm" data-testid="year-profit">
                {profit >= 0 ? t('money.years.profitMoves', 'Profit that moves:') : t('money.years.lossMoves', 'Loss that moves:')}{' '}
                <Money minor={Math.abs(profit)} currency={books.data.base_currency} className="font-semibold" />
              </p>
            )}
          </>
        )}
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            variant="destructive"
            loading={busy}
            disabled={!check.data?.can_close}
            data-testid="year-close-confirm"
            onClick={async () => {
              setBusy(true);
              setProblem(null);
              try {
                await accountingApi.closeYear(year.id);
                onClosed();
              } catch (e) {
                setProblem(accountingErrorText(e));
              } finally {
                setBusy(false);
              }
            }}
          >
            {t('money.years.close', 'Close the year')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
