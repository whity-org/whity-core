'use client';

import { useCallback, useEffect, useState } from 'react';
import { isLastReportHandler } from '@/lib/last-report-handler';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet';
import { Button } from '@whity/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { Badge } from '@whity/ui/badge';
import { Skeleton } from '@whity/ui/skeleton';
import { Alert, AlertDescription } from '@whity/ui/alert';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@whity/ui/select';
import {
  IconEdit,
  IconPlus,
  IconTrash,
  IconUsers,
  IconX,
} from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import type { OU } from './types';
import type { OuAction } from './ou-view';
import { useStructureRefusal } from '@/components/use-structure-refusal';

/** A role as returned by GET /api/ous/{id}/roles and GET /api/roles. */
interface OuRole {
  id: number;
  name: string;
  description: string;
}

/** A member as returned by GET /api/ous/{id}/members (public user shape). */
interface OuMember {
  id: number;
  name: string;
  email: string;
  role: string;
  tenantId: number;
}

interface OuDetailDrawerProps {
  /** The selected OU (drawer is open when non-null), or null when closed. */
  ou: OU | null;
  /** Close the drawer (clears the selection on the page). */
  onClose: () => void;
  /** Bubble a structural action (edit / create-child / move / delete) to the page. */
  onAction: (action: OuAction, ou: OU) => void;
  /** Notify the page that the OU changed (e.g. a role was added/removed). */
  onChanged: () => void;
  /** Holds `ous:write`: add a unit, edit, and change which roles apply here. */
  canWrite: boolean;
  /** Holds `ous:delete`. */
  canDelete: boolean;
}

/**
 * `OuDetailDrawer` — the management "hub" for the selected OU.
 *
 * Owns its own roles/members fetch (re-fetched whenever the selected OU
 * changes). Shows the OU details with the structural actions (which it bubbles
 * up via `onAction`), a Roles section that lists and mutates the OU's role
 * assignments in place, and a read-only Members section.
 */
