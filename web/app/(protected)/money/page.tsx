'use client';

/**
 * /money (WHIT-1318, WHIT-2146, design section 32 §11 A5, `TplMoney` Overview
 * and `TmMoneyMobile` "at a glance"): what is in the bank and in cash, what
 * customers owe and what you owe suppliers, each split into late and not due
 * yet, the sales tax on the books, money in and out over six months, this
 * month's profit beside the whole month before, and the customers to ask and
 * the bills to pay first. Each tile opens the screen behind it. Someone whose
 * role does not read the books lands on the first Money tab they may open
 * instead; one who may not read invoices or bills is not sent them.
 */

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { UserText } from '@/components/ui/user-text';
import { CashColumns } from '@/components/money/cash-columns';
import { MoneyTabs, useFirstMoneyTab } from '@/components/money/money-tabs';
import { RecordPaymentDialog } from '@/components/money/payment-dialogs';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { moneyText } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { AccessDeniedPanel } from '@whity/ui/page-states';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_READ, INVOICES_WRITE, PAYMENTS_WRITE, accountingApi, type Overview } from '@/lib/accounting/api';

export default function MoneyPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has, loading } = useCapabilities();
  const { href } = useFirstMoneyTab();
  const toast = useToast();
  const [recording, setRecording] = useState(false);
  const readsBooks = !loading && has(ACCOUNTING_READ);
  const overview = useFetch(() => (readsBooks ? accountingApi.overview() : Promise.resolve(null)), [readsBooks]);

  useEffect(() => {
    if (!loading && !readsBooks && href !== null) router.replace(href);
  }, [loading, readsBooks, href, router]);

  if (!loading && !readsBooks) {
    return href === null ? <NoAccess area={t('money.area', 'money')} /> : null;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.overview.description', 'Where your money is today, what is owed both ways, and how this month is going.')}
        action={
          overview.data && (has(INVOICES_WRITE) || has(PAYMENTS_WRITE)) ? (
            <>
              {has(PAYMENTS_WRITE) && (
                <Button variant="outline" onClick={() => setRecording(true)} data-testid="overview-record-payment">
                  {t('money.overview.recordPayment', 'Record a payment')}
                </Button>
              )}
              {has(INVOICES_WRITE) && (
                <Button asChild data-testid="overview-new-invoice">
                  <Link href="/money/invoices/new">{t('money.invoice.new', 'New invoice')}</Link>
                </Button>
              )}
            </>
          ) : undefined
        }
      />
      <MoneyTabs current="overview" />
      {overview.forbidden ? (
        // They read the books (checked above), so the refusal is about reading only some branches.
        <AccessDeniedPanel
          title={t('money.overview.wholeCompany', 'The Overview is about the whole company')}
          description={t('money.overview.wholeCompanyHint', 'You work with some of its branches. The reports show theirs.')}
          askLabel={t('money.overview.openReports', 'Open the reports')}
          onAsk={() => router.push('/money/reports')}
        />
      ) : overview.error ? (
        <LoadProblem forbidden={overview.forbidden} message={t('money.error.overview', 'The overview could not be loaded.')} onRetry={overview.refetch} area={t('money.area', 'money')} />
      ) : (
        overview.data && <OverviewBody o={overview.data} />
      )}
      {recording && overview.data && (
        <RecordPaymentDialog
          currency={overview.data.currency}
          onOpenChange={setRecording}
          onRecorded={() => {
            setRecording(false);
            toast.addToast(t('money.pay.recorded', 'Payment recorded.'), 'success');
            overview.refetch();
          }}
        />
      )}
    </div>
  );
}

type Owed = Overview['to_collect'];
type Due = NonNullable<Overview['ask_first']>[number];

const TILE = 'flex min-w-0 flex-col gap-1 rounded-card border p-5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring';
const BIG = 'self-start text-2xl font-semibold whitespace-normal';

