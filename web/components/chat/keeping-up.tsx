'use client';

/**
 * Keeping up with every chat at once (design section 47 §6, WHIT-1498): search
 * in all the messages a person can read, and the threads they follow. Both fill
 * the place of the open chat and lead to a message where it was written.
 */

import { useCallback, useEffect, useId, useState, type ReactNode } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { IconButton } from '@whity/ui/icon-button';
import { Input } from '@whity/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@whity/ui/popover';
import { SearchField } from '@whity/ui/search-field';
import { Skeleton } from '@whity/ui/skeleton';
import { AreaError } from '@whity/ui/page-states';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { plainChatText, snippetAround } from '@/lib/chat-format';
import { useLivePoll } from '@/lib/live-updates';
import { cn } from '@/lib/utils';
import type { ChatFollowedThread, ChatFound, ChatInboxItem, ChatMessage } from '@/lib/chat-wire';
import { attachmentsLine } from './attachments';
import { messageWords } from './channel-news';
import { type ChatApi, type SearchAsked } from './chat-api';
import { chatTitle } from './channels';
import { Marked } from './message-parts';
import { useChatErrorText } from './use-chat-refusal';

const LIST_MS = 15000;
const LIVE_MS = 30000;
/** People and chats offered at once; typing a name narrows them. */
const OFFERED = 20;

/** Where in a chat to go: a message, and the thread it is in. */
export interface ChatPlace {
  chatId: number;
  customer?: boolean;
  message?: number;
  thread?: number;
  /** The words to mark there. */
  words?: string[];
}

export const NOTHING_ASKED: SearchAsked = { q: '', from: null, in: null, after: '', before: '', file: false };

function asksNothing(a: SearchAsked): boolean {
  return a.q.trim() === '' && a.from === null && a.in === null && a.after === '' && a.before === '' && !a.file;
}

function generic(t: TranslateFn): string {
  return t('error.generic', 'Something went wrong with Chat. Please try again.');
}

export function ViewHeader({ title, onBack, children }: { title: string; onBack: () => void; children?: ReactNode }) {
  const t = useTranslation('chat');
  return (
    <header className="grid gap-3 border-b border-border px-4 py-3">
      <div className="flex min-h-10 items-center gap-2">
        <IconButton tooltip="bottom" icon="chevron-left" label={t('action.back', 'Back to chats')} className="md:hidden max-sm:[&_button]:size-12" onClick={onBack} />
        <h1 className="min-w-0 flex-1 truncate text-base font-semibold">{title}</h1>
      </div>
      {children}
    </header>
  );
}

export const chip = 'inline-flex h-8 max-w-full items-center gap-1.5 rounded-full border px-3 text-sm max-sm:h-10 max-sm:text-base focus-visible:outline-2 focus-visible:outline-ring';
export const chipOn = 'border-primary-tint bg-primary-tint font-medium text-primary-tint-foreground';
export const chipOff = 'border-border hover:bg-muted';

interface Choice {
  id: number;
  name: string;
}

/** A button that opens a short list to choose one person or chat from, with a box to find it. */
function ChoiceFilter({
  label,
  findLabel,
  value,
  offer,
  onChange,
  people = false,
}: {
  label: string;
  findLabel: string;
  value: Choice | null;
  /** The choices whose name has these words. */
  offer: (words: string) => Promise<Choice[]>;
  onChange: (value: Choice | null) => void;
  people?: boolean;
}) {
  const t = useTranslation('chat');
  const [open, setOpen] = useState(false);
  const [words, setWords] = useState('');
  const [offered, setOffered] = useState<Choice[]>([]);
  useEffect(() => {
    if (!open) return undefined;
    let live = true;
    offer(words).then(
      (found) => live && setOffered(found),
      () => live && setOffered([])
    );
    return () => {
      live = false;
    };
  }, [open, words, offer]);
  const choose = (next: Choice | null) => {
    setOpen(false);
    onChange(next);
  };
  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger asChild>
        <button type="button" className={cn(chip, value !== null ? chipOn : chipOff)}>
          <span className="truncate">{value !== null ? t('find.chosen', '{what}: {name}', { what: label, name: value.name }) : label}</span>
          <Icon name="chevron-down" size={14} />
        </button>
      </PopoverTrigger>
      <PopoverContent align="start" className="grid w-72 gap-2 p-2">
        <SearchField value={words} onValueChange={setWords} label={findLabel} placeholder={findLabel} clearLabel={t('list.clear', 'Clear search')} />
        <ul className="grid max-h-64 overflow-y-auto">
          {value !== null && (
            <li>
              <button type="button" onClick={() => choose(null)} className="flex h-10 w-full items-center gap-2 rounded-control px-2 text-start text-sm hover:bg-muted max-sm:h-12">
                <Icon name="close" size={16} />
                {t('find.any', 'Any')}
              </button>
            </li>
          )}
          {offered.map((c) => (
            <li key={c.id}>
              <button
                type="button"
                aria-pressed={value?.id === c.id}
                onClick={() => choose(c)}
                className="flex h-10 w-full items-center gap-2 rounded-control px-2 text-start text-sm hover:bg-muted aria-pressed:bg-primary-tint max-sm:h-12"
              >
                {people && <Avatar name={c.name} personId={c.id} size={24} />}
                <span dir="auto" className="truncate">
                  {c.name}
                </span>
              </button>
            </li>
          ))}
          {offered.length === 0 && <li className="px-2 py-1.5 text-sm text-muted-foreground">{t('find.noChoice', 'Nothing by that name.')}</li>}
        </ul>
      </PopoverContent>
    </Popover>
  );
}

