'use client';

/**
 * Team chat (CH.1, CH.2; cards TplChat and TplChatAddAgent): one chat for
 * people and agents. The list of chats, the open chat, and beside it who is in
 * it and what each agent may do there.
 *
 * Agents are always marked: the robot face, the Agent tag, who they work for
 * here, and a blue edge on their messages. An agent's held line or proposal is
 * a dashed card ("not happened yet") that only the deciding person can approve.
 *
 * Live updates say when a chat changed (`lib/live-updates.ts`), and it is then
 * asked for; a slow poll is the safety net. Without them the open chat polls
 * every 5 seconds and the list every 15, and nothing while the tab is hidden.
 */

import { apiFetch } from '@/lib/api/client';
import { Fragment, useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon, type IconName } from '@whity/ui/icon';
import { IconButton } from '@whity/ui/icon-button';
import { Skeleton } from '@whity/ui/skeleton';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { Textarea } from '@whity/ui/textarea';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SearchField } from '@whity/ui/search-field';
import { AreaError } from '@whity/ui/page-states';
import { useLanguageDirection, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { useAuth } from '@/lib/auth-context';
import { cn } from '@/lib/utils';
import type { ChatAttachment, ChatAgentMember, ChatAuthor, ChatCommandAnswer, ChatDetail, ChatInbox, ChatInboxItem, ChatLaterSummary, ChatLayout, ChatLayoutChoice, ChatMember, ChatMention, ChatMessage, ChatMode, ChatNotify, ChatReadMark, ChatSections, ChatSummary } from '@/lib/chat-wire';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { PollDialog, RecordDialog } from './blocks';
import { LinkedRecord } from './discuss-in-chat';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { PendingFiles, VoiceRecorder, attachmentsLine, fileSize, type PendingFile } from './attachments';
import { chatDraftKey, flushChatDrafts, mergeChatDrafts, onDraftFromElsewhere, readChatDraft, saveChatDraft, setDraftSend } from '@/lib/chat-drafts';
import { channelLabel, nameInSentence, plainChatText } from '@/lib/chat-format';
import { usePhone } from '@/lib/use-phone';
import { useIsActive, useLivePoll, useStatusOf } from '@/lib/live-updates';
import { onDelivered, outboxMessage, removeFromOutbox, resumeOutbox, retryFromOutbox, sendFromOutbox, useOutbox, type OutboxItem, type OutboxSend } from '@/lib/chat-outbox';
import { ComposerBanner, DayLine, MessageBody, MessageItem, NewLine, PinnedBar, TypingLine, type MessageActions } from './message-parts';
import { useCapabilities } from '@/hooks/useCapabilities';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { ChatSidePane, CustomerAvatar, CustomerChat, channelName, useListTime } from './customer-chat';
import { ChatError, chatApi, uploadToChat, type ChatApi, type SearchAsked } from './chat-api';
import { ChannelNewsDialog, messageWords } from './channel-news';
import { ChannelProgramsDialog } from './channel-programs';
import { ProposalCard } from './proposal-card';
import { ChannelAbout, ChannelBrowser, ChannelGlyph, ChannelNotice, ChannelSettingsDialog, chatTitle } from './channels';
import { NOTHING_ASKED, SearchEverywhere, ThreadsView, type ChatPlace } from './keeping-up';
import { LaterView, RemindDialog, SendLaterDialog } from './later';
import { CommandAnswer, CommandDialog, commandQuery, readCommand, useChatCommands, type ChatCommand } from './commands';
import { ChatSectionList, isAgentChat } from './chat-sections';
import { OpeningHeader, PhonePane, PhoneScreen, chatAddress, useChatHistory, useChatScreens, useRoomAboveKeyboard, useScreenLayers, type ChatAddress } from './phone-screens';
import { MyStatus, StatusDialog, StatusMark, StatusNotice, statusEmoji, useStatusLine } from './chat-status';
import { AddMemberDialog } from './add-member-dialog';
import { NewChatDialog, type NewChatKind } from './new-chat-dialog';
import { useNewIntent } from '@/lib/commands/new-intent';
import { useActionPermission } from '@/hooks/useActionPermission';
import { useToast } from '@/lib/toast-context';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { SESSION_BASE, privateChatApi } from '@/components/private-chats/private-chat-api';
import { PrivateThread } from '@/components/private-chats/private-thread';
import { PrivateStaffSection } from '@/components/private-chats/staff-section';
import { usePrivateChats } from '@/components/private-chats/use-private-chats';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { useChatErrorText } from './use-chat-refusal';

/** How far back opening a message looks for it. */
const GO_BACK = 3000;
const THREAD_MS = 5000;
const LIST_MS = 15000;
/** The safety net while live updates are on: agents in a worker can't send one. */
const LIVE_MS = 30000;

const awaitsPreview = (m: ChatMessage): boolean => m.preview?.type === 'waiting';

/** How the outbox delivers a message: the same post as ever, with its own id. */
function outboxSend(api: ChatApi): OutboxSend {
  return (item) =>
    api.post(
      item.chatId,
      item.text,
      item.mentions.map(({ type, id }) => ({ type, id })),
      {
        client_id: item.id,
        ...(item.replyTo ? { reply_to: item.replyTo.id } : {}),
        ...(item.threadRoot ? { thread_root: item.threadRoot, also_to_chat: item.alsoToChat } : {}),
        ...(item.attachments.length > 0 ? { attachments: item.attachments.map((a) => a.id) } : {}),
      }
    );
}

/**
 * The lines on their way to this chat or thread, and how to draw each one. One
 * the server already has (its answer was lost, or came after the chat's own
 * update) is dropped, so it never shows twice.
 */
function usePendingLines(api: ChatApi, myId: number, myName: string, chatId: number, threadRoot: number | null, here: ChatMessage[]) {
  const items = useOutbox(myId, chatId, threadRoot);
  const pending = items.filter((i) => !here.some((m) => m.client_id === i.id));
  useEffect(() => {
    items.filter((i) => here.some((m) => m.client_id === i.id)).forEach((i) => removeFromOutbox(i.id));
  }, [items, here]);
  return pending.map((item) => ({
    message: outboxMessage(item, myName),
    onItsWay: {
      failed: item.status === 'failed',
      error: item.error,
      onRetry: () => retryFromOutbox(item.id, outboxSend(api)),
      onRemove: () => removeFromOutbox(item.id),
    },
  }));
}

type PendingLine = ReturnType<typeof usePendingLines>[number];

/** Seconds between "I'm looking at this chat" beats; the server's ChatPushNotifier::HEARTBEAT. */
export const FOCUS_BEAT_MS = 20_000;

/**
 * While the open chat is on screen in a focused window, tell the server every
 * beat, so its new lines aren't pushed to this person's devices (WHIT-1077).
 * Losing focus, hiding the tab or leaving the chat says so at once.
 */
export function useChatFocus(chatId: number | null, send: (id: number, focused: boolean) => Promise<unknown>) {
  useEffect(() => {
    if (chatId === null) return;
    const looking = () => document.visibilityState === 'visible' && document.hasFocus();
    let on = false;
    const beat = () => {
      const now = looking();
      if (now || on) void send(chatId, now).catch(() => undefined);
      on = now;
    };
    beat();
    const timer = window.setInterval(beat, FOCUS_BEAT_MS);
    window.addEventListener('focus', beat);
    window.addEventListener('blur', beat);
    document.addEventListener('visibilitychange', beat);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener('focus', beat);
      window.removeEventListener('blur', beat);
      document.removeEventListener('visibilitychange', beat);
      if (on) void send(chatId, false).catch(() => undefined);
    };
  }, [chatId, send]);
}

/** Whether the right pane starts open on a wide screen; each person's own choice, remembered here. */
const DETAILS_KEY = 'whity.chat.details';

function readDetailsPref(): boolean {
  try {
    if (typeof window === 'undefined' || !window.matchMedia('(min-width: 1280px)').matches) return false;
    return window.localStorage.getItem(DETAILS_KEY) !== 'closed';
  } catch {
    return false;
  }
}

function saveDetailsPref(open: boolean) {
  try {
    window.localStorage.setItem(DETAILS_KEY, open ? 'open' : 'closed');
  } catch {
    // A private window keeps no preference; the pane still opens and closes.
  }
}

