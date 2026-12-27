'use client';

/**
 * The Inbox: one list of everything waiting for the signed-in person, whatever
 * part it came from (WHIT-1816; owner, 23 December 2026).
 *
 * It used to show one source at a time, under a second row of tabs, because no
 * merged list existed (#978). The server has decided how sources are ordered,
 * paged and isolated since (ADR 0016), so this page shows that one list and
 * knows a source only as a type to filter by.
 *
 * ONE ROW OF CONTROLS: To do, Mentions, Updates, Done, then To do's order (newest
 * or oldest first, the person's own: WHIT-2151) and the type filter. The
 * shell's one search field searches this list first; there is no second one here.
 * Mentions and Updates are the person's notices ({@see InboxNotices}); there is
 * no header bell. The tab and the type are in the address (`?tab=`, `?source=`),
 * so a link, a reload and the Back button keep them.
 */

import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { OrderMenu } from '@whity/ui/order-menu';
import { usePageSearch } from '@whity/ui/page-search';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { EasyAnswer } from '@/components/easy/easy-answer';
import { EasyOr } from '@/components/easy/easy-parts';
import { InboxList } from '@/components/inbox/inbox-list';
import { InboxNotices } from '@/components/inbox/inbox-notices';
import { TypeFilter } from '@/components/inbox/type-filter';
import { useInboxList, type InboxOrder } from '@/components/inbox/use-inbox-list';
import { useInboxSearch } from '@/components/inbox/use-inbox-search';
import { ReviewsHome } from '@/components/guided-review/reviews-list';
import { useReviewLists } from '@/lib/guided-reviews';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useFetch } from '@/hooks/useFetch';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';

const TABS = ['todo', 'mentions', 'updates', 'done'] as const;
type InboxTab = (typeof TABS)[number];

/** In easy mode, what waits comes as one question at a time (docs/design/53-easy-mode.md). */
export default function InboxPage() {
  return (
    <EasyOr easy={<EasyAnswer />}>
      <ReviewsOr />
    </EasyOr>
  );
}

/**
 * WHIT-2156: whoever has applications on the easy review pages starts with those.
 * Everything else that waits is one press further, at an address with a tab; so
 * is a link to a type of thing. For everybody else this is the Inbox.
 */
function ReviewsOr() {
  const params = useSearchParams();
  return params.has('tab') || params.has('source') ? <Inbox /> : <ReviewsFirst />;
}

function ReviewsFirst() {
  const { data, loading, refetchSilent } = useReviewLists();
  useEffect(() => {
    const again = () => void refetchSilent();
    window.addEventListener(WAITING_CHANGED_EVENT, again);
    return () => window.removeEventListener(WAITING_CHANGED_EVENT, again);
  }, [refetchSilent]);
  // Not the Inbox for a moment and then something else in its place.
  if (loading) return <InboxTitle />;
  if (data !== null && (data.waiting.length > 0 || data.all.applications.length > 0)) {
    return (
      <div data-easy-sizes="">
        <ReviewsHome lists={data} />
      </div>
    );
  }
  return <Inbox />;
}

function InboxTitle() {
  const t = useTranslation('documents');
  // Not the shared header: the first item matters more than the room around the name.
  return <h1 className="font-heading text-xl leading-7 font-semibold text-heading sm:mb-6 sm:text-3xl">{t('inbox.title', 'Inbox')}</h1>;
}

interface View {
  tab: InboxTab;
  source: string | null;
}

function viewOf(params: URLSearchParams): View {
  const tab = TABS.find((one) => one === params.get('tab')) ?? 'todo';
  return { tab, source: params.get('source') || null };
}

/** The view and the address, kept the same: a click writes the address, a link or Back sets the view. */
function useView(): [View, (next: View) => void] {
  const address = useSearchParams().toString();
  const [seen, setSeen] = useState(address);
  const [view, setView] = useState<View>(() => viewOf(new URLSearchParams(address)));
  if (seen !== address) {
    setSeen(address);
    setView(viewOf(new URLSearchParams(address)));
  }

  const show = useCallback((next: View) => {
    setView(next);
    const url = new URL(window.location.href);
    // To do too: without a tab, the applications of whoever has some come first.
    url.searchParams.set('tab', next.tab);
    if (next.source === null) url.searchParams.delete('source');
    else url.searchParams.set('source', next.source);
    window.history.replaceState(null, '', url);
  }, []);

  return [view, show];
}