/** Both ends of the time searched, in one button. */
function DatesFilter({ after, before, onChange }: { after: string; before: string; onChange: (dates: { after: string; before: string }) => void }) {
  const t = useTranslation('chat');
  const id = useId();
  const on = after !== '' || before !== '';
  const label =
    after !== '' && before !== ''
      ? t('find.between', '{from} to {to}', { from: after, to: before })
      : after !== ''
        ? t('find.since', 'Since {date}', { date: after })
        : before !== ''
          ? t('find.until', 'Before {date}', { date: before })
          : t('find.dates', 'Dates');
  return (
    <Popover>
      <PopoverTrigger asChild>
        <button type="button" className={cn(chip, on ? chipOn : chipOff)}>
          <span className="truncate">{label}</span>
          <Icon name="chevron-down" size={14} />
        </button>
      </PopoverTrigger>
      <PopoverContent align="start" className="grid w-64 gap-3 p-3">
        <Input id={`${id}-after`} type="date" dir="ltr" label={t('find.afterDay', 'From this day')} value={after} max={before || undefined} onChange={(e) => onChange({ after: e.target.value, before })} />
        <Input id={`${id}-before`} type="date" dir="ltr" label={t('find.beforeDay', 'Before this day')} value={before} min={after || undefined} onChange={(e) => onChange({ after, before: e.target.value })} />
        {on && (
          <Button type="button" variant="outline" size="sm" onClick={() => onChange({ after: '', before: '' })}>
            {t('find.anyDate', 'Any date')}
          </Button>
        )}
      </PopoverContent>
    </Popover>
  );
}

/** Where something was written: the chat, and that it was in a thread. */
export function Where({ title, inThread, t }: { title: string; inThread: boolean; t: TranslateFn }) {
  return (
    <span className="flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground">
      <bdi className="truncate">{title}</bdi>
      {inThread && <span className="shrink-0">· {t('find.inThread', 'in a thread')}</span>}
    </span>
  );
}

