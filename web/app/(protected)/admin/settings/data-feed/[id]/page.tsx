'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import Link from 'next/link';
import { use, useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { FEED_USE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { Chart } from '@whity/ui/chart';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { CopyBlock } from '@whity/ui/copy-block';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { datasetTitle, expiryText, lastUsed, type FeedKeyDetail } from '../feed-shared';

/**
 * A feed key's page (WHIT-1470, design section 43 §7.1): its 30 days of
 * requests and rows, the datasets it can read today (its person's
 * permissions now, so a lost one shows here), and Rename and Revoke.
 *
 * Revoke is an outline button that confirms, because it cannot be undone; the
 * tool stops at its next refresh. On a phone the page is the same, read
 * top to bottom, with Revoke at its foot (section 43 §7.4).
 */
export default function FeedKeyPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const t = useTranslation('admin');
  const errorText = useAdminResponseRefusal();
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [revoking, setRevoking] = useState(false);
  const [renaming, setRenaming] = useState<string | null>(null);

  const key = useFetch<FeedKeyDetail>(async () => {
    const response = await apiFetch(`/api/v1/feed/keys/${encodeURIComponent(id)}`);
    if (!response.ok) throw new Error(await errorText(response, t('dataFeed.key.loadFailed', 'This key could not be loaded')));
    return ((await response.json()) as { data: FeedKeyDetail }).data;
  }, [id]);

  if (!capabilitiesLoading && !has(FEED_USE)) {
    return <AccessDenied description={t('dataFeed.accessDenied', 'You need permission to connect reporting tools to open this page.')} />;
  }

  const revoke = async () => {
    const response = await apiFetch(`/api/v1/feed/keys/${encodeURIComponent(id)}/revoke`, { method: 'POST' });
    if (!response.ok) {
      addToast(await errorText(response, t('dataFeed.revoke.failed', 'The key could not be revoked')), 'error');
      return;
    }
    addToast(t('dataFeed.revoke.done', 'Key revoked. The tool stops at its next refresh.'), 'success');
    setRevoking(false);
    key.refetch();
  };

  const rename = async () => {
    if (renaming === null) return;
    const response = await apiFetch(`/api/v1/feed/keys/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ name: renaming.trim() }),
    });
    if (!response.ok) {
      addToast(await errorText(response, t('dataFeed.rename.failed', 'The key could not be renamed')), 'error');
      return;
    }
    setRenaming(null);
    key.refetch();
  };

  const data = key.data;
  const breadcrumb = (
    <Link href="/admin/settings/data-feed" className="text-sm text-link hover:underline">
      {t('dataFeed.title', 'Connect a tool')}
    </Link>
  );

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader
        title={data?.name ?? t('dataFeed.key.title', 'Key')}
        breadcrumb={breadcrumb}
        description={
          data
            ? t('dataFeed.key.description', 'Made by {name}. {expiry}', {
                name: data.made_by.name ?? '',
                expiry:
                  data.status === 'active' && data.expires_at !== null
                    ? t('dataFeed.key.expires', 'Expires {date}.', { date: expiryText(data, t, dates) })
                    : expiryText(data, t, dates),
              })
            : undefined
        }
      />

      {key.error && (
        <Alert variant="destructive">
          <AlertDescription>{String(key.error)}</AlertDescription>
        </Alert>
      )}

      {data && (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <code dir="ltr" className="rounded bg-muted px-2 py-1 text-xs">{data.prefix}…</code>
            {data.status !== 'active' && (
              <Badge variant="secondary">
                {data.status === 'revoked' ? t('dataFeed.status.revoked', 'Revoked') : t('dataFeed.status.expired', 'Expired')}
              </Badge>
            )}
            <span className="text-sm text-muted-foreground">{t('dataFeed.key.lastUsed', 'Last used: {when}', { when: lastUsed(data, t, dates) })}</span>
          </div>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('dataFeed.usage.title', 'Last 30 days')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <Chart
                type="bar"
                data={data.usage.map((d) => ({ day: d.day.slice(5), requests: d.requests }))}
                xKey="day"
                series={[{ key: 'requests', label: t('dataFeed.usage.requests', 'Requests'), color: 1 }]}
                height={140}
                legend={false}
              />
              <Chart
                type="bar"
                data={data.usage.map((d) => ({ day: d.day.slice(5), rows: d.rows }))}
                xKey="day"
                series={[{ key: 'rows', label: t('dataFeed.usage.rows', 'Rows'), color: 2 }]}
                height={140}
                legend={false}
              />
            </CardContent>
          </Card>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('dataFeed.now.title', 'Datasets it can read today')}</CardTitle>
            </CardHeader>
            <CardContent>
              <ul className="divide-y divide-border">
                {data.datasets_now.map((dataset) => (
                  <li key={dataset.name} className="flex min-h-12 items-center justify-between gap-3 py-2 text-sm">
                    <span>
                      {datasetTitle(dataset, language)}{' '}
                      <code dir="ltr" className="text-xs text-muted-foreground">{dataset.name}</code>
                    </span>
                    {dataset.readable ? (
                      <span className="inline-flex items-center gap-1 text-muted-foreground">
                        <Icon name="check" size={16} />
                        {t('dataFeed.now.yes', 'Can read')}
                      </span>
                    ) : (
                      <span className="text-muted-foreground">{t('dataFeed.now.no', 'Not any more: its person lost the permission')}</span>
                    )}
                  </li>
                ))}
              </ul>
            </CardContent>
          </Card>

          <CopyBlock
            caption={t('dataFeed.address', 'Feed address')}
            value={data.address}
            copyLabel={t('dataFeed.copy', 'Copy')}
            copiedLabel={t('dataFeed.copied', 'Copied')}
          />

          {data.status !== 'revoked' && (
            <div className="flex flex-wrap gap-2">
              {renaming === null ? (
                <Button variant="outline" onClick={() => setRenaming(data.name)} data-testid="data-feed-rename">
                  {t('dataFeed.rename', 'Rename')}
                </Button>
              ) : (
                <div className="flex w-full flex-wrap gap-2">
                  <Input value={renaming} maxLength={120} onChange={(e) => setRenaming(e.target.value)} className="max-w-sm" aria-label={t('dataFeed.new.name', 'Name')} />
                  <Button onClick={rename} disabled={renaming.trim() === ''}>{t('dataFeed.rename.save', 'Save')}</Button>
                  <Button variant="outline" onClick={() => setRenaming(null)}>{t('dataFeed.new.cancel', 'Cancel')}</Button>
                </div>
              )}
              <Button variant="outline" onClick={() => setRevoking(true)} data-testid="data-feed-revoke">
                {t('dataFeed.revoke', 'Revoke')}
              </Button>
            </div>
          )}
        </>
      )}

      <ConfirmAction
        open={revoking}
        onOpenChange={setRevoking}
        title={t('dataFeed.revoke.title', 'Revoke this key?')}
        description={t('dataFeed.revoke.description', 'The tool using it stops at its next refresh. This cannot be undone; make a new key to connect it again.')}
        confirmLabel={t('dataFeed.revoke', 'Revoke')}
        cancelLabel={t('dataFeed.new.cancel', 'Cancel')}
        onConfirm={revoke}
        variant="destructive"
      />
    </div>
  );
}
