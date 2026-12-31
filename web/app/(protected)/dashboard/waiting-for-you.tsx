'use client';

/**
 * Waiting for you (H.2): inbox documents and agent proposals in one list,
 * urgent first and then newest, or oldest for who chose that, with the decision
 * inline. It is the start of the Inbox's own list (`/api/me/waiting?order=chosen`). The
 * server merges the sources, and names any source it couldn't read.
 *
 * Proposals are dashed until a person decides. The home has no filled main
 * button, so every decision is an outline button.
 */

import { useMemo } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { parseWireDate, useDateDisplay, type RelativeAgeLabels } from '@whity/features/datetime';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { changesInRow, RowChanges } from '@/components/agents/decide-in-row';
import { plainSummary, type AgentProposal } from '@/components/agents/proposals';
import { PreviewFailedLine, TryPreviewAgain } from '@/components/agents/preview-failed';
import { SubjectParts } from '@/components/agents/proposal-subject';
import { useDecideProposal } from '@/components/agents/use-decide-proposal';
import { useInboxItemText } from '@/lib/inbox-item-text';
import { sentAt } from '@/lib/sent-at';
import { waitingHref } from '@/lib/waiting-href';
import type { AgentQuestion } from '@/components/inbox/question-view';
import { questionAsker } from '@/lib/question-asker';
import type { InboxItem } from '@/components/documents/routing-wire';

/** At most this many rows show; the rest are "and N more". */
const MAX_ROWS = 6;

interface WaitingRow {
  key: string;
  at: number;
  kind: 'proposal' | 'question' | 'document';
  title: string;
  from: string;
  /** How long it has waited, in words; null when this workspace hides dates. */
  waited: string | null;
  proposal?: AgentProposal;
  href?: string;
  /** Why it leads the list. */
  urgent: boolean;
}

/** The body of `GET /api/me/waiting`. */
interface WaitingResponse {
  data: Array<{ key: string; kind: 'inbox' | 'proposal' | 'question'; at: string; item?: InboxItem & { urgent?: boolean }; proposal?: AgentProposal; question?: AgentQuestion }>;
  counts: { inbox: number; proposals: number; total: number };
  order?: 'newest' | 'oldest';
  unavailable: string[];
}

