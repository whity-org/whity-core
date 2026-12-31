'use client';

/**
 * A person's status (design section 47 §6, WHIT-1499): an emoji, a few words
 * and when it ends, and "away" while I'm away is on (OR.1). Everyone's comes
 * with who is active (`lib/live-updates.ts`).
 */

import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Icon } from '@whity/ui/icon';
import { Input } from '@whity/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@whity/ui/popover';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { cn } from '@/lib/utils';
import type { ChatStatus } from '@/lib/chat-wire';
import { setStatuses, useStatusOf } from '@/lib/live-updates';
import { FieldSelect } from '@/components/field-select';
import { type ChatApi } from './chat-api';
import { useChatErrorText } from './use-chat-refusal';

const STATUS_MAX = 100;
const EMOJI = ['📅', '📞', '🎧', '🏠', '🚗', '🍽️', '☕', '🤒', '🌴', '🎉', '🕌', '📚', '🏃', '👶', '💬', '✅'];

/** The emoji a status shows as; every status has one. */
export function statusEmoji(s: ChatStatus): string {
  return s.emoji ?? (s.away ? '🌴' : '💬');
}

/** What a status says, and until when, on one line. */
export function useStatusLine(): (s: ChatStatus) => string {
  const t = useTranslation('chat');
  const { date, time } = useDateDisplay();
  return (s) => {
    const words = s.text ?? (s.away ? t('status.away', 'Away') : '');
    let until = '';
    if (s.away) {
      until = t('status.back', 'Back on {date}', { date: date(s.away.back_on) ?? '' });
    } else if (s.until) {
      const at = isToday(s.until) ? time(s.until) : date(s.until);
      until = at ? t('status.until', 'Until {time}', { time: at }) : '';
    }
    return [words, until].filter((p) => p !== '').join(' · ');
  };
}

function isToday(iso: string): boolean {
  // @date-display-ignore: compares two days, shows neither
  return new Date(iso).toDateString() === new Date().toDateString();
}

/** The emoji beside a name; what it means is read out and shown on hover. */
export function StatusMark({ profileId }: { profileId: number | null | undefined }) {
  const t = useTranslation('chat');
  const status = useStatusOf()(profileId);
  const line = useStatusLine();
  if (!status) return null;
  const says = line(status) || t('status.title', 'Status');
  return (
    <span role="img" aria-label={says} title={says} className="shrink-0">
      {statusEmoji(status)}
    </span>
  );
}

/**
 * Over the message box in a direct chat: the person is away and what they left,
 * or won't hear a notification now. Nothing for any other status.
 */
export function StatusNotice({ profileId, name }: { profileId: number | null; name: string }) {
  const t = useTranslation('chat');
  const { date } = useDateDisplay();
  const status = useStatusOf()(profileId);
  if (!status || (!status.away && !status.paused)) return null;
  const first = name.split(' ')[0];
  return (
    <p className="mx-4 mb-2 rounded-control bg-muted px-3 py-2 text-sm">
      {status.away
        ? t('status.awayNotice', '{name} is away. Back on {date}.', { name: first, date: date(status.away.back_on) ?? '' })
        : t('status.pausedNotice', '{name} has paused notifications.', { name: first })}
      {status.away?.message && (
        <span dir="auto" className="block text-start text-muted-foreground">
          {status.away.message}
        </span>
      )}
    </p>
  );
}

/** The caller's own status at the top of the chat list; opens the dialog. */
export function MyStatus({ api, myId }: { api: ChatApi; myId: number }) {
  const t = useTranslation('chat');
  const status = useStatusOf()(myId);
  const line = useStatusLine();
  const [open, setOpen] = useState(false);
  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="flex h-8 min-w-0 items-center gap-2 rounded-control px-1 text-start text-sm text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring max-sm:h-12 max-sm:text-base"
      >
        {status ? <span aria-hidden="true">{statusEmoji(status)}</span> : <Icon name="comment" size={16} />}
        <span dir="auto" className="min-w-0 truncate">
          {status ? line(status) || t('status.yours', 'Your status') : t('status.set', 'Set a status')}
        </span>
        {status?.paused && (
          <span role="img" aria-label={t('status.pausedMark', 'Notifications paused')} className="shrink-0">
            <Icon name="moon" size={14} />
          </span>
        )}
      </button>
      {open && <StatusDialog api={api} status={status} onClose={() => setOpen(false)} />}
    </>
  );
}

type Ends = 'keep' | '30m' | '1h' | '4h' | 'today' | 'week' | 'never';

/** When a choice ends, as the server takes it; null for until cleared. */
export function endsAt(ends: Exclude<Ends, 'keep'>, now: Date): string | null {
  if (ends === 'never') return null;
  const at = new Date(now);
  if (ends === '30m') at.setMinutes(at.getMinutes() + 30);
  else if (ends === '1h') at.setHours(at.getHours() + 1);
  else if (ends === '4h') at.setHours(at.getHours() + 4);
  else {
    // The end of today, or seven days of it.
    at.setDate(at.getDate() + (ends === 'week' ? 7 : 0));
    at.setHours(23, 59, 59, 0);
  }
  return at.toISOString().replace(/\.\d+Z$/, 'Z');
}

function presets(t: TranslateFn): { emoji: string; text: string; ends: Ends }[] {
  return [
    { emoji: '📅', text: t('status.meeting', 'In a meeting'), ends: '1h' },
    { emoji: '🍽️', text: t('status.lunch', 'At lunch'), ends: '1h' },
    { emoji: '🏠', text: t('status.home', 'Working from home'), ends: 'today' },
    { emoji: '🤒', text: t('status.sick', 'Out sick'), ends: 'today' },
  ];
}

