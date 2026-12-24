'use client';

/**
 * The one search field (WHIT-1813, docs/design/54-phone-search.md): on a page
 * with a list it searches that list first, and says so. On a computer it stands
 * in the top bar, on a phone at the bottom (PhoneSearch).
 *
 * The page hands its list over with `usePageSearch` (@whity/ui/page-search);
 * `SearchField` and `DataTable` do that by themselves.
 */

import { useEffect, useMemo, useRef, useState, useSyncExternalStore, type ReactNode, type RefObject } from 'react';
import { flushSync } from 'react-dom';
import { usePathname } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import {
  createPageSearchStore,
  PageSearchProvider,
  usePageSearchStore,
  usePageSearchView,
  useSearchPlace,
  type PageSearchView,
} from '@whity/ui/page-search';
import { SearchScope, type SearchScopeLabels } from '@whity/ui/search-scope';
import { cn } from '@whity/ui/utils';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import { useNavItemLabels } from '@/lib/nav-item-labels';
import { FOCUS_PAGE_SEARCH_EVENT, openSearch } from './open-search';

/** Keeps typed words and names in their own direction inside a sentence. */
const apart = (text: string) => `\u2068${text}\u2069`;

/** The page's name as the menu has it, or its own, or its heading. */
function useNameOf(): (view: PageSearchView) => string | null {
  const pathname = usePathname();
  const { items } = useNavigation();
  const labels = useNavItemLabels();
  return useMemo(() => {
    const item = items.find((entry) => entry.href === pathname);
    const menu = item ? (labels[item.id] ?? item.label) : null;
    return (view) => view.name ?? menu ?? view.heading;
  }, [items, labels, pathname]);
}

/** Around the app's field and its pages. `off` where the app has no search field (easy mode). */
export function PageSearchHost({ off = false, children }: { off?: boolean; children: ReactNode }) {
  const t = useTranslation('common');
  const { user } = useAuth();
  const nameOf = useNameOf();
  const owner = `${user?.id ?? ''}:${user?.tenant_id ?? ''}`;
  const [store] = useState(() => createPageSearchStore(owner));
  // Another workspace: nothing typed in the last one is kept.
  useEffect(() => store.belongTo(owner), [store, owner]);

  const value = useMemo(
    () => ({
      store,
      labels: {
        showing: (words: string) => t('search.showing', 'Showing results for “{words}”', { words: apart(words.trim()) }),
        nothing: (words: string, view: PageSearchView) => {
          const name = nameOf(view);
          return name === null
            ? t('search.nothing', 'Nothing here matches “{words}”', { words: apart(words.trim()) })
            : t('search.nothingIn', 'Nothing in {name} matches “{words}”', { name: apart(name), words: apart(words.trim()) });
        },
        clear: t('search.clear', 'Clear'),
        everywhere: t('search.searchEverywhere', 'Search everywhere'),
      },
      onEverywhere: (words: string) => openSearch({ words }),
    }),
    [store, t, nameOf],
  );
  return <PageSearchProvider value={off ? null : value}>{children}</PageSearchProvider>;
}

export function useSearchScopeLabels(): SearchScopeLabels {
  const t = useTranslation('common');
  return useMemo(
    () => ({
      label: t('search.in', 'Search in'),
      page: t('search.thisPage', 'This page'),
      everywhere: t('search.everywhere', 'Everywhere'),
    }),
    [t],
  );
}

/** What the field says at rest. */
export function useSearchName(): string {
  const t = useTranslation('common');
  const view = usePageSearchView();
  const place = useSearchPlace();
  const nameOf = useNameOf();
  if (view === null) return t('topBar.search', 'Search');
  if (place === 'everywhere') return t('search.searchEverywhere', 'Search everywhere');
  const name = nameOf(view);
  return name === null ? t('search.thisPageField', 'Search this page') : t('search.inPage', 'Search in {name}', { name });
}

/**
 * What a phone's field says at rest: its name, or a short word when the buttons
 * beside it leave no room for the name. A screen reader always gets the name.
 */
