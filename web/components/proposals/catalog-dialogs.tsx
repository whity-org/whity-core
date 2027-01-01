'use client';

/**
 * The proposal catalog's dialogs (WHIT-1476, design section 44 §4): a catalog
 * with its pricing rules, a phase or heading, and a template proposals start
 * from.
 */

import { useState, type ReactNode } from 'react';
import { BilingualField } from '@/components/proposals/bits';
import { useLocalName } from '@/components/crm/deal-bits';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { CostInputsFields, costInputsForm, readCostInputs, useCostInputsProblem } from '@/components/proposals/cost-inputs';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import {
  filled,
  hoursText,
  keyFrom,
  parseHours,
  parsePercent,
  percentText,
  proposalsApi,
  shownVersion,
  westernDigits,
  type Bilingual,
  type ProposalCatalog,
  type ProposalGroup,
  type ProposalTemplate,
} from '@/lib/proposals/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

/** The frame the catalog's dialogs share: title, fields, the problem, Cancel and Save. */
export function FormDialog({
  title,
  description,
  saveLabel,
  testId,
  other,
  wide = false,
  children,
  onClose,
  onSave,
}: {
  title: string;
  description?: string;
  saveLabel: string;
  testId: string;
  /** A second thing to do with what is open, such as archiving it. */
  other?: { label: string; run: () => Promise<string | null> };
  wide?: boolean;
  children: ReactNode;
  onClose: () => void;
  /** Saves; a string is the problem to show, null means done. */
  onSave: () => Promise<string | null>;
}) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const run = async (work: () => Promise<string | null>) => {
    setBusy(true);
    setProblem(null);
    try {
      setProblem(await work());
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid={testId} className={`max-h-[90vh] overflow-y-auto ${wide ? 'sm:max-w-2xl' : ''}`}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description && <DialogDescription>{description}</DialogDescription>}
        </DialogHeader>
        <div className="space-y-4">{children}</div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          {other && (
            <Button variant="outline" className="sm:me-auto" onClick={() => void run(other.run)} disabled={busy}>
              {other.label}
            </Button>
          )}
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void run(onSave)} loading={busy} data-testid={`${testId}-save`}>
            {saveLabel}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function CatalogDialog({ catalog, onClose, onSaved }: { catalog?: ProposalCatalog; onClose: () => void; onSaved: (catalog: ProposalCatalog) => void }) {
  const t = useTranslation('admin');
  const workspaceCurrency = useWorkspaceCurrency();
  const [name, setName] = useState<Bilingual>({ ...(catalog?.names ?? {}) });
  const [currency, setCurrency] = useState(catalog?.currency ?? workspaceCurrency);
  const [step, setStep] = useState(catalog && catalog.round_to_minor > 0 ? toDecimalString(catalog.round_to_minor, catalog.currency) : '');
  const [share, setShare] = useState(percentText(catalog?.reuse_share_bp ?? 4000));
  const [cap, setCap] = useState(percentText(catalog?.credit_cap_bp ?? 6000));
  const [care, setCare] = useState(percentText(catalog?.care_bp));

  const save = async () => {
    const names = filled(name);
    if (!names.en && !names.ar) return t('proposals.catalog.needName', 'Give the catalog a name.');
    const code = currency.trim().toUpperCase();
    if (!/^[A-Z]{3}$/.test(code)) return t('proposals.catalog.badCurrency', 'A currency is three letters, such as JOD or USD.');
    let round = 0;
    if (step.trim() !== '') {
      try {
        round = parseMoney(step, code);
      } catch {
        return t('proposals.catalog.badStep', 'The price step is not an amount in {currency}.', { currency: code });
      }
    }
    const [shareBp, capBp, careBp] = [parsePercent(share), parsePercent(cap), parsePercent(care)];
    if (shareBp === null || capBp === null || [shareBp, capBp, careBp].some((bp) => Number.isNaN(bp))) {
      return t('proposals.catalog.badPercent', 'Shares are percentages from 0 to 100.');
    }
    const rules = { name: names, round_to_minor: round, reuse_share_bp: shareBp, credit_cap_bp: capBp, care_bp: careBp };
    onSaved(catalog ? await proposalsApi.updateCatalog(catalog.id, rules) : await proposalsApi.createCatalog({ ...rules, currency: code }));
    return null;
  };

  return (
    <FormDialog
      testId="catalog-dialog"
      title={catalog ? t('proposals.catalog.change', 'Change the catalog') : t('proposals.catalog.new', 'New catalog')}
      description={t('proposals.catalog.hint', 'One catalog for each line of business, such as apps or websites, with the rules its prices follow.')}
      saveLabel={catalog ? t('action.save', 'Save') : t('proposals.catalog.add', 'Add the catalog')}
      other={
        catalog && {
          label: catalog.archived_at === null ? t('proposals.archive', 'Archive') : t('proposals.restore', 'Bring back'),
          run: async () => {
            onSaved(await proposalsApi.updateCatalog(catalog.id, { archived: catalog.archived_at === null }));
            return null;
          },
        }
      }
      onClose={onClose}
      onSave={save}
    >
      <BilingualField id="catalog-name" label={t('proposals.option.name', 'Name')} value={name} maxLength={200} onChange={setName} />
      <div className="grid gap-4 sm:grid-cols-2">
        <Input
          id="catalog-currency"
          dir="ltr"
          className="font-mono"
          label={t('proposals.catalog.currency', 'Currency')}
          helperText={catalog ? t('proposals.catalog.currencyFixed', 'It stays: the catalog’s prices are in it.') : undefined}
          value={currency}
          disabled={catalog !== undefined}
          maxLength={3}
          onChange={(e) => setCurrency(e.target.value.toUpperCase())}
        />
        <div className="space-y-1.5">
          <label htmlFor="catalog-step" className="text-xs font-semibold">
            {t('proposals.catalog.step', 'Round prices to')}
          </label>
          <MoneyInput id="catalog-step" currency={/^[A-Z]{3}$/.test(currency) ? currency : workspaceCurrency} value={step} onValueChange={setStep} />
          <p className="text-sm text-muted-foreground">{t('proposals.catalog.stepHint', 'Empty for no rounding.')}</p>
        </div>
        <Input
          id="catalog-share"
          dir="ltr"
          inputMode="decimal"
          label={t('proposals.catalog.share', 'Shared work still costs, %')}
          helperText={t('proposals.catalog.shareHint', 'When two picked options share work, the second one costs this much of its price.')}
          value={share}
          onChange={(e) => setShare(e.target.value)}
        />
        <Input
          id="catalog-cap"
          dir="ltr"
          inputMode="decimal"
          label={t('proposals.catalog.cap', 'Most a credit takes off, %')}
          helperText={t('proposals.catalog.capHint', 'Credits come from work the customer already paid for.')}
          value={cap}
          onChange={(e) => setCap(e.target.value)}
        />
        <Input
          id="catalog-care"
          dir="ltr"
          inputMode="decimal"
          label={t('proposals.catalog.care', 'Yearly care, %')}
          helperText={t('proposals.catalog.careHint', 'A share of the build price. Empty for none.')}
          value={care}
          onChange={(e) => setCare(e.target.value)}
        />
      </div>
    </FormDialog>
  );
}

