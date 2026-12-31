'use client';

/**
 * A deal's quotes and invoices (design section 42 §6.4, §7.4, CR.13-CR.14):
 *
 * - Quotes: the deal's quotes with their state and total; New quote starts one
 *   for the deal's customer and puts it on the deal; Put an existing quote on
 *   it picks one of the customer's.
 * - Invoices: the deal's own and those made from its quotes, with what is
 *   paid; Put an invoice on it picks one of the customer's.
 * - The banner: when the customer accepted one of the deal's quotes, or a
 *   phase of its proposal, and the
 *   deal is still open, "Quote accepted: mark as won?" with Mark won and Not
 *   yet. Never automatic (Q4).
 *
 * - Sales orders (WHIT-1584): the deal's orders with their state, total and
 *   how much is delivered; New sales order starts one for the deal's customer.
 *
 * A tab the reader can't see (no quotes:read or invoices:read) isn't shown.
 */

import { useState } from 'react';
import Link from 'next/link';
import { ProposalStatusBadge } from '@/components/proposals/proposal-bits';
import { OrderStatus, Progress } from '@/components/sales/order-status';
import { QuoteStatus } from '@/components/sales/quote-status';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { accountingApi, INVOICES_WRITE } from '@/lib/accounting/api';
import { crmApi, type CrmDeal, type CrmDealLinks } from '@/lib/crm/api';
import { PROPOSALS_WRITE, proposalDocumentsApi } from '@/lib/proposals/documents';
import { QUOTES_WRITE, SALES_ORDERS_WRITE, salesApi, salesOrdersApi, type QuoteStatus as QuoteState } from '@/lib/sales/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useCrmErrorText } from './use-crm-refusal';

const HIDDEN_KEY = 'whity.crm.acceptedQuoteNotYet';

/** "Quote accepted: mark as won?" on an open deal. Not yet hides it in this browser. */
export function AcceptedQuoteBanner({ deal, links, onWin }: { deal: CrmDeal; links: CrmDealLinks | null; onWin: (valueMinor: number) => void }) {
  const t = useTranslation('admin');
  const quote = links?.accepted_quote ?? null;
  const key = quote ? `${deal.id}:${quote.id}` : '';
  const [hidden, setHidden] = useState<boolean>(() => {
    if (typeof window === 'undefined' || key === '') return false;
    return (window.localStorage.getItem(HIDDEN_KEY) ?? '').split(',').includes(key);
  });
  if (quote === null || deal.status !== 'open' || hidden) return null;

  return (
    <Alert data-testid="accepted-quote-banner">
      <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
        <span>
          {quote.proposal_id ? t('deals.acceptedProposal', 'Proposal accepted: mark this deal as won?') : t('deals.accepted', 'Quote accepted: mark this deal as won?')}{' '}
          {(quote.proposal_number ?? quote.number) && (
            <bdi dir="ltr" className="font-mono">
              {quote.proposal_number ?? quote.number}
            </bdi>
          )}{' '}
          <Money minor={quote.total_minor ?? 0} currency={quote.currency ?? deal.currency} />
        </span>
        <span className="flex gap-2">
          <Button size="sm" variant="outline" onClick={() => onWin(quote.currency === deal.currency ? (quote.total_minor ?? deal.value_minor) : deal.value_minor)} data-testid="accepted-quote-win">
            {t('deals.markWon', 'Mark won')}
          </Button>
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              const list = (window.localStorage.getItem(HIDDEN_KEY) ?? '').split(',').filter(Boolean);
              window.localStorage.setItem(HIDDEN_KEY, [...list, key].slice(-200).join(','));
              setHidden(true);
            }}
          >
            {t('deals.notYet', 'Not yet')}
          </Button>
        </span>
      </AlertDescription>
    </Alert>
  );
}

