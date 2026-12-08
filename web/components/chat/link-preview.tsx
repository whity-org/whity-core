'use client';

/**
 * What the first link of a chat message is about (design section 47 §6,
 * WHIT-1502): a web page's title, site and picture, which the server fetched,
 * or one of Whity's own records as it is now, for the person reading.
 */

import Link from 'next/link';
import type { ReactNode } from 'react';
import { Badge } from '@whity/ui/badge';
import { Icon, type IconName } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { DealStatusBadge, LeadStatusBadge } from '@/components/crm/deal-bits';
import { PurchaseOrderStatus } from '@/components/inventory/purchase-orders-tab';
import { MeetingStatusBadge, wallClock } from '@/components/meetings/meetings-shared';
import { InvoiceStatus } from '@/components/money/money-status';
import { ProposalStatusBadge } from '@/components/proposals/proposal-bits';
import { QuoteStatus } from '@/components/sales/quote-status';
import type { DealStatus, LeadStatus } from '@/lib/crm/api';
import type { InventoryPurchaseOrder } from '@/lib/inventory/api';
import type { InvoiceFilter } from '@/lib/accounting/api';
import type { MeetingStatus } from '@/lib/meetings/api';
import type { ChatPreview, ChatRecordKind, ChatRecordPreview } from '@/lib/chat-wire';
import { cn } from '@/lib/utils';

const CARD = 'my-1 flex w-96 max-w-full items-start gap-3 rounded-control border border-border bg-card p-3 text-start text-foreground';

const ICONS: Record<ChatRecordKind, IconName> = {
  document: 'document',
  meeting: 'meeting',
  contact: 'customer',
  deal: 'kanban',
  lead: 'lead',
  quote: 'quote',
  proposal: 'template',
  invoice: 'invoice',
  bill: 'receipt',
  item: 'package',
  purchase_order: 'receipt',
};

export function LinkPreview({ preview }: { preview: ChatPreview }) {
  const t = useTranslation('chat');
  switch (preview.type) {
    case 'waiting':
      return (
        <div role="status" aria-label={t('preview.waiting', 'Looking at the link')} className={cn(CARD, 'min-h-[5.625rem]')}>
          <div className="grid flex-1 gap-2">
            <Skeleton className="h-4 w-24" />
            <Skeleton className="h-5 w-full" />
          </div>
        </div>
      );
    case 'link':
      return (
        <a href={preview.url} target="_blank" rel="noopener noreferrer" className={cn(CARD, 'hover:bg-muted', preview.picture && 'min-h-[5.625rem]')}>
          <span className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)] gap-0.5">
            <bdi className="truncate text-sm text-muted-foreground">{preview.site}</bdi>
            <span dir="auto" className="line-clamp-2 text-start text-base font-semibold break-words">
              {preview.title}
            </span>
          </span>
          {preview.picture && (
            // eslint-disable-next-line @next/next/no-img-element -- kept by the server, for signed-in people only
            <img src={preview.picture} alt="" loading="lazy" className="size-16 shrink-0 rounded-control-sm border border-border bg-muted object-cover" />
          )}
        </a>
      );
    default:
      return <RecordPreview record={preview} />;
  }
}

function RecordPreview({ record }: { record: ChatRecordPreview }) {
  const t = useTranslation('chat');
  const { date } = useDateDisplay();
  const kinds: Record<ChatRecordKind, string> = {
    document: t('preview.document', 'Document'),
    meeting: t('preview.meeting', 'Meeting'),
    contact: t('preview.contact', 'Contact'),
    deal: t('preview.deal', 'Deal'),
    lead: t('preview.lead', 'Lead'),
    quote: t('preview.quote', 'Quote'),
    proposal: t('preview.proposal', 'Proposal'),
    invoice: t('preview.invoice', 'Invoice'),
    bill: t('preview.bill', 'Bill'),
    item: t('preview.item', 'Item'),
    purchase_order: t('preview.purchaseOrder', 'Purchase order'),
  };
  const kind = (
    <span className="flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground">
      <Icon name={ICONS[record.record]} size={14} />
      <span className="truncate">
        {kinds[record.record]}
        {record.seen && record.number && (
          <>
            {' '}
            <bdi>{record.number}</bdi>
          </>
        )}
      </span>
    </span>
  );
  if (!record.seen) {
    return (
      <div className={cn(CARD, 'grid gap-0.5 border-dashed')}>
        {kind}
        <span className="text-sm">{t('preview.hidden', 'You can’t see this one, or it is no longer here.')}</span>
      </div>
    );
  }

  const facts: ReactNode[] = [];
  if (record.who) facts.push(<bdi>{record.who}</bdi>);
  if (record.amount_minor !== null && record.currency) facts.push(<Money minor={record.amount_minor} currency={record.currency} className="text-foreground" />);
  if (record.at) {
    const clock = record.record === 'meeting' ? wallClock(record.at) : null;
    const day = date(clock?.date ?? record.at) ?? '';
    facts.push(
      clock ? (
        <>
          {/* @date-display-ignore: a meeting's time is the clock in its workspace, not a moment to convert */}
          {day} <bdi>{clock.time}</bdi>
        </>
      ) : record.record === 'invoice' || record.record === 'bill' ? (
        t('preview.due', 'due {date}', { date: day })
      ) : record.record === 'purchase_order' ? (
        t('preview.expected', 'expected {date}', { date: day })
      ) : (
        day
      )
    );
  }

  return (
    <Link href={record.href} className={cn(CARD, 'hover:bg-muted')}>
      <span className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)] gap-1">
        <span className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
          {kind}
          <RecordStatus record={record} />
        </span>
        <span dir="auto" className="line-clamp-2 text-start text-base font-semibold break-words">
          {record.title}
        </span>
        {facts.length > 0 && (
          <span className="flex flex-wrap items-center gap-x-1.5 text-sm text-muted-foreground">
            {facts.map((fact, i) => (
              <span key={i}>
                {fact}
                {i < facts.length - 1 && <span aria-hidden="true"> ·</span>}
              </span>
            ))}
          </span>
        )}
      </span>
    </Link>
  );
}

/** The same status, in the same words, as on the record's own page. */
function RecordStatus({ record }: { record: Extract<ChatRecordPreview, { seen: true }> }) {
  const t = useTranslation('chat');
  const status = record.status;
  if (!status) return null;
  switch (record.record) {
    case 'invoice':
    case 'bill':
      return <InvoiceStatus status={status as InvoiceFilter} overdue={record.overdue} />;
    case 'quote':
      return <QuoteStatus status={status as Parameters<typeof QuoteStatus>[0]['status']} />;
    case 'proposal':
      return <ProposalStatusBadge status={status} />;
    case 'deal':
      return <DealStatusBadge status={status as DealStatus} />;
    case 'lead':
      return <LeadStatusBadge status={status as LeadStatus} />;
    case 'purchase_order':
      return <PurchaseOrderStatus order={{ status: status as InventoryPurchaseOrder['status'] }} />;
    case 'meeting':
      return <MeetingStatusBadge status={status as MeetingStatus} />;
    default:
      return status === 'withdrawn' ? <Badge variant="destructive">{t('record.withdrawn', 'Withdrawn')}</Badge> : <Badge variant="success">{t('record.issued', 'Issued')}</Badge>;
  }
}
