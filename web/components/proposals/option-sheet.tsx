'use client';

/**
 * One proposal option in a side panel (WHIT-1476, design section 44 §4.2,
 * PQ.3-PQ.4): what it says in English and Arabic side by side, its hours or
 * fixed price, what it needs and replaces, and the running costs it brings.
 *
 * Everything typed here is a DRAFT. Publish asks for a line on what changed
 * and freezes it: proposals use it from then on and it never changes again.
 * Save draft is the one filled button; Publish saves first.
 */

import { useState, type ReactNode } from 'react';
import { BilingualField, OptionCost } from '@/components/proposals/bits';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import {
  filled,
  hoursText,
  keyFrom,
  oneLanguageOnly,
  parseHours,
  proposalsApi,
  shownVersion,
  westernDigits,
  type Bilingual,
  type DraftRequest,
  type ProposalCatalog,
  type ProposalOption,
  type ProposalOptionVersion,
  type ProposalPriceEntry,
} from '@/lib/proposals/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

const TEXTS = ['name', 'summary', 'includes', 'excludes', 'limits'] as const;
type TextField = (typeof TEXTS)[number];

interface Cost {
  price_entry_id: number;
  label: string;
  quantity: string;
  note: Bilingual;
}

interface Form {
  texts: Record<TextField, Bilingual>;
  pricing: 'hours' | 'fixed';
  hours: string;
  fixed: string;
  feature: string;
  always: boolean;
  requires: number[];
  replaces: number[];
  costs: Cost[];
}

function formFrom(version: ProposalOptionVersion | null, currency: string): Form {
  return {
    texts: {
      name: { ...(version?.names ?? {}) },
      summary: { ...(version?.summary ?? {}) },
      includes: { ...(version?.includes ?? {}) },
      excludes: { ...(version?.excludes ?? {}) },
      limits: { ...(version?.limits ?? {}) },
    },
    pricing: version?.pricing === 'fixed' ? 'fixed' : 'hours',
    hours: version && version.default_minutes > 0 ? hoursText(version.default_minutes) : '',
    fixed: version?.fixed_price_minor != null ? toDecimalString(version.fixed_price_minor, currency) : '',
    feature: version?.feature_key ?? '',
    always: version?.always_included ?? false,
    requires: (version?.requires ?? []).map((l) => l.option_id),
    replaces: (version?.replaces ?? []).map((l) => l.option_id),
    costs: (version?.costs ?? []).map((c) => ({ price_entry_id: c.price_entry_id, label: `${c.provider}: ${c.item}`, quantity: String(c.quantity), note: { ...(c.quantity_note ?? {}) } })),
  };
}

export interface OptionSheetProps {
  catalog: ProposalCatalog;
  /** The option to open; none to add one. */
  option?: ProposalOption;
  /** The group a new option starts in. */
  groupId?: number;
  prices: ProposalPriceEntry[];
  canWrite: boolean;
  onClose: () => void;
  onChanged: () => void;
}

/** The panel: a new option at once, an existing one once its versions are here. */
export function OptionSheet(props: OptionSheetProps) {
  const t = useTranslation('admin');
  const optionId = props.option?.id ?? null;
  const loaded = useFetch(() => (optionId === null ? Promise.resolve(null) : proposalsApi.option(optionId)), [optionId]);

  return (
    <Sheet open onOpenChange={(open) => !open && props.onClose()}>
      <SheetContent className="w-full gap-5 text-sm sm:max-w-2xl" data-testid="option-sheet">
        {optionId !== null && loaded.data === null ? (
          <>
            <SheetHeader>
              <SheetTitle className="text-lg">{t('proposals.option.title', 'Option')}</SheetTitle>
              <SheetDescription className="sr-only">{t('proposals.option.loading', 'Loading the option…')}</SheetDescription>
            </SheetHeader>
            {loaded.error ? (
              <LoadProblem forbidden={loaded.forbidden} message={t('proposals.option.error', 'The option could not be loaded.')} onRetry={loaded.refetch} area={t('proposals.area', 'the proposal catalog')} />
            ) : (
              <p className="text-muted-foreground">{t('proposals.option.loading', 'Loading the option…')}</p>
            )}
          </>
        ) : (
          <OptionForm {...props} option={loaded.data ?? undefined} />
        )}
      </SheetContent>
    </Sheet>
  );
}