/** An amount inside a sentence: it keeps its own direction. */
const inline = (minor: number, currency: string) => `\u2066${moneyText(minor, currency)}\u2069`;

function OverviewBody({ o }: { o: Overview }) {
  const t = useTranslation('admin');
  const c = o.currency;

  return (
    <div className="grid gap-4 lg:grid-cols-6" data-testid="money-overview">
      <section className="grid gap-4 sm:grid-cols-2 lg:col-span-6 xl:grid-cols-4">
        {/* The one filled tile: not a card, so a skin's card surface leaves its colours alone. */}
        <Link href="/money/accounts" data-testid="tile-money" className={`${TILE} border-transparent bg-primary text-primary-foreground hover:bg-primary-hover`}>
          <p className="m-0 text-sm">{t('money.overview.money', 'In the bank and cash')}</p>
          <Money minor={o.money.cash_minor + o.money.bank_minor} currency={c} className={BIG} />
          <Split parts={[{ minor: o.money.bank_minor, fill: 'bg-primary-foreground' }, { minor: o.money.cash_minor, fill: 'bg-primary-foreground/50' }]} />
          <p className="m-0 flex flex-wrap justify-between gap-x-4 text-sm">
            <span>
              {t('money.overview.bank', 'Bank')} <Money minor={o.money.bank_minor} currency={c} />
            </span>
            <span>
              {t('money.method.cash', 'Cash')} <Money minor={o.money.cash_minor} currency={c} />
            </span>
          </p>
          {o.money.cheques_to_collect_minor !== 0 && (
            <p className="m-0 text-sm">
              {t('money.payments.filter.cheques', 'Cheques to collect')} <Money minor={o.money.cheques_to_collect_minor} currency={c} />
            </p>
          )}
        </Link>
        <Tile title={t('money.overview.toCollect', 'Customers owe you')} href="/money/invoices" testId="tile-collect">
          <OwedAmounts owed={o.to_collect} currency={c} />
        </Tile>
        <Tile title={t('money.overview.toPay', 'You owe suppliers')} href="/money/bills" testId="tile-pay">
          <OwedAmounts owed={o.to_pay} currency={c} />
        </Tile>
        <Tile title={t('money.overview.salesTax', 'Sales tax on the books')} href="/money/reports" testId="tile-tax">
          <Money minor={o.sales_tax.due_minor} currency={c} className={BIG} />
          <p className="m-0 pt-2 text-sm text-muted-foreground">{t('money.overview.salesTaxHint', 'Collected on sales, less what you can reclaim.')}</p>
        </Tile>
      </section>

      <div className="grid min-w-0 lg:col-span-6 xl:col-span-4">
        <CashColumns months={o.cash_flow} currency={c} />
      </div>
      <div className="grid min-w-0 lg:col-span-6 xl:col-span-2">
        <ThisMonth o={o} />
      </div>

      {o.ask_first && (
        <div className={`grid min-w-0 ${o.pay_next ? 'lg:col-span-3' : 'lg:col-span-6'}`}>
          <DueList
            title={t('money.overview.askFirst', 'Customers to ask first')}
            all={{ href: '/money/invoices', label: t('money.filter.allInvoices', 'All invoices') }}
            empty={t('money.overview.askNobody', 'No customer owes you anything.')}
            rows={o.ask_first}
            base="/money/invoices"
            testId="ask-first"
          />
        </div>
      )}
      {o.pay_next && (
        <div className={`grid min-w-0 ${o.ask_first ? 'lg:col-span-3' : 'lg:col-span-6'}`}>
          <DueList
            title={t('money.overview.payNext', 'Bills to pay next')}
            all={{ href: '/money/bills', label: t('money.filter.allBills', 'All bills') }}
            empty={t('money.overview.payNothing', 'You have no bills to pay.')}
            rows={o.pay_next}
            base="/money/bills"
            testId="pay-next"
          />
        </div>
      )}
    </div>
  );
}