function Inbox() {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const [{ tab, source }, show] = useView();
  const done = tab === 'done';
  const isList = tab === 'todo' || done;
  // Read on every tab: To do's number is this list's own.
  const list = useInboxList(done ? 'done' : 'open', isList ? source : null, t('inbox.error.list', 'Your inbox could not be loaded.'));

  // The shell's one field searches this list first; the words stay when the tab or the type changes.
  const [words, setWords] = useState('');
  const search = useInboxSearch(list, done, isList ? words : '');
  usePageSearch(
    isList
      ? { name: t('inbox.title', 'Inbox'), hint: t('inbox.search.hint', 'Title, person or company'), words, onWords: setWords, found: search.found }
      : null
  );

  const unread = useFetch<{ mentions: number; updates: number }>(async () => {
    const { data } = await api.GET('/api/v1/me/notifications', { params: { query: { per_page: 1 } } });
    const body = (data ?? null) as { unread?: { mentions?: number; updates?: number } } | null;
    return { mentions: body?.unread?.mentions ?? 0, updates: body?.unread?.updates ?? 0 };
  }, []);
  const { refetchSilent: refreshUnread } = unread;
  useEffect(() => {
    const again = () => void refreshUnread();
    window.addEventListener(WAITING_CHANGED_EVENT, again);
    return () => window.removeEventListener(WAITING_CHANGED_EVENT, again);
  }, [refreshUnread]);

  const names: Record<InboxTab, string> = {
    todo: t('inbox.tab.todo', 'To do'),
    mentions: t('inbox.tab.mentions', 'Mentions'),
    updates: t('inbox.tab.updates', 'Updates'),
    done: t('inbox.tab.done', 'Done'),
  };
  const counts: Partial<Record<InboxTab, number>> = {
    todo: list.waiting ?? 0,
    mentions: unread.data?.mentions ?? 0,
    updates: unread.data?.updates ?? 0,
  };

  const orders = [
    { value: 'newest', label: t('inbox.order.newest', 'Newest first') },
    { value: 'oldest', label: t('inbox.order.oldest', 'Oldest first') },
  ] as const;
  const reorder = async (order: InboxOrder) => {
    if (!(await list.reorder(order))) addToast(t('inbox.order.failed', 'The order could not be changed. Try again.'), 'error');
  };

  const listKey = `${tab}:${source ?? ''}`;

  return (
    <div>
      <InboxTitle />
      <Tabs
        value={tab}
        onValueChange={(next) => show({ tab: next as InboxTab, source: null })}
        className="gap-0 overflow-hidden rounded-card border border-border bg-card max-sm:-mx-4 max-sm:mt-2 max-sm:rounded-none max-sm:border-x-0"
      >
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 max-sm:grid-cols-[minmax(0,1fr)_auto_auto] border-b border-border px-4 pt-1 max-sm:gap-x-0 max-sm:ps-3 max-sm:pe-1 max-sm:pt-0">
          <TabsList variant="line" aria-label={t('inbox.tabs', 'Inbox')} className="border-b-0! max-sm:w-full max-sm:justify-between max-sm:gap-0">
            {TABS.map((one) => (
              <TabsTrigger key={one} value={one} className="max-sm:gap-1 max-sm:px-1" data-testid={`inbox-tab-${one}`}>
                {names[one]}
                {(counts[one] ?? 0) > 0 && <span className="text-xs text-muted-foreground tabular-nums">{counts[one]}</span>}
              </TabsTrigger>
            ))}
          </TabsList>
          {isList && (
            <div className="flex items-center max-sm:contents">
              {/* What is done is always newest first. */}
              {!done && (list.waiting ?? 0) > 1 && (
                <OrderMenu
                  compact
                  value={list.order}
                  options={orders}
                  label={t('inbox.order.label', 'Order: {name}', { name: list.order === 'oldest' ? orders[1].label : orders[0].label })}
                  onChange={(order) => void reorder(order)}
                />
              )}
              <TypeFilter
                types={list.types}
                value={list.source}
                onChange={(key) => show({ tab, source: key })}
              />
            </div>
          )}
        </div>
        <TabsContent value={tab} className="text-base">
          {isList ? (
            <InboxList key={listKey} list={list} done={done} search={search} onAllTypes={() => show({ tab, source: null })} />
          ) : (
            <InboxNotices key={tab} tab={tab} onChanged={() => window.dispatchEvent(new Event(WAITING_CHANGED_EVENT))} />
          )}
        </TabsContent>
      </Tabs>
    </div>
  );
}
