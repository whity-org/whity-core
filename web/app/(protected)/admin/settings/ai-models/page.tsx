'use client';

import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useAuth } from '@/lib/auth-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { useFetch } from '@/hooks/useFetch';
import { AdminHeader } from '@/components/admin/admin-header';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Input } from '@/components/ui/input';
import { Badge } from '@whity/ui/badge';
import { Switch } from '@whity/ui/switch';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { SETTINGS_MANAGE, SYSTEM_TENANT_ID } from '../settings-shared';

/**
 * Settings › AI models (WHIT-1631, docs/wiki/AI-Models.md).
 *
 * In the system workspace it sets the OPERATOR's Anthropic and Google keys and
 * whether other workspaces may use them; in any other workspace it sets that
 * workspace's own keys and which provider answers first, and shows its usage.
 *
 * Keys are WRITE-ONLY: the API only ever returns whether one is stored and its
 * last four characters, so this page never holds a stored key. A typed key is
 * sent once (to save or to test) and the box is cleared.
 */

type Provider = 'anthropic' | 'google';
type Source = 'workspace' | 'instance' | 'environment' | null;

interface ProviderRow {
  id: Provider;
  name: string;
  has_key: boolean;
  last4: string | null;
  source: Source;
  models: Record<'best' | 'balanced' | 'fast', string> | null;
  /** Workspace view only: whose key would pay for a call now. */
  in_use?: Source | 'local';
}

interface UsageRow {
  provider: string;
  model: string;
  calls: number;
  input_tokens: number;
  output_tokens: number;
}

interface Status {
  providers: ProviderRow[];
  share_with_workspaces?: boolean;
  local_runner?: boolean;
  default_provider?: Provider | 'local' | null;
  usage?: UsageRow[];
}

export default function AiModelsSettingsPage() {
  const { user } = useAuth();
  const { hasPermission, loading } = useCapabilities();
  const t = useTranslation('admin');

  if (loading) {
    return (
      <div className="flex items-center justify-center min-h-[400px]">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary" />
      </div>
    );
  }

  if (!hasPermission(SETTINGS_MANAGE)) {
    return (
      <AccessDenied
        description={t('settings.aiModels.accessDenied', 'Only people who manage this workspace’s settings can change its AI models.')}
        action={
          <Button onClick={() => window.history.back()} variant="outline">
            {t('settings.aiModels.goBack', 'Go back')}
          </Button>
        }
      />
    );
  }

  return <AiModelsForm operator={user?.tenant_id === SYSTEM_TENANT_ID} />;
}

