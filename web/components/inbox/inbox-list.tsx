'use client';

/**
 * Everything waiting for the person, or everything they dealt with, as one list
 * (WHIT-1816). A row says what to do, who it is from and when, and has one
 * action; the whole row opens it. An agent's Ordinary proposal is decided right
 * on the row, with what it acts on in view. Up and Down move between rows,
 * Enter opens one.
 */

import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { RowChanges } from '@/components/agents/decide-in-row';
import { useDecideProposal } from '@/components/agents/use-decide-proposal';
import { useWhen } from '@/lib/use-when';
import { cn } from '@/lib/utils';
import { useRowWords, type InboxRow, type RowWords } from './inbox-kinds';
import { QuietLine } from './quiet-line';
import type { useInboxList } from './use-inbox-list';

/** A search reads the rest of the list, up to this many rows. */
const SEARCH_MOST = 1000;

/** Letters only, without case or marks, so "احمد" finds "أحمد". */
function plain(text: string): string {
  return text.normalize('NFKD').replace(/\p{M}/gu, '').toLocaleLowerCase();
}

export function InboxList({ list, done, query, onAllTypes }: { list: ReturnType<typeof useInboxList>; done: boolean; query: string; onAllTypes: () => void }) {
  const t = useTranslation('documents');
  const rowWords = useRowWords();
  const [busy, setBusy] = useState<string | null>(null);
  const box = useRef<HTMLDivElement>(null);
  const { rows, hasMore, loadingMore, moreFailed, loadMore } = list;
  const decide = useDecideProposal(() => undefined);

  const { types } = list;
  const written = useMemo(
    () =>
      rows.map((row) => {
        const words = rowWords(row, done);
        // A plugin's kind goes by the name it registered, which comes with the types.
        return { row, words: words.from !== '' ? words : { ...words, from: types.find((type) => type.key === row.source)?.label ?? '' } };
      }),
    [rows, rowWords, done, types]
  );
  const wanted = plain(query.trim());
  const shown = wanted === '' ? written : written.filter(({ words }) => plain([words.title, words.state, words.detail, words.from].join(' ')).includes(wanted));

  const searching = wanted !== '' && hasMore && !moreFailed && rows.length < SEARCH_MOST;
  useEffect(() => {
    if (searching && !loadingMore) void loadMore();
  }, [searching, loadingMore, loadMore]);

  // A decided row goes away; the keyboard stays in the list, on the one after it.
  const focusNext = useRef<string | null>(null);
  useEffect(() => {
    if (focusNext.current === null || busy !== null) return;
    const lost = document.activeElement === null || document.activeElement === document.body;
    const link = box.current?.querySelector<HTMLElement>(`[data-row="${CSS.escape(focusNext.current)}"] a[data-row-link]`);
    if (lost) (link ?? box.current)?.focus();
    if (lost) focusNext.current = null;
  }, [rows, busy]);

  const answer = async (index: number, verdict: 'approve' | 'decline') => {
    const { row, words } = shown[index];
    if (words.decides === null) return;
    setBusy(row.key);
    if (await decide(words.decides, verdict)) focusNext.current = (shown[index + 1] ?? shown[index - 1])?.row.key ?? '';
    setBusy(null);
  };

  const move = (event: KeyboardEvent) => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    const links = Array.from(box.current?.querySelectorAll<HTMLElement>('a[data-row-link]') ?? []);
    const at = links.findIndex((link) => link.closest('li')?.contains(document.activeElement));
    const to =
      event.key === 'ArrowDown' ? at + 1 : event.key === 'ArrowUp' ? at - 1 : event.key === 'Home' ? 0 : event.key === 'End' ? links.length - 1 : -1;
    if (to < 0 || to >= links.length) return;
    event.preventDefault();
    links[to].focus();
  };

  if (list.error !== null) {
    return <AreaError message={list.error} retryLabel={t('inbox.tryAgain', 'Try again')} onRetry={() => void list.refetch()} />;
  }
  if (list.loading) {
    return <LoadingRows label={t('inbox.notices.loading', 'Loading')} headers={[t('inbox.notices.what', 'What'), t('inbox.notices.when', 'When')]} rows={6} />;
  }
  if (rows.length === 0) {
    // Nothing read is not nothing waiting.
    if (list.incomplete) {
      return <AreaError message={t('inbox.error.list', 'Your inbox could not be loaded.')} retryLabel={t('inbox.tryAgain', 'Try again')} onRetry={() => void list.refetch()} />;
    }
    if (list.source !== null) {
      return (
        <QuietLine
          action={
            <Button variant="outline" onClick={onAllTypes}>
              {t('inbox.types.clear', 'Show all types')}
            </Button>
          }
        >
          {done ? t('inbox.empty.typeDone', 'Nothing of this type is done yet.') : t('inbox.empty.type', 'Nothing of this type is waiting for you.')}
        </QuietLine>
      );
    }
    return <QuietLine>{done ? t('inbox.empty.done', 'What you finish will be listed here.') : t('inbox.empty.open', 'You’re all caught up. Nothing is waiting for you.')}</QuietLine>;
  }

  return (
    <div ref={box} tabIndex={-1} onKeyDown={move} data-page-search-results="" className="outline-none">
      <p role="status" className="sr-only">
        {wanted === '' || searching ? '' : t('inbox.search.found', 'Found: {count}', { count: shown.length })}
      </p>

      {shown.length > 0 && (
        <ul className="divide-y divide-border" aria-label={t('inbox.table.label', 'Inbox items')}>
          {shown.map(({ row, words }, index) => (
            <Row key={row.key} row={row} words={words} busy={busy === row.key} locked={busy !== null} onAnswer={(verdict) => void answer(index, verdict)} />
          ))}
        </ul>
      )}
      {shown.length === 0 && !searching && <p className="px-4 py-6 text-base text-foreground">{t('inbox.search.nothing', 'Nothing here matches “{query}”.', { query: query.trim() })}</p>}

      {searching ? (
        <p className="px-4 py-3 text-sm text-muted-foreground">{t('inbox.search.more', 'Looking through the rest of the list…')}</p>
      ) : (
        hasMore && (
          <div className="border-t border-border p-3">
            <Button variant="outline" className="max-sm:h-11 max-sm:w-full" loading={loadingMore} onClick={() => void loadMore()}>
              {t('inbox.showMore', 'Show more')}
            </Button>
          </div>
        )
      )}
      {moreFailed && <p className="px-4 pb-3 text-sm text-error-text">{t('inbox.more.failed', 'The rest could not be loaded. Try again.')}</p>}
      {list.cutShort && <p className="border-t border-border px-4 py-3 text-sm text-muted-foreground">{t('inbox.cutShort', 'The oldest items are not listed here.')}</p>}
      {list.incomplete && (
        <p className="flex flex-wrap items-center gap-3 border-t border-border px-4 py-2 text-sm text-muted-foreground">
          {t('inbox.incomplete', 'Some items could not be loaded, so this list is not complete.')}
          <Button variant="ghost" size="sm" onClick={() => void list.refetch()}>
            {t('inbox.tryAgain', 'Try again')}
          </Button>
        </p>
      )}
    </div>
  );
}