export function useRoomFor(box: RefObject<HTMLElement | null>, name: string, short: string): string {
  const [fits, setFits] = useState(true);
  useEffect(() => {
    const element = box.current;
    if (!element) return undefined;
    const measure = () => {
      const style = getComputedStyle(element);
      const room = element.clientWidth - parseFloat(style.paddingInlineStart) - parseFloat(style.paddingInlineEnd);
      const pen = room > 0 ? document.createElement('canvas').getContext('2d') : null;
      if (!pen) return;
      pen.font = style.font;
      setFits(pen.measureText(name).width <= room);
    };
    const observer = new ResizeObserver(measure);
    observer.observe(element);
    // The Arabic letters can come after the page.
    document.fonts?.ready.then(measure).catch(() => undefined);
    return () => observer.disconnect();
  }, [box, name]);
  return fits ? name : short;
}

const noSubscription = () => () => {};

/** ⌘ on Apple keyboards, Ctrl elsewhere; the server says Ctrl, so hydration agrees. */
export function useSearchShortcut(): string {
  return useSyncExternalStore(
    noSubscription,
    () => (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent) ? '⌘K' : 'Ctrl K'),
    () => 'Ctrl K',
  );
}

/** Reads what the search found to a screen reader, once the answer is in. */
function Found({ view }: { view: PageSearchView }) {
  const t = useTranslation('common');
  const nameOf = useNameOf();
  const words = view.words.trim();
  const name = nameOf(view);
  const text =
    words === '' || view.found === null
      ? ''
      : view.found === 0
      ? name === null
        ? t('search.nothing', 'Nothing here matches “{words}”', { words })
        : t('search.nothingIn', 'Nothing in {name} matches “{words}”', { name, words })
      : [t('search.showing', 'Showing results for “{words}”', { words }), view.found !== undefined && t('palette.count.results', '{count} results', { count: view.found })]
          .filter(Boolean)
          .join('. ');
  return (
    <span className="sr-only" role="status">
      {text}
    </span>
  );
}

/**
 * The field for the page's own list. Pressed, it shows where it searches: This
 * page, or Everywhere. "/" opens the commands, as it does everywhere.
 */
