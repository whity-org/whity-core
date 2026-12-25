'use client';

import { useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { AiPrincipal } from './types';

/** Saves whether one of the caller's own apps asks before it changes anything (WHIT-1892). */
export async function setAsksFirst(principal: AiPrincipal, asksFirst: boolean): Promise<boolean> {
  const path =
    principal.appId !== undefined
      ? `/api/v1/mcp/apps/${principal.appId}`
      : `/api/v1/mcp/tokens/${encodeURIComponent(principal.jti)}/ask-first`;
  const response = await apiFetch(path, { method: 'PATCH', body: JSON.stringify({ asksFirst }) }).catch(() => null);
  return response?.ok === true;
}

/**
 * Whether an app asks before it changes anything, in words. One that doesn't is
 * marked, with the one button that makes it ask when it is the reader's own.
 */
export function AsksFirst({
  principal,
  required,
  onAskFirst,
}: {
  principal: AiPrincipal;
  required: boolean;
  onAskFirst?: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const [saving, setSaving] = useState(false);
  if (required || principal.asksFirst === true) {
    return <span className="text-sm">{t('aiPrincipals.asks.yes', 'Asks first')}</span>;
  }
  if (principal.asksFirst !== false) {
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
      addToast(t('aiPrincipals.ask.error', 'That could not be saved. Try again.'), 'error');
      return;
    }
    onChanged();
  };

  return (
    <label htmlFor="ask-first-required" className="flex cursor-pointer items-start justify-between gap-4 rounded-lg border border-border p-4">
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
