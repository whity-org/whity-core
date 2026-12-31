import { opinionInboxHref, routingHref, routingMeta, type InboxItem } from '@/components/documents/routing-wire';
import { privateReportInboxHref } from '@/components/private-chats/private-chat-api';
import { platformInboxHref } from '@/lib/platform/api';
import { proposalsInboxHref } from '@/lib/proposals/api';

/** Where something waiting in the Inbox opens, or undefined when it has no page. */
export function waitingHref(item: InboxItem): string | undefined {
  if (item.resource_id) {
    const id = encodeURIComponent(item.resource_id);
    if (item.resource_type === 'conversation') return `/chat?c=${id}&k=customer`;
    if (item.resource_type === 'agent_question') return `/admin/inbox?tab=todo&question=${id}`;
    if (item.resource_type === 'crm_deal') return `/sales/deals/${id}`;
    if (item.resource_type === 'contact') return `/contacts/${id}`;
    // C3: an agent's line held for you opens its chat, where you decide it.
    if (item.resource_type === 'chat') return `/chat?c=${id}`;
    // Its page says why it was paused, and resumes it (WHIT-1505).
    if (item.resource_type === 'webhook') return `/admin/settings/connections/webhooks/${id}`;
    // Its page says which decision it needs, and offers it (WHIT-1518).
    if (item.resource_type === 'payment') return `/money/takings/${id}`;
  }
  if (item.meta?.text === 'stock_no_cost') return '/money/settings';
  const own = privateReportInboxHref(item) ?? proposalsInboxHref(item) ?? platformInboxHref(item) ?? opinionInboxHref(item);
  if (own) return own;
  const meta = routingMeta(item);
  if (meta !== null) return routingHref(meta);
  // A source of core or a plugin may name its own page: a path in this app, never another site.
  const url = item.meta?.url;
  return typeof url === 'string' && /^\/(?![/\\])/.test(url) ? url : undefined;
}