export function StatusDialog({
  api,
  status,
  initial,
  onSaved,
  onClose,
}: {
  api: ChatApi;
  status: ChatStatus | null;
  /** What a new status starts with (`/away`). */
  initial?: { emoji: string; text: string };
  onSaved?: () => void;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const line = useStatusLine();
  const own = status !== null && (status.emoji !== null || status.text !== null) ? status : null;
  const [emoji, setEmoji] = useState(initial?.emoji ?? own?.emoji ?? '');
  const [text, setText] = useState((initial?.text ?? own?.text ?? '').slice(0, STATUS_MAX));
  const [ends, setEnds] = useState<Ends>(own === null ? '1h' : own.until !== null ? 'keep' : 'never');
  const [paused, setPaused] = useState(own?.paused ?? false);
  const [picking, setPicking] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const run = async (change: () => Promise<{ statuses: ChatStatus[] }>) => {
    setBusy(true);
    setError(null);
    try {
      setStatuses((await change()).statuses);
      onSaved?.();
      onClose();
    } catch (e) {
      setBusy(false);
      setError(chatErrorText(e, '') || t('status.error', 'Your status was not saved. Please try again.'));
    }
  };

  const options: { value: Ends; label: string }[] = [
    ...(own?.until ? [{ value: 'keep' as const, label: line({ ...own, text: null, away: null }) }] : []),
    { value: '30m', label: t('status.for30', 'In 30 minutes') },
    { value: '1h', label: t('status.for1h', 'In 1 hour') },
    { value: '4h', label: t('status.for4h', 'In 4 hours') },
    { value: 'today', label: t('status.today', 'At the end of today') },
    { value: 'week', label: t('status.week', 'In a week') },
    { value: 'never', label: t('status.never', 'When I clear it') },
  ];

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[30rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('status.yours', 'Your status')}</DialogTitle>
          <DialogDescription>{t('status.description', 'Your team sees it beside your name in Chat.')}</DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => api.setStatus({ emoji, text: text.trim(), until: ends === 'keep' ? (own?.until ?? null) : endsAt(ends, new Date()), paused }));
          }}
        >
          <div className="flex items-end gap-2">
            <Popover open={picking} onOpenChange={setPicking}>
              <PopoverTrigger asChild>
                <Button type="button" variant="outline" className="size-10 shrink-0 p-0 text-lg" aria-label={emoji ? t('status.emojiNow', 'Emoji: {emoji}. Change it', { emoji }) : t('status.emoji', 'Choose an emoji')}>
                  {emoji ? <span aria-hidden="true">{emoji}</span> : <Icon name="comment" size={18} />}
                </Button>
              </PopoverTrigger>
              <PopoverContent align="start" className="w-auto p-2">
                <div className="grid grid-cols-8 gap-1 max-sm:grid-cols-6">
                  {EMOJI.map((e) => (
                    <button
                      key={e}
                      type="button"
                      aria-label={e}
                      aria-pressed={e === emoji}
                      onClick={() => {
                        setEmoji(e === emoji ? '' : e);
                        setPicking(false);
                      }}
                      className={cn('grid size-10 place-items-center rounded-control text-xl hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring max-sm:size-12', e === emoji && 'bg-primary-tint')}
                    >
                      {e}
                    </button>
                  ))}
                </div>
              </PopoverContent>
            </Popover>
            <div className="min-w-0 flex-1">
              <Input dir="auto" autoFocus label={t('status.words', 'What are you doing?')} value={text} maxLength={STATUS_MAX} onChange={(e) => setText(e.target.value)} />
            </div>
          </div>
          {own === null && (
            <div role="group" aria-label={t('status.suggestions', 'Suggestions')} className="flex flex-wrap gap-1.5">
              {presets(t).map((p) => (
                <button
                  key={p.emoji}
                  type="button"
                  onClick={() => {
                    setEmoji(p.emoji);
                    setText(p.text);
                    setEnds(p.ends);
                  }}
                  className="inline-flex h-8 items-center gap-1.5 rounded-full border border-border px-3 text-sm hover:bg-muted max-sm:h-12 max-sm:text-base"
                >
                  <span aria-hidden="true">{p.emoji}</span>
                  {p.text}
                </button>
              ))}
            </div>
          )}
          <label className="grid gap-1.5 text-sm" htmlFor="chat-status-ends">
            {t('status.ends', 'Clear it')}
            <FieldSelect id="chat-status-ends" value={ends} options={options} onChange={(v) => setEnds(v as Ends)} />
          </label>
          <label className="flex items-start gap-2.5 text-sm">
            <Checkbox checked={paused} onCheckedChange={(on) => setPaused(on === true)} className="mt-0.5" />
            <span className="grid gap-0.5">
              {t('status.pause', 'Pause notifications until then')}
              <span className="text-muted-foreground">{t('status.pauseHint', 'Nothing comes to your devices. Chat and your Inbox fill as usual.')}</span>
            </span>
          </label>
          {error !== null && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
          <DialogFooter>
            {own !== null && (
              <Button type="button" variant="outline" disabled={busy} onClick={() => void run(() => api.clearStatus())}>
                {t('status.clear', 'Clear status')}
              </Button>
            )}
            <Button type="submit" disabled={busy || (emoji === '' && text.trim() === '')}>
              {t('status.save', 'Save')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
