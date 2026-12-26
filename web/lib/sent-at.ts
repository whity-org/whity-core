import type { InboxItem } from '@/components/documents/routing-wire';

/**
 * When the form behind an inbox item was first sent (WHIT-2151). "Oldest first"
 * goes by it, so a form moved to another route or sent again keeps its place.
 * Null for anything that isn't a form.
 */
export function sentAt(item: Pick<InboxItem, 'meta'>): string | null {
  const sent = item.meta?.subject_type === 'form_submission' ? item.meta.sent_at : null;
  return typeof sent === 'string' ? sent : null;
}
