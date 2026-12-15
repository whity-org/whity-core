'use client';

import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { Badge } from '@whity/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { navigateExternal } from '@/lib/external-navigate';

/** What GET /api/v1/whity-id/connection answers (never a secret). */
export interface WhityIdConnection {
  connected: boolean;
  whity_id: string;
  return_uri: string;
  set_by_environment: boolean;
  environment_issuer?: string | null;
  issuer?: string;
  client_id?: string;
  instance_id?: string | null;
  provider_id?: number | null;
  connected_at?: string;
  status?: string | null;
  reason?: string | null;
  checked_at?: string | null;
  switched_off?: boolean;
}

type Toast = (m: string, t: 'success' | 'error' | 'info' | 'warning') => void;

function errorText(error: unknown, fallback: string): string {
  if (error && typeof error === 'object' && 'error' in error) {
    const value = (error as { error?: unknown }).error;
    if (typeof value === 'string' && value !== '') return value;
  }
  return fallback;
}

/**
 * Connect to Whity ID (WHIT-1623), on the operator's single sign-on page.
 *
 * One press registers this installation in Whity ID: Whity ID sign-in for staff, and OAuth for
 * AI apps at /mcp. The secret goes server to server and is never shown. When the server's own
 * configuration (MCP_OAUTH_ISSUER) names the issuer, that wins and this card says so.
 */