export function WaitingForYou({ onChange }: { onChange?: () => void }) {
  const t = useTranslation('common');
  const locale = useFormattingLocale();
  const dates = useDateDisplay();
  const router = useRouter();
  const itemText = useInboxItemText();

  const failed = t('dashboard.waiting.error', 'What is waiting for you could not be loaded.');

  const waiting = useFetch<WaitingResponse>(async () => {
    const { data: body, response } = await api.GET('/api/v1/me/waiting', { params: { query: { order: 'chosen', limit: MAX_ROWS } } });
    if (!response.ok) throw new Error(failed);
    return body as unknown as WaitingResponse;
  }, []);

  const unknownAgent = t('dashboard.agent.unknown', 'An agent');
  const ageLabels: RelativeAgeLabels = {
    seconds: (n) => t('dashboard.ago.seconds', '{n} sec ago', { n }),
    minutes: (n) => t('dashboard.ago.minutes', '{n} min ago', { n }),
    hours: (n) => t('dashboard.ago.hours', '{n} h ago', { n }),
    days: (n) => t('dashboard.ago.days', '{n} days ago', { n }),
  };
  const rows = useMemo<WaitingRow[]>(() => {
    const data = waiting.data;
    if (data === null) return [];
    return data.data.flatMap((row): WaitingRow[] => {
      if (row.proposal !== undefined) {
        const proposal = row.proposal;
        return [{
          key: row.key,
          at: parseWireDate(row.at)?.getTime() ?? 0,
          kind: 'proposal',
          title: plainSummary(proposal, { arabic: locale === 'ar' }),
          from: (locale === 'ar' && proposal.agent?.nameAr) || proposal.agent?.name || unknownAgent,
          waited: dates.relative(row.at, ageLabels),
          proposal,
          urgent: false,
        }];
      }
      if (row.question !== undefined) {
        const { question } = row;
        return [{
          key: row.key,
          at: parseWireDate(row.at)?.getTime() ?? 0,
          kind: 'question',
          title: question.question,
          from: questionAsker(question, locale === 'ar', unknownAgent),
          waited: dates.relative(row.at, ageLabels),
          href: `/admin/inbox?tab=todo&question=${question.id}`,
          urgent: question.urgent,
        }];
      }
      if (row.item === undefined) return [];
      const text = itemText(row.item);
      return [{
        key: row.key,
        at: parseWireDate(row.at)?.getTime() ?? 0,
        kind: 'document',
        title: text.title,
        from: text.subtitle ?? '',
        // Oldest first goes by when a form was sent, so its age counts from then.
        waited: dates.relative((data.order === 'oldest' ? sentAt(row.item) : null) ?? row.at, ageLabels),
        href: waitingHref(row.item),
        urgent: row.item.urgent === true,
      }];
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [waiting.data, locale, unknownAgent, dates.hidden, itemText]);

  const decide = useDecideProposal(() => {
    void waiting.refetch();
    onChange?.();
  });

  if (waiting.error !== null) {
    return (
      <Card className="p-4">
        <AreaError
          message={waiting.error}
          retryLabel={t('dashboard.tryAgain', 'Try again')}
          onRetry={() => waiting.refetch()}
        />
      </Card>
    );
  }
  if (waiting.loading && waiting.data === null) {
    return (
      <LoadingRows
        label={t('dashboard.waiting.loading', 'Loading what is waiting for you')}
        headers={[t('dashboard.waiting.title', 'Waiting for you')]}
        rows={3}
      />
    );
  }

  const proposalCount = waiting.data?.counts.proposals ?? 0;
  const total = waiting.data?.counts.total ?? 0;
  const incomplete = (waiting.data?.unavailable.length ?? 0) > 0;

  // Nothing to show because a source failed is not "nothing is waiting".
  if (rows.length === 0 && incomplete) {
    return (
      <Card className="p-4">
        <AreaError message={failed} retryLabel={t('dashboard.tryAgain', 'Try again')} onRetry={() => waiting.refetch()} />
      </Card>
    );
  }

  // Nothing waiting: one line, never an empty box (H.2).
  if (rows.length === 0) {
    return (
      <Card className="flex-row items-center gap-3 p-4">
        <span className="grid size-9 place-items-center rounded-full bg-success-tint text-success-text">
          <Icon name="check" size={16} />
        </span>
        <p className="text-base font-medium text-foreground">
          {t('dashboard.waiting.nothing', 'Nothing is waiting for you.')}
        </p>
      </Card>
    );
  }

  const shown = rows;
  const more = total - shown.length;

  return (
    <Card className="gap-4 p-4">
      <div>
        <h2 className="flex items-center gap-2 text-lg font-semibold">
          {t('dashboard.waiting.title', 'Waiting for you')}
          <span className="rounded-full bg-muted px-2 text-sm font-medium text-muted-foreground tabular-nums">
            {total}
          </span>
        </h2>
        <p className="text-sm text-muted-foreground">
          {waiting.data?.order === 'oldest'
            ? t('dashboard.waiting.hint.oldest', 'Urgent first, then oldest. Agents’ suggestions are dashed until you decide.')
            : t('dashboard.waiting.hint', 'Urgent first, then newest. Agents’ suggestions are dashed until you decide.')}
        </p>
      </div>
      <ul className="grid grid-cols-[minmax(0,1fr)] gap-3">
        {shown.map((row) => {
          const changes = row.proposal !== undefined ? changesInRow(row.proposal) : null;
          return (
          <li
            key={row.key}
            className={
              row.kind === 'proposal'
                ? 'flex flex-wrap items-center gap-3 rounded-card border border-dashed border-input p-3'
                : 'flex flex-wrap items-center gap-3 rounded-card border border-border p-3'
            }
          >
            <span
              aria-hidden="true"
              className={
                row.kind !== 'document'
                  ? 'grid size-9 shrink-0 place-items-center rounded-card bg-primary-tint text-primary-tint-foreground'
                  : 'grid size-9 shrink-0 place-items-center rounded-card bg-muted text-muted-foreground'
              }
            >
              <Icon name={row.kind !== 'document' ? 'robot' : 'document'} size={16} />
            </span>
            <div className="min-w-0 flex-1 wrap-anywhere">
              <p className="font-medium text-foreground">{row.title}</p>
              {row.proposal?.subject && (
                <p className="text-sm text-foreground">
                  <SubjectParts subject={row.proposal.subject} />
                </p>
              )}
              <p className="text-sm text-muted-foreground">
                {row.urgent && (
                  <Badge variant="destructive" className="me-2">
                    {t('dashboard.waiting.urgent', 'Urgent')}
                  </Badge>
                )}
                {[
                  row.from !== ''
                    ? `${row.from}${row.kind === 'proposal' ? ` ${t('dashboard.waiting.forYou', 'for you')}` : ''}`
                    : null,
                  row.waited,
                ]
                  .filter((part) => part !== null && part !== '')
                  .join(' · ')}
              </p>
              {changes !== null && <RowChanges changes={changes} />}
              {row.proposal?.previewFailed && <PreviewFailedLine />}
            </div>
            {row.kind === 'proposal' && row.proposal !== undefined ? (
              // On a phone the answers have a line of their own, so the request isn't squeezed.
              <div className="flex items-center gap-2 max-sm:basis-full max-sm:justify-end">
                <Button variant="ghost" onClick={() => void decide(row.proposal as AgentProposal, 'decline')}>
                  {t('dashboard.waiting.decline', 'Decline')}
                </Button>
                {row.proposal.previewFailed ? (
                  <TryPreviewAgain proposal={row.proposal} onShown={() => void waiting.refetch()} />
                ) : changes === null ? (
                  // The Inbox's rule too: whatever the row can't show in full, or that leaves
                  // the workspace, opens on its own.
                  <Button variant="outline" onClick={() => router.push(`/admin/approvals?proposal=${row.proposal?.id}`)}>
                    {t('dashboard.waiting.open', 'Open')}
                  </Button>
                ) : (
                  <Button variant="outline" onClick={() => void decide(row.proposal as AgentProposal, 'approve')}>
                    {t('dashboard.waiting.approve', 'Approve')}
                  </Button>
                )}
              </div>
            ) : (
              row.href !== undefined && (
                <Button variant="outline" onClick={() => router.push(row.href ?? '/admin/inbox')}>
                  {row.kind === 'question' ? t('dashboard.waiting.answer', 'Answer') : t('dashboard.waiting.open', 'Open')}
                </Button>
              )
            )}
          </li>
          );
        })}
      </ul>
      {more > 0 && (
        <p className="text-sm text-muted-foreground">
          {t('dashboard.waiting.more', 'and {count} more').replace('{count}', String(more))}
        </p>
      )}
      {incomplete && (
        <div className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
          <span>{t('dashboard.waiting.incomplete', 'Some of what is waiting could not be loaded.')}</span>
          <Button variant="ghost" size="sm" onClick={() => waiting.refetch()}>
            {t('dashboard.tryAgain', 'Try again')}
          </Button>
        </div>
      )}
      <div className="flex flex-wrap gap-4 text-sm font-medium">
        <Link href="/admin/inbox" className="text-link underline-offset-2 hover:underline">
          {t('dashboard.waiting.openInbox', 'Open Inbox ({count})').replace('{count}', String(total))}
        </Link>
        <Link href="/admin/approvals" className="text-link underline-offset-2 hover:underline">
          {t('dashboard.waiting.openApprovals', 'Open Approvals ({count})').replace('{count}', String(proposalCount))}
        </Link>
      </div>
    </Card>
  );
}
