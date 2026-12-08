'use client';

/**
 * Ways to pay, on Money settings (WHIT-1518, design section 45 §7.1): which
 * gateways this workspace offers, the address each provider sends its
 * notifications to, and which one takes the booking deposits. A gateway's own
 * keys are set in its plugin.
 */

import { useState } from 'react';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { takingsApi, type Gateway, type GatewayChanges } from '@/lib/payments/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { CopyBlock } from '@whity/ui/copy-block';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { CASH, useTakingWords } from './taking-words';

const NONE = 'none';

export function WaysToPay({ canChange }: { canChange: boolean }) {
  const t = useTranslation('admin');
  const toast = useToast();
  const words = useTakingWords();
  const gateways = useFetch(() => takingsApi.gateways(), []);
  const [saving, setSaving] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const list = gateways.data ?? [];

  const change = async (gateway: string, changes: GatewayChanges) => {
    setSaving(gateway);
    setProblem(null);
    try {
      await takingsApi.updateGateway(gateway, changes);
      await gateways.refetchSilent();
      toast.addToast(t('takings.settings.saved', 'Saved.'), 'success');
    } catch (e) {
      setProblem(words.errorText(e));
    } finally {
      setSaving(null);
    }
  };
  const deposits = list.find((g) => g.deposits !== null);
  const choices = list.filter((g) => g.enabled && g.ready && g.can.redirect).flatMap((g) => [
    { value: `${g.key}:now`, label: t('takings.settings.depositNow', '{name}: paid when they book', { name: words.gateway(g.label) }) },
    ...(g.can.holds
      ? [{ value: `${g.key}:hold`, label: t('takings.settings.depositHold', '{name}: reserved, taken at the visit', { name: words.gateway(g.label) }) }]
      : []),
  ]);
  const chosen = deposits ? `${deposits.key}:${deposits.deposits}` : NONE;

  return (
    <section className="space-y-4 rounded-lg border border-border p-5" data-testid="ways-to-pay">
      <div>
        <h2 className="font-semibold">{t('takings.settings.title', 'Ways to pay')}</h2>
        <p className="text-sm text-muted-foreground">
          {t('takings.settings.hint', 'How customers can pay you. Cash is built in; plugins add card payments and others.')}
        </p>
      </div>
      {(problem !== null || gateways.error) && (
        <Alert variant="destructive">
          <AlertDescription>{problem ?? t('takings.settings.loadFailed', 'The ways of paying could not be loaded. Reload the page to try again.')}</AlertDescription>
        </Alert>
      )}
      <ul className="divide-y divide-border">
        {list.map((g) => (
          <GatewayRow key={g.key} gateway={g} name={words.gateway(g.label)} disabled={!canChange || saving !== null} onTurn={(enabled) => void change(g.key, { enabled })} />
        ))}
      </ul>
      {(choices.length > 0 || deposits) && (
        <div className="max-w-md space-y-1.5">
          <label className="text-sm font-medium" htmlFor="deposit-gateway">
            {t('takings.settings.deposits', 'Booking deposits')}
          </label>
          <Select
            value={chosen}
            disabled={!canChange || saving !== null}
            onValueChange={(value) => {
              const [key, mode] = value.split(':');
              if (value === NONE && deposits) void change(deposits.key, { deposits: null });
              else if (value !== NONE) void change(key, { deposits: mode as 'now' | 'hold' });
            }}
          >
            <SelectTrigger id="deposit-gateway" data-testid="deposit-gateway" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={NONE}>{t('takings.settings.depositNone', 'As your payment plugin does it')}</SelectItem>
              {choices.map((c) => (
                <SelectItem key={c.value} value={c.value}>
                  {c.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <p className="text-sm text-muted-foreground">
            {deposits?.deposits === 'hold'
              ? t('takings.settings.holdHint', 'Taken when they come, miss it or cancel late. Let go when it is cancelled in time. A booking too far ahead to reserve is paid when they book.')
              : t('takings.settings.depositHint', 'For services that ask for a deposit. How much is set on each service.')}
          </p>
        </div>
      )}
    </section>
  );
}

function GatewayRow({ gateway, name, disabled, onTurn }: { gateway: Gateway; name: string; disabled: boolean; onTurn: (enabled: boolean) => void }) {
  const t = useTranslation('admin');
  const about =
    gateway.key === CASH
      ? t('takings.settings.cash', 'You mark it as paid when you have it.')
      : !gateway.ready
        ? t('takings.settings.notReady', 'Not set up yet. Add its keys in its plugin first.')
        : gateway.can.push_payment
          ? t('takings.settings.push', 'The customer sends the money from their bank’s app.')
          : t('takings.settings.redirect', 'The customer pays on the provider’s page.');

  return (
    <li className="space-y-3 py-3" data-testid={`gateway-${gateway.key}`}>
      <div className="flex min-h-10 items-center justify-between gap-3">
        <div>
          <p className="font-medium">{name}</p>
          <p className="text-sm text-muted-foreground">{about}</p>
        </div>
        <Switch checked={gateway.enabled} disabled={disabled || (!gateway.enabled && !gateway.ready)} onCheckedChange={onTurn} aria-label={name} />
      </div>
      {gateway.enabled && gateway.webhook_url !== null && (
        <CopyBlock
          caption={t('takings.settings.address', 'Give your provider this address for its notifications. Keep it to yourself.')}
          value={gateway.webhook_url}
          copyLabel={t('takings.settings.copyAddress', 'Copy the address')}
          copiedLabel={t('takings.copied', 'Copied')}
        />
      )}
    </li>
  );
}
