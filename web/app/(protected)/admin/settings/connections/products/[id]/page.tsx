'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { use, useState, type ReactNode } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { CONNECTIONS_MANAGE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { ago } from '../../connections-shared';
import { ConnectProductSheet } from '../../connect-product-sheet';
import {
  ConnectionBadge,
  recordTypeText,
  stateText,
  words,
  type ConnectionDetail,
  type OfferedProduct,
  type SyncLogLine,
  type UnsureRecord,
} from '../../products-shared';

/**
 * A connected product's page (WHIT-1583, design section 46 §6.1, §9): its state
 * in words, the first-sync preview to accept, what syncs and when it last did,
 * and the log of what happened, with Sync now, Pause, Sign in again and
 * Disconnect.
 */
export default function ConnectionPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const t = useTranslation('admin');
  const productRefusal = useAdminResponseRefusal();
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const router = useRouter();
  const { addToast } = useToast();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const [asking, setAsking] = useState<'disconnect' | 'delete' | null>(null);
  const [sending, setSending] = useState<UnsureRecord | null>(null);
  const [linking, setLinking] = useState<UnsureRecord | null>(null);
  const [leaving, setLeaving] = useState<UnsureRecord | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [signingIn, setSigningIn] = useState(false);
  const [older, setOlder] = useState<SyncLogLine[]>([]);
  const path = `/api/v1/connections/products/${encodeURIComponent(id)}`;

  const connection = useFetch<ConnectionDetail | 'missing'>(async () => {
    const response = await apiFetch(path);
    if (response.status === 404) return 'missing';
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: ConnectionDetail }).data;
  }, [id]);
  const offered = useFetch<OfferedProduct[]>(async () => {
    const response = await apiFetch('/api/v1/connections/products');
    if (!response.ok) return [];
    return ((await response.json()) as { offered: OfferedProduct[] }).offered;
  }, []);

  if (!capabilitiesLoading && !has(CONNECTIONS_MANAGE)) {
    return <AccessDenied description={t('products.accessDenied', 'You need permission to connect products to open this page. An owner can give it to you.')} />;
  }

  const data = connection.data === 'missing' ? null : connection.data;
  const product = data === null ? undefined : (offered.data ?? []).find((p) => p.key === data.provider);

  const act = async (what: string, request: string, failed: string, init: RequestInit = { method: 'POST' }): Promise<boolean> => {
    setBusy(what);
    try {
      const response = await apiFetch(request, init);
      if (!response.ok) {
        addToast(await productRefusal(response, failed), 'error');
        return false;
      }
      return true;
    } catch {
      addToast(failed, 'error');
      return false;
    } finally {
      setBusy(null);
    }
  };
  const reload = () => {
    setOlder([]);
    void connection.refetchSilent();
  };
  const run = async (what: 'accept' | 'sync' | 'pause' | 'resume' | 'disconnect', done: string, failed: string) => {
    if (await act(what, `${path}/${what}`, failed)) {
      addToast(done, 'success');
      reload();
    }
  };
  const remove = async () => {
    if (await act('delete', path, t('products.delete.failed', 'It could not be deleted. Try again.'), { method: 'DELETE' })) {
      addToast(t('products.delete.done', 'Connection deleted'), 'success');
      router.push('/admin/settings/connections');
    }
  };
  const unsureName = (record: UnsureRecord) => record.name ?? t('products.unsure.unnamed', 'A record you can’t open');
  const sendAgain = async (record: UnsureRecord) => {
    if (await act('again', `${path}/unsure/${record.id}/send`, t('products.unsure.failed', 'It could not be sent. Try again.'))) {
      addToast(t('products.unsure.done', 'Sending it now'), 'success');
    }
    reload();
  };
  const linkFound = async (record: UnsureRecord) => {
    const init = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ found: record.found?.id }) };
    if (await act('link', `${path}/unsure/${record.id}/link`, t('products.unsure.linkFailed', 'It could not be linked. Try again.'), init)) {
      addToast(t('products.unsure.linkDone', 'Linked'), 'success');
    }
    reload();
  };
  const leave = async (record: UnsureRecord) => {
    if (await act('leave', `${path}/unsure/${record.id}/leave`, t('products.unsure.leaveFailed', 'That didn’t work. Try again.'))) {
      addToast(t('products.unsure.leaveDone', 'Left out'), 'success');
    }
    reload();
  };
  const log = [...(data?.log ?? []), ...older];
  const showOlder = async () => {
    const response = await apiFetch(`${path}/log?before=${log.at(-1)?.id ?? 0}`);
    if (!response.ok) return;
    const more = ((await response.json()) as { data: SyncLogLine[] }).data;
    setOlder((now) => [...now, ...more]);
  };

  const running = data !== null && (data.status === 'active' || data.status === 'failing');
  let main: ReactNode = null;
  if (data?.status === 'preview') {
    main = (
      <Button loading={busy === 'accept'} onClick={() => run('accept', t('products.accept.done', 'Syncing has started'), t('products.accept.failed', 'It could not be started. Try again.'))} data-testid="product-accept">
        {t('products.accept', 'Accept and start syncing')}
      </Button>
    );
  } else if (data?.status === 'needs_sign_in' && product) {
    main = <Button onClick={() => setSigningIn(true)} data-testid="product-sign-in">{t('products.signIn', 'Sign in again')}</Button>;
  } else if (running) {
    main = (
      <Button loading={busy === 'sync'} onClick={() => run('sync', t('products.sync.done', 'Syncing now'), t('products.sync.failed', 'It could not sync now. Try again in a minute.'))} data-testid="product-sync">
        {t('products.sync', 'Sync now')}
      </Button>
    );
  } else if (data?.status === 'paused') {
    main = (
      <Button loading={busy === 'resume'} onClick={() => run('resume', t('products.resume.done', 'Syncing again'), t('products.resume.failed', 'It could not be resumed. Try again.'))} data-testid="product-resume">
        {t('products.resume', 'Resume')}
      </Button>
    );
  }

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader
        title={data?.name ?? t('products.title', 'Connected products')}
        description={data === null ? undefined : stateText(data, t, dates)}
        breadcrumb={
          <Link href="/admin/settings/connections" className="text-sm text-link hover:underline max-sm:hidden">
            {t('connections.title', 'Connections')}
          </Link>
        }
        action={main ?? undefined}
      />

      {(connection.error || connection.data === 'missing') && (
        <Alert variant="destructive">
          <AlertDescription>
            {connection.data === 'missing'
              ? t('products.notFound', 'There is no such connection here. It may have been deleted.')
              : t('products.page.loadFailed', 'This connection could not be loaded. Reload the page to try again.')}
          </AlertDescription>
        </Alert>
      )}
      {connection.loading && data === null && connection.data !== 'missing' && <Skeleton className="h-64 w-full" />}

      {data !== null && (
        <>
          {data.last_error !== null && (data.status === 'needs_sign_in' || data.status === 'failing') && (
            <Alert variant="destructive" data-testid="product-problem">
              <AlertDescription dir="auto">{data.last_error}</AlertDescription>
            </Alert>
          )}

          <dl className="grid grid-cols-2 gap-x-8 gap-y-4 text-sm sm:grid-cols-3">
            <Fact label={t('products.product', 'Product')}>{words(data.product, language, data.provider)}</Fact>
            <Fact label={t('products.account', 'Account')}><span dir="auto">{data.account ?? '—'}</span></Fact>
            <Fact label={t('webhooks.state', 'State')}>
              {data.status === 'active' ? t('products.badge.active', 'Working') : <ConnectionBadge status={data.status} />}
            </Fact>
            <Fact label={t('products.lastSync', 'Last synced')}>{data.last_sync_at === null ? t('webhooks.lastTaken.never', 'Nothing yet') : ago(data.last_sync_at, t, dates)}</Fact>
            <Fact label={t('products.links', 'Records linked')}><span dir="ltr" className="font-mono">{data.links}</span></Fact>
          </dl>

          {data.status === 'preview' && (
            <Card className="border border-border bg-card shadow-sm" data-testid="product-preview">
              <CardHeader>
                <CardTitle className="text-base">{t('products.preview.title', 'The first sync')}</CardTitle>
              </CardHeader>
              <CardContent className="space-y-3 text-sm">
                {data.preview === null || Object.keys(data.preview).length === 0 ? (
                  <p className="text-muted-foreground">{t('products.preview.waiting', '{product} is looking at what would sync. This takes a minute; reload the page to see it.')}</p>
                ) : (
                  <ul className="space-y-2">
                    {Object.entries(data.preview).map(([key, counts]) => (
                      <li key={key}>
                        <span className="font-medium">
                          {counts.direction === 'in'
                            ? t('products.preview.in', '{records} into {product}', { records: recordTypeText(counts.record_type, t) })
                            : t('products.preview.out', '{records} from {product}', { records: recordTypeText(counts.record_type, t) })}
                        </span>
                        {': '}
                        {counts.direction === 'in'
                          ? t('products.preview.inCounts', '{matched} matched with ones you have, {created} new, {skipped} left out', { matched: counts.matched, created: counts.created, skipped: counts.skipped })
                          : t('products.preview.outCounts', '{created} would be sent', { created: counts.created })}
                        {counts.at_least && ` ${t('products.preview.more', '(and more)')}`}
                      </li>
                    ))}
                  </ul>
                )}
                <p className="text-muted-foreground">{t('products.preview.note', 'Nothing has been written yet. Nothing is ever deleted in either product: a record deleted on one side is only unlinked.')}</p>
              </CardContent>
            </Card>
          )}

          {data.unsure.length > 0 && (
            <section aria-labelledby="product-unsure" className="space-y-3">
              <h2 id="product-unsure" className="text-lg font-semibold">{t('products.unsure', 'Please check these')}</h2>
              <p className="text-sm text-muted-foreground">
                {t('products.unsure.note', 'We don’t know whether these reached {product}. Look there first. They are not sent again by themselves.', { product: words(data.product, language, data.provider) })}
              </p>
              <ul className="divide-y divide-border rounded-lg border border-border" data-testid="product-unsure">
                {data.unsure.map((record) => (
                  <li key={record.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                    <span>
                      {record.name !== null && record.record_type === 'contact' ? (
                        <Link href={`/contacts/${record.whity_id}`} dir="auto" className="text-link hover:underline">{record.name}</Link>
                      ) : (
                        <span dir="auto">{unsureName(record)}</span>
                      )}
                      {record.found !== null && (
                        <span className="block text-muted-foreground">
                          {t('products.unsure.found', '{product} has one that looks the same: {name}', { product: words(data.product, language, data.provider), name: record.found.name ?? record.found.id })}
                        </span>
                      )}
                      {record.twice && (
                        <span className="block text-muted-foreground">
                          {t('products.unsure.twice', '{product} has this more than once. Keep one there, and change something in it so it comes in again.', { product: words(data.product, language, data.provider) })}
                        </span>
                      )}
                    </span>
                    <span className="flex flex-wrap gap-2">
                      {running && record.found !== null && (
                        <Button variant="outline" disabled={busy !== null} onClick={() => setLinking(record)}>{t('products.unsure.link', 'It’s already there')}</Button>
                      )}
                      {running && !record.twice && (
                        <Button variant="outline" disabled={busy !== null} onClick={() => setSending(record)}>{t('products.unsure.send', 'Send it again')}</Button>
                      )}
                      <Button variant="ghost" className="max-sm:w-full max-sm:justify-start max-sm:px-0" disabled={busy !== null} onClick={() => setLeaving(record)}>{t('products.unsure.leave', 'Leave it, don’t send')}</Button>
                    </span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          {data.not_sent.length > 0 && (
            <section aria-labelledby="product-not-sent" className="space-y-3">
              <h2 id="product-not-sent" className="text-lg font-semibold">{t('products.notSent', 'Changes that weren’t sent')}</h2>
              <p className="text-sm text-muted-foreground">
                {t('products.notSent.note', '{product} gave no answer three times, so these were set aside and the others went on.', { product: words(data.product, language, data.provider) })}
              </p>
              <ul className="divide-y divide-border rounded-lg border border-border" data-testid="product-not-sent">
                {data.not_sent.map((record) => (
                  <li key={record.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                    <span>
                      {record.name !== null && record.record_type === 'contact' ? (
                        <Link href={`/contacts/${record.whity_id}`} dir="auto" className="text-link hover:underline">{record.name}</Link>
                      ) : (
                        <span dir="auto">{unsureName(record)}</span>
                      )}
                    </span>
                    <span className="flex flex-wrap gap-2">
                      {running && (
                        <Button variant="outline" disabled={busy !== null} onClick={() => void sendAgain(record)}>{t('products.notSent.again', 'Try again')}</Button>
                      )}
                      <Button variant="ghost" className="max-sm:w-full max-sm:justify-start max-sm:px-0" disabled={busy !== null} onClick={() => void leave(record)}>{t('products.unsure.leave', 'Leave it, don’t send')}</Button>
                    </span>
                  </li>
                ))}
              </ul>
            </section>
          )}

          <section aria-labelledby="product-jobs" className="space-y-3">
            <h2 id="product-jobs" className="text-lg font-semibold">{t('products.jobs', 'What syncs')}</h2>
            <ul className="divide-y divide-border rounded-lg border border-border" data-testid="product-jobs">
              {data.jobs.map((job) => (
                <li key={job.key} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                  <span className="font-medium">{words(job.label, language, job.key)}</span>
                  <span className="text-muted-foreground">
                    {job.failures > 0
                      ? t('products.job.failing', 'Trying again soon')
                      : job.last_success_at === null
                        ? t('webhooks.lastTaken.never', 'Nothing yet')
                        : ago(job.last_success_at, t, dates)}
                  </span>
                </li>
              ))}
            </ul>
          </section>

          <section aria-labelledby="product-log" className="space-y-3">
            <h2 id="product-log" className="text-lg font-semibold">{t('products.log', 'What happened')}</h2>
            {log.length === 0 ? (
              <p className="text-sm text-muted-foreground">{t('products.log.empty', 'Nothing yet.')}</p>
            ) : (
              <ul className="divide-y divide-border rounded-lg border border-border" data-testid="product-log">
                {log.map((line) => (
                  <li key={line.id} className="flex min-h-12 flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm">
                    <span className={line.level === 'error' ? 'text-error-text' : undefined} dir="auto">{logText(line, t)}</span>
                    <span className="whitespace-nowrap text-muted-foreground">{line.created_at === null ? '' : ago(line.created_at, t, dates)}</span>
                  </li>
                ))}
              </ul>
            )}
            {log.length > 0 && log.length % 25 === 0 && (
              <Button variant="outline" onClick={showOlder}>{t('products.log.older', 'Show older')}</Button>
            )}
          </section>

          <div className="flex flex-wrap gap-2 border-t border-border pt-6">
            {running && (
              <Button variant="outline" loading={busy === 'pause'} onClick={() => run('pause', t('products.pause.done', 'Paused'), t('products.pause.failed', 'It could not be paused. Try again.'))}>
                {t('products.pause', 'Pause')}
              </Button>
            )}
            {product && data.status !== 'disconnected' && data.status !== 'needs_sign_in' && (
              <Button variant="outline" onClick={() => setSigningIn(true)}>{t('products.signIn', 'Sign in again')}</Button>
            )}
            {data.status !== 'disconnected' ? (
              <Button variant="outline" onClick={() => setAsking('disconnect')} data-testid="product-disconnect">{t('products.disconnect', 'Disconnect')}</Button>
            ) : (
              <Button variant="outline" onClick={() => setAsking('delete')} data-testid="product-delete">{t('products.delete', 'Delete')}</Button>
            )}
          </div>
        </>
      )}

      {signingIn && product && data !== null && (
        <ConnectProductSheet product={product} connectionId={data.id} onClose={() => setSigningIn(false)} onConnected={() => { setSigningIn(false); reload(); }} />
      )}
      <ConfirmAction
        open={asking === 'disconnect'}
        onOpenChange={() => setAsking(null)}
        title={t('products.disconnect.title', 'Disconnect {name}?', { name: data?.name ?? '' })}
        description={t('products.disconnect.description', 'Syncing stops and {product} forgets the sign-in. Everything already synced stays in both products. You can connect it again later.')}
        confirmLabel={t('products.disconnect', 'Disconnect')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={() => run('disconnect', t('products.disconnect.done', 'Disconnected'), t('products.disconnect.failed', 'It could not be disconnected. Try again.'))}
      />
      <ConfirmAction
        open={sending !== null}
        onOpenChange={() => setSending(null)}
        title={t('products.unsure.title', 'Send {name} again?', { name: sending === null ? '' : unsureName(sending) })}
        description={t('products.unsure.description', 'If {product} has it already, it will be there twice.', { product: data === null ? '' : words(data.product, language, data.provider) })}
        confirmLabel={t('products.unsure.send', 'Send it again')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={() => (sending === null ? undefined : sendAgain(sending))}
      />
      <ConfirmAction
        open={linking !== null}
        onOpenChange={() => setLinking(null)}
        title={t('products.unsure.linkTitle', 'Link {name} with this one?', { name: linking === null ? '' : unsureName(linking) })}
        description={t('products.unsure.linkDescription', 'In {product}: {name}. From now on, changes to one go to the other.', { product: data === null ? '' : words(data.product, language, data.provider), name: linking?.found?.name ?? linking?.found?.id ?? '' })}
        variant="default"
        confirmLabel={t('products.unsure.linkConfirm', 'Link them')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={() => (linking === null ? undefined : linkFound(linking))}
      />
      <ConfirmAction
        open={leaving !== null}
        onOpenChange={() => setLeaving(null)}
        title={t('products.unsure.leaveTitle', 'Don’t send {name}?', { name: leaving === null ? '' : unsureName(leaving) })}
        description={t('products.unsure.leaveDescription', 'It stays in Whity, and later changes to it aren’t sent to {product} either.', { product: data === null ? '' : words(data.product, language, data.provider) })}
        confirmLabel={t('products.unsure.leave', 'Leave it, don’t send')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={() => (leaving === null ? undefined : leave(leaving))}
      />
      <ConfirmAction
        open={asking === 'delete'}
        onOpenChange={() => setAsking(null)}
        title={t('products.delete.title', 'Delete this connection?')}
        description={t('products.delete.description', 'Its log and which records were linked go too. The records themselves stay. This cannot be undone.')}
        confirmLabel={t('products.delete', 'Delete')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={remove}
      />
    </div>
  );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="space-y-1">
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/** One line of the log in words; the connector's own sentence where it gave one. */
function logText(line: SyncLogLine, t: TranslateFn): string {
  if (line.kind === 'run' && line.counts !== null && line.level === 'info') {
    return t('products.log.run', '{records}: {created} new, {updated} changed, {linked} matched, {failed} could not sync', {
      records: recordTypeText(line.record_type, t),
      created: line.counts.created ?? 0,
      updated: line.counts.updated ?? 0,
      linked: line.counts.linked ?? 0,
      failed: line.counts.failed ?? 0,
    });
  }
  if (line.kind === 'record' && line.external_id !== null) {
    return t('products.log.record', '{id}: {why}', { id: line.external_id, why: line.message ?? '' });
  }
  return line.message ?? line.kind;
}
