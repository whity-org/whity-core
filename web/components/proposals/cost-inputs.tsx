'use client';

/**
 * What running costs are worked out from (WHIT-1487, design section 44 §9.2,
 * PQ.17): how fast use grows, and how much is expected at the start of each
 * thing the price book sells by size. Typed on a template as what it starts
 * with, and in the builder for one customer. Nothing is guessed: a size left
 * empty keeps the size the option names.
 */

import { useState } from 'react';
import { Input } from '@/components/ui/input';
import { parsePercent, percentText, westernDigits } from '@/lib/proposals/api';
import type { Proposal } from '@/lib/proposals/documents';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';

export type CostInputs = Proposal['cost_inputs'];

/** What is typed, before it is read as numbers. */
export interface CostInputsForm {
  growth: string;
  sizes: Record<string, string>;
}

const MAX_GROWTH_BP = 3000;

export function costInputsForm(inputs?: CostInputs): CostInputsForm {
  return { growth: inputs && inputs.growth_bp > 0 ? percentText(inputs.growth_bp) : '', sizes: Object.fromEntries((inputs?.sizes ?? []).map((s) => [s.unit, String(s.amount)])) };
}

/** What was typed, or which field can't be read. */
export function readCostInputs(form: CostInputsForm): CostInputs | 'growth' | 'sizes' {
  const growth = parsePercent(form.growth) ?? 0;
  if (Number.isNaN(growth) || growth > MAX_GROWTH_BP) return 'growth';
  const sizes: CostInputs['sizes'] = [];
  for (const [unit, typed] of Object.entries(form.sizes)) {
    const text = westernDigits(typed).replace(/[,\s]/g, '');
    if (text === '') continue;
    const amount = Number(text);
    if (!/^\d{1,10}$/.test(text) || amount < 1 || amount > 1000000000) return 'sizes';
    sizes.push({ unit, amount });
  }
  return { growth_bp: growth, sizes };
}

export function useCostInputsProblem(): (problem: 'growth' | 'sizes') => string {
  const t = useTranslation('admin');
  return (problem) =>
    problem === 'growth' ? t('proposals.costInputs.badGrowth', 'Write the growth as a percentage from 0 to 30.') : t('proposals.costInputs.badSize', 'Write what you expect as a whole number, such as 500.');
}

export function CostInputsFields({ id, units, value, onChange }: { id: string; units: string[]; value: CostInputsForm; onChange: (value: CostInputsForm) => void }) {
  const t = useTranslation('admin');
  // A size typed earlier stays to see and clear, even when nothing is sold by it any more.
  const all = [...new Set([...units, ...Object.keys(value.sizes)])];
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Input
        id={`${id}-growth`}
        dir="ltr"
        inputMode="decimal"
        label={t('proposals.costInputs.growth', 'Growth each month, %')}
        helperText={t('proposals.costInputs.growthHint', 'Empty when it stays the same.')}
        value={value.growth}
        onChange={(e) => onChange({ ...value, growth: e.target.value })}
      />
      {all.map((unit) => (
        <Input
          key={unit}
          id={`${id}-size-${unit}`}
          dir="ltr"
          inputMode="numeric"
          label={t('proposals.costInputs.size', 'Expected at the start: {unit}', { unit })}
          helperText={t('proposals.costInputs.sizeHint', 'The smallest size that fits is picked.')}
          value={value.sizes[unit] ?? ''}
          onChange={(e) => onChange({ ...value, sizes: { ...value.sizes, [unit]: e.target.value } })}
        />
      ))}
    </div>
  );
}

/** The fields in the builder, with the button that works the costs out again. */
export function CostInputsEditor({ proposal, busy, onSave }: { proposal: Proposal; busy: boolean; onSave: (inputs: CostInputs) => void }) {
  const t = useTranslation('admin');
  const words = useCostInputsProblem();
  const [form, setForm] = useState(() => costInputsForm(proposal.cost_inputs));
  const [problem, setProblem] = useState<string | null>(null);
  const units = proposal.running_costs.filter((c) => c.tier_group !== null && c.capacity_unit !== '').map((c) => c.capacity_unit);

  return (
    <form
      className="space-y-3"
      data-testid="cost-inputs"
      onSubmit={(e) => {
        e.preventDefault();
        const inputs = readCostInputs(form);
        setProblem(typeof inputs === 'string' ? words(inputs) : null);
        if (typeof inputs !== 'string') onSave(inputs);
      }}
    >
      <CostInputsFields id="cost" units={units} value={form} onChange={setForm} />
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <Button type="submit" variant="outline" size="sm" disabled={busy} data-testid="cost-inputs-save">
        {t('proposals.costInputs.save', 'Work out the costs')}
      </Button>
    </form>
  );
}
