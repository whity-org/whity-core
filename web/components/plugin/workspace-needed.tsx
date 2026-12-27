'use client';

import { useEffect, useState, type ReactNode } from 'react';
import { WORKSPACE_NEEDED_EVENT } from '@/lib/api/client';
import { MY_WORKSPACES_HREF } from '@/lib/workspaces/my-workspaces';
import { AccessDenied } from '@/components/ui/access-denied';
import { IconBuilding } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';

/**
 * WHIT-1994: a plugin keeps its records in a workspace, and System has none.
 * When one of the screen's calls says so, the way to a workspace takes the
 * screen's place.
 */
export function WorkspaceNeeded({ children }: { children: ReactNode }) {
  const t = useTranslation('plugin');
  const [needed, setNeeded] = useState(false);

  useEffect(() => {
    const show = () => setNeeded(true);
    window.addEventListener(WORKSPACE_NEEDED_EVENT, show);
    return () => window.removeEventListener(WORKSPACE_NEEDED_EVENT, show);
  }, []);

  if (!needed) return children;

  return (
    <AccessDenied
      variant="maintenance"
      icon={<IconBuilding />}
      title={t('feature.workspaceNeeded.title', 'Open this in a workspace')}
      description={t(
        'feature.workspaceNeeded.description',
        'You are in System, which is only for running Whity. Open one of your workspaces, or make the first one, to use this.'
      )}
      primaryAction={{ label: t('feature.workspaceNeeded.action', 'My workspaces'), href: MY_WORKSPACES_HREF }}
    />
  );
}
