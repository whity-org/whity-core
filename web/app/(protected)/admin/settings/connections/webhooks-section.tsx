'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useEventWords } from '@/components/chat/event-words';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ago } from './connections-shared';
import { WebhookSheet } from './webhook-sheet';
import { WebhookStatus, eventsText, type Webhook } from './webhooks-shared';

/**
 * Webhooks on Settings › Connections (WHIT-1505, design section 46 §9): the
 * programs this workspace tells when something happens. A table on a computer,
 * rows on a phone (PW.1).
 */
export function WebhooksSection({ main }: { main: boolean }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const router = useRouter();
  const { words } = useEventWords();
  const [creating, setCreating] = useState(false);

  const webhooks = useFetch<Webhook[]>(async () => {
    const response = await apiFetch('/api/v1/connections/webhooks');
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: Webhook[] }).data;
  }, []);
  const list = webhooks.data ?? [];
  const lastTaken = (webhook: Webhook): string =>
    webhook.last_success_at === null ? t('webhooks.lastTaken.never', 'Nothing yet') : ago(webhook.last_success_at, t, dates);

  // New key is the page's one filled button when the person has it.
  const newWebhook = (
    <Button variant={main ? 'default' : 'outline'} className="gap-1" onClick={() => setCreating(true)} data-testid="webhook-new">
      <Icon name="plus" size={16} />
      {t('webhooks.new', 'New webhook')}
    </Button>
  );

  return (
    <section aria-labelledby="webhooks-title" className="space-y-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="min-w-0 max-w-2xl space-y-1">
          <h2 id="webhooks-title" className="text-lg font-semibold">{t('webhooks.title', 'Webhooks')}</h2>
          <p className="text-sm text-muted-foreground">
            {t('webhooks.description', '{product} tells another program as soon as something happens here, such as a deal you win or an invoice that gets paid.')}
          </p>
        </div>
        {list.length > 0 && newWebhook}
      </div>

      {webhooks.error !== null ? (
        <Alert variant="destructive">
          <AlertDescription>{t('webhooks.loadFailed', 'The webhooks could not be loaded. Reload the page to try again.')}</AlertDescription>
        </Alert>
      ) : webhooks.data === null ? (
        <div className="h-12 animate-pulse rounded-lg bg-muted/40" data-testid="webhooks-loading" />
      ) : list.length === 0 ? (
        <EmptyState
          icon={<Icon name="send" size={24} />}
          title={t('webhooks.empty.title', 'No webhooks yet')}
          description={t('webhooks.empty.description', 'Make one for each program that should hear from {product}. It needs an address from that program.')}
          action={newWebhook}
          data-testid="webhooks-empty"
        />
      ) : (
        <>
          <div className="hidden overflow-x-auto rounded-lg border border-border sm:block" data-testid="webhooks-table">
            <table className="w-full text-sm">
              <thead className="bg-muted text-xs text-muted-foreground">
                <tr>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('connections.col.name', 'Name')}</th>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('webhooks.col.to', 'Sends to')}</th>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('webhooks.events', 'Told about')}</th>
                  <th scope="col" className="px-4 py-2.5 text-start font-medium">{t('webhooks.lastTaken', 'Last got through')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {list.map((webhook) => (
                  <tr key={webhook.id} className="h-12">
                    <td className="px-4 py-2">
                      <span className="inline-flex flex-wrap items-center gap-2">
                        <Link href={`/admin/settings/connections/webhooks/${webhook.id}`} className="font-medium text-link hover:underline">
                          {webhook.name}
                        </Link>
                        <WebhookStatus status={webhook.status} t={t} />
                      </span>
                    </td>
                    <td className="px-4 py-2"><span dir="ltr">{webhook.host}</span></td>
                    <td className="px-4 py-2">{eventsText(webhook.events, words, language, t)}</td>
                    <td className="px-4 py-2 whitespace-nowrap">{lastTaken(webhook)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <ul className="divide-y divide-border rounded-lg border border-border sm:hidden" data-testid="webhooks-rows">
            {list.map((webhook) => (
              <li key={webhook.id}>
                <Link href={`/admin/settings/connections/webhooks/${webhook.id}`} className="flex min-h-12 items-center gap-3 px-4 py-3">
                  <div className="min-w-0 flex-1">
                    <p className="flex items-center gap-2 text-base font-medium">
                      <span className="truncate">{webhook.name}</span>
                      <WebhookStatus status={webhook.status} t={t} />
                    </p>
                    <p className="truncate text-sm text-muted-foreground"><span dir="ltr">{webhook.host}</span></p>
                    <p className="truncate text-sm text-muted-foreground">{eventsText(webhook.events, words, language, t)}</p>
                  </div>
                  <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                </Link>
              </li>
            ))}
          </ul>
        </>
      )}

      {creating && (
        <WebhookSheet
          onSaved={() => void webhooks.refetchSilent()}
          onClose={(made) => {
            setCreating(false);
            if (made !== undefined) router.push(`/admin/settings/connections/webhooks/${made}`);
          }}
        />
      )}
    </section>
  );
}