export function OuDetailDrawer({
  ou,
  onClose,
  onAction,
  onChanged,
  canWrite,
  canDelete,
}: OuDetailDrawerProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const refused = useStructureRefusal();

  const [roles, setRoles] = useState<OuRole[]>([]);
  const [members, setMembers] = useState<OuMember[]>([]);
  const [allRoles, setAllRoles] = useState<OuRole[]>([]);
  const [isLoading, setIsLoading] = useState(false);
  const [pendingRoleId, setPendingRoleId] = useState<string>('');
  const [isMutating, setIsMutating] = useState(false);

  const ouId = ou?.id ?? null;

  const loadDetail = useCallback(async () => {
    if (ouId === null) {
      return;
    }
    setIsLoading(true);
    setPendingRoleId('');
    try {
      const [rolesRes, membersRes, allRolesRes] = await Promise.all([
        api.GET('/api/v1/ous/{id}/roles', { params: { path: { id: ouId } } }),
        api.GET('/api/v1/ous/{id}/members', { params: { path: { id: ouId } } }),
        api.GET('/api/v1/roles'),
      ]);

      if (rolesRes.response.ok) {
        setRoles(((rolesRes.data as { data?: unknown[] } | undefined)?.data ?? []) as OuRole[]);
      }
      if (membersRes.response.ok) {
        setMembers(((membersRes.data as { data?: unknown[] } | undefined)?.data ?? []) as OuMember[]);
      }
      if (allRolesRes.response.ok) {
        setAllRoles(((allRolesRes.data as { data?: unknown[] } | undefined)?.data ?? []) as OuRole[]);
      }
    } catch {
      addToast(t('ous.detail.loadError', 'Failed to load OU details'), 'error');
    } finally {
      setIsLoading(false);
    }
  }, [ouId, addToast, t]);

  useEffect(() => {
    if (ouId !== null) {
      void (async () => {
        await loadDetail();
      })();
    }
  }, [ouId, loadDetail]);

  const assignedRoleIds = new Set(roles.map((r) => r.id));
  const assignableRoles = allRoles.filter((r) => !assignedRoleIds.has(r.id));

  const handleAssignRole = async () => {
    if (ouId === null || !pendingRoleId) {
      return;
    }
    setIsMutating(true);
    try {
      const { response: res, error: body } = await api.POST('/api/v1/ous/{id}/roles', {
        params: { path: { id: ouId } },
        body: { role_id: parseInt(pendingRoleId, 10) },
      });
      if (!res.ok) {
        throw new Error(refused(body, t('ous.detail.roles.assignError', 'Failed to assign role')));
      }
      addToast(t('ous.detail.roles.assignSuccess', 'Role assigned'), 'success');
      setPendingRoleId('');
      await loadDetail();
      onChanged();
    } catch (error) {
      addToast(
        error instanceof Error
          ? error.message
          : t('ous.detail.roles.assignError', 'Failed to assign role'),
        'error'
      );
    } finally {
      setIsMutating(false);
    }
  };

  const handleRemoveRole = async (roleId: number) => {
    if (ouId === null) {
      return;
    }
    setIsMutating(true);
    try {
      const { response: res, error: body } = await api.DELETE('/api/v1/ous/{ouId}/roles/{roleId}', {
        params: { path: { ouId, roleId } },
      });
      if (!res.ok) {
        throw new Error(
          isLastReportHandler(body)
            ? t('users.lastReportHandler', 'This would leave nobody to handle reported messages, and private chats are on. First let somebody else handle them.')
            : refused(body, t('ous.detail.roles.removeError', 'Failed to remove role'))
        );
      }
      addToast(t('ous.detail.roles.removeSuccess', 'Role removed'), 'success');
      await loadDetail();
      onChanged();
    } catch (error) {
      addToast(
        error instanceof Error
          ? error.message
          : t('ous.detail.roles.removeError', 'Failed to remove role'),
        'error'
      );
    } finally {
      setIsMutating(false);
    }
  };

  return (
    <Sheet open={ou !== null} onOpenChange={(open) => !open && onClose()}>
      <SheetContent aria-describedby={undefined}>
        {ou && (
          <>
            <SheetHeader>
              <SheetTitle>{ou.name}</SheetTitle>
              <SheetDescription>
                {ou.description ? ou.description : t('ous.detail.noDescription', 'No description.')}
              </SheetDescription>
            </SheetHeader>

            {/* Only people who may change units see the actions (the unit's own
                permissions, not the page's: a read-only viewer gets none). */}
            {(canWrite || canDelete) && (
              <div className="flex flex-wrap gap-2">
                {canWrite && (
                  <Button variant="outline" onClick={() => onAction('create-child', ou)}>
                    <IconPlus />
                    {t('ous.detail.action.addChild', 'Add a unit inside')}
                  </Button>
                )}
                {canWrite && (
                  <Button variant="outline" onClick={() => onAction('edit', ou)}>
                    <IconEdit />
                    {t('ous.detail.action.edit', 'Edit')}
                  </Button>
                )}
                {canDelete && (
                  <Button variant="outline" onClick={() => onAction('delete', ou)}>
                    <IconTrash />
                    {t('ous.detail.action.delete', 'Delete unit')}
                  </Button>
                )}
              </div>
            )}

            <Tabs defaultValue="members">
              <TabsList>
                <TabsTrigger value="members">{t('ous.detail.tab.members', 'Members')}</TabsTrigger>
                <TabsTrigger value="roles">{t('ous.detail.tab.roles', 'Roles here')}</TabsTrigger>
                <TabsTrigger value="details">{t('ous.detail.tab.details', 'Details')}</TabsTrigger>
              </TabsList>

              <TabsContent value="roles" className="mt-4">
            <section aria-labelledby="ou-roles-heading" className="space-y-2">
              <h3 id="ou-roles-heading" className="font-heading text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                {t('ous.detail.roles.heading', 'Roles')}
              </h3>

              {canWrite && (
              <div className="flex gap-2">
                <Select
                  value={pendingRoleId}
                  onValueChange={setPendingRoleId}
                  disabled={isMutating || assignableRoles.length === 0}
                >
                  <SelectTrigger
                    aria-label={t('ous.detail.roles.select', 'Select a role to assign')}
                    className="flex-1"
                  >
                    <SelectValue
                      placeholder={
                        assignableRoles.length === 0
                          ? t('ous.detail.roles.allAssigned', 'All roles assigned')
                          : t('ous.detail.roles.select', 'Select a role to assign')
                      }
                    />
                  </SelectTrigger>
                  <SelectContent>
                    {assignableRoles.map((role) => (
                      <SelectItem key={role.id} value={role.id.toString()}>
                        {role.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <Button
                  size="sm"
                  onClick={handleAssignRole}
                  disabled={isMutating || !pendingRoleId}
                >
                  {t('ous.detail.roles.assign', 'Assign')}
                </Button>
              </div>
              )}

              {isLoading ? (
                <Skeleton className="h-8 w-full" />
              ) : roles.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                  {t('ous.detail.roles.empty', 'No roles assigned to this OU.')}
                </p>
              ) : (
                <ul className="space-y-1">
                  {roles.map((role) => (
                    <li
                      key={role.id}
                      className="flex items-center justify-between gap-2 rounded-md border border-border bg-card px-2 py-1"
                    >
                      <div className="min-w-0">
                        <Badge variant="secondary">{role.name}</Badge>
                        {role.description && (
                          <span className="ms-2 truncate text-xs text-muted-foreground">
                            {role.description}
                          </span>
                        )}
                      </div>
                      {canWrite && (
                        <Button
                          variant="ghost"
                          size="icon-sm"
                          aria-label={t('ous.detail.roles.remove', 'Remove role {name}', {
                            name: role.name,
                          })}
                          disabled={isMutating}
                          onClick={() => handleRemoveRole(role.id)}
                        >
                          <IconX />
                        </Button>
                      )}
                    </li>
                  ))}
                </ul>
              )}
            </section>
              </TabsContent>

              <TabsContent value="members" className="mt-4">
            <section aria-labelledby="ou-members-heading" className="space-y-2">
              <h3 id="ou-members-heading" className="flex items-center gap-1.5 font-heading text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                <IconUsers className="size-3.5" />
                {t('ous.detail.members.heading', 'Members')}
              </h3>
              {isLoading ? (
                <Skeleton className="h-8 w-full" />
              ) : members.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                  {t('ous.detail.members.empty', 'No users are assigned to this OU.')}
                </p>
              ) : (
                <ul className="space-y-1">
                  {members.map((member) => (
                    <li
                      key={member.id}
                      className="flex items-center justify-between gap-2 rounded-md border border-border bg-card px-2 py-1"
                    >
                      <span className="min-w-0 truncate">{member.email}</span>
                      <Badge variant="outline">{member.role}</Badge>
                    </li>
                  ))}
                </ul>
              )}
              <Alert variant="info">
                <AlertDescription>
                  {t(
                    'ous.detail.members.note',
                    'Members are read-only here; assign users to an OU from user management.'
                  )}
                </AlertDescription>
              </Alert>
            </section>
              </TabsContent>

              <TabsContent value="details" className="mt-4">
                <dl className="space-y-3 text-sm">
                  <div>
                    <dt className="font-medium text-foreground">{t('ous.detail.details.name', 'Name')}</dt>
                    <dd className="text-muted-foreground">{ou.name}</dd>
                  </div>
                  <div>
                    <dt className="font-medium text-foreground">{t('ous.detail.details.code', 'Short code')}</dt>
                    <dd className="text-muted-foreground">{ou.slug}</dd>
                  </div>
                  <div>
                    <dt className="font-medium text-foreground">{t('ous.detail.details.description', 'Description')}</dt>
                    <dd className="text-muted-foreground">
                      {ou.description ? ou.description : t('ous.detail.noDescription', 'No description.')}
                    </dd>
                  </div>
                </dl>
              </TabsContent>
            </Tabs>
          </>
        )}
      </SheetContent>
    </Sheet>
  );
}