function AiModelsForm({ operator }: { operator: boolean }) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const base = operator ? '/api/v1/settings/ai' : '/api/v1/workspace/ai';

  const { data, error, refetch } = useFetch<Status>(async () => {
    const res = await apiFetch(base);
    if (!res.ok) throw new Error(t('settings.aiModels.loadFailed', 'The AI model settings could not be loaded. Try again.'));
    const body = (await res.json()) as { data: Status };
    return body.data;
  }, [base]);

  const [savingShare, setSavingShare] = useState(false);

  const setSharing = async (share: boolean) => {
    setSavingShare(true);
    try {
      const res = await apiFetch('/api/v1/settings/ai/sharing', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ share }),
      });
      if (!res.ok) {
        addToast(t('settings.aiModels.share.failed', 'That could not be changed. Try again.'), 'error');
        return;
      }
      addToast(
        share
          ? t('settings.aiModels.share.on', 'Workspaces can now use these keys.')
          : t('settings.aiModels.share.off', 'Workspaces now need keys of their own.'),
        'success'
      );
      refetch();
    } finally {
      setSavingShare(false);
    }
  };

  const setDefault = async (provider: string) => {
    const res = await apiFetch('/api/v1/workspace/ai/default-provider', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ provider: provider === 'auto' ? null : provider }),
    });
    if (!res.ok) {
      addToast(t('settings.aiModels.default.failed', 'That could not be changed. Try again.'), 'error');
      return;
    }
    addToast(t('settings.aiModels.default.saved', 'Saved.'), 'success');
    refetch();
  };

  return (
    <div className="space-y-8 max-w-4xl mx-auto px-4 md:px-0 pb-16">
      <AdminHeader
        title={t('settings.aiModels.title', 'AI models')}
        description={
          operator
            ? t('settings.aiModels.operatorDescription', 'The Anthropic and Google keys this server uses, and whether workspaces may use them.')
            : t('settings.aiModels.workspaceDescription', 'The AI models this workspace’s agents and assistant use. Agents still ask before they change anything.')
        }
      />

      {error && (
        <Alert variant="warning">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}

      {data?.providers.map((row) => (
        <ProviderCard key={row.id} row={row} base={base} operator={operator} onChanged={refetch} />
      ))}

      {operator && data && (
        <Card className="border border-border bg-card shadow-sm" data-testid="ai-models-share-card">
          <CardContent className="flex items-center gap-3 py-4">
            <div className="min-w-0 flex-1">
              <div className="font-medium">{t('settings.aiModels.share.title', 'Share with workspaces')}</div>
              <div className="text-sm text-muted-foreground">
                {t(
                  'settings.aiModels.share.hint',
                  'When on, workspaces without a key of their own use these keys, and you pay for what they use. Off by default.'
                )}
              </div>
            </div>
            <Switch
              checked={data.share_with_workspaces === true}
              disabled={savingShare}
              onCheckedChange={(checked) => void setSharing(checked)}
              aria-label={t('settings.aiModels.share.title', 'Share with workspaces')}
              data-testid="ai-models-share"
            />
          </CardContent>
        </Card>
      )}

      {operator && data?.local_runner && (
        <Alert variant="info">
          <AlertDescription>
            {t('settings.aiModels.localRunner', 'A model runner on this server is set up too. It is used when no key is.')}
          </AlertDescription>
        </Alert>
      )}

      {!operator && data && (
        <Card className="border border-border bg-card shadow-sm" data-testid="ai-models-default-card">
          <CardHeader>
            <CardTitle className="text-lg font-semibold font-heading">
              <h2>{t('settings.aiModels.default.title', 'Which answers first')}</h2>
            </CardTitle>
            <CardDescription className="text-sm">
              {t('settings.aiModels.default.description', 'If that one has no key, the next one that has answers.')}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <RadioGroup
              value={data.default_provider ?? 'auto'}
              onValueChange={(value) => void setDefault(value)}
              className="space-y-2"
            >
              {[
                { value: 'auto', label: t('settings.aiModels.default.auto', 'Anthropic, then Google') },
                { value: 'anthropic', label: 'Anthropic (Claude)' },
                { value: 'google', label: 'Google (Gemini)' },
              ].map((option) => (
                <label key={option.value} className="flex items-center gap-3 text-sm">
                  <RadioGroupItem value={option.value} id={`ai-default-${option.value}`} />
                  {option.label}
                </label>
              ))}
            </RadioGroup>
          </CardContent>
        </Card>
      )}

      {!operator && data && <UsageCard usage={data.usage ?? []} t={t} />}
    </div>
  );
}

