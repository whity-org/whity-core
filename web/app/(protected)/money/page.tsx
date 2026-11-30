'use client';

/**
 * /money (WHIT-1318, design section 32, `TplMoney`): Money in the sidebar.
 * Until the Overview arrives with phase A5 it opens the first Money tab the
 * person may see.
 */

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { NoAccess } from '@/components/no-access';
import { useFirstMoneyTab } from '@/components/money/money-tabs';
import { useTranslation } from '@whity/features/i18n';

export default function MoneyPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const { href, loading } = useFirstMoneyTab();

  useEffect(() => {
    if (href !== null) router.replace(href);
  }, [href, router]);

  if (!loading && href === null) {
    return <NoAccess area={t('money.area', 'money')} />;
  }
  return null;
}
