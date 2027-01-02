'use client';

import { useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useToast } from '@/lib/toast-context';
import { useAgentRefusal } from '@/components/agents/use-agent-refusal';
import { codedAnswer } from '@/lib/refused-text';

/** What an app does with a change it wants to make (WHIT-2352, AskFirst). */
export type Asks = 'chat' | 'whity' | 'never';

/** The three choices, each with what it means. */
export function AskChoices({ value, onChange, idPrefix }: { value: Asks; onChange: (asks: Asks) => void; idPrefix: string }) {
  const t = useTranslation('admin');
  const choices: { value: Asks; title: string; help: string }[] = [
    {
      value: 'chat',
      title: t('aiPrincipals.asks.chat.title', 'Ask me in the app’s chat'),
      help: t(
        'aiPrincipals.asks.chat.help',
        'For everyday changes, such as adding a contact or a tag, the app shows the question in your chat and you answer there. Key actions are still approved in {product}. If the app can’t show the question, every change is approved in {product}.'
      ),
    },
    {
      value: 'whity',
      title: t('aiPrincipals.asks.whity.title', 'Ask me in {product}'),
      help: t('aiPrincipals.asks.whity.help', 'Each change waits under Approvals until you say yes. Looking things up never asks.'),
    },
    {
      value: 'never',
      title: t('aiPrincipals.asks.never.title', 'Change things without asking me'),
      help: t('aiPrincipals.asks.never.help', 'It creates, changes and deletes at once, in your name, wherever your account can.'),
    },
  ];
  return (
    <RadioGroup
      aria-label={t('aiPrincipals.connect.ask.legend', 'When it wants to change something')}
      value={value}
      onValueChange={(next) => onChange(next as Asks)}
      className="space-y-2"
    >
      {choices.map((choice) => (
        <label
          key={choice.value}
          htmlFor={`${idPrefix}-${choice.value}`}
          className="flex cursor-pointer items-start gap-3 rounded-lg border border-border p-3 hover:bg-muted"
        >
          <RadioGroupItem id={`${idPrefix}-${choice.value}`} value={choice.value} className="mt-0.5" />
          <span className="space-y-0.5">
            <span className="block text-sm font-medium">{choice.title}</span>
            <span className="block text-xs text-muted-foreground">{choice.help}</span>
          </span>
        </label>
      ))}
    </RadioGroup>
  );
}

/** Where one of the caller's own apps asks: they choose, then save. */
export function ChangeAsks({ name, path, asks, onClose }: { name: string; path: string; asks: Asks; onClose: (saved: boolean) => void }) {
  const t = useTranslation('admin');
  const refused = useAgentRefusal();
  const { addToast } = useToast();
  const [chosen, setChosen] = useState<Asks>(asks);
  const [saving, setSaving] = useState(false);

  const save = async () => {
    setSaving(true);
    const response = await apiFetch(path, { method: 'PATCH', body: JSON.stringify({ asks: chosen }) }).catch(() => null);
    setSaving(false);
    if (response?.ok !== true) {
      const body: unknown = await response?.json().catch(() => null);
      addToast(refused(codedAnswer(body), t('aiPrincipals.ask.error', 'That could not be saved. Try again.'), response?.status), 'error');
      return;
    }
    addToast(
      chosen === 'chat'
        ? t('aiPrincipals.ask.savedChat', '{name} now asks about everyday changes in its chat.', { name })
        : chosen === 'whity'
          ? t('aiPrincipals.ask.savedWhity', '{name} now asks in {product} before it changes anything.', { name })
          : t('aiPrincipals.ask.off', '{name} now changes things without asking.', { name }),
      'success'
    );
    onClose(true);
  };

  return (
    <Dialog open onOpenChange={(open) => !open && !saving && onClose(false)}>
      <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{t('aiPrincipals.ask.title', 'When {name} wants to change something', { name })}</DialogTitle>
          <DialogDescription>{t('aiPrincipals.ask.description', 'This applies from its next request.')}</DialogDescription>
        </DialogHeader>
        <AskChoices idPrefix="asks" value={chosen} onChange={setChosen} />
        <DialogFooter>
          <Button type="button" variant="outline" disabled={saving} onClick={() => onClose(false)}>
            {t('aiPrincipals.ask.cancel', 'Cancel')}
          </Button>
          <Button type="button" disabled={saving || chosen === asks} onClick={() => void save()}>
            {t('aiPrincipals.ask.save', 'Save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/**
 * Where an app asks before it changes anything, in words, with the button that
 * changes it when it is the reader's own. One that doesn't ask is marked.
 */
export function AsksWhere({ name, asks, required, onChange }: { name: string; asks?: Asks | null; required: boolean; onChange?: () => void }) {
  const t = useTranslation('admin');
  if (required) {
    return <span className="text-sm">{t('aiPrincipals.asks.whity', 'Asks in {product}')}</span>;
  }
  if (asks === undefined || asks === null) {
    return <span className="text-sm">{t('aiPrincipals.asks.agent', 'As set for the agent')}</span>;
  }
  return (
    <span className="flex flex-wrap items-center gap-2">
      {asks === 'never' ? (
        <Badge variant="warning" className="whitespace-normal text-start">
          {t('aiPrincipals.asks.no', 'Doesn’t ask first')}
        </Badge>
      ) : (
        <span className="text-sm">{asks === 'chat' ? t('aiPrincipals.asks.chat', 'Asks in its chat') : t('aiPrincipals.asks.whity', 'Asks in {product}')}</span>
      )}
      {onChange !== undefined && (
        <Button variant="outline" size="sm" onClick={onChange} aria-label={t('aiPrincipals.asks.changeFor', 'Change how {name} asks', { name })}>
          {t('aiPrincipals.asks.change', 'Change')}
        </Button>
      )}
    </span>
  );
}

/** The workspace's rule that AI apps are approved in Whity, for people who manage AI connections. */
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
        <span className="block text-sm font-medium">{t('aiPrincipals.require.title', 'AI apps must be approved in {product}')}</span>
        <span className="block text-sm text-muted-foreground">
          {t(
            'aiPrincipals.require.help',
            'What an AI app or an agent wants to change waits under Approvals until its person says yes, whatever that person chose. Nothing is settled in an app’s chat. Looking things up never asks.'
          )}
        </span>
      </span>
      <Switch id="ask-first-required" checked={required} disabled={saving} onCheckedChange={(next) => void save(next)} />
    </label>
  );
}
