'use client';

import { Suspense, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useTranslation } from '@whity/features/i18n';
import { AdminHeader } from '@/components/admin/admin-header';
import { Button } from '@whity/ui/button';
import { Skeleton } from '@whity/ui/skeleton';
import type { WhityIdConnection } from '@/components/admin/whity-id-connect-card';
import { useWhityIdRefusal } from '@/components/admin/use-whity-id-refusal';

const SETTINGS = '/admin/settings/sso';

/**
 * Where Whity ID returns an operator who pressed Connect to Whity ID (WHIT-1623). The code and
 * state go to this installation's API, signed in as the same operator; the server claims the
 * code with its PKCE verifier, saves the single sign-on provider and checks it. The result shows
 * here, in plain words.
 */
function WhityIdConnectedInner() {
  const t = useTranslation('admin');
  const why = useWhityIdRefusal();
  const params = useSearchParams();
  // The answer comes before the page's words have loaded, so it is worded when it is shown.
  const [failed, setFailed] = useState<'cancelled' | { answer: unknown; status?: number } | null>(null);
  const [result, setResult] = useState<WhityIdConnection | null>(null);
  const sent = useRef(false);

  useEffect(() => {
    if (sent.current) return;
    sent.current = true;

    const code = params.get('code');
    const state = params.get('state');
    const refused = params.get('error');

    if (refused || !code || !state) {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- runs once, on arrival
      setFailed(refused === 'access_denied' ? 'cancelled' : { answer: null });
      return;
    }

    void (async () => {
      const { data, error: completeError, response: answered } = await api.POST('/api/v1/whity-id/connect/complete', {
        body: { code, state },
      });
      if (!data) {
        setFailed({ answer: completeError, status: answered.status });
        return;
      }
      setResult(data.data as WhityIdConnection);
    })();
  }, [params]);

  const error =
    failed === null
      ? null
      : failed === 'cancelled'
        ? t('settings.whityId.connected.denied', 'Connecting was cancelled in Whity ID. Nothing changed here.')
        : why(failed.answer, t('settings.whityId.connected.failed', 'Whity ID did not connect this installation. Connect again.'), failed.status);

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 pb-16 md:px-0">
      <AdminHeader title={t('settings.whityId.connected.title', 'Connect to Whity ID')} />
      {error ? (
        <div className="space-y-4">
          <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-destructive">
            {error}
          </p>
          <Button asChild variant="outline">
            <Link href={SETTINGS}>{t('settings.whityId.connected.back', 'Back to sign-in settings')}</Link>
          </Button>
        </div>
      ) : result ? (
        <div className="space-y-4" data-testid="whity-id-connected-result">
          <p role="status">
            {result.status === 'connected'
              ? t(
                  'settings.whityId.connected.done',
                  'Connected. Your team can sign in with Whity ID, and AI apps can connect to this installation.'
                )
              : t(
                  'settings.whityId.connected.saved',
                  'Connected, but Whity ID has not verified this installation yet.'
                )}
          </p>
          {result.status !== 'connected' && result.reason && (
            <p className="text-sm text-muted-foreground">{result.reason}</p>
          )}
          <Button asChild>
            <Link href={SETTINGS}>{t('settings.whityId.connected.back', 'Back to sign-in settings')}</Link>
          </Button>
        </div>
      ) : (
        <div className="space-y-3" role="status" aria-live="polite">
          <p>{t('settings.whityId.connected.finishing', 'Connecting this installation to Whity ID…')}</p>
          <Skeleton className="h-10 w-64" />
        </div>
      )}
    </div>
  );
}

export default function WhityIdConnectedPage() {
  return (
    <Suspense fallback={<Skeleton className="mx-auto h-64 max-w-3xl" />}>
      <WhityIdConnectedInner />
    </Suspense>
  );
}
