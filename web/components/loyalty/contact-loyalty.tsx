'use client';

/**
 * On a contact's page (WHIT-1522): what they have in each loyalty programme,
 * for people who may see it. Left out when the workspace has no programme.
 */

import Link from 'next/link';
import { useLocalName } from '@/components/crm/deal-bits';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LOYALTY_READ, loyaltyApi } from '@/lib/loyalty/api';
import { useTranslation } from '@whity/features/i18n';
import { useCount } from './words';

export function ContactLoyalty({ contactId }: { contactId: number }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const count = useCount();
  const { has, loading } = useCapabilities();
  const canRead = !loading && has(LOYALTY_READ);
  const { data } = useFetch(() => (canRead ? loyaltyApi.contact(contactId) : Promise.resolve(null)), [canRead, contactId]);
  if (!data || data.programs.length === 0) return null;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="contact-loyalty">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="font-semibold">{t('loyalty.title', 'Loyalty')}</h2>
        <Link href={`/sales/loyalty/customers/${contactId}`} className="text-primary underline-offset-4 hover:underline">
          {t('loyalty.contact.open', 'Add or give a reward')}
        </Link>
      </div>
      <ul className="divide-y divide-border">
        {data.programs.map(({ program, account, rewards }) => {
          const ready = rewards.filter((r) => r.ready);
          return (
            <li key={program.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 py-2">
              <UserText>{name(program.names, program.name)}</UserText>
              <span className="text-sm">
                {account ? count(program.kind, account.balance) : <span className="text-muted-foreground">{t('loyalty.contact.notYet', 'Not collecting yet')}</span>}
                {ready.length > 0 && <span className="text-success-text"> · {t('loyalty.contact.ready', 'Ready: {reward}', { reward: name(ready[0].names, ready[0].name) })}</span>}
              </span>
            </li>
          );
        })}
      </ul>
    </section>
  );
}
