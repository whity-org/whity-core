'use client';

/**
 * The KPI forms (WHIT-1511, design section 48 §4): add one, change its words
 * and owner, set its targets, and type its number. What a KPI is made of is
 * fixed once it exists, so only the first form asks for it.
 */

import { useState, type ReactNode } from 'react';
import { LoadProblem } from '@/components/load-problem';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useLocalName } from '@/components/crm/deal-bits';
import { useFetch } from '@/hooks/useFetch';
import { kpisApi, refusalText, type Kpi, type KpiChoices, type KpiRecord, type KpiRequest, type KpiUnit } from '@/lib/goals/api';
import { dayKey } from '@/lib/time/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { BilingualInput, type BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { IconButton } from '@whity/ui/icon-button';
import { MoneyInput } from '@whity/ui/money/money-input';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';

export const NONE = 'none';
const OU = 'ou:';

export function useProblem() {
  const t = useTranslation('admin');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const run = async (work: () => Promise<void>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(refusalText(e) ?? t('goals.error.save', 'It could not be saved. Check your connection and try again.'));
    } finally {
      setBusy(false);
    }
  };
  return { busy, problem, setProblem, run };
}

/** Commas, spaces and Arabic-Indic digits as typed become the plain number the server reads. */
export function plainNumber(text: string): string {
  return text
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/٫/g, '.')
    .replace(/[,٬%\s]/g, '');
}

function names(value: BilingualValue): { en?: string; ar?: string } {
  return { ...(value.en?.trim() ? { en: value.en.trim() } : {}), ...(value.ar?.trim() ? { ar: value.ar.trim() } : {}) };
}

export function Shell({ title, description, problem, footer, onOpenChange, children, testId }: { title: string; description: string; problem: string | null; footer: ReactNode; onOpenChange: (open: boolean) => void; children: ReactNode; testId: string }) {
  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto" data-testid={testId}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        <div className="space-y-4">{children}</div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>{footer}</DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function Field({ id, label, hint, children }: { id: string; label: string; hint?: string; children: ReactNode }) {
  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="text-sm font-medium">
        {label}
      </label>
      {children}
      {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
    </div>
  );
}

