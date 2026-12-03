'use client';

/**
 * Commands in the message box (design section 47 §6, WHIT-1503): `/task`,
 * `/remind`, `/poll`, `/away`, `/meet`, and those that plugins add.
 *
 * A command is the first thing in the box. What it opens starts with the words
 * written after it, and those stay in the box until it is done. Words that
 * start with a slash but name no command are sent like any others.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { IconButton } from '@whity/ui/icon-button';
import { Skeleton } from '@whity/ui/skeleton';
import { AreaError } from '@whity/ui/page-states';
import { useLanguageDirection, useTranslation } from '@whity/features/i18n';
import { wallClockAt, zonedDate } from '@whity/features/datetime';
import { Input } from '@/components/ui/input';
import { EventDialog } from '@/components/calendar/event-dialog';
import { useCalendarAccess, useCalendarBasics } from '@/components/calendar/use-calendar-basics';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { useActionPermission } from '@/hooks/useActionPermission';
import { addDays, type CalendarDate } from '@/lib/calendar/layout';
import { useToast } from '@/lib/toast-context';
import type { ChatCommandAnswer, ChatDetail, ChatPluginCommand } from '@/lib/chat-wire';
import type { ChatApi } from './chat-api';
import { chatTitle } from './channels';
import { StatusDialog } from './chat-status';
import { MessageBody } from './message-parts';
import { WhenDialog } from './later';

export interface ChatCommand {
  key: string;
  name: string;
  about: string;
  /** What to write after it, when it needs that. */
  hint: string | null;
  /** The plugin that adds it; null for Whity's own. */
  plugin: string | null;
  /** The plugin's route. */
  route: string | null;
}

type OwnCommand = 'task' | 'remind' | 'poll' | 'away' | 'meet';

/** Invited by `/meet` from the start; a bigger chat's people are picked in the dialog. */
const MEET_WITH = 20;

/** What is being looked for while only a command is being typed; null when it is something else. */
export function commandQuery(text: string): string | null {
  return /^\/([a-z0-9-]*)$/i.exec(text)?.[1].toLowerCase() ?? null;
}

/** The command a text starts with, and the words after it. */
export function readCommand(text: string): { name: string; words: string } | null {
  const found = /^\/([a-z][a-z0-9-]*)(?:\s+([\s\S]*))?$/i.exec(text.trim());
  return found ? { name: found[1].toLowerCase(), words: (found[2] ?? '').trim() } : null;
}

/** The commands this person has in Chat. Plugins are asked the first time a slash is typed. */
export function useChatCommands(api: ChatApi): { commands: ChatCommand[]; load: () => Promise<ChatCommand[]> } {
  const t = useTranslation('chat');
  const arabic = useLanguageDirection() === 'rtl';
  const canTask = useActionPermission('tasks:write').allowed;
  const canMeet = useActionPermission('calendar:write').allowed;
  const [added, setAdded] = useState<ChatPluginCommand[]>([]);
  const asked = useRef<Promise<ChatPluginCommand[]> | null>(null);

  const all = useCallback(
    (plugins: ChatPluginCommand[]): ChatCommand[] => {
      const own: [OwnCommand, string, boolean][] = [
        ['task', t('command.task', 'Make a task'), canTask],
        ['remind', t('command.remind', 'Be reminded in your Inbox'), true],
        ['poll', t('command.poll', 'Ask this chat to vote'), true],
        ['away', t('command.away', 'Show that you are away'), true],
        ['meet', t('command.meet', 'Put a meeting in the calendar'), canMeet],
      ];
      return [
        ...own.filter(([, , can]) => can).map(([name, about]): ChatCommand => ({ key: name, name, about, hint: null, plugin: null, route: null })),
        ...plugins.map((c): ChatCommand => {
          const word = (w: { en: string; ar: string }) => (arabic ? w.ar : w.en);
          return { key: c.route + c.name, name: c.name, about: word(c.description), hint: c.hint ? word(c.hint) : null, plugin: word(c.plugin), route: c.route };
        }),
      ];
    },
    [t, arabic, canTask, canMeet]
  );

  const load = useCallback(async () => {
    asked.current ??= api.commands().then((found) => {
      setAdded(found);
      return found;
    });
    try {
      return all(await asked.current);
    } catch (e) {
      // The next slash asks again.
      asked.current = null;
      throw e;
    }
  }, [api, all]);

  return { commands: useMemo(() => all(added), [all, added]), load };
}

