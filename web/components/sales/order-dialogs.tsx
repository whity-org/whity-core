'use client';

/**
 * A sales order's actions (WHIT-1584):
 *
 * - Deliver: each line still to deliver starts at what is left; change it to
 *   what goes now, or clear it. A note and the day it went. Makes a delivery
 *   note (DN-0001); goods leave the place the order ships from.
 * - Invoice: each line starts at what is ready to bill: for goods, what is
 *   delivered and not yet invoiced; for the rest, what is not yet invoiced.
 *   Makes a draft invoice to check and issue in Money.
 * - Cancel: only while nothing is delivered or invoiced; what it held is
 *   released. It can't be undone, so it asks, with an optional reason.
 *
 * More than is left is refused by the server (`over_delivery`,
 * `over_invoice`); its sentence is shown as it is.
 */

import { useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { quantityText } from '@/lib/inventory/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { useSalesRefusal } from '@/components/sales/use-sales-refusal';
import {
  lineReadyToInvoice,
  lineToDeliver,
  onceKey,
  quantityLeft,
  salesOrdersApi,
  type OrderLineQuantity,
  type SalesDelivery,
  type SalesOrder,
  type SalesOrderLine,
} from '@/lib/sales/api';

function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/** A quantity a person typed, with Arabic digits and separators read as Western. */
function cleanQuantity(text: string): string {
  return text
    .trim()
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/٫/g, '.');
}

type Translate = ReturnType<typeof useTranslation>;

/** The quantities to send, or the sentence that says which line to fix. */
function quantities(lines: SalesOrderLine[], amounts: Record<number, string>, t: Translate): { lines: OrderLineQuantity[] } | { problem: string } {
  const out: OrderLineQuantity[] = [];
  for (const line of lines) {
    const q = cleanQuantity(amounts[line.id] ?? '');
    if (q === '' || Number(q) === 0) continue;
    if (!/^\d+(\.\d+)?$/.test(q)) {
      return { problem: t('sales.order.badQuantity', '{line}: the quantity is a number, 0 or more.', { line: line.description }) };
    }
    out.push({ line_id: line.id, quantity: q });
  }
  if (out.length === 0) {
    return { problem: t('sales.order.nothingChosen', 'Give a quantity on at least one line.') };
  }
  return { lines: out };
}

function QuantityRows({
  lines,
  amounts,
  setAmounts,
  detail,
  idPrefix,
}: {
  lines: SalesOrderLine[];
  amounts: Record<number, string>;
  setAmounts: (next: Record<number, string>) => void;
  detail: (line: SalesOrderLine) => string;
  idPrefix: string;
}) {
  const t = useTranslation('admin');
  return (
    <ul className="divide-y divide-border rounded-md border border-border">
      {lines.map((line) => (
        <li key={line.id} className="flex min-h-12 items-center gap-3 px-3 py-2">
          <div className="min-w-0 flex-1">
            <UserText className="block truncate text-sm font-medium">{line.description}</UserText>
            <div className="text-xs text-muted-foreground">{detail(line)}</div>
          </div>
          <div className="w-32">
            <Input
              id={`${idPrefix}-${line.id}`}
              dir="ltr"
              inputMode="decimal"
              className="font-mono"
              aria-label={
                line.unit
                  ? t('sales.order.quantityNowIn', 'Now, in {unit}: {line}', { unit: line.unit, line: line.description })
                  : t('sales.order.quantityNow', 'Now: {line}', { line: line.description })
              }
              placeholder={line.unit ?? undefined}
              value={amounts[line.id] ?? ''}
              onChange={(e) => setAmounts({ ...amounts, [line.id]: e.target.value })}
            />
          </div>
        </li>
      ))}
    </ul>
  );
}