export function Choice({ id, label, hint, value, onChange, options, placeholder }: { id: string; label: string; hint?: string; value: string | undefined; onChange: (value: string) => void; options: Array<{ value: string; label: string }>; placeholder?: string }) {
  return (
    <Field id={id} label={label} hint={hint}>
      <Select value={value} onValueChange={onChange}>
        <SelectTrigger id={id} className="w-full" data-testid={id}>
          <SelectValue placeholder={placeholder} />
        </SelectTrigger>
        <SelectContent>
          {options.map((o) => (
            <SelectItem key={o.value} value={o.value}>
              {o.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </Field>
  );
}

/** A number in the KPI's own unit: money with its currency, or a plain or percent field. */
export function NumberField({ id, label, unit, currency, value, onChange }: { id: string; label: string; unit: KpiUnit; currency?: string | null; value: string; onChange: (value: string) => void }) {
  if (unit === 'money' && currency) {
    return (
      <Field id={id} label={label}>
        <MoneyInput id={id} currency={currency} value={value} onValueChange={onChange} data-testid={id} />
      </Field>
    );
  }
  return <Input id={id} label={unit === 'percent' ? `${label} (%)` : label} inputMode="decimal" dir="ltr" value={value} onChange={(e) => onChange(e.target.value)} data-testid={id} />;
}

function NameField({ value, onChange }: { value: BilingualValue; onChange: (value: BilingualValue) => void }) {
  const t = useTranslation('admin');
  const tc = useTranslation('common');
  return (
    <BilingualInput
      id="kpi-name"
      label={t('goals.form.name', 'Name')}
      description={t('goals.form.nameHint', 'One language is enough.')}
      value={value}
      onChange={onChange}
      arLabel={tc('localizedName.arabic', 'Arabic')}
      enLabel={tc('localizedName.english', 'English')}
      presentLabel={tc('localizedName.set', 'Set')}
      emptyLabel={tc('localizedName.empty', 'Empty')}
    />
  );
}

export function NewKpiDialog({ onOpenChange, onSaved }: { onOpenChange: (open: boolean) => void; onSaved: (kpi: KpiRecord) => void }) {
  const t = useTranslation('admin');
  const choices = useFetch(() => kpisApi.choices(), []);
  if (choices.data) return <NewKpiForm choices={choices.data} onOpenChange={onOpenChange} onSaved={onSaved} />;
  return (
    <Shell title={t('goals.new', 'Add KPI')} description={t('goals.form.newHint', 'A number the company watches, and what it should reach.')} problem={null} footer={null} onOpenChange={onOpenChange} testId="kpi-new-loading">
      {choices.error ? (
        <LoadProblem forbidden={choices.forbidden} message={t('goals.error.choices', 'What can be counted could not be loaded.')} onRetry={() => void choices.refetch()} area={t('goals.area', 'goals and KPIs')} />
      ) : (
        <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      )}
    </Shell>
  );
}

function NewKpiForm({ choices, onOpenChange, onSaved }: { choices: KpiChoices; onOpenChange: (open: boolean) => void; onSaved: (kpi: KpiRecord) => void }) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const { busy, problem, setProblem, run } = useProblem();
  const [source, setSource] = useState<KpiRequest['source']>(choices.metrics.length > 0 ? 'counted' : 'typed');
  const [metricKey, setMetricKey] = useState<string | undefined>(undefined);
  const [name, setName] = useState<BilingualValue>({});
  const [named, setNamed] = useState(false);
  const [unit, setUnit] = useState<KpiUnit>('number');
  const [direction, setDirection] = useState<Kpi['direction']>('up');
  const [cadence, setCadence] = useState<Kpi['cadence']>('month');
  const [branch, setBranch] = useState(NONE);
  const [calendar, setCalendar] = useState<string | undefined>(choices.calendars[0] ? String(choices.calendars[0].id) : undefined);
  const [owner, setOwner] = useState<string | undefined>(undefined);
  const [target, setTarget] = useState('');
  const [by, setBy] = useState<string | null>(null);
  const [shown, setShown] = useState(false);

  const metric = source === 'counted' ? choices.metrics.find((m) => m.key === metricKey) : undefined;
  const actualUnit = metric?.unit ?? unit;
  // The workspace's own periods only once it has a calendar to count them by (#2863).
  const cadences = (metric?.cadences ?? (['week', 'month', 'quarter', 'period'] as const)).filter((c) => c !== 'period' || choices.calendars.length > 0);
  const cadenceLabel = { week: t('goals.form.week', 'Week'), month: t('goals.form.month', 'Month'), quarter: t('goals.form.quarter', 'Quarter'), period: t('goals.form.period', 'Period of a calendar') };
  const byBranch = source !== 'counted' || Boolean(metric?.by_branch);
  const byOu = source !== 'counted' || Boolean(metric?.by_ou);
  // A branch is its id; a unit with the units in it is `ou:` and its id.
  const scope = branch === NONE || (branch.startsWith(OU) ? !byOu : !byBranch) ? null : branch;

  const save = () => {
    if (source === 'counted' && !metric) return setProblem(t('goals.form.needMetric', 'Choose what {product} should count.'));
    if (cadence === 'period' && !calendar) return setProblem(t('goals.form.needCalendar', 'Choose the calendar whose periods it is counted for.'));
    if (Object.keys(names(name)).length === 0) return setProblem(t('goals.form.needName', 'Give it a name.'));
    const amount = plainNumber(target);
    if ((amount === '') !== (by === null)) return setProblem(t('goals.form.needBoth', 'A target needs a number and a date.'));
    return run(async () => {
      onSaved(
        await kpisApi.create({
          name: names(name),
          source,
          ...(source === 'counted' ? { metric: metricKey, shown_to_all: shown } : { unit, direction }),
          cadence,
          ...(cadence === 'period' ? { period_calendar_id: calendar ? Number(calendar) : null } : {}),
          branch_id: scope === null || scope.startsWith(OU) ? null : Number(scope),
          ...(scope !== null && scope.startsWith(OU) ? { ou_id: Number(scope.slice(OU.length)) } : {}),
          ...(owner ? { owner_profile_id: Number(owner) } : {}),
          targets: amount !== '' && by !== null ? [{ by_date: by, value: amount }] : [],
        })
      );
    });
  };

  const sources: Array<{ value: KpiRequest['source']; label: string; hint: string }> = [
    ...(choices.metrics.length > 0 ? [{ value: 'counted' as const, label: t('goals.source.counted', '{product} counts it'), hint: t('goals.source.countedHint', 'Every night, from your own records') }] : []),
    { value: 'typed', label: t('goals.source.typed', 'A person types it'), hint: t('goals.source.typedHint', 'Its owner adds the number for each period') },
    { value: 'sent', label: t('goals.source.sent', 'Another system sends it'), hint: t('goals.source.sentHint', 'With an API key from Settings › Connections') },
  ];

  return (
    <Shell
      title={t('goals.new', 'Add KPI')}
      description={t('goals.form.newHint', 'A number the company watches, and what it should reach.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="kpi-new"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="kpi-save">
            {t('goals.new', 'Add KPI')}
          </Button>
        </>
      }
    >
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">{t('goals.form.source', 'Where the number comes from')}</legend>
        <RadioGroup value={source} onValueChange={(v) => setSource(v as KpiRequest['source'])}>
          {sources.map((s) => (
            <label key={s.value} htmlFor={`kpi-source-${s.value}`} className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
              <RadioGroupItem id={`kpi-source-${s.value}`} value={s.value} className="mt-1" data-testid={`kpi-source-${s.value}`} />
              <span>
                <span className="block text-sm font-medium">{s.label}</span>
                <span className="block text-sm text-muted-foreground">{s.hint}</span>
              </span>
            </label>
          ))}
        </RadioGroup>
      </fieldset>

      {source === 'counted' ? (
        <Choice
          id="kpi-metric"
          label={t('goals.form.metric', 'What to count')}
          placeholder={t('goals.form.choose', 'Choose')}
          hint={metric ? localName(metric.description) : undefined}
          value={metricKey}
          onChange={(key) => {
            const chosen = choices.metrics.find((m) => m.key === key);
            setMetricKey(key);
            if (!named && chosen) setName({ en: chosen.label.en, ar: chosen.label.ar });
            if (chosen && !chosen.cadences.includes(cadence)) setCadence(chosen.cadences[0]);
          }}
          options={choices.metrics.map((m) => ({ value: m.key, label: localName(m.label) }))}
        />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2">
          <Choice
            id="kpi-unit"
            label={t('goals.form.unit', 'Kind of number')}
            value={unit}
            onChange={(v) => setUnit(v as KpiUnit)}
            options={[
              { value: 'number', label: t('goals.unit.number', 'Number') },
              { value: 'percent', label: t('goals.unit.percent', 'Percent') },
              { value: 'money', label: t('goals.unit.money', 'Money ({currency})', { currency: choices.currency }) },
            ]}
          />
          <Choice
            id="kpi-direction"
            label={t('goals.form.direction', 'Better when it is')}
            value={direction}
            onChange={(v) => setDirection(v as Kpi['direction'])}
            options={[
              { value: 'up', label: t('goals.direction.up', 'Higher') },
              { value: 'down', label: t('goals.direction.down', 'Lower') },
            ]}
          />
        </div>
      )}

      <NameField
        value={name}
        onChange={(v) => {
          setNamed(true);
          setName(v);
        }}
      />

      <div className="grid gap-4 sm:grid-cols-2">
        <Choice id="kpi-cadence" label={t('goals.form.cadence', 'Counted for each')} value={cadence} onChange={(v) => setCadence(v as Kpi['cadence'])} options={cadences.map((c) => ({ value: c, label: cadenceLabel[c] }))} />
        <Choice id="kpi-owner" label={t('goals.form.owner', 'Owner')} placeholder={t('goals.form.ownerYou', 'You')} value={owner} onChange={setOwner} options={choices.people.map((p) => ({ value: String(p.profile_id), label: p.name }))} />
        {cadence === 'period' && (
          <Choice
            id="kpi-calendar"
            label={t('goals.form.calendar', 'Calendar')}
            placeholder={t('goals.form.choose', 'Choose')}
            value={calendar}
            onChange={setCalendar}
            options={choices.calendars.map((c) => ({ value: String(c.id), label: localName(c.names, c.name) }))}
          />
        )}
        {choices.branches.length > 1 && (byBranch || byOu) && (
          <Choice
            id="kpi-branch"
            label={t('goals.form.branch', 'About')}
            value={scope ?? NONE}
            onChange={setBranch}
            options={[
              { value: NONE, label: t('goals.form.company', 'The whole company') },
              ...(byBranch ? choices.branches.map((b) => ({ value: String(b.id), label: b.name })) : []),
              ...(byOu ? choices.branches.map((b) => ({ value: `${OU}${b.id}`, label: t('goals.ouAndBelow', '{unit} and the units in it', { unit: b.name }) })) : []),
            ]}
          />
        )}
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        <NumberField id="kpi-target" label={t('goals.form.target', 'Target, if there is one')} unit={actualUnit} currency={choices.currency} value={target} onChange={setTarget} />
        <DatePicker label={t('goals.form.by', 'Reach it by')} value={by ?? undefined} onChange={(d) => setBy(d ? dayKey(d) : null)} />
      </div>

      {source === 'counted' && (
        <label className="flex items-start gap-2 text-sm">
          <Checkbox className="mt-0.5" checked={shown} onCheckedChange={(v) => setShown(v === true)} data-testid="kpi-shown" />
          <span>{t('goals.form.shown', 'Show the number to everyone who sees KPIs. Otherwise only people who may open this data see it; the others see whether the target was reached.')}</span>
        </label>
      )}
    </Shell>
  );
}

export function EditKpiDialog({ kpi, onOpenChange, onSaved }: { kpi: KpiRecord; onOpenChange: (open: boolean) => void; onSaved: (kpi: KpiRecord) => void }) {
  const t = useTranslation('admin');
  const { busy, problem, setProblem, run } = useProblem();
  const choices = useFetch(() => kpisApi.choices(), []);
  const [name, setName] = useState<BilingualValue>({ en: kpi.names.en, ar: kpi.names.ar });
  const [description, setDescription] = useState(kpi.description);
  const [owner, setOwner] = useState(kpi.owner ? String(kpi.owner.profile_id) : NONE);
  const people = choices.data?.people.map((p) => ({ value: String(p.profile_id), label: p.name })) ?? (kpi.owner ? [{ value: String(kpi.owner.profile_id), label: kpi.owner.name }] : []);

  const save = () => {
    if (Object.keys(names(name)).length === 0) return setProblem(t('goals.form.needName', 'Give it a name.'));
    return run(async () => onSaved(await kpisApi.update(kpi.id, { name: names(name), description, owner_profile_id: owner === NONE ? null : Number(owner) })));
  };

  return (
    <Shell
      title={t('goals.edit.title', 'Change KPI')}
      description={t('goals.edit.hint', 'Where its number comes from and its period stay as they are, because the numbers it already has depend on them.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="kpi-edit"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="kpi-save">
            {t('goals.save', 'Save changes')}
          </Button>
        </>
      }
    >
      <NameField value={name} onChange={setName} />
      <Field id="kpi-description" label={t('goals.form.description', 'What it means')}>
        <Textarea id="kpi-description" rows={3} maxLength={1000} value={description} onChange={(e) => setDescription(e.target.value)} />
      </Field>
      <Choice id="kpi-owner" label={t('goals.form.owner', 'Owner')} value={owner} onChange={setOwner} options={[{ value: NONE, label: t('goals.form.noOwner', 'No owner') }, ...people]} />
    </Shell>
  );
}

export function TargetsDialog({ kpi, onOpenChange, onSaved }: { kpi: KpiRecord; onOpenChange: (open: boolean) => void; onSaved: (kpi: KpiRecord) => void }) {
  const t = useTranslation('admin');
  const { busy, problem, setProblem, run } = useProblem();
  const [rows, setRows] = useState<Array<{ key: number; by: string | null; value: string }>>(() =>
    kpi.targets.length > 0 ? kpi.targets.map((x, i) => ({ key: i, by: x.by_date, value: x.value ?? '' })) : [{ key: 0, by: null, value: '' }]
  );
  const patch = (key: number, change: Partial<{ by: string | null; value: string }>) => setRows((all) => all.map((r) => (r.key === key ? { ...r, ...change } : r)));

  const save = () => {
    const filled = rows.map((r) => ({ by: r.by, value: plainNumber(r.value) })).filter((r) => r.by !== null || r.value !== '');
    if (filled.some((r) => r.by === null || r.value === '')) return setProblem(t('goals.form.needBoth', 'A target needs a number and a date.'));
    return run(async () => onSaved(await kpisApi.setTargets(kpi.id, { targets: filled.map((r) => ({ by_date: r.by as string, value: r.value })) })));
  };

  return (
    <Shell
      title={t('goals.targets.title', 'Targets')}
      description={t('goals.targets.hint', 'What the number should reach, and by when. Each period works towards the next date; after the last one, its number is the level to keep.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="kpi-targets-dialog"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="kpi-save">
            {t('goals.targets.save', 'Save targets')}
          </Button>
        </>
      }
    >
      {rows.map((r) => (
        <div key={r.key} className="grid grid-cols-[1fr_auto] items-end gap-3 border-b pb-4 last:border-b-0 sm:grid-cols-[1fr_1fr_auto] sm:border-b-0 sm:pb-0">
          <div className="col-span-2 sm:col-span-1">
            <NumberField id={`kpi-target-${r.key}`} label={t('goals.targets.number', 'Reach')} unit={kpi.unit} currency={kpi.currency} value={r.value} onChange={(value) => patch(r.key, { value })} />
          </div>
          <DatePicker label={t('goals.targets.by', 'By')} value={r.by ?? undefined} onChange={(d) => patch(r.key, { by: d ? dayKey(d) : null })} />
          <IconButton icon="close" label={t('goals.targets.remove', 'Remove this target')} onClick={() => setRows((all) => all.filter((x) => x.key !== r.key))} />
        </div>
      ))}
      <Button variant="outline" size="sm" onClick={() => setRows((all) => [...all, { key: Math.max(-1, ...all.map((r) => r.key)) + 1, by: null, value: '' }])} disabled={rows.length >= 24} data-testid="kpi-target-add">
        <Icon name="plus" />
        {t('goals.targets.add', 'Add a target')}
      </Button>
    </Shell>
  );
}

export function EnterValueDialog({ kpi, onOpenChange, onSaved }: { kpi: KpiRecord; onOpenChange: (open: boolean) => void; onSaved: (kpi: KpiRecord) => void }) {
  const t = useTranslation('admin');
  const { busy, problem, setProblem, run } = useProblem();
  const [date, setDate] = useState(() => dayKey(new Date()));
  const [value, setValue] = useState('');
  const [note, setNote] = useState('');
  const hint = {
    week: t('goals.enter.week', 'Any day of the week it is for.'),
    month: t('goals.enter.month', 'Any day of the month it is for.'),
    quarter: t('goals.enter.quarter', 'Any day of the quarter it is for.'),
    period: t('goals.enter.period', 'Any day of the period it is for. A day between two periods belongs to none.'),
  }[kpi.cadence];

  const save = () => {
    const amount = plainNumber(value);
    if (amount === '') return setProblem(t('goals.enter.need', 'Write the number.'));
    return run(async () => onSaved(await kpisApi.enter(kpi.id, { date, value: amount, note })));
  };

  return (
    <Shell
      title={t('goals.enter.title', 'Add a number')}
      description={t('goals.enter.hint', 'If this period already has a number, yours takes its place and the earlier one stays in the history.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="kpi-enter"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="kpi-save">
            {t('goals.enter.save', 'Save number')}
          </Button>
        </>
      }
    >
      <DatePicker label={t('goals.enter.date', 'Day')} helperText={hint} value={date} onChange={(d) => d && setDate(dayKey(d))} />
      <NumberField id="kpi-value" label={t('goals.enter.value', 'Number')} unit={kpi.unit} currency={kpi.currency} value={value} onChange={setValue} />
      <Field id="kpi-note" label={t('goals.enter.note', 'Note, if it needs one')}>
        <Textarea id="kpi-note" rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />
      </Field>
    </Shell>
  );
}
