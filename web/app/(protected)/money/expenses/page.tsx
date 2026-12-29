'use client';

/**
 * /money/expenses (WHIT-1318, design section 32 §11 A3b, `TplMoney`
 * Expenses, Q5): money staff spent for the business.
 *
 * - Expense claims: what members of staff paid themselves. Anyone with
 *   `expenses:submit` claims their own and sees them; people who read bills
 *   see everyone's, open each claim (it is a bill from that person) and,
 *   with `payments:write`, pay it back there.
 * - Petty cash: what is in the box, and Record a spend for anything paid from
 *   it. Topping it up is Move money from the bank (Payments).
 *
 * The main button is Claim an expense for someone who can claim, otherwise
 * Record a spend.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { CoversNote } from '@/components/money/covers-note';
import { ExpenseDialog } from '@/components/money/expense-dialog';
import { MoneyTabs } from '@/components/money/money-tabs';
import { InvoiceStatus } from '@/components/money/money-status';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { BILLS_READ, EXPENSES_SUBMIT, PAYMENTS_READ, PAYMENTS_WRITE, accountingApi, type Invoice } from '@/lib/accounting/api';

export default function ExpensesPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const workspaceCurrency = useWorkspaceCurrency();
  const { has, loading: accessLoading } = useCapabilities();
  const canClaim = !accessLoading && has(EXPENSES_SUBMIT);
  const seesAll = !accessLoading && has(BILLS_READ);
  const readsPayments = !accessLoading && has(PAYMENTS_READ);
  const claims = useFetch(() => (canClaim ? accountingApi.expenseClaims({ all: seesAll }) : Promise.resolve(null)), [canClaim, seesAll]);
  const box = useFetch(() => (readsPayments ? accountingApi.pettyCash() : Promise.resolve(null)), [readsPayments]);
  // One box for the company: someone who works with some branches doesn't see it.
  const seesBox = readsPayments && !box.forbidden;
  const [dialog, setDialog] = useState<'claim' | 'petty' | null>(null);

  if (!accessLoading && !canClaim && !seesAll && !readsPayments) {
    return <NoAccess area={t('money.expenses.area', 'expenses')} permission={EXPENSES_SUBMIT} />;
  }

  const currency = box.data?.currency ?? workspaceCurrency;
  const canSpend = has(PAYMENTS_WRITE);

  const columns: DataTableColumn<Invoice>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (row) =>
        row.number ? (
          <bdi dir="ltr" className="font-mono text-sm">
            {row.number}
          </bdi>
        ) : (
          <span className="text-muted-foreground">{t('money.invoice.noNumber', 'Draft')}</span>
        ),
    },
    ...(seesAll ? [{ id: 'who', phone: 'second' as const, header: t('money.column.who', 'Who'), cell: (row: Invoice) => <UserText>{row.contact_name ?? ''}</UserText> }] : []),
    { id: 'date', phone: seesAll ? undefined : 'second', header: t('money.column.date', 'Date'), cell: (row) => dates.date(row.issue_date) ?? '' },
    { id: 'total', phone: 'second-end', header: t('money.column.total', 'Total'), cell: (row) => <Money minor={row.total_minor} currency={row.currency} /> },
    {
      id: 'owed',
      phoneHide: (row) => row.due_minor <= 0 || row.status === 'draft',
      header: t('money.expenses.toPayBack', 'To pay back'),
      cell: (row) => (row.due_minor > 0 && row.status !== 'draft' ? <Money minor={row.due_minor} currency={row.currency} /> : null),
    },
    { id: 'state', header: '', phone: 'top-end', cell: (row) => <InvoiceStatus status={row.status} /> },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.expenses.description', 'What staff spent for the business: claims to pay back, and the petty cash box.')}
        action={
          canClaim ? (
            <div className="flex flex-wrap gap-2">
              {canSpend && seesBox && (
                <Button variant="outline" onClick={() => setDialog('petty')} data-testid="petty-new">
                  {t('money.expense.pettyTitle', 'Record a petty cash spend')}
                </Button>
              )}
              <Button onClick={() => setDialog('claim')} data-testid="claim-new">
                <Icon name="plus" />
                {t('money.expense.claimTitle', 'Claim an expense')}
              </Button>
            </div>
          ) : canSpend && seesBox ? (
            <Button onClick={() => setDialog('petty')} data-testid="petty-new">
              <Icon name="plus" />
              {t('money.expense.pettyTitle', 'Record a petty cash spend')}
            </Button>
          ) : undefined
        }
      />

      <MoneyTabs current="expenses" />

      {seesBox && box.data && (
        <section className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-5" data-testid="petty-cash">
          <div>
            <h2 className="font-semibold">{t('money.expenses.pettyCash', 'Petty cash')}</h2>
            <p className="text-sm text-muted-foreground">{t('money.expenses.pettyHint', 'Top it up with Move money from the bank, on Payments.')}</p>
          </div>
          <p className="text-sm">
            {t('money.expenses.inTheBox', 'In the box')} <Money minor={box.data.balance_minor} currency={box.data.currency} className="text-lg font-semibold" />
          </p>
        </section>
      )}

      {canClaim && (
        <section className="space-y-3">
          <h2 className="font-semibold">{seesAll ? t('money.expenses.claims', 'Expense claims') : t('money.expenses.myClaims', 'Your expense claims')}</h2>
          <CoversNote covers={claims.data?.covers} />
          {claims.error ? (
            <LoadProblem
              forbidden={claims.forbidden}
              message={t('money.error.claims', 'The expense claims could not be loaded.')}
              onRetry={claims.refetch}
              area={t('money.expenses.area', 'expenses')}
            />
          ) : (
            <DataTable
              columns={columns}
              data={claims.data ?? []}
              isLoading={claims.loading && claims.data === null}
              getRowId={(row) => String(row.id)}
              onRowClick={seesAll ? (row) => router.push(`/money/bills/${row.id}`) : undefined}
              emptyState={{
                title: t('money.expenses.empty', 'No expense claims yet'),
                description: t('money.expenses.emptyHint', 'Paid for something for work yourself? Claim it here and it is paid back to you.'),
              }}
            />
          )}
        </section>
      )}

      {dialog !== null && (
        <ExpenseDialog
          kind={dialog}
          currency={currency}
          onOpenChange={(open) => !open && setDialog(null)}
          onSave={async (body) => {
            if (dialog === 'claim') {
              await accountingApi.submitClaim(body);
              toast.addToast(t('money.expense.claimSent', 'Claim sent.'), 'success');
              claims.refetch();
            } else {
              await accountingApi.pettySpend(body);
              toast.addToast(t('money.expense.spendRecorded', 'Spend recorded.'), 'success');
              box.refetch();
            }
            setDialog(null);
          }}
        />
      )}
    </div>
  );
}
