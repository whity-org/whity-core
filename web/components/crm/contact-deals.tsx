'use client';

/**
 * On a contact's page (design section 42 §7.6, CR.6): the people who work at a
 * company, and the deals of this contact (as the customer, the company or one
 * of the people on it), for people who may see deals. A section the reader
 * can't see is left out, not shown empty.
 */

import Link from 'next/link';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { DEALS_READ, crmApi } from '@/lib/crm/api';
import type { Contact } from '@/lib/contacts/api';
import { Money } from '@whity/ui/money/money';
import { useTranslation } from '@whity/features/i18n';
import { UserText } from '@/components/ui/user-text';
import { DealStatusBadge, useLocalName } from './deal-bits';
import { DealActivity } from './deal-activity';

export function CompanyPeople({ contact }: { contact: Contact }) {
  const t = useTranslation('admin');
  const people = contact.people ?? [];
  if (contact.kind !== 'company') return null;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="company-people">
      <h2 className="font-semibold">{t('contacts.people.title', 'People who work here')}</h2>
      {people.length === 0 ? (
        <p className="text-sm text-muted-foreground">
          {t('contacts.people.empty', 'Nobody yet. When you add or change a person, choose this company under Works at.')}
        </p>
      ) : (
        <ul className="divide-y divide-border">
          {people.map((p) => (
            <li key={p.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 py-2">
              <Link href={`/contacts/${p.id}`} className="text-primary underline-offset-4 hover:underline">
                <UserText>{p.name}</UserText>
              </Link>
              {p.job_title && <UserText className="text-sm text-muted-foreground">{p.job_title}</UserText>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

export function ContactDeals({ contactId }: { contactId: number }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const { has, loading } = useCapabilities();
  const canRead = !loading && has(DEALS_READ);
  const deals = useFetch(() => (canRead ? crmApi.deals({ contactId, limit: 20, sort: 'updated' }) : Promise.resolve(null)), [canRead, contactId]);
  if (!canRead || deals.error) return null;
  const rows = deals.data?.data ?? [];

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="contact-deals">
      <h2 className="font-semibold">{t('contacts.deals.title', 'Deals')}</h2>
      {deals.data !== null && rows.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('contacts.deals.empty', 'No deals with them yet.')}</p>
      ) : (
        <ul className="divide-y divide-border">
          {rows.map((d) => (
            <li key={d.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 py-2">
              <Link href={`/sales/deals/${d.id}`} className="text-primary underline-offset-4 hover:underline">
                <UserText>{d.title}</UserText>
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-sm">
                {d.status === 'open' ? <span className="text-muted-foreground">{name(d.stage_names, d.stage_name)}</span> : <DealStatusBadge status={d.status} />}
                <Money minor={d.value_minor} currency={d.currency} />
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

/** A contact's or company's activity (CR.22), for people who see deals. */
export function ContactActivityTimeline({ contactId }: { contactId: number }) {
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  if (loading || !has(DEALS_READ)) return null;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="contact-timeline">
      <h2 className="font-semibold">{t('contacts.timeline.title', 'Activity and notes')}</h2>
      <DealActivity subject="contact" id={contactId} canTaskaat={false} primary={false} />
    </section>
  );
}