function OptionForm({ catalog, option, groupId, prices, canWrite, onClose, onChanged }: OptionSheetProps) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const toast = useToast();
  const localName = useLocalName();
  const dates = useDateDisplay();
  const [live, setLive] = useState<ProposalOption | undefined>(option);
  const [form, setForm] = useState<Form>(() => formFrom(option?.draft ?? option?.current ?? null, catalog.currency));
  const [key, setKey] = useState('');
  const [keyTouched, setKeyTouched] = useState(false);
  const [group, setGroup] = useState<number | null>(option?.group_id ?? groupId ?? catalog.groups?.[0]?.id ?? null);
  const [busy, setBusy] = useState<'save' | 'publish' | 'other' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [asking, setAsking] = useState<'publish' | 'discard' | null>(null);
  const [note, setNote] = useState('');

  const disabled = !canWrite || (live?.archived_at ?? null) !== null;
  const set = (change: Partial<Form>) => setForm((f) => ({ ...f, ...change }));
  const setText = (field: TextField, value: Bilingual) => setForm((f) => ({ ...f, texts: { ...f.texts, [field]: value } }));
  const title = live ? localName((shownVersion(live)?.names ?? {}) as Record<string, string>, live.key) : t('proposals.option.new', 'New option');
  const changed = !live || group !== live.group_id || JSON.stringify(form) !== JSON.stringify(formFrom(live.draft ?? live.current ?? null, catalog.currency));
  const half = TEXTS.filter((field) => oneLanguageOnly(form.texts[field]));

  /** What the form says, or null with the problem shown. */
  const request = (): DraftRequest | null => {
    const name = filled(form.texts.name);
    if (!name.en && !name.ar) {
      setProblem(t('proposals.option.needName', 'Give it a name.'));
      return null;
    }
    const minutes = form.hours.trim() === '' ? 0 : parseHours(form.hours);
    if (form.pricing === 'hours' && minutes === null) {
      setProblem(t('proposals.option.badHours', 'Write the hours as 30, 1.5 or 1:30.'));
      return null;
    }
    let fixed: number | null = null;
    if (form.pricing === 'fixed' && form.fixed.trim() !== '') {
      try {
        fixed = parseMoney(form.fixed, catalog.currency);
      } catch {
        setProblem(t('proposals.option.badPrice', 'That price is not an amount in {currency}.', { currency: catalog.currency }));
        return null;
      }
    }
    const costs: NonNullable<DraftRequest['costs']> = [];
    for (const cost of form.costs) {
      const quantity = Number(westernDigits(cost.quantity).trim());
      if (!Number.isInteger(quantity) || quantity < 1) {
        setProblem(t('proposals.option.badQuantity', 'A running cost’s quantity is a whole number from 1.'));
        return null;
      }
      costs.push({ price_entry_id: cost.price_entry_id, quantity, quantity_note: filled(cost.note) });
    }
    return {
      name,
      summary: filled(form.texts.summary),
      includes: filled(form.texts.includes),
      excludes: filled(form.texts.excludes),
      limits: filled(form.texts.limits),
      pricing: form.pricing,
      ...(form.pricing === 'hours' ? { default_minutes: minutes ?? 0 } : { fixed_price_minor: fixed }),
      feature_key: form.feature.trim() === '' ? null : keyFrom(form.feature),
      always_included: form.always,
      requires: form.requires,
      replaces: form.replaces,
      costs,
    };
  };

  /** Saves the draft; the option as it is now, or null with the problem shown. */
  const write = async (): Promise<ProposalOption | null> => {
    setProblem(null);
    const body = request();
    if (body === null) return null;
    if (group === null) {
      setProblem(t('proposals.option.needGroup', 'Choose the phase or heading it belongs to.'));
      return null;
    }
    if (!live) {
      const newKey = key.trim() || keyFrom(form.texts.name.en ?? '');
      if (newKey === '') {
        setProblem(t('proposals.option.needKey', 'Give it a short key in English letters, such as android.'));
        return null;
      }
      return proposalsApi.createOption(catalog.id, { ...body, name: body.name ?? {}, key: newKey, group_id: group });
    }
    if (group !== live.group_id) await proposalsApi.updateOption(live.id, { group_id: group });
    return proposalsApi.saveDraft(live.id, body);
  };

  const act = async (what: 'save' | 'publish' | 'other', work: () => Promise<void>) => {
    setBusy(what);
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  const save = () =>
    void act('save', async () => {
      const saved = await write();
      if (!saved) return;
      toast.addToast(t('proposals.option.saved', 'Draft saved. Publish it to use it in proposals.'), 'success');
      onChanged();
      onClose();
    });

  const publish = () =>
    void act('publish', async () => {
      // The draft is kept even when publishing is refused, so nothing typed is lost.
      const saved = live?.draft && !changed ? live : await write();
      if (!saved) return;
      setLive(saved);
      onChanged();
      await proposalsApi.publish(saved.id, note.trim());
      toast.addToast(t('proposals.option.published', 'Published. New proposals use it from now on.'), 'success');
      onChanged();
      onClose();
    });

  return (
    <>
      <SheetHeader>
        <SheetTitle className="text-lg">
          <UserText>{title}</UserText>
        </SheetTitle>
        <SheetDescription className="text-sm">
          {live?.current
            ? t('proposals.option.versionNow', 'Proposals use version {version}. Changes here are a draft until you publish them.', { version: live.current.version })
            : t('proposals.option.neverPublished', 'A draft until you publish it. Proposals can’t use it yet.')}
        </SheetDescription>
      </SheetHeader>

      <div className="space-y-5">
        <BilingualField id="option-name" label={t('proposals.option.name', 'Name')} value={form.texts.name} maxLength={200} disabled={disabled} onChange={(v) => setText('name', v)} />

        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <label htmlFor="option-group" className="text-xs font-semibold">
              {t('proposals.option.group', 'Phase or heading')}
            </label>
            <Select value={group === null ? undefined : String(group)} onValueChange={(v) => setGroup(Number(v))} disabled={disabled}>
              <SelectTrigger id="option-group" className="w-full">
                <SelectValue placeholder={t('proposals.choose', 'Choose')} />
              </SelectTrigger>
              <SelectContent>
                {(catalog.groups ?? [])
                  .filter((g) => g.archived_at === null || g.id === group)
                  .map((g) => (
                    <SelectItem key={g.id} value={String(g.id)}>
                      {localName(g.names as Record<string, string>, g.name)}
                    </SelectItem>
                  ))}
              </SelectContent>
            </Select>
          </div>
          {live ? (
            <div className="space-y-1.5">
              <span className="text-xs font-semibold">{t('proposals.option.key', 'Key')}</span>
              <p className="flex min-h-10 items-center">
                <bdi dir="ltr" className="font-mono">
                  {live.key}
                </bdi>
              </p>
            </div>
          ) : (
            <Input
              id="option-key"
              dir="ltr"
              className="font-mono"
              label={t('proposals.option.key', 'Key')}
              helperText={t('proposals.option.keyHint', 'Short, and it never changes. Spreadsheets find the option by it.')}
              value={keyTouched ? key : keyFrom(form.texts.name.en ?? '')}
              onChange={(e) => {
                setKeyTouched(true);
                setKey(e.target.value.toLowerCase());
              }}
              maxLength={60}
            />
          )}
        </div>

        <BilingualField id="option-summary" label={t('proposals.option.summary', 'In a line or two')} value={form.texts.summary} rows={2} maxLength={1000} disabled={disabled} onChange={(v) => setText('summary', v)} />
        <BilingualField id="option-includes" label={t('proposals.option.includes', 'Includes')} value={form.texts.includes} rows={4} maxLength={5000} disabled={disabled} onChange={(v) => setText('includes', v)} />
        <BilingualField id="option-excludes" label={t('proposals.option.excludes', 'Not included')} value={form.texts.excludes} rows={2} maxLength={5000} disabled={disabled} onChange={(v) => setText('excludes', v)} />
        <BilingualField
          id="option-limits"
          label={t('proposals.option.limits', 'Accepted limits')}
          hint={t('proposals.option.limitsHint', 'Anything not written here is a change request.')}
          value={form.texts.limits}
          rows={2}
          maxLength={5000}
          disabled={disabled}
          onChange={(v) => setText('limits', v)}
        />

        <div className="grid gap-4 sm:grid-cols-2">
          <div className="space-y-1.5">
            <label htmlFor="option-pricing" className="text-xs font-semibold">
              {t('proposals.option.pricing', 'Priced by')}
            </label>
            <Select value={form.pricing} onValueChange={(v) => set({ pricing: v === 'fixed' ? 'fixed' : 'hours' })} disabled={disabled}>
              <SelectTrigger id="option-pricing" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="hours">{t('proposals.option.byHours', 'Hours, at the hourly rate')}</SelectItem>
                <SelectItem value="fixed">{t('proposals.option.byPrice', 'A fixed price')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {form.pricing === 'hours' ? (
            <Input
              id="option-hours"
              dir="ltr"
              inputMode="decimal"
              label={t('proposals.option.defaultHours', 'Usual hours')}
              placeholder="30"
              value={form.hours}
              disabled={disabled}
              onChange={(e) => set({ hours: e.target.value })}
            />
          ) : (
            <div className="space-y-1.5">
              <label htmlFor="option-fixed" className="text-xs font-semibold">
                {t('proposals.option.price', 'Price')}
              </label>
              <MoneyInput id="option-fixed" currency={catalog.currency} value={form.fixed} disabled={disabled} onValueChange={(fixed) => set({ fixed })} />
            </div>
          )}
        </div>

        <label className="flex items-start gap-2">
          <Checkbox className="mt-0.5" checked={form.always} disabled={disabled} onCheckedChange={(v) => set({ always: v === true })} />
          <span>{t('proposals.option.always', 'In every proposal from this catalog')}</span>
        </label>

        <OptionPicker
          id="option-requires"
          label={t('proposals.option.requires', 'Needs')}
          hint={t('proposals.option.requiresHint', 'Picking this option adds these too.')}
          options={catalog.options ?? []}
          self={live?.id}
          chosen={form.requires}
          disabled={disabled}
          onChange={(requires) => set({ requires })}
        />
        <OptionPicker
          id="option-replaces"
          label={t('proposals.option.replaces', 'Instead of')}
          hint={t('proposals.option.replacesHint', 'It can’t be picked together with these.')}
          options={catalog.options ?? []}
          self={live?.id}
          chosen={form.replaces}
          disabled={disabled}
          onChange={(replaces) => set({ replaces })}
        />

        <Input
          id="option-feature"
          dir="ltr"
          label={t('proposals.option.feature', 'Shared work')}
          helperText={t('proposals.option.featureHint', 'Options with the same word share work, such as sign-in. It is charged once in a proposal.')}
          value={form.feature}
          disabled={disabled}
          maxLength={60}
          onChange={(e) => set({ feature: e.target.value })}
        />

        <RunningCosts costs={form.costs} prices={prices} disabled={disabled} onChange={(costs) => set({ costs })} />

        {live && (live.versions ?? []).length > 0 && (
          <section className="space-y-2">
            <h3 className="text-sm font-medium">{t('proposals.option.history', 'Published versions')}</h3>
            <ul className="divide-y divide-border rounded-md border border-border">
              {(live.versions ?? []).map((v) => (
                <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                  <span>
                    {t('proposals.option.versionN', 'Version {version}', { version: v.version })}
                    {v.note ? (
                      <UserText className="ms-2 text-muted-foreground">
                        {v.note}
                      </UserText>
                    ) : null}
                  </span>
                  <span className="text-muted-foreground">
                    <OptionCost version={v} currency={catalog.currency} />
                    <span className="ms-3">{dates.date(v.published_at)}</span>
                  </span>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>

      {half.length > 0 && canWrite && (
        <p className="text-sm text-muted-foreground" data-testid="option-one-language">
          {t('proposals.option.bothLanguages', 'Some text is in one language only. You can save the draft; publishing needs both.')}
        </p>
      )}
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {canWrite && (
        <SheetFooter className="flex-wrap">
          {live && (
            <Button
              variant="outline"
              className="sm:me-auto"
              disabled={busy !== null}
              onClick={() =>
                void act('other', async () => {
                  await proposalsApi.updateOption(live.id, { archived: live.archived_at === null });
                  onChanged();
                  onClose();
                })
              }
            >
              {live.archived_at === null ? t('proposals.archive', 'Archive') : t('proposals.restore', 'Bring back')}
            </Button>
          )}
          {live?.draft && live.current && !disabled && (
            <Button variant="outline" disabled={busy !== null} onClick={() => setAsking('discard')} data-testid="option-discard">
              {t('proposals.option.discard', 'Throw away the draft')}
            </Button>
          )}
          {!disabled && (
            <>
              <Button variant="outline" loading={busy === 'publish'} disabled={busy !== null || (!changed && !live?.draft)} onClick={() => setAsking('publish')} data-testid="option-publish">
                {t('proposals.option.publish', 'Publish')}
              </Button>
              <Button loading={busy === 'save'} disabled={busy !== null || !changed} onClick={save} data-testid="option-save">
                {t('proposals.option.save', 'Save draft')}
              </Button>
            </>
          )}
        </SheetFooter>
      )}

      <Dialog open={asking === 'publish'} onOpenChange={(open) => !open && setAsking(null)}>
        <DialogContent data-testid="option-publish-dialog">
          <DialogHeader>
            <DialogTitle>{t('proposals.option.publishTitle', 'Publish this option?')}</DialogTitle>
            <DialogDescription>{t('proposals.option.publishHint', 'New proposals use it from now on, and this version can never change. Proposals already sent keep theirs.')}</DialogDescription>
          </DialogHeader>
          <Input id="option-note" label={t('proposals.option.note', 'What changed, in a line')} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
          <DialogFooter>
            <Button variant="outline" onClick={() => setAsking(null)}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button
              data-testid="option-publish-confirm"
              onClick={() => {
                setAsking(null);
                publish();
              }}
            >
              {t('proposals.option.publish', 'Publish')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <ConfirmAction
        open={asking === 'discard'}
        onOpenChange={(open) => !open && setAsking(null)}
        title={t('proposals.option.discardTitle', 'Throw away the draft?')}
        description={t('proposals.option.discardHint', 'The changes are lost. Proposals keep using the published version.')}
        confirmLabel={t('proposals.option.discard', 'Throw away the draft')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={() =>
          act('other', async () => {
            if (live) await proposalsApi.discardDraft(live.id);
            onChanged();
            onClose();
          })
        }
      />
    </>
  );
}

/** Other options of the catalog, as chips with an "add" select. */
function OptionPicker({
  id,
  label,
  hint,
  options,
  self,
  chosen,
  disabled,
  onChange,
}: {
  id: string;
  label: string;
  hint: string;
  options: ProposalOption[];
  self?: number;
  chosen: number[];
  disabled: boolean;
  onChange: (ids: number[]) => void;
}) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const nameOf = (option: ProposalOption) => localName((shownVersion(option)?.names ?? {}) as Record<string, string>, option.key);
  const left = options.filter((o) => o.id !== self && o.archived_at === null && !chosen.includes(o.id));

  return (
    <Chosen
      id={id}
      label={label}
      hint={hint}
      disabled={disabled}
      add={left.map((o) => ({ id: o.id, name: nameOf(o) }))}
      onAdd={(added) => onChange([...chosen, added])}
    >
      {chosen.map((optionId) => {
        const option = options.find((o) => o.id === optionId);
        const name = option ? nameOf(option) : t('proposals.option.archivedOption', 'An archived option');
        return (
          <Badge key={optionId} variant="outline" className="gap-1">
            <UserText>{name}</UserText>
            {!disabled && (
              <button type="button" className="-me-1 p-1" aria-label={t('proposals.remove', 'Remove {name}', { name })} onClick={() => onChange(chosen.filter((x) => x !== optionId))}>
                <Icon name="close" size={12} />
              </button>
            )}
          </Badge>
        );
      })}
    </Chosen>
  );
}

function Chosen({
  id,
  label,
  hint,
  disabled,
  add,
  onAdd,
  children,
}: {
  id: string;
  label: string;
  hint: string;
  disabled: boolean;
  add: { id: number; name: string }[];
  onAdd: (id: number) => void;
  children: ReactNode[];
}) {
  const t = useTranslation('admin');
  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="text-xs font-semibold">
        {label}
      </label>
      <p className="text-sm text-muted-foreground">{hint}</p>
      {children.length > 0 && <div className="flex flex-wrap gap-2">{children}</div>}
      {!disabled && add.length > 0 && (
        // Remounted after each choice, so it always reads "Add".
        <Select key={add.length} value="" onValueChange={(v) => onAdd(Number(v))}>
          <SelectTrigger id={id} className="w-full sm:w-72">
            <SelectValue placeholder={t('proposals.add', 'Add…')} />
          </SelectTrigger>
          <SelectContent>
            {add.map((item) => (
              <SelectItem key={item.id} value={String(item.id)}>
                {item.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      )}
    </div>
  );
}

/** What the customer pays outside providers when they pick this option, from the price book. */
function RunningCosts({ costs, prices, disabled, onChange }: { costs: Cost[]; prices: ProposalPriceEntry[]; disabled: boolean; onChange: (costs: Cost[]) => void }) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const labelOf = (entry: ProposalPriceEntry) => `${entry.provider}: ${localName(entry.items as Record<string, string>, entry.item)}`;
  const change = (index: number, next: Partial<Cost>) => onChange(costs.map((c, i) => (i === index ? { ...c, ...next } : c)));

  return (
    <div className="space-y-3">
      <Chosen
        id="option-costs"
        label={t('proposals.option.costs', 'Running costs it brings')}
        hint={t('proposals.option.costsHint', 'What the customer pays providers, from the price book. It is never part of your price.')}
        disabled={disabled}
        add={prices.filter((p) => p.archived_at === null && !costs.some((c) => c.price_entry_id === p.id)).map((p) => ({ id: p.id, name: labelOf(p) }))}
        onAdd={(id) => {
          const entry = prices.find((p) => p.id === id);
          if (entry) onChange([...costs, { price_entry_id: id, label: labelOf(entry), quantity: '1', note: {} }]);
        }}
      >
        {[]}
      </Chosen>
      {prices.length === 0 && costs.length === 0 && <p className="text-sm text-muted-foreground">{t('proposals.option.noPrices', 'The price book is empty. Add prices there first.')}</p>}
      {costs.map((cost, index) => (
        <div key={cost.price_entry_id} className="space-y-3 rounded-md border border-border p-3">
          <div className="flex items-center justify-between gap-2">
            <UserText className="font-medium">{cost.label}</UserText>
            {!disabled && (
              <Button variant="ghost" size="sm" aria-label={t('proposals.remove', 'Remove {name}', { name: cost.label })} onClick={() => onChange(costs.filter((_, i) => i !== index))}>
                <Icon name="close" />
              </Button>
            )}
          </div>
          <div className="w-28">
            <Input
              id={`cost-quantity-${cost.price_entry_id}`}
              dir="ltr"
              inputMode="numeric"
              label={t('proposals.option.quantity', 'How many')}
              value={cost.quantity}
              disabled={disabled}
              onChange={(e) => change(index, { quantity: e.target.value })}
            />
          </div>
          <BilingualField
            id={`cost-note-${cost.price_entry_id}`}
            label={t('proposals.option.quantityNote', 'What that counts')}
            value={cost.note}
            maxLength={200}
            disabled={disabled}
            onChange={(note) => change(index, { note })}
          />
        </div>
      ))}
    </div>
  );
}
