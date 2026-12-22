'use client';

/**
 * The operator's Delete on a workspace (WHIT-1368): its name typed, then
 * "Confirm it's you". Always on the page, because signing in again at a provider
 * leaves the page and comes back.
 */

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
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
  check: IdentityCheck;
}

export function DeleteTenantModal({ tenant, onClose, onSuccess }: DeleteTenantModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const [isBusy, setIsBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(setPending, (kept) => kept.action === 'delete-tenant');

  const refused = (problem: unknown) => {
    addToast((problem as { error?: string } | null | undefined)?.error || t('tenants.delete.error', 'Failed to delete tenant'), 'error');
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
    setPending({ action: 'delete-tenant', id: tenant.id, check: started.check });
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
        addToast(t('tenants.delete.success', 'Tenant deleted successfully'), 'success');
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
                {tenant.userCount === 0
                  ? t('tenants.delete.consequenceEmpty', 'The workspace and its data will be removed. This cannot be undone.')
                  : tenant.userCount === 1
                    ? t('tenants.delete.userCount.one', 'This tenant has 1 associated user. Deleting it may impact those users.')
                    : t('tenants.delete.userCount.other', 'This tenant has {count} associated users. Deleting it may impact those users.', {
                        count: tenant.userCount,
                      })}
              </span>
              {tenant.userCount > 0 && (
                <span className="mt-2 block">
                  {t('tenants.delete.consequence', 'The workspace and its data will be removed. This cannot be undone.')}
                </span>
              )}
            </>
          }
          confirmLabel={t('tenants.delete.submit', 'Delete Tenant')}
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