function Tile({ title, href, testId, children }: { title: string; href: string; testId: string; children: React.ReactNode }) {
  return (
    <Link href={href} data-slot="card" data-testid={testId} className={`${TILE} border-border bg-card text-card-foreground hover:border-input`}>
      <p className="m-0 text-sm text-muted-foreground">{title}</p>
      {children}
    </Link>
  );
}

/** A bar in parts, each as long as its share. The amounts are always written beside it. */
function Split({ parts }: { parts: { minor: number; fill: string }[] }) {
  // An overdrawn account has no share of a total.
  if (parts.some((p) => p.minor < 0) || parts.every((p) => p.minor === 0)) return null;
  return (
    <span className="my-2 flex h-3 gap-0.5" aria-hidden>
      {parts
        .filter((p) => p.minor > 0)
        .map((p) => (
          <span key={p.fill} className={`min-w-1.5 rounded-sm ${p.fill}`} style={{ flex: `${p.minor} 1 0%` }} />
        ))}
    </span>
  );
}

function OwedAmounts({ owed, currency }: { owed: Owed; currency: string }) {
  const t = useTranslation('admin');
  return (
    <>
      <Money minor={owed.total_minor} currency={currency} className={BIG} />
      <Split parts={[{ minor: owed.late_minor, fill: 'bg-destructive' }, { minor: owed.not_due_minor, fill: 'bg-primary' }]} />
      <p className="m-0 flex flex-wrap justify-between gap-x-4 text-sm">
        {owed.late_count > 0 ? (
          <span className="font-medium text-error-text">
            {t('money.overview.lateCount', '{count} late:', { count: owed.late_count })} <Money minor={owed.late_minor} currency={currency} />
          </span>
        ) : (
          <span className="text-muted-foreground">{t('money.overview.noneLate', 'Nothing late.')}</span>
        )}
        {owed.not_due_minor > 0 && (
          <span className="text-muted-foreground">
            {t('money.aged.notDue', 'Not due yet')} <Money minor={owed.not_due_minor} currency={currency} />
          </span>
        )}
      </p>
      {owed.credit_minor > 0 && (
        <p className="m-0 text-sm text-muted-foreground">
          {t('money.overview.paidAhead', 'Less {amount} paid ahead', { amount: inline(owed.credit_minor, currency) })}
        </p>
      )}
    </>
  );
}

function ThisMonth({ o }: { o: Overview }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const c = o.currency;
  const monthName = (day: string) => dates.calendarLabel(`${day}T12:00:00Z`, 'month');
  const now = monthName(o.this_month.from);
  const before = o.last_month && monthName(o.last_month.from);
  const profit = o.this_month.net_profit_minor;
  const more = o.last_month ? profit - o.last_month.net_profit_minor : 0;
  // The next day is in another month: this one is whole, like the one before.
  const over = new Date(Date.parse(`${o.this_month.to}T12:00:00Z`) + 86_400_000).getUTCDate() === 1;

  return (
    <Card className="gap-4 p-5 text-sm" data-testid="this-month">
      <h2 className="text-base font-semibold">
        {now ? t('money.overview.monthSoFar', '{month} so far', { month: now }) : t('money.overview.thisMonth', 'This month so far')}
      </h2>
      <div className="grid justify-items-start gap-2">
        <p className="m-0 text-muted-foreground">{profit >= 0 ? t('money.report.profit', 'Profit') : t('money.report.loss', 'Loss')}</p>
        <Money minor={Math.abs(profit)} currency={c} className={`text-3xl font-semibold whitespace-normal ${profit < 0 ? 'text-error-text' : ''}`} />
        {o.last_month && before && (
          <>
            <p className={`m-0 w-fit rounded-control px-3 py-1.5 font-medium ${more > 0 ? 'bg-primary-tint text-primary-tint-foreground' : 'bg-muted text-foreground'}`} data-testid="month-compared">
              {more > 0
                ? t('money.overview.moreThan', '{amount} more profit than all of {month}', { amount: inline(more, c), month: before })
                : more < 0
                  ? t('money.overview.lessThan', '{amount} less profit than all of {month}', { amount: inline(-more, c), month: before })
                  : t('money.overview.sameAs', 'The same profit as all of {month}', { month: before })}
            </p>
            {!over && (
              <p className="m-0 text-muted-foreground">{t('money.overview.partMonth', '{month} is a whole month. This one is not over yet.', { month: before })}</p>
            )}
          </>
        )}
      </div>
      <dl className="m-0 divide-y divide-divider border-y border-divider">
        <Figure label={t('money.report.income', 'Income')} minor={o.this_month.income_minor} currency={c} />
        <Figure label={t('money.report.costs', 'Costs')} minor={(o.this_month.cost_of_sales_minor ?? 0) + (o.this_month.running_costs_minor ?? 0)} currency={c} />
      </dl>
      <Link href="/money/reports" className="mt-auto flex min-h-11 items-center self-start font-medium text-link hover:underline">
        {t('money.overview.openReport', 'Open profit and loss')}
      </Link>
    </Card>
  );
}

