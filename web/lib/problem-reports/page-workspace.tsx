'use client';

/**
 * The name of the workspace a public page belongs to, from the answer that
 * brought the page (WHIT-2180): whoever reports a problem there is told who
 * reads it. The address can't say: several workspaces may share one, and the
 * name on it is then the installation's.
 */

import { createContext, useContext, type ReactNode } from 'react';

const PageWorkspaceContext = createContext<string | null>(null);

export function PageWorkspaceProvider({ name, children }: { name: string | null | undefined; children: ReactNode }) {
  return <PageWorkspaceContext.Provider value={name?.trim() || null}>{children}</PageWorkspaceContext.Provider>;
}

/** Null where the page didn't say: then nobody is named. */
export function usePageWorkspace(): string | null {
  return useContext(PageWorkspaceContext);
}
