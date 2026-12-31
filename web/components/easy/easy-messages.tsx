'use client';

/**
 * Replying to a message (docs/design/53-easy-mode.md, job 2), at Chat's own
 * address: who wrote, then one conversation with its last messages and one large
 * box. A message to the team can be taken back from the next page, as in Chat; a
 * customer's can't, so the page says where it goes before Send.
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import { cn } from '@whity/ui/utils';
import { useTranslation } from '@whity/features/i18n';
import { messageWords } from '@/components/chat/channel-news';
import { chatApi, chatRefused } from '@/components/chat/chat-api';
import { channelName, useListTime } from '@/components/chat/customer-chat';
import {
  EasyBack,
  EasyButton,
  EasyButtons,
  EasyChoices,
  EasyDone,
  EasyFailed,
  EasyLink,
  EasyLoading,
  EasyPage,
  EasyProblem,
  EasyText,
  WHOLE_PAGE,
} from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api, apiFetch } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { chatDraftKey, readChatDraft, saveChatDraft } from '@/lib/chat-drafts';
import { plainChatText } from '@/lib/chat-format';
import type { ChatMention } from '@/lib/chat-wire';
import { useEasyMessages } from '@/lib/easy-messages';
import { firstWords } from '@/lib/easy-words';
import { useLivePoll } from '@/lib/live-updates';
import type { ConversationDetail } from '@/lib/messages-wire';
import { useChatErrorText } from '@/components/chat/use-chat-refusal';

const CHAT_PATH = '/chat';
/** As many as fit a page somebody reads from top to bottom. */
const SHOWN = 5;
const LIST_MOST = 20;

export function EasyMessages() {
  const params = useSearchParams();
  const id = Number(params.get('c') ?? '') || null;
  if (id === null) return <Conversations />;
  return <Conversation key={id} id={id} customer={params.get('k') === 'customer'} />;
}

function Conversations() {
  const t = useTranslation('common');
  const home = useHomePath();
  const { conversations, unread, line, loading, failed, refetch } = useEasyMessages(true);
  if (loading) return <EasyLoading />;
  if (failed) return <EasyFailed onRetry={() => void refetch()} />;
  // Every unread one first, so the list has as many as its title says, then the latest others.
  const shown = [...unread, ...conversations.filter((one) => one.unread === 0).slice(0, Math.max(0, LIST_MOST - unread.length))];
  return (
    <EasyPage key="list" title={line ?? t('easy.messages.list', 'Conversations')} wide>
      {shown.length > 0 && (
        <EasyChoices
          label={t('easy.messages.list', 'Conversations')}
          choices={shown.map((one) => ({ key: String(one.id), icon: one.personal ? ('user' as const) : ('users' as const), title: one.name, line: <span dir="auto">{firstWords(one.last, 90)}</span>, count: one.unread, href: one.href }))}
        />
      )}
      <EasyButtons>
        <EasyButton label={t('easy.messages.whole', 'See the whole chat page')} href={`${CHAT_PATH}?${WHOLE_PAGE}`} />
        <EasyBack href={home} />
      </EasyButtons>
    </EasyPage>
  );
}

interface Line {
  id: number;
  mine: boolean;
  who: string | null;
  text: string;
  at: string | null;
  /** Something this page can't show: a file, a poll, a suggestion. */
  more: boolean;
}

interface Opened {
  name: string;
  lines: Line[];
  lastId: number;
  canReply: boolean;
  /** For a customer: what the answer goes by, in the server's word. */
  channel: string | null;
  /** Set when they wrote from the website form: where to answer them instead (WHIT-2115). */
  website?: { contact: string | null; is_email: boolean } | null;
}

