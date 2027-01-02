'use client';

/**
 * What each thing in the Inbox says (WHIT-1816): the kind's icon and name, and
 * for one item what to do about it, who it is from, and where it opens. The
 * server says only machine facts; every word here is translated.
 */

import { useCallback } from 'react';
import type { IconName } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { changesInRow, type RowChange } from '@/components/agents/decide-in-row';
import { didNotRun } from '@/components/agents/not-run';
import { plainSummary, type AgentProposal } from '@/components/agents/proposals';
import { questionAsker } from '@/lib/question-asker';
import type { AgentQuestion } from './question-view';
import { useWhereText } from '@/components/documents/route-where';
import { routingMeta, type InboxItem } from '@/components/documents/routing-wire';
import { sentAt } from '@/lib/sent-at';
import { useInboxItemText } from '@/lib/inbox-item-text';
import { useWithReviewersText, withReviewers } from '@/lib/with-reviewers';
import { waitingHref } from '@/lib/waiting-href';

export const PROPOSALS = 'agent_proposals';
/** WHIT-2274: what an assistant asks the person. */
export const QUESTIONS = 'agent_questions';

/** One row of `GET /api/v1/me/waiting?order=chosen`. */
export interface InboxRow {
  key: string;
  at: string;
  source: string;
  item?: InboxItem & { urgent?: boolean };
  proposal?: AgentProposal;
  question?: AgentQuestion;
}

/** A kind the list has, with how many of it. */
export interface InboxType {
  key: string;
  label: string;
  count: number;
}

const ICONS: Record<string, IconName> = {
  [PROPOSALS]: 'robot',
  [QUESTIONS]: 'robot',
  chat_held_lines: 'robot',
  document_routing: 'document',
  opinions: 'comment',
  messages: 'whatsapp',
  private_chat_reports: 'flag',
  proposals: 'quote',
  crm: 'customer',
  accounting_stock_cost: 'package',
  payments: 'money',
  platforms: 'store',
  connections: 'link',
  webhooks: 'link',
  referrals: 'star',
};

export function kindIcon(source: string): IconName {
  return ICONS[source] ?? 'plugin';
}

/** A kind's name. One that a plugin added goes by the name it registered. */
export function useKindName(): (type: Pick<InboxType, 'key' | 'label'>) => string {
  const t = useTranslation('documents');
  return useCallback(
    ({ key, label }) => {
      const names: Record<string, string> = {
        [PROPOSALS]: t('inbox.source.proposals', 'Agents’ requests'),
        [QUESTIONS]: t('inbox.source.questions', 'Assistants’ questions'),
        chat_held_lines: t('inbox.source.heldLines', 'Agents’ replies to check'),
        document_routing: t('inbox.source.documentRouting', 'Documents'),
        opinions: t('inbox.source.opinions', 'Opinions'),
        messages: t('inbox.source.messages', 'Customer chats'),
        private_chat_reports: t('inbox.source.privateReports', 'Reported messages'),
        proposals: t('inbox.source.customerProposals', 'Proposals'),
        crm: t('inbox.source.crm', 'Sales'),
        accounting_stock_cost: t('inbox.source.stockCost', 'Stock with no cost'),
        payments: t('inbox.source.payments', 'Payments'),
        platforms: t('inbox.source.platforms', 'Platform requests'),
        connections: t('inbox.source.connections', 'Connections'),
        webhooks: t('inbox.source.webhooks', 'Paused webhooks'),
        referrals: t('inbox.source.referrals', 'Referral rewards'),
      };
      return names[key] ?? label;
    },
    [t]
  );
}

