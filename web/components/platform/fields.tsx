'use client';

/**
 * Fields the platform's dialogs share: a name in English and Arabic, what a
 * vendor agrees to (plan, categories, commission), and what plugins ask.
 */

import { Input } from '@/components/ui/input';
import { FieldSelect } from '@/components/field-select';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_RULES, parsePercent, percentText, platformApi, type PlatformCategory, type PlatformField, type VendorTerms } from '@/lib/platform/api';
import { Checkbox } from '@whity/ui/checkbox';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { Labelled, useLocalName } from './bits';

export interface Names {
  en: string;
  ar: string;
}

export function namesOf(value: unknown): Names {
  const map = (value !== null && typeof value === 'object' && !Array.isArray(value) ? value : {}) as Record<string, unknown>;
  const text = (key: string) => (typeof map[key] === 'string' ? (map[key] as string) : '');
  return { en: text('en'), ar: text('ar') };
}

/** Both languages, an empty one as null so it is cleared; null when neither has anything. */
export function namesBody(names: Names): { en: string | null; ar: string | null } | null {
  const en = names.en.trim() || null;
  const ar = names.ar.trim() || null;
  return en === null && ar === null ? null : { en, ar };
}

export function NamesFields({ id, value, onChange, disabled = false }: { id: string; value: Names; onChange: (value: Names) => void; disabled?: boolean }) {
  const t = useTranslation('admin');
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Input id={`${id}-en`} dir="ltr" lang="en" label={t('marketplace.name.en', 'Name in English')} value={value.en} onChange={(e) => onChange({ ...value, en: e.target.value })} maxLength={120} disabled={disabled} />
      <Input id={`${id}-ar`} dir="rtl" lang="ar" label={t('marketplace.name.ar', 'Name in Arabic')} value={value.ar} onChange={(e) => onChange({ ...value, ar: e.target.value })} maxLength={120} disabled={disabled} />
    </div>
  );
}

/** A commission typed as a percentage: its basis points, null when empty, undefined when it isn't one. */
export function commissionOf(text: string): number | null | undefined {
  return text.trim() === '' ? null : (parsePercent(text) ?? undefined);
}

export interface TermsDraft {
  planId: number | null;
  categoryIds: number[];
  commission: string;
}

export function termsDraft(vendor?: { plan: { id: number } | null; category_ids: number[]; own_commission_bp: number | null }): TermsDraft {
  return {
    planId: vendor?.plan?.id ?? null,
    categoryIds: vendor?.category_ids ?? [],
    commission: vendor && vendor.own_commission_bp !== null ? percentText(vendor.own_commission_bp) : '',
  };
}

/** What changed of a draft, so nothing that wasn't touched is sent; null when the commission isn't a percentage. */
export function termsBody(draft: TermsDraft, before: TermsDraft): VendorTerms | null {
  const body: VendorTerms = {};
  if (draft.planId !== before.planId) body.plan_id = draft.planId;
  if (draft.categoryIds.join() !== before.categoryIds.join()) body.category_ids = draft.categoryIds;
  if (draft.commission.trim() !== before.commission) {
    const commission = commissionOf(draft.commission);
    if (commission === undefined) return null;
    body.own_commission_bp = commission;
  }
  return body;
}

const NONE = '__none';

