'use client';

import { useCallback } from 'react';
import { roleLabel } from '@whity/features/roles/role-label';
import { useTranslation } from '@whity/features/i18n';

/**
 * A role in the reader's words (WHIT-1365). Whity's two built-in roles are
 * stored as `admin` and `user`; people read "Admin" and "Member" in their own
 * language. Every other role is shown as it was named. For display only: what
 * is sent to the server stays the stored name.
 */
export function useRoleWords(): (name: string) => string {
  const t = useTranslation('common');
  return useCallback(
    (name: string) => {
      if (name === 'admin') return t('roles.builtIn.admin', 'Admin');
      if (name === 'user') return t('roles.builtIn.user', 'Member');
      const label = roleLabel(name);
      return label.charAt(0).toUpperCase() + label.slice(1);
    },
    [t],
  );
}
