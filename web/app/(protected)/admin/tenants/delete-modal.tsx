'use client';

/**
 * The operator's Delete on a workspace (WHIT-1368): its name typed, then
 * "Confirm it's you". Asked once it closes for 14 days; asked again while it is
 * closing, its days are over. Always on the page, because signing in again at a
 * provider leaves the page and comes back.
 */

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useTranslation } from '@whity/features/i18n';
import type { Tenant } from './page';

interface DeleteTenantModalProps {
  /** The one being asked about, or null. */
  tenant: Tenant | null;
  onClose: () => void;
  onSuccess: () => void;
}

/** Kept while the operator signs in again. */
interface Pending {
  action: 'delete-tenant';
  id: number;
  isClosing: boolean;
  check: IdentityCheck;
}

export function DeleteTenantModal({ tenant, onClose, onSuccess }: DeleteTenantModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const checkProblem = useIdentityCheckProblem();
  const [isBusy, setIsBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(setPending, (kept) => kept.action === 'delete-tenant');
  // Asked once it closes; asked again its days are over at once (WHIT-1368).
  const isClosing = tenant !== null && tenant.closesAt !== null;

  const refused = (problem: unknown) => {
    const body = problem as { details?: { code?: string } } | null | undefined;
    addToast(
      body?.details?.code === 'deletion_blocked'
        ? t('tenants.delete.blocked', 'Something has to end first: a payment, a refund, an invoice on its way, a renewal, or other workspaces selling on its platform.')
        : body?.details?.code === 'billing_off'
          ? t('tenants.delete.billingOff', 'It has a subscription, and no payment plugin is on that could stop it. Turn the payment plugin on, or open the workspace and see Plan and billing.')
          : (checkProblem(problem) ?? t('tenants.delete.error', 'Failed to delete tenant')),
      'error',
    );
  };

  const ask = async () => {
    if (tenant === null) return;
    let problem: unknown = null;
    const started = await startIdentityCheck(async () => {
      const answer = await api.POST('/api/v1/tenants/{id}/deletion/identity-check', { params: { path: { id: tenant.id } } });
      problem = answer.error;
      return answer;
    });
    if ('error' in started) {
      refused(problem);
      return;
    }
    setPending({ action: 'delete-tenant', id: tenant.id, isClosing, check: started.check });
  };

  const confirm = async (code: string) => {
    if (pending === null) return;
    setIsBusy(true);
    setCodeError(null);
    try {
      const { response, error } = await api.DELETE('/api/v1/tenants/{id}', {
        params: { path: { id: pending.id } },
        body: { code },
      });
      if (response.ok) {
        setPending(null);
        addToast(
          pending.isClosing
            ? t('tenants.delete.now', 'The workspace is being deleted.')
            : t('tenants.delete.closing', 'The workspace is closed. Everything in it is deleted in 14 days.'),
          'success',
        );
        onSuccess();
      } else if (isIdentityCheckFailure(error)) {
        setCodeError(t('tenants.delete.wrongCode', 'That code is not right or has expired.'));
      } else {
        setPending(null);
        refused(error);
      }
    } catch {
      setPending(null);
      refused(null);
    } finally {
      setIsBusy(false);
    }
  };

  // Tier 3: it cannot be undone, so the workspace's name has to be typed.
  return (
    <>
      {tenant !== null && (
        <ConfirmAction
          open
          onOpenChange={(open) => !open && onClose()}
          title={t('tenants.delete.confirmTitle', 'Delete {name}?', { name: tenant.name })}
          description={
            <>
              <span className="block">
                {isClosing
                  ? t('tenants.delete.consequenceNow', 'It is closing already. Deleting it now ends its 14 days: everything in it is deleted within the hour, and nobody can bring it back.')
                  : tenant.userCount === 0
                    ? t('tenants.delete.consequence14', 'It closes at once, and everything in it is deleted after 14 days. Until then an owner can keep it, and you can delete it at once from here.')
                    : tenant.userCount === 1
                      ? t('tenants.delete.userCount.one', '1 person is still in it.')
                      : t('tenants.delete.userCount.other', 'People still in it: {count}.', {
                          count: tenant.userCount,
                        })}
              </span>
              {!isClosing && tenant.userCount > 0 && (
                <span className="mt-2 block">
                  {t('tenants.delete.peopleFirst', 'It can only be deleted once nobody is in it.')}
                </span>
              )}
            </>
          }
          confirmLabel={t('tenants.delete.submit', 'Delete workspace')}
          cancelLabel={t('tenants.delete.cancel', 'Cancel')}
          typeToConfirm={{
            value: tenant.name,
            label: t('tenants.delete.typeName', 'Type {name} to confirm', { name: tenant.name }),
          }}
          onConfirm={ask}
        />
      )}
      <ConfirmItsYouDialog
        check={pending?.check ?? null}
        busy={isBusy}
        error={codeError}
        resume={pending}
        signInOutcome={signInOutcome}
        onCancel={() => {
          setPending(null);
          setCodeError(null);
        }}
        onClearError={() => setCodeError(null)}
        onConfirm={(code) => void confirm(code)}
      />
    </>
  );
}
