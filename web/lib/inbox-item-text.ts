'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

interface ItemWords {
  title: string;
  subtitle: string | null;
}

/**
 * What an inbox item says, in the reader's language (WHIT-1489). The server
 * writes `title` and `subtitle` in English; core's own items also send
 * `meta.text`, naming the sentence, and its parts. Anything else, such as a
 * plugin's item, keeps the server's words.
 */
export function useInboxItemText(): (item: { title: string; subtitle: string | null; meta?: Record<string, unknown> | null }) => ItemWords {
  const t = useTranslation('documents');
  const language = useLanguageCode() ?? 'en';

  return useCallback(
    (item) => {
      const meta = item.meta ?? {};
      const part = (key: string): string => (typeof meta[key] === 'string' || typeof meta[key] === 'number' ? String(meta[key]) : '');
      // Amounts and numbers stay left to right inside an Arabic sentence.
      const ltr = (key: string): string => `⁦${part(key)}⁩`;
      const named = (): string => {
        const names = (meta.names ?? {}) as Record<string, unknown>;
        return typeof names[language] === 'string' && names[language] !== '' ? (names[language] as string) : part('name');
      };

      // A form's own name, in the reader's language (WHIT-1869).
      const form = meta.names ? named() : '';
      // What the sender called it, else the form's name and its number (WHIT-2355).
      const title = part('headline') || [form, form && part('reference')].filter(Boolean).join(' · ') || item.title;

      switch (meta.text) {
        case 'next_step': {
          const kinds: Record<string, string> = {
            note: t('inbox.item.kind.note', 'Note'),
            call: t('inbox.item.kind.call', 'Call'),
            email: t('inbox.item.kind.email', 'Email'),
            meeting: t('inbox.item.kind.meeting', 'Meeting'),
            task: t('inbox.item.kind.task', 'Task'),
          };
          return {
            title: part('subject') || kinds[part('kind')] || item.title,
            subtitle: part('about') ? t('inbox.item.nextStepOn', 'Next step on {about}', { about: part('about') }) : t('inbox.item.nextStep', 'Next step'),
          };
        }
        case 'opinion_requested':
          return { title, subtitle: t('inbox.item.opinionRequested', 'Your opinion is asked for') };
        case 'referral_waiting':
          return {
            title: t('inbox.item.referralWaiting', '{referrer} invited {friend}', { referrer: part('referrer'), friend: part('friend') }),
            subtitle: t('inbox.item.referralWaitingHint', 'Their friend bought. Give both their perks?'),
          };
        case 'quote_accepted':
          return {
            title: t('inbox.item.quoteAccepted', 'Quote accepted: mark {deal} as won?', { deal: part('deal_title') }),
            subtitle: part('number') ? t('inbox.item.customerAccepted', 'The customer accepted {number}', { number: ltr('number') }) : t('inbox.item.customerAcceptedQuote', 'The customer accepted the quote'),
          };
        case 'proposal_accepted':
          return {
            title: t('inbox.item.proposalAccepted', 'Proposal accepted: mark {deal} as won?', { deal: part('deal_title') }),
            subtitle: t('inbox.item.customerAccepted', 'The customer accepted {number}', { number: ltr('number') }),
          };
        case 'platform_applied':
          return { title: t('inbox.item.platformApplied', '{name} wants to sell on your platform', { name: part('name') }), subtitle: ltr('handle') };
        case 'platform_invited':
          return { title: t('inbox.item.platformInvited', '{name} invites your workspace to sell there', { name: named() }), subtitle: ltr('handle') };
        case 'questions_answered':
          return {
            title: t('inbox.item.questionsAnswered', '{name} answered your questions', { name: part('contact_name') }),
            subtitle: t('inbox.item.checkDraft', 'Check the draft "{title}" and send it', { title: part('draft_title') }),
          };
        case 'new_rate':
          return {
            title: t('inbox.item.newRate', 'New hourly rate for {catalog}?', { catalog: part('catalog_name') }),
            subtitle: part('current_rate')
              ? t('inbox.item.rateMoved', 'Costs and hours moved: {rate} an hour instead of {current}', { rate: ltr('rate'), current: ltr('current_rate') })
              : t('inbox.item.rateFirst', 'Costs and hours moved: {rate} an hour', { rate: ltr('rate') }),
          };
        case 'new_hours': {
          const name = named();
          return {
            title: t('inbox.item.newHours', 'New usual hours for {name}?', { name }),
            subtitle: t('inbox.item.hoursMoved', '{count} finished projects took about {hours} hours, not {usual}', {
              count: part('finished_count'),
              hours: part('hours'),
              usual: part('usual_hours'),
            }),
          };
        }
        case 'webhook_paused':
          return {
            title: t('inbox.item.webhookPaused', 'Webhook paused: {name}', { name: part('name') }),
            subtitle:
              meta.reason === 'owner'
                ? t('inbox.item.webhookOwner', 'Its owner can no longer see what it sends')
                : meta.reason === 'gone'
                  ? t('inbox.item.webhookGone', '{host} said it no longer takes anything', { host: ltr('host') })
                  : t('inbox.item.webhookFailing', '{host} took nothing for 3 days', { host: ltr('host') }),
          };
        case 'connection_needs_sign_in':
          return {
            title: t('inbox.item.connectionSignIn', 'Sign in again: {name}', { name: part('name') }),
            subtitle: t('inbox.item.connectionSignInWhy', 'It stopped syncing until someone signs in again'),
          };
        case 'job_failed':
        case 'job_stopped':
          return {
            title:
              meta.text === 'job_failed'
                ? t('inbox.item.jobFailed', 'Failed each time: {name}', { name: named() })
                : t('inbox.item.jobStopped', 'Stopped before it finished: {name}', { name: named() }),
            subtitle:
              meta.times === 1
                ? t('inbox.item.jobStoppedIn', 'In {workspace}', { workspace: part('workspace') })
                : t('inbox.item.jobStoppedTimes', 'In {workspace}, {times} times', { workspace: part('workspace'), times: ltr('times') }),
          };
        case 'batch_failed':
          return {
            title: t('inbox.item.batchFailed', 'Making your documents stopped: {made} of {total} done', { made: ltr('made'), total: ltr('total') }),
            subtitle: t('inbox.item.batchFailedWhy', 'Whoever runs Whity sees it too and can start it again. Those already made stay.'),
          };
        case 'connection_failing':
          return {
            title: t('inbox.item.connectionFailing', 'Connection having trouble: {name}', { name: part('name') }),
            subtitle: t('inbox.item.connectionFailingWhy', 'Syncing has failed for about a day. The log says why'),
          };
        case 'payment_waiting': {
          const why: Record<string, string> = {
            amount: t('inbox.item.paymentAmount', 'The customer paid a different amount than was asked for'),
            currency: t('inbox.item.paymentCurrency', 'The customer paid in another currency than was asked for'),
            late: t('inbox.item.paymentLate', 'It was paid too late to be used'),
            hold: t('inbox.item.paymentHold', 'The reserved money was let go before it was taken'),
            refund: t('inbox.item.paymentRefund', 'A refund needs you to look at it'),
            hold_ending: t('inbox.item.paymentHoldEnding', 'The reserved money is let go within a day'),
            refund_pending: t('inbox.item.paymentRefundPending', 'The provider hasn’t confirmed a refund'),
          };
          return {
            title: part('customer')
              ? t('inbox.item.paymentFrom', 'Payment of {amount} from {name}', { amount: ltr('amount'), name: part('customer') })
              : t('inbox.item.payment', 'Payment of {amount}', { amount: ltr('amount') }),
            subtitle: why[part('reason')] ?? item.subtitle,
          };
        }
        case 'platform_applied':
          return { title: t('inbox.item.platformApplied', '{name} wants to sell on your platform', { name: part('name') }), subtitle: ltr('handle') };
        case 'platform_invited':
          return { title: t('inbox.item.platformInvited', '{name} invites your workspace to sell there', { name: named() }), subtitle: ltr('handle') };
        case 'private_chat_report':
          return {
            title: t('inbox.item.privateReport', 'A message was reported'),
            subtitle: meta.type === 'group' ? t('inbox.item.privateReportGroup', 'In a group') : t('inbox.item.privateReportDirect', 'One to one'),
          };
        case 'private_chat_report_for_nobody':
          return {
            title: t('inbox.item.privateReportNobody', 'A report needs someone else to handle it'),
            subtitle: t('inbox.item.privateReportNobodyHint', 'Let one more person handle reported messages, in Roles'),
          };
        case 'private_chat_few_handlers':
          return {
            title:
              meta.handlers === 0
                ? t('inbox.item.privateNoHandlers', 'Nobody handles reported messages')
                : t('inbox.item.privateOneHandler', 'Only one person handles reported messages'),
            subtitle:
              meta.owner === true
                ? t('inbox.item.privateFewOwner', 'Private chats need two. Choose one more in Roles.')
                : t('inbox.item.privateFewHandler', 'Private chats need two. Ask an owner to choose one more.'),
          };
        case 'stock_no_cost':
          return {
            title: item.title,
            subtitle: t('inbox.item.stockNoCost', 'No cost yet, so this stock is not in the books. Give it a cost in Money, under Settings.'),
          };
        default:
          return { title, subtitle: (part('headline') && form) || item.subtitle };
      }
    },
    [t, language]
  );
}
