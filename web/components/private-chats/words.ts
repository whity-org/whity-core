'use client';

/** The words private chats share. They are Chat's: `t` is `useTranslation('chat')`. */

import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { ChatError } from '@/components/chat/chat-api';
import { nameInSentence } from '@/lib/chat-format';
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
        return chat.closed_as === 'moderators' ? t('private.why.closedReport', 'This chat was closed after a report.') : t('private.why.closedYou', 'You closed this chat. {name} can read it and can’t write.', { name: nameInSentence(chat.with.name) });
      case 'off_here':
        return t('private.why.off', 'Private messages are off in this workspace. You can still read this chat.');
      case 'not_taking':
        return t('private.why.notTaking', '{name} doesn’t take private messages now.', { name: nameInSentence(chat.with.name) });
      default:
        return until
          ? t('private.why.endedUntil', 'You are no longer in a group together. You can read this chat until {date}. Then it is deleted.', { date: until })
          : t('private.why.ended', 'You are no longer in a group together. You can still read this chat.');
    }
  };
}

/** Whoever wrote it. Another private person has no name here while only the managers write. */
export function authorName(t: TranslateFn, m: Pick<PrivateMessage, 'author'>): string {
  if (m.author?.name === null) return t('private.somebodyHere', 'Somebody in the group');
  return m.author?.name || t('private.someone', 'Somebody who left');
}

/** Why a call failed, in the reader's language. The server names the reason; its own sentence is English. */
export function privateErrorText(t: TranslateFn, e: unknown, generic: string): string {
  if (!(e instanceof ChatError)) return generic;
  const max = String(e.why.max ?? '');
  switch (e.why.code) {
    case 'message_empty':
      return t('private.refused.empty', 'Write something first.');
    case 'message_emptied':
      return t('private.refused.emptied', 'The message is empty. To take it back, delete it instead.');
    case 'message_too_long':
      return t('private.refused.long', 'The message is too long. It can have up to {max} characters.', { max });
    case 'note_too_long':
      return t('private.refused.note', 'This is too long. It can have up to {max} characters.', { max });
    case 'too_many_messages':
      return t('private.refused.manyMessages', 'That is a lot of messages at once. Wait a few minutes, then send it.');
    case 'message_gone':
      return t('private.refused.messageGone', 'This message isn’t here any more.');
    case 'chat_gone':
      return t('private.gone', 'You can’t open this chat any more');
    case 'not_your_message':
      return t('private.refused.notYours', 'Only the person who wrote a message can change it.');
    case 'change_too_late':
      return t('private.refused.changeLate', 'A message can be changed for 2 days after it was sent.');
    case 'delete_too_late':
      return t('private.refused.deleteLate', 'A message can be deleted for everyone for 2 days after it was sent.');
    case 'delete_own_only':
      return t('private.refused.deleteOwn', 'You can delete only your own messages. You can report this one.');
    case 'managers_remove':
      return t('private.refused.managersRemove', 'Only the managers can remove what others wrote.');
    case 'changed_too_often':
      return t('private.refused.changedOften', 'This message was changed too many times. Write a new one.');
    case 'file_kind':
      return t('private.refused.fileKind', 'You can send photos, PDF, Word, Excel and PowerPoint files here.');
    case 'file_too_large':
      return max === '' ? t('private.refused.fileLargeAny', 'This file is too large.') : t('private.refused.fileLarge', 'This file is too large. It can be up to {max} MB.', { max });
    case 'too_many_files':
      return t('private.refused.manyFiles', 'That is a lot of files at once. Try again in an hour.');
    case 'too_many_on_message':
      return t('private.refused.filesOnOne', 'One message can have up to {max} files.', { max });
    case 'file_not_stored':
    case 'file_not_yours':
      return t('private.refused.fileAgain', 'The file didn’t arrive. Remove it and add it again.');
    case 'file_gone':
      return t('private.refused.fileGone', 'This file isn’t here any more.');
    case 'no_files_here':
      return t('private.refused.noFiles', 'Files can’t be sent here.');
    case 'managers_send_files':
      return t('private.refused.managersFiles', 'Only the managers send files in this group.');
    case 'managers_only':
      return t('private.why.managers', 'Only the managers write here.');
    case 'paused':
      return t('private.why.paused', 'Writing is paused.');
    case 'stopped':
      return t('private.why.stopped', 'The managers stopped you from writing here. You can still read.');
    case 'ended':
      return t('private.refused.readOnly', 'This chat can only be read now.');
    case 'closed':
      return t('private.why.closed', 'This chat is closed. You can still read it.');
    case 'off_here':
      return t('private.why.off', 'Private messages are off in this workspace. You can still read this chat.');
    case 'not_taking':
      return t('private.refused.notTaking', 'They don’t take private messages now.');
    case 'cannot_write_to_them':
      return t('private.refused.notThem', 'You can’t write to this person any more.');
    case 'cannot_reply_privately':
      return t('private.refused.noReply', 'You can’t reply privately to this message.');
    case 'staff_close':
      return t('private.refused.staffClose', 'Only the member of staff can close this chat or open it again.');
    case 'closed_after_report':
      return t('private.refused.closedReport', 'This chat was closed after a report, so it can’t be opened again here.');
    case 'list_gone':
      return t('private.refused.listGone', 'This list isn’t there any more, or it has ended.');
    case 'admins_make_groups':
      return t('private.refused.adminsMake', 'In this workspace, administrators make these groups.');
    case 'managers_make_group':
      return t('private.refused.managersMake', 'Only the people who manage this list can make its group.');
    case 'names_hidden':
      return t('private.refused.names', 'Names aren’t shown in this group.');
    case 'not_in_group':
      return t('private.refused.notInGroup', 'They are no longer in this group.');
    case 'manager_not_stopped':
      return t('private.refused.managerStop', 'A manager can’t be stopped. Take them off the list instead.');
    case 'managers_change':
      return t('private.refused.managersChange', 'Only the people who manage this group can do this.');
    case 'workspace_forbids':
      return t('private.set.locked', 'Turned off for the whole workspace.');
    case 'pause_end':
      return t('private.refused.pause', 'Choose a time in the next {max} days.', { max });
    case 'usual_times':
      return t('private.refused.usual', 'Choose the days, and an end after the start.');
    case 'your_message':
      return t('private.refused.yourMessage', 'This message is yours. You can delete it instead.');
    case 'too_many_reports':
      return t('private.refused.manyReports', 'Your other reports are still waiting for an answer. Try again when some are handled.');
    case 'report_decided':
      return t('private.refused.decided', 'This report was already handled.');
    case 'nothing_closed':
      return t('private.refused.nothingClosed', 'There is no closed chat to open again.');
    case 'cannot_invite':
      return t('private.refused.invite', 'You can’t invite the people on this list.');
    default:
      return generic;
  }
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
