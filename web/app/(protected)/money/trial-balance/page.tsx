'use client';

/**
 * /money/trial-balance (WHIT-1318, design section 32 §8): every account's
 * debits and credits for a date range, with what it held before and at the
 * end, and a plain line that says whether the books balance (the health
 * check). Each account opens its statement for the same dates.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Amount, Code, DateRange, accountName, thisMonth } from '@/components/money/ledger-bits';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_READ, accountingApi } from '@/lib/accounting/api';

export default function TrialBalancePage() {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const { has, loading: accessLoading } = useCapabilities();
  const [range, setRange] = useState(thisMonth);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const tb = useFetch(() => (allowed ? accountingApi.trialBalance(range) : Promise.resolve(null)), [allowed, range.from, range.to]);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.accounts.area', 'the accounts')} permission={ACCOUNTING_READ} />;
  }
  const data = tb.data;
  const rows = (data?.rows ?? []).filter(
    (r) => r.opening_debit_minor || r.opening_credit_minor || r.debit_minor || r.credit_minor || r.closing_debit_minor || r.closing_credit_minor
  );

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('money.title', 'Money'), href: '/money' },
              { label: t('money.tab.accounts', 'Accounts'), href: '/money/accounts' },
              { label: t('money.trialBalance.title', 'Trial balance') },
            ]}
          />
        }
        title={t('money.trialBalance.title', 'Trial balance')}
        description={t('money.trialBalance.description', 'Every account’s debits and credits for the dates you choose. When the two sides match, the books balance.')}
      />

      <DateRange from={range.from} to={range.to} onChange={setRange} />

      {data && (
        <Alert variant={data.balanced ? 'default' : 'destructive'} data-testid="tb-health">
          <AlertDescription>
            {data.balanced
              ? t('money.trialBalance.balanced', 'The books balance.')
              : t('money.trialBalance.unbalanced', 'The books don’t balance. Ask your accountant, or Whity support, before closing this month.')}
          </AlertDescription>
        </Alert>
      )}

      {tb.error ? (
        <LoadProblem forbidden={tb.forbidden} message={t('money.error.trialBalance', 'The trial balance could not be loaded.')} onRetry={tb.refetch} area={t('money.accounts.area', 'the accounts')} />
      ) : (
        data && (
          <div className="overflow-x-auto rounded-lg border border-border">
            <table className="w-full text-sm" data-testid="trial-balance">
              <thead className="bg-muted/50">
                <tr>
                  <th rowSpan={2} className="px-4 py-3 text-start font-medium">
                    {t('money.accounts.account', 'Account')}
                  </th>
                  <th colSpan={2} className="px-4 pt-3 text-center font-medium">
                    {t('money.trialBalance.before', 'Before')}
                  </th>
                  <th colSpan={2} className="px-4 pt-3 text-center font-medium">
                    {t('money.trialBalance.inRange', 'In these dates')}
                  </th>
                  <th colSpan={2} className="px-4 pt-3 text-center font-medium">
                    {t('money.trialBalance.atEnd', 'At the end')}
                  </th>
                </tr>
                <tr>
                  {[0, 1, 2].map((i) => (
                    <SidesHead key={i} />
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {rows.map((r) => (
                  <tr key={r.account_id} className="h-12">
                    <td className="px-4">
                      <Link href={`/money/accounts/${r.account_id}`} className="hover:underline">
                        <span className="me-2">
                          <Code>{r.code}</Code>
                        </span>
                        {accountName(r, language)}
                      </Link>
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.opening_debit_minor} currency={data.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.opening_credit_minor} currency={data.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.debit_minor} currency={data.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.credit_minor} currency={data.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.closing_debit_minor} currency={data.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Amount minor={r.closing_credit_minor} currency={data.currency} />
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot className="border-t border-border">
                <tr className="h-12 font-semibold">
                  <td className="px-4">{t('money.invoice.total', 'Total')}</td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.opening_debit_minor ?? 0} currency={data.currency} strong />
                  </td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.opening_credit_minor ?? 0} currency={data.currency} strong />
                  </td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.debit_minor} currency={data.currency} strong />
                  </td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.credit_minor} currency={data.currency} strong />
                  </td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.closing_debit_minor ?? 0} currency={data.currency} strong />
                  </td>
                  <td className="px-4 text-end">
                    <Amount minor={data.totals.closing_credit_minor ?? 0} currency={data.currency} strong />
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        )
      )}
    </div>
  );
}

function SidesHead() {
  const t = useTranslation('admin');
  return (
    <>
      <th className="px-4 pb-3 text-end text-sm font-normal text-muted-foreground">{t('money.journal.debit', 'Debit')}</th>
      <th className="px-4 pb-3 text-end text-sm font-normal text-muted-foreground">{t('money.journal.credit', 'Credit')}</th>
    </>
  );
}