export function DealQuotes({ deal, links, onChanged }: { deal: CrmDeal; links: CrmDealLinks | null; onChanged: () => void }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { has } = useCapabilities();
  const [picking, setPicking] = useState(false);
  const quotes = links?.quotes ?? [];
  const customer = deal.contact_id ?? deal.company_id;

  return (
    <section className="space-y-3" data-testid="deal-quotes">
      {has(QUOTES_WRITE) && (
        <div className="flex flex-wrap gap-2">
          <Button asChild variant="outline">
            <Link href={`/sales/quotes/new?deal=${deal.id}${customer ? `&customer=${customer}` : ''}`} data-testid="deal-new-quote">
              <Icon name="plus" />
              {t('deals.newQuote', 'New quote')}
            </Link>
          </Button>
          {customer !== null && (
            <Button variant="outline" onClick={() => setPicking(true)}>
              {t('deals.addQuote', 'Put an existing quote on it')}
            </Button>
          )}
        </div>
      )}
      {quotes.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('deals.noQuotes', 'No quotes yet.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {quotes.map((q) => (
            <li key={q.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <Link href={`/sales/quotes/${q.id}`} className="text-link underline-offset-4 hover:underline">
                <bdi dir="ltr" className="font-mono">
                  {q.number ?? t('sales.noNumber', 'Not sent yet')}
                  {q.revision > 1 ? ` r${q.revision}` : ''}
                </bdi>
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-sm">
                {q.valid_until && <span className="text-muted-foreground">{t('sales.validUntil', 'valid until {date}', { date: dates.date(q.valid_until) ?? '' })}</span>}
                <Money minor={q.total_minor} currency={q.currency} />
                <QuoteStatus status={q.status as QuoteState} />
                {has(QUOTES_WRITE) && (
                  <Button variant="ghost" size="sm" onClick={() => void crmApi.unlinkQuote(deal.id, q.id).then(onChanged, () => undefined)}>
                    {t('deals.takeOff', 'Take off')}
                  </Button>
                )}
              </span>
            </li>
          ))}
        </ul>
      )}
      {picking && customer !== null && (
        <PickDialog
          title={t('deals.addQuote', 'Put an existing quote on it')}
          load={async () =>
            (await salesApi.quotes({ contactId: customer, limit: 100 }))
              .filter((q) => !quotes.some((x) => x.id === q.id))
              .map((q) => ({ id: q.id, label: `${q.number ?? t('sales.noNumber', 'Not sent yet')} · ${q.contact_name}`, minor: q.total_minor, currency: q.currency }))
          }
          onPick={(id) => crmApi.linkQuote(deal.id, id)}
          onClose={() => setPicking(false)}
          onDone={() => {
            setPicking(false);
            onChanged();
          }}
        />
      )}
    </section>
  );
}

