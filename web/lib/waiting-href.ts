import { opinionInboxHref, routingHref, routingMeta, type InboxItem } from '@/components/documents/routing-wire';
import { privateReportInboxHref } from '@/components/private-chats/private-chat-api';
import { platformInboxHref } from '@/lib/platform/api';
import { proposalsInboxHref } from '@/lib/proposals/api';

/** Where something waiting in the Inbox opens, or undefined when it has no page. */
export function waitingHref(item: InboxItem): string | undefined {
  if (item.resource_id) {
    const id = encodeURIComponent(item.resource_id);
    if (item.resource_type === 'conversation') return `/chat?c=${id}&k=customer`;
    if (item.resource_type === 'crm_deal') return `/sales/deals/${id}`;
    if (item.resource_type === 'contact') return `/contacts/${id}`;
  }
  if (item.meta?.text === 'stock_no_cost') return '/money/settings';
  const own = privateReportInboxHref(item) ?? proposalsInboxHref(item) ?? platformInboxHref(item) ?? opinionInboxHref(item);
  if (own) return own;
  const meta = routingMeta(item);
  return meta === null ? undefined : routingHref(meta);
}