/** What Whity's own commands open. `poll` is the message box's own dialog. */
export function CommandDialog({
  api,
  chat,
  myId,
  threadRoot,
  command,
  words,
  onDone,
  onClose,
}: {
  api: ChatApi;
  chat: ChatDetail;
  myId: number;
  threadRoot?: number;
  command: Exclude<OwnCommand, 'poll'>;
  words: string;
  /** It did what it is for; the box can be emptied. */
  onDone: () => void;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const { addToast } = useToast();

  if (command === 'task') {
    return (
      <NewTaskDialog
        initialTitle={words.split('\n')[0].slice(0, 200)}
        initialDetail={t('command.taskDetail', '{text}\n\nFrom {chat}: {link}', {
          text: words,
          chat: chatTitle(chat),
          link: `${window.location.origin}/chat?c=${chat.id}${threadRoot ? `&t=${threadRoot}` : ''}`,
        }).trim()}
        onClose={onClose}
        onCreated={() => {
          addToast(t('task.done', 'Task created in Taskaat.'), 'success');
          onDone();
          onClose();
        }}
      />
    );
  }
  if (command === 'remind') {
    return (
      <ReminderDialog
        words={words}
        onPick={async (body, at) => {
          await api.addReminder(chat.id, body, at);
          addToast(t('later.reminderSet', 'Reminder set. It comes to your Inbox.'), 'success');
          onDone();
        }}
        onClose={onClose}
      />
    );
  }
  if (command === 'away') {
    return <StatusDialog api={api} status={null} initial={{ emoji: '🌴', text: words || t('status.away', 'Away') }} onSaved={onDone} onClose={onClose} />;
  }
  return <MeetDialog chat={chat} myId={myId} words={words} onDone={onDone} onClose={onClose} />;
}

/** Be reminded of something, in one's own words. */
function ReminderDialog({ words, onPick, onClose }: { words: string; onPick: (body: string, at: string) => Promise<void>; onClose: () => void }) {
  const t = useTranslation('chat');
  const [body, setBody] = useState(words.slice(0, 500));
  return (
    <WhenDialog
      title={t('later.remindTitle', 'Remind me')}
      description={t('command.remindAbout', 'It comes to your Inbox then. Only you know.')}
      action={t('later.remindSet', 'Set the reminder')}
      ready={body.trim() !== ''}
      onPick={(at) => onPick(body.trim(), at)}
      onClose={onClose}
    >
      <Input dir="auto" autoFocus label={t('command.remindWhat', 'What about?')} value={body} maxLength={500} onChange={(e) => setBody(e.target.value)} />
    </WhenDialog>
  );
}

/** The next half hour in the workspace; late in the evening, tomorrow at nine. */
export function nextHalfHour(now: Date, timeZone: string): { date: CalendarDate; minute: number } {
  const clock = wallClockAt(now, timeZone);
  const minute = Math.ceil((clock.hour * 60 + clock.minute + 1) / 30) * 30;
  const today = zonedDate(timeZone, now);
  return minute >= 22 * 60 ? { date: addDays(today, 1), minute: 9 * 60 } : { date: today, minute };
}

/** The calendar's own dialog, with this chat's people. */
function MeetDialog({ chat, myId, words, onDone, onClose }: { chat: ChatDetail; myId: number; words: string; onDone: () => void; onClose: () => void }) {
  const t = useTranslation('chat');
  const basics = useCalendarBasics();
  const access = useCalendarAccess();
  const [now] = useState(() => new Date());
  const title = t('command.meetTitle', 'Plan a meeting');

  if (!basics.data) {
    return (
      <Dialog open onOpenChange={(o) => !o && onClose()}>
        <DialogContent className="sm:max-w-[26rem]" closeLabel={t('action.close', 'Close')}>
          <DialogHeader>
            <DialogTitle>{title}</DialogTitle>
            <DialogDescription>{t('command.meetLoading', 'Getting the calendar…')}</DialogDescription>
          </DialogHeader>
          {basics.error ? (
            <AreaError message={t('command.meetError', 'The calendar could not be opened. Please try again.')} retryLabel={t('action.retry', 'Try again')} onRetry={() => void basics.refetch()} />
          ) : (
            <Skeleton className="h-40 w-full" />
          )}
        </DialogContent>
      </Dialog>
    );
  }
  const { staff, rooms, timeZone } = basics.data;
  const others = chat.members.flatMap((m) => (m.type === 'person' && m.profile_id !== myId ? [m.profile_id] : []));
  const invited = others.length <= MEET_WITH ? others.filter((id) => staff.some((s) => s.profile_id === id)) : [];
  const left = others.length - invited.length;
  const start = nextHalfHour(now, timeZone);
  return (
    <EventDialog
      open
      onOpenChange={(o) => !o && onClose()}
      event={null}
      staff={staff}
      rooms={rooms}
      timeZone={timeZone}
      me={access.me}
      canManage={access.canManage}
      canChange
      initialDate={start.date}
      initialMinute={start.minute}
      initialTitle={words.split('\n')[0] || (chat.type === 'direct' ? '' : chatTitle(chat))}
      initialPeople={invited}
      note={
        others.length > MEET_WITH
          ? t('command.meetMany', 'Many people are in this chat, so nobody is invited yet. Choose the guests.')
          : left === 1
            ? t('command.meetOneLeft', 'One person in this chat has no calendar here, so they are not invited. Tell them in the chat.')
            : left > 1
              ? t('command.meetSomeLeft', '{count} people in this chat have no calendar here, so they are not invited. Tell them in the chat.', { count: String(left) })
              : undefined
      }
      onSaved={onDone}
    />
  );
}

/** What a plugin answered: for the person alone, until they send it. */
export function CommandAnswer({ name, plugin, answer, busy, onSend, onClose }: { name: string; plugin: string; answer: ChatCommandAnswer; busy: boolean; onSend: () => void; onClose: () => void }) {
  const t = useTranslation('chat');
  const card = useRef<HTMLElement>(null);
  useEffect(() => {
    // Some browsers answer with a promise, which an effect must not.
    card.current?.scrollIntoView?.({ block: 'nearest' });
  }, []);
  return (
    <section ref={card} aria-label={t('command.answer', 'Answer to /{name}', { name })} aria-live="polite" className="grid grid-cols-[minmax(0,1fr)] gap-2 rounded-card border border-dashed border-border bg-card px-4 py-3">
      <header className="flex items-center gap-2">
        <span className="min-w-0 flex-1 truncate text-sm text-muted-foreground">
          <bdi className="font-medium text-foreground">{plugin}</bdi> · {t('command.onlyYou', 'Only you see this')}
        </span>
        <IconButton icon="close" label={t('command.dismiss', 'Close the answer')} onClick={onClose} />
      </header>
      <div className="max-h-60 min-w-0 overflow-y-auto">
        <MessageBody text={answer.text} mentions={[]} />
      </div>
      {answer.share && (
        <Button type="button" variant="outline" size="sm" className="justify-self-start max-sm:h-12" disabled={busy} onClick={onSend}>
          {t('command.send', 'Send it to the chat')}
        </Button>
      )}
    </section>
  );
}
