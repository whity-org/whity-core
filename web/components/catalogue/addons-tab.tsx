'use client';

/**
 * Groups of add-ons (register MK.9): "Milk: choose one". A group is shared by
 * every item that offers it, so a price is changed once. The switch beside a
 * choice says whether there is any today, and saves at once.
 */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useToast } from '@/lib/toast-context';
import { catalogueApi, type AddonGroup, type AddonGroupRequest } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { Alert, AlertDescription } from '@whity/ui/alert';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { Money } from '@whity/ui/money/money';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';
import { PriceInput, WordsInput, minorOf, priceText, wholeOf } from './fields';
import { SwitchRow } from './switch-row';
import { useCatalogueErrorText } from './use-catalogue-refusal';

type Choice = AddonGroup['choices'][number];

/** "Choose one", "Choose up to 3": what a customer is asked. */
export function useChoiceRule(): (group: { min_choices: number; max_choices: number | null }) => string {
  const t = useTranslation('admin');
  return ({ min_choices: min, max_choices: max }) => {
    if (max === null) return min === 0 ? t('catalogue.rule.any', 'Any number, or none') : t('catalogue.rule.atLeast', 'At least {min}', { min });
    if (min === max) return min === 1 ? t('catalogue.rule.one', 'Choose one') : t('catalogue.rule.exactly', 'Choose {min}', { min });
    return min === 0 ? t('catalogue.rule.upTo', 'Up to {max}, or none', { max }) : t('catalogue.rule.between', 'From {min} to {max}', { min, max });
  };
}

/** What the API takes to keep a choice as it is. */
const kept = (c: Choice) => ({
  id: c.id,
  name: c.name,
  price_minor: c.price_minor,
  is_default: c.is_default,
  available: c.available,
  variant_id: c.variant_id,
  variant_quantity: c.variant_quantity,
});

