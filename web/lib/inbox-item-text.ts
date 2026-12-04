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
        case 'platform_applied':
          return { title: t('inbox.item.platformApplied', '{name} wants to sell on your platform', { name: part('name') }), subtitle: ltr('handle') };
        case 'platform_invited':
          return { title: t('inbox.item.platformInvited', '{name} invites your workspace to sell there', { name: named() }), subtitle: ltr('handle') };
        case 'stock_no_cost':
          return {
            title: item.title,
            subtitle: t('inbox.item.stockNoCost', 'No cost yet, so this stock is not in the books. Give it a cost in Money, under Settings.'),
          };
        default:
          return { title: item.title, subtitle: item.subtitle };
      }
    },
    [t, language]
  );
}