export function PageSearchField({
  view,
  phone = false,
  className,
  onOpenChange,
  actions,
}: {
  view: PageSearchView;
  phone?: boolean;
  className?: string;
  onOpenChange?: (open: boolean) => void;
  /** Beside the field at rest: a phone list's Filter and +. */
  actions?: ReactNode;
}) {
  const t = useTranslation('common');
  const store = usePageSearchStore();
  const name = useSearchName();
  const scopeLabels = useSearchScopeLabels();
  const shortcut = useSearchShortcut();
  const [open, setOpen] = useState(false);
  const root = useRef<HTMLDivElement>(null);
  const input = useRef<HTMLInputElement>(null);
  const atRest = useRoomFor(input, name, t('search.here', 'Search here'));

  const show = (next: boolean) => {
    if (next === open) return;
    setOpen(next);
    onOpenChange?.(next);
  };
  const latestShow = useRef(show);
  useEffect(() => {
    latestShow.current = show;
  });

  // Ctrl+K, the phone's Search button and "This page" in the open search come here.
  useEffect(() => {
    const onFocus = () => {
      // Both fields are on the page; only one is on the screen.
      if (phone !== (window.matchMedia?.('(max-width: 639.98px)').matches ?? false)) return;
      // Drawn within the tap, or an iPhone would not open its keyboard for the field.
      flushSync(() => latestShow.current(true));
      input.current?.focus({ preventScroll: true });
      input.current?.select();
    };
    window.addEventListener(FOCUS_PAGE_SEARCH_EVENT, onFocus);
    return () => window.removeEventListener(FOCUS_PAGE_SEARCH_EVENT, onFocus);
  }, [phone]);

  // Over a keyboard little of the page is left: it goes to the results, past the page's heading.
  const searching = phone && open && view.words.trim() !== '';
  useEffect(() => {
    if (searching) document.querySelector('main [data-slot=page-search-note]')?.scrollIntoView?.({ block: 'start' });
  }, [searching]);

  const commands = (words = '/') => openSearch({ words, fromPage: true });
  const everywhere = () => {
    store?.setPlace('everywhere');
    openSearch({ words: view.words });
  };
  const toResults = () => {
    const first = document.querySelector<HTMLElement>(
      'main [data-page-search-results] :is(a[href], button:not([disabled]), input:not([disabled]), [tabindex="0"])',
    );
    first?.focus();
    return first !== null;
  };

  const scope = <SearchScope value="page" labels={scopeLabels} onValueChange={everywhere} />;

  return (
    <div
      ref={root}
      data-page-search-field=""
      data-search-anchor=""
      onFocus={() => show(true)}
      onBlur={(event) => {
        if (!root.current?.contains(event.relatedTarget)) show(false);
      }}
      className={cn('relative min-w-0', className)}
    >
      {phone && open && <div className="pb-1.5">{scope}</div>}
      <div className="flex items-center gap-2">
        <div className="relative flex min-w-0 flex-1 items-center">
          <Icon name="search" size={phone ? 20 : 16} className="pointer-events-none absolute start-3 text-muted-foreground" />
          <input
            ref={input}
            type="search"
            value={view.words}
            aria-label={name}
            aria-keyshortcuts={phone ? undefined : 'Control+K Meta+K'}
            placeholder={open ? (view.hint ?? name) : phone ? atRest : name}
            autoComplete="off"
            enterKeyHint="search"
            data-testid="page-search"
            onChange={(event) => {
              const words = event.target.value;
              // A slash is never something the list is searched for.
              if (words.startsWith('/')) commands(words);
              else view.onWords(words);
            }}
            onKeyDown={(event) => {
              if (event.nativeEvent.isComposing) return;
              if (event.key === 'Escape') {
                event.preventDefault();
                if (view.words !== '') view.onWords('', true);
                else event.currentTarget.blur();
              } else if (event.key === 'ArrowDown') {
                if (toResults()) event.preventDefault();
              } else if (event.key === 'Enter') {
                if (view.onSearch) view.onSearch(view.words);
                else if (!phone) toResults();
                if (phone) event.currentTarget.blur();
              } else if (event.code === 'Slash' && event.key !== '/' && view.words === '' && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) {
                // The slash key types "ظ" on the Arabic layout.
                event.preventDefault();
                commands();
              }
            }}
            className={cn(
              'h-11 w-full min-w-0 text-ellipsis rounded-control border border-input bg-background text-foreground outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30 [&::-webkit-search-cancel-button]:hidden',
              phone ? cn('ps-10 text-base', open ? 'pe-22' : view.words === '' ? 'pe-3' : 'pe-11') : 'ps-9 pe-10 text-sm md:h-10 md:pe-36',
            )}
          />
          <span className="absolute end-0 flex items-center">
            {view.words !== '' && (
              <button
                type="button"
                aria-label={t('search.clear', 'Clear')}
                title={t('search.clear', 'Clear')}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => view.onWords('', true)}
                className="grid size-11 place-items-center rounded-control text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring md:size-9"
              >
                <Icon name="close" size={phone ? 20 : 16} />
              </button>
            )}
            {phone && open && (
              <button
                type="button"
                aria-label={t('palette.mode.commands', 'Commands')}
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => commands()}
                data-testid="page-search-slash"
                className="grid size-11 place-items-center rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring"
              >
                <kbd className="grid size-7 place-items-center rounded-md border border-input bg-muted font-mono text-base text-foreground">/</kbd>
              </button>
            )}
            {!phone && (
              <span aria-hidden className="pointer-events-none me-2.5 hidden items-center gap-1 text-xs text-muted-foreground md:flex">
                <kbd className="rounded border border-border px-1 font-mono" dir="ltr">
                  {shortcut}
                </kbd>
                {open && scopeLabels.everywhere}
              </span>
            )}
          </span>
        </div>
        {!open && actions}
      </div>
      {!phone && open && (
        <div
          onMouseDown={(event) => event.preventDefault()}
          className="absolute inset-x-0 top-full z-40 mt-1.5 rounded-xl border border-border bg-popover p-2 text-popover-foreground shadow-float"
        >
          {scope}
          <p className="px-1 pt-2 text-[0.8125rem] text-muted-foreground">{t('search.slash', 'Type / for commands')}</p>
        </div>
      )}
      <Found view={view} />
    </div>
  );
}