/** Search the messages of every chat the person can read. What was asked is kept by the caller, so coming back finds it again. */
export function SearchEverywhere({
  api,
  chats,
  asked,
  onAsk,
  onOpen,
  onBack,
}: {
  api: ChatApi;
  chats: ChatInboxItem[];
  asked: SearchAsked;
  onAsk: (next: SearchAsked) => void;
  onOpen: (place: ChatPlace) => void;
  onBack: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const { dateTime } = useDateDisplay();
  const [typed, setTyped] = useState(asked.q);
  const [found, setFound] = useState<{ for: SearchAsked; data: ChatFound[]; words: string[]; more: boolean } | null>(null);
  const [problem, setProblem] = useState<{ for: SearchAsked; text: string } | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const empty = asksNothing(asked);

  // A box changed from outside (the list's search) shows there too.
  const [shownFor, setShownFor] = useState(asked.q);
  if (shownFor !== asked.q) {
    setShownFor(asked.q);
    setTyped(asked.q);
  }
  // Searched shortly after the typing stops, or at once with Enter.
  useEffect(() => {
    if (typed.trim() === asked.q.trim()) return undefined;
    const timer = window.setTimeout(() => onAsk({ ...asked, q: typed }), 400);
    return () => window.clearTimeout(timer);
  }, [typed, asked, onAsk]);

  useEffect(() => {
    if (asksNothing(asked)) return undefined;
    let live = true;
    api.searchEverywhere(asked).then(
      (page) => {
        if (!live) return;
        setFound({ for: asked, ...page });
        setProblem(null);
      },
      (e: unknown) => live && setProblem({ for: asked, text: chatErrorText(e, '') })
    );
    return () => {
      live = false;
    };
  }, [api, asked, chatErrorText]);

  const more = async () => {
    const last = found?.data[found.data.length - 1];
    if (!found || !last) return;
    setLoadingMore(true);
    try {
      const page = await api.searchEverywhere(found.for, last.id);
      setFound((now) => (now?.for === found.for ? { ...now, data: [...now.data, ...page.data], more: page.more } : now));
    } catch (e) {
      setProblem({ for: found.for, text: chatErrorText(e, '') });
    } finally {
      setLoadingMore(false);
    }
  };

  const offerPeople = useCallback((words: string) => api.directory(words).then((d) => d.people.map((p) => ({ id: p.id, name: p.name }))), [api]);
  const offerChats = useCallback(
    (words: string) => {
      const w = words.trim().toLowerCase();
      return Promise.resolve(
        chats
          .map((c) => ({ id: c.id, name: c.kind === 'team' ? chatTitle(c) : c.title || t('customer.visitor', 'Website visitor') }))
          .filter((c) => c.name.toLowerCase().includes(w))
          .slice(0, OFFERED)
      );
    },
    [chats, t]
  );
  const failed = problem !== null && problem.for === asked ? problem.text || generic(t) : null;

  return (
    <section aria-label={t('find.title', 'Search messages')} className="flex min-h-0 min-w-0 flex-1 flex-col">
      <ViewHeader title={t('find.title', 'Search messages')} onBack={onBack}>
        <SearchField
          inPlace
          autoFocus
          value={typed}
          onValueChange={(v) => {
            setTyped(v);
            if (v === '') onAsk({ ...asked, q: '' });
          }}
          onSearch={(v) => onAsk({ ...asked, q: v })}
          label={t('find.label', 'Words to find in all your chats')}
          placeholder={t('find.placeholder', 'Search all your chats')}
          clearLabel={t('list.clear', 'Clear search')}
        />
        <div role="group" aria-label={t('find.filters', 'Narrow the search')} className="flex flex-wrap gap-1.5">
          <ChoiceFilter people label={t('find.from', 'From')} findLabel={t('find.findPerson', 'Find a person')} value={asked.from} offer={offerPeople} onChange={(from) => onAsk({ ...asked, from })} />
          <ChoiceFilter label={t('find.in', 'In')} findLabel={t('find.findChat', 'Find a chat')} value={asked.in} offer={offerChats} onChange={(to) => onAsk({ ...asked, in: to })} />
          <DatesFilter after={asked.after} before={asked.before} onChange={(dates) => onAsk({ ...asked, ...dates })} />
          <button type="button" aria-pressed={asked.file} onClick={() => onAsk({ ...asked, file: !asked.file })} className={cn(chip, asked.file ? chipOn : chipOff)}>
            {t('find.file', 'With a file')}
          </button>
        </div>
      </ViewHeader>
      <div className="min-h-0 flex-1 overflow-y-auto p-4" aria-busy={!empty && failed === null && found?.for !== asked}>
        {empty ? (
          <div className="grid gap-2 text-sm text-muted-foreground">
            <p>{t('find.hint', 'Finds messages, file names and the words of voice messages in every chat you can open.')}</p>
            <p>{t('find.typed', 'You can also type it all in the box:')}</p>
            <p>
              <bdi className="font-mono text-sm text-foreground">
                {t('find.example', 'flour from:Emad in:delivery after:2026-11-01 has:file')}
              </bdi>
            </p>
          </div>
        ) : failed !== null ? (
          <p role="alert" className="rounded-control bg-error-tint px-3 py-2 text-sm text-error-text">
            {failed}
          </p>
        ) : found === null ? (
          <div className="grid gap-2">
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} className="h-20 w-full" />
            ))}
          </div>
        ) : found.data.length === 0 ? (
          <p role="status" className="text-sm text-muted-foreground">
            {t('search.none', 'Nothing matches.')}
          </p>
        ) : (
          <>
            <ul className="grid gap-2">
              {found.data.map((m) => (
                <li key={m.id}>
                  <button
                    type="button"
                    onClick={() =>
                      onOpen({
                        chatId: m.chat.id,
                        customer: m.chat.kind === 'customer',
                        message: m.id,
                        ...(m.thread_root_id !== null ? { thread: m.thread_root_id } : {}),
                        words: found.words,
                      })
                    }
                    className="grid w-full gap-1 rounded-control border border-border bg-card px-3.5 py-2.5 text-start hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                  >
                    <span className="flex items-center justify-between gap-3">
                      <Where t={t} title={m.chat.kind === 'customer' ? m.chat.title || t('customer.visitor', 'Website visitor') : chatTitle({ type: m.chat.type ?? '', title: m.chat.title })} inThread={m.thread_root_id !== null} />
                      <span className="shrink-0 text-xs text-muted-foreground">{dateTime(m.created_at)}</span>
                    </span>
                    <span className="text-sm font-medium">{m.author.name}</span>
                    {m.body !== '' && (
                      <span dir="auto" className="line-clamp-3 text-start text-base break-words">
                        <Marked text={snippetAround(plainChatText(messageWords(m, t)), found.words)} words={found.words} />
                      </span>
                    )}
                    {m.files.map((f, i) => (
                      <span key={i} className="flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground">
                        <Icon name={f.kind === 'voice' ? 'microphone' : 'attach'} size={14} />
                        <bdi className="truncate">
                          {f.text !== '' ? <Marked text={snippetAround(f.text, found.words)} words={found.words} /> : f.kind === 'voice' ? t('file.voice', 'Voice message') : t('file.attachment', 'Photo or file')}
                        </bdi>
                      </span>
                    ))}
                  </button>
                </li>
              ))}
            </ul>
            {found.more && (
              <Button type="button" variant="outline" className="mt-3" loading={loadingMore} onClick={() => void more()}>
                {t('find.more', 'Show more')}
              </Button>
            )}
          </>
        )}
      </div>
    </section>
  );
}

