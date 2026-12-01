'use client';

/**
 * /sales (design section 42 §7.1, CR.18): Operations › Sales opens the first
 * tab this person may see: Pipeline (the board), then Quotes.
 */

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { NoAccess } from '@/components/no-access';
import { useFirstSalesTab } from '@/components/sales/sales-tabs';
import { useTranslation } from '@whity/features/i18n';

export default function SalesPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const { href, loading } = useFirstSalesTab();

  useEffect(() => {
    if (!loading && href !== null) router.replace(href);
  }, [loading, href, router]);

  if (!loading && href === null) {
    return <NoAccess area={t('sales.area', 'sales')} />;
  }

  return null;
}
