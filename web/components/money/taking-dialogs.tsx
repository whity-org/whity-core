'use client';

/**
 * The dialogs of a payment a customer makes (WHIT-1518, design section 45 §7):
 * ask for one, take reserved money or mark cash as paid, refund, and say what
 * became of a refund the provider never confirmed. A refund is a person's
 * press and asks first; the same press sent twice is the same refund.
 */

import { useState } from 'react';
import Link from 'next/link';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { idempotencyKey } from '@/lib/accounting/api';
import { TakingRequestError, takingsApi, type TakingDetail, type TakingRefund } from '@/lib/payments/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { MoneyInput } from '@whity/ui/money/money-input';
import { moneyText, parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import { CASH, useTakingWords } from './taking-words';

const NOBODY = 'none';

/** Amounts and their currency stay left to right inside an Arabic sentence. */
export const isolated = (minor: number, currency: string): string => `⁦${moneyText(minor, currency)}⁩`;

function minorOf(text: string, currency: string): number | null {
  try {
    const minor = parseMoney(text, currency);
    return minor > 0 ? minor : null;
  } catch {
    return null;
  }
}

function Problem({ text }: { text: string | null }) {
  return text === null ? null : (
    <Alert variant="destructive">
      <AlertDescription>{text}</AlertDescription>
    </Alert>
  );
}

function AmountField({ id, currency, value, onChange, disabled }: { id: string; currency: string; value: string; onChange: (v: string) => void; disabled?: boolean }) {
  const t = useTranslation('admin');
  return (
    <div className="space-y-1.5">
      <label className="text-sm font-medium" htmlFor={id}>
        {t('money.pay.amount', 'Amount')}
      </label>
      <MoneyInput id={id} currency={currency} value={value} onValueChange={onChange} disabled={disabled} data-testid={id} />
    </div>
  );
}

/** Ask a customer for money, with a way of paying that is turned on. */
export function TakePaymentDialog({
  currency,
  canSet,
  onOpenChange,
  onMade,
}: {
  currency: string;
  canSet: boolean;
  onOpenChange: (open: boolean) => void;
  onMade: (taking: TakingDetail) => void;
}) {
  const t = useTranslation('admin');
  const words = useTakingWords();
  const gateways = useFetch(() => takingsApi.gateways(), []);
  const customers = useFetch(() => contactsApi.list({ kind: 'customer', perPage: 200 }), []);
  const usable = (gateways.data ?? []).filter((g) => g.enabled && g.ready && (g.can.currencies === null || g.can.currencies.includes(currency)));
  const [chosen, setChosen] = useState('');
  const gateway = usable.find((g) => g.key === chosen) ?? usable[0];
  const [customer, setCustomer] = useState(NOBODY);
  const [amount, setAmount] = useState('');
  const [about, setAbout] = useState('');
  const [capture, setCapture] = useState<'now' | 'later'>('now');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const make = async () => {
    const minor = minorOf(amount, currency);
    if (minor === null) {
      setProblem(t('takings.badAmount', 'Give an amount above 0.'));
      return;
    }
    if (!gateway) return;
    setBusy(true);
    setProblem(null);
    try {
      onMade(
        await takingsApi.create({
          gateway: gateway.key,
          amount_minor: minor,
          currency,
          capture: gateway.can.holds ? capture : 'now',
          ...(about.trim() !== '' ? { description: about.trim() } : {}),
          ...(customer !== NOBODY ? { contact_id: Number(customer) } : {}),
        })
      );
    } catch (e) {
      setProblem(words.errorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="taking-dialog">
        <DialogHeader>
          <DialogTitle>{t('takings.take', 'Take a payment')}</DialogTitle>
          <DialogDescription>{t('takings.takeHint', 'You get a link to send to the customer, or a note to collect cash.')}</DialogDescription>
        </DialogHeader>
        {gateways.error ? (
          <Problem text={t('takings.gatewaysFailed', 'The ways of paying could not be loaded. Close this and try again.')} />
        ) : gateways.data !== null && usable.length === 0 ? (
          <p className="text-sm text-muted-foreground" data-testid="taking-no-gateway">
            {t('takings.noGateway', 'No way of paying is turned on for {currency}.', { currency })}{' '}
            {canSet ? (
              <Link href="/money/settings" className="text-link hover:underline">
                {t('takings.openSettings', 'Open Money settings')}
              </Link>
            ) : (
              t('takings.askOwner', 'Ask someone who can change the Money settings.')
            )}
          </p>
        ) : (
          <div className="space-y-4">
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="taking-gateway">
                {t('takings.how', 'How they pay')}
              </label>
              <Select value={gateway?.key ?? ''} onValueChange={setChosen}>
                <SelectTrigger id="taking-gateway" data-testid="taking-gateway" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {usable.map((g) => (
                    <SelectItem key={g.key} value={g.key}>
                      {words.gateway(g.label)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <AmountField id="taking-amount" currency={currency} value={amount} onChange={setAmount} />
            <div className="space-y-1.5">
              <label className="text-sm font-medium" htmlFor="taking-customer">
                {t('takings.customer', 'Customer (optional)')}
              </label>
              <Select value={customer} onValueChange={setCustomer}>
                <SelectTrigger id="taking-customer" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={NOBODY}>{t('takings.noCustomer', 'No one in particular')}</SelectItem>
                  {(customers.data?.data ?? []).map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <Input
              id="taking-about"
              dir="auto"
              maxLength={200}
              label={t('takings.about', 'What it is for (the customer reads this)')}
              value={about}
              onChange={(e) => setAbout(e.target.value)}
            />
            {gateway?.can.holds && (
              <RadioGroup value={capture} onValueChange={(v) => setCapture(v as 'now' | 'later')} aria-label={t('takings.when', 'When the money is taken')} className="gap-3">
                <label className="flex items-start gap-3 text-sm">
                  <RadioGroupItem value="now" className="mt-0.5" />
                  {t('takings.now', 'Take it when they pay')}
                </label>
                <label className="flex items-start gap-3 text-sm">
                  <RadioGroupItem value="later" className="mt-0.5" data-testid="taking-later" />
                  {gateway.can.hold_days === null
                    ? t('takings.later', 'Reserve it, and take it later')
                    : t('takings.laterDays', 'Reserve it, and take it within {days} days', { days: gateway.can.hold_days })}
                </label>
              </RadioGroup>
            )}
          </div>
        )}
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          {gateway && (
            <Button onClick={() => void make()} loading={busy} data-testid="taking-make">
              {gateway.key === CASH ? t('takings.makeCash', 'Add cash to collect') : t('takings.make', 'Get the link')}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Take reserved money, or mark cash as paid; part of it when the gateway can. */
export function CaptureDialog({ taking, onOpenChange, onDone }: { taking: TakingDetail; onOpenChange: (open: boolean) => void; onDone: (taking: TakingDetail) => void }) {
  const t = useTranslation('admin');
  const words = useTakingWords();
  const cash = taking.gateway === CASH;
  const [amount, setAmount] = useState(toDecimalString(taking.amount_minor, taking.currency));
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const take = async () => {
    const minor = taking.can.capture_part ? minorOf(amount, taking.currency) : taking.amount_minor;
    if (minor === null || minor > taking.amount_minor) {
      setProblem(t('takings.captureAmount', 'Give an amount up to {amount}.', { amount: isolated(taking.amount_minor, taking.currency) }));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      onDone(await takingsApi.capture(taking.id, minor === taking.amount_minor ? null : minor));
    } catch (e) {
      setProblem(words.errorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="taking-capture-dialog">
        <DialogHeader>
          <DialogTitle>{cash ? t('takings.markPaid', 'Mark as paid') : t('takings.capture', 'Take the money')}</DialogTitle>
          <DialogDescription>
            {cash
              ? t('takings.markPaidHint', 'Once you have the cash. You can’t undo this; a refund is recorded instead.')
              : t('takings.captureHint', 'The customer is charged now. What you don’t take is let go, and you can’t take it later.')}
          </DialogDescription>
        </DialogHeader>
        {taking.can.capture_part ? (
          <AmountField id="taking-capture-amount" currency={taking.currency} value={amount} onChange={setAmount} />
        ) : (
          <p>{isolated(taking.amount_minor, taking.currency)}</p>
        )}
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void take()} loading={busy} data-testid="taking-capture-confirm">
            {cash ? t('takings.markPaid', 'Mark as paid') : t('takings.capture', 'Take the money')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

const AT_PROVIDER = ['refund_outside', 'refund_failed', 'no_gateway'];

/** Refund some or all of it; or record one made at the provider. */
export function RefundDialog({ taking, onOpenChange, onDone }: { taking: TakingDetail; onOpenChange: (open: boolean) => void; onDone: (taking: TakingDetail) => void }) {
  const t = useTranslation('admin');
  const words = useTakingWords();
  const left = taking.can.refund_minor;
  const [outside, setOutside] = useState(!taking.can.refund_here);
  const [offerOutside, setOfferOutside] = useState(false);
  const [amount, setAmount] = useState(toDecimalString(left, taking.currency));
  const [reason, setReason] = useState('');
  // One key per refund: sent again after a lost answer, it is still the same refund.
  const [key, setKey] = useState(idempotencyKey);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const part = outside || taking.can.refund_part;

  const refund = async () => {
    const minor = part ? minorOf(amount, taking.currency) : left;
    if (minor === null || minor > left) {
      setProblem(t('takings.refundAmount', 'Give an amount up to {amount}.', { amount: isolated(left, taking.currency) }));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      onDone(
        await takingsApi.refund(taking.id, {
          request_key: key,
          amount_minor: minor,
          ...(reason.trim() !== '' ? { reason: reason.trim() } : {}),
          ...(outside ? { outside: true } : {}),
        })
      );
    } catch (e) {
      setProblem(words.errorText(e));
      if (e instanceof TakingRequestError && e.code !== null && AT_PROVIDER.includes(e.code)) {
        // Refused for good, so the next press is a new refund.
        setKey(idempotencyKey());
        setOfferOutside(!outside);
      }
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="taking-refund-dialog">
        <DialogHeader>
          <DialogTitle>{outside ? t('takings.recordRefund', 'Record a refund') : t('takings.refundTitle', 'Refund this payment?')}</DialogTitle>
          <DialogDescription>
            {outside
              ? t('takings.recordRefundHint', 'Refund it at your provider first. This only records it here.')
              : taking.gateway === CASH
                ? t('takings.refundCashHint', 'Give the customer the cash, then record it here. You can’t undo this.')
                : t('takings.refundHint', 'The money goes back the way it came. You can’t undo this.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <AmountField id="taking-refund-amount" currency={taking.currency} value={part ? amount : toDecimalString(left, taking.currency)} onChange={setAmount} disabled={!part} />
          <Input
            id="taking-refund-reason"
            dir="auto"
            maxLength={200}
            label={t('takings.reason', 'Reason (optional)')}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
          />
        </div>
        <Problem text={problem} />
        {offerOutside && (
          <Button
            variant="outline"
            onClick={() => {
              setOutside(true);
              setOfferOutside(false);
              setProblem(null);
            }}
            data-testid="taking-refund-outside"
          >
            {t('takings.refundedThere', 'I refunded it at the provider')}
          </Button>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button variant={outside ? 'default' : 'destructive'} onClick={() => void refund()} loading={busy} data-testid="taking-refund-confirm">
            {outside ? t('takings.recordRefund', 'Record a refund') : t('takings.refund', 'Refund')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Say whether a refund the provider never confirmed happened. */
export function SettleRefundDialog({
  taking,
  refund,
  onOpenChange,
  onDone,
}: {
  taking: TakingDetail;
  refund: TakingRefund;
  onOpenChange: (open: boolean) => void;
  onDone: (taking: TakingDetail) => void;
}) {
  const t = useTranslation('admin');
  const words = useTakingWords();
  const [busy, setBusy] = useState<boolean | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  const settle = async (happened: boolean) => {
    setBusy(happened);
    setProblem(null);
    try {
      onDone(await takingsApi.settleRefund(taking.id, refund.id, happened));
    } catch (e) {
      setProblem(words.errorText(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="taking-settle-dialog">
        <DialogHeader>
          <DialogTitle>{t('takings.settleTitle', 'Did the refund of {amount} happen?', { amount: isolated(refund.amount_minor, taking.currency) })}</DialogTitle>
          <DialogDescription>
            {t('takings.settleHint', 'The provider hasn’t confirmed it, and {product} asks again by itself for a day. Look at the payment there before you answer.')}
          </DialogDescription>
        </DialogHeader>
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" onClick={() => void settle(false)} loading={busy === false} disabled={busy !== null} data-testid="taking-settle-no">
            {t('takings.settleNo', 'No, it didn’t')}
          </Button>
          <Button onClick={() => void settle(true)} loading={busy === true} disabled={busy !== null} data-testid="taking-settle-yes">
            {t('takings.settleYes', 'Yes, it was refunded')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
