'use client';

import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { AreaError } from '@whity/ui/page-states';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { AsksFirst, StopAskingFirst, useAskFirst } from './ask-first';

/** One app of `GET /api/v1/mcp/apps` and `/api/v1/admin/mcp/apps` (ConnectedAppsApiHandler). */
interface SignedInApp {
  id: number;
  name: string;
  personId: number;
  lastUsedAt: string;
  revokedAt: string | null;
  revokedBy: 'owner' | 'admin' | null;
  /** An app that uses a key; it is in the list of keys. */
  isKey: boolean;
  /** Whether the reader may let it in again from this list. */
  canAllow: boolean;
  /** Whether it asks before it changes anything (WHIT-1892). Null for an agent, which follows its grant. */
  asksFirst?: boolean | null;
}

/**
 * The apps that signed in with a person's account (WHIT-2047): remove one's
 * access, and let a removed one in again. Nothing is shown when there are none.
 */
export function SignedInApps({
  view,
  whoFor,
  onCount,
  userId,
  required,
}: {
  view: 'mine' | 'everyone';
  whoFor: (personId: number) => string;
  /** Told how many there are, so the page doesn't say none are connected. */
  onCount: (count: number) => void;
  /** The reader, who alone chooses whether their own apps ask first. */
  userId: number | null;
  /** Whether the workspace makes every AI app ask first. */
  required: boolean;
}) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const [removing, setRemoving] = useState<SignedInApp | null>(null);
  const [allowing, setAllowing] = useState<number | null>(null);
  const saveAskFirst = useAskFirst();
  /** The app about to stop asking first, once the person confirms. */
  const [loosening, setLoosening] = useState<SignedInApp | null>(null);
  const base = view === 'mine' ? '/api/v1/mcp/apps' : '/api/v1/admin/mcp/apps';

  const { data, error, refetch } = useFetch(async () => {
    const response = await apiFetch(base);
    if (!response.ok) throw new Error(t('aiPrincipals.signedIn.error', 'The apps that signed in could not be loaded.'));
    const apps = (((await response.json()) as { apps?: SignedInApp[] }).apps ?? []).filter((app) => !app.isKey);
    onCount(apps.length);
    return apps;
  }, [base]);

  const change = async (request: Promise<Response>, done: string): Promise<void> => {
    try {
      const response = await request;
      if (!response.ok) throw new Error();
      addToast(done, 'success');
    } catch {
      addToast(t('aiPrincipals.signedIn.failed', 'That did not work. Try again.'), 'error');
    }
    await refetch();
  };

  const allow = async (app: SignedInApp): Promise<void> => {
    setAllowing(app.id);
    await change(
      apiFetch(`${base}/${app.id}/allow`, { method: 'POST' }),
      t('aiPrincipals.signedIn.allowed', '{name} has access again', { name: app.name })
    );
    setAllowing(null);
  };

  const access = (app: SignedInApp): string => {
    if (app.revokedAt === null) return t('aiPrincipals.signedIn.has', 'Has access');
    if (app.canAllow) return t('aiPrincipals.signedIn.removed', 'Removed');
    return app.revokedBy === 'admin'
      ? t('aiPrincipals.signedIn.removedByAdmin', 'Removed by an administrator. Ask them to allow it again.')
      : t('aiPrincipals.signedIn.removedByPerson', 'Removed. Only the person who uses it can allow it again.');
  };

  const isMine = (app: SignedInApp): boolean => userId !== null && app.personId === userId;
  const askPath = (app: SignedInApp): string => `/api/v1/mcp/apps/${app.id}`;

  if (error !== null) return <AreaError message={error} retryLabel={t('agents.retry', 'Try again')} onRetry={refetch} />;
  if (data === null || data.length === 0) return null;

  const columns: DataTableColumn<SignedInApp>[] = [
    { accessorKey: 'name', header: t('aiPrincipals.table.app', 'App'), enableSorting: true },
    ...(view === 'everyone'
      ? [{ id: 'for', header: t('aiPrincipals.table.for', 'For'), cell: (app: SignedInApp) => whoFor(app.personId) }]
      : []),
    {
      id: 'access',
      header: t('aiPrincipals.signedIn.access', 'Access'),
      cell: (app: SignedInApp) => <span className="text-sm">{access(app)}</span>,
    },
    {
      id: 'asksFirst',
      header: t('aiPrincipals.table.changes', 'Changes'),
      cell: (app: SignedInApp) =>
        app.revokedAt === null ? (
          <AsksFirst
            asksFirst={app.asksFirst}
            required={required}
            onAskFirst={isMine(app) ? async () => void ((await saveAskFirst(app.name, askPath(app), true)) && (await refetch())) : undefined}
          />
        ) : null,
    },
    ...dates.dateColumns<SignedInApp>([
      { id: 'lastUsedAt', header: t('aiPrincipals.table.lastUsed', 'Last used'), value: (app) => app.lastUsedAt, withTime: true },
    ]),
  ];

  return (
    <section className="space-y-3 in-data-[slot=tabs-card]:border-t in-data-[slot=tabs-card]:border-border in-data-[slot=tabs-card]:pt-4 in-data-[slot=tabs-card]:first:border-t-0" aria-labelledby="signed-in-apps-title">
      <div className="in-data-[slot=tabs-card]:px-4">
        <h2 id="signed-in-apps-title" className="text-lg font-semibold">
          {t('aiPrincipals.signedIn.title', 'Apps that signed in')}
        </h2>
        <p className="text-sm text-muted-foreground">
          {t('aiPrincipals.signedIn.description', 'Each works with one person’s account. A removed app stays out until it is allowed again.')}
        </p>
      </div>
      <DataTable
        columns={columns}
        data={data}
        getRowId={(app) => String(app.id)}
        pagination={{ pageSize: 10 }}
        rowActions={(app) => {
          if (app.revokedAt === null) {
            return (
              <span className="flex flex-wrap items-center justify-end gap-2">
                {isMine(app) && app.asksFirst === true && !required && (
                  <Button variant="ghost" size="sm" onClick={() => setLoosening(app)}>
                    {t('aiPrincipals.action.dontAsk', 'Stop asking me first')}
                  </Button>
                )}
                <Button variant="outline" size="sm" onClick={() => setRemoving(app)}>
                  {t('aiPrincipals.signedIn.remove', 'Remove access')}
                </Button>
              </span>
            );
          }
          return app.canAllow ? (
            <Button variant="outline" size="sm" disabled={allowing === app.id} onClick={() => void allow(app)}>
              {t('aiPrincipals.signedIn.allow', 'Allow again')}
            </Button>
          ) : null;
        }}
      />
      {loosening !== null && (
        <StopAskingFirst
          name={loosening.name}
          path={askPath(loosening)}
          onClose={(saved) => {
            setLoosening(null);
            if (saved) void refetch();
          }}
        />
      )}
      {removing !== null && (
        <ConfirmAction
          open
          onOpenChange={(open) => !open && setRemoving(null)}
          title={t('aiPrincipals.signedIn.confirm.title', 'Remove access for {name}?', { name: removing.name })}
          description={t('aiPrincipals.signedIn.confirm.description', '{name} stops working right away and stays out until it is allowed again.', {
            name: removing.name,
          })}
          confirmLabel={t('aiPrincipals.signedIn.remove', 'Remove access')}
          cancelLabel={t('aiPrincipals.signedIn.confirm.cancel', 'Keep access')}
          onConfirm={async () => {
            await change(
              apiFetch(`${base}/${removing.id}`, { method: 'DELETE' }),
              t('aiPrincipals.signedIn.removedToast', 'Access removed for {name}', { name: removing.name })
            );
            setRemoving(null);
          }}
        />
      )}
    </section>
  );
}
