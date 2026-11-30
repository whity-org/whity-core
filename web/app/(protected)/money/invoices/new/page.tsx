'use client';

/**
 * /money/invoices/new (WHIT-1318, design section 32 §5.2): a new sales
 * invoice, saved as a draft that posts nothing and opened to check and
 * issue. `?customer=41` starts on one customer (from a contact's page).
 */

import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { InvoiceForm } from '@/components/money/invoice-form';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { INVOICES_WRITE, accountingApi, idempotencyKey } from '@/lib/accounting/api';
import { useState } from 'react';

export default function NewInvoicePage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const currency = useWorkspaceCurrency();
  const customer = Number(useSearchParams().get('customer') ?? '') || undefined;
  const { has, loading } = useCapabilities();
  // One key for this page: a second click after a lost answer returns the same draft.
  const [key] = useState(idempotencyKey);

  if (!loading && !has(INVOICES_WRITE)) {
    return <NoAccess area={t('money.invoice.writeArea', 'writing invoices')} permission={INVOICES_WRITE} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('money.title', 'Money'), href: '/money' },
              {
                label: t('money.tab.invoices', 'Invoices'),
                href: '/money/invoices',
              },
              { label: t('money.invoice.new', 'New invoice') },
            ]}
          />
        }
        title={t('money.invoice.new', 'New invoice')}
        description={t('money.invoice.newHint', 'It is saved as a draft for you to check and issue. A draft changes nothing in the books.')}
      />
      <InvoiceForm
        currency={currency}
        customerId={customer}
        saveLabel={t('money.form.saveDraft', 'Save draft')}
        onCancel={() => router.push('/money/invoices')}
        onSave={async (body) => {
          const invoice = await accountingApi.createInvoice({
            ...body,
            idempotency_key: key,
          });
          toast.addToast(t('money.invoice.saved', 'Draft saved.'), 'success');
          router.push(`/money/invoices/${invoice.id}`);
        }}
      />
    </div>
  );
}