function Conversation({ id, customer }: { id: number; customer: boolean }) {
  const t = useTranslation('common');
  const chatErrorText = useChatErrorText();
  const tChat = useTranslation('chat');
  const time = useListTime(true);
  const { user } = useAuth();
  const { has } = useCapabilitiesContext();
  const mayReply = has('messages:reply');
  const chat = useMemo(() => chatApi(apiFetch), []);
  const myId = typeof user?.id === 'number' ? user.id : null;
  const whole = `${CHAT_PATH}?c=${id}${customer ? '&k=customer' : ''}&${WHOLE_PAGE}`;

  const opened = useFetch<Opened>(async () => {
    if (customer) {
      const { data, response } = await api.GET('/api/v1/messages/conversations/{id}', { params: { path: { id } } });
      if (!response.ok) throw new Error('conversation');
      const detail = (data as unknown as { data: ConversationDetail }).data;
      const messages = detail.messages.filter((message) => message.kind !== 'note' && message.status !== 'cancelled');
      return {
        name: detail.contact.name || detail.customer?.name || detail.contact.address,
        lines: messages.map((message) => ({
          id: message.id,
          mine: message.kind === 'outbound',
          who: message.kind === 'outbound' ? (message.author?.name ?? null) : null,
          text: plainChatText(message.body),
          at: message.created_at,
          more: message.attachments_not_shown > 0 || Boolean(message.block),
        })),
        lastId: detail.messages.at(-1)?.id ?? 0,
        canReply: mayReply && !detail.website_request,
        channel: detail.send_by?.[0]?.channel ?? null,
        website: detail.website_request ?? null,
      };
    }
    const detail = await chat.show(id);
    const info = detail.channel_info ?? null;
    const messages = detail.messages.filter((message) => message.kind !== 'system' && !message.deleted);
    return {
      name: detail.title,
      lines: messages.map((message) => {
        const mine = message.author?.type === 'person' && message.author.profile_id === myId;
        return {
          id: message.id,
          mine,
          who: mine ? null : (message.author?.name ?? null),
          text: plainChatText(messageWords(message, tChat)),
          at: message.created_at,
          more: message.attachments.length > 0 || message.block !== null || message.kind === 'proposal',
        };
      }),
      lastId: detail.messages.at(-1)?.id ?? 0,
      canReply: info === null || (info.can_post && info.joined && !info.archived),
      channel: null,
    };
  }, [id, customer, chat, myId, mayReply]);
  const refetch = opened.refetchSilent;
  useLivePoll(() => void refetch(), { every: 5000, everyLive: 15000, gap: 500, wants: (nudge) => nudge.chat === id });

  // What is on the page is read.
  const lastId = opened.data?.lastId ?? 0;
  const readUpTo = useRef(0);
  useEffect(() => {
    if (lastId <= readUpTo.current) return;
    readUpTo.current = lastId;
    (customer ? chat.readCustomer(id, lastId) : chat.read(id, lastId)).catch(() => undefined);
  }, [chat, customer, id, lastId]);

  // The team's half-written answer is Chat's own draft, so it is there on the ordinary page too.
  const draftKey = !customer && myId !== null ? chatDraftKey(myId, id) : null;
  const [draft, setDraft] = useState<{ text: string; mentions: ChatMention[] }>(() => (draftKey ? readChatDraft(draftKey) : { text: '', mentions: [] }));
  const write = (text: string) => {
    const next = { ...draft, text };
    setDraft(next);
    setProblem(null);
    if (draftKey) saveChatDraft(draftKey, next);
  };
  const [sending, setSending] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [sent, setSent] = useState<{ messageId: number | null; text: string; takenBack?: boolean } | null>(null);
  const [undoing, setUndoing] = useState(false);
  const [undoProblem, setUndoProblem] = useState<string | null>(null);

  if (opened.data === null) {
    return opened.error !== null ? <EasyFailed onRetry={() => void opened.refetch()} /> : <EasyLoading />;
  }
  const { name, lines, canReply, channel, website } = opened.data;

  if (sent !== null) {
    const undo = async () => {
      if (sent.messageId === null) return;
      setUndoing(true);
      setUndoProblem(null);
      try {
        await chat.deleteMessage(sent.messageId);
        write(sent.text);
        setSent({ messageId: null, text: sent.text, takenBack: true });
        void refetch();
      } catch (error) {
        setUndoProblem(chatErrorText(error, t('easy.answer.undoFailed', 'That could not be undone any more.')));
      } finally {
        setUndoing(false);
      }
    };
    return sent.takenBack ? (
      <EasyPage key="back" title={t('easy.messages.takenBack', 'Your message was taken back.')}>
        <EasyButtons>
          <EasyButton main label={t('easy.messages.writeAgain', 'Change it and send again')} onClick={() => setSent(null)} />
          <EasyBack href={CHAT_PATH} />
        </EasyButtons>
      </EasyPage>
    ) : (
      <EasyDone
        key="sent"
        title={t('easy.messages.sent', 'Sent to {name}.', { name })}
        line={<span dir="auto" className="whitespace-pre-wrap">{sent.text}</span>}
        undo={sent.messageId === null ? undefined : { onClick: () => void undo(), busy: undoing, problem: undoProblem }}
      />
    );
  }

  const send = async () => {
    const text = draft.text.trim();
    if (text === '') {
      setProblem(t('easy.messages.empty', 'Write your answer first.'));
      return;
    }
    setSending(true);
    setProblem(null);
    const failed = t('easy.messages.notSent', 'It was not sent. Your words are still here. Try again.');
    try {
      let messageId: number | null = null;
      if (customer) {
        const { response, error } = await api.POST('/api/v1/messages/conversations/{id}/replies', { params: { path: { id } }, body: { body: text, ...(channel ? { channel } : {}) } });
        if (!response.ok) throw chatRefused(response.status, error);
      } else {
        // Only the people still named in the words are told.
        const mentions = draft.mentions.filter((mention) => text.includes(mention.name)).map(({ type, id: who }) => ({ type, id: who }));
        const posted = await chat.post(id, text, mentions);
        messageId = posted.can_delete ? posted.id : null;
      }
      write('');
      setSent({ messageId, text });
      void refetch();
    } catch (error) {
      setProblem(chatErrorText(error, failed));
    } finally {
      setSending(false);
    }
  };

  const shown = lines.slice(-SHOWN);
  const theirs = lines.length > 0 && !lines[lines.length - 1].mine;
  const quick = [t('easy.messages.quickYes', 'Yes, that is fine.'), t('easy.messages.quickLater', 'I will check and write back today.')];
  return (
    <EasyPage key="open" title={theirs ? t('easy.next.wrote', '{name} wrote to you', { name }) : t('easy.messages.with', 'You and {name}', { name })}>
      {shown.length > 0 && (
        <ol className="grid gap-3.5" aria-label={t('easy.messages.last', 'The last messages')}>
          {shown.map((line) => (
            <li key={line.id} className={cn('grid max-w-[92%] gap-1.5 rounded-card border border-border p-5', line.mine ? 'justify-self-end bg-primary-tint' : 'justify-self-start bg-card')}>
              <span className="text-sm font-medium">{[line.mine ? (line.who ?? t('easy.messages.you', 'You')) : (line.who ?? name), time(line.at)].filter(Boolean).join(' · ')}</span>
              {line.text !== '' && <span dir="auto" className="break-words whitespace-pre-wrap">{line.text}</span>}
              {line.more && (
                <span className="flex items-start gap-2 text-sm">
                  <Icon name="attach" size={20} className="mt-1" />
                  {t('easy.messages.more', 'There is more to see here, on the whole conversation.')}
                </span>
              )}
            </li>
          ))}
        </ol>
      )}
      <EasyLink href={whole} label={t('easy.messages.wholeOne', 'See the whole conversation')} />
      {canReply ? (
        <>
          <EasyText label={t('easy.messages.answer', 'Your answer')} value={draft.text} onChange={write} hint={channel ? t('easy.messages.by', '{name} gets it by {channel}. It can’t be taken back.', { name, channel: channelName(channel, tChat) }) : undefined} />
          {draft.text === '' && (
            <EasyButtons>
              {quick.map((words) => (
                <EasyButton key={words} label={words} onClick={() => write(words)} />
              ))}
            </EasyButtons>
          )}
          {problem && <EasyProblem>{problem}</EasyProblem>}
          <EasyButtons>
            <EasyButton main icon="send" label={t('easy.messages.send', 'Send')} onClick={() => void send()} loading={sending} />
            <EasyBack href={CHAT_PATH} />
          </EasyButtons>
        </>
      ) : (
        <>
          {website ? (
            <>
              <p>{t('easy.messages.website', '{name} wrote from your website. An answer here does not reach them. Write to them here:', { name })}</p>
              {website.contact && (
                <a dir="ltr" className="w-fit font-semibold break-all underline" href={website.is_email ? `mailto:${website.contact.split('@').map(encodeURIComponent).join('@')}` : `tel:${website.contact.replace(/[^+\d]/g, '')}`}>
                  {website.contact}
                </a>
              )}
            </>
          ) : (
            <p>{t('easy.messages.readOnly', 'You can read this, but not write here.')}</p>
          )}
          <EasyButtons>
            <EasyBack href={CHAT_PATH} />
          </EasyButtons>
        </>
      )}
    </EasyPage>
  );
}
