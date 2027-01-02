'use client';

import { useRef, useState } from 'react';
import { IconArrowDown, IconArrowUp } from '@tabler/icons-react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Input } from '@/components/ui/input';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import type { useToast } from '@/lib/toast-context';
import { ProviderIcon, providerName, type SsoProvider } from '@/components/sso-login-buttons';
import { fieldMeta, type SettingsMap } from '@/app/(protected)/admin/settings/settings-shared';
import { useSettingsRefusal } from '@/app/(protected)/admin/settings/use-settings-refusal';

const ORDER = 'auth.sign_in_order';
/** The same limits as SettingsRegistry::SIGN_IN_NOTE_MAX and SIGN_IN_LINK_MAX. */
const LINES = [
  { key: 'auth.sign_in_note_en', max: 120, dir: 'ltr' },
  { key: 'auth.sign_in_note_ar', max: 120, dir: 'rtl' },
  { key: 'auth.sign_in_link_url', max: 2000, dir: 'ltr' },
  { key: 'auth.sign_in_link_en', max: 60, dir: 'ltr' },
  { key: 'auth.sign_in_link_ar', max: 60, dir: 'rtl' },
] as const;

type Service = SsoProvider & { enabled: boolean };

/** As the server sorts them: the named ones first, the others after them as they came. */
function inOrder<T extends SsoProvider>(providers: readonly T[], order: string): T[] {
  const keys = order.split(',');
  const place = (p: T) => (keys.includes(p.provider_key) ? keys.indexOf(p.provider_key) : keys.length);
  return [...providers].sort((a, b) => place(a) - place(b));
}

/**
 * Settings › Single sign-on: the order of the sign-in services, and the
 * optional line and link under them (WHIT-2344). The operator's only.
 */
