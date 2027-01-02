'use client';

/**
 * Everything waiting for the person, or everything they dealt with, as one list
 * (WHIT-1816). A row says what to do, who it is from and when, and has one
 * action; the whole row opens it. An agent's Ordinary proposal is decided right
 * on the row, with what it acts on in view. Up and Down move between rows,
 * Enter opens one.
 */

import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { PageSearchNote } from '@whity/ui/page-search';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { RowChanges } from '@/components/agents/decide-in-row';
import { PreviewFailedLine, TryPreviewAgain } from '@/components/agents/preview-failed';
import { SubjectParts } from '@/components/agents/proposal-subject';
import { useDecideProposal } from '@/components/agents/use-decide-proposal';
import { useTakeBack } from '@/components/documents/route-where';
import { useWhen } from '@/lib/use-when';
import { cn } from '@/lib/utils';
import type { InboxRow, RowWords } from './inbox-kinds';
import { QuietLine } from './quiet-line';
import type { InboxOrder, useInboxList } from './use-inbox-list';
import type { InboxSearch } from './use-inbox-search';

/** `beside`: the question open next to the list, which then has less room, so its rows are the phone's. */
export function InboxList({ list, search, done, onAllTypes, beside = null }: { list: ReturnType<typeof useInboxList>; search: InboxSearch; done: boolean; onAllTypes: () => void; beside?: number | null }) {
  const t = useTranslation('documents');
  const [busy, setBusy] = useState<string | null>(null);
  const box = useRef<HTMLDivElement>(null);
  const { rows, hasMore, loadingMore, moreFailed, loadMore } = list;
  const { shown, searching } = search;
  const decide = useDecideProposal(() => undefined);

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
    const proposal = words.decides ?? (verdict === 'decline' ? words.unshown : null);
    if (proposal === null) return;
    setBusy(row.key);
    if (await decide(proposal, verdict)) focusNext.current = (shown[index + 1] ?? shown[index - 1])?.row.key ?? '';
    setBusy(null);
  };

  const takeBack = useTakeBack();
  const bringBack = async (row: InboxRow, routeId: number) => {
    setBusy(row.key);
    await takeBack(routeId);
    // Also when it was refused: somebody has worked on it, and the row says who has it.
    await list.refetch();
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
  const common = { narrow: beside !== null, source: list.source, order: list.order, locked: busy !== null, onShown: () => void list.refetch() };
  // Theirs, but somebody else's turn: after what is to do, and in no number (WHIT-2355).
  const withReviewers = !done && search.others.length > 0 && (
    <section data-testid="inbox-with-reviewers" className="border-t border-border">
      <h2 className="bg-muted/50 px-4 py-2 text-sm font-semibold">
        {t('withReviewer.group', 'With a reviewer')} <span className="font-normal text-muted-foreground tabular-nums">{search.others.length}</span>
      </h2>
      <ul className="divide-y divide-border border-t border-border" aria-label={t('withReviewer.group', 'With a reviewer')}>
        {search.others.map(({ row, words }) => (
          <Row key={row.key} {...common} open={false} row={row} words={words} busy={false} onAnswer={() => undefined} onTakeBack={() => undefined} />
        ))}
      </ul>
    </section>
  );
  if (rows.length === 0 && list.others.length > 0 && !list.incomplete) {
    return (
      <div ref={box} tabIndex={-1} onKeyDown={move} data-page-search-results="" className="outline-none">
        <PageSearchNote className="border-b border-border px-4 py-1" />
        <p className="px-4 py-4 text-muted-foreground">{t('withReviewer.nothing', 'Nothing is waiting for you. What is with a reviewer comes back here once they answer, or when they are late.')}</p>
        {withReviewers}
      </div>
    );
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
    <>
      {/* Says what the list is searched for, above it, so nobody thinks an item is gone. */}
      <PageSearchNote className="border-b border-border px-4 py-1" />
      <div ref={box} tabIndex={-1} onKeyDown={move} data-page-search-results="" className="outline-none">
        {shown.length > 0 && (
          <ul className="divide-y divide-border" aria-label={t('inbox.table.label', 'Inbox items')}>
            {shown.map(({ row, words }, index) => (
              <Row key={row.key} {...common} open={beside !== null && row.question?.id === beside} row={row} words={words} busy={busy === row.key} onAnswer={(verdict) => void answer(index, verdict)} onTakeBack={(routeId) => void bringBack(row, routeId)} />
            ))}
          </ul>
        )}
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
        {list.cutShort && <p className="border-t border-border px-4 py-3 text-sm text-muted-foreground">{list.order === 'oldest' ? t('inbox.cutShort.newest', 'Some newer items are not listed here.') : t('inbox.cutShort', 'The oldest items are not listed here.')}</p>}
        {list.incomplete && (
          <p className="flex flex-wrap items-center gap-3 border-t border-border px-4 py-2 text-sm text-muted-foreground">
            {t('inbox.incomplete', 'Some items could not be loaded, so this list is not complete.')}
            <Button variant="ghost" size="sm" onClick={() => void list.refetch()}>
              {t('inbox.tryAgain', 'Try again')}
            </Button>
          </p>
        )}
        {withReviewers}
      </div>
    </>
  );
}

