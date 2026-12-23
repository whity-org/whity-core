'use client';

/**
 * Search on a phone (WHIT-1813, docs/design/54-phone-search.md): a slim field
 * directly above the tab bar, where the thumb is. It slides away while the page
 * is scrolled down and comes back on the way up and at the end of the page.
 *
 * Where it stands, the room the page leaves for it, and the pages where it is a
 * button in the tab bar instead are CSS: "Search on a phone" in globals.css.
 */

import { usePathname } from 'next/navigation';
import { useEffect, useRef, useState } from 'react';
import { Icon } from '@whity/ui/icon';
import { cn } from '@whity/ui/utils';
import { useTranslation } from '@whity/features/i18n';
import { openSearch } from './open-search';

/** How far a finger moves before it counts as reading on, or as coming back. */
const AWAY_AFTER = 24;
const BACK_AFTER = 12;
/** Twice the field's room: hiding it any nearer to the end would move the page. */
const NEAR_END = 112;

export function PhoneSearch() {
  const t = useTranslation('common');
  const pathname = usePathname();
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
      if (top < 8 || left <= 1 || turn - top > BACK_AFTER) setAwayOn(null);
      else if (top - turn > AWAY_AFTER && left > NEAR_END) setAwayOn(pathname);
    };
    main.addEventListener('scroll', onScroll, { passive: true });
    return () => main.removeEventListener('scroll', onScroll);
  }, [pathname]);

  return (
    <div
      ref={field}
      data-shell-chrome=""
      data-phone-search={away ? 'away' : 'here'}
      // Reached by keyboard or a screen reader, it is on the screen.
      onFocus={() => setAwayOn(null)}
      className={cn(
        'fixed inset-x-0 z-30 border-t border-border bg-card px-4 py-1.5 ps-[max(1rem,env(safe-area-inset-left))] pe-[max(1rem,env(safe-area-inset-right))] transition-transform duration-[var(--dur-base)] sm:hidden',
        away && 'translate-y-full',
      )}
    >
      <button
        type="button"
        onClick={() => openSearch()}
        data-testid="phone-search"
        className="flex h-11 w-full items-center gap-2 rounded-control border border-input bg-background px-3 text-base text-muted-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
      >
        <Icon name="search" size={20} />
        <span className="min-w-0 flex-1 truncate text-start">{t('topBar.search', 'Search')}</span>
      </button>
    </div>
  );
}
