'use client';

/**
 * Money's dialogs (WHIT-1318, design section 32 §5.2-§5.4):
 *
 * - Record a payment received: the customer, how much, the day, how it came
 *   (cash, bank transfer, CliQ, card, cheque) and, for a cheque, its number,
 *   bank and date. Opened from an invoice it settles that invoice; anything
 *   more stays as the customer's credit. It posts at once, so it says so.
 * - Settle an invoice with what a payment has left (customer credit).
 * - Deposit a waiting cheque, or record that it bounced (with the bank's fee).
 *   A bounce reopens the invoices it paid and can't be undone, so it asks.
 * - Move money between the workspace's own cash and bank accounts.
 * - Credit an invoice: all that is left, or chosen lines and quantities, with
 *   a reason. A credit note is issued at once and never changes.
 */

import { useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePaymentMethodLabel } from '@/components/money/money-status';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import {
  PAYMENT_METHODS,
  accountingApi,
  idempotencyKey,
  isoDay,
  moneyAccounts,
  today,
  type Invoice,
  type Payment,
  type PaymentMethod,
  type Side,
} from '@/lib/accounting/api';

function useBusy() {
  const accountingErrorText = useAccountingErrorText();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };
  return { busy, problem, setProblem, run };
}

function Problem({ text }: { text: string | null }) {
  if (text === null) return null;
  return (
    <Alert variant="destructive">
      <AlertDescription>{text}</AlertDescription>
    </Alert>
  );
}

/**
 * Money going out of the workspace's cash or bank (WHIT-1537): when the
 * amount is more than the books show there, say so, and what it would leave.
 * It warns and never blocks: the money may have come from a till or an
 * account the books don't hold yet. A cheque that waits takes nothing today,
 * so it gets no warning; nor does a reader who can't see the overview.
 */
export function useMoneyOutWarning(
  enabled: boolean
): (method: PaymentMethod, minor: number | null, currency: string, chequeWaits?: boolean) => { kind: 'cash' | 'bank'; leftMinor: number; currency: string } | null {
  const overview = useFetch(() => (enabled ? accountingApi.overview().catch(() => null) : Promise.resolve(null)), [enabled]);
  return (method, minor, currency, chequeWaits = false) => {
    const o = overview.data;
    if (!o?.money || minor === null || minor <= 0 || o.currency !== currency) return null;
    if (method === 'whity_pay' || (method === 'cheque' && chequeWaits)) return null;
    const kind = method === 'cash' ? 'cash' : 'bank';
    const have = kind === 'cash' ? o.money.cash_minor : o.money.bank_minor;
    if (minor <= have) return null;
    return { kind, leftMinor: have - minor, currency };
  };
}

export function MoneyOutWarning({ warning }: { warning: { kind: 'cash' | 'bank'; leftMinor: number; currency: string } | null }) {
  const t = useTranslation('admin');
  if (warning === null) return null;
  return (
    <Alert variant="warning" data-testid="money-out-warning">
      <AlertDescription>
        {warning.kind === 'cash'
          ? t('money.pay.cashShort', 'This is more than the books show in cash. Cash would be at')
          : t('money.pay.bankShort', 'This is more than the books show in the bank. The bank would be at')}{' '}
        <Money minor={warning.leftMinor} currency={warning.currency} />
        {'. '}
        {t('money.pay.shortStill', 'You can still record it; check that the money really came from there.')}
      </AlertDescription>
    </Alert>
  );
}

