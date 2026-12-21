'use client';

/**
 * Settings › Desktop app (WHIT-1699): where each of the workspace's desktop
 * modules starts on people's computers. A starting point: a person who chose in
 * the app keeps their choice.
 *
 * Read with settings:read; saving needs settings:write, which the server checks
 * too. A module the workspace never set shows Ask first, the app's own default,
 * and only the modules changed here are sent.
 */

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { ForbiddenError } from '@/lib/forbidden';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { SaveBar } from '@whity/ui/save-bar';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { localizedText } from '@whity/ui/localized-text';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { SETTINGS_WRITE } from '../settings-shared';

type Module = components['schemas']['DesktopModuleStart'];
type Start = NonNullable<Module['start']>;
const STARTS: readonly Start[] = ['off', 'ask_first', 'allowed'];

export default function DesktopSettingsPage() {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const { addToast } = useToast();
  const { hasPermission } = useCapabilities();
  const canWrite = hasPermission(SETTINGS_WRITE);
  const { data, loading, error, forbidden, refetch } = useFetch(async () => {
    const { data: body, response } = await api.GET('/api/v1/settings/desktop-modules');
    if (response.status === 403) throw new ForbiddenError();
    if (!response.ok || !body) throw new Error('failed');
    return body.data.modules;
  }, []);
  const [draft, setDraft] = useState<Record<string, Start>>({});
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (forbidden) {
    return <AccessDenied description={t('settings.desktop.accessDenied', 'Ask a workspace admin to change the desktop app’s settings.')} />;
  }
  if (loading) return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;

  const label: Record<Start, string> = {
    off: t('settings.desktop.start.off', 'Off'),
    ask_first: t('settings.desktop.start.askFirst', 'Ask first'),
    allowed: t('settings.desktop.start.allowed', 'Allowed'),
  };
  const choose = (module: Module, start: Start) => {
    const next = { ...draft };
    if (start === (module.start ?? 'ask_first')) delete next[module.name];
    else next[module.name] = start;
    setDraft(next);
  };

  const save = async () => {
    setSaving(true);
    setProblem(null);
    try {
      const { response } = await api.PUT('/api/v1/settings/desktop-modules', { body: { modules: draft } });
      if (!response.ok) throw new Error('failed');
      setDraft({});
      refetch();
      addToast(t('settings.desktop.saved', 'Desktop app settings saved'), 'success');
    } catch {
      setProblem(t('settings.desktop.saveFailed', 'The settings weren’t saved. Try again.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-6 pb-24">
      <AdminHeader
        title={t('settings.desktop.title', 'Desktop app')}
        description={t('settings.desktop.description', 'How Whity Desktop starts on your team’s computers.')}
      />

      <Card>
        <CardHeader>
          <CardTitle>{t('settings.desktop.modules.title', 'What modules do on their own')}</CardTitle>
          <CardDescription>
            {t(
              'settings.desktop.modules.body',
              'Some modules run scheduled jobs or react to what happens in the workspace. Choose how each one starts: Off does nothing on its own, Ask first waits for the person each time, and Allowed runs without asking. People can change it on their own computer, and their choice stays.'
            )}
          </CardDescription>
        </CardHeader>
        <CardContent className="divide-y divide-border">
          {error || !data ? (
            <div role="alert" className="flex flex-wrap items-center gap-3">
              <p>{t('settings.desktop.loadFailed', 'The modules didn’t load.')}</p>
              <Button variant="outline" onClick={() => refetch()}>
                {t('settings.desktop.retry', 'Try again')}
              </Button>
            </div>
          ) : data.length === 0 ? (
            <p className="text-muted-foreground">
              {t('settings.desktop.modules.empty', 'No plugin in this workspace has a desktop module yet. When one does, it shows here.')}
            </p>
          ) : (
            data.map((module) => {
              const name = localizedText(module.label, language, null, module.name);
              return (
                <div
                  key={module.name}
                  className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                  data-testid={`desktop-module-${module.name}`}
                >
                  <span className="min-w-0 font-medium">{name}</span>
                  <ToggleGroup
                    type="single"
                    required
                    label={t('settings.desktop.modules.startOf', 'How {name} starts', { name })}
                    value={draft[module.name] ?? module.start ?? 'ask_first'}
                    onChange={(value) => {
                      const start = STARTS.find((s) => s === value);
                      if (start) choose(module, start);
                    }}
                    options={STARTS.map((start) => ({ value: start, label: label[start], disabled: !canWrite }))}
                  />
                </div>
              );
            })
          )}
        </CardContent>
      </Card>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <SaveBar
        dirty={Object.keys(draft).length > 0}
        summary={t('settings.desktop.changed', 'Desktop app settings changed')}
        discardLabel={t('settings.desktop.discard', 'Discard')}
        saveLabel={t('settings.desktop.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft({});
          setProblem(null);
        }}
        onSave={() => void save()}
      />
    </div>
  );
}
