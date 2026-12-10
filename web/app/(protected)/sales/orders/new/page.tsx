'use client';

/**
 * /sales/orders/new (WHIT-1584): a sales order taken directly, without a
 * quote. `?customer=41` starts on one customer; `?deal=42` puts the order on
 * that deal. An accepted quote becomes an order from the quote's own page.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { OrderForm } from '@/components/sales/order-form';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { SALES_ORDERS_WRITE, onceKey, salesOrdersApi } from '@/lib/sales/api';

export default function NewSalesOrderPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const currency = useWorkspaceCurrency();
  const params = useSearchParams();
  const customer = Number(params.get('customer') ?? '') || undefined;
  const deal = Number(params.get('deal') ?? '') || undefined;
  const { has, loading } = useCapabilities();
  // One key for this form: saving again after a lost answer finds the first order, not a second.
  const [key] = useState(onceKey);

  if (!loading && !has(SALES_ORDERS_WRITE)) {
    return <NoAccess area={t('sales.order.writeArea', 'taking sales orders')} permission={SALES_ORDERS_WRITE} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('sales.tab.orders', 'Sales orders'), href: '/sales/orders' },
              { label: t('sales.order.new', 'New sales order') },
            ]}
          />
        }
        title={t('sales.order.new', 'New sales order')}
        description={t('sales.order.newHint', 'What the customer ordered. Goods are held at the place it ships from until they are delivered.')}
      />
      <OrderForm
        currency={currency}
        customerId={customer}
        dealId={deal}
        saveLabel={t('sales.order.save', 'Save order')}
        onCancel={() => router.push(deal !== undefined ? `/sales/deals/${deal}` : '/sales/orders')}
        onSave={async (body) => {
          const order = await salesOrdersApi.create(body, key);
          toast.addToast(t('sales.order.saved', 'Sales order saved.'), 'success');
          router.push(`/sales/orders/${order.id}`);
        }}
      />
    </div>
  );
}
