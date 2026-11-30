'use client';

/**
 * /money (WHIT-1318, design section 32 §11 A5, `TplMoney` Overview and
 * `TmMoneyMobile` "at a glance"): what is in the bank and in cash, what
 * customers owe (and how much is late), what you owe suppliers, the sales
 * tax on the books, this month's profit, and money in and out over six
 * months. Each tile opens the screen behind it. Someone whose role does not
 * read the books lands on the first Money tab they may open instead.
 */

import { useEffect } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { MoneyTabs, useFirstMoneyTab } from '@/components/money/money-tabs';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_READ, accountingApi, type Overview } from '@/lib/accounting/api';

export default function MoneyPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has, loading } = useCapabilities();
  const { href } = useFirstMoneyTab();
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
      <AdminHeader title={t('money.title', 'Money')} description={t('money.overview.description', 'Where your money is today, what is owed both ways, and how this month is going.')} />
      <MoneyTabs current="overview" />
      {overview.error ? (
        <LoadProblem forbidden={overview.forbidden} message={t('money.error.overview', 'The overview could not be loaded.')} onRetry={overview.refetch} area={t('money.area', 'money')} />
      ) : (
        overview.data && <OverviewBody o={overview.data} />
      )}
    </div>
  );
}

function OverviewBody({ o }: { o: Overview }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const c = o.currency;
  const money = o.money.cash_minor + o.money.bank_minor;
  const peak = Math.max(1, ...o.cash_flow.map((m) => Math.max(m.in_minor, m.out_minor)));
  const late = (count: number, minor: number) =>
    count > 0 ? (
      <p className="text-sm text-destructive">
        {t('money.overview.lateCount', '{count} late:', { count })} <Money minor={minor} currency={c} />
      </p>
    ) : (
      <p className="text-sm text-muted-foreground">{t('money.overview.noneLate', 'Nothing late.')}</p>
    );

  return (
    <div className="space-y-6" data-testid="money-overview">
      <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Tile title={t('money.overview.money', 'In the bank and cash')} href="/money/accounts" testId="tile-money">
          <Money minor={money} currency={c} className="text-2xl font-semibold" />
          <p className="text-sm text-muted-foreground">
            {t('money.overview.bank', 'Bank')} <Money minor={o.money.bank_minor} currency={c} /> · {t('money.method.cash', 'Cash')}{' '}
            <Money minor={o.money.cash_minor} currency={c} />
          </p>
          {o.money.cheques_to_collect_minor !== 0 && (
            <p className="text-sm text-muted-foreground">
              {t('money.payments.filter.cheques', 'Cheques to collect')} <Money minor={o.money.cheques_to_collect_minor} currency={c} />
            </p>
          )}
        </Tile>
        <Tile title={t('money.overview.toCollect', 'Customers owe you')} href="/money/invoices" testId="tile-collect">
          <Money minor={o.to_collect.total_minor} currency={c} className="text-2xl font-semibold" />
          {late(o.to_collect.late_count, o.to_collect.late_minor)}
        </Tile>
        <Tile title={t('money.overview.toPay', 'You owe suppliers')} href="/money/bills" testId="tile-pay">
          <Money minor={o.to_pay.total_minor} currency={c} className="text-2xl font-semibold" />
          {late(o.to_pay.late_count, o.to_pay.late_minor)}
        </Tile>
        <Tile title={t('money.overview.salesTax', 'Sales tax on the books')} href="/money/reports" testId="tile-tax">
          <Money minor={o.sales_tax.due_minor} currency={c} className="text-2xl font-semibold" />
          <p className="text-sm text-muted-foreground">{t('money.overview.salesTaxHint', 'Collected on sales, less what you can reclaim.')}</p>
        </Tile>
      </section>

      <section className="space-y-3 rounded-lg border border-border p-5" data-testid="this-month">
        <h2 className="font-semibold">{t('money.overview.thisMonth', 'This month so far')}</h2>
        <dl className="grid gap-3 sm:grid-cols-3">
          <Figure label={t('money.report.income', 'Income')} minor={o.this_month.income_minor} currency={c} />
          <Figure label={t('money.report.costs', 'Costs')} minor={(o.this_month.cost_of_sales_minor ?? 0) + (o.this_month.running_costs_minor ?? 0)} currency={c} />
          <Figure
            label={o.this_month.net_profit_minor >= 0 ? t('money.report.profit', 'Profit') : t('money.report.loss', 'Loss')}
            minor={Math.abs(o.this_month.net_profit_minor)}
            currency={c}
            strong
          />
        </dl>
        <Link href="/money/reports" className="text-sm text-primary hover:underline">
          {t('money.overview.openReport', 'Open profit and loss')}
        </Link>
      </section>

      <section className="space-y-3 rounded-lg border border-border p-5" data-testid="cash-chart">
        <h2 className="font-semibold">{t('money.overview.inOut', 'Money in and out')}</h2>
        <ul className="space-y-3">
          {o.cash_flow.map((m) => (
            <li key={m.month} className="grid grid-cols-[5rem_minmax(0,1fr)] items-center gap-3 text-sm">
              <span className="text-muted-foreground">{dates.calendarLabel(`${m.from}T12:00:00Z`, 'month') ?? ''}</span>
              <span className="space-y-1">
                <Bar share={m.in_minor / peak} fill="bg-primary" label={t('money.overview.in', 'In')} minor={m.in_minor} currency={c} />
                <Bar share={m.out_minor / peak} fill="bg-muted-foreground" label={t('money.overview.out', 'Out')} minor={m.out_minor} currency={c} />
              </span>
            </li>
          ))}
        </ul>
      </section>
    </div>
  );
}

function Tile({ title, href, testId, children }: { title: string; href: string; testId: string; children: React.ReactNode }) {
  return (
    <Link href={href} data-testid={testId} className="block space-y-1 rounded-lg border border-border p-5 hover:bg-muted/40 focus-visible:outline-2 focus-visible:outline-ring">
      <p className="text-sm text-muted-foreground">{title}</p>
      {children}
    </Link>
  );
}

function Figure({ label, minor, currency, strong = false }: { label: string; minor: number; currency: string; strong?: boolean }) {
  return (
    <div>
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd>
        <Money minor={minor} currency={currency} className={strong ? 'text-lg font-semibold' : 'text-lg'} />
      </dd>
    </div>
  );
}

/** One bar: its length is its share of the six months' largest, the amount written beside it. */
function Bar({ share, fill, label, minor, currency }: { share: number; fill: string; label: string; minor: number; currency: string }) {
  return (
    <span className="flex items-center gap-2">
      <span className="h-3 min-w-0 flex-1 rounded-full bg-muted" aria-hidden>
        <span className={`block h-3 rounded-full ${fill}`} style={{ width: `${Math.round(Math.max(0, Math.min(1, share)) * 100)}%` }} />
      </span>
      <span className="w-40 shrink-0 text-end">
        <span className="me-1 text-muted-foreground">{label}</span>
        <Money minor={minor} currency={currency} />
      </span>
    </span>
  );
}
