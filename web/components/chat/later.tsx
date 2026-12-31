'use client';

/**
 * What a person puts off in Chat (design section 47 §6, WHIT-1500): messages
 * saved for later, with a reminder in the Inbox when they want one, messages
 * that go out at a time they chose, and drafts from all their devices.
 */

import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { AreaError } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { TimeSelect } from '@/components/time-select';
import { Input } from '@/components/ui/input';
import { nameInSentence, plainChatText } from '@/lib/chat-format';
import { chatDraftKey, dropChatDraft } from '@/lib/chat-drafts';
import { cn } from '@/lib/utils';
import type { ChatDraftKept, ChatLater, ChatReminder, ChatSaved, ChatScheduled } from '@/lib/chat-wire';
import { attachmentsLine } from './attachments';
import { messageWords } from './channel-news';
import { type ChatApi } from './chat-api';
import { ViewHeader, Where, chip, chipOff, chipOn, type ChatPlace } from './keeping-up';
import { chatTitle } from './channels';
import { useChatErrorText } from './use-chat-refusal';

const iso = (at: Date) => at.toISOString().replace(/\.\d+Z$/, 'Z');
const two = (n: number) => String(n).padStart(2, '0');

function toCome(at: Date): boolean {
  return at.getTime() > Date.now();
}

/** The times offered: in one hour, in three, tomorrow and in a week, both at 9 in the morning. */
export function laterTimes(now: Date): { hour: Date; three: Date; tomorrow: Date; week: Date } {
  const day = (days: number) => {
    const at = new Date(now);
    at.setDate(at.getDate() + days);
    at.setHours(9, 0, 0, 0);
    return at;
  };
  return { hour: new Date(now.getTime() + 3_600_000), three: new Date(now.getTime() + 3 * 3_600_000), tomorrow: day(1), week: day(7) };
}

