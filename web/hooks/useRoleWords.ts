'use client';

import { useCallback } from 'react';
import { roleLabel } from '@whity/features/roles/role-label';
import { useTranslation } from '@whity/features/i18n';
import { roleNames, type WorkspaceMembershipLike } from '@/lib/workspace-memberships';

/**
 * A role in the reader's words (WHIT-1365). The roles Whity makes itself, `admin`,
 * `user` and the books' `Accountant` (AccountingWorkspace), read in the person's own
 * language. Every other role is shown as it was named. For display only: what
 * is sent to the server stays the stored name.
 */
export function useRoleWords(): (name: string) => string {
  const t = useTranslation('common');
  return useCallback(
    (name: string) => {
      if (name === 'admin') return t('roles.builtIn.admin', 'Admin');
      if (name === 'user') return t('roles.builtIn.user', 'Member');
      if (name === 'Accountant') return t('roles.builtIn.accountant', 'Accountant');
      const label = roleLabel(name);
      return label.charAt(0).toUpperCase() + label.slice(1);
    },
    [t],
  );
}

/** Every role a person holds in one workspace, in words. A customer's stored role is a staff word; they are a customer. */
export function useMembershipRoles(): (membership: Pick<WorkspaceMembershipLike, 'role' | 'roles' | 'kind'>) => string[] {
  const t = useTranslation('common');
  const roleWords = useRoleWords();
  return useCallback(
    (membership) =>
      membership.kind === 'customer' ? [t('myWorkspaces.role.customer', 'Customer')] : roleNames(membership).map(roleWords),
    [t, roleWords],
  );
}
