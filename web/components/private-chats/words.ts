'use client';

/** The words private chats share. They are Chat's: `t` is `useTranslation('chat')`. */

import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import type { PrivateDetail, PrivateDirectDetail, PrivateMessage, PrivateName, PrivateRow, ReportReason } from './private-chat-api';

/** A list's name in the reader's language. */
export function usePrivateName(): (name: PrivateName) => string {
  const arabic = String(useLanguageCode() ?? 'en').startsWith('ar');
  return (name) => (arabic && name.ar ? name.ar : name.en);
}

export function useRowTitle(): (row: Pick<PrivateRow, 'type'> & { name?: PrivateName; with?: { name: string } }) => string {
  const name = usePrivateName();
  return (row) => (row.with ? row.with.name : row.name ? name(row.name) : '');
}

/** "Sunday to Thursday" when the days follow each other, else each by name. */
export function daysLine(days: number[], lang: string, to: (first: string, last: string) => string): string {
  // @date-display-ignore: the names of the usual weekdays somebody chose, not a date
  const name = new Intl.DateTimeFormat(lang, { weekday: 'long', timeZone: 'UTC' });
  // 4 January 2026 was a Sunday, day 0.
  const day = (d: number) => name.format(new Date(Date.UTC(2026, 0, 4 + d)));
  const sorted = [...new Set(days)].sort((a, b) => a - b);
  if (sorted.length > 2 && sorted.length < 7) {
    const first = sorted.find((d) => !sorted.includes((d + 6) % 7));
    if (first !== undefined && sorted.every((_, i) => sorted.includes((first + i) % 7))) return to(day(first), day((first + sorted.length - 1) % 7));
  }
  return new Intl.ListFormat(lang, { type: 'conjunction' }).format(sorted.map(day));
}

/** When a member of staff usually answers; null when they don't say. */
export function useUsualLine(): (staff: PrivateDirectDetail['staff'] | undefined) => string | null {
  const t = useTranslation('chat');
  const lang = String(useLanguageCode() ?? 'en');
  return (staff) => {
    const usual = staff?.usual;
    if (!usual?.days || usual.days.length === 0 || !usual.from || !usual.to) return null;
    const days = daysLine(usual.days, lang, (first, last) => t('private.daysTo', '{first} to {last}', { first, last }));
    return t('private.usual', 'Usually answers {days}, {from} to {to}', { days, from: `\u2066${usual.from}\u2069`, to: `\u2066${usual.to}\u2069` });
  };
}

/** Why there is no message box, in place of it; null when they can write. */
export function useWhyNot(): (chat: PrivateDetail) => string | null {
  const t = useTranslation('chat');
  const { date, dateTime } = useDateDisplay();
  return (chat) => {
    if (chat.can_write) return null;
    const until = date(chat.readable_until ?? null);
    if (chat.type === 'group') {
      switch (chat.why_not) {
        case 'managers_only':
          return chat.settings.reply_privately
            ? t('private.why.managersPrivately', 'Only the managers write here. To answer one of them, choose Reply privately on their message.')
            : t('private.why.managers', 'Only the managers write here.');
        case 'paused':
          return chat.paused_until
            ? t('private.why.pausedUntil', 'Writing is paused until {time}.', { time: dateTime(chat.paused_until) ?? '' })
            : t('private.why.paused', 'Writing is paused.');
        case 'stopped':
          return chat.stopped_until
            ? t('private.why.stoppedUntil', 'The managers stopped you from writing here until {time}. You can still read.', { time: dateTime(chat.stopped_until) ?? '' })
            : t('private.why.stopped', 'The managers stopped you from writing here. You can still read.');
        default:
          return until
            ? t('private.why.groupEndedUntil', 'This group has ended. You can read it until {date}. Then it is deleted.', { date: until })
            : t('private.why.groupEnded', 'This group has ended. You can still read it.');
      }
    }
    switch (chat.why_not) {
      case 'closed':
        if (chat.my_role === 'person') return t('private.why.closed', 'This chat is closed. You can still read it.');
        return chat.closed_as === 'moderators' ? t('private.why.closedReport', 'This chat was closed after a report.') : t('private.why.closedYou', 'You closed this chat. {name} can read it and can’t write.', { name: chat.with.name });
      case 'off_here':
        return t('private.why.off', 'Private messages are off in this workspace. You can still read this chat.');
      case 'not_taking':
        return t('private.why.notTaking', '{name} doesn’t take private messages now.', { name: chat.with.name });
      default:
        return until
          ? t('private.why.endedUntil', 'You are no longer in a group together. You can read this chat until {date}. Then it is deleted.', { date: until })
          : t('private.why.ended', 'You are no longer in a group together. You can still read this chat.');
    }
  };
}

/** What stands where a message was. */
export function removedLine(t: TranslateFn, by: PrivateMessage['removed']): string {
  if (by === 'managers') return t('private.removed.managers', 'Removed by the managers');
  if (by === 'moderators') return t('private.removed.moderators', 'Removed after a report');
  return t('msg.deleted', 'This message was deleted');
}

/** The lines a group writes by itself. */
export function eventLine(t: TranslateFn, m: Pick<PrivateMessage, 'event' | 'body'>): string {
  switch (m.event) {
    case 'everyone_writes':
      return t('private.event.everyone', 'Everyone can write here now. Your name shows when you write.');
    case 'managers_write':
      return t('private.event.managers', 'Only the managers write here now');
    case 'paused':
      return t('private.event.paused', 'The managers paused writing');
    case 'resumed':
      return t('private.event.resumed', 'Writing is open again');
    default:
      return m.body;
  }
}

export function reasonLabel(t: TranslateFn, reason: ReportReason): string {
  switch (reason) {
    case 'unkind':
      return t('private.reason.unkind', 'Unkind or bullying');
    case 'threat':
      return t('private.reason.threat', 'A threat');
    case 'sexual':
      return t('private.reason.sexual', 'Sexual');
    case 'spam':
      return t('private.reason.spam', 'Spam or advertising');
    case 'private_details':
      return t('private.reason.details', 'Shares somebody’s private details');
    default:
      return t('private.reason.other', 'Something else');
  }
}
