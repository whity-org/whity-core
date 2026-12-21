'use client';

import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { Badge } from '@whity/ui/badge';

/**
 * What the webhook screens share: the list on Settings › Connections, the sheet
 * that makes or changes one, and a webhook's page (WHIT-1505, design section
 * 46 §4 and §9).
 */

/** These screens' words live in the `admin` domain. */
export function useWebhooksTranslation(): TranslateFn {
  const t = useTranslation('admin');
  return t;
}

export interface Webhook {
  id: number;
  name: string;
  host: string;
  url: string | null;
  events: string[];
  full_record: boolean;
  owner: { profile_id: number; name: string } | null;
  status: 'active' | 'failing' | 'paused';
  paused_at: string | null;
  pause_reason: 'person' | 'failing' | 'gone' | 'owner' | null;
  old_secret_until: string | null;
  last_attempt_at: string | null;
  last_success_at: string | null;
  created_at: string;
}

export interface WebhookAttempt {
  at: string;
  code: number | null;
  ms: number;
  reason: 'address' | 'connect' | 'timeout' | 'certificate' | null;
}

export interface WebhookDelivery {
  id: number;
  message_id: string;
  event: string;
  record: string | null;
  record_id: number | null;
  status: 'pending' | 'sent' | 'failed';
  attempts: WebhookAttempt[];
  next_attempt_at: string | null;
  happened_at: string;
}

export interface WebhookDetail extends Webhook {
  deliveries: WebhookDelivery[];
  more: boolean;
}

export interface WebhookEvent {
  name: string;
  group: string;
  can_choose: boolean;
}

export function WebhookStatus({ status, t }: { status: Webhook['status']; t: TranslateFn }) {
  if (status === 'paused') return <Badge variant="secondary">{t('webhooks.status.paused', 'Paused')}</Badge>;
  if (status === 'failing') return <Badge variant="warning">{t('webhooks.status.failing', 'Not getting through')}</Badge>;
  return null;
}

/** "Deal won, Invoice paid and 3 more", in one line for the list. */
export function eventsText(events: string[], words: (name: string) => string, language: string | null, t: TranslateFn): string {
  const listed = events
    .slice(0, 2)
    .map(words)
    .join((language ?? 'en').startsWith('ar') ? '، ' : ', ');
  return events.length > 2 ? t('webhooks.events.more', '{events} and {count} more', { events: listed, count: events.length - 2 }) : listed;
}

/** What came back from one attempt, in words; the code too, when there was one. */
export function answerText(attempt: WebhookAttempt, t: TranslateFn): string {
  const { code } = attempt;
  if (code === null) {
    switch (attempt.reason) {
      case 'address':
        return t('webhooks.answer.address', 'The address is not on the public internet');
      case 'timeout':
        return t('webhooks.answer.timeout', 'No answer within 10 seconds');
      case 'certificate':
        return t('webhooks.answer.certificate', 'The address has no valid security certificate');
      default:
        return t('webhooks.answer.connect', 'Nothing answered at the address');
    }
  }
  if (code >= 200 && code < 300) return t('webhooks.answer.taken', 'Taken ({code})', { code });
  if (code >= 300 && code < 400) return t('webhooks.answer.moved', 'The address sends visitors to another one ({code}). Use that one instead', { code });
  if (code === 401 || code === 403) return t('webhooks.answer.refused', 'The program refused it ({code})', { code });
  if (code === 404) return t('webhooks.answer.notThere', 'There is nothing at that address ({code})', { code });
  if (code === 410) return t('webhooks.answer.gone', 'The program no longer takes anything ({code})', { code });
  if (code === 429) return t('webhooks.answer.tooMany', 'The program asked for fewer at a time ({code})', { code });
  if (code >= 500) return t('webhooks.answer.broken', 'The program had a problem of its own ({code})', { code });
  return t('webhooks.answer.other', 'The program didn’t take it ({code})', { code });
}

/** What to say when the server refused, in the reader's language; its own sentence is English only. */
export async function webhookRefusal(response: Response, fallback: string, t: TranslateFn): Promise<string> {
  if (response.status === 429) return t('webhooks.refused.tooMany', 'That is a lot of sends in a minute. Wait a little and try again.');
  let field: unknown = null;
  try {
    const body = (await response.json()) as { field?: unknown; details?: { field?: unknown } };
    field = body.details?.field ?? body.field;
  } catch {
    // no JSON body
  }
  switch (field) {
    case 'name':
      return t('webhooks.refused.name', 'Give the webhook a name of up to 120 characters.');
    case 'url':
      return t(
        'webhooks.refused.url',
        '{product} can’t send to that address. Give it in full, starting with https://, on the public internet, without a password or a # part.'
      );
    case 'events':
      return response.status === 403
        ? t('webhooks.refused.unseen', 'You can only choose things you can see yourself. Reload the page and choose again.')
        : t('webhooks.refused.events', 'Choose at least one thing to be told about.');
    default:
      return fallback;
  }
}
