import { api } from '@/lib/api/client';

/**
 * The owner actions, on the workspace the person is in (Settings › Owners) or
 * on the one a My workspaces page names (WHIT-1365). The same handler answers
 * both; only the path says which workspace.
 */
export type OwnershipKind = 'transfer' | 'co_owner';

export function ownersApi(workspaceId?: number) {
  if (workspaceId === undefined) {
    return {
      list: () => api.GET('/api/v1/workspace/owners', { cache: 'no-store' }),
      checkOffer: (to: number, kind: OwnershipKind) =>
        api.POST('/api/v1/workspace/owners/offers/identity-check', { body: { to_profile_id: to, kind } }),
      offer: (to: number, kind: OwnershipKind, leaveAfter: boolean, code: string) =>
        api.POST('/api/v1/workspace/owners/offers', {
          body: { to_profile_id: to, kind, leave_after: leaveAfter, code },
        }),
      withdraw: (id: number) => api.DELETE('/api/v1/workspace/owners/offers/{id}', { params: { path: { id } } }),
      checkRemove: (profileId: number) =>
        api.POST('/api/v1/workspace/owners/{profileId}/identity-check', { params: { path: { profileId } } }),
      remove: (profileId: number, code: string) =>
        api.DELETE('/api/v1/workspace/owners/{profileId}', { params: { path: { profileId } }, body: { code } }),
    };
  }

  return {
    list: () =>
      api.GET('/api/v1/me/workspaces/{workspaceId}/owners', { params: { path: { workspaceId } }, cache: 'no-store' }),
    checkOffer: (to: number, kind: OwnershipKind) =>
      api.POST('/api/v1/me/workspaces/{workspaceId}/owners/offers/identity-check', {
        params: { path: { workspaceId } },
        body: { to_profile_id: to, kind },
      }),
    offer: (to: number, kind: OwnershipKind, leaveAfter: boolean, code: string) =>
      api.POST('/api/v1/me/workspaces/{workspaceId}/owners/offers', {
        params: { path: { workspaceId } },
        body: { to_profile_id: to, kind, leave_after: leaveAfter, code },
      }),
    withdraw: (id: number) =>
      api.DELETE('/api/v1/me/workspaces/{workspaceId}/owners/offers/{id}', { params: { path: { workspaceId, id } } }),
    checkRemove: (profileId: number) =>
      api.POST('/api/v1/me/workspaces/{workspaceId}/owners/{profileId}/identity-check', {
        params: { path: { workspaceId, profileId } },
      }),
    remove: (profileId: number, code: string) =>
      api.DELETE('/api/v1/me/workspaces/{workspaceId}/owners/{profileId}', {
        params: { path: { workspaceId, profileId } },
        body: { code },
      }),
  };
}