export function GroupDialog({ catalogId, group, onClose, onSaved }: { catalogId: number; group?: ProposalGroup; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const [name, setName] = useState<Bilingual>({ ...(group?.names ?? {}) });
  const [description, setDescription] = useState<Bilingual>({ ...(group?.description ?? {}) });
  const [phase, setPhase] = useState(group?.is_phase ?? true);

  const save = async () => {
    const names = filled(name);
    if (!names.en && !names.ar) return t('proposals.group.needName', 'Give it a name.');
    const body = { name: names, description: filled(description), is_phase: phase };
    if (group) {
      await proposalsApi.updateGroup(group.id, body);
    } else {
      // The key is only for spreadsheets; a name with no English letters still gets one.
      await proposalsApi.createGroup(catalogId, { ...body, key: keyFrom(names.en ?? '') || `group-${Date.now().toString(36)}` });
    }
    onSaved();
    return null;
  };

  return (
    <FormDialog
      testId="group-dialog"
      title={group ? t('proposals.group.change', 'Change the phase or heading') : t('proposals.group.new', 'Add a phase or heading')}
      saveLabel={group ? t('action.save', 'Save') : t('proposals.group.add', 'Add it')}
      onClose={onClose}
      onSave={save}
      other={
        group && {
          label: group.archived_at === null ? t('proposals.archive', 'Archive') : t('proposals.restore', 'Bring back'),
          run: async () => {
            await proposalsApi.updateGroup(group.id, { archived: group.archived_at === null });
            onSaved();
            return null;
          },
        }
      }
    >
      <BilingualField id="group-name" label={t('proposals.option.name', 'Name')} value={name} maxLength={200} onChange={setName} />
      <BilingualField id="group-description" label={t('proposals.group.description', 'What is in it')} value={description} rows={2} maxLength={1000} onChange={setDescription} />
      <label className="flex items-start gap-2 text-sm">
        <Checkbox className="mt-0.5" checked={phase} onCheckedChange={(v) => setPhase(v === true)} />
        <span>
          <span className="block font-medium">{t('proposals.group.isPhase', 'It is a phase, sold as its own contract')}</span>
          <span className="block text-muted-foreground">{t('proposals.group.isPhaseHint', 'Customers accept each phase on its own. A heading only groups options.')}</span>
        </span>
      </label>
    </FormDialog>
  );
}

/** A template: the options it starts with, its hours where they differ, how long it is valid and its terms. */
export function TemplateDialog({ catalog, template, onClose, onSaved }: { catalog: ProposalCatalog; template?: ProposalTemplate; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const [name, setName] = useState<Bilingual>({ ...(template?.names ?? {}) });
  const [description, setDescription] = useState<Bilingual>({ ...(template?.description ?? {}) });
  const [payment, setPayment] = useState<Bilingual>({ ...(template?.payment_terms ?? {}) });
  const [terms, setTerms] = useState<Bilingual>({ ...(template?.terms ?? {}) });
  const [days, setDays] = useState(String(template?.valid_days ?? 10));
  const [deposit, setDeposit] = useState(percentText(template?.deposit_bp ?? 5000));
  const [costs, setCosts] = useState(() => costInputsForm(template?.cost_inputs));
  const costsProblem = useCostInputsProblem();
  // What the price book sells by size. Without it the sizes typed earlier still show.
  const prices = useFetch(() => proposalsApi.prices(), []);
  const [picks, setPicks] = useState<Record<string, string>>(() =>
    Object.fromEntries((template?.picks ?? []).map((p) => [p.key, p.minutes == null ? '' : hoursText(p.minutes)]))
  );

  const save = async () => {
    const names = filled(name);
    if (!names.en && !names.ar) return t('proposals.template.needName', 'Give the template a name.');
    const valid = Number(westernDigits(days).trim());
    if (!Number.isInteger(valid) || valid < 1 || valid > 365) return t('proposals.template.badDays', 'A proposal is valid for 1 to 365 days.');
    const share = parsePercent(deposit);
    if (share === null || Number.isNaN(share)) return t('proposals.details.badDeposit', 'Write the share as a percentage from 0 to 100.');
    const inputs = readCostInputs(costs);
    if (typeof inputs === 'string') return costsProblem(inputs);
    const list: { key: string; minutes: number | null }[] = [];
    for (const [key, hours] of Object.entries(picks)) {
      const minutes = hours.trim() === '' ? null : parseHours(hours);
      if (hours.trim() !== '' && minutes === null) return t('proposals.option.badHours', 'Write the hours as 30, 1.5 or 1:30.');
      list.push({ key, minutes });
    }
    const body = { name: names, description: filled(description), picks: list, payment_terms: filled(payment), terms: filled(terms), valid_days: valid, deposit_bp: share, cost_inputs: inputs };
    if (template) {
      await proposalsApi.updateTemplate(template.id, body);
    } else {
      await proposalsApi.createTemplate(catalog.id, body);
    }
    onSaved();
    return null;
  };

  const place = new Map((catalog.groups ?? []).map((g, index) => [g.id, index]));
  const options = (catalog.options ?? [])
    .filter((o) => o.archived_at === null || o.key in picks)
    .sort((a, b) => (place.get(a.group_id) ?? 0) - (place.get(b.group_id) ?? 0) || a.position - b.position);

  return (
    <FormDialog
      wide
      testId="template-dialog"
      title={template ? t('proposals.template.change', 'Change the template') : t('proposals.template.new', 'New template')}
      description={t('proposals.template.hint', 'A starting point: the options a kind of job usually has. People change them in each proposal.')}
      saveLabel={template ? t('action.save', 'Save') : t('proposals.template.add', 'Add the template')}
      other={
        template && {
          label: t('proposals.archive', 'Archive'),
          run: async () => {
            await proposalsApi.updateTemplate(template.id, { archived: true });
            onSaved();
            return null;
          },
        }
      }
      onClose={onClose}
      onSave={save}
    >
      <BilingualField id="template-name" label={t('proposals.option.name', 'Name')} value={name} maxLength={200} onChange={setName} />
      <BilingualField id="template-description" label={t('proposals.template.description', 'When to use it')} value={description} rows={2} maxLength={1000} onChange={setDescription} />
      <fieldset className="space-y-2">
        <legend className="text-xs font-semibold">{t('proposals.template.options', 'Options it starts with')}</legend>
        {options.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('proposals.template.noOptions', 'The catalog has no options yet.')}</p>
        ) : (
          <ul className="max-h-72 divide-y divide-border overflow-y-auto rounded-md border border-border">
            {options.map((option) => {
              const version = shownVersion(option);
              const label = localName((version?.names ?? {}) as Record<string, string>, option.key);
              const picked = option.key in picks;
              return (
                <li key={option.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-3 py-1">
                  <label className="flex flex-1 items-center gap-2 text-sm">
                    <Checkbox
                      checked={picked}
                      onCheckedChange={(v) =>
                        setPicks((p) => {
                          const next = { ...p };
                          if (v === true) next[option.key] = '';
                          else delete next[option.key];
                          return next;
                        })
                      }
                    />
                    <UserText>{label}</UserText>
                  </label>
                  {picked && version?.pricing !== 'fixed' && (
                    <Input
                      id={`template-hours-${option.id}`}
                      dir="ltr"
                      inputMode="decimal"
                      className="w-24"
                      aria-label={t('proposals.template.hoursFor', 'Hours for {name}', { name: label })}
                      placeholder={version ? hoursText(version.default_minutes) : ''}
                      value={picks[option.key]}
                      onChange={(e) => setPicks((p) => ({ ...p, [option.key]: e.target.value }))}
                    />
                  )}
                </li>
              );
            })}
          </ul>
        )}
        <p className="text-sm text-muted-foreground">{t('proposals.template.hoursHint', 'Leave the hours empty to use each option’s usual ones.')}</p>
      </fieldset>
      <div className="grid gap-4 sm:grid-cols-2">
        <Input id="template-days" dir="ltr" inputMode="numeric" label={t('proposals.template.days', 'Valid for, days')} value={days} onChange={(e) => setDays(e.target.value)} />
        <Input id="template-deposit" dir="ltr" inputMode="decimal" label={t('proposals.details.deposit', 'Paid when a phase is accepted, %')} value={deposit} onChange={(e) => setDeposit(e.target.value)} />
      </div>
      <fieldset className="space-y-2">
        <legend className="text-xs font-semibold">{t('proposals.costs.title', 'Running costs')}</legend>
        <CostInputsFields
          id="template-cost"
          units={(prices.data?.data ?? []).flatMap((p) => (p.tier_group && p.capacity_unit ? [p.capacity_unit] : []))}
          value={costs}
          onChange={setCosts}
        />
      </fieldset>
      <BilingualField id="template-payment" label={t('proposals.template.payment', 'How it is paid')} value={payment} rows={2} maxLength={2000} onChange={setPayment} />
      <BilingualField id="template-terms" label={t('proposals.template.terms', 'Terms')} value={terms} rows={4} maxLength={10000} onChange={setTerms} />
    </FormDialog>
  );
}