/** The deal's proposals, and New proposal with its customer filled in (section 44 §5.2, WHIT-1481). */
export function DealProposals({ deal }: { deal: CrmDeal }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const proposals = useFetch(() => proposalDocumentsApi.list({ dealId: deal.id, limit: 100 }), [deal.id]);
  const customer = deal.contact_id ?? deal.company_id;
  const rows = proposals.data?.data ?? [];

  return (
    <section className="space-y-3" data-testid="deal-proposals">
      {has(PROPOSALS_WRITE) && (
        <Button asChild variant="outline">
          <Link href={`/sales/proposals/new?deal=${deal.id}${customer ? `&customer=${customer}` : ''}`} data-testid="deal-new-proposal">
            <Icon name="plus" />
            {t('proposals.new', 'New proposal')}
          </Link>
        </Button>
      )}
      {proposals.error ? (
        <p className="text-sm text-muted-foreground">{t('proposals.error.list', 'The proposals could not be loaded.')}</p>
      ) : proposals.data === null ? (
        <div className="h-12 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : rows.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('proposals.empty', 'No proposals yet')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {rows.map((p) => (
            <li key={p.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <Link href={`/sales/proposals/${p.id}`} className="text-link underline-offset-4 hover:underline">
                <UserText>{p.title}</UserText>
                {p.number && (
                  <bdi dir="ltr" className="ms-2 font-mono text-sm">
                    {p.number}
                  </bdi>
                )}
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-sm">
                <Money minor={p.total_minor} currency={p.currency} />
                <ProposalStatusBadge status={p.status} />
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

export function DealInvoices({ deal, links, onChanged }: { deal: CrmDeal; links: CrmDealLinks | null; onChanged: () => void }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { has } = useCapabilities();
  const [picking, setPicking] = useState(false);
  const invoices = links?.invoices ?? [];
  const customer = deal.contact_id ?? deal.company_id;

  return (
    <section className="space-y-3" data-testid="deal-invoices">
      {has(INVOICES_WRITE) && customer !== null && (
        <Button variant="outline" onClick={() => setPicking(true)}>
          {t('deals.addInvoice', 'Put an invoice on it')}
        </Button>
      )}
      {invoices.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('deals.noInvoices', 'No invoices yet. An invoice made from one of its quotes shows here by itself.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {invoices.map((i) => (
            <li key={i.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <Link href={`/money/invoices/${i.id}`} className="text-link underline-offset-4 hover:underline">
                <bdi dir="ltr" className="font-mono">
                  {i.number ?? t('deals.invoiceDraft', 'Draft invoice')}
                </bdi>
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-sm">
                {i.issue_date && <span className="text-muted-foreground">{dates.date(i.issue_date) ?? ''}</span>}
                <Money minor={i.total_minor} currency={i.currency} />
                <span className="text-muted-foreground">
                  {t('deals.paid', 'paid')} <Money minor={i.paid_minor} currency={i.currency} />
                </span>
              </span>
            </li>
          ))}
        </ul>
      )}
      {picking && customer !== null && (
        <PickDialog
          title={t('deals.addInvoice', 'Put an invoice on it')}
          load={async () =>
            (await accountingApi.invoices({ contactId: customer, kind: 'sale', limit: 100 }))
              .filter((i) => !invoices.some((x) => x.id === i.id))
              .map((i) => ({ id: i.id, label: i.number ?? t('deals.invoiceDraft', 'Draft invoice'), minor: i.total_minor, currency: i.currency }))
          }
          onPick={(id) => crmApi.linkInvoice(deal.id, id)}
          onClose={() => setPicking(false)}
          onDone={() => {
            setPicking(false);
            onChanged();
          }}
        />
      )}
    </section>
  );
}

function PickDialog({
  title,
  load,
  onPick,
  onClose,
  onDone,
}: {
  title: string;
  load: () => Promise<{ id: number; label: string; minor: number; currency: string }[]>;
  onPick: (id: number) => Promise<unknown>;
  onClose: () => void;
  onDone: () => void;
}) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const options = useFetch(load, []);
  const [problem, setProblem] = useState<string | null>(null);

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="deal-pick-dialog">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{t('deals.pickHint', 'Only the deal’s customer’s are shown.')}</DialogDescription>
        </DialogHeader>
        {options.data !== null && options.data.length === 0 && <p className="text-sm text-muted-foreground">{t('deals.pickNone', 'There are none to add.')}</p>}
        <ul className="max-h-80 divide-y divide-border overflow-y-auto rounded-lg border border-border">
          {(options.data ?? []).map((o) => (
            <li key={o.id}>
              <button
                type="button"
                className="flex min-h-12 w-full items-center justify-between gap-3 px-4 py-2 text-start hover:bg-muted"
                onClick={() => void onPick(o.id).then(onDone, (e: unknown) => setProblem(crmErrorText(e)))}
              >
                <bdi dir="ltr" className="font-mono">
                  {o.label}
                </bdi>
                <Money minor={o.minor} currency={o.currency} />
              </button>
            </li>
          ))}
        </ul>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** The deal's sales orders (WHIT-1584), newest first. */
export function DealOrders({ deal }: { deal: CrmDeal }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { has } = useCapabilities();
  const orders = useFetch(() => salesOrdersApi.list({ dealId: deal.id }), [deal.id]);
  const customer = deal.contact_id ?? deal.company_id;
  const list = orders.data ?? [];

  return (
    <section className="space-y-3" data-testid="deal-orders">
      {has(SALES_ORDERS_WRITE) && (
        <div className="flex flex-wrap gap-2">
          <Button asChild variant="outline">
            <Link href={`/sales/orders/new?deal=${deal.id}${customer ? `&customer=${customer}` : ''}`} data-testid="deal-new-order">
              <Icon name="plus" />
              {t('sales.order.new', 'New sales order')}
            </Link>
          </Button>
        </div>
      )}
      {orders.error ? (
        <Alert variant="destructive">
          <AlertDescription>{t('sales.order.error.list', 'The sales orders could not be loaded.')}</AlertDescription>
        </Alert>
      ) : orders.data === null ? (
        <div className="h-24 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : list.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('deals.noOrders', 'No sales orders yet.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {list.map((o) => (
            <li key={o.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
              <Link href={`/sales/orders/${o.id}`} className="text-link underline-offset-4 hover:underline">
                <bdi dir="ltr" className="font-mono">
                  {o.number}
                </bdi>
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-sm">
                {o.order_date && <span className="text-muted-foreground">{dates.date(o.order_date) ?? ''}</span>}
                <Progress percent={o.delivered_percent} label={t('sales.order.column.delivered', 'Delivered')} />
                <Money minor={o.total_minor} currency={o.currency} />
                <OrderStatus status={o.status} />
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