function Row({ row, words, busy, locked, onAnswer }: { row: InboxRow; words: RowWords; busy: boolean; locked: boolean; onAnswer: (verdict: 'approve' | 'decline') => void }) {
  const t = useTranslation('documents');
  const tc = useTranslation('common');
  const dates = useDateDisplay();
  const when = useWhen()(row.at);

  return (
    <li className="group/row relative flex items-start gap-3 px-4 py-3 hover:bg-muted/50" data-row={row.key} data-testid={`inbox-row-${row.key}`}>
      <span
        aria-hidden="true"
        className={cn(
          'grid size-9 shrink-0 place-items-center rounded-card',
          words.agent ? 'bg-primary-tint text-primary-tint-foreground' : 'text-muted-foreground',
          words.agent && words.action !== null && 'border border-dashed border-input'
        )}
      >
        <Icon name={words.icon} size={20} />
      </span>
      <div className="flex min-w-0 flex-1 flex-col gap-x-4 gap-y-1 sm:flex-row sm:items-center">
        <div className="min-w-0 flex-1">
          <Link
            href={words.href}
            data-row-link
            // The link covers the row, so all of it opens the item.
            className="font-medium text-foreground outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
          >
            <bdi>{words.title}</bdi>
            {/* Said on every screen: a phone shows only an arrow. */}
            {words.action !== null && words.decides === null && <span className="sr-only">. {words.action}</span>}
          </Link>
          {(words.urgent || words.state !== null || words.detail) && (
            <p className="line-clamp-2 text-sm text-muted-foreground">
              {words.urgent && (
                <Badge variant="destructive" className="me-2 align-middle">
                  {t('inbox.urgent', 'Urgent')}
                </Badge>
              )}
              {words.state !== null && <span className={cn(words.action !== null && 'text-foreground')}>{words.state}</span>}
              {/* Each part apart, so the dots between them stay in order in Arabic too. */}
              {(words.detail ?? '').split(' · ').filter(Boolean).map((part, index) => (
                <span key={index}>
                  {(index > 0 || words.state !== null) && ' · '}
                  <bdi>{part}</bdi>
                </span>
              ))}
            </p>
          )}
          <RowChanges changes={words.changes} />
        </div>
        <p className="shrink-0 text-sm text-muted-foreground sm:w-40" title={dates.dateTime(row.at) ?? undefined}>
          <bdi>{words.from}</bdi>
          {when !== null && (
            <>
              <span className="sm:hidden"> · </span>
              <span className="sm:block">{when}</span>
            </>
          )}
        </p>
        {words.action !== null && (
          <div className={cn('flex gap-2 sm:w-48 sm:justify-end', words.decides === null ? 'max-sm:hidden' : 'max-sm:mt-1')}>
            {words.decides !== null ? (
              // Above the row's own link.
              <div className="relative flex gap-2 max-sm:w-full">
                <Button variant="ghost" className="max-sm:h-11 max-sm:flex-1" disabled={locked} onClick={() => onAnswer('decline')} aria-label={t('inbox.declineNamed', 'Decline: {title}', { title: words.title })}>
                  {tc('dashboard.waiting.decline', 'Decline')}
                </Button>
                <Button variant="outline" className="max-sm:h-11 max-sm:flex-1" disabled={locked} loading={busy} onClick={() => onAnswer('approve')} aria-label={t('inbox.approveNamed', 'Approve: {title}', { title: words.title })}>
                  {tc('dashboard.waiting.approve', 'Approve')}
                </Button>
              </div>
            ) : (
              // A word, not a button: the row is the button. Only Approve and Decline are ones of their own.
              <span aria-hidden="true" className="inline-flex h-10 items-center gap-1 text-sm font-medium text-primary group-hover/row:underline">
                {words.action}
                <Icon name="chevron-right" size={16} />
              </span>
            )}
          </div>
        )}
      </div>
      {words.decides === null && <Icon name="chevron-right" size={16} className="mt-2.5 text-muted-foreground sm:hidden" />}
    </li>
  );
}
