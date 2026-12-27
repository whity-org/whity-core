'use client';

import { useParams } from 'next/navigation';
import type { ReactNode } from 'react';
import { WorkspaceNeeded } from '@/components/plugin/workspace-needed';

/** Around every page of a plugin's screen, its record pages included. */
export default function PluginFeatureLayout({ children }: { children: ReactNode }) {
  const { featureId } = useParams<{ featureId: string }>();
  return <WorkspaceNeeded key={featureId}>{children}</WorkspaceNeeded>;
}
