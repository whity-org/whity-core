'use client';

/**
 * /money/payments (WHIT-1318, design section 32 §5.4, `TplMoney` Payments):
 * money received, money paid out and moves between the workspace's own
 * accounts, newest first, each with its number, who, how, the amount in its
 * own currency, and what is still the customer's credit. Cheques waiting to
 * be collected have their own filter. Record payment is the main button;
 * Move money is beside it for people who can see the accounts.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { CoversNote } from '@/components/money/covers-note';
import { MoneyTabs } from '@/components/money/money-tabs';
import { PaymentStatus, usePaymentMethodLabel } from '@/components/money/money-status';
import { RecordPaymentDialog, TransferDialog } from '@/components/money/payment-dialogs';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_READ, BILLS_READ, PAYMENTS_READ, PAYMENTS_WRITE, accountingApi, type Payment } from '@/lib/accounting/api';

type Show = 'all' | 'in' | 'out' | 'transfer' | 'cheques';

export default function PaymentsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const currency = useWorkspaceCurrency();
  const methodLabel = usePaymentMethodLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [show, setShow] = useState<Show>('all');
  const [q, setQ] = useState('');
  const [recording, setRecording] = useState(false);
  const [moving, setMoving] = useState(false);
  const [payingOut, setPayingOut] = useState(false);
  const query = q.trim().length >= 2 ? q.trim() : '';
  const allowed = !accessLoading && has(PAYMENTS_READ);
  const payments = useFetch(
    () =>
      !allowed
        ? Promise.resolve(null)
        : accountingApi.payments({
            direction: show === 'in' || show === 'out' || show === 'transfer' ? show : null,
            chequeStatus: show === 'cheques' ? 'waiting' : null,
            q: query || undefined,
          }),
    [allowed, show, query]
  );

  if (!accessLoading && !has(PAYMENTS_READ)) {
    return <NoAccess area={t('money.payments.area', 'payments')} permission={PAYMENTS_READ} />;
  }

  const columns: DataTableColumn<Payment>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (row) => (
        <bdi dir="ltr" className="font-mono text-sm">
          {row.number}
        </bdi>
      ),
    },
    {
      id: 'who',
      phone: 'second',
      header: t('money.column.who', 'Who'),
      cell: (row) =>
        row.direction === 'transfer' ? (
          <span className="text-muted-foreground">{t('money.payment.ownAccounts', 'Your own accounts')}</span>
        ) : (
          <UserText>{row.contact_name ?? ''}</UserText>
        ),
    },
    {
      id: 'date',
      header: t('money.column.date', 'Date'),
      cell: (row) => dates.date(row.paid_on) ?? '',
    },
    {
      id: 'method',
      header: t('money.column.how', 'How'),
      cell: (row) => methodLabel(row.method),
    },
    {
      id: 'amount',
      phone: 'second-end',
      header: t('money.column.amount', 'Amount'),
      cell: (row) => <Money minor={row.direction === 'out' ? -row.amount_minor : row.amount_minor} currency={row.currency} />,
    },
    { id: 'state', header: '', phone: 'top-end', cell: (row) => <PaymentStatus payment={row} /> },
  ];

  const filters: { id: Show; label: string }[] = [
    { id: 'all', label: t('money.payments.filter.all', 'All payments') },
    { id: 'in', label: t('money.payments.filter.in', 'Money received') },
    { id: 'out', label: t('money.payments.filter.out', 'Money paid out') },
    {
      id: 'transfer',
      label: t('money.payments.filter.transfer', 'Moves between accounts'),
    },
    {
      id: 'cheques',
      label: t('money.payments.filter.cheques', 'Cheques to collect'),
    },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.payments.description', 'Money in and out: record what customers paid, collect cheques, and move cash to the bank.')}
        action={
          has(PAYMENTS_WRITE) ? (
            <div className="flex flex-wrap gap-2">
              {has(ACCOUNTING_READ) && !payments.data?.covers && (
                <Button variant="outline" onClick={() => setMoving(true)} data-testid="transfer-new">
                  {t('money.transfer.title', 'Move money')}
                </Button>
              )}
              {has(BILLS_READ) && (
                <Button variant="outline" onClick={() => setPayingOut(true)} data-testid="payment-out-new">
                  {t('money.payOut.title', 'Pay a supplier')}
                </Button>
              )}
              <Button onClick={() => setRecording(true)} data-testid="payment-new">
                <Icon name="plus" />
                {t('money.pay.record', 'Record payment')}
              </Button>
            </div>
          ) : undefined
        }
      />

      <MoneyTabs current="payments" />
      <CoversNote covers={payments.data?.covers} />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="payment-filter" className="text-sm font-medium">
            {t('money.filter.show', 'Show')}
          </label>
          <Select value={show} onValueChange={(v) => setShow(v as Show)}>
            <SelectTrigger id="payment-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {filters.map((f) => (
                <SelectItem key={f.id} value={f.id}>
                  {f.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="w-full sm:w-72">
          <Input
            id="payment-search"
            dir="auto"
            label={t('money.filter.find', 'Find')}
            placeholder={t('money.filter.findPayment', 'Number, reference or name')}
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
        </div>
      </div>

      {payments.error ? (
        <LoadProblem
          forbidden={payments.forbidden}
          message={t('money.error.payments', 'The payments could not be loaded.')}
          onRetry={payments.refetch}
          area={t('money.payments.area', 'payments')}
        />
      ) : (
        <DataTable
          columns={columns}
          data={payments.data ?? []}
          isLoading={payments.loading && payments.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/money/payments/${row.id}`)}
          emptyState={{
            title: show === 'all' && query === '' ? t('money.payments.empty', 'No payments yet') : t('money.payments.emptyFiltered', 'No payments like that'),
            description: t('money.payments.emptyHint', 'Record a payment when a customer pays, by cash, transfer, card or cheque.'),
          }}
        />
      )}

      {payingOut && (
        <RecordPaymentDialog
          currency={currency}
          side="purchase"
          onOpenChange={setPayingOut}
          onRecorded={(payment) => {
            setPayingOut(false);
            toast.addToast(t('money.pay.recorded', 'Payment recorded.'), 'success');
            router.push(`/money/payments/${payment.id}`);
          }}
        />
      )}
      {recording && (
        <RecordPaymentDialog
          currency={currency}
          onOpenChange={setRecording}
          onRecorded={(payment) => {
            setRecording(false);
            toast.addToast(t('money.pay.recorded', 'Payment recorded.'), 'success');
            router.push(`/money/payments/${payment.id}`);
          }}
        />
      )}
      {moving && (
        <TransferDialog
          currency={currency}
          onOpenChange={setMoving}
          onDone={() => {
            setMoving(false);
            toast.addToast(t('money.transfer.done', 'Moved.'), 'success');
            payments.refetch();
          }}
        />
      )}
    </div>
  );
}