function Row({ row, narrow, open, source, words, order, busy, locked, onAnswer, onShown, onTakeBack }: { row: InboxRow; narrow: boolean; open: boolean; source: string | null; words: RowWords; order: InboxOrder; busy: boolean; locked: boolean; onAnswer: (verdict: 'approve' | 'decline') => void; onShown: () => void; onTakeBack: (routeId: number) => void }) {
  const t = useTranslation('documents');
  const tc = useTranslation('common');
  const dates = useDateDisplay();
  // A form says when it was first sent. Oldest first goes by that, so there it stands alone.
  const sentOn = words.sent === null ? null : dates.date(words.sent);
  const sent = sentOn === null || (order === 'newest' && sentOn === dates.date(row.at)) ? null : t('inbox.sentOn', 'Sent {date}', { date: sentOn });
  const came = useWhen()(row.at);
  const when = sent !== null && order === 'oldest' ? null : came;
  // It has buttons of its own, so the row isn't the button.
  const answers = words.decides !== null || words.unshown !== null;

  return (
    <li className={cn('group/row relative flex items-start gap-3 px-4 py-3 hover:bg-muted/50', open && 'bg-muted')} data-row={row.key} data-testid={`inbox-row-${row.key}`}>
      <span
        aria-hidden="true"
        className={cn(
          'grid size-9 shrink-0 place-items-center rounded-card',
          words.agent ? 'bg-primary-tint text-primary-tint-foreground' : 'text-muted-foreground',
          words.agent && words.action !== null && !row.question && 'border border-dashed border-input'
        )}
      >
        <Icon name={words.icon} size={20} />
      </span>
      <div className={cn('flex min-w-0 flex-1 flex-col gap-x-4 gap-y-1', !narrow && 'sm:flex-row sm:items-center')}>
        <div className="min-w-0 flex-1">
          <Link
            // A question opens beside this list, which stays as it was narrowed.
            href={row.question && source !== null ? `${words.href}&source=${encodeURIComponent(source)}` : words.href}
            data-row-link
            aria-current={open ? 'true' : undefined}
            scroll={!row.question}
            // The link covers the row, so all of it opens the item.
            className="font-medium text-foreground outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
          >
            <bdi>{words.title}</bdi>
            {/* Said on every screen: a phone shows only an arrow. */}
            {words.action !== null && !answers && <span className="sr-only">. {words.action}</span>}
          </Link>
          {(words.urgent || words.state !== null || words.detail) && (
            <p className="line-clamp-2 text-sm wrap-anywhere text-muted-foreground">
              {words.urgent && (
                <Badge variant="destructive" className="me-2 align-middle">
                  {t('inbox.urgent', 'Urgent')}
                </Badge>
              )}
              {words.state !== null && <span className={cn(words.action !== null && 'text-foreground')}>{words.state}</span>}
              <SubjectParts subject={words.detail} after={words.state !== null} />
            </p>
          )}
          <RowChanges changes={words.changes} />
          {words.unshown !== null && <PreviewFailedLine />}
        </div>
        <p className={cn('shrink-0 text-sm text-muted-foreground', !narrow && 'sm:w-40')} title={dates.dateTime(sent !== null && order === 'oldest' && words.sent !== null ? words.sent : row.at) ?? ''}>
          <bdi>{words.from}</bdi>
          {when !== null && (
            <>
              <span className={cn(!narrow && 'sm:hidden')}> · </span>
              <span className={cn(!narrow && 'sm:block')}>{when}</span>
            </>
          )}
          {sent !== null && (
            <>
              <span className={cn(!narrow && 'sm:hidden')}> · </span>
              <span className={cn(!narrow && 'sm:block')}>{sent}</span>
            </>
          )}
        </p>
        {words.takeBack !== null && (
          // Above the row's own link, like Approve and Decline.
          <div className={cn('relative flex max-sm:mt-1', !narrow && 'sm:w-48 sm:justify-end')}>
            <Button
              variant="outline"
              className="max-sm:h-12 max-sm:w-full"
              disabled={locked}
              loading={busy}
              onClick={() => words.takeBack !== null && onTakeBack(words.takeBack)}
              aria-label={t('inbox.takeBackNamed', 'Take it back: {title}', { title: words.title })}
            >
              {t('where.takeBack', 'Take it back')}
            </Button>
          </div>
        )}
        {words.action !== null && (answers || !narrow) && (
          <div className={cn('flex gap-2', !narrow && 'sm:w-48 sm:justify-end', answers ? 'max-sm:mt-1' : 'max-sm:hidden')}>
            {answers ? (
              // Above the row's own link.
              <div className="relative flex gap-2 max-sm:w-full">
                <Button variant="ghost" className="max-sm:h-11 max-sm:flex-1" disabled={locked} onClick={() => onAnswer('decline')} aria-label={t('inbox.declineNamed', 'Decline: {title}', { title: words.title })}>
                  {tc('dashboard.waiting.decline', 'Decline')}
                </Button>
                {words.unshown !== null ? (
                  <TryPreviewAgain proposal={words.unshown} onShown={onShown} disabled={locked} className="max-sm:h-11 max-sm:flex-1" />
                ) : (
                  <Button variant="outline" className="max-sm:h-11 max-sm:flex-1" disabled={locked} loading={busy} onClick={() => onAnswer('approve')} aria-label={t('inbox.approveNamed', 'Approve: {title}', { title: words.title })}>
                    {tc('dashboard.waiting.approve', 'Approve')}
                  </Button>
                )}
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
      {!answers && words.action !== null && (narrow || row.question) && <span aria-hidden="true" className={cn('mt-2 text-sm font-medium text-primary', row.question ? !narrow && 'sm:hidden' : 'max-sm:hidden')}>{words.action}</span>}
      {!answers && <Icon name="chevron-right" size={16} className={cn('mt-2.5 text-muted-foreground', !narrow && 'sm:hidden')} />}
    </li>
  );
}
