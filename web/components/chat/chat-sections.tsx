'use client';

/**
 * The chat list's sections (design section 47 §5, WHIT-1496): Starred,
 * Channels, Direct messages, Customers, Agents and bots. Each folds, and each
 * person puts them in their own order; the moves are in a menu, so they work
 * from the keyboard and on a phone alike.
 */

import type { ReactNode } from 'react';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { CHAT_SECTIONS, type ChatInboxItem, type ChatSection, type ChatSections } from '@/lib/chat-wire';

export function isAgentChat(i: ChatInboxItem): boolean {
  return i.kind === 'team' && i.type === 'direct' && i.with?.type === 'agent';
}

export function sectionOf(i: ChatInboxItem): ChatSection {
  if (i.pinned) return 'starred';
  if (i.kind === 'customer') return 'customers';
  if (i.type === 'channel') return 'channels';
  return isAgentChat(i) ? 'agents' : 'direct';
}

/** The order with one section moved past its neighbour on screen; hidden sections keep their places. */
export function moveSection(order: ChatSection[], shown: ChatSection[], section: ChatSection, by: -1 | 1): ChatSection[] {
  const neighbour = shown[shown.indexOf(section) + by];
  if (neighbour === undefined) return order;
  const rest = order.filter((s) => s !== section);
  rest.splice(rest.indexOf(neighbour) + (by === 1 ? 1 : 0), 0, section);
  return rest;
}

export function ChatSectionList({
  items,
  selected,
  sections,
  onSections,
  onBrowse,
  row,
}: {
  items: ChatInboxItem[];
  selected: number | null;
  sections: ChatSections;
  onSections: (next: ChatSections) => void;
  /** Opens the channel browser, from the end of Channels. */
  onBrowse: () => void;
  row: (item: ChatInboxItem) => ReactNode;
}) {
  const t = useTranslation('chat');
  const titles: Record<ChatSection, string> = {
    starred: t('section.starred', 'Starred'),
    channels: t('section.channels', 'Channels'),
    direct: t('section.direct', 'Direct messages'),
    customers: t('section.customers', 'Customers'),
    agents: t('section.agents', 'Agents and bots'),
  };
  // The server sends every section; one it doesn't know yet goes last.
  const order = [...sections.order, ...CHAT_SECTIONS.filter((s) => !sections.order.includes(s))];
  const shown = order.filter((s) => s === 'channels' || items.some((i) => sectionOf(i) === s));

  return shown.map((section, at) => {
    const own = items.filter((i) => sectionOf(i) === section);
    const folded = sections.folded.includes(section);
    // A folded section keeps the chat you are in.
    const rows = folded ? own.filter((i) => i.id === selected) : own;
    const unread = own.reduce((n, i) => n + (i.muted ? 0 : i.unread), 0);
    const move = (by: -1 | 1) => onSections({ ...sections, order: moveSection(order, shown, section, by) });
    return (
      <section key={section}>
        <div className="flex items-center gap-1 ps-2 pe-3 pt-2">
          <h2 className="min-w-0 flex-1">
            <button
              type="button"
              aria-expanded={!folded}
              onClick={() => onSections({ ...sections, folded: folded ? sections.folded.filter((s) => s !== section) : [...sections.folded, section] })}
              className="flex h-8 w-full items-center gap-1.5 rounded-control px-1.5 text-sm font-medium text-muted-foreground hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring max-sm:h-12 max-sm:text-base"
            >
              <Icon name={folded ? 'chevron-right' : 'chevron-down'} size={16} />
              <span className="truncate">{titles[section]}</span>
              {folded && unread > 0 && (
                <span
                  className="ms-auto grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1.5 text-xs text-primary-foreground"
                  aria-label={t('list.unread', '{count} unread', { count: String(unread) })}
                >
                  {unread}
                </span>
              )}
            </button>
          </h2>
          {shown.length > 1 && (
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button type="button" variant="ghost" size="icon-sm" className="max-sm:size-12" aria-label={t('section.move', 'Move {name}', { name: titles[section] })}>
                  <Icon name="more" size={16} />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end">
                <DropdownMenuItem disabled={at === 0} onSelect={() => move(-1)}>
                  <Icon name="arrow-up" size={16} />
                  {t('section.up', 'Move up')}
                </DropdownMenuItem>
                <DropdownMenuItem disabled={at === shown.length - 1} onSelect={() => move(1)}>
                  <Icon name="arrow-down" size={16} />
                  {t('section.down', 'Move down')}
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          )}
        </div>
        {rows.length > 0 && (
          <ul>
            {rows.map((i) => (
              <li key={i.id}>{row(i)}</li>
            ))}
          </ul>
        )}
        {section === 'channels' && !folded && (
          <Button type="button" variant="ghost" size="sm" icon="search" className="mx-3 my-1 text-muted-foreground max-sm:h-12" onClick={onBrowse}>
            {t('channels.browse', 'All channels')}
          </Button>
        )}
      </section>
    );
  });
}