/** Choose when: a suggestion at once, or a day and a time. */
export function WhenDialog({
  title,
  description,
  action,
  ready = true,
  children,
  onPick,
  onClose,
}: {
  title: string;
  description: string;
  /** What the button says for a day and time of one's own. */
  action: string;
  /** Whether what `children` asks for is there. */
  ready?: boolean;
  /** Asked before the time. */
  children?: ReactNode;
  /** Closes by itself once this is done; throws to say why not. */
  onPick: (at: string) => Promise<void>;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const { dateTime } = useDateDisplay();
  const [times] = useState(() => laterTimes(new Date()));
  const [day, setDay] = useState(() => `${times.tomorrow.getFullYear()}-${two(times.tomorrow.getMonth() + 1)}-${two(times.tomorrow.getDate())}`);
  const [time, setTime] = useState('09:00');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const pick = async (at: Date) => {
    if (!toCome(at)) {
      setError(t('later.past', 'Choose a later time.'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await onPick(iso(at));
      onClose();
    } catch (e) {
      setBusy(false);
      setError(chatErrorText(e, '') || generic(t));
    }
  };

  const offers: [string, Date][] = [
    [t('later.in1', 'In 1 hour'), times.hour],
    [t('later.in3', 'In 3 hours'), times.three],
    [t('later.tomorrow', 'Tomorrow morning'), times.tomorrow],
    [t('later.week', 'In a week'), times.week],
  ];

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[26rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        {children}
        <ul className="grid gap-1.5">
          {offers.map(([label, at]) => (
            <li key={label}>
              <button
                type="button"
                disabled={busy || !ready}
                onClick={() => void pick(at)}
                className="flex min-h-10 w-full items-center justify-between gap-3 rounded-control border border-border px-3 text-start text-sm enabled:hover:bg-muted disabled:text-muted-foreground focus-visible:outline-2 focus-visible:outline-ring max-sm:min-h-12 max-sm:text-base"
              >
                {label}
                <span className="text-muted-foreground">{dateTime(iso(at))}</span>
              </button>
            </li>
          ))}
        </ul>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            void pick(new Date(`${day}T${time}`));
          }}
        >
          <fieldset className="grid gap-2">
            <legend className="mb-2 text-sm">{t('later.own', 'Or choose a day and time')}</legend>
            <div className="flex gap-3">
              <div className="min-w-0 flex-1">
                <Input type="date" label={t('later.day', 'Day')} value={day} onChange={(e) => setDay(e.target.value)} />
              </div>
              <TimeSelect label={t('later.time', 'Time')} value={time} onChange={setTime} />
            </div>
          </fieldset>
          {error !== null && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
          <DialogFooter>
            <Button type="submit" disabled={busy || !ready || day === ''}>
              {action}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function generic(t: TranslateFn): string {
  return t('error.generic', 'Something went wrong with Chat. Please try again.');
}

export type LaterPart = 'saved' | 'scheduled' | 'drafts';

/** The Later view: saved messages, messages to send and drafts. */
export function LaterView({
  api,
  myId,
  part: first,
  onOpen,
  onBack,
  onChanged,
}: {
  api: ChatApi;
  myId: number;
  part: LaterPart;
  onOpen: (place: ChatPlace) => void;
  onBack: () => void;
  /** Something was done here: the list's counts changed. */
  onChanged: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const [part, setPart] = useState(first);
  const [later, setLater] = useState<ChatLater | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setLater(await api.later());
      setError(null);
    } catch (e) {
      setError(chatErrorText(e, ''));
    }
  }, [api, chatErrorText]);
  useEffect(() => {
    let live = true;
    api.later().then(
      (all) => live && setLater(all),
      (e: unknown) => live && setError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [api, chatErrorText]);

  /** Does it, then shows what is left. Throws, so a dialog can say why not. */
  const change = async (what: () => Promise<unknown>) => {
    await what();
    setError(null);
    onChanged();
    await load();
  };
  const tryTo = (what: () => Promise<unknown>) => {
    change(what).catch((e: unknown) => setError(chatErrorText(e, '')));
  };

  const parts: [LaterPart, string, number][] = [
    ['saved', t('later.saved', 'Saved'), (later?.saved.length ?? 0) + (later?.reminders.length ?? 0)],
    ['scheduled', t('later.scheduled', 'To send'), later?.scheduled.length ?? 0],
    ['drafts', t('later.drafts', 'Drafts'), later?.drafts.length ?? 0],
  ];
  const empty: Record<LaterPart, [string, string]> = {
    saved: [t('later.savedNone', 'Nothing saved'), t('later.savedAbout', 'Open a message’s ⋯ and choose Save for later, or Remind me to find it in your Inbox at a time you choose. To be reminded of something else, write /remind in any chat. Only you see what is here.')],
    scheduled: [t('later.scheduledNone', 'Nothing to send'), t('later.scheduledAbout', 'Write a message, then press the clock beside Send to choose when it goes out.')],
    drafts: [t('later.draftsNone', 'No drafts'), t('later.draftsAbout', 'What you start writing is kept here, on all your devices, until you send it.')],
  };

  return (
    <section aria-label={t('later.title', 'Later')} className="flex min-h-0 min-w-0 flex-1 flex-col">
      <ViewHeader title={t('later.title', 'Later')} onBack={onBack}>
        <div role="group" aria-label={t('list.show', 'Show')} className="flex flex-wrap gap-1.5">
          {parts.map(([value, label, count]) => (
            <button key={value} type="button" aria-pressed={part === value} onClick={() => setPart(value)} className={cn(chip, part === value ? chipOn : chipOff)}>
              {label}
              {count > 0 && <span>{count}</span>}
            </button>
          ))}
        </div>
      </ViewHeader>
      <div className="min-h-0 flex-1 overflow-y-auto p-4">
        {error !== null && later !== null && (
          <p role="alert" className="mb-3 rounded-control bg-error-tint px-3 py-2 text-sm text-error-text">
            {error || generic(t)}
          </p>
        )}
        {later === null ? (
          error !== null ? (
            <AreaError message={error || generic(t)} retryLabel={t('action.retry', 'Try again')} onRetry={() => void load()} />
          ) : (
            <div className="grid gap-3" aria-busy="true">
              {[0, 1, 2].map((i) => (
                <Skeleton key={i} className="h-28 w-full" />
              ))}
            </div>
          )
        ) : later[part].length + (part === 'saved' ? later.reminders.length : 0) === 0 ? (
          <EmptyState icon={<Icon name="clock" size={28} />} title={empty[part][0]} description={empty[part][1]} />
        ) : (
          <ul className="grid gap-3">
            {part === 'saved' && later.reminders.map((r) => <ReminderItem key={`r${r.id}`} t={t} api={api} reminder={r} onOpen={onOpen} change={change} tryTo={tryTo} />)}
            {part === 'saved' && later.saved.map((s) => <SavedItem key={s.message.id} t={t} api={api} saved={s} onOpen={onOpen} change={change} tryTo={tryTo} />)}
            {part === 'scheduled' && later.scheduled.map((s) => <ScheduledItem key={s.id} t={t} api={api} message={s} onOpen={onOpen} change={change} tryTo={tryTo} />)}
            {part === 'drafts' &&
              later.drafts.map((d) => (
                <DraftItem
                  key={`${d.chat_id}:${d.thread_root}`}
                  t={t}
                  draft={d}
                  onOpen={onOpen}
                  onDelete={() =>
                    tryTo(async () => {
                      await api.draft(d.chat_id, d.thread_root, { text: '', mentions: [] });
                      dropChatDraft(chatDraftKey(myId, d.chat_id, d.thread_root ?? undefined));
                    })
                  }
                />
              ))}
          </ul>
        )}
      </div>
    </section>
  );
}

/** One of them: where it is, its words (which open it), and what can be done. */
function Card({ where, at, marked = false, openLabel, onOpen, children, actions }: { where: ReactNode; at: ReactNode; marked?: boolean; openLabel?: string; onOpen?: () => void; children: ReactNode; actions: ReactNode }) {
  const about = (
    <>
      <span className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        {where}
        {at}
      </span>
      {children}
    </>
  );
  return (
    <li className={cn('grid gap-2.5 rounded-card border border-border border-s-[3px] bg-card px-4 py-3', marked && 'border-s-primary')}>
      {onOpen ? (
        <button type="button" aria-label={openLabel} onClick={onOpen} className="grid w-full gap-2 rounded-control text-start hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring">
          {about}
        </button>
      ) : (
        <div className="grid gap-2">{about}</div>
      )}
      <div className="flex flex-wrap gap-2">{actions}</div>
    </li>
  );
}

interface Doing {
  change: (what: () => Promise<unknown>) => Promise<void>;
  tryTo: (what: () => Promise<unknown>) => void;
}

/** Where it stands: the reminder came, or comes then. */
function Reminds({ t, of: { remind_at: at, reminded_at: came } }: { t: TranslateFn; of: Pick<ChatReminder, 'remind_at' | 'reminded_at'> }) {
  const { dateTime } = useDateDisplay();
  if (came !== null) return <span className="text-sm font-medium text-primary">{t('later.reminded', 'Reminder came {time}', { time: dateTime(came) ?? '' })}</span>;
  return <span className="text-sm">{t('later.remindsAt', 'Reminder {time}', { time: dateTime(at) ?? '' })}</span>;
}

/** In the person's own words (`/remind`). */
function ReminderItem({ t, api, reminder: r, onOpen, change, tryTo }: { t: TranslateFn; api: ChatApi; reminder: ChatReminder; onOpen: (place: ChatPlace) => void } & Doing) {
  const [moving, setMoving] = useState(false);
  const chat = r.chat;
  return (
    <>
      <Card
        where={chat ? <Where t={t} title={chatTitle(chat)} inThread={false} /> : <span className="text-sm text-muted-foreground">{t('later.yourReminder', 'Your reminder')}</span>}
        at={<Reminds t={t} of={r} />}
        marked={r.reminded_at !== null}
        onOpen={chat ? () => onOpen({ chatId: chat.id }) : undefined}
        actions={
          <>
            <Button type="button" size="sm" variant="outline" onClick={() => tryTo(() => api.reminderDone(r.id))}>
              <Icon name="check" size={14} />
              {t('later.done', 'Done')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setMoving(true)}>
              <Icon name="clock" size={14} />
              {r.reminded_at !== null ? t('later.again', 'Remind me again') : t('later.changeTime', 'Change time')}
            </Button>
          </>
        }
      >
        <span dir="auto" className="line-clamp-4 text-start text-base break-words whitespace-pre-line">
          {r.body}
        </span>
      </Card>
      {moving && (
        <WhenDialog
          title={t('later.remindTitle', 'Remind me')}
          description={t('command.remindAbout', 'It comes to your Inbox then. Only you know.')}
          action={t('later.remindSet', 'Set the reminder')}
          onPick={(at) => change(() => api.moveReminder(r.id, at))}
          onClose={() => setMoving(false)}
        />
      )}
    </>
  );
}

function SavedItem({ t, api, saved, onOpen, change, tryTo }: { t: TranslateFn; api: ChatApi; saved: ChatSaved; onOpen: (place: ChatPlace) => void } & Doing) {
  const { dateTime } = useDateDisplay();
  const [reminding, setReminding] = useState(false);
  const m = saved.message;
  const words = plainChatText(messageWords(m, t)) || (m.block?.type === 'poll' ? m.block.question : (m.block?.title ?? attachmentsLine(t, m.attachments)));
  return (
    <>
      <Card
        where={<Where t={t} title={chatTitle(saved.chat)} inThread={m.thread_root_id !== null} />}
        at={
          saved.reminded_at !== null || saved.remind_at !== null ? (
            <Reminds t={t} of={saved} />
          ) : (
            <span className="text-xs text-muted-foreground">{dateTime(m.created_at)}</span>
          )
        }
        marked={saved.reminded_at !== null}
        onOpen={() => onOpen({ chatId: saved.chat.id, message: m.id, ...(m.thread_root_id !== null ? { thread: m.thread_root_id } : {}) })}
        actions={
          <>
            <Button type="button" size="sm" variant="outline" onClick={() => tryTo(() => api.unsave(m.id))}>
              <Icon name="check" size={14} />
              {t('later.done', 'Done')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setReminding(true)}>
              <Icon name="clock" size={14} />
              {saved.remind_at !== null ? t('later.changeTime', 'Change time') : t('msg.remind', 'Remind me')}
            </Button>
          </>
        }
      >
        <span className="grid grid-cols-[1.5rem_minmax(0,1fr)] gap-2">
          <Avatar name={m.author?.name ?? ''} kind={m.author?.type === 'agent' ? 'agent' : 'person'} personId={m.author?.profile_id} size={24} />
          <span className="min-w-0">
            <span className="block truncate text-sm font-medium">{m.author?.name}</span>
            <span dir="auto" className="line-clamp-3 text-start text-base break-words">
              {words}
            </span>
          </span>
        </span>
      </Card>
      {reminding && <RemindDialog onPick={(at) => change(() => api.save(m.id, at))} onClose={() => setReminding(false)} />}
    </>
  );
}

export function RemindDialog({ onPick, onClose }: { onPick: (at: string) => Promise<void>; onClose: () => void }) {
  const t = useTranslation('chat');
  return (
    <WhenDialog
      title={t('later.remindTitle', 'Remind me')}
      description={t('later.remindAbout', 'The message comes back to your Inbox then. Only you know.')}
      action={t('later.remindSet', 'Set the reminder')}
      onPick={onPick}
      onClose={onClose}
    />
  );
}

export function SendLaterDialog({ onPick, onClose }: { onPick: (at: string) => Promise<void>; onClose: () => void }) {
  const t = useTranslation('chat');
  return (
    <WhenDialog
      title={t('later.sendTitle', 'Send later')}
      description={t('later.sendAbout', 'It goes out then in your name, even when {product} is closed. Until then it waits in Later.')}
      action={t('later.sendSet', 'Send it then')}
      onPick={onPick}
      onClose={onClose}
    />
  );
}

function ScheduledItem({ t, api, message: s, onOpen, change, tryTo }: { t: TranslateFn; api: ChatApi; message: ChatScheduled; onOpen: (place: ChatPlace) => void } & Doing) {
  const { dateTime } = useDateDisplay();
  const [asking, setAsking] = useState<'time' | 'words' | 'delete' | null>(null);
  const close = () => setAsking(null);
  return (
    <>
      <Card
        where={<Where t={t} title={chatTitle(s.chat)} inThread={s.thread_root !== null} />}
        at={
          s.not_sent !== null ? (
            <span className="text-sm font-medium text-error-text">{t('later.notSent', 'Not sent')}</span>
          ) : (
            <span className="text-sm">{t('later.goesOut', 'Goes out {time}', { time: dateTime(s.send_at) ?? '' })}</span>
          )
        }
        marked={s.not_sent !== null}
        onOpen={() => onOpen({ chatId: s.chat.id, ...(s.thread_root !== null ? { thread: s.thread_root } : {}) })}
        actions={
          <>
            <Button type="button" size="sm" variant="outline" onClick={() => tryTo(() => api.sendScheduled(s.id))}>
              <Icon name="send" size={14} />
              {t('later.sendNow', 'Send now')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setAsking('time')}>
              <Icon name="clock" size={14} />
              {t('later.changeTime', 'Change time')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setAsking('words')}>
              <Icon name="edit" size={14} />
              {t('msg.edit', 'Edit')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setAsking('delete')}>
              <Icon name="delete" size={14} />
              {t('msg.delete', 'Delete')}
            </Button>
          </>
        }
      >
        {s.body !== '' && (
          <span dir="auto" className="line-clamp-4 text-start text-base break-words whitespace-pre-line">
            {plainChatText(s.body)}
          </span>
        )}
        {s.files > 0 && (
          <span className="flex items-center gap-1.5 text-sm text-muted-foreground">
            <Icon name="attach" size={14} />
            {s.files === 1 ? t('later.oneFile', '1 file') : t('later.files', '{count} files', { count: String(s.files) })}
          </span>
        )}
        {s.not_sent !== null && <span className="text-sm text-error-text">{s.not_sent}</span>}
      </Card>
      {asking === 'time' && <SendLaterDialog onPick={(at) => change(() => api.reschedule(s.id, { at }))} onClose={close} />}
      {asking === 'words' && <WordsDialog t={t} message={s} onSave={(body) => change(() => api.reschedule(s.id, { body }))} onClose={close} />}
      <ConfirmAction
        open={asking === 'delete'}
        onOpenChange={(o) => !o && close()}
        title={t('later.deleteTitle', 'Delete this message?')}
        description={t('later.deleteBody', 'It won’t be sent, and its words are gone.')}
        confirmLabel={t('msg.delete', 'Delete')}
        cancelLabel={t('delete.keep', 'Keep it')}
        variant="destructive"
        onConfirm={() => {
          close();
          tryTo(() => api.cancelScheduled(s.id));
        }}
      />
    </>
  );
}

function WordsDialog({ t, message, onSave, onClose }: { t: TranslateFn; message: ChatScheduled; onSave: (body: string) => Promise<void>; onClose: () => void }) {
  const chatErrorText = useChatErrorText();
  const [words, setWords] = useState(message.body);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[30rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('later.wordsTitle', 'Edit the message')}</DialogTitle>
          <DialogDescription>{t('later.wordsAbout', 'For {name}. It still goes out at the same time.', { name: nameInSentence(chatTitle(message.chat)) })}</DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            setBusy(true);
            onSave(words).then(onClose, (why: unknown) => {
              setBusy(false);
              setError(chatErrorText(why, '') || generic(t));
            });
          }}
        >
          <Textarea dir="auto" autoFocus rows={5} maxLength={4000} aria-label={t('compose.label', 'Message')} value={words} onChange={(e) => setWords(e.target.value)} />
          {error !== null && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
          <DialogFooter>
            <Button type="submit" disabled={busy || (words.trim() === '' && message.files === 0)}>
              {t('compose.save', 'Save')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function DraftItem({ t, draft, onOpen, onDelete }: { t: TranslateFn; draft: ChatDraftKept; onOpen: (place: ChatPlace) => void; onDelete: () => void }) {
  const { dateTime } = useDateDisplay();
  const [deleting, setDeleting] = useState(false);
  const open = () => onOpen({ chatId: draft.chat_id, ...(draft.thread_root !== null ? { thread: draft.thread_root } : {}) });
  return (
    <>
      <Card
        where={<Where t={t} title={draft.chat ? chatTitle(draft.chat) : ''} inThread={draft.thread_root !== null} />}
        at={<span className="text-xs text-muted-foreground">{dateTime(draft.updated_at)}</span>}
        onOpen={open}
        actions={
          <>
            <Button type="button" size="sm" variant="outline" onClick={open}>
              <Icon name="edit" size={14} />
              {t('later.carryOn', 'Carry on writing')}
            </Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setDeleting(true)}>
              <Icon name="delete" size={14} />
              {t('msg.delete', 'Delete')}
            </Button>
          </>
        }
      >
        <span dir="auto" className="line-clamp-3 text-start text-base break-words">
          {plainChatText(draft.body)}
        </span>
      </Card>
      <ConfirmAction
        open={deleting}
        onOpenChange={setDeleting}
        title={t('later.draftTitle', 'Delete this draft?')}
        description={t('later.draftBody', 'It goes from all your devices.')}
        confirmLabel={t('msg.delete', 'Delete')}
        cancelLabel={t('delete.keep', 'Keep it')}
        variant="destructive"
        onConfirm={() => {
          setDeleting(false);
          onDelete();
        }}
      />
    </>
  );
}
