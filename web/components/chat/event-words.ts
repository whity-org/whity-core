'use client';

/**
 * The public events (design sections 46 §4 and 47 §6) in the reader's language:
 * what Whity posts in a channel, and what a webhook is told about.
 */

import { useTranslation, type TranslateFn } from '@whity/features/i18n';

/** These words live in the `chat` domain, wherever they are shown. */
export function useEventWords(): { words: (name: string) => string; groups: { key: string; title: string }[] } {
  const t = useTranslation('chat');
  return { words: (name) => eventWords(name, t) ?? name, groups: eventGroups(t) };
}

export function eventGroups(t: TranslateFn): { key: string; title: string }[] {
  return [
    { key: 'sales', title: t('news.sales', 'Sales') },
    { key: 'money', title: t('news.money', 'Money') },
    { key: 'stock', title: t('news.stock', 'Stock and buying') },
  ];
}

export function eventWords(name: string, t: TranslateFn): string | null {
  switch (name) {
    case 'contact.created':
      return t('news.contactCreated', 'New contact');
    case 'contact.updated':
      return t('news.contactUpdated', 'Contact changed');
    case 'lead.created':
      return t('news.leadCreated', 'New lead');
    case 'deal.created':
      return t('news.dealCreated', 'New deal');
    case 'deal.won':
      return t('news.dealWon', 'Deal won');
    case 'deal.lost':
      return t('news.dealLost', 'Deal lost');
    case 'quote.sent':
      return t('news.quoteSent', 'Quote sent');
    case 'quote.accepted':
      return t('news.quoteAccepted', 'Quote accepted');
    case 'quote.declined':
      return t('news.quoteDeclined', 'Quote declined');
    case 'proposal.sent':
      return t('news.proposalSent', 'Proposal sent');
    case 'proposal.phase_accepted':
      return t('news.phaseAccepted', 'Proposal phase accepted');
    case 'proposal.phase_declined':
      return t('news.phaseDeclined', 'Proposal phase declined');
    case 'invoice.issued':
      return t('news.invoiceIssued', 'Invoice issued');
    case 'invoice.paid':
      return t('news.invoicePaid', 'Invoice paid');
    case 'bill.recorded':
      return t('news.billRecorded', 'Supplier bill recorded');
    case 'bill.paid':
      return t('news.billPaid', 'Supplier bill paid');
    case 'item.low':
      return t('news.itemLow', 'Item running low');
    case 'purchase_order.approved':
      return t('news.orderApproved', 'Purchase order approved');
    case 'purchase_order.received':
      return t('news.orderReceived', 'Purchase order received');
    default:
      return null;
  }
}
