'use client';

/**
 * Small pieces the deal screens share (design section 42 §7, CR.19-CR.21):
 * the status badge in plain words, a stage or pipeline name in the reader's
 * language, the people who can own a deal, and the chance as a percentage.
 */

import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { localizedText } from '@whity/ui/localized-text';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import type { DealStatus, LeadStatus } from '@/lib/crm/api';

export function useDealStatusLabel(): (status: DealStatus) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'won':
        return t('deals.status.won', 'Won');
      case 'lost':
        return t('deals.status.lost', 'Lost');
      default:
        return t('deals.status.open', 'Open');
    }
  };
}

export function DealStatusBadge({ status }: { status: DealStatus }) {
  const label = useDealStatusLabel()(status);
  return (
    <Badge variant={status === 'won' ? 'success' : status === 'lost' ? 'destructive' : 'outline'} data-testid="deal-status">
      {label}
    </Badge>
  );
}

/** A stage's, pipeline's or reason's name in the reader's language. */
export function useLocalName(): (names: Record<string, string> | readonly unknown[] | null | undefined, fallback?: string) => string {
  const language = useLanguageCode();
  return (names, fallback = '') => localizedText(names as Record<string, string> | null | undefined, language, null, fallback);
}

export interface DealPerson {
  id: number;
  display_name: string;
}

/** The workspace's staff, for choosing an owner; anyone who reads deals may list them. */
export function useDealPeople() {
  return useFetch(async () => {
    const result = await api.GET('/api/v1/crm/people');
    if (!result.response.ok) return [] as DealPerson[];
    return (result.data as { data: DealPerson[] }).data;
  }, []);
}

/** An owner as their avatar and name, or "No owner". */
export function DealOwner({ name, personId, size = 24 }: { name: string | null | undefined; personId: number | string | null | undefined; size?: number }) {
  const t = useTranslation('admin');
  if (!name) {
    return <span className="text-muted-foreground">{t('deals.noOwner', 'No owner')}</span>;
  }
  return (
    <span className="inline-flex items-center gap-2">
      <Avatar name={name} personId={personId} size={size} />
      <span>{name}</span>
    </span>
  );
}

/** A whole percentage, Western digits, left to right in both languages. */
export function Percent({ value }: { value: number }) {
  return (
    <bdi dir="ltr" className="font-mono tabular-nums">
      {value}%
    </bdi>
  );
}

export { isoDay, today } from '@/lib/accounting/api';

export function useLeadStatusLabel(): (status: LeadStatus) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'contacted':
        return t('leads.status.contacted', 'Contacted');
      case 'converted':
        return t('leads.status.converted', 'Converted');
      case 'disqualified':
        return t('leads.status.disqualified', 'Not a fit');
      default:
        return t('leads.status.new', 'New');
    }
  };
}

export function LeadStatusBadge({ status }: { status: LeadStatus }) {
  const label = useLeadStatusLabel()(status);
  return (
    <Badge variant={status === 'converted' ? 'success' : status === 'disqualified' ? 'secondary' : status === 'new' ? 'default' : 'outline'} data-testid="lead-status">
      {label}
    </Badge>
  );
}

/** Where a lead or deal came from, in plain words. */
export function useSourceLabel(): (source: string) => string {
  const t = useTranslation('admin');
  return (source) => {
    const labels: Record<string, string> = {
      manual: t('deals.source.manual', 'Added by hand'),
      lead: t('deals.source.lead', 'From a lead'),
      form: t('deals.source.form', 'From a form'),
      chat: t('deals.source.chat', 'From a chat'),
      import: t('deals.source.import', 'Imported'),
      agent: t('deals.source.agent', 'Suggested by an agent'),
    };
    return labels[source] ?? source;
  };
}
