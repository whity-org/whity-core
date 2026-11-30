'use client';

/**
 * /money/bills/new (WHIT-1318, design section 32 §5.3): a supplier's bill,
 * entered as it arrived with their own number, saved as a draft that posts
 * nothing. `?supplier=12` starts on one supplier (from a contact's page).
 */

import { useState } from 'react';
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
import { BILLS_WRITE, accountingApi, idempotencyKey } from '@/lib/accounting/api';

export default function NewBillPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const currency = useWorkspaceCurrency();
  const supplier = Number(useSearchParams().get('supplier') ?? '') || undefined;
  const { has, loading } = useCapabilities();
  // One key for this page: a second click after a lost answer returns the same draft.
  const [key] = useState(idempotencyKey);

  if (!loading && !has(BILLS_WRITE)) {
    return <NoAccess area={t('money.bill.writeArea', 'entering bills')} permission={BILLS_WRITE} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('money.title', 'Money'), href: '/money' },
              { label: t('money.tab.bills', 'Bills'), href: '/money/bills' },
              { label: t('money.bill.new', 'New bill') },
            ]}
          />
        }
        title={t('money.bill.new', 'New bill')}
        description={t('money.bill.newHint', 'Enter it as the supplier sent it. It is saved as a draft that changes nothing in the books until you post it.')}
      />
      <InvoiceForm
        side="purchase"
        currency={currency}
        customerId={supplier}
        saveLabel={t('money.form.saveDraft', 'Save draft')}
        onCancel={() => router.push('/money/bills')}
        onSave={async (body) => {
          const bill = await accountingApi.createBill({ ...body, idempotency_key: key });
          toast.addToast(t('money.invoice.saved', 'Draft saved.'), 'success');
          router.push(`/money/bills/${bill.id}`);
        }}
      />
    </div>
  );
}
