'use client';

import { useState } from 'react';
import { api, apiFetch } from '@/lib/api/client';
import { fetchAllPages } from '@/lib/api/fetch-all-pages';
import { useToast } from '@/lib/toast-context';
import { useFetch } from '@/hooks/useFetch';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Workspace {
  id: number;
  name: string;
}

/**
 * Who a plan is for (WHIT-2186): every workspace, or only the ones ticked here.
 * A workspace already on the plan keeps seeing it either way, which the dialog
 * says, so nobody ticks it only to keep them.
 */
export function PlanAudienceDialog({
  plan,
  onClose,
  onSaved,
}: {
  plan: { id: number; name: string; is_private?: boolean };
  onClose: () => void;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const [isPrivate, setIsPrivate] = useState(plan.is_private === true);
  // Null until somebody ticks: what is saved now is what the server sent.
  const [picked, setPicked] = useState<number[] | null>(null);
  const [search, setSearch] = useState('');
  const [saving, setSaving] = useState(false);

  const { data, loading, error, refetch } = useFetch(async () => {
    const [saved, workspaces] = await Promise.all([
      api.GET('/api/v1/plans/{id}', { params: { path: { id: plan.id } } }),
      // apiFetch: the spec declares no pagination parameters for the tenants list.
      fetchAllPages<Workspace>(apiFetch, '/api/v1/tenants'),
    ]);
    // Half a list saved over the whole one would take the plan away from the rest.
    if (!saved.data || !workspaces.complete) {
      throw new Error(t('billing.audience.loadFailed', 'The workspaces could not be loaded.'));
    }
    return {
      offered: (saved.data.data.offered_to ?? []).map((w) => w.id),
      onIt: saved.data.data.on_it_now ?? [],
      workspaces: workspaces.items,
    };
  }, [plan.id]);

  const chosen = picked ?? data?.offered ?? [];
  const onIt = data?.onIt ?? [];
  const onItNotChosen = onIt.filter((w) => !chosen.includes(w.id)).map((w) => w.id);
  const shown = (data?.workspaces ?? []).filter((w) => w.name.toLowerCase().includes(search.trim().toLowerCase()));

  const save = async () => {
    setSaving(true);
    try {
      const { error: failure, response } = await api.PATCH('/api/v1/plans/{id}', {
        params: { path: { id: plan.id } },
        body: isPrivate ? { is_private: true, offered_to: chosen } : { is_private: false },
      });
      if (!response.ok) {
        const body = (failure ?? null) as { error?: string; details?: Record<string, string> } | null;
        addToast(
          Object.values(body?.details ?? {})[0] ??
            body?.error ??
            t('billing.audience.saveFailed', 'Could not save who sees this plan.'),
          'error'
        );
        return;
      }
      addToast(t('billing.audience.saved', 'Saved.'), 'success');
      onSaved();
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('billing.audience.title', 'Who sees “{plan}”', { plan: plan.name })}</DialogTitle>
          <DialogDescription>
            {t(
              'billing.audience.description',
              'A workspace already on this plan keeps seeing it and can renew it, chosen or not.'
            )}
          </DialogDescription>
        </DialogHeader>

        <RadioGroup value={isPrivate ? 'chosen' : 'everyone'} onValueChange={(value) => setIsPrivate(value === 'chosen')}>
          <label className="flex items-center gap-2 text-sm">
            <RadioGroupItem value="everyone" data-testid="audience-everyone" />
            {t('billing.audience.everyone', 'Every workspace')}
          </label>
          <label className="flex items-center gap-2 text-sm">
            <RadioGroupItem value="chosen" data-testid="audience-chosen" />
            {t('billing.audience.chosen', 'Only the workspaces I choose')}
          </label>
        </RadioGroup>

        {isPrivate && loading && <p className="text-sm text-muted-foreground">{t('common.loading', 'Loading…')}</p>}
        {isPrivate && error && (
          <p role="alert" className="flex items-center gap-2 text-sm text-destructive">
            {error}
            <Button variant="outline" size="sm" onClick={refetch}>
              {t('billing.error.retry', 'Try again')}
            </Button>
          </p>
        )}
        {isPrivate && !loading && !error && (
          <div className="space-y-2">
            {onIt.length > 0 && (
              <div className="flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="audience-on-it">
                <p>
                  {t('billing.audience.onIt', 'On this plan now:')} <bdi>{onIt.map((w) => w.name).join(' · ')}</bdi>
                </p>
                {onItNotChosen.length > 0 && (
                  <Button
                    variant="outline"
                    size="sm"
                    data-testid="audience-add-on-it"
                    onClick={() => setPicked([...chosen, ...onItNotChosen])}
                  >
                    {t('billing.audience.addOnIt', 'Add them to the list')}
                  </Button>
                )}
              </div>
            )}
            <Input
              type="search"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('billing.audience.search', 'Search workspaces')}
              aria-label={t('billing.audience.search', 'Search workspaces')}
            />
            <ul className="max-h-60 space-y-2 overflow-y-auto rounded-card border border-border p-3">
              {shown.map((workspace) => (
                <li key={workspace.id}>
                  <label className="flex items-center gap-2 text-sm">
                    <Checkbox
                      checked={chosen.includes(workspace.id)}
                      onCheckedChange={(on) =>
                        setPicked(on === true ? [...chosen, workspace.id] : chosen.filter((id) => id !== workspace.id))
                      }
                    />
                    <bdi>{workspace.name}</bdi>
                  </label>
                </li>
              ))}
              {shown.length === 0 && (
                <li className="text-sm text-muted-foreground">{t('billing.audience.noMatch', 'No workspaces match.')}</li>
              )}
            </ul>
            {chosen.length === 0 && (
              <p className="text-sm text-muted-foreground">
                {onIt.length > 0
                  ? t('billing.audience.nobodyElse', 'With none chosen, only the workspaces on this plan now and the people who manage plans see it.')
                  : t('billing.audience.nobody', 'With none chosen, only the people who manage plans see it.')}
              </p>
            )}
          </div>
        )}

        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('common.cancel', 'Cancel')}
          </Button>
          <Button disabled={saving || (isPrivate && !data)} data-testid="audience-save" onClick={() => void save()}>
            {t('billing.audience.save', 'Save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
