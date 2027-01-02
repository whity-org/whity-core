'use client';

/**
 * Make invoice from a booking (WHIT-1449, design section 39 §9.3, AP.26,
 * MO.1): a draft invoice for the booking's services at the prices it kept,
 * made once. An applied deposit is recorded as its payment and settles it
 * when the invoice is issued, so the invoice shows it as paid.
 *
 * Shown on a booking that is going ahead, to someone with `invoices:write`.
 * Pressing it again finds the same invoice; nothing is made twice.
 */

import Link from 'next/link';
import { useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { useToast } from '@/lib/toast-context';
import { CalendarRequestError, calendarApi, type CalendarBooking, type CalendarBookingInvoiceMade, type CalendarBookingInvoiceRequest } from '@/lib/calendar/api';
import { SamePersonDialog, offeredContacts, type LikelyContact } from './same-person-dialog';
import { useCalendarWords } from './use-calendar-words';

type Invoice = NonNullable<CalendarBooking['invoice']>;

export function InvoiceSection({ booking, canInvoice }: { booking: CalendarBooking; canInvoice: boolean }) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const { addToast } = useToast();
  const [made, setMade] = useState<{ bookingId: number; invoice: Invoice } | null>(null);
  const [busy, setBusy] = useState(false);
  const [like, setLike] = useState<LikelyContact[] | null>(null);
  const invoice = made !== null && made.bookingId === booking.id ? made.invoice : (booking.invoice ?? null);
  if (booking.status !== 'confirmed' || (!canInvoice && invoice === null)) return null;

  const status: Record<string, string> = {
    draft: t('invoice.draft', 'Draft'),
    waiting_approval: t('invoice.waiting', 'Waiting for approval'),
    issued: t('invoice.issued', 'Issued'),
    partly_paid: t('invoice.partlyPaid', 'Partly paid'),
    paid: t('invoice.paid', 'Paid'),
  };

  const make = async (who: CalendarBookingInvoiceRequest = {}) => {
    setBusy(true);
    try {
      const result: CalendarBookingInvoiceMade = await calendarApi.makeInvoice(booking.id, who);
      setLike(null);
      setMade({ bookingId: booking.id, invoice: result.invoice as Invoice });
      const message: Record<string, string> = {
        on_invoice: t('invoice.madeDepositPaid', 'Invoice ready. The deposit is on it as paid.'),
        when_issued: t('invoice.madeDepositWhenIssued', 'Invoice drafted. The deposit is recorded and counts as paid when you issue it.'),
        credit: t('invoice.madeDepositCredit', 'Invoice ready. The deposit is more than it owes, so the rest is the customer’s credit.'),
        not_yet: t('invoice.madeDepositNotYet', 'Invoice drafted. The deposit counts toward it once they come.'),
        none: t('invoice.made', 'Invoice drafted.'),
      };
      addToast(result.repeated && result.deposit === 'none' ? t('invoice.already', 'This booking already has its invoice.') : message[result.deposit] ?? message.none, 'success');
    } catch (error) {
      const offered = offeredContacts(error);
      if (offered !== null) {
        setLike(offered);
        return;
      }
      setLike(null);
      // Each refusal says what to do next; the calendar's own 409 means a taken time, not this.
      const why: Record<string, string> = {
        other_currency: t(
          'invoice.otherCurrency',
          'This booking isn’t in your books’ currency. Invoices in other currencies come later, so make this one by hand.'
        ),
        no_customer: t('invoice.noCustomer', 'Link this booking to a customer first, then make its invoice.'),
        not_customer: t('invoice.notCustomer', 'Mark this contact as a customer on their contact page first.'),
        not_invoiceable: t('invoice.notInvoiceable', 'Only a booking that is going ahead or happened can be invoiced.'),
        no_price: t('invoice.noPrice', 'This service has no price, so its invoice can’t be made from the booking.'),
        invoice_cancelled: t('invoice.cancelled', 'The invoice made for this booking was cancelled. Make a new one by hand.'),
      };
      const code = error instanceof CalendarRequestError ? error.code : null;
      addToast(
        code !== null && why[code]
          ? why[code]
          : error instanceof CalendarRequestError && error.status === 403
            ? words.errorText(error, '')
            : t('invoice.error', 'The invoice couldn’t be made. Try again.'),
        'error'
      );
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="space-y-2 rounded-card border border-border px-4 py-3" data-testid="booking-invoice">
      <div className="flex flex-wrap items-center gap-2">
        <h3 className="m-0 min-w-0 flex-1 text-sm font-semibold text-heading">{t('invoice.title', 'Invoice')}</h3>
        {invoice !== null && (
          <>
            {invoice.number && (
              <span className="font-mono text-sm text-foreground" dir="ltr">
                {invoice.number}
              </span>
            )}
            <Badge variant={invoice.status === 'paid' ? 'success' : 'outline'} data-testid="booking-invoice-state">
              {status[invoice.status] ?? invoice.status}
            </Badge>
          </>
        )}
      </div>
      <p className="m-0 text-sm text-muted-foreground">
        {invoice === null
          ? t('invoice.hint', 'A draft invoice for this booking’s services at its prices. A deposit they paid counts as paid on it.')
          : t('invoice.madeHint', 'It stays a draft until someone issues it. A deposit they paid counts as paid on it once it’s issued.')}
      </p>
      <div className="flex flex-wrap gap-2">
        {/* WHIT-1536: the invoice it made is one press away, draft or not. */}
        {invoice !== null && invoice.id > 0 && (
          <Button asChild variant="outline" size="sm">
            <Link href={`/money/invoices/${invoice.id}`} data-testid="booking-open-invoice">
              {t('invoice.open', 'Open invoice')}
            </Link>
          </Button>
        )}
        {/* Again only when a deposit they paid may not be on it yet; pressing twice changes nothing. */}
        {canInvoice && (invoice === null || booking.deposit?.state === 'applied') && (
          <Button variant="outline" size="sm" loading={busy} onClick={() => void make()} data-testid="booking-make-invoice">
            {invoice === null ? t('invoice.make', 'Make invoice') : t('invoice.update', 'Count the deposit on the invoice')}
          </Button>
        )}
      </div>
      <SamePersonDialog name={booking.customer.name ?? ''} contacts={like} busy={busy} onAnswer={(who) => void make(who)} onClose={() => setLike(null)} />
    </section>
  );
}
