'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import Link from 'next/link';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { API_KEYS_USE, FEED_USE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';
import { CopyBlock } from '@whity/ui/copy-block';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { NewKeySheet } from './new-key-sheet';
import { datasetsText, expiryText, lastUsed, type FeedKey, type FeedOverview } from './feed-shared';

/**
 * Settings › Connect a tool (WHIT-1470, design section 43 §7.1, DF.16): the
 * workspace's feed keys for Power BI, Excel and other reporting tools.
 *
 * A list page (section 21): name, made by, datasets, expires, last used and
 * today's requests; New key is the main button. A person sees their own keys
 * and an owner sees every key. Under 640px the table becomes rows (PW.1).
 */
export default function DataFeedPage() {
  const t = useTranslation('admin');
  const errorText = useAdminResponseRefusal();
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [creating, setCreating] = useState(false);
  const [switching, setSwitching] = useState(false);

  const overview = useFetch<FeedOverview>(async () => {
    const response = await apiFetch('/api/v1/feed');
    if (!response.ok) throw new Error(await errorText(response, t('dataFeed.loadFailed', 'Connect a tool could not be loaded')));
    return ((await response.json()) as { data: FeedOverview }).data;
  }, []);
  const keys = useFetch<{ keys: FeedKey[]; all: boolean }>(async () => {
    const response = await apiFetch('/api/v1/feed/keys');
    if (!response.ok) throw new Error(await errorText(response, t('dataFeed.loadFailed', 'Connect a tool could not be loaded')));
    const body = (await response.json()) as { data: FeedKey[]; meta: { all: boolean } };
    return { keys: body.data, all: body.meta.all };
  }, []);

  if (!capabilitiesLoading && !has(FEED_USE)) {
    return (
      <AccessDenied
        description={t('dataFeed.accessDenied', 'You need permission to connect reporting tools to open this page.')}
        action={
          <Button onClick={() => window.history.back()} variant="outline">
            {t('dataFeed.goBack', 'Go back')}
          </Button>
        }
      />
    );
  }

  const turn = async (enabled: boolean) => {
    setSwitching(true);
    const response = await apiFetch('/api/v1/feed/settings', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ enabled }),
    });
    setSwitching(false);
    if (!response.ok) {
      addToast(await errorText(response, t('dataFeed.switch.failed', 'The feed could not be changed')), 'error');
      return;
    }
    addToast(
      enabled ? t('dataFeed.switch.on', 'The feed is on. Keys work again.') : t('dataFeed.switch.off', 'The feed is off. Every key has stopped until you turn it back on.'),
      'success'
    );
    overview.refetch();
  };

  const newKey = overview.data !== null && (
    <Button className="gap-1" onClick={() => setCreating(true)} data-testid="data-feed-new">
      <Icon name="plus" size={16} />
      {t('dataFeed.newKey', 'New key')}
    </Button>
  );
  const list = keys.data?.keys ?? [];
  const error = overview.error ?? keys.error;

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader
        title={t('dataFeed.title', 'Connect a tool')}
        breadcrumb={
          has(API_KEYS_USE) ? (
            <Link href="/admin/settings/connections" className="text-sm text-link hover:underline max-sm:hidden">
              {t('connections.title', 'Connections')}
            </Link>
          ) : undefined
        }
        description={t('dataFeed.description', 'Use your workspace’s figures in Power BI, Excel, Tableau and other reporting tools.')}
        action={list.length > 0 && newKey ? newKey : undefined}
      />

      {error && (
        <Alert variant="destructive">
          <AlertDescription>{String(error)}</AlertDescription>
        </Alert>
      )}

      {overview.data !== null && (
        <Card className="border border-border bg-card shadow-sm">
          <CardContent className="space-y-4 pt-6">
            <CopyBlock
              caption={t('dataFeed.address', 'Feed address')}
              value={overview.data.address}
              copyLabel={t('dataFeed.copy', 'Copy')}
              copiedLabel={t('dataFeed.copied', 'Copied')}
            />
            {!overview.data.deployment_enabled ? (
              <p className="text-sm text-muted-foreground">{t('dataFeed.deploymentOff', 'The data feed is turned off on this server.')}</p>
            ) : (
              <div className="flex items-center justify-between gap-4">
                <div className="space-y-0.5">
                  <p className="text-sm font-medium">{t('dataFeed.enabled', 'Tools can read this workspace')}</p>
                  <p className="text-xs text-muted-foreground">
                    {t('dataFeed.enabledHint', 'Turning it off stops every key at once, without deleting them.')}
                  </p>
                </div>
                <Switch
                  checked={overview.data.enabled}
                  disabled={!overview.data.can_turn_off || switching}
                  onCheckedChange={turn}
                  aria-label={t('dataFeed.enabled', 'Tools can read this workspace')}
                  data-testid="data-feed-enabled"
                />
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {keys.data === null && !error ? (
        <div className="space-y-3" data-testid="data-feed-loading">
          {[0, 1].map((i) => (
            <div key={i} className="h-12 animate-pulse rounded-lg bg-muted/40" />
          ))}
        </div>
      ) : list.length === 0 && keys.data !== null ? (
        <EmptyState
          icon={<Icon name="chart" size={24} />}
          title={t('dataFeed.empty.title', 'No tools connected yet')}
          description={t(
            'dataFeed.empty.description',
            'Connect Power BI, Excel or another tool to your workspace’s figures. They read them live and refresh on their own. Nothing is copied out until a tool asks.'
          )}
          action={newKey || undefined}
          data-testid="data-feed-empty"
        />
      ) : (
        <>
          {/* Computer: a table (A.1–A.3, rows 48px). */}
          <div className="hidden overflow-x-auto rounded-lg border border-border sm:block" data-testid="data-feed-keys">
            <table className="w-full text-sm">
              <thead className="bg-muted text-xs text-muted-foreground">
                <tr>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('dataFeed.col.name', 'Name')}</th>
                  {keys.data?.all && <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('dataFeed.col.madeBy', 'Made by')}</th>}
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('dataFeed.col.datasets', 'Datasets')}</th>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('dataFeed.col.expires', 'Expires')}</th>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('dataFeed.col.lastUsed', 'Last used')}</th>
                  <th scope="col" className="px-4 py-2.5 text-end font-medium">{t('dataFeed.col.today', 'Requests today')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {list.map((key) => (
                  <tr key={key.id} className="h-12">
                    <td className="px-4 py-2">
                      <Link href={`/admin/settings/data-feed/${key.id}`} className="font-medium text-link hover:underline">
                        {key.name}
                      </Link>
                      <code dir="ltr" className="ms-2 text-xs text-muted-foreground">{key.prefix}…</code>
                      {key.status !== 'active' && (
                        <Badge variant="secondary" className="ms-2">
                          {key.status === 'revoked' ? t('dataFeed.status.revoked', 'Revoked') : t('dataFeed.status.expired', 'Expired')}
                        </Badge>
                      )}
                    </td>
                    {keys.data?.all && (
                      <td className="px-4 py-2">
                        <span className="inline-flex items-center gap-2">
                          <Avatar name={key.made_by.name ?? ''} personId={key.made_by.profile_id} size={24} />
                          {key.made_by.name}
                        </span>
                      </td>
                    )}
                    <td className="px-4 py-2">{datasetsText(key, t)}</td>
                    <td className="px-4 py-2">{expiryText(key, t, dates)}</td>
                    <td className="px-4 py-2">{lastUsed(key, t, dates)}</td>
                    <td className="px-4 py-2 text-end font-mono" dir="ltr">{key.requests_today ?? 0}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {/* Phone: rows (PW.1, section 26); New key sits under the title. */}
          <ul className="divide-y divide-border rounded-lg border border-border sm:hidden" data-testid="data-feed-rows">
            {list.map((key) => (
              <li key={key.id}>
                <Link href={`/admin/settings/data-feed/${key.id}`} className="flex min-h-12 items-center gap-3 px-4 py-3">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{key.name}</p>
                    <p className="truncate text-sm text-muted-foreground">
                      {key.status === 'active' ? lastUsed(key, t, dates) : expiryText(key, t, dates)}
                    </p>
                  </div>
                  <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                </Link>
              </li>
            ))}
          </ul>
        </>
      )}

      {overview.data !== null && (
        <NewKeySheet open={creating} overview={overview.data} onOpenChange={setCreating} onMade={() => keys.refetch()} />
      )}
    </div>
  );
}
