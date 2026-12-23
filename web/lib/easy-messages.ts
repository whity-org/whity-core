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
  const chat = useMemo(() => chatApi(apiFetch), []);
  const read = useFetch<ChatInbox | null>(async () => (enabled ? chat.inbox() : null), [enabled, chat]);
  const conversations = useMemo<EasyConversation[]>(
    () =>
      (read.data?.data ?? []).map((item: ChatInboxItem): EasyConversation => {
        const shared = { id: item.id, unread: item.unread, at: item.last_message_at };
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
  return { conversations, loading: read.loading && read.data === null, failed: read.error !== null, refetch: read.refetch };
}