export function AddonsTab({ basics, canWrite, adding, onAdding, onChanged }: { basics: MenuBasics; canWrite: boolean; adding: boolean; onAdding: (open: boolean) => void; onChanged: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const rule = useChoiceRule();
  const { addToast } = useToast();
  const [editing, setEditing] = useState<AddonGroup | null>(null);
  const [removing, setRemoving] = useState<AddonGroup | null>(null);
  const [busy, setBusy] = useState(false);

  const setAvailable = async (group: AddonGroup, choice: Choice, available: boolean) => {
    setBusy(true);
    try {
      await catalogueApi.updateAddonGroup(group.id, { choices: group.choices.map((c) => ({ ...kept(c), available: c.id === choice.id ? available : c.available })) });
      await onChanged();
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      {basics.addons.length === 0 ? (
        <EmptyFirstTime
          icon="list-todo"
          title={t('catalogue.addons.empty', 'No add-ons yet')}
          description={t('catalogue.addons.emptyHint', 'Make a group such as Milk or Extras once, then offer it on every item it goes with.')}
          action={
            canWrite ? (
              <Button variant="outline" onClick={() => onAdding(true)}>
                {t('catalogue.addons.first', 'Make the first group')}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <ul className="grid gap-4 lg:grid-cols-2">
          {basics.addons.map((group) => (
            <li key={group.id} className="min-w-0">
              <Card className="h-full" data-testid={`addons-${group.id}`}>
                <CardHeader>
                  <CardTitle>{text(group.name)}</CardTitle>
                  <CardDescription>
                    {rule(group)} · {group.used_by === 1 ? t('catalogue.addons.onOne', 'on 1 item') : t('catalogue.addons.onCount', 'on {count} items', { count: group.used_by })}
                  </CardDescription>
                </CardHeader>
                <CardContent className="flex flex-1 flex-col gap-3">
                  <ul className="divide-y divide-divider">
                    {group.choices.map((choice) => (
                      <li key={choice.id} className="flex min-h-12 items-center gap-3 text-sm">
                        <span className="min-w-0 flex-1">
                          <span className={choice.available ? 'text-foreground' : 'text-muted-foreground'}>{text(choice.name)}</span>
                          {choice.is_default && <span className="text-muted-foreground"> · {t('catalogue.addons.chosen', 'chosen already')}</span>}
                        </span>
                        {choice.price_minor > 0 ? <Money minor={choice.price_minor} currency={group.currency} /> : <span className="text-muted-foreground">{t('catalogue.addons.free', 'Free')}</span>}
                        {canWrite ? (
                          <Switch checked={choice.available} disabled={busy} aria-label={t('catalogue.addons.available', '{name} is available', { name: text(choice.name) })} onCheckedChange={(on) => void setAvailable(group, choice, on)} />
                        ) : (
                          !choice.available && <span className="text-warning-text">{t('catalogue.addons.out', 'Not today')}</span>
                        )}
                      </li>
                    ))}
                  </ul>
                  {canWrite && (
                    <div className="mt-auto flex gap-2">
                      <Button variant="outline" onClick={() => setEditing(group)} data-testid={`addons-edit-${group.id}`}>
                        <Icon name="edit" />
                        {t('catalogue.change', 'Change')}
                      </Button>
                      <Button variant="ghost" onClick={() => setRemoving(group)}>
                        {t('catalogue.removeShort', 'Remove')}
                      </Button>
                    </div>
                  )}
                </CardContent>
              </Card>
            </li>
          ))}
        </ul>
      )}
      {(adding || editing !== null) && (
        <AddonGroupDialog
          group={editing}
          currency={editing?.currency ?? basics.settings.currency}
          onClose={() => {
            setEditing(null);
            onAdding(false);
          }}
          onSaved={async () => {
            await onChanged();
            setEditing(null);
            onAdding(false);
          }}
        />
      )}
      <ConfirmAction
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={t('catalogue.addons.removeTitle', 'Remove {name}?', { name: text(removing?.name) })}
        description={t('catalogue.addons.removeHint', 'Nothing on your menu offers it any more.')}
        confirmLabel={t('catalogue.addons.remove', 'Remove add-ons')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          if (removing === null) return;
          try {
            await catalogueApi.deleteAddonGroup(removing.id);
            await onChanged();
          } catch (e) {
            addToast(catalogueErrorText(e), 'error');
          }
        }}
      />
    </div>
  );
}

interface Row {
  key: number;
  had: Choice | null;
  name: BilingualValue;
  price: string;
  isDefault: boolean;
}

function AddonGroupDialog({ group, currency, onClose, onSaved }: { group: AddonGroup | null; currency: string; onClose: () => void; onSaved: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const [name, setName] = useState<BilingualValue>({ ...(group?.name ?? {}) });
  const [must, setMust] = useState((group?.min_choices ?? 1) > 0);
  const [min, setMin] = useState(String(Math.max(1, group?.min_choices ?? 1)));
  const [max, setMax] = useState(group ? (group.max_choices === null ? '' : String(group.max_choices)) : '1');
  const [rows, setRows] = useState<Row[]>(() =>
    group ? group.choices.map((c) => ({ key: c.id, had: c, name: { ...c.name }, price: priceText(c.price_minor, currency), isDefault: c.is_default })) : [{ key: -1, had: null, name: {}, price: '', isDefault: false }]
  );
  const [nextKey, setNextKey] = useState(-2);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const change = (key: number, patch: Partial<Row>) => setRows((all) => all.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  const move = (index: number, by: number) =>
    setRows((all) => {
      const next = [...all];
      const [row] = next.splice(index, 1);
      next.splice(index + by, 0, row);
      return next;
    });

  const save = async () => {
    const words = cleanLocalizedText(name);
    const fewest = must ? wholeOf(min, 1) : 0;
    const most = wholeOf(max, 1);
    if (Object.keys(words).length === 0) return setProblem(t('catalogue.addons.needsName', 'Give the group a name, such as Milk.'));
    if (fewest === null || fewest === undefined || most === undefined || (most !== null && most < fewest)) {
      return setProblem(t('catalogue.addons.badCount', 'Say how many to choose: the most is at least the fewest.'));
    }
    const choices: AddonGroupRequest['choices'] = [];
    for (const row of rows) {
      const label = cleanLocalizedText(row.name);
      const price = minorOf(row.price, currency);
      if (Object.keys(label).length === 0) return setProblem(t('catalogue.addons.choiceName', 'Give every choice a name, or remove it.'));
      if (price === undefined) return setProblem(t('catalogue.addons.choicePrice', 'Check the price of {name}.', { name: text(label) }));
      choices.push({ ...(row.had ? kept(row.had) : {}), name: label, price_minor: price ?? 0, is_default: row.isDefault });
    }
    if (choices.length === 0) return setProblem(t('catalogue.addons.needsChoice', 'Add at least one choice.'));
    const body: AddonGroupRequest = { name: words, min_choices: fewest, max_choices: most, choices };
    setSaving(true);
    setProblem(null);
    try {
      await (group ? catalogueApi.updateAddonGroup(group.id, body) : catalogueApi.createAddonGroup(body));
      await onSaved();
    } catch (e) {
      setProblem(catalogueErrorText(e));
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl" data-testid="addons-dialog">
        <DialogHeader>
          <DialogTitle>{group ? t('catalogue.addons.change', 'Change add-ons') : t('catalogue.addons.new', 'New add-ons')}</DialogTitle>
          <DialogDescription>
            {group && group.used_by > 1 ? t('catalogue.addons.shared', 'This changes it on all {count} items that offer it.', { count: group.used_by }) : t('catalogue.addons.newHint', 'A question customers answer when they choose something, such as which milk.')}
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <WordsInput id="addons-name" label={t('catalogue.addons.groupName', 'What to choose')} value={name} onChange={setName} />
          <SwitchRow label={t('catalogue.addons.must', 'Customers must choose')} checked={must} onChange={setMust} testId="addons-must" />
          <div className="grid grid-cols-2 gap-4">
            {must && <Input id="addons-min" inputMode="numeric" label={t('catalogue.addons.min', 'At least')} value={min} onChange={(e) => setMin(e.target.value)} />}
            <Input id="addons-max" inputMode="numeric" label={t('catalogue.addons.max', 'At most')} helperText={t('catalogue.emptyNoLimit', 'Empty: no limit')} value={max} onChange={(e) => setMax(e.target.value)} />
          </div>
          <fieldset className="grid gap-3">
            <legend className="mb-2 text-sm font-semibold text-foreground">{t('catalogue.addons.choices', 'Choices')}</legend>
            {rows.map((row, i) => {
              const label = text(row.name, t('catalogue.addons.choiceNumber', 'choice {number}', { number: i + 1 }));
              return (
                <div key={row.key} className="grid gap-3 rounded-card border border-border p-3" data-testid={`addons-choice-${i}`}>
                  <WordsInput id={`addons-choice-${i}-name`} label={t('catalogue.field.name', 'Name')} value={row.name} onChange={(value) => change(row.key, { name: value })} />
                  <div className="flex flex-wrap items-end gap-3">
                    <div className="w-40">
                      <PriceInput id={`addons-choice-${i}-price`} label={t('catalogue.addons.price', 'Costs extra')} currency={currency} value={row.price} onChange={(price) => change(row.key, { price })} />
                    </div>
                    <div className="min-w-44 flex-1">
                      <SwitchRow label={t('catalogue.addons.default', 'Chosen already')} checked={row.isDefault} onChange={(isDefault) => change(row.key, { isDefault })} />
                    </div>
                    <div className="flex">
                      <Button type="button" variant="ghost" size="icon" disabled={i === 0} aria-label={t('catalogue.moveUp', 'Move {name} up', { name: label })} onClick={() => move(i, -1)}>
                        <Icon name="arrow-up" />
                      </Button>
                      <Button type="button" variant="ghost" size="icon" disabled={i === rows.length - 1} aria-label={t('catalogue.moveDown', 'Move {name} down', { name: label })} onClick={() => move(i, 1)}>
                        <Icon name="arrow-down" />
                      </Button>
                      <Button type="button" variant="ghost" size="icon" aria-label={t('catalogue.remove', 'Remove {name}', { name: label })} onClick={() => setRows((all) => all.filter((r) => r.key !== row.key))}>
                        <Icon name="delete" />
                      </Button>
                    </div>
                  </div>
                </div>
              );
            })}
            <div>
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setRows((all) => [...all, { key: nextKey, had: null, name: {}, price: '', isDefault: false }]);
                  setNextKey((k) => k - 1);
                }}
                data-testid="addons-add-choice"
              >
                <Icon name="plus" />
                {t('catalogue.addons.addChoice', 'Add a choice')}
              </Button>
            </div>
          </fieldset>
          {problem && (
            <Alert variant="destructive">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={saving} data-testid="addons-save">
              {t('action.save', 'Save')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
