'use client';

import type { ReactNode } from 'react';
import Link from 'next/link';
import { TabsCard, TabsCardList, TabsContent, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';

/**
 * The two ways into the agents list (TplAgents): the agents this person uses,
 * and, for those who manage agents, every agent in the workspace. Two routes
 * stand in for the two tabs (owner answer Q6), so these are links. What the
 * route shows stands under them, in the same card (WHIT-2261).
 */
export function AgentsTabs({
  active,
  counts,
  children,
}: {
  active: 'mine' | 'everyone';
  counts?: { mine?: number; everyone?: number };
  children: ReactNode;
}) {
  const t = useTranslation('admin');
  const { hasPermission } = useCapabilities();
  const canManage = hasPermission('agents:manage');

  return (
    <TabsCard value={active}>
      <TabsCardList aria-label={t('agents.tabs.label', 'Agents')}>
        <TabsTrigger value="mine" asChild>
          <Link href="/admin/my-agents">
            {t('agents.tabs.mine', 'My agents')}
            {counts?.mine !== undefined && <span className="rounded-full bg-muted px-2 text-xs">{counts.mine}</span>}
          </Link>
        </TabsTrigger>
        {canManage && (
          <TabsTrigger value="everyone" asChild>
            <Link href="/admin/agents">
              {t('agents.tabs.everyone', 'Everyone’s agents')}
              {counts?.everyone !== undefined && <span className="rounded-full bg-muted px-2 text-xs">{counts.everyone}</span>}
            </Link>
          </TabsTrigger>
        )}
      </TabsCardList>
      <TabsContent value={active}>{children}</TabsContent>
    </TabsCard>
  );
}