function ProviderCard({
  row,
  base,
  operator,
  onChanged,
}: {
  row: ProviderRow;
  base: string;
  operator: boolean;
  onChanged: () => void;
}) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState<'save' | 'test' | 'remove' | null>(null);
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);
  const [confirming, setConfirming] = useState(false);
  const url = `${base}/keys/${row.id}`;
  const own = operator ? row.source === 'instance' : row.source === 'workspace';

  const save = async () => {
    setBusy('save');
    setResult(null);
    try {
      const res = await apiFetch(url, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ key: typed.trim() }),
      });
      if (!res.ok) {
        addToast(
          res.status === 422
            ? t('settings.aiModels.key.invalid', 'That doesn’t look like a key. Copy it again from the provider’s console.')
            : t('settings.aiModels.key.saveFailed', 'The key could not be saved. Try again.'),
          'error'
        );
        return;
      }
      setTyped('');
      addToast(t('settings.aiModels.key.saved', 'Key saved.'), 'success');
      onChanged();
    } finally {
      setBusy(null);
    }
  };

  const test = async () => {
    setBusy('test');
    setResult(null);
    try {
      const res = await apiFetch(`${url}/test`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(typed.trim() === '' ? {} : { key: typed.trim() }),
      });
      if (!res.ok) {
        setResult({ ok: false, text: t('settings.aiModels.test.failed', 'The test could not run. Try again.') });
        return;
      }
      const body = (await res.json()) as { data: { ok: boolean; reason: string | null } };
      setResult({ ok: body.data.ok, text: testMessage(body.data.ok, body.data.reason, t) });
    } finally {
      setBusy(null);
    }
  };

  const remove = async () => {
    setBusy('remove');
    try {
      const res = await apiFetch(url, { method: 'DELETE' });
      if (!res.ok) {
        addToast(t('settings.aiModels.key.removeFailed', 'The key could not be removed. Try again.'), 'error');
        return;
      }
      addToast(t('settings.aiModels.key.removed', 'Key removed.'), 'success');
      setResult(null);
      onChanged();
    } finally {
      setBusy(null);
      setConfirming(false);
    }
  };

  return (
    <Card className="border border-border bg-card shadow-sm" data-testid={`ai-models-provider-${row.id}`}>
      <CardHeader>
        <div className="flex items-center justify-between gap-2">
          <CardTitle className="text-lg font-semibold font-heading">
            <h2>{row.name}</h2>
          </CardTitle>
          <Badge variant={row.has_key ? 'secondary' : 'outline'} className="text-xs" data-testid={`ai-models-status-${row.id}`}>
            {statusLabel(row, operator, t)}
          </Badge>
        </div>
        {row.models && (
          <CardDescription className="text-sm">
            {t('settings.aiModels.models', 'Models: {best}, {balanced} and {fast}.', row.models)}
          </CardDescription>
        )}
      </CardHeader>
      <CardContent className="space-y-3">
        <label htmlFor={`ai-key-${row.id}`} className="text-sm font-medium text-foreground">
          {own ? t('settings.aiModels.key.replace', 'Replace the key') : t('settings.aiModels.key.add', 'API key')}
        </label>
        <Input
          id={`ai-key-${row.id}`}
          type="password"
          autoComplete="off"
          spellCheck={false}
          dir="ltr"
          value={typed}
          disabled={busy !== null}
          placeholder={own && row.last4 ? `•••• ${row.last4}` : ''}
          onChange={(e) => setTyped(e.target.value)}
        />
        <p className="text-sm text-muted-foreground">
          {t('settings.aiModels.key.help', 'Stored encrypted. After saving, only its last four characters are shown.')}
        </p>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => void save()} disabled={busy !== null || typed.trim() === ''} data-testid={`ai-models-save-${row.id}`}>
            {busy === 'save' ? t('settings.aiModels.key.saving', 'Saving…') : t('settings.aiModels.key.save', 'Save key')}
          </Button>
          <Button
            variant="outline"
            onClick={() => void test()}
            disabled={busy !== null || (typed.trim() === '' && !row.has_key)}
            data-testid={`ai-models-test-${row.id}`}
          >
            {busy === 'test' ? t('settings.aiModels.test.testing', 'Testing…') : t('settings.aiModels.test.action', 'Test connection')}
          </Button>
          {own && (
            <Button variant="outline" onClick={() => setConfirming(true)} disabled={busy !== null} data-testid={`ai-models-remove-${row.id}`}>
              {t('settings.aiModels.key.remove', 'Remove key')}
            </Button>
          )}
        </div>
        {result && (
          <Alert variant={result.ok ? 'success' : 'warning'} data-testid={`ai-models-result-${row.id}`}>
            <AlertDescription>{result.text}</AlertDescription>
          </Alert>
        )}
      </CardContent>
      <ConfirmAction
        open={confirming}
        onOpenChange={setConfirming}
        title={t('settings.aiModels.key.removeTitle', 'Remove the {name} key?', { name: row.name })}
        description={t(
          'settings.aiModels.key.removeDescription',
          'Agents and the assistant stop using it straight away. You can add a key again at any time.'
        )}
        confirmLabel={t('settings.aiModels.key.remove', 'Remove key')}
        cancelLabel={t('settings.aiModels.cancel', 'Cancel')}
        onConfirm={remove}
        loading={busy === 'remove'}
      />
    </Card>
  );
}

