'use client';

import { useEffect, useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { api, type components } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';

type Check = components['schemas']['PlatformCheck'];

/**
 * What the operator should change on this installation, each with its fix, from
 * `GET /api/v1/platform/checks` (WHIT-1760). Nothing at all when there is
 * nothing to change, or for somebody who may not read it.
 */
export function SetupChecks() {
  const [checks, setChecks] = useState<Check[]>([]);

  useEffect(() => {
    const controller = new AbortController();
    api
      .GET('/api/v1/platform/checks', { signal: controller.signal })
      .then(({ data, response }) => {
        if (response.ok && Array.isArray(data?.data)) setChecks(data.data);
      })
      .catch(() => {
        // Not the operator, or no answer: the page around it still works.
      });
    return () => controller.abort();
  }, []);

  if (checks.length === 0) return null;
  return (
    <div className="grid gap-3" data-testid="setup-checks">
      {checks.map((check) => (
        <SetupCheckAlert
          key={check.key}
          check={check}
          onFixed={() => setChecks((all) => all.filter((other) => other.key !== check.key))}
        />
      ))}
    </div>
  );
}

function SetupCheckAlert({ check, onFixed }: { check: Check; onFixed: () => void }) {
  const t = useTranslation('admin');
  if (check.key === 'errors.not_collected') return <ErrorsNotCollected onFixed={onFixed} />;
  // The server's own words for a check this app has none for yet.
  let title = t('setupChecks.title', 'A setting needs changing');
  let problem = check.problem;
  let fix = check.fix;
  if (check.key === 'visitor_address.not_trusted' || check.key === 'visitor_address.not_sent') {
    title = t('setupChecks.visitorAddress.title', 'Everybody is counted as one visitor');
    problem = t(
      'setupChecks.visitorAddress.problem',
      'The last sign-ins, from {people} people, were all recorded under one internal address ({address}). Limits on sign-in codes, passwords and forms are shared by everybody, so a busy moment can lock people out.',
      { people: String(check.values.people ?? ''), address: String(check.values.address ?? '') }
    );
    fix =
      check.key === 'visitor_address.not_trusted'
        ? t(
            'setupChecks.visitorAddress.notTrusted',
            'On the app, set WHITY_TRUSTED_PROXIES to the name of the container that sends it requests, such as web. On the web container, set TRUSTED_PROXY_HOPS to the number of proxies in front of it: 1 for a tunnel or one reverse proxy. Then restart both.'
          )
        : t(
            'setupChecks.visitorAddress.notSent',
            'On the web container, set TRUSTED_PROXY_HOPS to the number of proxies in front of it: 1 for a tunnel or one reverse proxy. Then restart it. A proxy that sends /api straight to the app must set X-Whity-Client-Ip itself.'
          );
  }

  return (
    <Alert variant="destructive">
      <AlertTitle>{title}</AlertTitle>
      <AlertDescription>
        <p>{problem}</p>
        <p>{fix}</p>
      </AlertDescription>
    </Alert>
  );
}

/** The one an operator can put right from here: errors people meet are recorded nowhere (WHIT-1761). */
function ErrorsNotCollected({ onFixed }: { onFixed: () => void }) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const [saving, setSaving] = useState(false);

  const turnOn = async () => {
    setSaving(true);
    try {
      const { response } = await api.PATCH('/api/v1/settings/global', {
        body: { settings: { 'error_tracking.enabled': 'true', 'error_tracking.provider': 'internal' } },
      });
      if (!response.ok) throw new Error(String(response.status));
      addToast(t('setupChecks.errors.done', 'Errors are collected from now on.'), 'success');
      onFixed();
    } catch {
      addToast(t('setupChecks.errors.failed', 'Could not turn it on. Try again.'), 'error');
      setSaving(false);
    }
  };

  return (
    <Alert>
      <AlertTitle>{t('setupChecks.errors.title', 'Errors are not being collected')}</AlertTitle>
      <AlertDescription>
        <p>
          {t(
            'setupChecks.errors.problem',
            'When somebody meets an error and gives you its reference, there is nothing to look up.'
          )}
        </p>
        <p>
          {t(
            'setupChecks.errors.fix',
            'Turn it on to keep errors in this installation’s own database, without what people wrote. Administrators get an email about a new error, at most five an hour. You can change both under Settings, Error tracking.'
          )}
        </p>
        <Button size="sm" className="mt-2" disabled={saving} onClick={() => void turnOn()}>
          {t('setupChecks.errors.turnOn', 'Turn on')}
        </Button>
      </AlertDescription>
    </Alert>
  );
}
