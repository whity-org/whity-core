'use client';

/** The rows of private chats, the same for both sides. */

import type { ReactNode } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { useTranslation } from '@whity/features/i18n';
import { useListTime } from '@/components/chat/customer-chat';
import { cn } from '@/lib/utils';
import type { PrivateRow, PrivateStaff } from './private-chat-api';
import { PrivateAvatar } from './private-thread';
import { useRowTitle, useUsualLine } from './words';

const ROW =
  'grid w-full grid-cols-[2.5rem_minmax(0,1fr)_auto] items-center gap-3 border-s-[3px] border-transparent px-3.5 py-2.5 text-start hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring';

export function PrivateChatRow({ row, active, tagged, onOpen }: { row: PrivateRow; active: boolean; /** To staff: marked, so it never looks like a team chat. */ tagged: boolean; onOpen: () => void }) {
  const t = useTranslation('chat');
  const title = useRowTitle()(row);
  const when = useListTime()(row.last_message_at);
  const line =
    row.type === 'group'
      ? row.why_not === 'ended'
        ? t('private.row.ended', 'Ended')
        : row.why_not === 'managers_only'
          ? t('private.row.announcements', 'Announcements')
          : row.why_not === 'paused'
            ? t('private.row.paused', 'Writing is paused')
            : t('private.row.group', 'Group')
      : row.why_not === 'closed'
        ? t('private.row.closed', 'Closed')
        : row.why_not === 'ended'
          ? t('private.row.ended', 'Ended')
          : t('private.row.direct', 'Only you two');
  return (
    <button type="button" onClick={onOpen} aria-current={active ? 'true' : undefined} data-testid="private-chat-row" className={cn(ROW, active && 'border-primary bg-primary-tint hover:bg-primary-tint')}>
      <PrivateAvatar row={row} title={title} size={40} />
      <span className="min-w-0">
        <span className="flex min-w-0 items-center gap-1.5 max-sm:text-lg">
          <bdi className={cn('truncate', row.unread > 0 ? 'font-semibold' : 'font-medium')}>{title}</bdi>
          {tagged && (
            <Badge variant="warning" className="shrink-0">
              {t('private.tag', 'Private')}
            </Badge>
          )}
        </span>
        <span className="block truncate text-sm text-muted-foreground">{line}</span>
      </span>
      <span className="grid justify-items-end gap-1 self-start pt-0.5">
        {when && <span className={cn('text-xs', row.unread > 0 ? 'font-medium text-primary' : 'text-muted-foreground')}>{when}</span>}
        {row.unread > 0 && (
          <span className="grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1.5 text-xs text-primary-foreground" aria-label={t('list.unread', '{count} unread', { count: String(row.unread) })}>
            {row.unread}
          </span>
        )}
      </span>
    </button>
  );
}

/** A member of staff they can write to, and what that person says about answering. */
export function StaffRow({ staff, busy, onOpen }: { staff: PrivateStaff; busy: boolean; onOpen: () => void }) {
  const t = useTranslation('chat');
  const usual = useUsualLine()(staff);
  const line = staff.takes_messages ? staff.note || usual : staff.note;
  return (
    <button type="button" disabled={!staff.takes_messages || busy} onClick={onOpen} data-testid="private-staff-row" className={cn(ROW, 'disabled:cursor-default disabled:hover:bg-transparent')}>
      <Avatar name={staff.name} personId={staff.profile_id} size={40} />
      <span className="col-span-2 min-w-0">
        <span className="block truncate font-medium max-sm:text-lg"><bdi>{staff.name}</bdi></span>
        {!staff.takes_messages && <span className="block text-sm text-muted-foreground">{t('private.staff.off', 'Doesn’t take private messages now')}</span>}
        {line && (
          <span dir="auto" className="line-clamp-2 text-start text-sm text-muted-foreground">
            {line}
          </span>
        )}
      </span>
    </button>
  );
}

export function ListHeading({ children, action }: { children: ReactNode; action?: ReactNode }) {
  return (
    <div className="flex min-h-10 items-center justify-between gap-2 px-4 pt-3 pb-1">
      <h2 className="text-sm font-medium text-muted-foreground">{children}</h2>
      {action}
    </div>
  );
}
