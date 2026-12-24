'use client';

/**
 * Messages, for a private person (WHIT-1745, design section 51 §12; cards
 * TplChatPhone and MsgCustomerMessages): their groups and chats, then the staff
 * they can write to. On a phone the list and a chat are each their own screen.
 *
 * It has two homes: the Messages tab of a customer area, and /private-chats
 * for a member of the workspace whose roles are all private.
 */

import { useMemo, useState, type ReactNode } from 'react';
import { Icon } from '@whity/ui/icon';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import { privateChatApi } from './private-chat-api';
import { ListHeading, PrivateChatRow, StaffRow } from './private-chat-list';
import { PrivateThread, type PrivateQuote } from './private-thread';
import { usePrivateChats } from './use-private-chats';
import { privateErrorText, usePrivateName } from './words';

export function PrivateChatsHome({
  base,
  selected,
  onSelect,
  below,
  onUnread,
  className,
}: {
  /** Which address the calls go to: the session's, or a customer area's. */
  base: string;
  selected: number | null;
  onSelect: (id: number | null) => void;
  /** Under the list: a customer's other conversations with the business. */
  below?: ReactNode;
  /** A chat with something new was read. */
  onUnread?: () => void;
  className?: string;
}) {
  const t = useTranslation('chat');
  const api = useMemo(() => privateChatApi(base), [base]);
  const nameOf = usePrivateName();
  const chats = usePrivateChats(api);
  const { rows, contacts, seen, reload } = chats;
  const [opening, setOpening] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [quote, setQuote] = useState<{ chat: number; quote: PrivateQuote } | null>(null);

  const row = rows?.find((r) => r.id === selected) ?? null;
  const known = new Set((rows ?? []).flatMap((r) => (r.type === 'direct' ? [r.with.profile_id] : [])));
  const others = contacts.staff.filter((s) => !known.has(s.profile_id));

  const open = async (id: number, answers: PrivateQuote | null) => {
    setQuote(answers === null ? null : { chat: id, quote: answers });
    // A new chat isn't in the list yet.
    await reload();
    onSelect(id);
  };
  const write = async (profileId: number) => {
    setOpening(true);
    setNotice(null);
    try {
      await open((await api.openDirect(profileId)).id, null);
    } catch (e) {
      setNotice(privateErrorText(t, e, t('private.error.direct', 'This chat didn’t open. Try again.')));
    } finally {
      setOpening(false);
    }
  };

  // An open chat takes the phone's screen once there is one: loading and a failure show in the list, which can be left.
  const shown = selected !== null && rows !== null ? selected : null;

  return (
    <div className={cn('flex overflow-hidden rounded-card border border-border bg-card max-sm:-mx-4 max-sm:rounded-none max-sm:border-x-0', className)} data-phone-dock="" data-testid="private-chats">
      <nav aria-label={t('list.label', 'Chats')} className={cn('min-h-0 w-full shrink-0 overflow-y-auto border-e border-border pb-3 md:w-[21.25rem]', shown !== null && 'hidden md:block')}>
        {notice !== null && (
          <p role="alert" className="px-4 pt-3 text-sm text-error-text">
            {notice}
          </p>
        )}
        {rows === null && chats.failed ? (
          <div className="p-4">
            <AreaError message={t('private.error.list', 'Your chats didn’t open. Check your connection and try again.')} retryLabel={t('action.retry', 'Try again')} onRetry={() => void reload()} />
          </div>
        ) : rows === null ? (
          <div className="grid gap-2 p-3" aria-busy="true">
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} className="h-14 w-full" />
            ))}
          </div>
        ) : (
          <>
            {rows.length > 0 && (
              <>
                <ListHeading>{t('private.home.chats', 'Your chats')}</ListHeading>
                <ul>
                  {rows.map((r) => (
                    <li key={r.id}>
                      <PrivateChatRow row={r} active={r.id === selected} tagged={false} onOpen={() => {
                        setQuote(null);
                        onSelect(r.id);
                      }} />
                    </li>
                  ))}
                </ul>
              </>
            )}
            {others.length > 0 && (
              <>
                <ListHeading>{chats.labels.people ? nameOf(chats.labels.people) : t('private.home.people', 'People you can write to')}</ListHeading>
                <ul>
                  {others.map((s) => (
                    <li key={s.profile_id}>
                      <StaffRow staff={s} busy={opening} onOpen={() => void write(s.profile_id)} />
                    </li>
                  ))}
                </ul>
              </>
            )}
            {rows.length === 0 && others.length === 0 && !below && (
              <div className="p-4">
                <EmptyFirstTime icon="comment" title={t('private.home.none', 'No chats yet')} description={t('private.home.noneBody', 'When you are added to a group, it shows here.')} />
              </div>
            )}
            {below}
          </>
        )}
      </nav>
      <div className={cn('min-w-0 flex-1', shown === null ? 'hidden md:flex' : 'flex')}>
        {shown !== null ? (
          <PrivateThread
            key={shown}
            api={api}
            // The list leaves out a one to one chat nobody has written in yet. If
            // it is another chat's number, the thread says it can't be opened.
            type={row?.type ?? 'direct'}
            id={shown}
            quote={quote?.chat === shown ? quote.quote : null}
            onQuoteDone={() => setQuote(null)}
            onBack={() => {
              setQuote(null);
              onSelect(null);
            }}
            onOpen={(id, answers) => void open(id, answers)}
            onRead={(id) => {
              if (row !== null && row.unread > 0) onUnread?.();
              seen(id);
            }}
            onChanged={() => void reload()}
          />
        ) : (
          <div className="grid flex-1 place-items-center p-8">
            {selected !== null && !chats.failed ? (
              <Skeleton className="h-40 w-full" />
            ) : (
              <div className="grid justify-items-center gap-2 text-center text-muted-foreground">
                <Icon name="comment" size={28} />
                <p>{t('private.home.choose', 'Choose a chat to read it')}</p>
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
