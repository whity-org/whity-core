'use client';

/** The person's conversations, as easy mode's Home and messages page read them. */
import { useMemo } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { messageWords } from '@/components/chat/channel-news';
import { chatApi } from '@/components/chat/chat-api';
import { plainChatText } from '@/lib/chat-format';
import { useFetch } from '@/hooks/useFetch';
import { apiFetch } from '@/lib/api/client';
import type { ChatInbox, ChatInboxItem } from '@/lib/chat-wire';
import { useCounted } from '@/lib/easy-words';

export interface EasyConversation {
  id: number;
  kind: 'team' | 'customer';
  /** One person on the other side: a direct chat or a customer. */
  personal: boolean;
  name: string;
  /** The last message, in plain text. */
  last: string;
  at: string | null;
  unread: number;
  href: string;
}

export function useEasyMessages(enabled: boolean) {
  const t = useTranslation('chat');
  const tCommon = useTranslation('common');
  const counted = useCounted();
  const chat = useMemo(() => chatApi(apiFetch), []);
  const read = useFetch<ChatInbox | null>(async () => (enabled ? chat.inbox() : null), [enabled, chat]);
  const conversations = useMemo<EasyConversation[]>(
    () =>
      (read.data?.data ?? []).map((item: ChatInboxItem): EasyConversation => {
        // A muted chat asks for nothing, as in Chat's own counts.
        const shared = { id: item.id, unread: item.muted ? 0 : item.unread, at: item.last_message_at };
        if (item.kind === 'customer') {
          return {
            ...shared,
            kind: 'customer',
            personal: true,
            name: item.contact.name || item.customer?.name || item.contact.address,
            last: plainChatText(item.last_message?.body ?? ''),
            href: `/chat?c=${item.id}&k=customer`,
          };
        }
        return {
          ...shared,
          kind: 'team',
          personal: item.type === 'direct',
          name: item.title,
          last: item.last_message ? plainChatText(messageWords(item.last_message, t)) : '',
          href: `/chat?c=${item.id}`,
        };
      }),
    [read.data, t],
  );
  const unread = conversations.filter((conversation) => conversation.unread > 0);
  const n = unread.length;
  // The same words on Home and over the list, so the two always agree.
  const line = !read.data
    ? null
    : n === 0
      ? tCommon('easy.action.messages.none', 'No new messages')
      : counted(n, {
          one: tCommon('easy.messages.new.one', 'New messages in 1 conversation'),
          two: tCommon('easy.messages.new.two', 'New messages in 2 conversations'),
          few: tCommon('easy.messages.new.few', 'New messages in {n} conversations', { n }),
          other: tCommon('easy.messages.new.other', 'New messages in {n} conversations', { n }),
        });
  return { conversations, unread, line, loading: read.loading && read.data === null, failed: read.error !== null, refetch: read.refetch };
}
