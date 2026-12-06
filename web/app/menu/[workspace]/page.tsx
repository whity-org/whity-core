'use client';

/**
 * A workspace's public menu (WHIT-1520, design section 45 §6.1). Outside
 * `(protected)`, like /book: no session. The workspace comes from its @handle
 * in the address; the server answers the same 404 for an unknown workspace,
 * one whose menu is off, and a host naming another workspace.
 */

import { use } from 'react';
import { PublicMenuScreen } from '@/components/catalogue/public-menu';

export default function PublicMenuPage({ params }: { params: Promise<{ workspace: string }> }) {
  const { workspace } = use(params);
  return <PublicMenuScreen key={workspace} workspace={workspace} />;
}