export function WhityIdConnectCard({
  addToast,
  onChanged,
}: {
  addToast: Toast;
  onChanged?: () => void;
}) {
  const t = useTranslation('admin');
  const { dateTime } = useDateDisplay();
  const [busy, setBusy] = useState<null | 'connect' | 'check' | 'disconnect'>(null);
  const [confirming, setConfirming] = useState(false);

  const { data, error, refetch } = useFetch<WhityIdConnection>(async () => {
    const { data: body, error: getError } = await api.GET('/api/v1/whity-id/connection');
    if (!body) {
      throw new Error(
        errorText(getError, t('settings.whityId.error.load', 'Could not load the Whity ID connection.'))
      );
    }
    return body.data as WhityIdConnection;
  }, []);

  const checkedAt = dateTime(data?.checked_at);

  const connect = async () => {
    setBusy('connect');
    try {
      const { data: body, error: postError } = await api.POST('/api/v1/whity-id/connect');
      if (!body) {
        addToast(errorText(postError, t('settings.whityId.error.connect', 'Could not start connecting.')), 'error');
        return;
      }
      navigateExternal(body.data.url);
    } finally {
      setBusy(null);
    }
  };

  const check = async () => {
    setBusy('check');
    try {
      const { data: body, error: postError } = await api.POST('/api/v1/whity-id/check');
      if (!body) {
        addToast(errorText(postError, t('settings.whityId.error.check', 'Could not check the connection.')), 'error');
        return;
      }
      addToast(t('settings.whityId.toast.checked', 'Checked with Whity ID.'), 'success');
      refetch();
    } finally {
      setBusy(null);
    }
  };

  const disconnect = async () => {
    setBusy('disconnect');
    try {
      const { data: body, error: deleteError } = await api.DELETE('/api/v1/whity-id/connection');
      if (!body) {
        addToast(errorText(deleteError, t('settings.whityId.error.disconnect', 'Could not disconnect.')), 'error');
        return;
      }
      addToast(
        body.data.switched_off
          ? t('settings.whityId.toast.disconnected', 'Disconnected from Whity ID.')
          : t(
              'settings.whityId.toast.disconnectedHere',
              'Disconnected here. Whity ID could not be told, so switch the instance off in its Developer › Instances page.'
            ),
        body.data.switched_off ? 'success' : 'warning'
      );
      setConfirming(false);
      refetch();
      onChanged?.();
    } finally {
      setBusy(null);
    }
  };

  if (error) {
    return null; // Non-fatal: the providers below still work.
  }

  const statusLabel = (status?: string | null): string => {
    switch (status) {
      case 'connected':
        return t('settings.whityId.status.connected', 'Connected');
      case 'waiting':
        return t('settings.whityId.status.waiting', 'Waiting for your settings');
      case 'check_failed':
        return t('settings.whityId.status.checkFailed', 'Check failed');
      case 'switched_off':
        return t('settings.whityId.status.switchedOff', 'Switched off');
      case 'unreachable':
        return t('settings.whityId.status.unreachable', 'Could not reach Whity ID');
      case 'provider_missing':
        return t('settings.whityId.status.providerMissing', 'Sign-in provider removed');
      default:
        return t('settings.whityId.status.notChecked', 'Not checked yet');
    }
  };

  return (
    <Card className="border border-border bg-card shadow-sm" data-testid="whity-id-card">
      <CardHeader>
        <CardTitle>{t('settings.whityId.title', 'Whity ID')}</CardTitle>
        <CardDescription>
          {t(
            'settings.whityId.description',
            'Let your team sign in with Whity ID, and AI apps such as Claude connect to this installation by signing in.'
          )}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {data === null ? (
          <div className="h-10 w-64 animate-pulse rounded-md bg-muted/40" />
        ) : (
          <>
            {data.set_by_environment && (
              <p className="text-sm text-muted-foreground" data-testid="whity-id-environment">
                {t(
                  'settings.whityId.environment',
                  "Set by your server's configuration: {issuer}. Change it there.",
                  { issuer: data.environment_issuer ?? '' }
                )}
              </p>
            )}

            {data.connected ? (
              <div className="space-y-3">
                <div className="flex flex-wrap items-center gap-2">
                  <Badge
                    variant={data.status === 'connected' ? 'default' : 'outline'}
                    data-testid="whity-id-status"
                  >
                    {statusLabel(data.status)}
                  </Badge>
                  {checkedAt && (
                    <span className="text-sm text-muted-foreground">
                      {t('settings.whityId.checkedAt', 'Last checked {when}', { when: checkedAt })}
                    </span>
                  )}
                </div>
                {data.reason && data.status !== 'connected' && (
                  <p className="text-sm text-foreground" data-testid="whity-id-reason">
                    {data.reason}
                  </p>
                )}
                <dl className="grid gap-1 text-sm sm:grid-cols-[auto_1fr] sm:gap-x-4">
                  <dt className="text-muted-foreground">{t('settings.whityId.issuer', 'Whity ID')}</dt>
                  <dd className="min-w-0 truncate" dir="ltr">{data.issuer}</dd>
                  <dt className="text-muted-foreground">{t('settings.whityId.clientId', 'Client ID')}</dt>
                  <dd className="min-w-0 truncate font-mono" dir="ltr">{data.client_id}</dd>
                </dl>
                {confirming ? (
                  <div className="space-y-2 rounded-md border border-destructive/30 bg-destructive/5 p-3">
                    <p className="text-sm text-foreground">
                      {t(
                        'settings.whityId.disconnect.confirm',
                        'Disconnect from Whity ID? Signing in with Whity ID and AI apps signing in here stop working. You can connect again later.'
                      )}
                    </p>
                    <div className="flex flex-wrap gap-2">
                      <Button
                        variant="destructive"
                        disabled={busy !== null}
                        onClick={() => void disconnect()}
                        data-testid="whity-id-confirm-disconnect"
                      >
                        {t('settings.whityId.disconnect.yes', 'Disconnect')}
                      </Button>
                      <Button variant="outline" onClick={() => setConfirming(false)}>
                        {t('settings.whityId.disconnect.cancel', 'Keep connected')}
                      </Button>
                    </div>
                  </div>
                ) : (
                  <div className="flex flex-wrap gap-2">
                    <Button
                      variant="outline"
                      disabled={busy !== null}
                      onClick={() => void check()}
                      data-testid="whity-id-check"
                    >
                      {t('settings.whityId.check', 'Check again')}
                    </Button>
                    <Button
                      variant="ghost"
                      className="text-destructive"
                      disabled={busy !== null}
                      onClick={() => setConfirming(true)}
                      data-testid="whity-id-disconnect"
                    >
                      {t('settings.whityId.disconnect.button', 'Disconnect')}
                    </Button>
                  </div>
                )}
              </div>
            ) : (
              <div className="space-y-2">
                <p className="text-sm text-muted-foreground">
                  {t(
                    'settings.whityId.notConnected',
                    "You'll approve it in Whity ID and come straight back. Nothing to copy."
                  )}
                </p>
                <Button
                  variant="outline"
                  disabled={busy !== null}
                  onClick={() => void connect()}
                  data-testid="whity-id-connect"
                >
                  {t('settings.whityId.connect', 'Connect to Whity ID')}
                </Button>
              </div>
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}