export function SignInServicesCard({
  providers,
  addToast,
}: {
  providers: readonly Service[];
  addToast: ReturnType<typeof useToast>['addToast'];
}) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const refusal = useSettingsRefusal();
  const meta = fieldMeta(t);
  const [draft, setDraft] = useState<SettingsMap>({});
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [moved, setMoved] = useState('');
  const buttons = useRef(new Map<string, HTMLButtonElement>());

  const { data: saved, refetch } = useFetch(async () => {
    const { data: body } = await api.GET('/api/v1/settings/global');
    if (body === undefined) throw new Error('settings');
    return body.data.global as SettingsMap;
  }, []);

  // Without the settings (no permission, or a server without these) the list above still works.
  if (!saved || saved[ORDER] === undefined) return null;

  const value = (key: string) => draft[key] ?? saved[key] ?? '';
  const services = inOrder(providers, value(ORDER));
  const changed = Object.keys(draft).filter((key) => draft[key] !== (saved[key] ?? ''));

  const move = (index: number, by: -1 | 1) => {
    const next = [...services];
    const [service] = next.splice(index, 1);
    if (!service) return;
    const at = index + by;
    next.splice(at, 0, service);
    setDraft((now) => ({ ...now, [ORDER]: next.map((p) => p.provider_key).join(',') }));
    setMoved(
      t('settings.signInServices.moved', '{name} is now {position} of {total}.', {
        name: providerName(service, language),
        position: at + 1,
        total: next.length,
      })
    );
    // The button moved with its row: keep the keyboard on it, or on its twin at either end.
    const end = by === -1 ? at === 0 : at === next.length - 1;
    const way = (by === -1) === end ? 'down' : 'up';
    setTimeout(() => buttons.current.get(`${service.provider_key}:${way}`)?.focus(), 0);
  };

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setProblem(null);
    const failed = t('settings.signInServices.failed', 'It wasn’t saved. Try again.');
    try {
      const { error, response } = await api.PATCH('/api/v1/settings/global', {
        body: { settings: Object.fromEntries(changed.map((key) => [key, (draft[key] ?? '').trim()])) },
      });
      if (!response.ok) {
        setProblem(refusal(error, failed, response.status));
        return;
      }
      addToast(t('settings.signInServices.saved', 'Saved.'), 'success');
      await refetch();
      setDraft({});
    } catch {
      setProblem(failed);
    } finally {
      setSaving(false);
    }
  };

  const ref = (key: string) => (element: HTMLButtonElement | null) => {
    if (element) buttons.current.set(key, element);
    else buttons.current.delete(key);
  };

  return (
    <Card data-testid="sign-in-services-card">
      <CardHeader>
        <CardTitle>{t('settings.signInServices.title', 'On the sign-in page')}</CardTitle>
        <CardDescription>
          {t('settings.signInServices.description', 'The order of the services, and what people read under them.')}
        </CardDescription>
      </CardHeader>
      <CardContent>
        <form onSubmit={save} className="space-y-6">
          {services.length > 1 && (
            <div className="space-y-2">
              <p id="sign-in-order" className="text-sm font-medium text-foreground">
                {meta[ORDER]?.label}
              </p>
              <ol aria-labelledby="sign-in-order" className="divide-y divide-border rounded-lg border border-border">
                {services.map((p, index) => {
                  const name = providerName(p, language);
                  return (
                    <li
                      key={p.provider_key}
                      data-testid={`sign-in-order-${p.provider_key}`}
                      className="flex flex-col gap-2 p-3 sm:flex-row sm:items-center"
                    >
                      <span className="flex min-w-0 flex-1 items-center gap-2 text-sm font-medium">
                        <span className="text-muted-foreground tabular-nums">{index + 1}</span>
                        <ProviderIcon providerKey={p.provider_key} iconUrl={p.icon_url} />
                        <span className="truncate">{name}</span>
                        {!p.enabled && (
                          <span className="font-normal text-muted-foreground">
                            {t('settings.sso.status.disabled', 'Disabled')}
                          </span>
                        )}
                      </span>
                      <span className="flex gap-2">
                        <Button
                          ref={ref(`${p.provider_key}:up`)}
                          type="button"
                          variant="outline"
                          className="flex-1 gap-1 sm:flex-none"
                          disabled={index === 0 || saving}
                          aria-label={t('settings.signInServices.moveUpNamed', 'Move up: {name}', { name })}
                          onClick={() => move(index, -1)}
                        >
                          <IconArrowUp className="size-4" aria-hidden="true" />
                          {t('settings.signInServices.moveUp', 'Move up')}
                        </Button>
                        <Button
                          ref={ref(`${p.provider_key}:down`)}
                          type="button"
                          variant="outline"
                          className="flex-1 gap-1 sm:flex-none"
                          disabled={index === services.length - 1 || saving}
                          aria-label={t('settings.signInServices.moveDownNamed', 'Move down: {name}', { name })}
                          onClick={() => move(index, 1)}
                        >
                          <IconArrowDown className="size-4" aria-hidden="true" />
                          {t('settings.signInServices.moveDown', 'Move down')}
                        </Button>
                      </span>
                    </li>
                  );
                })}
              </ol>
              <p className="text-sm text-muted-foreground">{meta[ORDER]?.help}</p>
              <p className="sr-only" role="status">
                {moved}
              </p>
            </div>
          )}

          {LINES.map(({ key, max, dir }) => (
            <div key={key} className="space-y-1.5">
              <label htmlFor={key} className="text-sm font-medium text-foreground">
                {meta[key]?.label}
              </label>
              <Input
                id={key}
                dir={dir}
                maxLength={max}
                value={value(key)}
                disabled={saving}
                aria-describedby={meta[key]?.help ? `${key}-help` : undefined}
                onChange={(event) => setDraft((now) => ({ ...now, [key]: event.target.value }))}
              />
              {meta[key]?.help && (
                <p id={`${key}-help`} className="text-sm text-muted-foreground">
                  {meta[key]?.help}
                </p>
              )}
            </div>
          ))}

          {problem !== null && (
            <p role="alert" className="text-sm text-destructive" data-testid="sign-in-services-problem">
              {problem}
            </p>
          )}
          {/* Outline: the page's one filled button is Add provider. */}
          <Button type="submit" variant="outline" disabled={saving || changed.length === 0}>
            {t('settings.signInServices.save', 'Save')}
          </Button>
        </form>
      </CardContent>
    </Card>
  );
}