function ThreadLine({ m, t }: { m: ChatMessage; t: TranslateFn }) {
  const words = m.deleted ? t('msg.deleted', 'This message was deleted') : plainChatText(messageWords(m, t)) || (m.block?.type === 'poll' ? m.block.question : (m.block?.title ?? attachmentsLine(t, m.attachments)));
  return (
    <span className="grid grid-cols-[1.5rem_minmax(0,1fr)] gap-2">
      <Avatar name={m.author?.name ?? ''} kind={m.author?.type === 'agent' ? 'agent' : 'person'} personId={m.author?.profile_id} size={24} />
      <span className="min-w-0">
        <span className="block truncate text-sm font-medium">{m.author?.name}</span>
        <span dir="auto" className={cn('line-clamp-2 text-start text-base break-words', m.deleted && 'text-muted-foreground')}>
          {words}
        </span>
      </span>
    </span>
  );
}

/** The threads a person follows, latest reply first. */
export function ThreadsView({ api, onOpen, onBack }: { api: ChatApi; onOpen: (place: ChatPlace) => void; onBack: () => void }) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const { dateTime } = useDateDisplay();
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [threads, setThreads] = useState<{ unread: boolean; data: ChatFollowedThread[]; more: boolean } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);

  const load = useCallback(async () => {
    try {
      const page = await api.threads(unreadOnly);
      setThreads((now) => {
        // Further pages already on screen stay, below what is newest.
        const last = page.data[page.data.length - 1]?.cursor ?? 0;
        const older = now?.unread === unreadOnly && page.more ? now.data.filter((x) => x.cursor < last) : [];
        return { unread: unreadOnly, data: [...page.data, ...older], more: older.length > 0 ? (now?.more ?? false) : page.more };
      });
      setError(null);
    } catch (e) {
      setError(chatErrorText(e, ''));
    }
  }, [api, unreadOnly, chatErrorText]);
  useEffect(() => {
    let live = true;
    api.threads(unreadOnly).then(
      (page) => live && setThreads({ unread: unreadOnly, ...page }),
      (e: unknown) => live && setError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, unreadOnly, chatErrorText]);
  useLivePoll(() => void load(), { every: LIST_MS, everyLive: LIVE_MS, gap: 2000, wants: (n) => n.kind === 'message' });

  const shown = threads?.unread === unreadOnly ? threads : null;
  const more = async () => {
    const last = shown?.data[shown.data.length - 1];
    if (!last) return;
    setLoadingMore(true);
    try {
      const page = await api.threads(unreadOnly, last.cursor);
      setThreads((now) => (now === null ? now : { ...now, data: [...now.data, ...page.data.filter((x) => !now.data.some((y) => y.root.id === x.root.id))], more: page.more }));
    } catch (e) {
      setError(chatErrorText(e, ''));
    } finally {
      setLoadingMore(false);
    }
  };

  return (
    <section aria-label={t('threads.title', 'Threads')} className="flex min-h-0 min-w-0 flex-1 flex-col">
      <ViewHeader title={t('threads.title', 'Threads')} onBack={onBack}>
        <div role="group" aria-label={t('list.show', 'Show')} className="flex gap-1.5">
          {[false, true].map((only) => (
            <button key={String(only)} type="button" aria-pressed={unreadOnly === only} onClick={() => setUnreadOnly(only)} className={cn(chip, unreadOnly === only ? chipOn : chipOff)}>
              {only ? t('tab.unread', 'Unread') : t('tab.all', 'All')}
            </button>
          ))}
        </div>
      </ViewHeader>
      <div className="min-h-0 flex-1 overflow-y-auto p-4">
        {error !== null && shown === null ? (
          <AreaError message={error || generic(t)} retryLabel={t('action.retry', 'Try again')} onRetry={() => void load()} />
        ) : shown === null ? (
          <div className="grid gap-3" aria-busy="true">
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} className="h-28 w-full" />
            ))}
          </div>
        ) : shown.data.length === 0 ? (
          <EmptyState
            icon={<Icon name="comment" size={28} />}
            title={unreadOnly ? t('threads.noneNew', 'Nothing new in your threads') : t('threads.none', 'No threads yet')}
            description={t('threads.about', 'Threads you wrote in, under your messages or that mention you show here. You can follow any other thread, or stop following one.')}
          />
        ) : (
          <>
            <ul className="grid gap-3">
              {shown.data.map((x) => {
                const count = x.root.thread?.count ?? 0;
                const hidden = count - x.latest.length;
                return (
                  <li key={x.root.id}>
                    <button
                      type="button"
                      onClick={() => onOpen({ chatId: x.chat.id, thread: x.root.id })}
                      className={cn(
                        'grid w-full gap-2.5 rounded-card border border-border border-s-[3px] bg-card px-4 py-3 text-start hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring',
                        x.unread > 0 && 'border-s-primary'
                      )}
                    >
                      <span className="flex items-center justify-between gap-3">
                        <Where t={t} title={chatTitle(x.chat)} inThread={false} />
                        {x.unread > 0 ? (
                          <span className="shrink-0 text-sm font-medium text-primary">
                            {x.unread === 1 ? t('threads.newOne', '1 new reply') : t('threads.new', '{count} new replies', { count: String(x.unread) })}
                          </span>
                        ) : (
                          <span className="shrink-0 text-xs text-muted-foreground">{dateTime(x.latest[x.latest.length - 1]?.created_at ?? x.root.created_at)}</span>
                        )}
                      </span>
                      <ThreadLine t={t} m={x.root} />
                      {hidden > 0 && (
                        <span className="text-sm text-muted-foreground">
                          {hidden === 1 ? t('threads.hiddenOne', '1 more reply') : t('threads.hidden', '{count} more replies', { count: String(hidden) })}
                        </span>
                      )}
                      {x.latest.length > 0 && (
                        <span className="grid gap-2 border-s border-border ps-3">
                          {x.latest.map((m) => (
                            <ThreadLine key={m.id} t={t} m={m} />
                          ))}
                        </span>
                      )}
                    </button>
                  </li>
                );
              })}
            </ul>
            {shown.more && (
              <Button type="button" variant="outline" className="mt-3" loading={loadingMore} onClick={() => void more()}>
                {t('find.more', 'Show more')}
              </Button>
            )}
          </>
        )}
      </div>
    </section>
  );
}