function UsageCard({ usage, t }: { usage: UsageRow[]; t: TranslateFn }) {
  return (
    <Card className="border border-border bg-card shadow-sm" data-testid="ai-models-usage-card">
      <CardHeader>
        <CardTitle className="text-lg font-semibold font-heading">
          <h2>{t('settings.aiModels.usage.title', 'Last 30 days')}</h2>
        </CardTitle>
      </CardHeader>
      <CardContent>
        {usage.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('settings.aiModels.usage.empty', 'No AI model has been used yet.')}</p>
        ) : (
          <table className={`${phoneTable} w-full text-sm`}>
            <thead className={phoneHead}>
              <tr className="text-muted-foreground text-start">
                <th className="py-2 text-start font-medium">{t('settings.aiModels.usage.model', 'Model')}</th>
                <th className="py-2 text-end font-medium">{t('settings.aiModels.usage.calls', 'Answers')}</th>
                <th className="py-2 text-end font-medium">{t('settings.aiModels.usage.input', 'Tokens in')}</th>
                <th className="py-2 text-end font-medium">{t('settings.aiModels.usage.output', 'Tokens out')}</th>
              </tr>
            </thead>
            <tbody className={phoneBody}>
              {usage.map((row) => (
                <tr key={`${row.provider}:${row.model}`} className={`${phoneRow} h-12 border-t border-border max-sm:px-0`}>
                  <td className={`font-mono ${phoneName}`}><bdi dir="ltr">{row.model}</bdi></td>
                  <FigureCell label={t('settings.aiModels.usage.calls', 'Answers')} className="px-0"><bdi dir="ltr" className="font-mono">{row.calls}</bdi></FigureCell>
                  <FigureCell label={t('settings.aiModels.usage.input', 'Tokens in')} className="px-0"><bdi dir="ltr" className="font-mono">{row.input_tokens}</bdi></FigureCell>
                  <FigureCell label={t('settings.aiModels.usage.output', 'Tokens out')} className="px-0"><bdi dir="ltr" className="font-mono">{row.output_tokens}</bdi></FigureCell>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </CardContent>
    </Card>
  );
}

function statusLabel(row: ProviderRow, operator: boolean, t: TranslateFn): string {
  const last4 = row.last4 ?? '';
  if (!operator && row.in_use === 'instance') return t('settings.aiModels.status.shared', 'Using the server’s key');
  if (!operator && row.in_use === 'environment') return t('settings.aiModels.status.shared', 'Using the server’s key');
  if (!row.has_key) return t('settings.aiModels.status.none', 'No key');
  if (row.source === 'environment') return t('settings.aiModels.status.environment', 'From the server’s environment, ends in {last4}', { last4 });
  return t('settings.aiModels.status.set', 'Key ends in {last4}', { last4 });
}

function testMessage(ok: boolean, reason: string | null, t: TranslateFn): string {
  if (ok) return t('settings.aiModels.test.ok', 'Connected. The key works.');
  switch (reason) {
    case 'no_key':
      return t('settings.aiModels.test.noKey', 'There is no key to test yet.');
    case 'key_rejected':
      return t('settings.aiModels.test.rejected', 'The provider did not accept this key. Check it was copied whole and is still active.');
    case 'rate_limited':
      return t('settings.aiModels.test.rateLimited', 'The provider is limiting requests on this key. Try again in a minute.');
    case 'timeout':
    case 'provider_unavailable':
      return t('settings.aiModels.test.unavailable', 'The provider could not be reached. Try again in a few minutes.');
    default:
      return t('settings.aiModels.test.other', 'The provider refused the test. Check the key and the account’s billing.');
  }
}
