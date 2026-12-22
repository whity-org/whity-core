'use client';

import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { useNavigation } from '@/lib/navigation-context';
import { useToast } from '@/lib/toast-context';
import { useSwitchRefusalMessage } from '@/lib/workspace-switch';
import { roleNames } from '@/lib/workspace-memberships';
import type { MyWorkspace } from '@/lib/workspaces/my-workspaces';
import { useRoleWords } from '@/hooks/useRoleWords';
import { useRoleSummaryLabels } from '@/hooks/useRoleSummaryLabels';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { localizedText } from '@whity/ui/localized-text';
import { RoleSummary } from '@whity/ui/role-summary';
import { useRouter } from 'next/navigation';
import { useState } from 'react';

/** A workspace's name in the reader's language, else its original one (WHIT-973). */
export function useWorkspaceName(): (workspace: Pick<MyWorkspace, 'name' | 'names' | 'name_language'>) => string {
  const language = useLanguageCode();
  return (workspace) => localizedText(workspace.names, language, workspace.name_language, workspace.name);
}

/** `@handle`, always left to right. */
export function Handle({ handle }: { handle: string | null }) {
  if (handle === null) return null;
  return (
    <bdi dir="ltr" className="break-all">
      @{handle}
    </bdi>
  );
}

/** "Owner with Amro Saleh", "Admin +1 more", "Customer". */
export function MyRole({ workspace }: { workspace: MyWorkspace }) {
  const t = useTranslation('common');
  const { user } = useAuth();
  const labels = useRoleSummaryLabels();
  const roleWords = useRoleWords();

  if (workspace.is_owner) {
    const others = workspace.owners.filter((o) => o.profile_id !== user?.id).map((o) => o.name);
    return (
      <span>
        {others.length > 0
          ? t('myWorkspaces.role.ownerWith', 'Owner with {names}', { names: others.join(labels.separator ?? ', ') })
          : t('myWorkspaces.role.owner', 'Owner')}
      </span>
    );
  }
  if (workspace.kind === 'customer') return <span>{t('myWorkspaces.role.customer', 'Customer')}</span>;
  return (
    <RoleSummary
      roles={roleNames(workspace).map(roleWords)}
      labels={labels}
      interactive
    />
  );
}

/** The plan in plain words; null when nothing is billed there. */
export function usePlanText(): (plan: MyWorkspace['plan']) => string | null {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  return (plan) => {
    if (plan === null) return null;
    if (plan.state === 'read_only') return t('myWorkspaces.plan.readOnly', 'Read-only until paid');
    if (plan.state === 'trial') {
      const date = dates.date(plan.trial_ends_at);
      return date
        ? t('myWorkspaces.plan.trialEnds', '{plan} trial, ends {date}', { plan: plan.name, date })
        : t('myWorkspaces.plan.trial', '{plan} trial', { plan: plan.name });
    }
    return plan.name;
  };
}

/** Switch into a workspace and go to a page there; a refusal is said in plain words. */
export function useOpenWorkspace(): { open: (workspaceId: number, href?: string) => Promise<void>; opening: number | null } {
  const { user, switchTenant } = useAuth();
  const { refresh: refreshNav } = useNavigation();
  const { addToast } = useToast();
  const refusal = useSwitchRefusalMessage();
  const homePath = useHomePath();
  const router = useRouter();
  const [opening, setOpening] = useState<number | null>(null);

  const open = async (workspaceId: number, href: string = homePath) => {
    if (opening !== null) return;
    if (user?.tenant_id !== workspaceId) {
      setOpening(workspaceId);
      try {
        await switchTenant(workspaceId, { land: false });
      } catch (err) {
        addToast(refusal(err), 'error');
        setOpening(null);
        return;
      }
      // The switch happened; a menu that fails to reload is not a refusal.
      await refreshNav().catch(() => undefined);
      setOpening(null);
    }
    router.push(href);
  };

  return { open, opening };
}
