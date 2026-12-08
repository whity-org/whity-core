'use client';

/**
 * /sales/settings/catalog/import (WHIT-1476, design section 44 §4.2): options
 * of the proposal catalog from a spreadsheet, on the shared import screen.
 */

import Link from 'next/link';
import { useTranslation } from '@whity/features/i18n';
import { ImportScreen } from '@/components/import/import-screen';

export default function ProposalImportPage() {
  const t = useTranslation('admin');
  return (
    <ImportScreen
      area="proposals"
      breadcrumb={
        <Link href="/sales/settings/catalog" className="hover:underline">
          {t('sales.settings.catalog', 'Proposal catalog')}
        </Link>
      }
    />
  );
}