export function ChatScreen() {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const { user } = useAuth();
  const { has } = useCapabilities();
  const router = useRouter();
  const params = useSearchParams();
  const selected = Number(params.get('c') ?? '') || null;
  // A customer conversation opened by address that isn't in the list (closed long ago).
  const kindHint = params.get('k') === 'customer' ? 'customer' : null;
  // Threads and the search in every chat take the open chat's place (WHIT-1498).
  const asView = params.get('view');
  // A private chat has its own address, so it is never taken for a team chat (WHIT-1745).
  const privateId = selected === null ? Number(params.get('p') ?? '') || null : null;
  const view = selected === null && privateId === null && (asView === 'threads' || asView === 'search' || asView === 'later') ? asView : null;
  const asPart = params.get('show');
  const toMessage = Number(params.get('m') ?? '') || null;
  const toThread = Number(params.get('t') ?? '') || null;
  const myId = Number((user as { profile_id?: number; id?: number } | null)?.profile_id ?? (user as { id?: number } | null)?.id ?? 0);
  const api = useMemo(() => chatApi(apiFetch), []);
  const privateApi = useMemo(() => privateChatApi(SESSION_BASE), []);
  const privateChats = usePrivateChats(privateApi);
  // On a phone each of these is a screen of its own, and a step in the history (WHIT-2295).
  const screens = useChatScreens();
  const { open: openScreen, back: backScreen, still } = useChatHistory(screens);
  const openPrivate = useCallback(
    (id: number) => (screens ? openScreen(chatAddress({ privateChat: id })) : router.replace(`/chat?p=${id}`, { scroll: false })),
    [router, screens, openScreen]
  );

  const [items, setItems] = useState<ChatInboxItem[] | null>(null);
  const [customersOn, setCustomersOn] = useState(false);
  const [listError, setListError] = useState<string | null>(null);
  const [tab, setTab] = useState<Tab>('all');
  const [query, setQuery] = useState('');
  const [threadsUnread, setThreadsUnread] = useState(0);
  const [later, setLater] = useState<ChatLaterSummary>(NOTHING_LATER);
  const [asked, setAsked] = useState<SearchAsked>(NOTHING_ASKED);
  // Opened from Threads or the search: Back leads there, and the words found are marked.
  const [cameFrom, setCameFrom] = useState<{ view: ListView; chatId: number; words: string[] } | null>(null);
  const [starting, setStarting] = useState<NewChatKind | null>(null);
  const [browsing, setBrowsing] = useState(false);
  // The chat screen renders only in the browser (useSearchParams under Suspense), so the preference is read at once.
  const [detailsOpen, setDetailsOpen] = useState(readDetailsPref);
  // UC.7, WC.4: bubbles, compact rows or each where it fits, the person's own choice (My settings › Language and display).
  const [layout, setLayout] = useState<ChatLayoutChoice>('auto');
  const [sections, setSections] = useState<ChatSections>({ order: [], folded: [] });
  useEffect(() => {
    let live = true;
    api.layout().then(
      (pref) => {
        if (!live) return;
        setLayout(pref.layout);
        if (pref.sections) setSections(pref.sections);
      },
      () => undefined
    );
    return () => {
      live = false;
    };
  }, [api]);
  const toggleDetails = useCallback(() => {
    setDetailsOpen((was) => {
      saveDetailsPref(!was);
      return !was;
    });
  }, []);
  // ⌘K `/new message` (WHIT-1069) opens New chat.
  useNewIntent('message', () => setStarting('direct'));
  // ⌘K `/ask` (WHIT-1070): the direct chat with that agent, the words in the
  // message box and not sent. The agent answers here, proposing; you approve.
  const [askDraft, setAskDraft] = useState<{ chatId: number; text: string } | null>(null);

  const applyInbox = useCallback(
    (inbox: ChatInbox, askedAt: number) => {
      setItems(inbox.data);
      setCustomersOn(inbox.customers);
      setThreadsUnread(inbox.threads?.unread ?? 0);
      if (!inbox.later) return;
      setLater(inbox.later);
      if (myId > 0) mergeChatDrafts(myId, inbox.later.drafts, new Set(inbox.data.map((i) => i.id)), askedAt);
    },
    [myId]
  );
  const loadList = useCallback(async () => {
    try {
      const askedAt = Date.now();
      applyInbox(await api.inbox(), askedAt);
      setListError(null);
    } catch (e) {
      setListError(chatErrorText(e, ''));
    }
  }, [api, applyInbox, chatErrorText]);

  // Drafts reach the server, and so this person's other devices, while Chat is open.
  useEffect(() => {
    setDraftSend(api.draft);
    const leaving = () => document.visibilityState === 'hidden' && flushChatDrafts();
    document.addEventListener('visibilitychange', leaving);
    return () => {
      document.removeEventListener('visibilitychange', leaving);
      setDraftSend(null);
    };
  }, [api]);
  useEffect(() => {
    let live = true;
    const askedAt = Date.now();
    api.inbox().then(
      (inbox) => live && applyInbox(inbox, askedAt),
      (e: unknown) => live && setListError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, applyInbox, chatErrorText]);
  useLivePoll(() => void loadList(), { every: LIST_MS, everyLive: LIVE_MS, gap: 2000, wants: (n) => n.kind !== 'typing' });
  // What was on its way when the page was closed or reloaded carries on.
  useEffect(() => {
    if (myId > 0) resumeOutbox(myId, outboxSend(api));
  }, [api, myId]);

  const current = items?.find((i) => i.id === selected) ?? null;
  // Not for a channel being read without joining: it sends nothing to this person's devices.
  useChatFocus(current?.kind === 'team' ? selected : null, api.focus);

  // The unread count when a chat opened, for its "n new" line; it stays put while the chat is open.
  const [unreadAtOpen, setUnreadAtOpen] = useState<{ id: number; n: number } | null>(null);
  if (selected !== null && items !== null && unreadAtOpen?.id !== selected) {
    setUnreadAtOpen({ id: selected, n: items.find((i) => i.id === selected)?.unread ?? 0 });
  }

  const open = useCallback(
    (id: number | null) => {
      if (screens) {
        if (id === null) backScreen();
        else openScreen(chatAddress({ chat: id }));
        return;
      }
      router.replace(id === null ? '/chat' : `/chat?c=${id}`, {
        scroll: false,
      });
    },
    [router, screens, backScreen, openScreen]
  );

  const show = useCallback(
    (next: ListView) => {
      setCameFrom(null);
      if (screens) openScreen(chatAddress({ view: next }));
      else router.replace(`/chat?view=${next}`, { scroll: false });
    },
    [router, screens, openScreen]
  );
  const openPlace = useCallback(
    (place: ChatPlace) => {
      if (view !== null) setCameFrom({ view, chatId: place.chatId, words: place.words ?? [] });
      const where: ChatAddress = { chat: place.chatId, customer: place.customer, message: place.message, thread: place.thread };
      if (screens) {
        // Back from the thread shows its conversation.
        if (place.thread !== undefined) openScreen(chatAddress({ ...where, message: place.thread, thread: undefined }));
        openScreen(chatAddress(where));
        return;
      }
      // Pushed, so the browser's Back returns to the list it came from.
      router.push(chatAddress(where), { scroll: false });
    },
    [router, view, screens, openScreen]
  );
  const searchFor = useCallback(
    (q: string) => {
      setAsked({ ...NOTHING_ASKED, q });
      // The words moved to the search; the list shows every chat again.
      setQuery('');
      show('search');
    },
    [show]
  );
  const back = () => {
    if (screens) backScreen();
    else if (cameFrom !== null && cameFrom.chatId === selected) show(cameFrom.view);
    else open(null);
  };

  useNewIntent('ask', ({ text, target }) => {
    if (target === undefined) return;
    void (async () => {
      try {
        // Opens the direct chat, or starts it: one per person and agent, as New chat does.
        const started = await api.direct({ agent_id: target });
        setAskDraft({ chatId: started.id, text });
        void loadList();
        open(started.id);
      } catch (e) {
        setListError(chatErrorText(e, ''));
      }
    })();
  });

  // ⌘K picked a person: open the direct chat with them, or start it.
  const withPerson = Number(params.get('with') ?? '') || null;
  useEffect(() => {
    if (withPerson === null) return;
    let live = true;
    api.direct({ profile_id: withPerson }).then(
      (started) => {
        if (!live) return;
        void loadList();
        open(started.id);
      },
      (e: unknown) => live && setListError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, withPerson, loadList, open, chatErrorText]);

  const saveSections = useCallback(
    (next: ChatSections) => {
      setSections(next);
      // The list already shows it; a choice that wasn't saved is made again next time.
      void api.setSections(next).catch(() => undefined);
    },
    [api]
  );

  const pin = useCallback(
    async (id: number, pinned: boolean) => {
      setItems((prev) => prev?.map((i) => (i.id === id ? { ...i, pinned } : i)) ?? prev);
      try {
        await api.pin(id, pinned);
      } catch (e) {
        setListError(chatErrorText(e, ''));
      }
      void loadList();
    },
    [api, loadList, chatErrorText]
  );

  // UC.8, WHIT-1499: what you hear from a chat. Muting a customer chat is 'mentions'.
  const notify = useCallback(
    async (id: number, level: ChatNotify) => {
      setItems((prev) => prev?.map((i) => (i.id === id ? { ...i, notify: level, muted: level !== 'all' } : i)) ?? prev);
      try {
        await api.notify(id, level);
      } catch (e) {
        setListError(chatErrorText(e, ''));
        void loadList();
      }
    },
    [api, loadList, chatErrorText]
  );

  const readCustomer = useCallback(
    (id: number, messageId: number) => {
      void api.readCustomer(id, messageId).then(
        () => {
          setItems((prev) => prev?.map((i) => (i.id === id ? { ...i, unread: 0 } : i)) ?? prev);
          window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
        },
        () => undefined
      );
    },
    [api]
  );

  const saved = useMemo(() => new Set(later.saved.map((s) => s.message_id)), [later.saved]);
  const counts = useMemo(() => {
    const all = items ?? [];
    return {
      unread: all.filter((i) => i.unread > 0).length,
      customers: all.filter((i) => i.kind === 'customer' && i.unread > 0).length,
    };
  }, [items]);

  const visible = useMemo(() => {
    const q = query.trim().toLowerCase();
    return (items ?? []).filter((i) => {
      if (!inTab(i, tab)) return false;
      if (q === '') return true;
      return itemTitle(i, t).toLowerCase().includes(q) || itemPreview(i, t).toLowerCase().includes(q);
    });
  }, [items, tab, query, t]);

  const place: Place | null = selected !== null ? { chat: selected } : privateId !== null ? { privateChat: privateId } : view !== null ? { view } : null;
  const layers = useScreenLayers(place, placeKey, placeLevel, screens && !still);
  // Under an open conversation the list keeps its place, unseen.
  const covered = screens && layers.length === 1 && layers[0].motion === 'still';
  const room = useRoomAboveKeyboard(screens && layers.length === 0);

  if (listError !== null && items === null) {
    return (
      <AreaError
        message={listError || t('error.generic', 'Something went wrong with Chat. Please try again.')}
        retryLabel={t('action.retry', 'Try again')}
        onRetry={() => void loadList()}
      />
    );
  }

  const placePane = (at: Place, isOpen: boolean) => {
    if (at.privateChat !== undefined) {
      const id = at.privateChat;
      if (privateChats.rows === null) {
        return privateChats.failed ? (
          <div className="grid flex-1 content-start justify-items-start gap-4 p-6">
            <Button variant="ghost" size="sm" className="max-sm:min-h-12 md:hidden" onClick={() => open(null)}>
              <Icon name="chevron-left" size={18} />
              {t('action.back', 'Back to chats')}
            </Button>
            <AreaError message={t('private.error.open', 'This chat didn’t open. Check your connection and try again.')} retryLabel={t('action.retry', 'Try again')} onRetry={() => void privateChats.reload()} />
          </div>
        ) : (
          <Opening onBack={back} />
        );
      }
      return (
        <PrivateThread
          key={id}
          api={privateApi}
          // The list leaves out a one to one chat nobody has written in yet.
          type={privateChats.rows.find((r) => r.id === id)?.type ?? 'direct'}
          id={id}
          onBack={() => open(null)}
          onOpen={(next) => void privateChats.reload().then(() => openPrivate(next))}
          onRead={privateChats.seen}
          onChanged={() => void privateChats.reload()}
        />
      );
    }
    if (at.view === 'threads') return <ThreadsView api={api} onOpen={openPlace} onBack={() => open(null)} />;
    if (at.view === 'later') {
      return (
        <LaterView
          key={asPart}
          api={api}
          myId={myId}
          part={asPart === 'scheduled' || asPart === 'drafts' ? asPart : 'saved'}
          onOpen={openPlace}
          onBack={() => open(null)}
          onChanged={() => void loadList()}
        />
      );
    }
    if (at.view === 'search') return <SearchEverywhere api={api} chats={items ?? []} asked={asked} onAsk={setAsked} onOpen={openPlace} onBack={() => open(null)} />;
    if (at.chat === undefined) return null;
    const id = at.chat;
    const item = items?.find((i) => i.id === id) ?? null;
    const kind = item ? item.kind : items === null ? null : ((isOpen ? kindHint : null) ?? 'team');
    if (kind === null) return <Opening onBack={back} />;
    const details = screens ? isOpen && params.get('pane') === 'details' : detailsOpen;
    const customer = kind === 'customer';
    if (customer) {
      return (
        <CustomerChat
          key={id}
          id={id}
          canReply={has('messages:reply')}
          canManage={has('messages:manage')}
          unreadAtOpen={unreadAtOpen?.id === id ? unreadAtOpen.n : 0}
          detailsOpen={details}
          screens={screens}
          moves={!still}
          pinned={item?.pinned ?? false}
          onPin={(pinned) => void pin(id, pinned)}
          muted={item?.muted ?? false}
          onMute={(muted) => void notify(id, muted ? 'mentions' : 'all')}
          onToggleDetails={() => {
            if (!screens) toggleDetails();
            else if (details) backScreen();
            else openScreen(chatAddress({ chat: id, customer, details: true }));
          }}
          onBack={back}
          onChanged={() => void loadList()}
          onRead={(messageId) => readCustomer(id, messageId)}
          toMessage={isOpen ? toMessage : null}
        />
      );
    }
    return (
      <OpenChat
        key={id}
        t={t}
        api={api}
        chatId={id}
        title={item?.title}
        myId={myId}
        layout={layout}
        unreadAtOpen={unreadAtOpen?.id === id ? unreadAtOpen.n : 0}
        pinned={item?.pinned ?? false}
        onPin={(pinned) => void pin(id, pinned)}
        level={item?.notify ?? 'all'}
        onNotify={(level) => void notify(id, level)}
        saved={saved}
        detailsOpen={details}
        onToggleDetails={toggleDetails}
        screens={screens}
        moves={!still}
        onOpenScreen={openScreen}
        onBackScreen={backScreen}
        initialDraft={askDraft?.chatId === id ? askDraft.text : undefined}
        toMessage={isOpen ? toMessage : null}
        toThread={isOpen ? toThread : null}
        found={cameFrom?.chatId === id ? cameFrom.words : NO_WORDS}
        onBack={back}
        onChanged={() => void loadList()}
      />
    );
  };

  return (
    <div
      data-fills-phone=""
      data-chat-phone={screens ? '' : undefined}
      style={room === null ? undefined : { paddingBottom: `max(0px, calc(100dvh - ${room.top + room.height}px))` }}
      className={cn(
        'flex overflow-hidden bg-card',
        // On a phone it takes the room between the bars, whatever stands above it (globals.css).
        screens ? 'absolute inset-0' : 'relative h-[calc(100dvh-8.5rem)] min-h-[32rem] rounded-card border border-border max-sm:h-[calc(100dvh-10.25rem-env(safe-area-inset-bottom))] max-sm:min-h-0 max-sm:rounded-none max-sm:border-0'
      )}
    >
      <ChatList
        t={t}
        api={api}
        myId={myId}
        items={items}
        visible={visible}
        selected={selected}
        tab={tab}
        counts={counts}
        customersOn={customersOn}
        query={query}
        onTab={setTab}
        onQuery={setQuery}
        onOpen={open}
        onNew={() => setStarting('direct')}
        sections={sections}
        onSections={saveSections}
        onBrowse={() => setBrowsing(true)}
        view={view}
        threadsUnread={threadsUnread}
        onThreads={() => show('threads')}
        later={later}
        onLater={() => show('later')}
        onSearch={searchFor}
        phone={screens}
        covered={covered}
        hidden={!screens && (selected !== null || view !== null || privateId !== null)}
        below={<PrivateStaffSection api={privateApi} chats={privateChats} selected={privateId} onOpen={openPrivate} />}
      />
      <div className={cn('relative min-w-0 flex-1', screens ? 'contents' : layers.length === 0 ? 'hidden md:flex' : 'flex')}>
        {layers.map((layer) => (
          <PhoneScreen key={layer.key} on={screens} motion={layer.motion}>
            {placePane(layer.item, layer.item === place)}
          </PhoneScreen>
        ))}
        {layers.length === 0 && !screens && (
          <div className="grid flex-1 place-items-center p-8">
            <EmptyState
              icon={<Icon name="comment" size={28} />}
              title={t('empty.title', 'Choose a chat')}
              description={
                customersOn
                  ? t('empty.descriptionAll', 'Your team, your customers and your agents are on the left. Start a chat to talk to someone.')
                  : t('empty.description', 'Chats with people and agents appear on the left. Start one to talk to your team.')
              }
              action={
                <Button variant="outline" icon="plus" onClick={() => setStarting('direct')}>
                  {t('new.action', 'New chat')}
                </Button>
              }
            />
          </div>
        )}
      </div>
      {browsing && (
        <ChannelBrowser
          api={api}
          onOpen={(id) => {
            setBrowsing(false);
            open(id);
          }}
          onJoined={() => void loadList()}
          onNew={() => {
            setBrowsing(false);
            setStarting('channel');
          }}
          onClose={() => setBrowsing(false)}
        />
      )}
      {starting !== null && (
        <NewChatDialog
          open
          initialKind={starting}
          onOpenChange={(o) => !o && setStarting(null)}
          api={api}
          myId={myId}
          customers={customersOn && has('messages:reply')}
          onStarted={(id) => {
            setStarting(null);
            void loadList();
            open(id);
          }}
        />
      )}
    </div>
  );
}

// ── The list ─────────────────────────────────────────────────────────────────

/** What is open beside the list, or over it on a phone. */
interface Place {
  chat?: number;
  privateChat?: number;
  view?: ListView;
}
const placeKey = (at: Place): string => (at.chat !== undefined ? `c${at.chat}` : at.privateChat !== undefined ? `p${at.privateChat}` : `v${at.view}`);
/** A conversation opens on top of Threads, Later and the search. */
const placeLevel = (at: Place): number => (at.view !== undefined ? 1 : 2);

/** A conversation on its way: its name if the list has it, and the way back. */
function Opening({ title, onBack }: { title?: string | null; onBack: () => void }) {
  return (
    <div className="flex min-w-0 flex-1 flex-col">
      <OpeningHeader title={title} onBack={onBack} />
      <div className="grid content-start gap-3 p-6" aria-busy="true">
        <Skeleton className="h-10 w-2/3" />
        <Skeleton className="h-64 w-full" />
      </div>
    </div>
  );
}

/** The list's tabs (UC.1). Customers shows only to people who may read customer conversations. */
/** What takes the open chat's place. */
type ListView = 'threads' | 'later' | 'search';
const NOTHING_LATER: ChatLaterSummary = { due: 0, not_sent: 0, saved: [], drafts: [] };
type Tab = 'all' | 'unread' | 'customers' | 'team' | 'groups' | 'agents';

function inTab(i: ChatInboxItem, tab: Tab): boolean {
  switch (tab) {
    case 'unread':
      return i.unread > 0;
    case 'customers':
      return i.kind === 'customer';
    case 'team':
      return i.kind === 'team' && !isAgentChat(i);
    case 'groups':
      return i.kind === 'team' && i.type === 'group';
    case 'agents':
      return i.kind === 'team' && (isAgentChat(i) || i.agents_count > 0);
    default:
      return true;
  }
}

function itemTitle(i: ChatInboxItem, t: TranslateFn): string {
  if (i.kind === 'team') return i.title;
  return i.title || t('customer.visitor', 'Website visitor');
}

function itemPreview(i: ChatInboxItem, t: TranslateFn): string {
  if (i.kind === 'team') return preview(i, t);
  const m = i.last_message;
  if (!m) return i.subject ?? '';
  if (m.from === 'customer') return m.body;
  return t('list.teamWrote', '{name}: {text}', { name: m.author?.name.split(' ')[0] ?? t('list.team', 'Team'), text: m.body });
}

const NO_WORDS: string[] = [];

/** A row of the chat list that isn't a chat. */
const LIST_LINK =
  'flex h-11 w-full items-center gap-2.5 border-s-[3px] border-transparent px-3.5 text-start text-sm hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring max-sm:h-12 max-sm:text-base';

function ChatList({
  t,
  api,
  myId,
  items,
  visible,
  selected,
  tab,
  counts,
  customersOn,
  query,
  onTab,
  onQuery,
  onOpen,
  onNew,
  sections,
  onSections,
  onBrowse,
  view,
  threadsUnread,
  onThreads,
  later,
  onLater,
  onSearch,
  phone,
  covered,
  hidden,
  below,
}: {
  t: TranslateFn;
  api: ChatApi;
  myId: number;
  items: ChatInboxItem[] | null;
  visible: ChatInboxItem[];
  selected: number | null;
  tab: Tab;
  counts: { unread: number; customers: number };
  customersOn: boolean;
  query: string;
  onTab: (tab: Tab) => void;
  onQuery: (q: string) => void;
  onOpen: (id: number) => void;
  onNew: () => void;
  sections: ChatSections;
  onSections: (next: ChatSections) => void;
  onBrowse: () => void;
  view: ListView | null;
  threadsUnread: number;
  onThreads: () => void;
  later: ChatLaterSummary;
  onLater: () => void;
  /** Search the messages of every chat for these words. */
  onSearch: (q: string) => void;
  /** Chat has the whole phone: the chats come first, the newest on top. */
  phone: boolean;
  /** A conversation lies over it. */
  covered: boolean;
  hidden: boolean;
  /** Under every chat of the team: private chats. */
  below: ReactNode;
}) {
  // Looking for something, or at one kind of chat: one list, so nothing hides in a folded section.
  const inSections = tab === 'all' && query.trim() === '';
  const drafts = new Map(later.drafts.filter((d) => d.thread_root === null).map((d) => [d.chat_id, d.body]));
  const row = (i: ChatInboxItem) => <ListRow item={i} active={i.id === selected} draft={i.id === selected ? undefined : drafts.get(i.id)} onOpen={() => onOpen(i.id)} t={t} />;
  const tabs: { value: Tab; label: string; count?: number }[] = [
    { value: 'all', label: t('tab.all', 'All') },
    { value: 'unread', label: t('tab.unread', 'Unread'), count: counts.unread },
    ...(customersOn ? [{ value: 'customers' as const, label: t('tab.customers', 'Customers'), count: counts.customers }] : []),
    { value: 'team', label: t('tab.team', 'Team') },
    { value: 'groups', label: t('tab.groups', 'Groups') },
    { value: 'agents', label: t('tab.agents', 'Agents and bots') },
  ];

  // On a phone Threads and Later stand over the chats only while something in them waits; the menu always has them.
  const showThreads = !phone || threadsUnread > 0;
  const showLater = !phone || later.due + later.not_sent > 0;
  const starred = visible.filter((i) => i.pinned);
  const others = visible.filter((i) => !i.pinned);

  return (
    <nav
      aria-label={t('list.label', 'Chats')}
      className={cn('flex min-h-0 w-full shrink-0 flex-col md:w-[21.25rem]', !phone && 'border-e border-border', hidden && 'hidden md:flex', covered && 'invisible')}
    >
      <header className={cn('grid gap-3 px-4 pt-4 pb-3', phone && 'gap-1 pt-2 pb-2')}>
        <div className="flex items-center gap-2">
          <h1 className="flex-1 text-xl font-semibold">{t('title', 'Chat')}</h1>
          {phone && <ListMenu api={api} myId={myId} onThreads={onThreads} onLater={onLater} onBrowse={onBrowse} />}
          <IconButton tooltip={phone ? 'bottom-end' : 'bottom'} icon="edit" label={t('new.action', 'New chat')} className={cn(phone && '[&_button]:size-12')} onClick={onNew} />
        </div>
        {!phone && <MyStatus api={api} myId={myId} />}
        {/* On a phone the app's own search has it, by the thumb (PW.12). */}
        <SearchField
          value={query}
          onValueChange={onQuery}
          onSearch={onSearch}
          label={t('list.search', 'Search chats')}
          clearLabel={t('list.clear', 'Clear search')}
          placeholder={t('list.search', 'Search chats')}
        />
        {/* The kinds that don't fit go into More (WHIT-1815). */}
        <Tabs value={tab} onValueChange={(next) => onTab(next as Tab)} className="min-w-0">
          <TabsList variant="chips" aria-label={t('list.show', 'Show')}>
            {tabs.map((tb) => (
              <TabsTrigger key={tb.value} value={tb.value}>
                {tb.label}
                {tb.count !== undefined && tb.count > 0 && <span>{tb.count}</span>}
              </TabsTrigger>
            ))}
          </TabsList>
        </Tabs>
      </header>
      <div className="min-h-0 flex-1 overflow-y-auto pb-3">
        {query.trim() !== '' ? (
          <button type="button" onClick={() => onSearch(query)} className={LIST_LINK}>
            <Icon name="search" size={16} />
            <span className="min-w-0 truncate">{t('find.for', 'Search messages for “{words}”', { words: query.trim() })}</span>
          </button>
        ) : (
          tab === 'all' && (
            <>
              {showThreads && <ViewLink icon="comment" label={t('threads.title', 'Threads')} on={view === 'threads'} count={threadsUnread} countLabel={t('list.unread', '{count} unread', { count: String(threadsUnread) })} onOpen={onThreads} />}
              {showLater && <ViewLink
                icon="clock"
                label={t('later.title', 'Later')}
                on={view === 'later'}
                count={later.due + later.not_sent}
                countLabel={t('later.waiting', '{count} waiting for you', { count: String(later.due + later.not_sent) })}
                onOpen={onLater}
              />}
            </>
          )
        )}
        {items === null ? (
          <div className="grid gap-2 p-3" aria-busy="true">
            {[0, 1, 2, 3].map((i) => (
              <Skeleton key={i} className="h-12 w-full" />
            ))}
          </div>
        ) : inSections && phone ? (
          <>
            {starred.length > 0 && <PhoneChats title={t('section.starred', 'Starred')} items={starred} row={row} />}
            {others.length > 0 && <PhoneChats title={starred.length > 0 ? t('list.others', 'All chats') : null} items={others} row={row} />}
            {visible.length === 0 && <p className="p-4 text-sm text-muted-foreground">{t('list.none', 'No chats yet. Start one with the pencil at the top.')}</p>}
          </>
        ) : inSections ? (
          <ChatSectionList items={visible} selected={selected} sections={sections} onSections={onSections} onBrowse={onBrowse} row={row} />
        ) : visible.length === 0 ? (
          <p className="p-4 text-sm text-muted-foreground">{t('list.noMatch', 'No chats match.')}</p>
        ) : (
          <ul>
            {[...visible.filter((i) => i.pinned), ...visible.filter((i) => !i.pinned)].map((i) => (
              <li key={i.id}>{row(i)}</li>
            ))}
          </ul>
        )}
        {items !== null && inSections && below}
      </div>
    </nav>
  );
}

function PhoneChats({ title, items, row }: { title: string | null; items: ChatInboxItem[]; row: (item: ChatInboxItem) => ReactNode }) {
  return (
    <section>
      {title !== null && <h2 className="px-4 pt-2 pb-0.5 text-sm font-medium text-muted-foreground">{title}</h2>}
      <ul>
        {items.map((i) => (
          <li key={i.id}>{row(i)}</li>
        ))}
      </ul>
    </section>
  );
}

/** What stands over the list on a computer, by name behind one button on a phone. */
function ListMenu({ api, myId, onThreads, onLater, onBrowse }: { api: ChatApi; myId: number; onThreads: () => void; onLater: () => void; onBrowse: () => void }) {
  const t = useTranslation('chat');
  const status = useStatusOf()(myId);
  const line = useStatusLine();
  const [choosing, setChoosing] = useState(false);
  return (
    <>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button type="button" variant="ghost" size="icon" className="size-12 text-xl" aria-label={t('list.more', 'Threads, Later and your status')}>
            {status ? <span aria-hidden="true">{statusEmoji(status)}</span> : <Icon name="more" size={18} />}
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" className="max-w-[min(20rem,90vw)]">
          <DropdownMenuItem className="min-h-12" onSelect={onThreads}>
            <Icon name="comment" size={18} />
            {t('threads.title', 'Threads')}
          </DropdownMenuItem>
          <DropdownMenuItem className="min-h-12" onSelect={onLater}>
            <Icon name="clock" size={18} />
            {t('later.title', 'Later')}
          </DropdownMenuItem>
          <DropdownMenuItem className="min-h-12" onSelect={onBrowse}>
            <Icon name="search" size={18} />
            {t('channels.browse', 'All channels')}
          </DropdownMenuItem>
          <DropdownMenuItem className="min-h-12" onSelect={() => setChoosing(true)}>
            <Icon name="user" size={18} />
            <span dir="auto" className="min-w-0 truncate">
              {status ? line(status) || t('status.yours', 'Your status') : t('status.set', 'Set a status')}
            </span>
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
      {choosing && <StatusDialog api={api} status={status} onClose={() => setChoosing(false)} />}
    </>
  );
}

/** Threads and Later, above the chats. */
function ViewLink({ icon, label, on, count, countLabel, onOpen }: { icon: IconName; label: string; on: boolean; count: number; countLabel: string; onOpen: () => void }) {
  return (
    <button type="button" onClick={onOpen} aria-current={on ? 'true' : undefined} className={cn(LIST_LINK, on && 'border-primary bg-primary-tint hover:bg-primary-tint')}>
      <Icon name={icon} size={16} />
      <span className={cn('flex-1', count > 0 && 'font-semibold')}>{label}</span>
      {count > 0 && (
        <span className="grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1.5 text-xs font-normal text-primary-foreground" aria-label={countLabel}>
          {count}
        </span>
      )}
    </button>
  );
}

/** Minutes, hours or days since, for the "Waiting 12 min" tag. */
function waitingFor(since: string, t: TranslateFn): string {
  const minutes = Math.max(1, Math.round((Date.now() - new Date(since).getTime()) / 60000));
  if (minutes < 60) return t('list.waitingMin', 'Waiting {n} min', { n: String(minutes) });
  const hours = Math.round(minutes / 60);
  if (hours < 24) return t('list.waitingHours', 'Waiting {n} h', { n: String(hours) });
  return t('list.waitingDays', 'Waiting {n} d', { n: String(Math.round(hours / 24)) });
}

function ListRow({ item, active, draft, onOpen, t }: { item: ChatInboxItem; active: boolean; draft?: string; onOpen: () => void; t: TranslateFn }) {
  const when = useListTime()(item.last_message_at);
  const ta = useTranslation('admin');
  const title = itemTitle(item, t);
  const line = itemPreview(item, t);
  const agent = isAgentChat(item);
  const activeNow = useIsActive()(otherPerson(item));

  return (
    <button
      type="button"
      onClick={onOpen}
      aria-current={active ? 'true' : undefined}
      className={cn(
        'grid w-full grid-cols-[2.5rem_minmax(0,1fr)_auto] items-center gap-3 border-s-[3px] border-transparent px-3.5 py-2.5 text-start hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
        active && 'border-primary bg-primary-tint hover:bg-primary-tint'
      )}
    >
      {item.kind === 'customer' ? (
        <CustomerAvatar name={title} contactId={item.contact.id} personId={item.customer?.id} channel={item.channel} size={40} label={channelName(item.channel, ta)} />
      ) : (
        <ChatIcon chat={item} size={40} />
      )}
      <span className="min-w-0">
        <span className="flex min-w-0 items-center gap-1.5">
          <span className={cn('truncate', item.unread > 0 ? 'font-semibold' : 'font-medium')}>{title}</span>
          {activeNow && <span className="sr-only">{t('active.now', 'Active now')}</span>}
          <StatusMark profileId={otherPerson(item)} />
          {agent && <AgentTag t={t} />}
          {item.kind === 'customer' && item.waiting_since && (
            <Badge variant="warning" className="shrink-0">
              {waitingFor(item.waiting_since, t)}
            </Badge>
          )}
          {item.kind === 'customer' && item.status === 'closed' && (
            <Badge variant="outline" className="shrink-0">
              {ta('messages.status.closed', 'Closed')}
            </Badge>
          )}
        </span>
        <span dir="auto" className="block truncate text-start text-sm text-muted-foreground">
          {draft !== undefined && item.unread === 0 ? (
            <>
              <span className="font-medium text-foreground">{t('list.draft', 'Draft:')}</span> {plainChatText(draft)}
            </>
          ) : (
            line
          )}
        </span>
      </span>
      <span className="grid justify-items-end gap-1 self-start pt-0.5">
        {when && <span className={cn('text-xs', item.unread > 0 ? 'font-medium text-primary' : 'text-muted-foreground')}>{when}</span>}
        <span className="flex items-center gap-1">
          {item.kind === 'customer' && item.assignee && (
            <span title={item.assignee.name} className="inline-flex">
              <Avatar name={item.assignee.name} personId={item.assignee.id} size={20} />
              <span className="sr-only">{item.assignee.name}</span>
            </span>
          )}
          {item.muted && (
            <span role="img" aria-label={t('mute.muted', 'Muted')} className="text-muted-foreground">
              <Icon name="notification" size={14} />
            </span>
          )}
          {item.unread > 0 && (
            <span
              className="grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1.5 text-xs text-primary-foreground"
              aria-label={t('list.unread', '{count} unread', { count: String(item.unread) })}
            >
              {item.unread}
            </span>
          )}
        </span>
      </span>
    </button>
  );
}

/** A person's first name; a program's whole name. */
function shortName(a: ChatAuthor): string {
  return a.type === 'bot' ? a.name : a.name.split(' ')[0];
}

function preview(c: ChatSummary, t: TranslateFn): string {
  const m = c.last_message;
  if (!m) return '';
  if (m.body === '' && m.block) {
    const line = m.block.type === 'poll' ? t('poll.line', 'Poll: {question}', { question: m.block.question }) : m.block.title;
    return !m.author || c.type === 'direct' ? line : `${shortName(m.author)}: ${line}`;
  }
  if (m.body === '' && (m.attachments?.length ?? 0) > 0) {
    const line = attachmentsLine(t, m.attachments);
    return !m.author || c.type === 'direct' ? line : `${shortName(m.author)}: ${line}`;
  }
  if (m.kind === 'line') return `${m.author?.name ?? ''} ${m.body}`.trim();
  if (m.kind === 'system') return systemText(m, t);
  const words = plainChatText(messageWords(m, t));
  if (!m.author || c.type === 'direct') return words;
  return `${shortName(m.author)}: ${words}`;
}

function linkIcon(type: string | undefined): IconName {
  return type === 'board' ? 'kanban' : type === 'meeting' ? 'meeting' : type === 'record' ? 'document' : 'users';
}

/** The other person in a direct chat between two people. */
function otherPerson(chat: { type?: string; with?: ChatMember | null }): number | null {
  return chat.type === 'direct' && chat.with?.type === 'person' ? chat.with.profile_id : null;
}

function ChatIcon({ chat, size }: { chat: Pick<ChatSummary, 'type' | 'with' | 'link' | 'title' | 'channel_info'>; size: number }) {
  const isActive = useIsActive();
  if (chat.type === 'channel') return <ChannelGlyph visibility={chat.channel_info?.visibility ?? 'public'} size={size} />;
  if (chat.type === 'direct' && chat.with) {
    return <Avatar name={chat.with.name} kind={chat.with.type === 'agent' ? 'agent' : 'person'} personId={chat.with.type === 'person' ? chat.with.profile_id : null} size={size} status={isActive(otherPerson(chat)) ? 'online' : undefined} />;
  }
  return (
    <span aria-hidden="true" className="grid shrink-0 place-items-center rounded-full bg-muted text-foreground" style={{ width: size, height: size }}>
      <Icon name={linkIcon(chat.link?.type)} size={18} />
    </span>
  );
}

// ── The open chat ────────────────────────────────────────────────────────────

/** Whether the reader writes in this chat; always, outside channels. */
function canPostIn(chat: ChatDetail): boolean {
  return chat.channel_info?.can_post ?? true;
}

/** In a channel for announcements others still reply in threads; nobody writes in an archived one. */
function canReplyIn(chat: ChatDetail): boolean {
  const info = chat.channel_info ?? null;
  return info === null || (info.joined && !info.archived);
}

/** What the right pane shows for a team chat (UC.2): its people and agents, a thread, or search. */
type Side = { kind: 'details' } | { kind: 'thread'; rootId: number } | { kind: 'search' } | null;

const sideKey = (side: NonNullable<Side>): string => (side.kind === 'thread' ? `t${side.rootId}` : side.kind);

function OpenChat({
  t,
  api,
  chatId,
  myId,
  layout: chosenLayout,
  unreadAtOpen,
  pinned,
  onPin,
  level,
  onNotify,
  saved,
  detailsOpen,
  onToggleDetails,
  title,
  screens,
  moves,
  onOpenScreen,
  onBackScreen,
  initialDraft,
  toMessage,
  toThread,
  found,
  onBack,
  onChanged,
}: {
  t: TranslateFn;
  api: ChatApi;
  chatId: number;
  myId: number;
  level: ChatNotify;
  onNotify: (level: ChatNotify) => void;
  /** The messages kept for later. */
  saved: ReadonlySet<number>;
  layout: ChatLayoutChoice;
  /** Unread lines when the chat opened: the "n new" line goes above them. */
  unreadAtOpen: number;
  pinned: boolean;
  onPin: (pinned: boolean) => void;
  detailsOpen: boolean;
  onToggleDetails: () => void;
  /** Its name from the list, until it has opened. */
  title?: string | null;
  /** On a phone the thread and the details are screens of their own, in the address (WHIT-2295). */
  screens: boolean;
  moves: boolean;
  onOpenScreen: (address: string) => void;
  onBackScreen: (steps?: number) => void;
  /** Words to start the message box with (⌘K `/ask`). */
  initialDraft?: string;
  /** Open at this message, or with this thread beside the chat (WHIT-1498). */
  toMessage: number | null;
  toThread: number | null;
  /** Words to mark in that message. */
  found: string[];
  onBack: () => void;
  onChanged: () => void;
}) {
  const chatErrorText = useChatErrorText();
  const [chat, setChat] = useState<ChatDetail | null>(null);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [adding, setAdding] = useState<'person' | 'agent' | null>(null);
  const [managing, setManaging] = useState(false);
  const [programs, setPrograms] = useState(false);
  const [news, setNews] = useState(false);
  const [leaving, setLeaving] = useState(false);
  const [focusAgent, setFocusAgent] = useState<number | null>(null);
  const [readMarks, setReadMarks] = useState<ChatReadMark[]>([]);
  const [typing, setTyping] = useState<string[]>([]);
  const [pins, setPins] = useState<ChatMessage[]>([]);
  const [beside, setBeside] = useState<Side>(toThread !== null ? { kind: 'thread', rootId: toThread } : detailsOpen ? { kind: 'details' } : null);
  const side: Side = !screens ? beside : toThread !== null ? { kind: 'thread', rootId: toThread } : detailsOpen ? { kind: 'details' } : null;
  const setSide = useCallback(
    (next: Side) => {
      setBeside(next);
      if (!screens) return;
      if (next === null) onBackScreen();
      else onOpenScreen(chatAddress(next.kind === 'thread' ? { chat: chatId, thread: next.rootId } : { chat: chatId, details: true }));
    },
    [screens, chatId, onOpenScreen, onBackScreen]
  );
  const sides = useScreenLayers(side, sideKey, () => 1, screens && moves);
  const sideCovers = screens && sides.length === 1 && sides[0].motion === 'still';
  const [replyTo, setReplyTo] = useState<ChatMessage | null>(null);
  const [editing, setEditing] = useState<ChatMessage | null>(null);
  const [highlight, setHighlight] = useState<{ id: number; words: string[] } | null>(null);
  // UC.9: Forward to another chat, and Turn into a task through Taskaat.
  const [forwarding, setForwarding] = useState<ChatMessage | null>(null);
  const [tasking, setTasking] = useState<ChatMessage | null>(null);
  const [reminding, setReminding] = useState<ChatMessage | null>(null);
  const canTask = useActionPermission('tasks:write').allowed;
  const { addToast } = useToast();
  // The first unread line when the chat opened; it stays put while the chat is open.
  const [newFrom, setNewFrom] = useState<number | null>(null);
  // Older messages load as the reader scrolls up.
  const [earlier, setEarlier] = useState(false);
  const [loadingEarlier, setLoadingEarlier] = useState(false);
  const isActive = useIsActive();
  const statusOf = useStatusOf();
  const statusLine = useStatusLine();
  const lastId = useRef(0);
  const readMark = useRef(0);
  // Marked unread: what is on screen isn't read again until the chat is opened again.
  const keptUnread = useRef(false);
  const since = useRef<string | null>(null);

  const merge = useCallback((incoming: ChatMessage[]) => {
    if (incoming.length === 0) return;
    setMessages((prev) => {
      const byId = new Map(prev.map((m) => [m.id, m]));
      // Thread-only replies live in the thread pane, not the chat.
      for (const m of incoming) if (m.thread_root_id === null || m.in_chat) byId.set(m.id, m);
      return [...byId.values()].sort((a, b) => a.id - b.id);
    });
    lastId.current = Math.max(lastId.current, ...incoming.map((m) => m.id));
  }, []);

  const apply = useCallback((detail: ChatDetail) => {
    setChat(detail);
    setMessages(detail.messages);
    setEarlier(detail.has_earlier);
    lastId.current = detail.messages.reduce((max, m) => Math.max(max, m.id), 0);
  }, []);

  const load = useCallback(async () => {
    try {
      apply(await api.show(chatId));
      setError(null);
    } catch (e) {
      setError(chatErrorText(e, ''));
    }
  }, [api, chatId, apply, chatErrorText]);

  useEffect(() => {
    let live = true;
    api.show(chatId).then(
      (detail) => live && apply(detail),
      (e: unknown) => live && setError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, chatId, apply, chatErrorText]);

  if (newFrom === null && chat !== null) {
    const fromOthers = messages.filter((m) => m.kind === 'message' && !(m.author?.type === 'person' && m.author.profile_id === myId));
    const first = unreadAtOpen > 0 ? fromOthers[Math.max(0, fromOthers.length - unreadAtOpen)] : undefined;
    setNewFrom(first ? first.id : 0);
  }

  const refreshMembers = useCallback(async () => {
    try {
      const detail = await api.show(chatId);
      setChat(detail);
      merge(detail.messages);
    } catch (e) {
      setNotice(chatErrorText(e, ''));
    }
  }, [api, chatId, merge, chatErrorText]);

  const known = useRef(new Set<number>());
  useEffect(() => {
    known.current = new Set(chat?.members.flatMap((m) => (m.type === 'person' ? [m.profile_id] : [])));
  }, [chat]);

  // One poll brings new lines, changed ones (edits, deletes, reactions, pins,
  // thread replies), read marks for Seen, who is typing and the pins.
  const poll = useCallback(async () => {
    try {
      const state = await api.state(chatId, lastId.current, since.current);
      merge(state.messages);
      if (state.changed.length > 0) {
        setMessages((prev) => prev.map((m) => state.changed.find((c) => c.id === m.id) ?? m));
      }
      setReadMarks(state.read_marks);
      setTyping(state.typing);
      setPins(state.pinned);
      since.current = state.now;
      // Someone changed the chat, or someone new wrote in it: who is in it and what may be done here changed too.
      if (state.messages.some((m) => m.kind === 'system' || (m.author?.profile_id !== undefined && !known.current.has(m.author.profile_id)))) {
        void refreshMembers();
      }
    } catch (e) {
      // No longer in this chat: what is on screen isn't theirs to read on.
      if (e instanceof ChatError && e.status === 404) setError(chatErrorText(e, ''));
      // Any other missed poll is retried by the next one.
    }
  }, [api, chatId, merge, refreshMembers, chatErrorText]);
  useEffect(() => {
    if (chat !== null) void poll();
  }, [chat, poll]);
  // Someone typing shows for a few seconds, and a link is looked at in as many, so then it is asked about as often as without live updates.
  useLivePoll(() => void poll(), { every: THREAD_MS, everyLive: typing.length > 0 || messages.some(awaitsPreview) ? THREAD_MS : LIVE_MS, gap: 300, wants: (n) => n.chat === chatId, on: chat !== null && error === null });

  // Delivered from the outbox: the real line takes the place of the one drawn here.
  useEffect(
    () =>
      onDelivered((m, item) => {
        if (item.chatId !== chatId) return;
        if (m.in_chat) merge([m]);
        onChanged();
      }),
    [chatId, merge, onChanged]
  );
  const myName = chat?.members.find((m) => m.type === 'person' && m.profile_id === myId)?.name ?? '';
  const pending = usePendingLines(api, myId, myName, chatId, null, messages);

  // Mark what is on screen as read.
  useEffect(() => {
    if (lastId.current > readMark.current && chat && chat.my_member_id !== null && !keptUnread.current) {
      readMark.current = lastId.current;
      void api.read(chatId, lastId.current).then(onChanged, () => undefined);
    }
  }, [messages, chat, api, chatId, onChanged]);

  const replace = useCallback((m: ChatMessage) => {
    setMessages((prev) => prev.map((x) => (x.id === m.id ? m : x)));
    setPins((prev) => (m.pinned ? [m, ...prev.filter((p) => p.id !== m.id)] : prev.filter((p) => p.id !== m.id)));
  }, []);

  const oldest = messages[0]?.id;
  const loadEarlier = useCallback(async () => {
    if (oldest === undefined) return;
    setLoadingEarlier(true);
    try {
      const page = await api.before(chatId, oldest);
      setEarlier(page.length > 0);
      merge(page);
    } catch (e) {
      // The button above the messages stays, to try again.
      setNotice(chatErrorText(e, ''));
    } finally {
      setLoadingEarlier(false);
    }
  }, [api, chatId, merge, oldest, chatErrorText]);

  // Scroll to a message in place (a quote, a pin, a search result), loading earlier pages when it is further back.
  const goTo = useCallback(
    async (id: number, words: string[] = NO_WORDS) => {
      setHighlight({ id, words });
      let first = messages[0]?.id;
      const older: ChatMessage[] = [];
      while (first !== undefined && first > id && older.length < GO_BACK) {
        try {
          const page = await api.before(chatId, first, 100);
          if (page.length === 0) {
            setEarlier(false);
            break;
          }
          older.unshift(...page);
          first = page[0].id;
        } catch {
          break;
        }
      }
      // The thread scrolls to it once it is drawn.
      merge(older);
    },
    [api, chatId, merge, messages]
  );

  // Opened at a message, or sent to another one of the same chat: once the chat is here.
  const went = useRef<number | null>(null);
  const ready = chat !== null;
  useEffect(() => {
    if (!ready || went.current === toMessage || toMessage === null || toThread !== null) return;
    went.current = toMessage;
    void goTo(toMessage, found);
  }, [ready, toMessage, toThread, found, goTo]);

  const info = chat?.channel_info ?? null;
  const canPost = chat === null || canPostIn(chat);
  const canReply = chat === null || canReplyIn(chat);
  const joined = chat !== null && chat.my_member_id !== null;
  const layout: ChatLayout = chosenLayout === 'auto' ? (info !== null ? 'rows' : 'bubbles') : chosenLayout;

  const actions: MessageActions = useMemo(
    () => ({
      readOnly: !canReply,
      onReply: (m) => {
        if (!canPost) {
          setSide({ kind: 'thread', rootId: m.thread_root_id ?? m.id });
          return;
        }
        setEditing(null);
        setReplyTo(m);
      },
      onThread: (m) => setSide({ kind: 'thread', rootId: m.thread_root_id ?? m.id }),
      onReact: (m, emoji) => {
        api.react(m.id, emoji).then(replace, (e: unknown) => setNotice(chatErrorText(e, '')));
      },
      onPin: (m, on) => {
        api.pinMessage(m.id, on).then(replace, (e: unknown) => setNotice(chatErrorText(e, '')));
      },
      onCopy: (m) => {
        void navigator.clipboard?.writeText(messageWords(m, t)).catch(() => undefined);
      },
      onEdit: (m) => {
        setReplyTo(null);
        setEditing(m);
      },
      onDelete: (m) => {
        api.deleteMessage(m.id).then(replace, (e: unknown) => setNotice(chatErrorText(e, '')));
      },
      onRemovePreview: (m) => {
        api.removePreview(m.id).then(replace, (e: unknown) => setNotice(chatErrorText(e, '')));
      },
      onVote: canReply
        ? (m, choices) => {
            api.vote(m.id, choices).then(replace, (e: unknown) => setNotice(chatErrorText(e, '')));
          }
        : undefined,
      onQuote: (id) => void goTo(id),
      onForward: (m) => setForwarding(m),
      onUnread: joined
        ? (m) => {
            keptUnread.current = true;
            setNewFrom(m.id);
            api.markUnread(m.id).then(onChanged, (e: unknown) => {
              keptUnread.current = false;
              setNotice(chatErrorText(e, ''));
            });
          }
        : undefined,
      onTask: canTask ? (m) => setTasking(m) : undefined,
      saved,
      onSave: (m, keep) => {
        (keep ? api.save(m.id, null) : api.unsave(m.id)).then(
          () => {
            addToast(keep ? t('later.kept', 'Saved. Find it in Later.') : t('later.removed', 'Removed from Later.'), 'success');
            onChanged();
          },
          (e: unknown) => setNotice(chatErrorText(e, ''))
        );
      },
      onRemind: (m) => setReminding(m),
    }),
    [api, t, addToast, replace, goTo, setSide, canTask, canPost, canReply, joined, onChanged, saved, chatErrorText]
  );

  if (error !== null) {
    return (
      <div className="flex min-w-0 flex-1 flex-col">
        <OpeningHeader title={chat?.title ?? title} onBack={onBack} />
        <div className="grid flex-1 place-items-center p-8">
          <AreaError
            message={error || t('error.generic', 'Something went wrong with Chat. Please try again.')}
            retryLabel={t('action.retry', 'Try again')}
            onRetry={() => void load()}
          />
        </div>
      </div>
    );
  }
  if (!chat) return <Opening title={title} onBack={onBack} />;

  const agents = chat.members.filter((m): m is ChatAgentMember => m.type === 'agent');
  const people = chat.members.filter((m) => m.type === 'person');
  const changed = (detail: ChatDetail) => {
    setChat(detail);
    merge(detail.messages);
    onChanged();
  };
  const removeMember = async (memberId: number) => {
    try {
      await api.remove(chat.id, memberId);
      onChanged();
      // Only a public channel can still be read after leaving it.
      if (memberId === chat.my_member_id && info?.visibility !== 'public') {
        // From the details, past the conversation that has gone.
        if (screens && side !== null) onBackScreen(2);
        else onBack();
      } else await refreshMembers();
    } catch (e) {
      setNotice(chatErrorText(e, ''));
    }
  };
  const otherStatus = statusOf(otherPerson(chat));
  const leave = () => {
    if (chat.my_member_id !== null) void removeMember(chat.my_member_id);
  };
  const toggleSide = (kind: 'details' | 'search') => {
    if (kind === 'details' && !screens) onToggleDetails();
    setSide(side?.kind === kind ? null : { kind });
  };

  return (
    <>
      <section aria-label={chatTitle(chat)} className={cn('flex min-h-0 min-w-0 flex-1 flex-col', sideCovers && 'invisible')}>
        <header className="flex items-center gap-2.5 border-b border-border px-4 py-2.5 max-sm:gap-2 max-sm:px-2 max-sm:py-2">
          <IconButton tooltip="bottom" icon="chevron-left" label={t('action.back', 'Back to chats')} className="md:hidden max-sm:[&_button]:size-12" onClick={onBack} />
          <ChatIcon chat={chat} size={36} />
          <div className="min-w-0 flex-1">
            <h1 className="truncate text-base font-semibold">{chat.title}</h1>
            <p dir={chat.type === 'channel' || otherStatus ? 'auto' : undefined} className="truncate text-start text-sm text-muted-foreground">
              {otherStatus && !chat.link
                ? `${statusEmoji(otherStatus)} ${statusLine(otherStatus)}`.trim()
                : isActive(otherPerson(chat)) && !chat.link
                  ? t('active.now', 'Active now')
                  : subtitle(chat, t)}
            </p>
          </div>
          {/* On a phone the header keeps Back, the chat and its details (UC.13); search and pin stay on the computer. */}
          <IconButton tooltip="bottom" icon="search" label={t('search.open', 'Search in this chat')} className="max-sm:hidden" pressed={side?.kind === 'search'} onClick={() => toggleSide('search')} />
          {chat.my_member_id !== null && (
            <IconButton
              tooltip="bottom-end"
              className="max-sm:hidden"
              icon="star"
              label={pinned ? t('pin.off', 'Remove the star') : t('pin.on', 'Star this chat to keep it on top')}
              pressed={pinned}
              onClick={() => onPin(!pinned)}
            />
          )}
          <IconButton
            tooltip="bottom-end"
            className="max-sm:[&_button]:size-12"
            icon={screens ? 'info' : 'users'}
            label={side?.kind === 'details' ? t('details.hide', 'Hide details') : t('details.show', 'Show details')}
            pressed={side?.kind === 'details'}
            onClick={() => toggleSide('details')}
          />
        </header>
        <PinnedBar t={t} pinned={pins} onOpen={(id) => void goTo(id)} />
        <Thread
          t={t}
          chat={chat}
          messages={messages}
          pending={pending}
          myId={myId}
          layout={layout}
          readMarks={readMarks}
          typing={typing}
          newFrom={newFrom}
          highlight={highlight}
          actions={actions}
          earlier={earlier}
          loadingEarlier={loadingEarlier}
          onEarlier={() => void loadEarlier()}
          onMessage={(m) => merge([m])}
          onNotice={setNotice}
          api={api}
        />
        {notice !== null && (
          <p role="alert" className="mx-4 mb-2 rounded-control bg-error-tint px-3 py-2 text-sm text-error-text">
            {notice || t('error.generic', 'Something went wrong with Chat. Please try again.')}
          </p>
        )}
        {info !== null && !canPost && <ChannelNotice chat={chat} info={info} api={api} onChanged={changed} />}
        {canPost && chat.type === 'direct' && <StatusNotice profileId={otherPerson(chat)} name={chat.title} />}
        {canPost && (
          <Composer
            t={t}
            api={api}
            chat={chat}
            myId={myId}
            draftKey={chatDraftKey(myId, chat.id)}
            initialDraft={initialDraft}
            onEditLast={() => {
              const last = [...messages].reverse().find((m) => m.can_edit && m.author?.type === 'person' && m.author.profile_id === myId);
              if (last) actions.onEdit(last);
            }}
            replyTo={replyTo}
            editing={editing}
            onCancelReply={() => setReplyTo(null)}
            onCancelEdit={() => setEditing(null)}
            onSent={(m) => {
              merge([m]);
              setReplyTo(null);
            }}
            onEdited={(m) => {
              replace(m);
              setEditing(null);
            }}
            onError={setNotice}
            onScheduled={onChanged}
          />
        )}
      </section>
      {sides.map((layer) => (
        <PhonePane key={layer.key} on={screens} motion={layer.motion}>
          {layer.item.kind === 'details' && (
            <SidePanel
              t={t}
              api={api}
              level={level}
              onNotify={onNotify}
              onClose={() => toggleSide('details')}
              chat={chat}
              people={people}
              agents={agents}
              myId={myId}
              focusAgent={focusAgent}
              onFocusAgent={setFocusAgent}
              onAdd={(kind) => setAdding(kind)}
              onManage={() => setManaging(true)}
              onNews={() => setNews(true)}
              onPrograms={() => setPrograms(true)}
              onRemove={removeMember}
              onLeave={() => (info?.visibility === 'private' ? setLeaving(true) : leave())}
            />
          )}
          {layer.item.kind === 'thread' && (
            <ThreadPane
              key={layer.item.rootId}
              t={t}
              api={api}
              chat={chat}
              rootId={layer.item.rootId}
              toReply={layer.item.rootId === toThread ? toMessage : null}
              found={found}
              onRead={onChanged}
              myId={myId}
              layout={layout}
              readMarks={readMarks}
              actions={actions}
              onPosted={(m) => {
                if (m.in_chat) merge([m]);
              }}
              onClose={() => setSide(null)}
            />
          )}
          {layer.item.kind === 'search' && (
            <SearchPane t={t} api={api} chat={chat} people={people} onOpen={(id, words) => void goTo(id, words.split(/\s+/))} onClose={() => setSide(null)} />
          )}
        </PhonePane>
      ))}
      {news && <ChannelNewsDialog chat={chat} api={api} onClose={() => setNews(false)} />}
      {programs && <ChannelProgramsDialog chat={chat} api={api} onClose={() => setPrograms(false)} />}
      {managing && info !== null && (
        <ChannelSettingsDialog
          chat={chat}
          info={info}
          api={api}
          onSaved={(detail) => {
            setManaging(false);
            changed(detail);
          }}
          onClose={() => setManaging(false)}
        />
      )}
      <ConfirmAction
        open={leaving}
        onOpenChange={setLeaving}
        title={t('channel.leaveTitle', 'Leave {name}?', { name: nameInSentence(chatTitle(chat)) })}
        description={t('channel.leaveBody', 'It is private, so you won’t see it any more. Someone in it can add you again.')}
        confirmLabel={t('channel.leave', 'Leave this channel')}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant="default"
        onConfirm={() => {
          setLeaving(false);
          leave();
        }}
      />
      {forwarding !== null && (
        <ForwardDialog
          t={t}
          api={api}
          fromChatId={chat.id}
          onClose={() => setForwarding(null)}
          onPick={async (toChatId) => {
            const message = forwarding;
            setForwarding(null);
            try {
              await api.forward(message.id, toChatId);
              addToast(t('forward.done', 'Forwarded.'), 'success');
              onChanged();
            } catch (e) {
              setNotice(chatErrorText(e, t('forward.error', 'It was not forwarded. Please try again.')));
            }
          }}
        />
      )}
      {reminding !== null && (
        <RemindDialog
          onPick={async (at) => {
            await api.save(reminding.id, at);
            addToast(t('later.reminderSet', 'Reminder set. It comes to your Inbox.'), 'success');
            onChanged();
          }}
          onClose={() => setReminding(null)}
        />
      )}
      {tasking !== null && (
        <NewTaskDialog
          initialTitle={taskTitle(messageWords(tasking, t) || (tasking.block?.type === 'poll' ? tasking.block.question : tasking.block?.type === 'record' ? tasking.block.title : ''))}
          initialDetail={t('task.detail', '{text}\n\nFrom {name} in {chat}: {link}', {
            text: messageWords(tasking, t),
            name: tasking.author?.name ?? '',
            chat: chat.title,
            link: `${window.location.origin}/chat?c=${chat.id}&m=${tasking.id}${tasking.thread_root_id !== null && !tasking.in_chat ? `&t=${tasking.thread_root_id}` : ''}`,
          })}
          onClose={() => setTasking(null)}
          onCreated={() => {
            setTasking(null);
            addToast(t('task.done', 'Task created in Taskaat.'), 'success');
          }}
        />
      )}
      {adding !== null && (
        <AddMemberDialog
          open={adding !== null}
          kind={adding ?? 'agent'}
          onOpenChange={(o) => setAdding(o ? adding : null)}
          onKind={setAdding}
          api={api}
          chat={chat}
          myId={myId}
          onAdded={(detail) => {
            setAdding(null);
            setChat(detail);
            merge(detail.messages);
            onChanged();
          }}
        />
      )}
    </>
  );
}

/** A task's title from a message: its first line, kept short. */
function taskTitle(body: string): string {
  const line = body.trim().split('\n')[0] ?? '';
  return line.length > 120 ? `${line.slice(0, 117)}…` : line;
}

/** Forward (UC.9): pick another team chat you are in. */
function ForwardDialog({
  t,
  api,
  fromChatId,
  onClose,
  onPick,
}: {
  t: TranslateFn;
  api: ChatApi;
  fromChatId: number;
  onClose: () => void;
  onPick: (chatId: number) => void;
}) {
  const [chats, setChats] = useState<ChatSummary[] | null>(null);
  const [query, setQuery] = useState('');
  useEffect(() => {
    let live = true;
    api.inbox().then(
      (inbox) => live && setChats(inbox.data.filter((i): i is Extract<ChatInboxItem, { kind: 'team' }> => i.kind === 'team' && i.id !== fromChatId && i.channel_info?.can_post !== false)),
      () => live && setChats([])
    );
    return () => {
      live = false;
    };
  }, [api, fromChatId]);
  const q = query.trim().toLocaleLowerCase();
  const shown = (chats ?? []).filter((c) => q === '' || c.title.toLocaleLowerCase().includes(q));
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[26rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('forward.title', 'Forward to another chat')}</DialogTitle>
          <DialogDescription>{t('forward.hint', 'A copy goes to the chat you pick, marked as forwarded.')}</DialogDescription>
        </DialogHeader>
        <SearchField
          value={query}
          onValueChange={setQuery}
          onSearch={setQuery}
          label={t('forward.search', 'Find a chat')}
          clearLabel={t('list.clear', 'Clear search')}
          placeholder={t('forward.search', 'Find a chat')}
        />
        <ul className="grid max-h-80 gap-0.5 overflow-y-auto" aria-busy={chats === null}>
          {chats !== null && shown.length === 0 && <li className="px-2 py-3 text-sm text-muted-foreground">{t('forward.none', 'No other chats to forward to.')}</li>}
          {shown.map((c) => (
            <li key={c.id}>
              <button
                type="button"
                className="flex min-h-12 w-full items-center gap-3 rounded-control px-2 text-start hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                onClick={() => onPick(c.id)}
              >
                <ChatIcon chat={c} size={32} />
                <span className="min-w-0 flex-1 truncate">{c.title}</span>
              </button>
            </li>
          ))}
        </ul>
      </DialogContent>
    </Dialog>
  );
}

/** "1 person" / "{n} people": the count of people in a chat's header. */
function peopleCount(people: number, t: TranslateFn): string {
  return people === 1 ? t('head.onePerson', '1 person') : t('head.people', '{people} people', { people: String(people) });
}

function subtitle(chat: ChatDetail, t: TranslateFn): string {
  const topic = chat.channel_info?.topic ?? '';
  if (topic !== '') return topic;
  const agents = chat.members.filter((m) => m.type === 'agent').length;
  const people = chat.members.length - agents;
  const who =
    chat.type === 'direct' && chat.with?.type === 'agent'
      ? t('head.agent', 'Agent · works for {name}', {
          name: chat.with.works_for.name,
        })
      : agents > 0
        ? t('head.mixed', '{people} and {agents}', {
            people: peopleCount(people, t),
            agents: agents === 1 ? t('head.oneAgent', '1 agent') : t('head.agents', '{agents} agents', { agents: String(agents) }),
          })
        : peopleCount(people, t);
  if (!chat.link) return who;
  const kind = {
    board: t('link.board', 'board'),
    meeting: t('link.meeting', 'meeting'),
    record: t('link.record', 'record'),
  }[chat.link.type];
  return `${who} · ${t('head.linked', 'linked to the {label} {kind}', { label: chat.link.label, kind })}`;
}

// ── Messages ─────────────────────────────────────────────────────────────────

/** Lines by one writer this close together sit under one name. */
const GROUP_MS = 5 * 60 * 1000;

/** Whether a line carries on from the one above it: same writer, a few minutes apart. */
function carriesOn(above: ChatMessage | undefined, m: ChatMessage): boolean {
  if (!above || above.kind !== 'message' || m.kind !== 'message' || !above.author || !m.author) return false;
  const who = (a: ChatAuthor) => `${a.type}:${a.profile_id ?? ''}:${a.agent_id ?? ''}:${a.works_for?.id ?? ''}:${a.type === 'bot' ? a.name : ''}`;
  const apart = Date.parse(m.created_at ?? '') - Date.parse(above.created_at ?? '');
  return who(above.author) === who(m.author) && apart >= 0 && apart <= GROUP_MS;
}

function Thread({
  t,
  api,
  chat,
  messages,
  pending,
  myId,
  layout,
  readMarks,
  typing,
  newFrom,
  highlight,
  actions,
  earlier,
  loadingEarlier,
  onEarlier,
  onMessage,
  onNotice,
}: {
  t: TranslateFn;
  api: ChatApi;
  chat: ChatDetail;
  messages: ChatMessage[];
  /** Your own, on their way: below everything that has arrived. */
  pending: PendingLine[];
  myId: number;
  layout: ChatLayout;
  readMarks: ChatReadMark[];
  typing: string[];
  newFrom: number | null;
  highlight: { id: number; words: string[] } | null;
  actions: MessageActions;
  /** There are older messages to load. */
  earlier: boolean;
  loadingEarlier: boolean;
  onEarlier: () => void;
  onMessage: (m: ChatMessage) => void;
  onNotice: (s: string | null) => void;
}) {
  const { date } = useDateDisplay();
  const scroller = useRef<HTMLDivElement>(null);
  // Stays at the newest line while the reader is there; reading further up, nothing jumps.
  const atBottom = useRef(true);
  // How tall the lines were when last looked at (0: not measured yet): a keyboard opening isn't the reader leaving the newest line.
  const seenHeight = useRef(0);
  // The newest line when the reader left the bottom: what came after it is new to them.
  const [leftAt, setLeftAt] = useState<number | null>(null);
  const isMine = (m: ChatMessage) => m.author?.type === 'person' && m.author.profile_id === myId;
  const newCount = newFrom ? messages.filter((m) => m.id >= newFrom && m.kind === 'message' && !isMine(m)).length : 0;
  const missed = leftAt === null ? 0 : messages.filter((m) => m.id > leftAt && m.kind === 'message' && !isMine(m)).length;
  const firstId = messages[0]?.id ?? 0;
  const newest = messages[messages.length - 1];
  const newestId = newest?.id ?? 0;
  const newestMine = newest !== undefined && isMine(newest);

  // Older messages arrive above: the line being read stays where it is, the
  // same distance from the bottom.
  const fromBottom = useRef(0);
  const shownFirst = useRef(firstId);
  useLayoutEffect(() => {
    const el = scroller.current;
    if (!el) return;
    if (firstId < shownFirst.current && !atBottom.current) el.scrollTop = el.scrollHeight - fromBottom.current;
    shownFirst.current = firstId;
    fromBottom.current = el.scrollHeight - el.scrollTop;
  });

  // Taken to a message: from here on this is where the reader is, not at the newest line.
  const shownHighlight = useRef<typeof highlight>(null);
  useEffect(() => {
    if (highlight === null || shownHighlight.current === highlight) return;
    const line = document.getElementById(`chat-msg-${highlight.id}`);
    if (line === null) return;
    shownHighlight.current = highlight;
    atBottom.current = false;
    line.scrollIntoView({ block: 'center' });
  }, [highlight, messages]);

  const toLatest = useCallback(() => {
    atBottom.current = true;
    setLeftAt(null);
    const el = scroller.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, []);

  // What you send, you see, wherever you were reading: once, when it is drawn.
  const shownNewest = useRef(newestId);
  const shownPending = useRef<string | undefined>(undefined);
  const newestPending = pending[pending.length - 1]?.message.client_id ?? undefined;
  const newestClient = newest?.client_id ?? undefined;
  useEffect(() => {
    if (newestPending !== undefined && newestPending !== shownPending.current) toLatest();
    else if (newestId > shownNewest.current && newestMine && newestClient === undefined) toLatest();
    if (newestPending !== undefined) shownPending.current = newestPending;
    shownNewest.current = newestId;
  }, [newestId, newestMine, newestClient, newestPending, toLatest]);

  useEffect(() => {
    const el = scroller.current;
    if (!el) return undefined;
    const stick = () => {
      seenHeight.current = el.clientHeight;
      if (atBottom.current) el.scrollTop = el.scrollHeight;
    };
    stick();
    // Lines grow after they render (fonts, reactions, a pane opening beside them): stay at the bottom.
    if (typeof ResizeObserver === 'undefined' || !el.firstElementChild) return undefined;
    const observer = new ResizeObserver(stick);
    observer.observe(el.firstElementChild);
    observer.observe(el);
    return () => observer.disconnect();
  }, [messages, typing.length, pending.length]);

  const loadOlder = () => {
    if (earlier && !loadingEarlier) onEarlier();
  };

  const now = new Date();
  const today = date(now.toISOString());
  const yesterday = date(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1, 12).toISOString());
  const dayName = (day: string) => (day === today ? t('thread.today', 'Today') : day === yesterday ? t('thread.yesterday', 'Yesterday') : day);

  // Where each line sits among its neighbours: a new day, the "n new" line, or carrying on from the one above.
  const all = [...messages, ...pending.map((p) => p.message)];
  const lines = all.map((m, i) => {
    const day = date(m.created_at);
    const newDay = day !== null && day !== date(all[i - 1]?.created_at ?? null);
    const isNew = newFrom !== null && newFrom > 0 && m.id === newFrom && newCount > 0;
    const onItsWay = pending[i - messages.length]?.onItsWay;
    return { m, day: newDay ? day : null, isNew, onItsWay, continued: !newDay && !isNew && carriesOn(all[i - 1], m) };
  });

  return (
    <div className="relative flex min-h-0 flex-1 flex-col">
      <div
        ref={scroller}
        className="min-h-0 flex-1 overflow-y-auto bg-muted/40 px-4 py-3.5"
        aria-live="polite"
        onScroll={(e) => {
          const el = e.currentTarget;
          const resized = seenHeight.current > 0 && el.clientHeight !== seenHeight.current;
          seenHeight.current = el.clientHeight;
          if (resized && atBottom.current) {
            el.scrollTop = el.scrollHeight;
            return;
          }
          fromBottom.current = el.scrollHeight - el.scrollTop;
          atBottom.current = fromBottom.current - el.clientHeight < 80;
          setLeftAt((was) => (atBottom.current ? null : (was ?? newestId)));
          if (el.scrollTop < 240) loadOlder();
        }}
      >
        <div className={cn('flex min-h-full flex-col justify-end', layout === 'bubbles' ? 'gap-3' : 'gap-1.5')}>
          {earlier && (
            <Button variant="ghost" size="sm" className="self-center" loading={loadingEarlier} onClick={loadOlder}>
              {t('thread.older', 'Show older messages')}
            </Button>
          )}
          {chat.link && <LinkedRecord link={chat.link} className="mb-1" />}
          {all.length === 0 && <p className="self-center text-sm text-muted-foreground">{t('thread.empty', 'No messages yet. Say hello.')}</p>}
          {lines.map(({ m, day, isNew, onItsWay, continued }, i) => (
            // A line sent from here keeps its place on screen when the server's copy arrives.
            <Fragment key={m.client_id ?? m.id}>
              {day !== null && <DayLine label={dayName(day)} />}
              {isNew && <NewLine t={t} count={newCount} />}
              {m.kind === 'system' || m.kind === 'line' ? (
                <SystemLine t={t} message={m} />
              ) : (
                <MessageRow
                  t={t}
                  api={api}
                  message={m}
                  myId={myId}
                  layout={layout}
                  readMarks={readMarks}
                  actions={actions}
                  highlight={highlight?.id === m.id ? highlight.words : undefined}
                  continued={continued}
                  continues={lines[i + 1]?.continued ?? false}
                  onItsWay={onItsWay}
                  onMessage={onMessage}
                  onNotice={onNotice}
                />
              )}
            </Fragment>
          ))}
          <TypingLine t={t} names={typing} />
        </div>
      </div>
      {leftAt !== null && (
        <div className="pointer-events-none absolute inset-x-0 bottom-3 flex justify-center">
          <Button variant="outline" size="sm" className="pointer-events-auto bg-card shadow-md" onClick={toLatest}>
            <Icon name="chevron-down" size={16} />
            {missed === 0
              ? t('thread.latest', 'Jump to latest')
              : missed === 1
                ? t('thread.missedOne', '1 new message')
                : t('thread.missed', '{count} new messages', { count: String(missed) })}
          </Button>
        </div>
      )}
    </div>
  );
}

function SystemLine({ t, message }: { t: TranslateFn; message: ChatMessage }) {
  const text = message.kind === 'line' ? `${message.author?.name ?? ''} ${message.body}`.trim() : systemText(message, t);
  return (
    <div className="flex max-w-[90%] items-center gap-1.5 self-center rounded-full bg-muted px-3 py-1 text-center text-xs text-muted-foreground">
      <Icon name={message.kind === 'line' ? 'transfer' : message.event?.event === 'webhook_added' ? 'trigger' : message.event?.event === 'news_changed' ? 'activity' : message.event?.event?.startsWith('agent') ? 'robot' : 'users'} size={12} />
      <span>{text}</span>
    </div>
  );
}

/** System lines are written from their event, so they read in the viewer's language. */
function systemText(m: ChatMessage, t: TranslateFn): string {
  const e = m.event;
  if (!e) return m.body;
  const by = e.by?.name ?? '';
  switch (e.event) {
    case 'created':
      if (e.channel) return t('sys.channelCreated', '{by} made this channel.', { by });
      return t('sys.created', '{by} started {title}.', {
        by,
        title: e.title ?? '',
      });
    case 'topic':
      return e.topic ? t('sys.topic', '{by} set the topic: {topic}', { by, topic: e.topic }) : t('sys.topicRemoved', '{by} removed the topic.', { by });
    case 'made_private':
      return t('sys.madePrivate', '{by} made this channel private.', { by });
    case 'posting':
      return e.posting === 'managers'
        ? t('sys.postingManagers', '{by} limited writing here to the people who look after this channel.', { by })
        : t('sys.postingAll', '{by} let everyone write here.', { by });
    case 'archived':
      return t('sys.archived', '{by} archived this channel.', { by });
    case 'unarchived':
      return t('sys.unarchived', '{by} brought this channel back.', { by });
    case 'renamed':
      if (e.channel) return t('sys.channelRenamed', '{by} named the channel {title}.', { by, title: channelLabel(e.title ?? '') });
      return t('sys.renamed', '{by} named the chat {title}.', {
        by,
        title: e.title ?? '',
      });
    case 'linked':
      return t('sys.linked', '{by} linked the chat to {label}.', {
        by,
        label: e.link?.label ?? '',
      });
    case 'unlinked':
      return t('sys.unlinked', '{by} removed the link.', { by });
    case 'person_added':
      return t('sys.personAdded', '{by} added {person}.', {
        by,
        person: e.person?.name ?? '',
      });
    case 'person_removed':
      return t('sys.personRemoved', '{by} removed {person}.', {
        by,
        person: e.person?.name ?? '',
      });
    case 'left':
      return t('sys.left', '{by} left.', { by });
    case 'guest_joined': {
      const workspace = e.by?.workspace ?? '';
      if (e.by?.role === 'customer' || !workspace) return t('sys.guestJoinedCustomer', '{by} joined as the customer.', { by });
      if (e.by?.role === 'mover') return t('sys.guestJoinedMover', '{by} joined for {workspace} to deliver.', { by, workspace });
      return t('sys.guestJoined', '{by} joined for {workspace}.', { by, workspace });
    }
    case 'guest_left':
      return t('sys.left', '{by} left.', { by });
    case 'closed':
      return t('sys.closed', 'This conversation was closed. Guests can read it for 30 days.');
    case 'news_changed':
      return t('sys.newsChanged', '{by} changed what {product} posts here.', { by });
    case 'webhook_added':
      return t('sys.webhookAdded', '{by} let {title} post here.', { by, title: e.title ?? '' });
    case 'joined':
      return t('sys.joined', '{by} joined.', { by });
    case 'agent_removed':
      return t('sys.agentRemoved', '{by} removed {agent}.', {
        by,
        agent: e.agent?.name ?? '',
      });
    case 'agent_added': {
      const reads =
        e.reads === 'week'
          ? t('sys.readsWeek', 'from the last 7 days')
          : e.reads === 'all'
            ? t('sys.readsAll', 'everything in it')
            : t('sys.readsNow', 'from now on');
      const post = (e.actions?.post ?? 'allowed') !== 'off';
      return post
        ? t('sys.agentAdded', '{by} added {agent}. It works for {for} here, reads this chat {reads} and can post.', {
            by,
            agent: e.agent?.name ?? '',
            for: e.works_for?.name ?? '',
            reads,
          })
        : t('sys.agentAddedQuiet', '{by} added {agent}. It works for {for} here, reads this chat {reads} and cannot post.', {
            by,
            agent: e.agent?.name ?? '',
            for: e.works_for?.name ?? '',
            reads,
          });
    }
    default:
      return m.body;
  }
}

function MessageRow({
  t,
  api,
  message,
  myId,
  layout,
  readMarks,
  actions,
  inThread = false,
  highlight,
  continued = false,
  continues = false,
  onItsWay,
  onMessage,
  onNotice,
}: {
  t: TranslateFn;
  api: ChatApi;
  message: ChatMessage;
  myId: number;
  layout: ChatLayout;
  readMarks: ChatReadMark[];
  actions: MessageActions;
  inThread?: boolean;
  highlight?: string[];
  continued?: boolean;
  continues?: boolean;
  onItsWay?: PendingLine['onItsWay'];
  onMessage: (m: ChatMessage) => void;
  onNotice: (s: string | null) => void;
}) {
  const chatErrorText = useChatErrorText();
  const [busy, setBusy] = useState(false);
  const author = message.author;
  const isAgent = author?.type === 'agent';
  const held = message.status === 'held';

  const decide = async (approve: boolean) => {
    setBusy(true);
    try {
      onMessage(await api.decide(message.id, approve));
    } catch (e) {
      onNotice(chatErrorText(e, ''));
    } finally {
      setBusy(false);
    }
  };

  // What only some messages carry: an agent's held line, a proposal card. Dashed: not happened yet.
  const extra =
    held || (message.kind === 'proposal' && message.proposal) || message.status === 'declined' ? (
      <div className={cn('min-w-0 wrap-anywhere', message.status === 'declined' && 'text-muted-foreground line-through')}>
        {held ? (
          <div className="grid max-w-[32.5rem] grid-cols-[minmax(0,1fr)] gap-1.5 rounded-card border-[1.5px] border-dashed border-input bg-background px-3.5 py-3">
            <MessageBody text={message.body} mentions={message.mentions} highlight={highlight} />
            <footer className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
              <Badge variant="warning">
                {t('msg.waiting', 'Waiting for {name}', {
                  name: message.waiting_for?.name.split(' ')[0] ?? '',
                })}
              </Badge>
              {message.can_decide && (
                <span className="ms-auto flex gap-1.5">
                  <Button variant="outline" size="sm" disabled={busy} onClick={() => void decide(false)}>
                    {t('msg.decline', 'Decline')}
                  </Button>
                  <Button size="sm" icon="check" loading={busy} onClick={() => void decide(true)}>
                    {t('msg.let', 'Let it through')}
                  </Button>
                </span>
              )}
            </footer>
          </div>
        ) : (
          <MessageBody text={message.body} mentions={message.mentions} highlight={highlight} />
        )}
        {message.kind === 'proposal' && message.proposal && (
          <ProposalCard proposal={message.proposal} place={{ chat: message.chat_id, message: message.id, thread: message.in_chat ? null : message.thread_root_id }} />
        )}
      </div>
    ) : undefined;

  return (
    <MessageItem
      t={t}
      message={message}
      layout={layout}
      myId={myId}
      readMarks={readMarks}
      actions={actions}
      inThread={inThread}
      highlight={highlight}
      continued={continued}
      continues={continues}
      onItsWay={onItsWay}
      agentTag={isAgent ? <AgentTag t={t} /> : author?.type === 'bot' ? <BotTag t={t} /> : undefined}
      forLine={
        isAgent && author?.works_for
          ? author.works_for.id === myId
            ? t('msg.forYou', 'for you')
            : t('msg.for', 'for {name}', { name: author.works_for.name.split(' ')[0] })
          : null
      }
    >
      {extra}
    </MessageItem>
  );
}

function AgentTag({ t }: { t: TranslateFn }) {
  return (
    <span className="inline-flex h-[1.125rem] items-center gap-0.5 rounded-control-sm bg-primary-tint px-1.5 text-xs font-semibold text-primary-tint-foreground">
      <Icon name="robot" size={10} />
      {t('agent.tag', 'Agent')}
    </span>
  );
}

/** Another program, posting through the channel's webhook (WHIT-1501). */
function BotTag({ t }: { t: TranslateFn }) {
  return (
    <span className="inline-flex h-[1.125rem] items-center gap-0.5 rounded-control-sm bg-muted px-1.5 text-xs font-semibold text-muted-foreground">
      <Icon name="trigger" size={10} />
      {t('bot.tag', 'Bot')}
    </span>
  );
}

// ── Writing ──────────────────────────────────────────────────────────────────

/** Seconds between "I'm typing" beats while the person types; the server keeps each for 6. */
const TYPING_BEAT_MS = 3000;

/** A mention as it stands in the text: @ for people and agents, # for a channel. */
function mentionText(m: ChatMention): string {
  return `${m.type === 'channel' ? '#' : '@'}${m.name}`;
}

function Composer({
  t,
  api,
  chat,
  myId,
  draftKey,
  initialDraft,
  onEditLast,
  replyTo = null,
  editing = null,
  threadRoot,
  alsoLabel,
  placeholder,
  onCancelReply,
  onCancelEdit,
  onSent,
  onEdited,
  onError,
  onScheduled,
}: {
  t: TranslateFn;
  api: ChatApi;
  chat: ChatDetail;
  myId: number;
  /** Where what is being written is kept until it is sent. */
  draftKey: string;
  initialDraft?: string;
  /** Up in an empty box: edit your last message. */
  onEditLast?: () => void;
  replyTo?: ChatMessage | null;
  editing?: ChatMessage | null;
  /** In the thread pane: replies go under this message. */
  threadRoot?: number;
  /** In the thread pane: the "Also send to …" box's words. */
  alsoLabel?: string;
  placeholder?: string;
  onCancelReply?: () => void;
  onCancelEdit?: () => void;
  onSent: (m: ChatMessage) => void;
  onEdited?: (m: ChatMessage) => void;
  onError: (s: string | null) => void;
  /** A message waits to go out later. */
  onScheduled?: () => void;
}) {
  const chatErrorText = useChatErrorText();
  const { addToast } = useToast();
  const { dateTime } = useDateDisplay();
  const phone = usePhone();
  const [timing, setTiming] = useState(false);
  const [draft, setDraft] = useState(() => initialDraft ?? readChatDraft(draftKey).text);
  const [sending, setSending] = useState(false);
  const [picked, setPicked] = useState<ChatMention[]>(() => readChatDraft(draftKey).mentions);
  // What is being looked up: @ finds people and agents here, # finds channels.
  const [mention, setMention] = useState<{ mark: '@' | '#'; query: string } | null>(null);
  const [channels, setChannels] = useState<ChatMention[] | null>(null);
  const [mentionAt, setMentionAt] = useState(0);
  const listId = useId();
  const [alsoToChat, setAlsoToChat] = useState(false);
  const box = useRef<HTMLTextAreaElement>(null);
  const lastBeat = useRef(0);
  const [editingId, setEditingId] = useState<number | null>(null);
  // UC.10: files on their way, and the voice recorder.
  const [pending, setPending] = useState<PendingFile[]>([]);
  const [recording, setRecording] = useState(false);
  // UC.5: a poll or a Whity record to send.
  const [blockDialog, setBlockDialog] = useState<'poll' | 'record' | null>(null);
  // WHIT-1503: commands, what one opened, and what a plugin answered.
  const { commands, load: loadCommands } = useChatCommands(api);
  const [slash, setSlash] = useState<string | null>(null);
  const [running, setRunning] = useState<{ command: 'task' | 'remind' | 'away' | 'meet'; words: string } | null>(null);
  const [pollWords, setPollWords] = useState('');
  const [asking, setAsking] = useState(false);
  const [answer, setAnswer] = useState<{ name: string; plugin: string; answer: ChatCommandAnswer } | null>(null);
  const sendBlock = async (block: Record<string, unknown>) => {
    try {
      onSent(
        await api.post(chat.id, '', [], {
          block,
          ...(replyTo ? { reply_to: replyTo.id } : {}),
          ...(threadRoot ? { thread_root: threadRoot, also_to_chat: alsoToChat } : {}),
        })
      );
      setBlockDialog(null);
      if (block.type === 'poll') commandDone();
    } catch (e) {
      onError(chatErrorText(e, ''));
    }
  };
  const photoInput = useRef<HTMLInputElement>(null);
  const fileInput = useRef<HTMLInputElement>(null);

  const patchPending = (key: string, change: Partial<PendingFile>) =>
    setPending((prev) => prev.map((f) => (f.key === key ? { ...f, ...change } : f)));

  const startUpload = async (item: PendingFile): Promise<ChatAttachment | null> => {
    patchPending(item.key, { status: 'uploading', progress: 0, error: undefined });
    try {
      const meta: { duration_ms?: number; width?: number; height?: number } = { duration_ms: item.durationMs };
      if (item.kind === 'image' && item.preview) {
        const size = await new Promise<{ w: number; h: number }>((resolve) => {
          const img = new Image();
          img.onload = () => resolve({ w: img.naturalWidth, h: img.naturalHeight });
          img.onerror = () => resolve({ w: 0, h: 0 });
          img.src = item.preview!;
        });
        meta.width = size.w;
        meta.height = size.h;
      }
      const attachment = await uploadToChat(chat.id, item.file, item.name, meta, (fraction) => patchPending(item.key, { progress: fraction }));
      if (item.kind === 'voice' && item.transcript) await api.transcribe(attachment.id, item.transcript).catch(() => undefined);
      patchPending(item.key, { status: 'ready', progress: 1, attachment });
      return attachment;
    } catch (e) {
      // Not sent, and nothing lost: the file stays here with Try again.
      patchPending(item.key, { status: 'failed', error: chatErrorText(e, '') });
      return null;
    }
  };

  const addFiles = (files: FileList | File[] | null) => {
    if (!files) return;
    const items: PendingFile[] = Array.from(files)
      .slice(0, 10)
      .map((file) => {
        const kind: PendingFile['kind'] = file.type.startsWith('image/') ? 'image' : file.type.startsWith('video/') ? 'video' : 'file';
        return {
          key: `${Date.now()}-${Math.random().toString(36).slice(2)}`,
          file,
          name: file.name,
          kind,
          progress: 0,
          status: 'uploading',
          preview: kind === 'image' ? URL.createObjectURL(file) : undefined,
        };
      });
    setPending((prev) => [...prev, ...items]);
    items.forEach((item) => void startUpload(item));
  };

  const removePending = (key: string) =>
    setPending((prev) => {
      const gone = prev.find((f) => f.key === key);
      if (gone?.preview) URL.revokeObjectURL(gone.preview);
      return prev.filter((f) => f.key !== key);
    });

  const sendVoice = async (blob: Blob, durationMs: number, transcript: string) => {
    setRecording(false);
    const item: PendingFile = {
      key: `voice-${Date.now()}`,
      file: blob,
      name: `voice-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-')}.${blob.type.includes('mp4') ? 'm4a' : blob.type.includes('ogg') ? 'ogg' : 'webm'}`,
      kind: 'voice',
      progress: 0,
      status: 'uploading',
      durationMs,
      transcript,
    };
    setPending((prev) => [...prev, item]);
    const attachment = await startUpload(item);
    if (!attachment) return;
    try {
      onSent(
        await api.post(chat.id, '', [], {
          attachments: [attachment.id],
          ...(replyTo ? { reply_to: replyTo.id } : {}),
          ...(threadRoot ? { thread_root: threadRoot, also_to_chat: alsoToChat } : {}),
        })
      );
      removePending(item.key);
    } catch (e) {
      patchPending(item.key, { status: 'failed', error: chatErrorText(e, '') });
    }
  };

  // Editing puts the message's words in the box; leaving edit brings back what was being written.
  if ((editing?.id ?? null) !== editingId) {
    const kept = editing ? { text: editing.body, mentions: [] } : readChatDraft(draftKey);
    setEditingId(editing?.id ?? null);
    setDraft(kept.text);
    setPicked(kept.mentions);
  }
  useEffect(() => {
    if (!editing) saveChatDraft(draftKey, { text: draft, mentions: picked });
  }, [draftKey, draft, picked, editing]);
  // Written or finished on another device.
  useEffect(
    () =>
      onDraftFromElsewhere((key) => {
        if (key !== draftKey || editing) return;
        const there = readChatDraft(key);
        setDraft(there.text);
        setPicked(there.mentions);
      }),
    [draftKey, editing]
  );
  useEffect(() => {
    if (editing || replyTo) box.current?.focus();
  }, [editing, replyTo]);

  const candidates = useMemo(() => {
    if (mention === null) return [];
    const q = mention.query.toLowerCase();
    if (mention.mark === '#') return (channels ?? []).filter((c) => c.name.includes(q)).slice(0, 8);
    const members = chat.members.map(
      (m): ChatMention => (m.type === 'agent' ? { type: 'agent', id: m.agent_id, name: m.name } : { type: 'person', id: m.profile_id, name: m.name })
    );
    // UC.10: @everyone in a group or a channel tells every person in it.
    const everyone: ChatMention[] = chat.type !== 'direct' ? [{ type: 'everyone', id: 0, name: 'everyone' }] : [];
    return [...members, ...everyone].filter((m) => m.name.toLowerCase().includes(q)).slice(0, 8);
  }, [chat.members, chat.type, channels, mention]);

  const lookUpChannels = () => {
    if (channels !== null) return;
    setChannels([]);
    api.channels('').then(
      (found) => setChannels(found.data.map((c) => ({ type: 'channel', id: c.id, name: c.name }))),
      // The next # asks again.
      () => setChannels(null)
    );
  };

  const beat = () => {
    const now = Date.now();
    if (now - lastBeat.current < TYPING_BEAT_MS) return;
    lastBeat.current = now;
    void api.typing(chat.id).catch(() => undefined);
  };

  const onChange = (value: string) => {
    setDraft(value);
    if (value !== '' && !editing) beat();
    const caret = box.current?.selectionStart ?? value.length;
    const before = value.slice(0, caret);
    const at = /(^|\s)([@#])([^\s@#]{0,80})$/.exec(before);
    setMention(at ? { mark: at[2] as '@' | '#', query: at[3] } : null);
    if (at?.[2] === '#') lookUpChannels();
    setMentionAt(0);
    const typed = editing ? null : commandQuery(value);
    setSlash(typed);
    // Not there yet: sending waits for them, and says so when they can't be asked.
    if (typed !== null) void loadCommands().catch(() => undefined);
  };

  const offered = useMemo(() => (slash === null ? [] : commands.filter((c) => c.name.startsWith(slash))), [commands, slash]);
  const typed = editing || slash !== null ? null : readCommand(draft);
  const command = typed === null ? null : (commands.find((c) => c.name === typed.name) ?? null);

  /** It is done, so what was typed for it goes; words written since then stay. */
  const commandDone = () => {
    setSlash(null);
    setDraft((now) => (now.startsWith('/') ? '' : now));
  };

  const run = async (c: ChatCommand, words: string) => {
    setSlash(null);
    onError(null);
    if (c.route === null) {
      if (c.name === 'poll') {
        setPollWords(words);
        setBlockDialog('poll');
      } else setRunning({ command: c.name as 'task' | 'remind' | 'away' | 'meet', words });
      return;
    }
    if (c.hint !== null && words === '') {
      setDraft(`/${c.name} `);
      box.current?.focus();
      return;
    }
    setAsking(true);
    try {
      const said = await api.runCommand(c.route, { text: words, chat_id: chat.id, thread_root: threadRoot ?? null });
      setAnswer({ name: c.name, plugin: c.plugin ?? '', answer: said });
      commandDone();
    } catch (e) {
      onError(chatErrorText(e, t('command.error', '/{name} did not work. Please try again.', { name: c.name })));
    } finally {
      setAsking(false);
    }
  };

  const sendAnswer = async () => {
    if (answer === null) return;
    setAsking(true);
    try {
      onSent(await api.post(chat.id, answer.answer.text, [], threadRoot ? { thread_root: threadRoot, also_to_chat: alsoToChat } : {}));
      setAnswer(null);
    } catch (e) {
      onError(chatErrorText(e, ''));
    } finally {
      setAsking(false);
    }
  };

  const pick = (m: ChatMention) => {
    const caret = box.current?.selectionStart ?? draft.length;
    const before = draft.slice(0, caret).replace(/[@#][^\s@#]{0,80}$/, `${mentionText(m)} `);
    const next = before + draft.slice(caret);
    setDraft(next);
    setPicked((prev) => (prev.some((p) => p.type === m.type && p.id === m.id) ? prev : [...prev, m]));
    setMention(null);
    box.current?.focus();
  };

  const ready = pending.filter((f) => f.status === 'ready' && f.attachment);
  const uploading = pending.some((f) => f.status === 'uploading');
  // Only an edit waits for the server; a new message goes to the outbox.
  const canSend = !sending && !asking && !uploading && (draft.trim() !== '' || (ready.length > 0 && !editing));

  const sendLater = async (at: string) => {
    const text = draft.trim();
    await api.schedule(chat.id, {
      body: text,
      at,
      mentions: picked.filter((m) => text.includes(mentionText(m))),
      attachments: ready.map((f) => f.attachment!.id),
      ...(threadRoot ? { thread_root: threadRoot, also_to_chat: alsoToChat } : {}),
    });
    ready.forEach((f) => removePending(f.key));
    setDraft('');
    setPicked([]);
    addToast(t('later.scheduledFor', 'It goes out {time}. Until then it is in Later.', { time: dateTime(at) ?? '' }), 'success');
    onScheduled?.();
  };

  const send = async () => {
    const text = draft.trim();
    if (!canSend) return;
    onError(null);
    const asked = editing ? null : readCommand(text);
    if (asked !== null) {
      // Words meant for a command are never sent to everyone because the list had not come yet.
      setAsking(true);
      const all = await loadCommands().catch(() => null);
      setAsking(false);
      const found = (all ?? commands).find((c) => c.name === asked.name);
      if (found) return run(found, asked.words);
      if (all === null) return onError(t('command.unknownYet', 'The commands could not be read just now. Please try again.'));
    }
    if (!editing) {
      // It shows in the chat at once, and stays there with Try again if it can't be sent.
      const item: Omit<OutboxItem, 'id' | 'at' | 'status' | 'error'> = {
        from: myId,
        chatId: chat.id,
        threadRoot: threadRoot ?? null,
        alsoToChat,
        text,
        mentions: picked.filter((m) => text.includes(mentionText(m))),
        replyTo: replyTo ? { id: replyTo.id, author_name: replyTo.author?.name ?? '', body: replyTo.body.slice(0, 160), posted: replyTo.posted, deleted: replyTo.deleted } : null,
        attachments: ready.map((f) => f.attachment!),
      };
      ready.forEach((f) => removePending(f.key));
      setDraft('');
      setPicked([]);
      if (replyTo) onCancelReply?.();
      sendFromOutbox(item, outboxSend(api));
      return;
    }
    setSending(true);
    try {
      onEdited?.(await api.edit(editing.id, text));
      // Saved: the box empties. Not saved: the words stay, so nothing is lost.
      setDraft('');
      setPicked([]);
    } catch (e) {
      onError(chatErrorText(e, ''));
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="grid grid-cols-[minmax(0,1fr)] gap-2 px-4 pb-4">
      {replyTo && (
        <ComposerBanner
          tone="reply"
          title={t('compose.replyingTo', 'Replying to {name}', { name: replyTo.author?.name ?? '' })}
          text={messageWords(replyTo, t)}
          closeLabel={t('compose.cancelReply', 'Stop replying')}
          onClose={() => onCancelReply?.()}
        />
      )}
      {editing && (
        <ComposerBanner
          tone="edit"
          title={t('compose.editing', 'Editing')}
          text={editing.body}
          closeLabel={t('compose.cancelEdit', 'Stop editing')}
          onClose={() => onCancelEdit?.()}
        />
      )}
      {answer !== null && (
        <CommandAnswer name={answer.name} plugin={answer.plugin} answer={answer.answer} busy={asking} onSend={() => void sendAnswer()} onClose={() => setAnswer(null)} />
      )}
      {command !== null && typed !== null && (
        <p className="text-sm text-muted-foreground" role="status">
          <bdi className="font-medium text-foreground">/{command.name}</bdi> · {command.about}
          {typed.words === '' && command.hint !== null && (
            <>
              {' · '}
              <bdi>{command.hint}</bdi>
            </>
          )}
        </p>
      )}
      <PendingFiles
        t={t}
        files={pending}
        onRemove={removePending}
        onRetry={(key) => {
          const item = pending.find((f) => f.key === key);
          if (item) void startUpload(item);
        }}
      />
      {recording ? (
        <VoiceRecorder
          t={t}
          onDone={(blob, ms, words) => void sendVoice(blob, ms, words)}
          onCancel={() => setRecording(false)}
          onError={(message) => {
            setRecording(false);
            onError(message);
          }}
        />
      ) : (
      <div
        className="relative flex items-end gap-1 rounded-card border border-input bg-card px-2 py-1.5 focus-within:outline-2 focus-within:outline-ring"
        onDragOver={(e) => {
          if (!editing && e.dataTransfer.types.includes('Files')) e.preventDefault();
        }}
        onDrop={(e) => {
          if (editing || e.dataTransfer.files.length === 0) return;
          e.preventDefault();
          addFiles(e.dataTransfer.files);
        }}
      >
        {!editing && (
          <>
            <input ref={photoInput} type="file" accept="image/*,video/*" multiple hidden onChange={(e) => { addFiles(e.target.files); e.target.value = ''; }} />
            <input ref={fileInput} type="file" multiple hidden onChange={(e) => { addFiles(e.target.files); e.target.value = ''; }} />
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button type="button" variant="ghost" size="icon" aria-label={t('attach.label', 'Add photos, files and more')}>
                  <Icon name="plus" size={18} />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent
                align="start"
                side="top"
                onCloseAutoFocus={(e) => {
                  // Commands: go on writing in the box, not back to the button.
                  if (slash === null) return;
                  e.preventDefault();
                  box.current?.focus();
                }}
              >
                <DropdownMenuItem onSelect={() => photoInput.current?.click()}>
                  <Icon name="image" size={16} />
                  {t('attach.photos', 'Photos and videos')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => fileInput.current?.click()}>
                  <Icon name="document" size={16} />
                  {t('attach.file', 'File')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => setBlockDialog('record')}>
                  <Icon name="invoice" size={16} />
                  <span className="grid">
                    {t('attach.record', 'A {product} record')}
                    <small className="text-xs text-muted-foreground">{t('attach.recordHint', 'Booking or document')}</small>
                  </span>
                </DropdownMenuItem>
                <DropdownMenuItem
                  onSelect={() => {
                    setPollWords('');
                    setBlockDialog('poll');
                  }}
                >
                  <Icon name="list-bullet" size={16} />
                  {t('attach.poll', 'Poll')}
                </DropdownMenuItem>
                {draft === '' && (
                  <DropdownMenuItem
                    onSelect={() => {
                      onChange('/');
                    }}
                  >
                    <Icon name="trigger" size={16} />
                    <span className="grid">
                      {t('command.menu', 'Commands')}
                      <small className="text-xs text-muted-foreground">{t('command.menuHint', 'Or type / in the box')}</small>
                    </span>
                  </DropdownMenuItem>
                )}
              </DropdownMenuContent>
            </DropdownMenu>
          </>
        )}
        {offered.length > 0 && (
          <ul
            id={listId}
            role="listbox"
            aria-label={t('command.menu', 'Commands')}
            className="absolute bottom-full start-0 mb-1 max-h-80 w-96 max-w-full overflow-y-auto rounded-card border border-border bg-popover py-1 shadow-md"
          >
            {offered.map((c, i) => (
              <li key={c.key}>
                <button
                  type="button"
                  role="option"
                  id={`${listId}-${i}`}
                  aria-selected={i === mentionAt}
                  tabIndex={-1}
                  ref={
                    i === mentionAt
                      ? (el) => {
                          el?.scrollIntoView?.({ block: 'nearest' });
                        }
                      : undefined
                  }
                  className={cn('grid w-full gap-0.5 px-3 py-2 text-start text-sm hover:bg-muted max-sm:min-h-12 max-sm:text-base', i === mentionAt && 'bg-muted')}
                  onClick={() => void run(c, '')}
                >
                  <span className="flex min-w-0 items-baseline gap-2">
                    <bdi className="font-medium">/{c.name}</bdi>
                    {c.hint !== null && <span className="truncate text-muted-foreground">{c.hint}</span>}
                  </span>
                  <span className="text-muted-foreground">
                    {c.about}
                    {c.plugin !== null && (
                      <>
                        {' · '}
                        <bdi>{c.plugin}</bdi>
                      </>
                    )}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
        {candidates.length > 0 && (
          <ul
            id={listId}
            role="listbox"
            aria-label={mention?.mark === '#' ? t('channels.title', 'Channels') : t('compose.mentionList', 'People and agents in this chat')}
            className="absolute bottom-full start-0 mb-1 w-72 overflow-hidden rounded-card border border-border bg-popover py-1 shadow-md"
          >
            <li className="px-3 pt-1 pb-1 text-xs font-medium text-muted-foreground">{mention?.mark === '#' ? t('channels.title', 'Channels') : t('compose.inThisChat', 'In this chat')}</li>
            {candidates.map((c, i) => (
              <li key={`${c.type}${c.id}`}>
                <button
                  type="button"
                  role="option"
                  id={`${listId}-${i}`}
                  aria-selected={i === mentionAt}
                  tabIndex={-1}
                  className={cn('flex w-full items-center gap-2 px-3 py-2 text-start text-sm hover:bg-muted', i === mentionAt && 'bg-muted')}
                  onClick={() => pick(c)}
                >
                  {c.type === 'channel' ? (
                    <span aria-hidden="true" className="grid size-6 place-items-center rounded-control-sm bg-muted">
                      #
                    </span>
                  ) : c.type === 'everyone' ? (
                    <span className="grid size-6 place-items-center rounded-full bg-muted">
                      <Icon name="users" size={14} />
                    </span>
                  ) : (
                    <Avatar name={c.name} kind={c.type === 'agent' ? 'agent' : 'person'} personId={c.type === 'person' ? c.id : null} size={24} />
                  )}
                  <span className="min-w-0 flex-1">
                    <span className="block truncate">{c.type === 'everyone' ? '@everyone' : c.name}</span>
                    {c.type === 'everyone' && (
                      <span className="block text-xs text-muted-foreground">
                        {t('compose.everyoneHint', 'Tells all {count} people', { count: String(chat.people_count) })}
                      </span>
                    )}
                  </span>
                  {c.type === 'agent' && <AgentTag t={t} />}
                </button>
              </li>
            ))}
          </ul>
        )}
        <IconButton
          icon="at"
          label={t('compose.mention', 'Mention a person or an agent')}
          onClick={() => {
            onChange(`${draft}${draft === '' || draft.endsWith(' ') ? '' : ' '}@`);
            box.current?.focus();
          }}
        />
        <Textarea
          ref={box}
          value={draft}
          rows={1}
          maxLength={4000}
          onChange={(e) => onChange(e.target.value)}
          onPaste={(e) => {
            if (!editing && e.clipboardData.files.length > 0) {
              e.preventDefault();
              addFiles(e.clipboardData.files);
            }
          }}
          onKeyDown={(e) => {
            // A key that finishes a word in an input method is not for us.
            if (e.nativeEvent.isComposing) return;
            if (offered.length > 0) {
              if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                setMentionAt((mentionAt + (e.key === 'ArrowDown' ? 1 : offered.length - 1)) % offered.length);
                return;
              }
              if (e.key === 'Tab' && !e.shiftKey) {
                // Finishes the name, to write something after it.
                e.preventDefault();
                onChange(`/${offered[mentionAt].name} `);
                return;
              }
              if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                void run(offered[mentionAt], '');
                return;
              }
            }
            if (candidates.length > 0) {
              if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                setMentionAt((mentionAt + (e.key === 'ArrowDown' ? 1 : candidates.length - 1)) % candidates.length);
                return;
              }
              if ((e.key === 'Enter' || e.key === 'Tab') && !e.shiftKey) {
                e.preventDefault();
                pick(candidates[mentionAt]);
                return;
              }
            }
            if (e.key === 'ArrowUp' && draft === '' && !editing && onEditLast) {
              e.preventDefault();
              onEditLast();
              return;
            }
            if (e.key === 'Enter' && !e.shiftKey && candidates.length === 0) {
              e.preventDefault();
              void send();
            }
            if (e.key === 'Escape') {
              if (slash !== null) setSlash(null);
              else if (mention !== null) setMention(null);
              else if (editing) onCancelEdit?.();
              else if (replyTo) onCancelReply?.();
            }
          }}
          aria-label={t('compose.label', 'Message')}
          aria-autocomplete="list"
          aria-controls={candidates.length + offered.length > 0 ? listId : undefined}
          aria-activedescendant={candidates.length + offered.length > 0 ? `${listId}-${mentionAt}` : undefined}
          placeholder={placeholder ?? (phone ? t('compose.placeholderPhone', 'Message…') : t('compose.placeholderShort', 'Message {name}', { name: nameInSentence(chatTitle(chat)) }))}
          className="max-h-36 min-h-10 min-w-0 flex-1 resize-none overflow-y-auto border-0 bg-transparent p-0 py-2 text-base shadow-none [field-sizing:content] focus-visible:border-0 focus-visible:ring-0 focus-visible:outline-none max-sm:text-lg md:text-base"
        />
        {!editing && draft.trim() === '' && ready.length === 0 && (
          <Button type="button" variant="ghost" size="icon" aria-label={t('voice.record', 'Record a voice message')} onClick={() => setRecording(true)}>
            <Icon name="microphone" size={18} />
          </Button>
        )}
        {!editing && !replyTo && canSend && command === null && slash === null && <IconButton icon="clock" label={t('later.sendTitle', 'Send later')} onClick={() => setTiming(true)} />}
        <Button
          type="button"
          size="icon-sm"
          className="mb-1 rtl:[&_svg]:-scale-x-100"
          disabled={!canSend}
          onClick={() => void send()}
          aria-label={editing ? t('compose.save', 'Save') : command ? t('command.run', 'Run /{name}', { name: command.name }) : t('compose.send', 'Send')}
          title={editing ? t('compose.save', 'Save') : command ? t('command.run', 'Run /{name}', { name: command.name }) : t('compose.send', 'Send')}
        >
          <Icon name={editing ? 'check' : 'send'} size={16} />
        </Button>
      </div>
      )}
      {timing && <SendLaterDialog onPick={sendLater} onClose={() => setTiming(false)} />}
      {running !== null && (
        <CommandDialog
          api={api}
          chat={chat}
          myId={myId}
          threadRoot={threadRoot}
          command={running.command}
          words={running.words}
          onDone={() => {
            commandDone();
            onScheduled?.();
          }}
          onClose={() => setRunning(null)}
        />
      )}
      <PollDialog key={`${blockDialog === 'poll'}${pollWords}`} t={t} initialQuestion={pollWords} open={blockDialog === 'poll'} onOpenChange={(o) => setBlockDialog(o ? 'poll' : null)} onSend={(block) => sendBlock(block)} />
      {blockDialog === 'record' && (
        <RecordDialog t={t} api={api} open onOpenChange={(o) => setBlockDialog(o ? 'record' : null)} onPick={(block) => sendBlock(block)} />
      )}
      {threadRoot !== undefined && alsoLabel && (
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" className="size-4 accent-primary" checked={alsoToChat} onChange={(e) => setAlsoToChat(e.target.checked)} />
          {alsoLabel}
        </label>
      )}
    </div>
  );
}

/** People listed at once in a pane. */
const PEOPLE_SHOWN = 20;

// ── Threads and search (UC.6, UC.8) ──────────────────────────────────────────

function ThreadPane({
  t,
  api,
  chat,
  rootId,
  toReply,
  found,
  onRead,
  myId,
  layout,
  readMarks,
  actions,
  onPosted,
  onClose,
}: {
  t: TranslateFn;
  api: ChatApi;
  chat: ChatDetail;
  rootId: number;
  /** Open at this reply, with the words found in it marked. */
  toReply: number | null;
  found: string[];
  /** A followed thread was read: the list's count changed. */
  onRead: () => void;
  myId: number;
  layout: ChatLayout;
  readMarks: ChatReadMark[];
  actions: MessageActions;
  onPosted: (m: ChatMessage) => void;
  onClose: () => void;
}) {
  const chatErrorText = useChatErrorText();
  const [root, setRoot] = useState<ChatMessage | null>(null);
  const [replies, setReplies] = useState<ChatMessage[]>([]);
  const [notice, setNotice] = useState<string | null>(null);
  const [following, setFollowing] = useState(false);
  // The first reply they had not read when the thread opened, and how many there were.
  const [fresh, setFresh] = useState<{ id: number; count: number } | null>(null);

  const load = useCallback(async () => {
    try {
      const thread = await api.thread(rootId);
      setRoot(thread.root);
      setReplies(thread.replies);
      setFollowing(thread.following ?? false);
    } catch (e) {
      setNotice(chatErrorText(e, ''));
    }
  }, [api, rootId, chatErrorText]);
  useEffect(() => {
    let live = true;
    api.thread(rootId).then(
      (thread) => {
        if (!live) return;
        const readTo = thread.read_to ?? null;
        const unread = readTo === null ? [] : thread.replies.filter((m) => m.id > readTo && !(m.author?.type === 'person' && m.author.profile_id === myId));
        setFresh(unread[0] ? { id: unread[0].id, count: unread.length } : null);
        setRoot(thread.root);
        setReplies(thread.replies);
        setFollowing(thread.following ?? false);
      },
      (e: unknown) => live && setNotice(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, rootId, myId, chatErrorText]);
  useLivePoll(() => void load(), { every: THREAD_MS, everyLive: replies.some(awaitsPreview) ? THREAD_MS : LIVE_MS, gap: 500, wants: (n) => n.chat === chat.id && n.kind === 'message', on: root !== null });
  useEffect(
    () =>
      onDelivered((m, item) => {
        if (item.threadRoot === rootId) setReplies((prev) => (prev.some((x) => x.id === m.id) ? prev : [...prev, m]));
      }),
    [rootId]
  );
  const myName = chat.members.find((m) => m.type === 'person' && m.profile_id === myId)?.name ?? '';
  const pending = usePendingLines(api, myId, myName, chat.id, rootId, replies);

  // A followed thread is read as far as it is on screen.
  const newestReply = replies[replies.length - 1]?.id ?? 0;
  const readTo = useRef(0);
  useEffect(() => {
    if (!following || newestReply <= readTo.current) return;
    readTo.current = newestReply;
    void api.readThread(rootId, newestReply).then(onRead, () => undefined);
  }, [api, rootId, following, newestReply, onRead]);

  // Opens at the reply asked for, else at the first new one, else at the newest.
  const body = useRef<HTMLDivElement>(null);
  /** What scrolls: the side pane around it. */
  const pane = useRef<HTMLElement | null>(null);
  const newLine = useRef<HTMLDivElement>(null);
  const atNewest = useRef(false);
  const [firstAway, setFirstAway] = useState(false);
  const loaded = root !== null;
  /** The reply it opened at. Another search result may ask for a second one. */
  const opened = useRef<number | null | undefined>(undefined);
  useLayoutEffect(() => {
    const inner = body.current;
    const el = inner?.parentElement;
    if (!loaded || !inner || !el) return undefined;
    pane.current = el;
    let height = el.clientHeight;
    const look = () => {
      atNewest.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
      setFirstAway(el.scrollTop > 120);
    };
    const stick = () => {
      height = el.clientHeight;
      if (atNewest.current) el.scrollTop = el.scrollHeight;
    };
    if (opened.current === undefined || (toReply !== null && opened.current !== toReply)) {
      opened.current = toReply;
      if (toReply !== null) document.getElementById(`chat-reply-${toReply}`)?.scrollIntoView({ block: 'center' });
      // Not scrollIntoView: on a phone the screen is still sliding in, and it would be pulled sideways.
      else if (newLine.current) el.scrollTop += newLine.current.getBoundingClientRect().top - el.getBoundingClientRect().top - 64;
      else el.scrollTop = el.scrollHeight;
      look();
    }
    // A keyboard opening isn't the reader leaving the newest reply.
    const onScroll = () => (height !== el.clientHeight ? stick() : look());
    el.addEventListener('scroll', onScroll, { passive: true });
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(stick);
    observer?.observe(inner);
    observer?.observe(el);
    return () => {
      el.removeEventListener('scroll', onScroll);
      observer?.disconnect();
    };
  }, [loaded, toReply]);

  const toFirst = () => {
    atNewest.current = false;
    pane.current?.scrollTo?.({ top: 0 });
  };
  // What you send, you see, wherever you were reading.
  const newestPending = pending[pending.length - 1]?.message.client_id ?? undefined;
  useEffect(() => {
    if (newestPending === undefined) return;
    atNewest.current = true;
    const el = pane.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [newestPending]);

  const follow = (next: boolean) => {
    setFollowing(next);
    api.followThread(rootId, next).then(onRead, (e: unknown) => {
      setFollowing(!next);
      setNotice(chatErrorText(e, ''));
    });
  };

  // In the thread, reactions and the rest change this pane's copy too.
  const local: MessageActions = {
    ...actions,
    onThread: () => undefined,
    onReact: (m, emoji) => {
      api.react(m.id, emoji).then(
        (fresh) => {
          setReplies((prev) => prev.map((x) => (x.id === fresh.id ? fresh : x)));
          if (fresh.id === root?.id) setRoot(fresh);
        },
        (e: unknown) => setNotice(chatErrorText(e, ''))
      );
    },
  };

  return (
    <ChatSidePane title={t('thread.title', 'Thread')} subtitle={chatTitle(chat)} onClose={onClose} closeLabel={t('thread.close', 'Close the thread')}>
      {root === null ? (
        <Skeleton className="h-24 w-full" />
      ) : (
        <div ref={body} className="-mx-4 -mt-4 -mb-4 flex flex-1 flex-col">
          {firstAway && (
            <div className="pointer-events-none sticky top-0 z-10 flex h-0 justify-center">
              <Button type="button" variant="outline" size="sm" className="pointer-events-auto mt-2 shrink-0 bg-card shadow-md max-sm:h-12" onClick={toFirst}>
                <Icon name="chevron-up" size={16} />
                {t('thread.first', 'First message')}
              </Button>
            </div>
          )}
          {/* The reply box stands the pane's padding above its end: the last reply needs as much under it. */}
          <div className="grid gap-3 px-4 py-4">
            <Button type="button" variant="outline" size="sm" className="justify-self-start max-sm:h-12" onClick={() => follow(!following)}>
              {following ? t('thread.unfollow', 'Stop following') : t('thread.follow', 'Follow this thread')}
            </Button>
            <MessageRow t={t} api={api} message={root} myId={myId} layout={layout} readMarks={readMarks} actions={local} inThread onMessage={setRoot} onNotice={setNotice} />
            <div className="flex items-center gap-3 text-sm text-muted-foreground" role="separator">
              <span className="h-px flex-1 bg-border" />
              {replies.length === 1 ? t('msg.oneReply', '1 reply') : t('msg.replies', '{count} replies', { count: String(replies.length) })}
              <span className="h-px flex-1 bg-border" />
            </div>
            {replies.map((m) => (
              <div key={m.id} id={`chat-reply-${m.id}`} className="grid gap-3">
                {fresh?.id === m.id && (
                  <div ref={newLine}>
                    <NewLine t={t} count={fresh.count} />
                  </div>
                )}
                <MessageRow
                  highlight={m.id === toReply ? found : undefined}
                  t={t}
                  api={api}
                  message={m}
                  myId={myId}
                  layout={layout}
                  readMarks={readMarks}
                  actions={local}
                  inThread
                  onMessage={(x) => setReplies((prev) => prev.map((y) => (y.id === x.id ? x : y)))}
                  onNotice={setNotice}
                />
              </div>
            ))}
            {pending.map((p) => (
              <MessageRow
                key={p.message.client_id}
                t={t}
                api={api}
                message={p.message}
                myId={myId}
                layout={layout}
                readMarks={readMarks}
                actions={local}
                inThread
                onItsWay={p.onItsWay}
                onMessage={() => undefined}
                onNotice={setNotice}
              />
            ))}
          </div>
          {notice !== null && (
            <p role="alert" className="mx-4 mt-2 rounded-control bg-error-tint px-3 py-2 text-sm text-error-text">
              {notice || t('error.generic', 'Something went wrong with Chat. Please try again.')}
            </p>
          )}
          {canReplyIn(chat) && (
            <div data-thread-reply="" className="sticky bottom-0 mt-auto bg-card pt-3">
              <Composer
                t={t}
                api={api}
                chat={chat}
                myId={myId}
                draftKey={chatDraftKey(myId, chat.id, root.id)}
                threadRoot={root.id}
                placeholder={t('thread.placeholder', 'Reply in thread')}
                alsoLabel={canPostIn(chat) ? t('thread.also', 'Also send to {chat}', { chat: nameInSentence(chatTitle(chat)) }) : undefined}
                onSent={(m) => {
                  setReplies((prev) => (prev.some((x) => x.id === m.id) ? prev : [...prev, m]));
                  onPosted(m);
                }}
                onError={setNotice}
              />
            </div>
          )}
        </div>
      )}
    </ChatSidePane>
  );
}

function SearchPane({
  t,
  api,
  chat,
  people,
  onOpen,
  onClose,
}: {
  t: TranslateFn;
  api: ChatApi;
  chat: ChatDetail;
  people: ChatMember[];
  onOpen: (id: number, words: string) => void;
  onClose: () => void;
}) {
  const { dateTime } = useDateDisplay();
  const [query, setQuery] = useState('');
  const [words, setWords] = useState('');
  const [from, setFrom] = useState<number | null>(null);
  const [results, setResults] = useState<ChatMessage[] | null>(null);

  useEffect(() => {
    if (words === '' && from === null) return;
    let live = true;
    api.search(chat.id, words, from).then(
      (found) => live && setResults(found),
      () => live && setResults([])
    );
    return () => {
      live = false;
    };
  }, [api, chat.id, words, from]);

  const shown = words === '' && from === null ? null : results;
  // A channel can hold hundreds: the people whose name is being typed, then the first few.
  const typed = query.trim().toLowerCase();
  const likely = [...people].sort((a, b) => Number(b.name.toLowerCase().includes(typed)) - Number(a.name.toLowerCase().includes(typed))).slice(0, PEOPLE_SHOWN);

  return (
    <ChatSidePane title={t('search.title', 'Search in this chat')} subtitle={chatTitle(chat)} onClose={onClose} closeLabel={t('search.close', 'Close search')}>
      <SearchField
        inPlace
        value={query}
        onValueChange={(v) => {
          setQuery(v);
          if (v === '') setWords('');
        }}
        onSearch={(v) => setWords(v.trim())}
        label={t('search.label', 'Words to find')}
        clearLabel={t('list.clear', 'Clear search')}
        placeholder={t('search.placeholder', 'Find words in this chat')}
      />
      <div role="group" aria-label={t('search.from', 'From')} className="flex flex-wrap gap-1.5">
        {likely.map((p) =>
          p.type === 'person' ? (
            <button
              key={p.member_id}
              type="button"
              aria-pressed={from === p.profile_id}
              onClick={() => setFrom(from === p.profile_id ? null : p.profile_id)}
              className={cn(
                'inline-flex h-8 items-center gap-1.5 rounded-full border px-2.5 text-sm',
                from === p.profile_id ? 'border-primary-tint bg-primary-tint text-primary-tint-foreground' : 'border-border hover:bg-muted'
              )}
            >
              <Avatar name={p.name} personId={p.profile_id} size={20} />
              {p.name.split(' ')[0]}
            </button>
          ) : null
        )}
      </div>
      {shown === null ? (
        <p className="text-sm text-muted-foreground">{t('search.hint', 'Type words, or pick a person, to find their messages.')}</p>
      ) : shown.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('search.none', 'Nothing matches.')}</p>
      ) : (
        <ul className="grid gap-2">
          {shown.map((m) => (
            <li key={m.id}>
              <button
                type="button"
                onClick={() => onOpen(m.id, words)}
                className="grid w-full gap-1 rounded-control border border-border px-3 py-2 text-start hover:bg-muted"
              >
                <span className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                  <span className="font-medium text-foreground">{m.author?.name}</span>
                  {dateTime(m.created_at)}
                </span>
                <MessageBody text={messageWords(m, t)} mentions={m.mentions} highlight={words.split(/\s+/)} />
              </button>
            </li>
          ))}
        </ul>
      )}
    </ChatSidePane>
  );
}

// ── Beside the chat ──────────────────────────────────────────────────────────

function SidePanel({
  t,
  api,
  level,
  onNotify,
  onClose,
  chat,
  people,
  agents,
  myId,
  focusAgent,
  onFocusAgent,
  onAdd,
  onManage,
  onNews,
  onPrograms,
  onRemove,
  onLeave,
}: {
  t: TranslateFn;
  api: ChatApi;
  level: ChatNotify;
  onNotify: (level: ChatNotify) => void;
  onClose: () => void;
  chat: ChatDetail;
  people: ChatMember[];
  agents: ChatAgentMember[];
  myId: number;
  focusAgent: number | null;
  onFocusAgent: (id: number | null) => void;
  onAdd: (kind: 'person' | 'agent') => void;
  onManage: () => void;
  onNews: () => void;
  onPrograms: () => void;
  onRemove: (memberId: number) => Promise<void>;
  onLeave: () => void;
}) {
  const [everyone, setEveryone] = useState(false);
  const info = chat.channel_info ?? null;
  const inIt = chat.my_member_id !== null;
  const dir = useLanguageDirection();
  const isActive = useIsActive();
  const shown = agents.find((a) => a.member_id === focusAgent) ?? agents[0] ?? null;
  const agentName = (a: ChatAgentMember) => (dir === 'rtl' && a.name_ar ? a.name_ar : a.name);

  return (
    <ChatSidePane
      title={chatTitle(chat)}
      subtitle={t('side.label', 'People and agents in this chat')}
      onClose={onClose}
      closeLabel={t('details.close', 'Close details')}
    >
      {info !== null && <ChannelAbout info={info} onEdit={onManage} onNews={onNews} onPrograms={onPrograms} />}
      <h2 className="text-xs font-semibold text-muted-foreground">{t('side.people', 'People · {count}', { count: String(people.length) })}</h2>
      <ul className="grid gap-3">
        {(everyone ? people : people.slice(0, PEOPLE_SHOWN)).map((p) =>
          p.type === 'person' ? (
            <li key={p.member_id} className="flex items-center gap-1">
              <div className="min-w-0 flex-1">
                <Member
                  name={p.name}
                  personId={p.profile_id}
                  active={isActive(p.profile_id) ? t('active.now', 'Active now') : undefined}
                  tag={<StatusMark profileId={p.profile_id} />}
                  sub={
                    p.profile_id === myId
                      ? t('side.you', 'You')
                      : p.added_by
                        ? t('side.addedBy', 'Added by {name}', {
                            name: p.added_by.name,
                          })
                        : info === null && p.started === true
                          ? t('side.started', 'Started the chat')
                          : t('side.joined', 'Joined')
                  }
                />
              </div>
              {info?.can_manage && !info.general && !info.archived && p.profile_id !== myId && (
                <IconButton tooltip="bottom-end" icon="close" label={t('side.removePerson', 'Remove {name}', { name: p.name })} onClick={() => void onRemove(p.member_id)} />
              )}
            </li>
          ) : null
        )}
      </ul>
      {!everyone && people.length > PEOPLE_SHOWN && (
        <Button variant="ghost" size="sm" className="justify-self-start" onClick={() => setEveryone(true)}>
          {t('side.everyone', 'Show all {count} people', { count: String(people.length) })}
        </Button>
      )}
      {agents.length > 0 && (
        <>
          <h2 className="text-xs font-semibold text-muted-foreground">
            {t('side.agents', 'Agents · {count}', {
              count: String(agents.length),
            })}
          </h2>
          <ul className="grid gap-3">
            {agents.map((a) => (
              <li key={a.member_id}>
                <button
                  type="button"
                  className={cn(
                    'w-full rounded-control text-start',
                    shown?.member_id === a.member_id && agents.length > 1 && 'outline-2 outline-offset-4 outline-primary-tint'
                  )}
                  onClick={() => onFocusAgent(a.member_id)}
                  aria-pressed={shown?.member_id === a.member_id}
                >
                  <Member
                    name={agentName(a)}
                    personId={null}
                    agent
                    tag={<AgentTag t={t} />}
                    sub={
                      a.works_for.id === myId
                        ? t('side.worksForYou', 'Works for you in this chat')
                        : t('side.worksFor', 'Works for {name} in this chat', {
                            name: a.works_for.name.split(' ')[0],
                          })
                    }
                  />
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {shown && <MayDo t={t} agent={shown} name={agentName(shown)} onRemove={() => void onRemove(shown.member_id)} />}
      {inIt && <NotifyChoice t={t} level={level} onNotify={onNotify} />}
      <PhotosAndFiles t={t} api={api} chatId={chat.id} />
      <div className="grid gap-2">
        {inIt && info?.archived !== true && (
          <Button variant="outline" size="sm" icon="plus" className="max-sm:min-h-12" onClick={() => onAdd(info !== null ? 'person' : 'agent')}>
            {t('side.add', 'Add a person or an agent')}
          </Button>
        )}
        {inIt && (chat.type === 'group' ? people.length > 1 : info !== null && !info.general) && (
          <Button variant="ghost" size="sm" className="max-sm:min-h-12" onClick={onLeave}>
            {info !== null ? t('channel.leave', 'Leave this channel') : t('side.leave', 'Leave this chat')}
          </Button>
        )}
      </div>
    </ChatSidePane>
  );
}

/** What the reader hears from this chat (WHIT-1499). */
function NotifyChoice({ t, level, onNotify }: { t: TranslateFn; level: ChatNotify; onNotify: (level: ChatNotify) => void }) {
  const id = useId();
  const dir = useLanguageDirection();
  const choices: { value: ChatNotify; label: string; hint: string }[] = [
    { value: 'all', label: t('notify.all', 'All messages'), hint: '' },
    { value: 'mentions', label: t('notify.mentions', 'Mentions'), hint: t('notify.mentionsHint', 'And the words you chose in your settings') },
    { value: 'nothing', label: t('notify.nothing', 'Nothing'), hint: t('notify.nothingHint', 'Mentions still go to your Inbox') },
  ];
  return (
    <div className="grid gap-2">
      <h2 id={id} className="text-xs font-semibold text-muted-foreground">
        {t('notify.title', 'Notify me about')}
      </h2>
      <RadioGroup dir={dir} aria-labelledby={id} value={level} onValueChange={(v) => onNotify(v as ChatNotify)} className="gap-0">
        {choices.map(({ value, label, hint }) => (
          <label key={value} className="flex min-h-10 cursor-pointer items-center gap-2.5 text-sm max-sm:min-h-12 max-sm:text-base">
            <RadioGroupItem value={value} aria-label={label} />
            <span className="min-w-0">
              {label}
              {hint !== '' && <span className="block text-xs text-muted-foreground">{hint}</span>}
            </span>
          </label>
        ))}
      </RadioGroup>
    </div>
  );
}

/** The chat's photos and files, newest first (UC.8). */
function PhotosAndFiles({ t, api, chatId }: { t: TranslateFn; api: ChatApi; chatId: number }) {
  const [items, setItems] = useState<ChatAttachment[] | null>(null);
  useEffect(() => {
    let live = true;
    api.media(chatId, null).then(
      (found) => live && setItems(found),
      () => live && setItems([])
    );
    return () => {
      live = false;
    };
  }, [api, chatId]);
  if (!items || items.length === 0) return null;
  const photos = items.filter((a) => a.kind === 'image').slice(0, 8);
  const files = items.filter((a) => a.kind === 'file').slice(0, 5);
  return (
    <section className="grid gap-2">
      <h2 className="text-xs font-semibold text-muted-foreground">{t('side.media', 'Photos and files')}</h2>
      {photos.length > 0 && (
        <div className="grid grid-cols-4 gap-1">
          {photos.map((a) => (
            <a key={a.id} href={a.url} target="_blank" rel="noreferrer" className="block aspect-square overflow-hidden rounded-control-sm bg-muted">
              {/* eslint-disable-next-line @next/next/no-img-element -- a signed-in file from the API */}
              <img src={a.url} alt={a.filename ?? t('file.photo', 'Photo')} loading="lazy" className="size-full object-cover" />
            </a>
          ))}
        </div>
      )}
      {files.map((a) => (
        <a key={a.id} href={a.url} download={a.filename ?? undefined} className="flex items-center gap-2 rounded-control px-1 py-1 text-sm hover:bg-muted">
          <Icon name="document" size={16} />
          <span dir="auto" className="min-w-0 flex-1 truncate text-start">
            {a.filename}
          </span>
          <span className="text-xs text-muted-foreground">{fileSize(a.byte_size)}</span>
        </a>
      ))}
    </section>
  );
}

function Member({ name, personId, sub, agent, tag, active }: { name: string; personId: number | null; sub: string; agent?: boolean; tag?: ReactNode; active?: string }) {
  return (
    <span className="grid grid-cols-[2rem_minmax(0,1fr)] items-center gap-2.5 text-sm">
      <Avatar name={name} kind={agent ? 'agent' : 'person'} personId={personId} size={32} status={active ? 'online' : undefined} />
      <span className="min-w-0">
        <span className="flex items-center gap-1.5">
          <b className="truncate font-medium">{name}</b>
          {active && <span className="sr-only">{active}</span>}
          {tag}
        </span>
        <small className="block truncate text-xs text-muted-foreground">{sub}</small>
      </span>
    </span>
  );
}

function MayDo({ t, agent, name, onRemove }: { t: TranslateFn; agent: ChatAgentMember; name: string; onRemove: () => void }) {
  const { date } = useDateDisplay();
  const mode = (m: ChatMode | undefined) => (m === 'allowed' ? t('may.yes', 'Yes') : m === 'ask' ? t('may.ask', 'Asks first') : t('may.no', 'No'));
  const others = Object.entries(agent.actions).filter(([k]) => k !== 'post');
  return (
    <div className="grid gap-1 rounded-card bg-muted px-3 py-2.5 text-xs">
      <b className="mb-0.5 text-sm font-semibold">{t('may.title', 'What {name} may do here', { name })}</b>
      <Row
        label={t('may.read', 'Read this chat')}
        value={
          agent.reads_from
            ? t('may.since', 'Since {date}', {
                date: date(agent.reads_from) ?? '',
              })
            : t('may.everything', 'Everything')
        }
      />
      <Row label={t('may.post', 'Post and reply')} value={mode(agent.actions.post ?? 'allowed')} />
      {others.map(([k, v]) => (
        <Row key={k} label={actionLabel(k)} value={mode(v)} />
      ))}
      <Row label={t('may.other', 'See other chats')} value={t('may.no', 'No')} />
      <Button variant="ghost" size="sm" className="mt-1 justify-self-start px-0 text-destructive" onClick={onRemove}>
        {t('may.remove', 'Remove {name}', { name })}
      </Button>
    </div>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-2">
      <span>{label}</span>
      <span className="text-muted-foreground">{value}</span>
    </div>
  );
}

/** An action key as words, for actions the server names itself ("order_stock" → "Order stock"). */
function actionLabel(key: string): string {
  const words = key.replace(/[_.:-]+/g, ' ').trim();
  return words.charAt(0).toUpperCase() + words.slice(1);
}
