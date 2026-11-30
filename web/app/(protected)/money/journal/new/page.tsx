'use client';

/**
 * /money/journal/new (WHIT-1318, design section 32 §5.1): a manual entry,
 * saved as a draft that posts nothing, then opened to check and post.
 */

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { ManualEntryForm } from '@/components/money/manual-entry';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { ACCOUNTING_POST, accountingApi } from '@/lib/accounting/api';

export default function NewEntryPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const { has, loading } = useCapabilities();
  const allowed = !loading && has(ACCOUNTING_POST);
  const books = useFetch(() => (allowed ? accountingApi.books() : Promise.resolve(null)), [allowed]);

  if (!loading && !has(ACCOUNTING_POST)) {
    return <NoAccess area={t('money.journal.writeArea', 'writing entries')} permission={ACCOUNTING_POST} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('money.title', 'Money'), href: '/money' },
              { label: t('money.tab.journal', 'Journal'), href: '/money/journal' },
              { label: t('money.journal.new', 'New entry') },
            ]}
          />
        }
        title={t('money.journal.new', 'New entry')}
        description={t('money.journal.newHint', 'For adjustments the other screens don’t make. It is saved as a draft; posting it is the next step.')}
      />
      {books.data && (
        <ManualEntryForm
          currency={books.data.base_currency}
          saveLabel={t('money.form.saveDraft', 'Save draft')}
          onCancel={() => router.push('/money/journal')}
          onSave={async (body) => {
            const draft = await accountingApi.createManualEntry(body);
            toast.addToast(t('money.invoice.saved', 'Draft saved.'), 'success');
            router.push(`/money/journal/drafts/${draft.id}`);
          }}
        />
      )}
    </div>
  );
}
