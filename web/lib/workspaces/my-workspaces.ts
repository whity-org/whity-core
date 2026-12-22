'use client';

import { useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import type { components } from '@whity/api-client';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import { useCanOfferWorkspaceCreate, useWorkspaceCreateState } from '@/lib/use-workspace-create';

/** My workspaces (WHIT-1365, design section 36): what the pages and the menus read. */
export const MY_WORKSPACES_HREF = '/workspaces';

export type MyWorkspace = components['schemas']['MyWorkspace'];
export type MyWorkspaces = components['schemas']['MyWorkspacesResponse']['data'];
export type WaitingInvitation = components['schemas']['WaitingInvitation'];

/** The code of a refusal, wherever the page has to say why. */
export function refusalCode(error: unknown): string | undefined {
  return (error as { details?: { code?: string } } | undefined)?.details?.code;
}

export async function fetchMyWorkspaces(): Promise<MyWorkspaces> {
  const { data, response } = await api.GET('/api/v1/me/workspaces', { cache: 'no-store' });
  if (!response.ok || !data) throw new Error(`me/workspaces ${response.status}`);
  return data.data;
}

/** One of mine; null when it isn't mine or doesn't exist (the same answer). */
export async function fetchMyWorkspace(workspaceId: number): Promise<MyWorkspace | null> {
  const { data, response } = await api.GET('/api/v1/me/workspaces/{workspaceId}', {
    params: { path: { workspaceId } },
    cache: 'no-store',
  });
  if (response.status === 404) return null;
  if (!response.ok || !data) throw new Error(`me/workspaces/{id} ${response.status}`);
  return data.data;
}

const NEVER_HIDDEN = (): boolean => false;

/** Whether something waits for the person's answer, asked once and shared by the menus. */
let waiting: { profileId: number; answer: Promise<boolean> } | null = null;

export function forgetWaiting(): void {
  waiting = null;
}

function somethingWaits(profileId: number): Promise<boolean> {
  if (waiting === null || waiting.profileId !== profileId) {
    const answer = fetchMyWorkspaces().then(
      (mine) => mine.offers.length + mine.invitations.length > 0,
      () => {
        // A failed read isn't an answer; the next menu asks again.
        waiting = null;
        return false;
      },
    );
    waiting = { profileId, answer };
  }
  return waiting.answer;
}

/**
 * Show "Manage workspaces" at all: only to someone it's useful to. They have
 * more than one workspace, may create one, or something waits for their answer.
 * With one workspace and creation switched off nothing shows, not even to its
 * owner: Settings already has its name and its owners.
 *
 * A session confined to one workspace's own sign-in can't use these pages; the
 * create state is refused to it, so nothing shows until that has answered.
 */
export function useCanManageWorkspaces(): boolean {
  const { user, memberships } = useAuth();
  const { isHidden = NEVER_HIDDEN } = useNavigation();
  const createState = useWorkspaceCreateState();
  const canCreate = useCanOfferWorkspaceCreate();
  const profileId = user?.id;
  const [asked, setAsked] = useState<{ profileId: number; waits: boolean } | null>(null);

  const reachable = createState !== null && !isHidden(MY_WORKSPACES_HREF);
  // The System workspace is the installation's, not one of the person's own.
  const mine = memberships.filter((m) => m.tenant_id > 0);
  const useful = mine.length > 1 || canCreate;
  const ask = reachable && !useful && profileId !== undefined;

  useEffect(() => {
    if (!ask || profileId === undefined) return;
    let live = true;
    void somethingWaits(profileId).then((waits) => {
      if (live) setAsked({ profileId, waits });
    });
    return () => {
      live = false;
    };
  }, [ask, profileId]);

  return reachable && (useful || (asked !== null && asked.profileId === profileId && asked.waits));
}
