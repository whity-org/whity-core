'use client';

/**
 * Search on a phone (WHIT-1813, docs/design/54-phone-search.md): a slim field
 * directly above the tab bar, where the thumb is. It slides away while the page
 * is scrolled down and comes back on the way up and at the end of the page.
 *
 * Where it stands, the room the page leaves for it, and the pages where it is a
 * button in the tab bar instead are CSS: "Search on a phone" in globals.css.
 * On a page with a list it is the field for that list, with the list's Filter
 * and + beside it (page-search.tsx).
 */

import { usePathname } from 'next/navigation';
import { useEffect, useRef, useState } from 'react';
import { Icon } from '@whity/ui/icon';
import { cn } from '@whity/ui/utils';
import { useFreeScreen } from '@whity/ui/command-palette';
import { usePageSearchStore, usePageSearchView, useSearchPlace } from '@whity/ui/page-search';
import { useTranslation } from '@whity/features/i18n';
import { openSearch } from './open-search';
import { PageSearchField, useRoomFor, useSearchName } from './page-search';

/** How far a finger moves before it counts as reading on, or as coming back. */
const AWAY_AFTER = 24;
const BACK_AFTER = 12;
/** Twice the field's room: hiding it any nearer to the end would move the page. */
const NEAR_END = 112;

export function PhoneSearch() {
  const name = useSearchName();
  const page = usePageSearchView();
  const place = useSearchPlace();
  const store = usePageSearchStore();
  const [open, setOpen] = useState(false);
  const searching = open && page !== null && place === 'page';
  const free = useFreeScreen(searching);
  const pathname = usePathname();
  const t = useTranslation('common');
  const words = useRef<HTMLSpanElement>(null);
  const text = useRoomFor(words, name, place === 'everywhere' ? t('search.everywhere', 'Everywhere') : t('search.here', 'Search here'));
  const field = useRef<HTMLDivElement>(null);
  // The page it slid away on: another page starts with the field in its place.
  const [awayOn, setAwayOn] = useState<string | null>(null);
  const away = awayOn !== null && awayOn === pathname;

  useEffect(() => {
    const main = field.current?.parentElement?.querySelector<HTMLElement>(':scope > main');
    if (!main) return;
    // Where the finger last turned round.
    let turn = main.scrollTop;
    let last = turn;
    const onScroll = () => {
      const top = Math.max(0, main.scrollTop);
      const left = main.scrollHeight - main.clientHeight - top;
      if ((top > last) !== (last > turn)) turn = last;
      last = top;
      // The page moves to the results while somebody types; that isn't reading on.
      if (field.current?.dataset.phoneSearch === 'open') {
        turn = top;
        return;
      }
      if (top < 8 || left <= 1 || turn - top > BACK_AFTER) setAwayOn(null);
      else if (top - turn > AWAY_AFTER && left > NEAR_END) setAwayOn(pathname);
    };
    main.addEventListener('scroll', onScroll, { passive: true });
    return () => main.removeEventListener('scroll', onScroll);
  }, [pathname]);

  // An iPhone lays its keyboard over the page: the field rides on it, and the page keeps room for both.
  const under = free ? Math.max(0, window.innerHeight - free.top - free.height) : 0;
  useEffect(() => {
    const shell = field.current?.parentElement;
    shell?.style.setProperty('--phone-keyboard', `${under}px`);
    return () => {
      shell?.style.removeProperty('--phone-keyboard');
    };
  }, [under]);

  const actions = <div ref={store?.setSlot} className="contents" />;

  return (
    <div
      ref={field}
      data-shell-chrome=""
      data-phone-search={searching ? 'open' : away ? 'away' : 'here'}
      // Reached by keyboard or a screen reader, it is on the screen.
      onFocus={() => setAwayOn(null)}
      className={cn(
        'fixed inset-x-0 z-30 border-t border-border bg-card px-4 py-1.5 ps-[max(1rem,env(safe-area-inset-left))] pe-[max(1rem,env(safe-area-inset-right))] transition-transform duration-[var(--dur-base)] sm:hidden',
        away && !searching && 'translate-y-full',
      )}
    >
      {page !== null && place === 'page' ? (
        <PageSearchField view={page} phone onOpenChange={setOpen} actions={actions} />
      ) : (
      <div className="flex items-center gap-2">
      <button
        type="button"
        onClick={() => openSearch()}
        data-testid="phone-search"
        aria-label={name}
        className="flex h-11 min-w-0 flex-1 items-center gap-2 rounded-control border border-input bg-background px-3 text-base text-muted-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
      >
        <Icon name="search" size={20} />
        <span ref={words} className="min-w-0 flex-1 truncate text-start">
          {text}
        </span>
      </button>
      {page !== null && actions}
      </div>
      )}
    </div>
  );
}