export interface RowWords {
  icon: IconName;
  /** An agent's: the robot on the tint, dashed until a person decides. */
  agent: boolean;
  title: string;
  /** What to do about it, or what became of it. */
  state: string | null;
  detail: string | null;
  /** Who it is from; the kind's name when nobody sent it. */
  from: string;
  /** The word on the row's action. Null once it is done. */
  action: string | null;
  href: string;
  urgent: boolean;
  /** A proposal the row itself may decide, with what it would change. */
  decides: AgentProposal | null;
  changes: RowChange[];
  /** A waiting proposal whose change couldn't be shown: declined or tried again here, never approved. */
  unshown: AgentProposal | null;
  /** WHIT-2151: when a form still waiting was first sent, which "Oldest first" goes by. */
  sent: string | null;
  /** WHIT-1856: the route the reader sent on and may still take back, right on the row. */
  takeBack: number | null;
}

export function useRowWords(): (row: InboxRow, done: boolean) => RowWords {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const itemText = useInboxItemText();
  const kindName = useKindName();
  const whereText = useWhereText();
  const { dateTime } = useDateDisplay();
  const reviewerText = useWithReviewersText();

  return useCallback(
    (row, done) => {
      const kind = kindName({ key: row.source, label: '' });
      // One word for one kind of work, so the word alone says what is wanted:
      // Decide: say yes or no, or choose.
      // Reply: someone waits for your words.
      // Read: look it over; nothing breaks if you only read it.
      // Fix: something is wrong or missing, and stays so until you mend it.
      // Answer: an assistant asks you to choose; its page has the answers.
      // Open: anything else, done where it opens.
      const decide = t('inbox.action.decide', 'Decide');
      const reply = t('inbox.action.reply', 'Reply');
      const readIt = t('inbox.action.read', 'Read');
      const fix = t('inbox.action.fix', 'Fix');
      const open = t('inbox.action.open', 'Open');

      if (row.proposal) {
        const { proposal } = row;
        const outcome: Partial<Record<AgentProposal['status'], string>> = {
          approved: t('inbox.state.approved', 'You approved'),
          declined: t('inbox.state.rejected', 'You rejected'),
          expired: t('inbox.state.expired', 'Ran out of time'),
          undone: t('inbox.state.undone', 'You undid it'),
        };
        const changes = done ? null : changesInRow(proposal);
        return {
          icon: 'robot',
          agent: true,
          title: plainSummary(proposal, { arabic }),
          state: (didNotRun(proposal) ? t('inbox.state.notRun', 'Approved, but it did not run') : outcome[proposal.status]) ?? t('inbox.state.asksFirst', 'Asks you first'),
          detail: proposal.subject ?? null,
          from: (arabic && proposal.agent?.nameAr) || proposal.agent?.name || kind,
          action: done ? null : decide,
          href: `/admin/approvals${done ? '' : `?proposal=${proposal.id}`}`,
          urgent: false,
          decides: changes !== null ? proposal : null,
          changes: changes ?? [],
          unshown: !done && proposal.status === 'waiting' && proposal.previewFailed ? proposal : null,
          sent: null,
          takeBack: null,
        };
      }

      if (row.question) {
        const { question } = row;
        const chosen = question.answer === null ? undefined : question.options[question.answer];
        return {
          icon: 'robot',
          agent: true,
          title: question.question,
          state: done && chosen !== undefined ? t('inbox.state.answered', 'Your answer: {answer}', { answer: chosen }) : null,
          detail: null,
          from: questionAsker(question, arabic, kind),
          action: done ? null : t('inbox.action.answer', 'Answer'),
          href: `/admin/inbox?tab=${done ? 'done' : 'todo'}&question=${question.id}`,
          urgent: !done && question.urgent,
          decides: null,
          changes: [],
          unshown: null,
          sent: null,
          takeBack: null,
        };
      }

      const item = row.item as NonNullable<InboxRow['item']>;
      const text = itemText(item);
      const words: RowWords = {
        icon: kindIcon(row.source),
        agent: false,
        title: text.title,
        state: null,
        detail: text.subtitle,
        from: item.sender?.kind === 'public' ? t('inbox.from.public', 'Public form') : (item.sender?.name ?? kind),
        action: done ? null : open,
        href: waitingHref(item) ?? '/admin/inbox',
        urgent: !done && item.urgent === true,
        decides: null,
        changes: [],
        unshown: null,
        sent: done ? null : sentAt(item),
        takeBack: null,
      };
      const finished = t('inbox.state.done', 'Done');

      switch (row.source) {
        case 'document_routing': {
          const meta = routingMeta(item);
          if (meta === null) return words;
          if (meta.subject_type !== 'document') words.icon = 'form';
          if (meta.document_withdrawn) return { ...words, state: t('inbox.state.withdrawn', 'Withdrawn'), action: null };
          if (!meta.open) {
            const verdict =
              meta.closed_verdict === 'approved'
                ? t('inbox.state.approved', 'You approved')
                : meta.closed_verdict === 'rejected'
                  ? t('inbox.state.rejected', 'You rejected')
                  : meta.sent_on
                    ? t('inbox.state.sentOn', 'You sent it on')
                    : finished;
            // Where it is now, in place of what kind of thing it is (WHIT-1856).
            return {
              ...words,
              state: verdict,
              detail: meta.now === null ? words.detail : whereText(meta.now),
              action: null,
              takeBack: meta.can_take_back ? meta.route_id : null,
            };
          }
          const changedAt = meta.changed_at === null ? null : dateTime(meta.changed_at);
          if (changedAt !== null) words.detail = t('where.changedAt', 'Changed at {when}', { when: changedAt });
          const waited = withReviewers(item.meta?.with_reviewers);
          if (waited !== null) return { ...words, icon: 'clock', state: reviewerText(waited), action: open };
          if (meta.decision) return { ...words, state: t('inbox.state.decision', 'Your decision'), action: decide };
          if (meta.arrived_by === 'taken_back') {
            return { ...words, state: t('inbox.state.takenBack', 'Taken back, so it is with you again'), action: open };
          }
          if (meta.arrived_by === 'returned') {
            return { ...words, state: t('inbox.state.returned', 'Returned to you'), action: readIt };
          }
          if (meta.arrived_by === 'sent_back') {
            return { ...words, state: t('inbox.state.sentBack', 'Sent back to you for changes'), action: fix };
          }
          if (meta.arrived_by === 'noted' || meta.arrived_by === 'acknowledged') {
            return { ...words, state: t('inbox.state.info', 'For your information'), action: readIt };
          }
          return { ...words, state: t('inbox.state.review', 'To review'), action: readIt };
        }
        case 'opinions':
          return done
            ? { ...words, state: item.meta?.answered === true ? t('inbox.state.opinionSent', 'You sent your opinion') : finished, detail: null }
            : { ...words, state: t('inbox.item.opinionRequested', 'Your opinion is asked for'), detail: null, action: reply };
        case 'messages':
          return done
            ? { ...words, state: finished }
            : { ...words, title: t('inbox.item.replyTo', 'Reply to {name}', { name: text.title }), action: reply };
        case 'chat_held_lines':
          return {
            ...words,
            agent: true,
            title: t('inbox.item.heldLine', 'A reply to check before it is sent'),
            state: done ? (item.status === 'approved' ? t('inbox.state.approved', 'You approved') : t('inbox.state.rejected', 'You rejected')) : null,
            action: done ? null : decide,
          };
        case 'accounting_stock_cost':
          return {
            ...words,
            title: t('inbox.item.addCost', 'Add a cost to {name}', { name: item.title }),
            detail: t('inbox.item.addCostWhy', 'Without one, this stock is not in the books'),
            action: fix,
          };
        case 'private_chat_reports':
          return done ? { ...words, state: finished } : { ...words, action: decide };
        case 'payments':
          return { ...words, action: fix };
        case 'connections':
        case 'webhooks':
          return { ...words, action: fix };
        case 'referrals':
        case 'platforms':
          return { ...words, action: decide };
        default:
          return done ? { ...words, state: finished } : words;
      }
    },
    [t, arabic, itemText, kindName, whereText, dateTime, reviewerText]
  );
}
