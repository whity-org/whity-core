'use client';

/**
 * Settings › Owners (WHIT-1170, WHIT-1171): who owns this workspace, and the
 * owners' actions. The same card is on My workspaces (WHIT-1365).
 */

import { AdminHeader } from '@/components/admin/admin-header';
import { WorkspaceOwners } from '@/components/workspaces/workspace-owners';
import { useTranslation } from '@whity/features/i18n';

export default function OwnersSettingsPage() {
  const t = useTranslation('admin');

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('owners.title', 'Owners')}
        description={t(
          'owners.description',
          'Owners look after the plan and payments, and decide who else owns this workspace. Every owner has the same say.',
        )}
      />
      <WorkspaceOwners />
    </div>
  );
}