function Figure({ label, minor, currency }: { label: string; minor: number; currency: string }) {
  return (
    <div className="flex flex-wrap items-baseline justify-between gap-x-4 py-3">
      <dt>{label}</dt>
      <dd className="m-0">
        <Money minor={minor} currency={currency} className="font-medium" />
      </dd>
    </div>
  );
}

/** "3 days", "3 أيام", with Western digits. */
function useDays(): (count: number) => string {
  const t = useTranslation('admin');
  const locale = useFormattingLocale() ?? 'en';
  return (count) =>
    count === 1
      ? t('money.overview.oneDay', '1 day')
      : count === 2
        ? t('money.overview.twoDays', '2 days')
        : new Intl.NumberFormat(locale, { style: 'unit', unit: 'day', unitDisplay: 'long', numberingSystem: 'latn' }).format(count);
}

function DueList({ title, all, empty, rows, base, testId }: { title: string; all: { href: string; label: string }; empty: string; rows: Due[]; base: string; testId: string }) {
  const t = useTranslation('admin');
  const days = useDays();
  const when = (in_days: number) =>
    in_days < 0
      ? t('money.overview.daysLate', '{days} late', { days: days(-in_days) })
      : in_days === 0
        ? t('money.overview.dueToday', 'Due today')
        : t('money.overview.dueIn', 'Due in {days}', { days: days(in_days) });

  return (
    <Card className="gap-0 p-5 text-sm" data-testid={testId}>
      <div className="flex flex-wrap items-center justify-between gap-x-4 border-b border-divider pb-2">
        <h2 className="text-base font-semibold">{title}</h2>
        <Link href={all.href} className="flex min-h-11 items-center font-medium text-link hover:underline">
          {all.label}
        </Link>
      </div>
      {rows.length === 0 ? (
        <p className="m-0 py-4 text-muted-foreground">{empty}</p>
      ) : (
        <ul className="m-0 list-none divide-y divide-divider p-0">
          {rows.map((row) => (
            <li key={row.id}>
              <Link
                href={`${base}/${row.id}`}
                className="-mx-2 flex min-h-14 flex-wrap items-center justify-between gap-x-4 gap-y-1.5 rounded-control px-2 py-3 hover:bg-muted/60 focus-visible:outline-2 focus-visible:outline-ring"
              >
                <span className="min-w-0 flex-1 basis-40">
                  <span className="block truncate font-medium">
                    <UserText>{row.contact_name}</UserText>
                  </span>
                  {row.number && (
                    <bdi dir="ltr" className="font-mono text-xs text-muted-foreground">
                      {row.number}
                    </bdi>
                  )}
                </span>
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                  {row.due_in_days !== null && <Badge variant={row.due_in_days < 0 ? 'destructive' : 'info'}>{when(row.due_in_days)}</Badge>}
                  <Money minor={row.owed_minor} currency={row.currency} className="font-medium" />
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
