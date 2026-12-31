'use client';

import Link from 'next/link';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { API_KEYS_USE, CONNECTIONS_MANAGE, FEED_USE, WEBHOOKS_MANAGE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { CopyBlock } from '@whity/ui/copy-block';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { NewApiKeySheet } from './new-api-key-sheet';
import { ProductsSection } from './products-section';
import { WebhooksSection } from './webhooks-section';
import { KeyStatus, keyExpiry, keyLastUsed, scopesText, type ApiKey, type ConnectionsOverview } from './connections-shared';

/**
 * Settings › Connections (WHIT-1497, design section 46 §9): how other programs
 * reach this workspace: API keys, the webhooks that tell them what happens here
 * (WHIT-1505), and the data feed ("Connect a tool"), each for the people who may
 * use it.
 *
 * A list page (section 21) with New key as its main button. A person sees their
 * own keys; someone who manages keys sees every key, service accounts' too.
 * Under 640px the table becomes rows (PW.1).
 */
export default function ConnectionsPage() {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [creating, setCreating] = useState(false);
  const loadFailed = t('connections.loadFailed', 'Connections could not be loaded. Reload the page to try again.');

  const usesKeys = has(API_KEYS_USE);

  const overview = useFetch<ConnectionsOverview | null>(async () => {
    if (!usesKeys) return null;
    const response = await apiFetch('/api/v1/connections');
    if (!response.ok) throw new Error(loadFailed);
    return ((await response.json()) as { data: ConnectionsOverview }).data;
  }, [usesKeys]);
  const keys = useFetch<{ keys: ApiKey[]; all: boolean } | null>(async () => {
    if (!usesKeys) return null;
    const response = await apiFetch('/api/v1/connections/keys');
    if (!response.ok) throw new Error(loadFailed);
    const body = (await response.json()) as { data: ApiKey[]; meta: { all: boolean } };
    return { keys: body.data, all: body.meta.all };
  }, [usesKeys]);

  if (!capabilitiesLoading && !usesKeys && !has(WEBHOOKS_MANAGE) && !has(CONNECTIONS_MANAGE)) {
    return <AccessDenied description={t('connections.accessDenied.anything', 'You need permission to use API keys, manage webhooks or connect products to open this page. An owner can give it to you.')} />;
  }

  const list = keys.data?.keys ?? [];
  const areas = overview.data?.areas ?? [];
  const error = overview.error ?? keys.error;
  const newKey = overview.data !== null && (
    <Button className="gap-1" onClick={() => setCreating(true)} data-testid="api-key-new">
      <Icon name="plus" size={16} />
      {t('connections.newKey', 'New key')}
    </Button>
  );

  return (
    <div className="mx-auto max-w-5xl space-y-8 px-4 pb-16 md:px-0">
      <AdminHeader
        title={t('connections.title', 'Connections')}
        description={t('connections.description', 'Let other programs, such as your website or your accounting, work with this workspace.')}
        action={list.length > 0 && newKey ? newKey : undefined}
      />

      {error && (
        <Alert variant="destructive">
          <AlertDescription>{loadFailed}</AlertDescription>
        </Alert>
      )}

      {has(CONNECTIONS_MANAGE) && <ProductsSection />}

      {(usesKeys || capabilitiesLoading) && (
        <section aria-labelledby="api-keys-title" className="space-y-4">
          <div className="space-y-1">
            <h2 id="api-keys-title" className="text-lg font-semibold">{t('connections.keys.title', 'API keys')}</h2>
            <p className="text-sm text-muted-foreground">
              {t('connections.keys.description', 'A program signs in with a key instead of a password. Each key does only what you choose, and you can revoke it at any time.')}
            </p>
          </div>

          {keys.data === null && !error ? (
            <div className="space-y-3" data-testid="api-keys-loading">
              {[0, 1].map((i) => (
                <div key={i} className="h-12 animate-pulse rounded-lg bg-muted/40" />
              ))}
            </div>
          ) : keys.data === null ? null : list.length === 0 ? (
            <EmptyState
              icon={<Icon name="key" size={24} />}
              title={t('connections.empty.title', 'No keys yet')}
              description={t('connections.empty.description', 'Make a key for the program you want to connect. You choose what it may read and change.')}
              action={newKey || undefined}
              data-testid="api-keys-empty"
            />
          ) : (
            <>
              {/* Computer: a table (A.1–A.3, rows 48px). */}
              <div className="hidden overflow-x-auto rounded-lg border border-border sm:block" data-testid="api-keys-table">
                <table className="w-full text-sm">
                  <thead className="bg-muted text-xs text-muted-foreground">
                    <tr>
                      <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.name', 'Name')}</th>
                      {keys.data.all && <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.actsAs', 'Works as')}</th>}
                      <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.scopes', 'What it’s for')}</th>
                      <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.expires', 'Expires')}</th>
                      <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.lastUsed', 'Last used')}</th>
                      <th scope="col" className="px-4 py-2.5 text-end font-medium">{t('connections.col.today', 'Calls today')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {list.map((key) => (
                      <tr key={key.id} className="h-12">
                        <td className="px-4 py-2">
                          <span className="inline-flex flex-wrap items-center gap-2">
                            <Link href={`/admin/settings/connections/keys/${key.id}`} className="font-medium text-link hover:underline">
                              {key.name}
                            </Link>
                            <KeyStatus status={key.status} t={t} />
                          </span>
                        </td>
                        {keys.data?.all && (
                          <td className="px-4 py-2"><ActsAs apiKey={key} /></td>
                        )}
                        <td className="px-4 py-2">{scopesText(key.scopes, areas, language, t)}</td>
                        <td className="px-4 py-2 whitespace-nowrap">{keyExpiry(key, t, dates)}</td>
                        <td className="px-4 py-2 whitespace-nowrap">{keyLastUsed(key, t, dates)}</td>
                        <td className="px-4 py-2 text-end font-mono"><span dir="ltr">{key.calls_today ?? 0}</span></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              {/* Phone: rows (PW.1, section 26). */}
              <ul className="divide-y divide-border rounded-lg border border-border sm:hidden" data-testid="api-keys-rows">
                {list.map((key) => (
                  <li key={key.id}>
                    <Link href={`/admin/settings/connections/keys/${key.id}`} className="flex min-h-12 items-center gap-3 px-4 py-3">
                      <div className="min-w-0 flex-1">
                        <p className="flex items-center gap-2 text-base font-medium">
                          <span className="truncate">{key.name}</span>
                          <KeyStatus status={key.status} t={t} />
                        </p>
                        <p className="truncate text-sm text-muted-foreground">{scopesText(key.scopes, areas, language, t)}</p>
                        <p className="truncate text-sm text-muted-foreground">{keyLastUsed(key, t, dates)}</p>
                      </div>
                      <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                    </Link>
                  </li>
                ))}
              </ul>
            </>
          )}

          {overview.data !== null && (
            <CopyBlock
              caption={t('connections.address', 'Address for programs')}
              value={overview.data.address}
              copyLabel={t('connections.copy', 'Copy')}
              copiedLabel={t('connections.copied', 'Copied')}
            />
          )}
        </section>
      )}

      {has(WEBHOOKS_MANAGE) && <WebhooksSection main={!usesKeys} />}

      {has(FEED_USE) && (
        <section aria-labelledby="connect-tool-title" className="space-y-4">
          <h2 id="connect-tool-title" className="text-lg font-semibold">{t('connections.reporting.title', 'Reporting tools')}</h2>
          <Link
            href="/admin/settings/data-feed"
            className="flex min-h-12 items-center gap-3 rounded-lg border border-border px-4 py-3 hover:bg-muted"
            data-testid="connections-data-feed"
          >
            <Icon name="chart" size={20} className="text-muted-foreground" />
            <span className="min-w-0 flex-1">
              <span className="block font-medium">{t('dataFeed.title', 'Connect a tool')}</span>
              <span className="block text-sm text-muted-foreground">
                {t('connections.reporting.description', 'See your figures in Power BI, Excel or Tableau. These tools use keys of their own.')}
              </span>
            </span>
            <Icon name="chevron-right" size={18} className="text-muted-foreground" />
          </Link>
        </section>
      )}

      {overview.data !== null && (
        <NewApiKeySheet
          open={creating}
          overview={overview.data}
          onOpenChange={setCreating}
          onMade={() => {
            keys.refetch();
            overview.refetch();
          }}
        />
      )}
    </div>
  );
}

/** A person with their avatar, or a service account. */
function ActsAs({ apiKey }: { apiKey: ApiKey }) {
  const t = useTranslation('admin');
  const name = apiKey.acts_as.name ?? '';
  if (apiKey.kind === 'service') {
    return (
      <span className="inline-flex items-center gap-2">
        <Icon name="plugin" size={20} className="mx-0.5 text-muted-foreground" />
        <span>
          {name}
          <span className="block text-xs text-muted-foreground">{t('connections.serviceAccount', 'Service account')}</span>
        </span>
      </span>
    );
  }
  return (
    <span className="inline-flex items-center gap-2">
      <Avatar name={name} personId={apiKey.acts_as.profile_id} size={24} />
      {name}
    </span>
  );
}
