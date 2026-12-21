'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { use, useState, type ReactNode } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { WEBHOOKS_MANAGE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { useEventWords } from '@/components/chat/event-words';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Icon } from '@whity/ui/icon';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { ago } from '../../connections-shared';
import { WebhookSecret, WebhookSheet } from '../../webhook-sheet';
import { WebhookStatus, answerText, webhookRefusal, type WebhookDelivery, type WebhookDetail } from '../../webhooks-shared';

/** What the server calls a test; it is not one of the public events. */
const TEST = 'webhook.test';

/**
 * A webhook's page (WHIT-1505, design section 46 §4 and §9): whether it gets
 * through, in words, what it is told about, its secret, and everything it was
 * sent in the last 30 days with what came back.
 */
export default function WebhookPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const router = useRouter();
  const { addToast } = useToast();
  const { words } = useEventWords();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [asking, setAsking] = useState<'pause' | 'secret' | 'delete' | null>(null);
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [secret, setSecret] = useState<string | null>(null);
  const [older, setOlder] = useState<{ deliveries: WebhookDelivery[]; more: boolean } | null>(null);
  const path = `/api/v1/connections/webhooks/${encodeURIComponent(id)}`;

  const webhook = useFetch<WebhookDetail | 'missing'>(async () => {
    const response = await apiFetch(path);
    if (response.status === 404) return 'missing';
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: WebhookDetail }).data;
  }, [id]);

  if (!capabilitiesLoading && !has(WEBHOOKS_MANAGE)) {
    return <AccessDenied description={t('webhooks.accessDenied', 'You need permission to manage webhooks to open this page. An owner can give it to you.')} />;
  }

  const data = webhook.data === 'missing' ? null : webhook.data;

  const reload = () => {
    setOlder(null);
    void webhook.refetchSilent();
  };

  /** One change; says what went wrong, and gives back what the server answered. */
  const act = async (what: string, request: string, failed: string, init: RequestInit = { method: 'POST' }): Promise<unknown> => {
    setBusy(what);
    try {
      const response = await apiFetch(request, init);
      if (!response.ok) {
        addToast(await webhookRefusal(response, failed, t), 'error');
        return null;
      }
      return ((await response.json()) as { data: unknown }).data;
    } catch {
      addToast(failed, 'error');
      return null;
    } finally {
      setBusy(null);
    }
  };

  /** Say what came back from something a person sent by hand. */
  const sent = (delivery: WebhookDelivery | null) => {
    if (delivery === null) return;
    const last = delivery.attempts.at(-1);
    if (last !== undefined) addToast(answerText(last, t), delivery.status === 'sent' ? 'success' : 'error');
    reload();
  };
  const test = async () =>
    sent((await act('test', `${path}/test`, t('webhooks.test.failed', 'The test could not be sent. Try again.'))) as WebhookDelivery | null);
  const again = async (delivery: WebhookDelivery) =>
    sent(
      (await act(
        `again-${delivery.id}`,
        `${path}/deliveries/${delivery.id}/send`,
        t('webhooks.again.failed', 'It could not be sent again. Reload the page and see whether {product} is already trying, or its owner can no longer see the record.')
      )) as WebhookDelivery | null
    );

  const resume = async () => {
    if ((await act('resume', `${path}/resume`, t('webhooks.resume.failed', 'It could not be resumed. Take out of “Told about” what you can’t see yourself, then try again.'))) === null) return;
    addToast(t('webhooks.resume.done', 'The webhook is on again'), 'success');
    reload();
  };
  const pause = async () => {
    if ((await act('pause', `${path}/pause`, t('webhooks.pause.failed', 'The webhook could not be paused. Try again.'))) === null) return;
    addToast(t('webhooks.pause.done', 'Webhook paused'), 'success');
    reload();
  };
  const replace = async () => {
    const made = (await act('secret', `${path}/secret`, t('webhooks.replace.failed', 'The secret could not be replaced. Try again.'))) as { secret: string } | null;
    if (made === null) return;
    setSecret(made.secret);
    reload();
  };
  const remove = async () => {
    if ((await act('delete', path, t('webhooks.delete.failed', 'The webhook could not be deleted. Try again.'), { method: 'DELETE' })) === null) return;
    addToast(t('webhooks.delete.done', 'Webhook deleted'), 'success');
    router.push('/admin/settings/connections');
  };

  const deliveries = [...(data?.deliveries ?? []), ...(older?.deliveries ?? [])];
  const more = older?.more ?? data?.more ?? false;
  const showOlder = async () => {
    const page = (await act('older', `${path}/deliveries?before=${deliveries.at(-1)?.id ?? 0}`, t('webhooks.log.failed', 'The rest could not be loaded. Try again.'), { method: 'GET' })) as {
      deliveries: WebhookDelivery[];
      more: boolean;
    } | null;
    if (page !== null) setOlder((now) => ({ deliveries: [...(now?.deliveries ?? []), ...page.deliveries], more: page.more }));
  };

  const testButton = (
    <Button variant={data?.status === 'paused' ? 'outline' : 'default'} loading={busy === 'test'} onClick={test} data-testid="webhook-test">
      {t('webhooks.test', 'Send a test')}
    </Button>
  );

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader
        title={data?.name ?? t('webhooks.one', 'Webhook')}
        breadcrumb={
          <Link href="/admin/settings/connections" className="text-sm text-link hover:underline max-sm:hidden">
            {t('connections.title', 'Connections')}
          </Link>
        }
        action={
          data !== null ? (
            <>
              <Button variant="outline" onClick={() => setEditing(true)} data-testid="webhook-edit">
                {t('webhooks.edit', 'Change')}
              </Button>
              {testButton}
              {data.status === 'paused' && (
                <Button loading={busy === 'resume'} onClick={resume} data-testid="webhook-resume">
                  {t('webhooks.resume', 'Resume')}
                </Button>
              )}
            </>
          ) : undefined
        }
      />

      {(webhook.error !== null || webhook.data === 'missing') && (
        <Alert variant="destructive">
          <AlertDescription>
            {webhook.data === 'missing'
              ? t('webhooks.notFound', 'There is no such webhook here. It may have been deleted.')
              : t('webhooks.page.loadFailed', 'This webhook could not be loaded. Reload the page to try again.')}
          </AlertDescription>
        </Alert>
      )}
      {webhook.loading && data === null && webhook.data !== 'missing' && <Skeleton className="h-64 w-full" />}

      {data !== null && (
        <>
          {data.status !== 'active' && (
            <Alert data-testid="webhook-state">
              <AlertDescription>
                {data.status === 'failing'
                  ? t('webhooks.state.failing', 'The last one didn’t get through. {product} keeps trying for 3 days, further and further apart.')
                  : data.pause_reason === 'failing'
                    ? t('webhooks.state.pausedFailing', 'Paused: {host} took nothing for 3 days. Check the program, send a test, then resume. What happened meanwhile is not sent by itself.', { host: data.host })
                    : data.pause_reason === 'gone'
                      ? t('webhooks.state.pausedGone', 'Paused: {host} said it no longer takes anything. Change the address, or delete the webhook if you don’t need it.', { host: data.host })
                      : data.pause_reason === 'owner'
                        ? t('webhooks.state.pausedOwner', 'Paused: the person it works as can no longer see what it sends. Resume it to go on with what you can see.')
                        : t('webhooks.state.paused', 'Paused. Nothing is sent, and what happens meanwhile is not sent later.')}
              </AlertDescription>
            </Alert>
          )}

          <dl className="grid grid-cols-2 gap-x-8 gap-y-4 text-sm sm:grid-cols-3">
            <Fact label={t('webhooks.address', 'Address')} wide>
              <code dir="ltr" className="break-all">{data.url ?? data.host}</code>
            </Fact>
            <Fact label={t('webhooks.state', 'State')}>
              {data.status === 'active' ? t('webhooks.state.active', 'On') : <WebhookStatus status={data.status} t={t} />}
            </Fact>
            <Fact label={t('webhooks.lastTaken', 'Last got through')}>
              {data.last_success_at === null ? t('webhooks.lastTaken.never', 'Nothing yet') : ago(data.last_success_at, t, dates)}
            </Fact>
            <Fact label={t('connections.col.actsAs', 'Works as')}>{data.owner?.name ?? t('webhooks.noOwner', 'Nobody')}</Fact>
            <Fact label={t('webhooks.sends', 'What is sent')}>
              {data.full_record
                ? t('webhooks.sends.full', 'The whole record too')
                : t('webhooks.sends.thin', 'What happened, and a link to the record')}
            </Fact>
          </dl>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('webhooks.events', 'Told about')}</CardTitle>
            </CardHeader>
            <CardContent>
              <ul className="flex flex-wrap gap-2">
                {data.events.map((event) => (
                  <li key={event}>
                    <Badge variant="secondary">{words(event)}</Badge>
                  </li>
                ))}
              </ul>
            </CardContent>
          </Card>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('webhooks.secret', 'Secret')}</CardTitle>
            </CardHeader>
            <CardContent className="flex flex-wrap items-center justify-between gap-3">
              <p className="min-w-0 max-w-prose text-sm text-muted-foreground">
                {data.old_secret_until !== null && !dates.hidden
                  ? t('webhooks.secret.both', 'The old secret also works until {when}. Put the new one in the program before then.', {
                      when: dates.dateTime(data.old_secret_until) ?? '',
                    })
                  : data.old_secret_until !== null
                    ? t('webhooks.secret.bothNoDate', 'The old secret also works for a few days. Put the new one in the program before then.')
                    : t('webhooks.secret.about', '{product} signs everything it sends with the secret, so the program can check that it comes from {product}.')}
              </p>
              <Button variant="outline" onClick={() => setAsking('secret')} data-testid="webhook-replace-secret">
                {t('webhooks.replace', 'Replace secret')}
              </Button>
            </CardContent>
          </Card>

          <Card className="border border-border bg-card shadow-sm">
            <CardHeader>
              <CardTitle>{t('webhooks.log', 'Sent in the last 30 days')}</CardTitle>
            </CardHeader>
            <CardContent>
              {deliveries.length === 0 ? (
                <p className="text-sm text-muted-foreground" data-testid="webhook-log-empty">
                  {t('webhooks.log.empty', 'Nothing yet. Send a test to see whether the program gets it.')}
                </p>
              ) : (
                <ul className="divide-y divide-border" data-testid="webhook-log">
                  {deliveries.map((delivery) => (
                    <Delivery
                      key={delivery.id}
                      delivery={delivery}
                      title={delivery.event === TEST ? t('webhooks.log.test', 'Test') : words(delivery.event)}
                      sending={busy === `again-${delivery.id}`}
                      onAgain={delivery.event === TEST || delivery.status === 'pending' ? null : () => void again(delivery)}
                    />
                  ))}
                </ul>
              )}
              {more && (
                <Button variant="outline" className="mt-4" loading={busy === 'older'} onClick={showOlder}>
                  {t('webhooks.log.older', 'Show older')}
                </Button>
              )}
            </CardContent>
          </Card>

          <div className="flex flex-wrap gap-2">
            {data.status !== 'paused' && (
              <Button variant="outline" onClick={() => setAsking('pause')} data-testid="webhook-pause">
                {t('webhooks.pause', 'Pause')}
              </Button>
            )}
            <Button variant="outline" onClick={() => setAsking('delete')} data-testid="webhook-delete">
              {t('webhooks.delete', 'Delete webhook')}
            </Button>
          </div>

          {editing && <WebhookSheet webhook={data} onSaved={reload} onClose={() => setEditing(false)} />}
        </>
      )}

      <ConfirmAction
        open={asking === 'pause'}
        onOpenChange={() => setAsking(null)}
        title={t('webhooks.pause.title', 'Pause this webhook?')}
        description={t('webhooks.pause.description', 'Nothing is sent until you resume it. What happens meanwhile, and what is still waiting to be sent, is not sent later.')}
        confirmLabel={t('webhooks.pause', 'Pause')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={pause}
        variant="default"
      />
      <ConfirmAction
        open={asking === 'secret'}
        onOpenChange={() => setAsking(null)}
        title={t('webhooks.replace.title', 'Replace the secret?')}
        description={t('webhooks.replace.description', 'You get a new one to put in the program. The old one goes on working for 3 days, so nothing is missed.')}
        confirmLabel={t('webhooks.replace', 'Replace secret')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={replace}
        variant="default"
      />
      <ConfirmAction
        open={asking === 'delete'}
        onOpenChange={() => setAsking(null)}
        title={t('webhooks.delete.title', 'Delete this webhook?')}
        description={t('webhooks.delete.description', 'The program hears nothing more from {product}, and the list of what was sent goes too. This cannot be undone.')}
        confirmLabel={t('webhooks.delete', 'Delete webhook')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={remove}
        variant="destructive"
      />

      <Dialog open={secret !== null} onOpenChange={(open) => !open && setSecret(null)}>
        <DialogContent className="grid-cols-[minmax(0,1fr)] sm:max-w-[36rem]" closeLabel={t('connections.new.close', 'Close')}>
          <DialogHeader>
            <DialogTitle>{t('webhooks.replaced.title', 'The new secret')}</DialogTitle>
            <DialogDescription>{t('webhooks.replaced.description', 'Put it in the program within 3 days. Until then the old one works too.')}</DialogDescription>
          </DialogHeader>
          {secret !== null && <WebhookSecret secret={secret} />}
          <DialogFooter>
            <Button onClick={() => setSecret(null)}>{t('connections.made.done', 'Done')}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

/** One thing that was sent: what, when and what came back; every attempt when opened. */
function Delivery({ delivery, title, sending, onAgain }: { delivery: WebhookDelivery; title: string; sending: boolean; onAgain: (() => void) | null }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const [open, setOpen] = useState(false);
  const last = delivery.attempts.at(-1);
  const next = dates.dateTime(delivery.next_attempt_at);

  return (
    <li className="py-2 text-sm" data-testid="webhook-delivery">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <button
          type="button"
          aria-expanded={open}
          onClick={() => setOpen((now) => !now)}
          className="flex min-h-10 min-w-0 flex-1 items-center gap-2 text-start max-sm:min-h-12 max-sm:basis-full"
        >
          <Icon name="chevron-down" size={16} className={`shrink-0 text-muted-foreground transition-transform ${open ? 'rotate-180' : ''}`} />
          <span className="min-w-0">
            <span className="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium">
              {title}
              {delivery.status === 'sent' ? (
                <Badge variant="success">{t('webhooks.delivery.sent', 'Got through')}</Badge>
              ) : delivery.status === 'failed' ? (
                <Badge variant="destructive">{t('webhooks.delivery.failed', 'Didn’t get through')}</Badge>
              ) : (
                <Badge variant="warning">{delivery.attempts.length === 0 ? t('webhooks.delivery.waiting', 'Waiting') : t('webhooks.delivery.trying', 'Still trying')}</Badge>
              )}
            </span>
            <span className="block text-muted-foreground">
              {[dates.dateTime(delivery.happened_at), last === undefined ? null : answerText(last, t)].filter((part) => part !== null).join(' · ')}
            </span>
          </span>
        </button>
        {onAgain !== null && (
          <Button variant="outline" size="sm" loading={sending} onClick={onAgain}>
            {t('webhooks.again', 'Send again')}
          </Button>
        )}
      </div>
      {open && (
        <div className="space-y-2 ps-6 pt-2 pb-1 text-muted-foreground">
          {delivery.attempts.length === 0 ? (
            <p>{t('webhooks.delivery.none', 'Not sent yet.')}</p>
          ) : (
            <ol className="space-y-1">
              {delivery.attempts.map((attempt, i) => (
                <li key={i}>
                  {[dates.dateTime(attempt.at), answerText(attempt, t), t('webhooks.delivery.took', '{ms} ms', { ms: attempt.ms })].filter((part) => part !== null).join(' · ')}
                </li>
              ))}
            </ol>
          )}
          {delivery.status === 'pending' && delivery.attempts.length > 0 && next !== null && (
            <p>{t('webhooks.delivery.next', 'Next try: {when}', { when: next })}</p>
          )}
          <p>
            {t('webhooks.delivery.id', 'Its id, the same each time it is sent:')} <code dir="ltr" className="break-all">{delivery.message_id}</code>
          </p>
        </div>
      )}
    </li>
  );
}

function Fact({ label, wide = false, children }: { label: string; wide?: boolean; children: ReactNode }) {
  return (
    <div className={wide ? 'col-span-full' : undefined}>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="mt-0.5 font-medium">{children}</dd>
    </div>
  );
}
