'use client';

import Link from 'next/link';
import { use, useState, type ReactNode } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { API_KEYS_USE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { Chart } from '@whity/ui/chart';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import {
  KeyStatus,
  areaTitle,
  keyExpiry,
  keyLastUsed,
  levelText,
  refusalText,
  type ApiKeyDetail,
  type ConnectionsOverview,
} from '../../connections-shared';

/**
 * An API key's page (WHIT-1497, design section 46 §3): who it works as, what it
 * was made for beside what it can do today, its 30 days of calls, Rename, the
 * service account's role, and Revoke, which confirms because it can't be undone.
 */
export default function ApiKeyPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [revoking, setRevoking] = useState(false);
  const [renaming, setRenaming] = useState<string | null>(null);
  const [roleId, setRoleId] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const path = `/api/v1/connections/keys/${encodeURIComponent(id)}`;

  const key = useFetch<ApiKeyDetail | 'missing'>(async () => {
    const response = await apiFetch(path);
    if (response.status === 404) return 'missing';
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: ApiKeyDetail }).data;
  }, [id]);
  // The areas' names in both languages.
  const overview = useFetch<ConnectionsOverview | null>(async () => {
    const response = await apiFetch('/api/v1/connections');
    return response.ok ? ((await response.json()) as { data: ConnectionsOverview }).data : null;
  }, []);

  if (!capabilitiesLoading && !has(API_KEYS_USE)) {
    return <AccessDenied description={t('connections.accessDenied', 'You need permission to use API keys to open this page. An owner can give it to you.')} />;
  }

  const change = async (body: { name: string } | { role_id: number }, done: string): Promise<boolean> => {
    setSaving(true);
    const response = await apiFetch(path, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    setSaving(false);
    if (!response.ok) {
      addToast(await refusalText(response, t('connections.key.changeFailed', 'The key could not be changed. Try again.'), t), 'error');
      return false;
    }
    addToast(done, 'success');
    key.refetch();
    return true;
  };

  const revoke = async () => {
    const response = await apiFetch(`${path}/revoke`, { method: 'POST' });
    if (!response.ok) {
      addToast(t('connections.revoke.failed', 'The key could not be revoked. Try again.'), 'error');
      return;
    }
    addToast(t('connections.revoke.done', 'Key revoked. It no longer works.'), 'success');
    setRevoking(false);
    key.refetch();
  };

  const data = key.data === 'missing' ? null : key.data;
  const areas = overview.data?.areas ?? [];
  const actsAs = data?.acts_as.name ?? '';

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader
        title={data?.name ?? t('connections.key.title', 'Key')}
        breadcrumb={
          <Link href="/admin/settings/connections" className="text-sm text-primary hover:underline max-sm:hidden">
            {t('connections.title', 'Connections')}
          </Link>
        }
        action={
          data && data.status !== 'revoked' && renaming === null ? (
            <Button variant="outline" onClick={() => setRenaming(data.name)} data-testid="api-key-rename">
              {t('connections.rename', 'Rename')}
            </Button>
          ) : undefined
        }
      />

      {(key.error || key.data === 'missing') && (
        <Alert variant="destructive">
          <AlertDescription>
            {key.data === 'missing'
              ? t('connections.key.notFound', 'There is no such key here, or it isn’t yours to see.')
              : t('connections.key.loadFailed', 'This key could not be loaded. Reload the page to try again.')}
          </AlertDescription>
        </Alert>
      )}

      {data && renaming !== null && (
        <div className="flex flex-wrap items-center gap-2">
          <Input
            value={renaming}
            maxLength={120}
            onChange={(e) => setRenaming(e.target.value)}
            className="max-w-sm"
            aria-label={t('connections.new.name', 'Name')}
            data-testid="api-key-rename-input"
          />
          <Button
            disabled={saving || renaming.trim() === ''}
            onClick={async () => {
              if (await change({ name: renaming.trim() }, t('connections.rename.done', 'Name saved'))) setRenaming(null);
            }}
          >
            {t('connections.save', 'Save')}
          </Button>
          <Button variant="outline" onClick={() => setRenaming(null)}>{t('connections.cancel', 'Cancel')}</Button>
        </div>
      )}

      {data && (
        <>
          {data.status === 'stopped' && (
            <Alert>
              <AlertDescription>
                {data.kind === 'personal'
                  ? t('connections.key.stopped', 'This key has stopped: {name} no longer has access to API keys here.', { name: actsAs })
                  : t('connections.key.stoppedService', 'This key has stopped: its service account no longer has access.')}
              </AlertDescription>
            </Alert>
          )}

          <dl className="grid grid-cols-2 gap-x-8 gap-y-4 text-sm sm:grid-cols-3">
            <Fact label={t('connections.col.actsAs', 'Works as')}>
              {data.kind === 'service' ? t('connections.key.actsAsService', '{name}, a service account', { name: actsAs }) : actsAs}
            </Fact>
            <Fact label={t('connections.key.madeBy', 'Made by')}>{data.made_by?.name ?? '—'}</Fact>
            <Fact label={t('connections.key.startsWith', 'Key starts with')}><code dir="ltr">{data.prefix}…</code></Fact>
            <Fact label={t('connections.col.expires', 'Expires')}>
              <span className="inline-flex items-center gap-2">{keyExpiry(data, t, dates)}<KeyStatus status={data.status} t={t} /></span>
            </Fact>
            <Fact label={t('connections.col.lastUsed', 'Last used')}>{keyLastUsed(data, t, dates)}</Fact>
            {data.revoked_by !== null && <Fact label={t('connections.key.revokedBy', 'Revoked by')}>{data.revoked_by}</Fact>}
          </dl>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('connections.key.scopes', 'What it can do')}</CardTitle>
            </CardHeader>
            <CardContent>
              <ul className="divide-y divide-border">
                {Object.entries(data.scopes).map(([area, level]) => {
                  const now = data.can_now[area] ?? null;
                  return (
                    <li key={area} className="flex min-h-12 flex-wrap items-center justify-between gap-x-3 py-2 text-sm">
                      <span>{areaTitle(areas.find((a) => a.key === area), area, language)}</span>
                      <span className="text-muted-foreground">
                        {now === level || data.status === 'revoked'
                          ? levelText(level, t)
                          : now === null
                            ? t('connections.key.lost', 'Nothing now: {name} lost the permission', { name: actsAs })
                            : t('connections.key.narrowed', 'Read only now: {name} lost the permission to change it', { name: actsAs })}
                      </span>
                    </li>
                  );
                })}
              </ul>
            </CardContent>
          </Card>

          {data.kind === 'service' && data.role !== null && data.status !== 'revoked' && data.roles.length > 0 && (
            <Card className="border border-border bg-card shadow-sm">
              <CardHeader>
                <CardTitle>{t('connections.key.role', 'Role of the service account')}</CardTitle>
              </CardHeader>
              <CardContent className="space-y-3">
                <p className="text-sm text-muted-foreground">
                  {t('connections.key.roleHint', 'Changing it changes every key of {name}.', { name: actsAs })}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                  <Select value={roleId ?? String(data.role.id)} onValueChange={setRoleId}>
                    <SelectTrigger
                      className="w-full max-w-sm"
                      aria-label={t('connections.key.role', 'Role of the service account')}
                      data-testid="api-key-role-change"
                    >
                      <SelectValue placeholder={data.role.name} />
                    </SelectTrigger>
                    <SelectContent>
                      {data.roles.map((r) => (
                        <SelectItem key={r.id} value={String(r.id)}>{r.name}</SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  {roleId !== null && roleId !== String(data.role.id) && (
                    <Button
                      disabled={saving}
                      onClick={async () => {
                        if (await change({ role_id: Number(roleId) }, t('connections.key.roleDone', 'Role changed'))) setRoleId(null);
                      }}
                    >
                      {t('connections.save', 'Save')}
                    </Button>
                  )}
                </div>
              </CardContent>
            </Card>
          )}

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('connections.usage.title', 'Calls in the last 30 days')}</CardTitle>
            </CardHeader>
            <CardContent>
              <Chart
                type="bar"
                data={data.usage.map((d) => ({ day: d.day.slice(5), calls: d.calls }))}
                xKey="day"
                series={[{ key: 'calls', label: t('connections.usage.calls', 'Calls'), color: 1 }]}
                height={160}
                legend={false}
              />
            </CardContent>
          </Card>

          {data.status !== 'revoked' && (
            <Button variant="outline" onClick={() => setRevoking(true)} data-testid="api-key-revoke">
              {t('connections.revoke', 'Revoke key')}
            </Button>
          )}
        </>
      )}

      <ConfirmAction
        open={revoking}
        onOpenChange={setRevoking}
        title={t('connections.revoke.title', 'Revoke this key?')}
        description={t('connections.revoke.description', 'The program using it stops at once. This cannot be undone; make a new key to connect it again.')}
        confirmLabel={t('connections.revoke', 'Revoke key')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={revoke}
        variant="destructive"
      />
    </div>
  );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="mt-0.5 font-medium">{children}</dd>
    </div>
  );
}
