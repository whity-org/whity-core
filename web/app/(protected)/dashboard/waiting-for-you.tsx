'use client';

/**
 * Waiting for you (H.2): inbox documents and agent proposals in one list,
 * oldest first, with the decision inline. The server merges them
 * (`/api/me/waiting`), and names any source it couldn't read.
 *
 * Proposals are dashed until a person decides. The home has no filled main
 * button, so every decision is an outline button.
 */

import { useMemo } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { parseWireDate, useDateDisplay, type RelativeAgeLabels } from '@whity/features/datetime';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { opensAlone, plainSummary, type AgentAction, type AgentProposal } from '@/components/agents/proposals';
import { proposalsInboxHref } from '@/lib/proposals/api';
import { platformInboxHref } from '@/lib/platform/api';
import { useInboxItemText } from '@/lib/inbox-item-text';
import { opinionInboxHref, routingHref, routingMeta, type InboxItem } from '@/components/documents/routing-wire';
import { privateReportInboxHref } from '@/components/private-chats/private-chat-api';

/** At most this many rows show; the rest are "and N more". */
const MAX_ROWS = 6;

interface WaitingRow {
  key: string;
  at: number;
  kind: 'proposal' | 'document';
  title: string;
  from: string;
  /** How long it has waited, in words; null when this workspace hides dates. */
  waited: string | null;
  proposal?: AgentProposal;
  href?: string;
}

/** The body of `GET /api/me/waiting`. */
interface WaitingResponse {
  data: Array<{ key: string; kind: 'inbox' | 'proposal'; at: string; item?: InboxItem; proposal?: AgentProposal }>;
  counts: { inbox: number; proposals: number; total: number };
  unavailable: string[];
}

