'use client';

/**
 * One private chat, open (WHIT-1745, design section 51 §7 to §9): a group made
 * from a list, or one member of staff and one private person. Both sides see
 * this same screen; the server says what each may do.
 *
 * To the staff it never looks like a team chat: a line above the box says who
 * reads it.
 */

import { Fragment, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { IconButton } from '@whity/ui/icon-button';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { MessageAttachments } from '@/components/chat/attachments';
import { ChatError } from '@/components/chat/chat-api';
import { DayLine, MessageBody } from '@/components/chat/message-parts';
import { nameInSentence, plainChatText } from '@/lib/chat-format';
import { useLivePoll } from '@/lib/live-updates';
import { cn } from '@/lib/utils';
import { GroupPanel, StopDialog } from './group-panel';
import { NotifyMenu } from './notify-menu';
import { PAGE, type PrivateChatApi, type PrivateDetail, type PrivateMessage, type PrivateRow } from './private-chat-api';
import { PrivateComposer } from './private-composer';
import { ReportDialog } from './report-dialog';
import { authorName, eventLine, privateErrorText, removedLine, usePrivateName, useRowTitle, useUsualLine, useWhyNot } from './words';

/** How often an open chat asks again while no live update says so. */
const THREAD_MS = 10_000;
const THREAD_LIVE_MS = 60_000;

/**
 * Everything from the newest message back to `oldest`, asked again, so a message
 * that was changed or removed is so however far up it stands, and none is left
 * out when more than a page came in. `start`: this reaches the chat's first one.
 */
export async function sinceMessage(page: (before?: number) => Promise<PrivateMessage[]>, oldest: number): Promise<{ messages: PrivateMessage[]; start: boolean }> {
  let last = await page();
  let messages = last;
  while (oldest > 0 && last.length === PAGE && messages[0].id > oldest) {
    last = await page(messages[0].id);
    messages = [...last, ...messages];
  }
  return { messages, start: last.length < PAGE };
}

/** What was asked again, over what is here. Older ones, opened meanwhile, stay. */
export function withFresh(here: PrivateMessage[], fresh: PrivateMessage[], start: boolean): PrivateMessage[] {
  return start || fresh.length === 0 ? fresh : [...here.filter((m) => m.id < fresh[0].id), ...fresh];
}

/** Reply privately: the announcement to quote, carried to the one to one chat. */
export interface PrivateQuote {
  id: number;
  body: string;
}

export function PrivateThread({
  api,
  type,
  id,
  quote = null,
  onQuoteDone,
  onBack,
  onOpen,
  onRead,
  onChanged,
}: {
  api: PrivateChatApi;
  type: PrivateRow['type'];
  id: number;
  quote?: PrivateQuote | null;
  /** The quote was sent or taken away, so it doesn't come back with the chat. */
  onQuoteDone?: () => void;
  onBack: () => void;
  /** Opens a one to one chat, with what it answers. */
  onOpen: (id: number, quote: PrivateQuote | null) => void;
  onRead: (id: number) => void;
  onChanged: () => void;
}) {
  const t = useTranslation('chat');
  const lang = String(useLanguageCode() ?? 'en');
  const titleOf = useRowTitle();
  const nameOf = usePrivateName();
  const whyNot = useWhyNot();
  const usualLine = useUsualLine();
  const { date, calendarLabel } = useDateDisplay();
  const [chat, setChat] = useState<PrivateDetail | null>(null);
  const [messages, setMessages] = useState<PrivateMessage[] | null>(null);
  const [earlier, setEarlier] = useState(false);
  const [loadingEarlier, setLoadingEarlier] = useState(false);
  const [error, setError] = useState<{ text: string; gone: boolean } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [answering, setAnswering] = useState(quote);
  const [editing, setEditing] = useState<PrivateMessage | null>(null);
  const [reporting, setReporting] = useState<PrivateMessage | null>(null);
  const [removing, setRemoving] = useState<PrivateMessage | null>(null);
  const [stopping, setStopping] = useState<{ profile_id: number; name: string } | null>(null);
  const [closing, setClosing] = useState(false);
  const [panel, setPanel] = useState(false);
  const [reported, setReported] = useState<ReadonlyMap<number, boolean>>(new Map());
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
    };
  }, []);

  const failed = useCallback((e: unknown, words: string) => {
    if (alive.current) setNotice(privateErrorText(t, e, words));
  }, [t]);

  const loadReports = useCallback(() => {
    api.myReports().then(
      (all) => alive.current && setReported(new Map(all.map((r) => [r.message_id, r.handled]))),
      // Only the little line under a message is missing.
      () => undefined
    );
  }, [api]);
  const oldest = useRef(0);
  useEffect(() => {
    oldest.current = messages?.[0]?.id ?? 0;
  }, [messages]);
  // Only the last question asked is answered on screen: an earlier one may not know what happened since.
  const asked = useRef(0);
  const heard = useRef<number | null>(null);
  const [news, setNews] = useState('');
  const load = useCallback(async () => {
    const turn = ++asked.current;
    const from = oldest.current;
    try {
      const [detail, fresh] = await Promise.all([api.detail(type, id), sinceMessage((before) => api.messages(type, id, before), from)]);
      if (!alive.current || turn !== asked.current) return;
      setChat(detail);
      setMessages((here) => withFresh(here ?? [], fresh.messages, fresh.start));
      if (fresh.start) setEarlier(false);
      else if (from === 0) setEarlier(true);
      setError(null);
      const last = heard.current;
      heard.current = fresh.messages[fresh.messages.length - 1]?.id ?? 0;
      const others = last === null ? [] : fresh.messages.filter((m) => m.id > last && !m.mine && !m.removed);
      if (others.length > 1) setNews(t('private.news.many', '{count} new messages', { count: String(others.length) }));
      else if (others.length === 1) setNews(others[0].kind === 'event' ? eventLine(t, others[0]) : `${authorName(t, others[0])}: ${plainChatText(others[0].body)}`);
    } catch (e) {
      if (!alive.current || turn !== asked.current) return;
      const gone = e instanceof ChatError && e.status === 404;
      if (gone) setMessages(null);
      setError({ text: privateErrorText(t, e, ''), gone });
    }
  }, [api, type, id, t]);
  useEffect(() => {
    void load();
    loadReports();
  }, [load, loadReports]);
  useLivePoll(() => void load(), { every: THREAD_MS, everyLive: THREAD_LIVE_MS, gap: 500, wants: (n) => n.chat === id && n.kind === 'message', on: error?.gone !== true });

  // What is on screen is read, while somebody looks.
  const lastId = messages?.[messages.length - 1]?.id ?? 0;
  const readUpTo = useRef(0);
  useEffect(() => {
    const mark = () => {
      if (lastId <= readUpTo.current || document.visibilityState !== 'visible') return;
      readUpTo.current = lastId;
      api.read(type, id, lastId).then(
        () => onRead(id),
        () => undefined
      );
    };
    mark();
    document.addEventListener('visibilitychange', mark);
    return () => document.removeEventListener('visibilitychange', mark);
  }, [api, type, id, lastId, onRead]);

  const loadEarlier = async () => {
    if (loadingEarlier || !messages || messages.length === 0) return;
    setLoadingEarlier(true);
    try {
      const older = await api.messages(type, id, messages[0].id);
      if (!alive.current) return;
      keepPlace.current = true;
      setMessages((here) => [...older, ...(here ?? [])]);
      setEarlier(older.length === PAGE);
    } catch (e) {
      failed(e, t('private.error.earlier', 'The older messages didn’t open. Try again.'));
    } finally {
      if (alive.current) setLoadingEarlier(false);
    }
  };

  // At the newest line while the reader is there; reading further up, nothing jumps.
  const scroller = useRef<HTMLDivElement>(null);
  const atBottom = useRef(true);
  const keepPlace = useRef(false);
  const fromBottom = useRef(0);
  useLayoutEffect(() => {
    const el = scroller.current;
    if (!el) return;
    if (keepPlace.current) {
      keepPlace.current = false;
      el.scrollTop = el.scrollHeight - fromBottom.current;
    } else if (atBottom.current) {
      el.scrollTop = el.scrollHeight;
    }
  }, [messages]);

  const days = useMemo(() => {
    const now = new Date();
    const words = new Map([
      [date(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1, 12).toISOString()), t('thread.yesterday', 'Yesterday')],
      [date(now.toISOString()), t('thread.today', 'Today')],
    ]);
    return (messages ?? []).map((m, i) => {
      const day = date(m.created_at);
      if (day === null || day === date(messages?.[i - 1]?.created_at ?? null)) return null;
      return words.get(day) ?? day;
    });
  }, [messages, date, t]);

  if (error !== null && (chat === null || error.gone)) {
    return (
      <section className="grid flex-1 content-center gap-4 p-6">
        {error.gone ? (
          <EmptyFirstTime
            icon="comment"
            title={t('private.gone', 'You can’t open this chat any more')}
            description={t('private.goneBody', 'You may have left the group, or private chats were turned off.')}
            action={
              <Button variant="outline" onClick={onBack}>
                {t('action.back', 'Back to chats')}
              </Button>
            }
          />
        ) : (
          <>
            <Button variant="ghost" size="sm" className="justify-self-start max-sm:min-h-12 md:hidden" onClick={onBack}>
              <Icon name="chevron-left" size={18} />
              {t('action.back', 'Back to chats')}
            </Button>
          <AreaError message={error.text || t('private.error.open', 'This chat didn’t open. Check your connection and try again.')} retryLabel={t('action.retry', 'Try again')} onRetry={() => void load()} />
          </>
        )}
      </section>
    );
  }
  if (chat === null || messages === null) {
    return (
      <section className="grid flex-1 content-start gap-3 p-6" aria-busy="true">
        <Skeleton className="h-10 w-2/3" />
        <Skeleton className="h-64 w-full" />
      </section>
    );
  }

  const title = titleOf(chat);
  const staff = chat.my_role !== 'person';
  const manages = chat.type === 'group' && chat.my_role === 'manager';
  const why = whyNot(chat);
  const usual = chat.type === 'direct' ? usualLine(chat.staff) : null;
  const usualState = chat.type === 'direct' ? chat.staff?.usual : undefined;
  const last = messages[messages.length - 1];
  const later = last?.mine && !last.removed && usualState && !usualState.now && usualState.next ? calendarLabel(usualState.next, 'weekdayLong') : null;

  const privately = async (m: PrivateMessage) => {
    if (typeof m.author?.profile_id !== 'number') return;
    try {
      const direct = await api.openDirect(m.author.profile_id);
      onOpen(direct.id, staff ? null : { id: m.id, body: plainChatText(m.body) });
    } catch (e) {
      failed(e, t('private.error.direct', 'This chat didn’t open. Try again.'));
    }
  };
  const stopQuote = () => {
    setAnswering(null);
    onQuoteDone?.();
  };
  const done = (m: PrivateMessage) => {
    atBottom.current = editing === null;
    setEditing(null);
    stopQuote();
    setNotice(null);
    setMessages((here) => {
      const all = here ?? [];
      return all.some((x) => x.id === m.id) ? all.map((x) => (x.id === m.id ? m : x)) : [...all, m];
    });
    // An answer still on its way was written before this message.
    void load();
    onChanged();
  };
  const act = async (run: () => Promise<unknown>, words: string) => {
    setNotice(null);
    try {
      await run();
      await load();
      onChanged();
    } catch (e) {
      failed(e, words);
    }
  };

  return (
    <section aria-label={title} className="flex min-h-0 min-w-0 flex-1 flex-col" data-testid="private-thread">
      <header className="flex min-h-16 items-center gap-3 border-b border-border px-4 py-2.5 max-sm:gap-1.5 max-sm:px-2">
        <IconButton tooltip="bottom" icon="chevron-left" label={t('action.back', 'Back to chats')} className="md:hidden max-sm:[&_button]:size-12" onClick={onBack} />
        <PrivateAvatar row={chat} title={title} size={40} />
        <div className="min-w-0 flex-1">
          <h2 dir="auto" className="truncate text-start text-base font-semibold">
            {title}
          </h2>
          {chat.type === 'group' && (
            // A phone has no room for the names too: who manages is behind the button at the end.
            <p className="truncate text-sm text-muted-foreground sm:hidden" data-testid="private-thread-people">
              {t('private.group.count', '{count} people', { count: String(chat.people_count) })}
            </p>
          )}
          <p className={cn('truncate text-sm text-muted-foreground', chat.type === 'group' && 'max-sm:hidden')}>
            {chat.type === 'group'
              ? t('private.groupLine', '{count} people · managed by {names}', { count: String(chat.people_count), names: chat.managers.map((m) => m.name).join(lang.startsWith('ar') ? '، ' : ', ') })
              : chat.lists.map(nameOf).join(' · ')}
          </p>
        </div>
        <NotifyMenu chat={chat} onChoose={(level) => void act(() => api.notify(type, id, level), t('private.error.change', 'That wasn’t saved. Try again.'))} />
        {chat.type === 'group' && <IconButton tooltip="bottom-end" icon={manages ? 'settings' : 'info'} label={manages ? t('private.group.settings', 'Group settings') : t('private.group.about', 'About this group')} className="max-sm:[&_button]:size-12" onClick={() => setPanel(true)} />}
        {chat.type === 'direct' && staff && chat.why_not !== 'ended' && (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="icon" className="max-sm:size-12" aria-label={t('private.more', 'More for this chat')}>
                <Icon name="more" size={18} />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              {chat.closed_as === null || chat.closed_as === undefined ? (
                <DropdownMenuItem onSelect={() => setClosing(true)}>
                  <Icon name="close" size={16} />
                  {t('private.close', 'Close this chat')}
                </DropdownMenuItem>
              ) : (
                <DropdownMenuItem disabled={chat.closed_as === 'moderators'} onSelect={() => void act(() => api.close(id, false), t('private.error.change', 'That wasn’t saved. Try again.'))}>
                  <Icon name="undo" size={16} />
                  {t('private.openAgain', 'Open this chat again')}
                </DropdownMenuItem>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        )}
      </header>

      <div
        ref={scroller}
        className="min-h-0 flex-1 overflow-y-auto bg-muted/40 px-4 py-3.5"
        onScroll={(e) => {
          const el = e.currentTarget;
          fromBottom.current = el.scrollHeight - el.scrollTop;
          atBottom.current = fromBottom.current - el.clientHeight < 80;
        }}
      >
        <div className="flex min-h-full flex-col justify-end gap-3">
          {earlier ? (
            <Button variant="ghost" size="sm" className="self-center" loading={loadingEarlier} onClick={() => void loadEarlier()}>
              {t('thread.older', 'Show older messages')}
            </Button>
          ) : (
            <p className="max-w-prose self-center rounded-card bg-card px-3 py-2 text-center text-sm text-muted-foreground">
              {chat.type === 'group'
                ? t('private.whoReadsGroup', 'Only the people in this group read it. If somebody reports a message, those who handle reports see it with up to five before it.')
                : t('private.whoReadsDirect', 'Only you and {name} read this chat. If one of you reports a message, those who handle reports see it with up to five before it.', { name: nameInSentence(title) })}
            </p>
          )}
          {messages.map((m, i) => (
            <Fragment key={m.id}>
              {days[i] !== null && <DayLine label={days[i]!} />}
              {m.kind === 'event' ? (
                <p className="self-center text-center text-sm text-muted-foreground">{eventLine(t, m)}</p>
              ) : (
                <Message
                  api={api}
                  chat={chat}
                  message={m}
                  reported={reported.get(m.id)}
                  onPrivately={
                    chat.type === 'group' && !m.mine && typeof m.author?.profile_id === 'number' && (staff ? m.author.role === 'person' : chat.settings.reply_privately && m.author.role !== 'person')
                      ? () => void privately(m)
                      : undefined
                  }
                  onEdit={() => {
                    stopQuote();
                    setEditing(m);
                  }}
                  onRemove={() => setRemoving(m)}
                  onReport={() => setReporting(m)}
                  onStop={manages && m.author?.role === 'person' && typeof m.author.profile_id === 'number' ? () => setStopping({ profile_id: m.author!.profile_id!, name: m.author!.name ?? '' }) : undefined}
                />
              )}
            </Fragment>
          ))}
          {later !== null && <p className="self-end text-sm text-muted-foreground">{t('private.sentLater', 'Sent. The answer may come on {day}.', { day: later })}</p>}
        </div>
      </div>

      <p aria-live="polite" className="sr-only" data-testid="private-news">
        {news}
      </p>

      <footer className="grid grid-cols-1 gap-2 border-t border-border pt-3">
        {notice !== null && (
          <p role="alert" className="px-4 text-sm text-error-text">
            {notice}
          </p>
        )}
        {why === null ? (
          <>
            {staff ? (
              <p className="flex items-center gap-2 px-4 text-sm">
                <Badge variant="warning" className="shrink-0">
                  {t('private.tag', 'Private')}
                </Badge>
                <span className="min-w-0 sm:truncate">
                  {chat.type === 'group' ? t('private.toGroup', 'Not your team: {count} people in this group read it', { count: String(chat.people_count) }) : t('private.toPerson', 'Not your team: {name} reads this', { name: nameInSentence(title) })}
                </span>
              </p>
            ) : (
              usual && <p className="px-4 text-sm text-muted-foreground">{usual}</p>
            )}
            <PrivateComposer
              // Another edit or quote starts with its own words.
              key={editing ? `edit-${editing.id}` : 'new'}
              api={api}
              chat={chat}
              title={title}
              files={chat.type === 'group' ? staff || chat.settings.files : chat.files}
              quote={answering}
              editing={editing}
              onDone={done}
              onStop={() => {
                setEditing(null);
                stopQuote();
              }}
            />
          </>
        ) : (
          <div className="flex items-start gap-2.5 px-4 pb-4 text-sm text-muted-foreground max-sm:text-base" data-testid="private-why-not">
            <Icon name="lock" size={18} className="mt-0.5 shrink-0" />
            <div className="grid gap-1">
              <p>{why}</p>
              {chat.type === 'direct' && chat.why_not === 'not_taking' && chat.staff?.note && (
                <p dir="auto" className="text-start text-foreground">
                  {chat.staff.note}
                </p>
              )}
            </div>
          </div>
        )}
      </footer>

      {panel && chat.type === 'group' && <GroupPanel api={api} chat={chat} onClose={() => setPanel(false)} onChat={setChat} onChanged={() => void load()} />}
      {reporting && (
        <ReportDialog
          group={chat.type === 'group'}
          name={authorName(t, reporting)}
          whoHandles={() => api.whoHandles(type, id, reporting.id)}
          onReport={async (reason, note) => {
            await api.report(type, id, reporting.id, reason, note);
            loadReports();
          }}
          onClose={() => setReporting(null)}
        />
      )}
      {stopping && (
        <StopDialog
          name={stopping.name}
          onStop={async (how) => {
            await api.stop(id, stopping.profile_id, how);
            await load();
          }}
          onClose={() => setStopping(null)}
        />
      )}
      <ConfirmAction
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={removing?.mine ? t('delete.title', 'Delete this message?') : t('private.remove.title', 'Remove this message?')}
        description={removing?.mine ? t('private.delete.body', 'It disappears for everyone here. If somebody reports it, those who handle reports can still see it for 30 days.') : t('private.remove.body', 'It disappears for everyone here, and they see that the managers removed it. If somebody reports it, those who handle reports can still see it for 30 days.')}
        confirmLabel={removing?.mine ? t('delete.confirm', 'Delete for everyone') : t('private.remove.confirm', 'Remove message')}
        cancelLabel={t('delete.keep', 'Keep it')}
        onConfirm={async () => {
          const m = removing!;
          setRemoving(null);
          await act(() => api.remove(type, id, m.id), t('private.error.remove', 'The message is still there. Try again.'));
        }}
      />
      <ConfirmAction
        open={closing}
        onOpenChange={setClosing}
        variant="default"
        title={t('private.close.title', 'Close this chat with {name}?', { name: nameInSentence(title) })}
        description={t('private.close.body', 'They can read it and can’t write in it. You can open it again.')}
        confirmLabel={t('private.close.confirm', 'Close chat')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          setClosing(false);
          await act(() => api.close(id, true), t('private.error.change', 'That wasn’t saved. Try again.'));
        }}
      />
    </section>
  );
}

