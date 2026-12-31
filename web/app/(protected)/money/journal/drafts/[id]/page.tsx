'use client';

/**
 * /money/journal/drafts/[id] (WHIT-1318, design section 32 §5.1): a manual
 * entry. While a draft it changes in place; Post is the main button and asks
 * first, because a posted entry never changes (it is reversed instead).
 * Once posted it opens its entry in the journal.
 */

import { use, useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { ManualEntryForm } from '@/components/money/manual-entry';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { moneyText } from '@whity/ui/money/currency';
import { useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_POST, ACCOUNTING_READ, accountingApi } from '@/lib/accounting/api';

export default function DraftEntryPage({ params }: { params: Promise<{ id: string }> }) {
  const accountingErrorText = useAccountingErrorText();
  const { id } = use(params);
  const draftId = Number(id);
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const { has, loading: accessLoading } = useCapabilities();
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const { data: draft, error, forbidden, refetch } = useFetch(() => (allowed ? accountingApi.manualEntry(draftId) : Promise.resolve(null)), [allowed, draftId]);
  const [confirm, setConfirm] = useState<'post' | 'cancel' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  // A posted entry lives in the journal: open it there.
  useEffect(() => {
    if (draft?.status === 'posted' && draft.entry_id) router.replace(`/money/journal/${draft.entry_id}`);
  }, [draft, router]);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.journal.area', 'the journal')} permission={ACCOUNTING_READ} />;
  }
  const crumbs = (
    <Breadcrumb
      linkComponent={Link}
      items={[
        { label: t('money.title', 'Money'), href: '/money' },
        { label: t('money.tab.journal', 'Journal'), href: '/money/journal' },
        { label: t('money.journal.draft', 'Draft entry') },
      ]}
    />
  );
  if (error) {
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs} title={t('money.journal.draft', 'Draft entry')} />
        <LoadProblem forbidden={forbidden} message={t('money.error.entry', 'The entry could not be loaded.')} onRetry={refetch} area={t('money.journal.area', 'the journal')} />
      </div>
    );
  }
  if (!draft || draft.status === 'posted') return null;

  const canPost = has(ACCOUNTING_POST) && draft.status === 'draft';
  const act = async (work: () => Promise<unknown>, done: string) => {
    setProblem(null);
    try {
      await work();
      toast.addToast(done, 'success');
      refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setConfirm(null);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs}
        title={draft.memo || t('money.journal.draft', 'Draft entry')}
        description={t('money.journal.draftHint', 'A draft changes nothing in the books until it is posted.')}
        action={
          canPost ? (
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => setConfirm('cancel')} data-testid="draft-cancel">
                {t('money.invoice.cancelDraft', 'Cancel draft')}
              </Button>
              <Button onClick={() => setConfirm('post')} disabled={!draft.balanced} data-testid="draft-post">
                {t('money.bill.post', 'Post')}
              </Button>
            </div>
          ) : (
            <Badge variant="outline">{draft.status === 'cancelled' ? t('money.invoice.status.cancelled', 'Cancelled') : t('money.invoice.status.draft', 'Draft')}</Badge>
          )
        }
      />
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {canPost ? (
        <ManualEntryForm
          key={draft.updated_at ?? draft.id}
          entry={draft}
          currency={draft.currency}
          saveLabel={t('money.form.save', 'Save changes')}
          saveVariant="outline"
          onCancel={() => router.push('/money/journal')}
          onSave={async (body) => {
            await accountingApi.updateManualEntry(draft.id, body);
            toast.addToast(t('money.invoice.saved', 'Draft saved.'), 'success');
            refetch();
          }}
        />
      ) : (
        <p className="text-sm text-muted-foreground">{t('money.journal.readOnly', 'Only people who may post entries can change it.')}</p>
      )}

      <ConfirmAction
        open={confirm === 'post'}
        onOpenChange={(open) => setConfirm(open ? 'post' : null)}
        title={t('money.journal.postTitle', 'Post this entry?')}
        description={t('money.journal.postBody', 'It goes into the books for {total}. After this it can’t be changed, only reversed.', {
          total: moneyText(draft.debit_minor, draft.currency),
        })}
        confirmLabel={t('money.bill.post', 'Post')}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant="default"
        onConfirm={() => act(() => accountingApi.postManualEntry(draft.id), t('money.journal.posted', 'Posted.'))}
      />
      <ConfirmAction
        open={confirm === 'cancel'}
        onOpenChange={(open) => setConfirm(open ? 'cancel' : null)}
        title={t('money.invoice.cancelTitle', 'Cancel this draft?')}
        description={t('money.journal.cancelBody', 'It was never in the books, so nothing changes there.')}
        confirmLabel={t('money.invoice.cancelDraft', 'Cancel draft')}
        cancelLabel={t('money.invoice.keep', 'Keep it')}
        onConfirm={() => act(() => accountingApi.cancelManualEntry(draft.id), t('money.invoice.cancelled', 'Draft cancelled.'))}
      />
    </div>
  );
}
