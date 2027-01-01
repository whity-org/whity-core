'use client';

import { useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useAgentRefusal } from '@/components/agents/use-agent-refusal';
import { codedAnswer } from '@/lib/refused-text';

/**
 * Saves whether one of the caller's own apps asks before it changes anything
 * (WHIT-1892), and says so. True when it was saved.
 */
export function useAskFirst(): (name: string, path: string, asksFirst: boolean) => Promise<boolean> {
  const t = useTranslation('admin');
  const refused = useAgentRefusal();
  const { addToast } = useToast();
  return async (name, path, asksFirst) => {
    const response = await apiFetch(path, { method: 'PATCH', body: JSON.stringify({ asksFirst }) }).catch(() => null);
    if (response?.ok !== true) {
      const body: unknown = await response?.json().catch(() => null);
      addToast(refused(codedAnswer(body), t('aiPrincipals.ask.error', 'That could not be saved. Try again.'), response?.status), 'error');
      return false;
    }
    addToast(
      asksFirst
        ? t('aiPrincipals.ask.on', '{name} now asks before it changes anything.', { name })
        : t('aiPrincipals.ask.off', '{name} now changes things without asking.', { name }),
      'success'
    );
    return true;
  };
}

/** Lets one of the caller's own apps change things at once, only after they confirm it. */
export function StopAskingFirst({ name, path, onClose }: { name: string; path: string; onClose: (saved: boolean) => void }) {
  const t = useTranslation('admin');
  const save = useAskFirst();
  return (
    <ConfirmAction
      open
      onOpenChange={(open) => !open && onClose(false)}
      title={t('aiPrincipals.ask.confirm.title', 'Let {name} change things without asking?', { name })}
      description={t(
        'aiPrincipals.ask.confirm.description',
        'It will create, change and delete at once, in your name, wherever your account can.'
      )}
      confirmLabel={t('aiPrincipals.ask.confirm.yes', 'Stop asking me')}
      cancelLabel={t('aiPrincipals.ask.confirm.no', 'Keep asking me')}
      onConfirm={async () => onClose(await save(name, path, false))}
    />
  );
}

/**
 * Whether an app asks before it changes anything, in words. One that doesn't is
 * marked, with the one button that makes it ask when it is the reader's own.
 */
export function AsksFirst({
  asksFirst,
  required,
  onAskFirst,
}: {
  asksFirst?: boolean | null;
  required: boolean;
  onAskFirst?: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const [saving, setSaving] = useState(false);
  if (required || asksFirst === true) {
    return <span className="text-sm">{t('aiPrincipals.asks.yes', 'Asks first')}</span>;
  }
  if (asksFirst !== false) {
    return <span className="text-sm">{t('aiPrincipals.asks.agent', 'As set for the agent')}</span>;
  }
  return (
    <span className="flex flex-wrap items-center gap-2">
      <Badge variant="warning" className="whitespace-normal text-start">
        {t('aiPrincipals.asks.no', 'Doesn’t ask first')}
      </Badge>
      {onAskFirst !== undefined && (
        <Button
          variant="outline"
          size="sm"
          disabled={saving}
          onClick={async () => {
            setSaving(true);
            await onAskFirst();
            setSaving(false);
          }}
        >
          {t('aiPrincipals.asks.turnOn', 'Make it ask first')}
        </Button>
      )}
    </span>
  );
}

/** The workspace's rule that every AI app asks first, for people who manage AI connections. */
export function AskFirstRequirement({ required, onChanged }: { required: boolean; onChanged: () => void }) {
  const t = useTranslation('admin');
  const refused = useAgentRefusal();
  const { addToast } = useToast();
  const [saving, setSaving] = useState(false);

  const save = async (next: boolean) => {
    setSaving(true);
    const response = await apiFetch('/api/v1/admin/mcp/ask-first', {
      method: 'PUT',
      body: JSON.stringify({ required: next }),
    }).catch(() => null);
    setSaving(false);
    if (response?.ok !== true) {
      const body: unknown = await response?.json().catch(() => null);
      addToast(refused(codedAnswer(body), t('aiPrincipals.ask.error', 'That could not be saved. Try again.'), response?.status), 'error');
      return;
    }
    onChanged();
  };

  return (
    <label htmlFor="ask-first-required" className="flex cursor-pointer items-start justify-between gap-4 rounded-lg border border-border p-4 in-data-[slot=tabs-card]:rounded-none in-data-[slot=tabs-card]:border-x-0 in-data-[slot=tabs-card]:border-t-0">
      <span className="space-y-1">
        <span className="block text-sm font-medium">{t('aiPrincipals.require.title', 'Every AI app must ask first')}</span>
        <span className="block text-sm text-muted-foreground">
          {t(
            'aiPrincipals.require.help',
            'What an AI app or an agent wants to change waits until its person says yes, whatever that person chose. Looking things up never asks.'
          )}
        </span>
      </span>
      <Switch id="ask-first-required" checked={required} disabled={saving} onCheckedChange={(next) => void save(next)} />
    </label>
  );
}
