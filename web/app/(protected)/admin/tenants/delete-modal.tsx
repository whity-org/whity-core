'use client';

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useTranslation } from '@whity/features/i18n';
import type { Tenant } from './page';

interface DeleteTenantModalProps {
  isOpen: boolean;
  onOpenChange: (open: boolean) => void;
  tenant: Tenant;
  onSuccess: () => void;
}

export function DeleteTenantModal({
  isOpen,
  onOpenChange,
  tenant,
  onSuccess,
}: DeleteTenantModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const [isDeleting, setIsDeleting] = useState(false);
  // Asked once it closes; asked again its days are over at once (WHIT-1368).
  const isClosing = tenant.closesAt !== null;

  const handleDelete = async () => {
    try {
      setIsDeleting(true);

      const { response, error } = await api.DELETE('/api/v1/tenants/{id}', {
        params: { path: { id: tenant.id } },
      });

      if (!response.ok) {
        const code = (error as { details?: { code?: string } } | undefined)?.details?.code;
        throw new Error(
          code === 'deletion_blocked'
            ? t('tenants.delete.blocked', 'Something has to end first: a payment, a refund, an invoice on its way, a renewal, or other workspaces selling on its platform.')
            : (error as { message?: string } | undefined)?.message || t('tenants.delete.error', 'Failed to delete tenant')
        );
      }

      addToast(
        isClosing
          ? t('tenants.delete.now', 'The workspace is being deleted.')
          : t('tenants.delete.closing', 'The workspace is closed. Everything in it is deleted in 14 days.'),
        'success'
      );
      onSuccess();
    } catch (error) {
      const message =
        error instanceof Error
          ? error.message
          : t('tenants.delete.error', 'Failed to delete tenant');
      addToast(message, 'error');
    } finally {
      setIsDeleting(false);
    }
  };

  // Tier 3: it cannot be undone, so the workspace's name has to be typed.
  return (
    <ConfirmAction
      open={isOpen}
      onOpenChange={onOpenChange}
      title={t('tenants.delete.confirmTitle', 'Delete {name}?', { name: tenant.name })}
      description={
        <>
          <span className="block">
            {isClosing
              ? t('tenants.delete.consequenceNow', 'It is closing already. Deleting it now ends its 14 days: everything in it is deleted within the hour, and nobody can bring it back.')
              : tenant.userCount === 0
              ? t('tenants.delete.consequence14', 'It closes at once, and everything in it is deleted after 14 days. Until then an owner can keep it, and you can delete it at once from here.')
              : tenant.userCount === 1
                ? t(
                    'tenants.delete.userCount.one',
                    'This tenant has 1 associated user. Deleting it may impact those users.'
                  )
                : t(
                    'tenants.delete.userCount.other',
                    'This tenant has {count} associated users. Deleting it may impact those users.',
                    { count: tenant.userCount }
                  )}
          </span>
          {!isClosing && tenant.userCount > 0 && (
            <span className="mt-2 block">
              {t('tenants.delete.peopleFirst', 'It can only be deleted once nobody is in it.')}
            </span>
          )}
        </>
      }
      confirmLabel={isDeleting ? t('tenants.delete.submitting', 'Deleting...') : t('tenants.delete.submit', 'Delete Tenant')}
      cancelLabel={t('tenants.delete.cancel', 'Cancel')}
      typeToConfirm={{
        value: tenant.name,
        label: t('tenants.delete.typeName', 'Type {name} to confirm', { name: tenant.name }),
      }}
      onConfirm={handleDelete}
    />
  );
}