/** A group's tile, or the other person's picture. */
export function PrivateAvatar({ row, title, size }: { row: PrivateRow; title: string; size: number }) {
  if (row.type === 'direct') return <Avatar name={title} personId={row.with?.profile_id} size={size} />;
  return (
    <span aria-hidden="true" className="grid shrink-0 place-items-center rounded-control bg-muted text-muted-foreground" style={{ width: size, height: size }}>
      <Icon name="users" size={20} />
    </span>
  );
}

function Message({
  api,
  chat,
  message: m,
  reported,
  onPrivately,
  onEdit,
  onRemove,
  onReport,
  onStop,
}: {
  api: PrivateChatApi;
  chat: PrivateDetail;
  message: PrivateMessage;
  /** Whether their report of it was handled; undefined when they made none. */
  reported: boolean | undefined;
  onPrivately?: () => void;
  onEdit: () => void;
  onRemove: () => void;
  onReport: () => void;
  onStop?: () => void;
}) {
  const t = useTranslation('chat');
  const { time } = useDateDisplay();
  const removed = m.removed !== null && m.removed !== undefined;
  const files = m.files.map((f) => ({ ...f, width: null, height: null, duration_ms: null, transcript: null, message_id: m.id, url: api.fileUrl(chat.type, chat.id, f.id) }));
  const showName = chat.type === 'group' && !m.mine;

  return (
    <div className={cn('flex max-w-full items-start gap-1', m.mine ? 'flex-row-reverse self-end' : 'self-start')} id={`private-msg-${m.id}`}>
      <div className={cn('min-w-0 max-w-[min(36rem,80vw)] rounded-card border px-3 py-2', m.mine ? 'rounded-ee-none border-primary-tint bg-primary-tint' : 'rounded-es-none border-border bg-card')}>
        {showName && (
          <p className="flex items-center gap-1.5 text-sm font-medium text-primary">
            <bdi className="truncate">{authorName(t, m)}</bdi>
            {m.author?.role && m.author.role !== 'person' && <Badge variant="outline">{m.author.role === 'manager' ? t('private.role.manager', 'Manager') : t('private.role.helper', 'Helper')}</Badge>}
          </p>
        )}
        {m.quote && (
          <p dir="auto" className="mb-1 line-clamp-2 rounded-control-sm border-s-[3px] border-primary bg-card/60 px-2.5 py-1 text-start text-sm text-muted-foreground">
            {plainChatText(m.quote.body ?? '')}
          </p>
        )}
        {removed ? <p className="text-sm text-muted-foreground italic">{removedLine(t, m.removed)}</p> : m.body !== '' && <MessageBody text={m.body} mentions={[]} />}
        {!removed && <MessageAttachments t={t} attachments={files} />}
        <p className="mt-0.5 flex flex-wrap items-center justify-end gap-x-2 text-xs text-muted-foreground">
          {reported !== undefined && <span>{reported ? t('private.reportHandled', 'Your report was handled') : t('private.reportWaits', 'You reported this')}</span>}
          {m.edited_at && !removed && <span>{t('private.edited', 'edited')}</span>}
          {typeof m.seen_by === 'number' && !removed && <span>{t('private.seenBy', 'Seen by {seen} of {all}', { seen: String(m.seen_by), all: String(chat.type === 'group' ? chat.people_count : 1) })}</span>}
          <bdi>{time(m.created_at)}</bdi>
        </p>
      </div>
      {(!removed || m.can_report) && (
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <button
              type="button"
              className="grid size-8 shrink-0 place-items-center rounded-control-sm text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring max-sm:size-12"
              aria-label={
                m.mine
                  ? t('private.messageActionsYours', 'Actions for your message, {time}', { time: time(m.created_at) ?? '' })
                  : t('private.messageActionsOf', 'Actions for the message of {name}, {time}', { name: nameInSentence(authorName(t, m)), time: time(m.created_at) ?? '' })
              }
            >
              <Icon name="more" size={16} />
            </button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align={m.mine ? 'end' : 'start'}>
            {!removed && onPrivately && (
              <DropdownMenuItem onSelect={onPrivately}>
                <Icon name="undo" size={16} />
                {chat.my_role === 'person' ? t('private.replyPrivately', 'Reply privately') : t('private.writePrivately', 'Write to them privately')}
              </DropdownMenuItem>
            )}
            {!removed && m.body !== '' && (
              <DropdownMenuItem onSelect={() => void navigator.clipboard?.writeText(m.body).catch(() => undefined)}>
                <Icon name="copy" size={16} />
                {t('msg.copy', 'Copy text')}
              </DropdownMenuItem>
            )}
            {m.can_edit && chat.can_write && (
              <DropdownMenuItem onSelect={onEdit}>
                <Icon name="edit" size={16} />
                {t('msg.edit', 'Edit')}
              </DropdownMenuItem>
            )}
            {!removed && (m.can_delete || m.can_report) && <DropdownMenuSeparator />}
            {onStop && (
              <DropdownMenuItem onSelect={onStop}>
                <Icon name="ban" size={16} />
                {t('private.stop', 'Stop them from writing')}
              </DropdownMenuItem>
            )}
            {m.can_delete && (
              <DropdownMenuItem className="text-destructive" onSelect={onRemove}>
                <Icon name="delete" size={16} />
                {m.mine ? t('msg.delete', 'Delete') : t('private.remove.confirm', 'Remove message')}
              </DropdownMenuItem>
            )}
            {m.can_report && (
              <DropdownMenuItem onSelect={onReport}>
                <Icon name="flag" size={16} />
                {t('private.report.action', 'Report')}
              </DropdownMenuItem>
            )}
          </DropdownMenuContent>
        </DropdownMenu>
      )}
    </div>
  );
}