/** Record money a customer paid; from an invoice it settles that invoice first. */
export function RecordPaymentDialog({
  currency,
  invoice,
  customerId,
  side = 'sale',
  onOpenChange,
  onRecorded,
}: {
  currency: string;
  /** Money received from a customer (default) or paid to a supplier. */
  side?: Side;
  /** The invoice it settles; its customer and what it still owes fill the form. */
  invoice?: Invoice;
  /** Start on one customer (from a contact's page). */
  customerId?: number;
  onOpenChange: (open: boolean) => void;
  onRecorded: (payment: Payment) => void;
}) {
  const t = useTranslation('admin');
  const methodLabel = usePaymentMethodLabel();
  const paying = side === 'purchase';
  const fixedCustomer = invoice?.contact_id ?? customerId;
  const customers = useFetch(
    () => (fixedCustomer === undefined ? contactsApi.list({ kind: paying ? 'supplier' : 'customer', perPage: 200 }) : Promise.resolve(null)),
    [fixedCustomer, paying]
  );
  const [customer, setCustomer] = useState(fixedCustomer !== undefined ? String(fixedCustomer) : '');
  const [amount, setAmount] = useState(invoice ? toDecimalString(invoice.due_minor, invoice.currency) : '');
  // Someone who works with some branches says which invoice is paid: the payment goes with its branch.
  const open = useFetch(
    () => (invoice || customer === '' ? Promise.resolve(null) : (paying ? accountingApi.bills : accountingApi.invoices)({ contactId: Number(customer) }).catch(() => null)),
    [invoice, customer, paying]
  );
  const mustSettle = open.data?.covers !== undefined;
  const toSettle = (open.data ?? []).filter((i) => i.due_minor > 0 && (i.status === 'issued' || i.status === 'partly_paid'));
  const [settles, setSettles] = useState<number | null>(null);
  const [paidOn, setPaidOn] = useState(today());
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [reference, setReference] = useState('');
  const [chequeNumber, setChequeNumber] = useState('');
  const [chequeBank, setChequeBank] = useState('');
  const [chequeDue, setChequeDue] = useState<string | null>(null);
  const [key] = useState(idempotencyKey);
  const { busy, problem, setProblem, run } = useBusy();
  const chosen = invoice ?? toSettle.find((i) => i.id === settles);
  const money = chosen?.currency ?? currency;
  const moneyOut = useMoneyOutWarning(paying);
  const amountMinor = (() => {
    try {
      return amount.trim() === '' ? null : parseMoney(amount, money);
    } catch {
      return null;
    }
  })();
  const outWarning = paying ? moneyOut(method, amountMinor, money, method === 'cheque' && chequeDue !== null && chequeDue > paidOn) : null;

  const record = () =>
    run(async () => {
      if (customer === '') {
        setProblem(paying ? t('money.form.noSupplier', 'Choose the supplier.') : t('money.pay.noCustomer', 'Choose the customer.'));
        return;
      }
      if (mustSettle && !chosen) {
        setProblem(paying ? t('money.pay.noBill', 'Choose the bill this pays.') : t('money.pay.noInvoice', 'Choose the invoice this pays.'));
        return;
      }
      let minor: number;
      try {
        minor = parseMoney(amount, money);
      } catch {
        setProblem(t('money.pay.badAmount', 'The amount doesn’t look right.'));
        return;
      }
      if (minor <= 0) {
        setProblem(t('money.pay.zero', 'The amount is more than 0.'));
        return;
      }
      if (method === 'cheque' && chequeNumber.trim() === '') {
        setProblem(t('money.pay.noChequeNumber', 'Give the cheque’s number.'));
        return;
      }
      const payment = await (paying ? accountingApi.pay : accountingApi.receive)({
        contact_id: Number(customer),
        paid_on: paidOn,
        amount_minor: minor,
        method,
        ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        ...(method === 'cheque'
          ? {
              cheque_number: chequeNumber.trim(),
              ...(chequeBank.trim() !== '' ? { cheque_bank: chequeBank.trim() } : {}),
              ...(chequeDue ? { cheque_due_on: chequeDue } : {}),
            }
          : {}),
        ...(chosen ? { invoice_id: chosen.id } : {}),
        idempotency_key: key,
      });
      onRecorded(payment);
    });

  const list = customers.data?.data ?? [];

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="payment-record-dialog">
        <DialogHeader>
          <DialogTitle>{paying ? t('money.payOut.title', 'Pay a supplier') : t('money.pay.title', 'Record a payment received')}</DialogTitle>
          <DialogDescription>
            {paying
              ? invoice
                ? t('money.payOut.hintBill', 'It pays bill {number} from {supplier}. It goes into the books at once.', {
                    number: invoice.number ?? '',
                    supplier: invoice.contact_name ?? '',
                  })
                : t('money.payOut.hint', 'It goes into the books at once: you owe the supplier less.')
              : invoice
              ? t('money.pay.hintInvoice', 'It settles invoice {number}; anything more stays as {customer}’s credit. It goes into the books at once.', {
                  number: invoice.number ?? '',
                  customer: invoice.contact_name ?? '',
                })
              : t('money.pay.hint', 'It goes into the books at once. Settle invoices with it now or later; what is left stays as the customer’s credit.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          {fixedCustomer === undefined && (
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="payment-customer">
                {paying ? t('money.form.supplier', 'Supplier') : t('money.form.customer', 'Customer')}
              </label>
              <Select
                value={customer}
                onValueChange={(v) => {
                  setCustomer(v);
                  setSettles(null);
                }}
              >
                <SelectTrigger id="payment-customer" data-testid="payment-customer" className="w-full">
                  <SelectValue placeholder={paying ? t('money.form.chooseSupplier', 'Choose a supplier') : t('money.form.chooseCustomer', 'Choose a customer')} />
                </SelectTrigger>
                <SelectContent>
                  {list.map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          {mustSettle && (
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="payment-settles">
                {paying ? t('money.pay.forBill', 'Bill it pays') : t('money.pay.forInvoice', 'Invoice it pays')}
              </label>
              {toSettle.length === 0 ? (
                <p id="payment-settles" className="text-sm text-muted-foreground">
                  {paying ? t('money.pay.nothingOwedBill', 'Your branches owe this supplier nothing.') : t('money.pay.nothingOwed', 'This customer owes your branches nothing.')}
                </p>
              ) : (
                <Select
                  value={settles === null ? '' : String(settles)}
                  onValueChange={(v) => {
                    const picked = toSettle.find((i) => i.id === Number(v));
                    setSettles(Number(v));
                    if (picked) setAmount(toDecimalString(picked.due_minor, picked.currency));
                  }}
                >
                  <SelectTrigger id="payment-settles" data-testid="payment-settles" className="w-full">
                    <SelectValue placeholder={paying ? t('money.pay.chooseBill', 'Choose a bill') : t('money.pay.chooseInvoice', 'Choose an invoice')} />
                  </SelectTrigger>
                  <SelectContent>
                    {toSettle.map((i) => (
                      <SelectItem key={i.id} value={String(i.id)}>
                        <bdi dir="ltr">{i.number ?? i.id}</bdi> <Money minor={i.due_minor} currency={i.currency} />
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </div>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="payment-amount">
                {t('money.pay.amount', 'Amount')}
              </label>
              <MoneyInput id="payment-amount" currency={money} value={amount} onValueChange={setAmount} data-testid="payment-amount" />
            </div>
            <DatePicker label={t('money.pay.paidOn', 'Paid on')} value={paidOn} onChange={(d) => setPaidOn(d ? isoDay(d) : today())} />
          </div>
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="payment-method">
              {t('money.pay.method', 'How it was paid')}
            </label>
            <Select value={method} onValueChange={(v) => setMethod(v as PaymentMethod)}>
              <SelectTrigger id="payment-method" data-testid="payment-method" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {PAYMENT_METHODS.filter((m) => m !== 'whity_pay').map((m) => (
                  <SelectItem key={m} value={m}>
                    {methodLabel(m)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          {method === 'cheque' && (
            <div className="grid gap-4 sm:grid-cols-3">
              <Input
                id="payment-cheque-number"
                dir="ltr"
                label={t('money.pay.chequeNumber', 'Cheque number')}
                value={chequeNumber}
                onChange={(e) => setChequeNumber(e.target.value)}
              />
              <Input
                id="payment-cheque-bank"
                dir="auto"
                label={t('money.pay.chequeBank', 'Bank')}
                value={chequeBank}
                onChange={(e) => setChequeBank(e.target.value)}
              />
              <DatePicker
                label={t('money.pay.chequeDue', 'Cheque date')}
                value={chequeDue ?? undefined}
                onChange={(d) => setChequeDue(d ? isoDay(d) : null)}
                helperText={
                  paying
                    ? t('money.payOut.chequeDueHint', 'A later date waits in Cheques we wrote until it clears.')
                    : t('money.pay.chequeDueHint', 'A later date waits in Cheques to collect.')
                }
              />
            </div>
          )}
          <Input
            id="payment-reference"
            dir="auto"
            label={t('money.pay.reference', 'Reference (optional)')}
            value={reference}
            onChange={(e) => setReference(e.target.value)}
          />
        </div>
        <MoneyOutWarning warning={outWarning} />
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void record()} loading={busy} data-testid="payment-record-confirm">
            {t('money.pay.record', 'Record payment')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Settle one of the customer's open invoices with what a payment has left. */
export function AllocateDialog({
  payment,
  onOpenChange,
  onDone,
}: {
  payment: Payment;
  onOpenChange: (open: boolean) => void;
  onDone: (payment: Payment) => void;
}) {
  const t = useTranslation('admin');
  const open = useFetch(
    () =>
      payment.contact_id
        ? accountingApi.invoices({
            contactId: payment.contact_id,
            kind: 'sale',
            limit: 200,
          })
        : Promise.resolve([]),
    [payment.contact_id]
  );
  const candidates = (open.data ?? []).filter(
    (i) => (i.status === 'issued' || i.status === 'partly_paid') && i.due_minor > 0 && i.currency === payment.currency
  );
  const [invoiceId, setInvoiceId] = useState('');
  const { busy, problem, setProblem, run } = useBusy();

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="payment-allocate-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.allocate.title', 'Settle an invoice')}</DialogTitle>
          <DialogDescription>
            {t('money.allocate.hint', 'Uses what this payment has left, up to what the invoice still owes.')}{' '}
            <Money minor={payment.unallocated_minor} currency={payment.currency} />
          </DialogDescription>
        </DialogHeader>
        {open.data !== null && candidates.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('money.allocate.none', 'This customer has no invoices waiting for payment.')}</p>
        ) : (
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="allocate-invoice">
              {t('money.allocate.invoice', 'Invoice')}
            </label>
            <Select value={invoiceId} onValueChange={setInvoiceId}>
              <SelectTrigger id="allocate-invoice" className="w-full">
                <SelectValue placeholder={t('money.allocate.choose', 'Choose an invoice')} />
              </SelectTrigger>
              <SelectContent>
                {candidates.map((i) => (
                  <SelectItem key={i.id} value={String(i.id)}>
                    {i.number} · {toDecimalString(i.due_minor, i.currency)} {i.currency}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            disabled={invoiceId === ''}
            loading={busy}
            onClick={() =>
              void run(async () => {
                if (invoiceId === '') {
                  setProblem(t('money.allocate.choose', 'Choose an invoice'));
                  return;
                }
                onDone(await accountingApi.allocate(payment.id, Number(invoiceId)));
              })
            }
          >
            {t('money.allocate.confirm', 'Settle it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Deposit a waiting cheque at the bank. */
export function DepositDialog({
  payment,
  onOpenChange,
  onDone,
}: {
  payment: Payment;
  onOpenChange: (open: boolean) => void;
  onDone: (payment: Payment) => void;
}) {
  const t = useTranslation('admin');
  const [on, setOn] = useState(today());
  const { busy, problem, run } = useBusy();
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="cheque-deposit-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.deposit.title', 'Deposit the cheque')}</DialogTitle>
          <DialogDescription>{t('money.deposit.hint', 'It moves from Cheques to collect to the bank.')}</DialogDescription>
        </DialogHeader>
        <DatePicker label={t('money.deposit.on', 'Deposited on')} value={on} onChange={(d) => setOn(d ? isoDay(d) : today())} />
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void run(async () => onDone(await accountingApi.deposit(payment.id, on)))} data-testid="cheque-deposit-confirm">
            {t('money.deposit.confirm', 'Deposit')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Record that a cheque bounced: can't be undone, so the dialog says what it changes. */
export function BounceDialog({
  payment,
  onOpenChange,
  onDone,
}: {
  payment: Payment;
  onOpenChange: (open: boolean) => void;
  onDone: (payment: Payment) => void;
}) {
  const t = useTranslation('admin');
  const [on, setOn] = useState(today());
  const [fee, setFee] = useState('');
  const [note, setNote] = useState('');
  const { busy, problem, setProblem, run } = useBusy();
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="cheque-bounce-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.bounce.title', 'The cheque bounced')}</DialogTitle>
          <DialogDescription>
            {t(
              'money.bounce.hint',
              'The payment is reversed and the invoices it paid are open again. This can’t be undone; record a new payment when the customer pays.'
            )}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          <DatePicker label={t('money.bounce.on', 'Bounced on')} value={on} onChange={(d) => setOn(d ? isoDay(d) : today())} />
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="bounce-fee">
              {t('money.bounce.fee', 'Bank’s fee (optional)')}
            </label>
            <MoneyInput id="bounce-fee" currency={payment.currency} value={fee} onValueChange={setFee} />
          </div>
        </div>
        <div className="space-y-1.5">
          <label className="text-sm font-medium" htmlFor="bounce-note">
            {t('money.bounce.note', 'Note')}
          </label>
          <Textarea id="bounce-note" dir="auto" rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
        </div>
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            variant="destructive"
            loading={busy}
            data-testid="cheque-bounce-confirm"
            onClick={() =>
              void run(async () => {
                let feeMinor = 0;
                if (fee.trim() !== '') {
                  try {
                    feeMinor = parseMoney(fee, payment.currency);
                  } catch {
                    setProblem(t('money.pay.badAmount', 'The amount doesn’t look right.'));
                    return;
                  }
                }
                onDone(
                  await accountingApi.bounce(payment.id, {
                    bounced_on: on,
                    ...(feeMinor > 0 ? { fee_minor: feeMinor } : {}),
                    ...(note.trim() ? { note: note.trim() } : {}),
                  })
                );
              })
            }
          >
            {t('money.bounce.confirm', 'Record the bounce')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Move money between the workspace's own cash and bank accounts. */
export function TransferDialog({
  currency,
  onOpenChange,
  onDone,
}: {
  currency: string;
  onOpenChange: (open: boolean) => void;
  onDone: (payment: Payment) => void;
}) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const accounts = useFetch(() => accountingApi.accounts(), []);
  const places = moneyAccounts(accounts.data ?? []);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [amount, setAmount] = useState('');
  const [on, setOn] = useState(today());
  const [reference, setReference] = useState('');
  const [key] = useState(idempotencyKey);
  const { busy, problem, setProblem, run } = useBusy();
  const name = (id: number) => {
    const a = places.find((x) => x.id === id);
    return a ? `${(language && a.names?.[language]) || a.name} (${a.code})` : '';
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="transfer-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.transfer.title', 'Move money')}</DialogTitle>
          <DialogDescription>
            {t('money.transfer.hint', 'Between your own cash and bank accounts, such as taking the day’s cash to the bank.')}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          {(['from', 'to'] as const).map((side) => (
            <div className="space-y-1.5" key={side}>
              <label className="text-sm font-medium" htmlFor={`transfer-${side}`}>
                {side === 'from' ? t('money.transfer.from', 'From') : t('money.transfer.to', 'To')}
              </label>
              <Select value={side === 'from' ? from : to} onValueChange={side === 'from' ? setFrom : setTo}>
                <SelectTrigger id={`transfer-${side}`} className="w-full">
                  <SelectValue placeholder={t('money.transfer.choose', 'Choose an account')} />
                </SelectTrigger>
                <SelectContent>
                  {places.map((a) => (
                    <SelectItem key={a.id} value={String(a.id)}>
                      {name(a.id)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          ))}
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="transfer-amount">
              {t('money.pay.amount', 'Amount')}
            </label>
            <MoneyInput id="transfer-amount" currency={currency} value={amount} onValueChange={setAmount} />
          </div>
          <DatePicker label={t('money.transfer.on', 'On')} value={on} onChange={(d) => setOn(d ? isoDay(d) : today())} />
        </div>
        <Input
          id="transfer-reference"
          dir="auto"
          label={t('money.pay.reference', 'Reference (optional)')}
          value={reference}
          onChange={(e) => setReference(e.target.value)}
        />
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            data-testid="transfer-confirm"
            onClick={() =>
              void run(async () => {
                if (from === '' || to === '' || from === to) {
                  setProblem(t('money.transfer.twoAccounts', 'Choose two different accounts.'));
                  return;
                }
                let minor: number;
                try {
                  minor = parseMoney(amount, currency);
                } catch {
                  setProblem(t('money.pay.badAmount', 'The amount doesn’t look right.'));
                  return;
                }
                onDone(
                  await accountingApi.transfer({
                    from_account_id: Number(from),
                    to_account_id: Number(to),
                    amount_minor: minor,
                    paid_on: on,
                    ...(reference.trim() ? { reference: reference.trim() } : {}),
                    idempotency_key: key,
                  })
                );
              })
            }
          >
            {t('money.transfer.confirm', 'Move it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Credit an issued invoice: everything left, or chosen lines. */
export function CreditNoteDialog({
  invoice,
  side = 'sale',
  onOpenChange,
  onDone,
}: {
  invoice: Invoice;
  /** A credit note to a customer (default) or a credit from a supplier. */
  side?: Side;
  onOpenChange: (open: boolean) => void;
  onDone: (credit: Invoice) => void;
}) {
  const t = useTranslation('admin');
  const [whole, setWhole] = useState<'all' | 'lines'>('all');
  const [quantities, setQuantities] = useState<Record<number, string>>({});
  const [reason, setReason] = useState('');
  const [key] = useState(idempotencyKey);
  const { busy, problem, setProblem, run } = useBusy();
  const lines = (invoice.lines ?? []).filter((l) => !l.credits_line_id);

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="credit-note-dialog">
        <DialogHeader>
          <DialogTitle>{side === 'purchase' ? t('money.credit.billTitle', 'Record a supplier credit') : t('money.credit.title', 'Credit this invoice')}</DialogTitle>
          <DialogDescription>
            {side === 'purchase'
              ? t('money.credit.billHint', 'For goods returned or a price the supplier lowered. It goes into the books at once and lowers what you owe on this bill.')
              : t(
              'money.credit.hint',
              'A credit note is issued at once with its own number and can’t be changed. It settles what the invoice still owes; anything more becomes the customer’s credit.'
            )}
          </DialogDescription>
        </DialogHeader>
        <RadioGroup value={whole} onValueChange={(v) => setWhole(v as 'all' | 'lines')} className="space-y-2">
          <label className="flex items-center gap-2 text-sm">
            <RadioGroupItem value="all" />
            {t('money.credit.all', 'Everything not credited yet')}
          </label>
          <label className="flex items-center gap-2 text-sm">
            <RadioGroupItem value="lines" />
            {t('money.credit.some', 'Only some lines')}
          </label>
        </RadioGroup>
        {whole === 'lines' && (
          <ul className="space-y-2">
            {lines.map((l) => (
              <li key={l.id} className="grid grid-cols-[minmax(0,1fr)_7rem] items-end gap-3">
                <span className="text-sm">{l.description}</span>
                <Input
                  id={`credit-line-${l.id}`}
                  dir="ltr"
                  inputMode="decimal"
                  label={t('money.credit.quantity', 'Quantity')}
                  placeholder="0"
                  value={quantities[l.id] ?? ''}
                  onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))}
                />
              </li>
            ))}
          </ul>
        )}
        <div className="space-y-1.5">
          <label className="text-sm font-medium" htmlFor="credit-reason">
            {t('money.credit.reason', 'Why')}
          </label>
          <Textarea id="credit-reason" dir="auto" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
        </div>
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            data-testid="credit-note-confirm"
            onClick={() =>
              void run(async () => {
                const chosen = Object.entries(quantities)
                  .filter(([, q]) => q.trim() !== '' && Number(q) > 0)
                  .map(([id, q]) => ({
                    line_id: Number(id),
                    quantity: q.trim(),
                  }));
                if (whole === 'lines' && chosen.length === 0) {
                  setProblem(t('money.credit.noLines', 'Give a quantity on at least one line.'));
                  return;
                }
                onDone(
                  await (side === 'purchase' ? accountingApi.creditBill : accountingApi.creditInvoice)(invoice.id, {
                    ...(whole === 'lines' ? { lines: chosen } : {}),
                    ...(reason.trim() ? { reason: reason.trim() } : {}),
                    idempotency_key: key,
                  })
                );
              })
            }
          >
            {t('money.credit.confirm', 'Issue the credit note')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Pay a staff member back for an expense claim (it is a bill from them). */
export function ReimburseDialog({ claim, onOpenChange, onDone }: { claim: Invoice; onOpenChange: (open: boolean) => void; onDone: (payment: Payment) => void }) {
  const t = useTranslation('admin');
  const methodLabel = usePaymentMethodLabel();
  const [method, setMethod] = useState<PaymentMethod>('bank_transfer');
  const [on, setOn] = useState(today());
  const [reference, setReference] = useState('');
  const { busy, problem, run } = useBusy();
  const outWarning = useMoneyOutWarning(true)(method, claim.due_minor, claim.currency);
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="reimburse-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.reimburse.title', 'Pay back {name}', { name: claim.contact_name ?? '' })}</DialogTitle>
          <DialogDescription>
            {t('money.reimburse.hint', 'Pays what the claim is still owed:')} <Money minor={claim.due_minor} currency={claim.currency} />
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="reimburse-method">
              {t('money.pay.method', 'How it was paid')}
            </label>
            <Select value={method} onValueChange={(v) => setMethod(v as PaymentMethod)}>
              <SelectTrigger id="reimburse-method" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {(['bank_transfer', 'cash', 'cliq', 'other'] as PaymentMethod[]).map((m) => (
                  <SelectItem key={m} value={m}>
                    {methodLabel(m)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <DatePicker label={t('money.pay.paidOn', 'Paid on')} value={on} onChange={(d) => setOn(d ? isoDay(d) : today())} />
        </div>
        <Input id="reimburse-reference" dir="auto" label={t('money.pay.reference', 'Reference (optional)')} value={reference} onChange={(e) => setReference(e.target.value)} />
        <MoneyOutWarning warning={outWarning} />
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            data-testid="reimburse-confirm"
            onClick={() =>
              void run(async () => onDone(await accountingApi.reimburse(claim.id, { method, paid_on: on, ...(reference.trim() ? { reference: reference.trim() } : {}) })))
            }
          >
            {t('money.reimburse.confirm', 'Pay back')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