/** The plan, categories and commission a vendor gets. The commission is for people who may set the platform's rules. */
export function TermsFields({ value, onChange }: { value: TermsDraft; onChange: (value: TermsDraft) => void }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const { has } = useCapabilities();
  const plans = useFetch(() => platformApi.plans(), []);
  const categories = useFetch(() => platformApi.categories(), []);
  const list = categories.data?.data ?? [];

  return (
    <>
      <Labelled id="vendor-plan" label={t('marketplace.terms.plan', 'Plan')}>
        <FieldSelect
          id="vendor-plan"
          value={value.planId === null ? NONE : String(value.planId)}
          onChange={(v) => onChange({ ...value, planId: v === NONE ? null : Number(v) })}
          options={[
            { value: NONE, label: t('marketplace.terms.noPlan', 'No plan') },
            ...(plans.data ?? []).map((plan) => ({ value: String(plan.id), label: name(plan.name) })),
          ]}
        />
      </Labelled>
      {list.length > 0 && (
        <fieldset className="space-y-2">
          <legend className="text-xs font-semibold text-foreground">{t('marketplace.terms.categories', 'Sells in')}</legend>
          <div className="max-h-52 overflow-y-auto rounded-control border border-input p-2">
            {list.map((category) => (
              <label key={category.id} className="flex min-h-9 items-center gap-3 px-1" style={{ paddingInlineStart: `${(category.level - 1) * 1.5 + 0.25}rem` }}>
                <Checkbox
                  checked={value.categoryIds.includes(category.id)}
                  onCheckedChange={(on) =>
                    onChange({ ...value, categoryIds: on === true ? [...value.categoryIds, category.id] : value.categoryIds.filter((id) => id !== category.id) })
                  }
                />
                <span dir="auto">{name(category.name)}</span>
              </label>
            ))}
          </div>
        </fieldset>
      )}
      {has(PLATFORM_RULES) && (
        <Input
          id="vendor-commission"
          dir="ltr"
          inputMode="decimal"
          label={t('marketplace.terms.commission', 'Its own commission, %')}
          helperText={t('marketplace.terms.commissionHint', 'Leave it empty for the plan’s or the platform’s.')}
          value={value.commission}
          onChange={(e) => onChange({ ...value, commission: e.target.value })}
          data-testid="vendor-commission"
        />
      )}
    </>
  );
}

/** One field a plugin adds to a category. Values are as the API takes them; empty is undefined. */
export function PluginField({ field, value, onChange }: { field: PlatformField; value: unknown; onChange: (value: string | number | boolean | undefined) => void }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const id = `field-${field.key}`;
  const label = field.required ? name(field.label) : t('marketplace.field.optional', '{label} (optional)', { label: name(field.label) });
  const help = field.help === null ? undefined : name(field.help);

  if (field.type === 'choice' || field.type === 'yes_no') {
    const options =
      field.type === 'choice'
        ? field.choices.map((choice) => ({ value: choice.value, label: name(choice.label) }))
        : [
            { value: 'true', label: t('marketplace.yes', 'Yes') },
            { value: 'false', label: t('marketplace.no', 'No') },
          ];
    return (
      <Labelled id={id} label={label} help={help}>
        <FieldSelect
          id={id}
          value={value === undefined ? NONE : String(value)}
          onChange={(v) => onChange(v === NONE ? undefined : field.type === 'yes_no' ? v === 'true' : v)}
          options={[{ value: NONE, label: t('marketplace.notSaid', 'Not said') }, ...options]}
        />
      </Labelled>
    );
  }
  const text = value === undefined ? '' : String(value);
  if (field.type === 'long_text') {
    return (
      <Labelled id={id} label={label} help={help}>
        <Textarea id={id} rows={3} maxLength={2000} value={text} onChange={(e) => onChange(e.target.value === '' ? undefined : e.target.value)} />
      </Labelled>
    );
  }
  return (
    <Input
      id={id}
      type={field.type === 'number' ? 'number' : 'text'}
      label={label}
      helperText={help}
      maxLength={field.type === 'number' ? undefined : 300}
      value={text}
      onChange={(e) => onChange(e.target.value === '' ? undefined : field.type === 'number' ? Number(e.target.value) : e.target.value)}
    />
  );
}

/** The names of these categories, in the platform's own order. */
export function useCategoryNames(categories: PlatformCategory[] | undefined): (ids: number[]) => string {
  const t = useTranslation('admin');
  const name = useLocalName();
  return (ids) =>
    (categories ?? [])
      .filter((category) => ids.includes(category.id))
      .map((category) => name(category.name))
      .join(t('marketplace.comma', ', '));
}