export function DeliverDialog({
  order,
  onOpenChange,
  onDone,
}: {
  order: SalesOrder;
  onOpenChange: (open: boolean) => void;
  onDone: (delivery: SalesDelivery) => void;
}) {
  const t = useTranslation('admin');
  const refused = useSalesRefusal();
  const lines = order.lines.filter((l) => l.needs_delivery && Number(lineToDeliver(l)) > 0);
  const [amounts, setAmounts] = useState<Record<number, string>>(() => Object.fromEntries(lines.map((l) => [l.id, quantityText(lineToDeliver(l))])));
  const [note, setNote] = useState('');
  const [day, setDay] = useState<string | null>(null);
  const [key] = useState(onceKey);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const built = quantities(lines, amounts, t);
    if ('problem' in built) {
      setProblem(built.problem);
      return;
    }
    setSaving(true);
    setProblem(null);
    try {
      const result = await salesOrdersApi.deliver(
        order.id,
        { lines: built.lines, ...(note.trim() !== '' ? { note: note.trim() } : {}), ...(day ? { delivered_on: day } : {}) },
        key
      );
      onDone(result.delivery);
    } catch (error) {
      setProblem(refused(error));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-xl" data-testid="order-deliver-form">
        <DialogHeader>
          <DialogTitle>{t('sales.order.deliverTitle', 'Deliver {number}', { number: order.number })}</DialogTitle>
          <DialogDescription>
            <UserText>{order.contact_name}</UserText>.{' '}
            {order.location_name
              ? t('sales.order.deliverFrom', 'Each line starts at what is left to deliver. Change it to what goes now; it leaves {place}.', { place: order.location_name })
              : t('sales.order.deliverHint', 'Each line starts at what is left to deliver. Change it to what goes now, or clear it.')}
          </DialogDescription>
        </DialogHeader>
        <QuantityRows
          lines={lines}
          amounts={amounts}
          setAmounts={setAmounts}
          idPrefix="order-deliver"
          detail={(l) =>
            t('sales.order.orderedDelivered', 'Ordered {ordered}, delivered {delivered}', {
              ordered: `${quantityText(l.quantity)}${l.unit ? ` ${l.unit}` : ''}`,
              delivered: quantityText(l.delivered),
            })
          }
        />
        <div className="grid gap-3 sm:grid-cols-2">
          <DatePicker
            label={t('sales.order.deliveredOn', 'Delivered on')}
            value={day ?? undefined}
            onChange={(d) => setDay(d ? isoDay(d) : null)}
            helperText={day === null ? t('sales.order.form.orderDateDefault', 'Today when left empty.') : undefined}
          />
          <div className="flex flex-col gap-1">
            <label htmlFor="order-deliver-note" className="text-xs font-semibold text-foreground">
              {t('sales.order.deliveryNote', 'A note on the delivery')}
            </label>
            <Textarea id="order-deliver-note" dir="auto" rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
          </div>
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button type="button" loading={saving} onClick={() => void save()} data-testid="order-deliver-save">
            {t('sales.order.deliver', 'Deliver')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function InvoiceDialog({
  order,
  onOpenChange,
  onDone,
}: {
  order: SalesOrder;
  onOpenChange: (open: boolean) => void;
  onDone: (invoice: { id: number; number?: string | null }) => void;
}) {
  const t = useTranslation('admin');
  const refused = useSalesRefusal();
  const lines = order.lines.filter((l) => Number(l.to_invoice ?? quantityLeft(l.quantity, l.invoiced)) > 0);
  const [amounts, setAmounts] = useState<Record<number, string>>(() =>
    Object.fromEntries(lines.map((l) => [l.id, Number(lineReadyToInvoice(l)) > 0 ? quantityText(lineReadyToInvoice(l)) : '']))
  );
  const [key] = useState(onceKey);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const built = quantities(lines, amounts, t);
    if ('problem' in built) {
      setProblem(built.problem);
      return;
    }
    setSaving(true);
    setProblem(null);
    try {
      const result = await salesOrdersApi.invoice(order.id, { lines: built.lines }, key);
      onDone(result.invoice);
    } catch (error) {
      setProblem(refused(error));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-xl" data-testid="order-invoice-form">
        <DialogHeader>
          <DialogTitle>{t('sales.order.invoiceTitle', 'Invoice {number}', { number: order.number })}</DialogTitle>
          <DialogDescription>
            {t('sales.order.invoiceHint', 'Each line starts at what is ready to bill: goods delivered and not yet invoiced, and the rest not yet invoiced. It makes a draft invoice for you to check and issue.')}
          </DialogDescription>
        </DialogHeader>
        <QuantityRows
          lines={lines}
          amounts={amounts}
          setAmounts={setAmounts}
          idPrefix="order-invoice"
          detail={(l) =>
            l.needs_delivery
              ? t('sales.order.orderedDeliveredInvoiced', 'Ordered {ordered}, delivered {delivered}, invoiced {invoiced}', {
                  ordered: `${quantityText(l.quantity)}${l.unit ? ` ${l.unit}` : ''}`,
                  delivered: quantityText(l.delivered),
                  invoiced: quantityText(l.invoiced),
                })
              : t('sales.order.orderedInvoiced', 'Ordered {ordered}, invoiced {invoiced}', {
                  ordered: `${quantityText(l.quantity)}${l.unit ? ` ${l.unit}` : ''}`,
                  invoiced: quantityText(l.invoiced),
                })
          }
        />
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button type="button" loading={saving} onClick={() => void save()} data-testid="order-invoice-save">
            {t('sales.order.makeInvoice', 'Make draft invoice')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function CancelOrderDialog({ order, onOpenChange, onDone }: { order: SalesOrder; onOpenChange: (open: boolean) => void; onDone: () => void }) {
  const t = useTranslation('admin');
  const refused = useSalesRefusal();
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    setSaving(true);
    setProblem(null);
    try {
      await salesOrdersApi.cancel(order.id, reason);
      onDone();
    } catch (error) {
      setProblem(refused(error));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg" data-testid="order-cancel-form">
        <DialogHeader>
          <DialogTitle>{t('sales.order.cancelTitle', 'Cancel {number}?', { number: order.number })}</DialogTitle>
          <DialogDescription>
            {order.location_name
              ? t('sales.order.cancelHintPlace', 'What it holds at {place} is released. It stays in the list as cancelled. This can’t be undone.', {
                  place: order.location_name,
                })
              : t('sales.order.cancelHint', 'It stays in the list as cancelled. This can’t be undone.')}
          </DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-1">
          <label htmlFor="order-cancel-reason" className="text-xs font-semibold text-foreground">
            {t('sales.order.cancelReason', 'Why (optional)')}
          </label>
          <Textarea id="order-cancel-reason" dir="auto" rows={2} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} />
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
            {t('sales.order.keep', 'Keep the order')}
          </Button>
          <Button type="button" variant="destructive" loading={saving} onClick={() => void save()} data-testid="order-cancel-confirm">
            {t('sales.order.cancel', 'Cancel order')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