export function WaitingForYou({ onChange }: { onChange?: () => void }) {
  const t = useTranslation('common');
  const locale = useFormattingLocale();
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const router = useRouter();
  const itemText = useInboxItemText();

  const failed = t('dashboard.waiting.error', 'What is waiting for you could not be loaded.');

  const waiting = useFetch<WaitingResponse>(async () => {
    const { data: body, response } = await api.GET('/api/v1/me/waiting', { params: { query: { limit: MAX_ROWS } } });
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
        }];
      }
      if (row.item === undefined) return [];
      const meta = routingMeta(row.item);
      const text = itemText(row.item);
      return [{
        key: row.key,
        at: parseWireDate(row.at)?.getTime() ?? 0,
        kind: 'document',
        title: text.title,
        from: text.subtitle ?? '',
        waited: dates.relative(row.at, ageLabels),
        href:
          row.item.resource_type === 'conversation' && row.item.resource_id
            ? `/chat?c=${encodeURIComponent(row.item.resource_id)}&k=customer`
            : row.item.resource_type === 'crm_deal' && row.item.resource_id
              ? `/sales/deals/${encodeURIComponent(row.item.resource_id)}`
              : row.item.resource_type === 'contact' && row.item.resource_id
                ? `/contacts/${encodeURIComponent(row.item.resource_id)}`
                : row.item.meta?.text === 'stock_no_cost'
                  ? '/money/settings'
                  : (privateReportInboxHref(row.item) ?? proposalsInboxHref(row.item) ?? platformInboxHref(row.item) ?? opinionInboxHref(row.item) ?? (meta === null ? undefined : routingHref(meta))),
      }];
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [waiting.data, locale, unknownAgent, dates.hidden, itemText]);

  const undo = async (action: AgentAction) => {
    const { response } = await api.POST('/api/v1/me/agent-actions/{id}/undo', {
      params: { path: { id: action.id } },
      body: {} as never,
    });
    addToast(
      response.ok
        ? t('dashboard.waiting.undone', 'Undone: {summary}').replace('{summary}', action.summary)
        : t('dashboard.waiting.undoFailed', 'That could not be undone.'),
      response.ok ? 'info' : 'error',
      response.ok ? 3000 : 8000
    );
    waiting.refetch();
    onChange?.();
  };

  const decide = async (proposal: AgentProposal, verdict: 'approve' | 'decline') => {
    const decideFailed = t('dashboard.waiting.decideFailed', 'That decision could not be saved. Try again.');
    try {
      const { data: okBody, error: errBody, response } = await api.POST(
        verdict === 'approve' ? '/api/v1/me/agent-proposals/{id}/approve' : '/api/v1/me/agent-proposals/{id}/decline',
        { params: { path: { id: proposal.id } }, body: {} as never }
      );
      const body = ((okBody ?? errBody ?? null) as unknown) as
        | { data?: (AgentProposal & { action?: AgentAction | null }) | null; error?: string }
        | null;
      if (!response.ok) {
        addToast(body?.error ?? decideFailed, 'error', 6000);
        return;
      }
      // Approving shows the Undo toast, as the Approvals page does.
      const ran = verdict === 'approve' ? (body?.data?.action ?? null) : null;
      addToast(
        (verdict === 'approve'
          ? t('dashboard.waiting.approved', 'Approved: {summary}')
          : t('dashboard.waiting.declined', 'Declined: {summary}')
        ).replace('{summary}', plainSummary(proposal, { arabic: locale === 'ar' })),
        verdict === 'approve' ? 'success' : 'info',
        10000,
        ran !== null && ran.undoableUntil
          ? { label: t('dashboard.waiting.undo', 'Undo'), onClick: () => void undo(ran) }
          : undefined
      );
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      waiting.refetch();
      onChange?.();
    } catch {
      addToast(decideFailed, 'error', 6000);
    }
  };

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
  const inboxCount = waiting.data?.counts.inbox ?? 0;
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
          {t('dashboard.waiting.hint', 'Oldest first. Agents’ suggestions are dashed until you decide.')}
        </p>
      </div>
      <ul className="grid gap-3">
        {shown.map((row) => (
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
                row.kind === 'proposal'
                  ? 'grid size-9 shrink-0 place-items-center rounded-card bg-primary-tint text-primary-tint-foreground'
                  : 'grid size-9 shrink-0 place-items-center rounded-card bg-muted text-muted-foreground'
              }
            >
              <Icon name={row.kind === 'proposal' ? 'robot' : 'document'} size={16} />
            </span>
            <div className="min-w-0 flex-1">
              <p className="font-medium text-foreground">{row.title}</p>
              <p className="text-sm text-muted-foreground">
                {[
                  row.from !== ''
                    ? `${row.from}${row.kind === 'proposal' ? ` ${t('dashboard.waiting.forYou', 'for you')}` : ''}`
                    : null,
                  row.waited,
                ]
                  .filter((part) => part !== null && part !== '')
                  .join(' · ')}
              </p>
            </div>
            {row.kind === 'proposal' && row.proposal !== undefined ? (
              <div className="flex items-center gap-2">
                <Button variant="ghost" onClick={() => void decide(row.proposal as AgentProposal, 'decline')}>
                  {t('dashboard.waiting.decline', 'Decline')}
                </Button>
                {opensAlone(row.proposal) ? (
                  // AG.1: anything to check first, or that needs verifying, opens on its own;
                  // so does a list (WHIT-1766), where they see what is in it.
                  <Button variant="outline" onClick={() => router.push('/admin/approvals')}>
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
                  {t('dashboard.waiting.open', 'Open')}
                </Button>
              )
            )}
          </li>
        ))}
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
          {t('dashboard.waiting.openInbox', 'Open Inbox ({count})').replace('{count}', String(inboxCount))}
        </Link>
        <Link href="/admin/approvals" className="text-link underline-offset-2 hover:underline">
          {t('dashboard.waiting.openApprovals', 'Open Approvals ({count})').replace('{count}', String(proposalCount))}
        </Link>
      </div>
    </Card>
  );
}
