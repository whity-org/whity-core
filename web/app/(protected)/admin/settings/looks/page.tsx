'use client';

/**
 * Settings › Compare looks (WHIT-1819, docs/design/55-compare-two-looks.md):
 * the operator starts a comparison, reads what it shows, stops it, and makes
 * one look the normal one. Nothing here is decided by itself.
 */
import { useState } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { resolveText } from '@whity/plugin-sdk';
import { AreaError } from '@whity/ui/page-states';
import { AdminHeader } from '@/components/admin/admin-header';
import { LookResult, type Comparison, type Result } from '@/components/looks/look-result';
import { LookStart, dayAhead, type Skin } from '@/components/looks/look-start';
import { AccessDenied } from '@/components/ui/access-denied';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useRefreshBranding } from '@/lib/branding-context';
import { ForbiddenError } from '@/lib/forbidden';
import { useToast } from '@/lib/toast-context';

type Asking = { comparison: Comparison; choose: string | null };

export default function LooksPage() {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const refreshBranding = useRefreshBranding();
  const [asking, setAsking] = useState<Asking | null>(null);
  const { data, loading, forbidden, refetch } = useFetch<{ comparisons: Comparison[]; skins: Skin[] }>(async () => {
    const [list, themes] = await Promise.all([api.GET('/api/v1/look-comparisons'), api.GET('/api/v1/themes')]);
    if (list.response.status === 403) throw new ForbiddenError();
    if (!list.data || !themes.data) throw new Error('failed');
    return { comparisons: list.data.data, skins: themes.data.data.skins?.items ?? [] };
  }, []);

  if (forbidden) return <AccessDenied description={t('looks.denied', 'Only the operator of this installation can compare looks.')} />;
  if (loading) return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;

  const header = (
    <AdminHeader
      title={t('looks.title', 'Compare looks')}
      description={t('looks.lead', 'Give people one of two looks, let them try the other, and see which one they keep. Nothing changes for everybody until you choose.')}
    />
  );
  if (!data) {
    return (
      <div>
        {header}
        <Failed onRetry={() => void refetch()} />
      </div>
    );
  }

  const running = data.comparisons.find((one) => one.status === 'running');

  const act = async ({ comparison, choose }: Asking) => {
    const path = { params: { path: { id: comparison.id } } };
    const { response } =
      choose === null
        ? await api.POST('/api/v1/look-comparisons/{id}/stop', path)
        : await api.POST('/api/v1/look-comparisons/{id}/choose', { ...path, body: { skin: choose } });
    if (!response.ok) {
      addToast(t('looks.didNot', 'That didn’t work. Try again.'), 'error');
      return;
    }
    setAsking(null);
    addToast(choose === null ? t('looks.stopped', 'Stopped. Everybody has the normal look again.') : t('looks.chosen', 'This is the normal look now.'), 'success');
    await Promise.all([refetch(), refreshBranding()]);
  };

  return (
    <div className="grid gap-6">
      {header}
      {!running && data.skins.length >= 2 && <LookStart skins={data.skins} onStarted={() => void refetch()} />}
      {!running && data.skins.length < 2 && (
        <Alert>
          <AlertDescription>{t('looks.oneSkin', 'This installation has fewer than two looks, so there is nothing to compare.')}</AlertDescription>
        </Alert>
      )}
      {data.comparisons.map((one) => (
        <One key={one.id} comparison={one} ask={setAsking} />
      ))}
      <Confirm asking={asking} onClose={() => setAsking(null)} onConfirm={act} />
    </div>
  );
}

function Failed({ onRetry }: { onRetry: () => void }) {
  const t = useTranslation('admin');
  return <AreaError message={t('looks.failed', 'This didn’t load. Check your connection and try again.')} retryLabel={t('looks.retry', 'Try again')} onRetry={onRetry} />;
}

function Confirm({ asking, onClose, onConfirm }: { asking: Asking | null; onClose: () => void; onConfirm: (asking: Asking) => Promise<void> }) {
  const t = useTranslation('admin');
  const language = useLanguageCode() ?? 'en';
  const choose = asking?.choose ?? null;
  const name = choose === null ? '' : (resolveText(asking?.comparison.looks.find((look) => look.skin === choose)?.name, language) ?? choose);
  const stop = choose === null;
  return (
    <ConfirmAction
      open={asking !== null}
      onOpenChange={(open) => !open && onClose()}
      variant={stop ? 'destructive' : 'default'}
      title={stop ? t('looks.stop.title', 'Stop the comparison?') : t('looks.choose.title', 'Make “{look}” the normal look?', { look: name })}
      description={
        stop
          ? t('looks.stop.text', 'Everybody has the normal look again on their next page. What was counted so far stays, and you can still choose a look afterwards.')
          : t('looks.choose.text', 'Everybody has it from their next page, and the comparison ends.')
      }
      confirmLabel={stop ? t('looks.stop.do', 'Stop now') : t('looks.choose.do', 'Make it the normal look')}
      cancelLabel={t('looks.cancel', 'Cancel')}
      onConfirm={() => (asking ? onConfirm(asking) : undefined)}
    />
  );
}

/** One comparison, running or ended, with what it shows. */
function One({ comparison, ask }: { comparison: Comparison; ask: (asking: Asking) => void }) {
  const t = useTranslation('admin');
  const language = useLanguageCode() ?? 'en';
  const dates = useDateDisplay();
  const running = comparison.status === 'running';
  const {
    data: result,
    loading,
    refetch,
  } = useFetch<Result>(async () => {
    const { data } = await api.GET('/api/v1/look-comparisons/{id}/result', { params: { path: { id: comparison.id } } });
    if (!data) throw new Error('failed');
    return data.data;
  }, [comparison.id, comparison.status]);
  const status = {
    running: t('looks.status.running', 'Running'),
    stopped: t('looks.status.stopped', 'Stopped'),
    chosen: t('looks.status.chosen', 'Ended, a look was chosen'),
  }[comparison.status];

  return (
    <Card data-testid={`comparison-${comparison.id}`}>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2">
          {comparison.looks.map((look) => `${resolveText(look.name, language) ?? look.skin} ${look.share}%`).join(' · ')}
          <Badge variant={running ? 'default' : 'secondary'}>{status}</Badge>
        </CardTitle>
        <CardDescription>{t('looks.dates', '{from} to {to}', { from: dates.date(comparison.starts_on) ?? comparison.starts_on, to: dates.date(comparison.ends_on) ?? comparison.ends_on })}</CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {running && comparison.ends_on < dayAhead(0) && (
          <Alert>
            <AlertDescription>{t('looks.over', 'The last day has passed. Everybody keeps their look until you choose one or stop.')}</AlertDescription>
          </Alert>
        )}
        {loading && <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />}
        {!loading && (result ? <LookResult comparison={comparison} result={result} /> : <Failed onRetry={() => void refetch()} />)}
        {comparison.status !== 'chosen' && (
          <div className="flex flex-wrap gap-2">
            {comparison.looks.map((look) => (
              <Button key={look.skin} variant="outline" onClick={() => ask({ comparison, choose: look.skin })}>
                {t('looks.choose.button', 'Make “{look}” the normal look', { look: resolveText(look.name, language) ?? look.skin })}
              </Button>
            ))}
            {running && (
              <Button variant="destructive" onClick={() => ask({ comparison, choose: null })}>
                {t('looks.stop.do', 'Stop now')}
              </Button>
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
