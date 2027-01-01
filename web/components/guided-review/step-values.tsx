'use client';

/** What a stage asks whoever lets something through to fill in (WHIT-1016), in the easy pages' size (WHIT-2156). */
import { useId } from 'react';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { RoutePersonValue, knownPerson } from '@/components/documents/route-person-value';
import type { DocumentRoute } from '@/components/documents/routing-wire';
import { EasyProblem } from '@/components/easy/easy-parts';
import { PickOne } from './parts';

export type StepInputs = NonNullable<DocumentRoute['steps'][number]['inputs']>;
type StepInput = StepInputs[number];

/** A longer answer than this gets a box of more than one line. */
const ONE_LINE = 60;

export function useInputLabel(): (input: StepInput) => string {
  const arabic = useFormattingLocale() === 'ar';
  return (input) => (arabic && input.label_ar) || input.label;
}

/** The first one that must be filled in and isn't. */
export function missingInput(inputs: StepInputs, values: Record<string, string>): StepInput | null {
  return inputs.find((input) => input.required && (values[input.key] ?? '').trim() === '') ?? null;
}

/** What goes with the act: every value the stage asks for, or nothing when it asks for none. */
export function valuesBody(inputs: StepInputs, values: Record<string, string>): { values?: Record<string, string> } {
  return inputs.length === 0 ? {} : { values: Object.fromEntries(inputs.map((input) => [input.key, (values[input.key] ?? '').trim()])) };
}

export function StepValues({ inputs, values, missing, onChange }: { inputs: StepInputs; values: Record<string, string>; /** Said once they tried to go on without it. */ missing: StepInput | null; onChange: (key: string, value: string) => void }) {
  const t = useTranslation('documents');
  const labelOf = useInputLabel();
  return (
    <>
      {inputs.map((input) => (
        <OneValue key={input.key} input={input} label={labelOf(input)} value={values[input.key] ?? ''} onChange={(value) => onChange(input.key, value)} />
      ))}
      {missing !== null && <EasyProblem>{t('easyReview.values.missing', 'Fill in “{name}” first.', { name: labelOf(missing) })}</EasyProblem>}
    </>
  );
}

function OneValue({ input, label, value, onChange }: { input: StepInput; label: string; value: string; onChange: (value: string) => void }) {
  const t = useTranslation('documents');
  const id = useId();
  const arabic = useFormattingLocale() === 'ar';
  const hint = input.required ? t('easyReview.values.needed', 'This is needed.') : t('easyReview.mayBeEmpty', 'You can leave it empty.');
  const box = 'w-full rounded-control border border-input bg-card px-4 py-3 text-base outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring';
  if (input.type === 'choice') {
    return (
      <section className="grid gap-2">
        <h2 className="font-semibold">{label}</h2>
        <PickOne stacked label={label} value={value === '' ? null : value} onChange={onChange} options={(input.options ?? []).map((one) => ({ value: one.value, label: (arabic && one.label_ar) || one.label }))} />
        <p className="text-sm">{hint}</p>
      </section>
    );
  }
  return (
    <div className="grid gap-2">
      <label htmlFor={id} className="font-semibold">
        {label}
      </label>
      {input.type === 'person' ? (
        <RoutePersonValue large id={id} value={value} required={input.required} onChange={onChange} />
      ) : (input.max_length ?? 0) > ONE_LINE ? (
        <textarea id={id} rows={2} dir="auto" value={value} maxLength={input.max_length} aria-required={input.required} aria-describedby={`${id}-hint`} onChange={(event) => onChange(event.target.value)} className={box} />
      ) : (
        <input id={id} dir="auto" value={value} maxLength={input.max_length} aria-required={input.required} aria-describedby={`${id}-hint`} onChange={(event) => onChange(event.target.value)} className={`${box} sm:max-w-80`} />
      )}
      <p id={`${id}-hint`} className="text-sm">
        {hint}
      </p>
    </div>
  );
}

/** The values as they are sent, by name, on the page that shows what is sent. */
export function SentValues({ inputs, values }: { inputs: StepInputs; values: Record<string, string> }) {
  const labelOf = useInputLabel();
  const arabic = useFormattingLocale() === 'ar';
  const filled = inputs.filter((input) => (values[input.key] ?? '').trim() !== '');
  if (filled.length === 0) return null;
  return (
    <dl className="grid gap-x-6 gap-y-2 rounded-card border border-border bg-card p-5 sm:grid-cols-[auto_1fr]">
      {filled.map((input) => {
        const option = input.options?.find((one) => one.value === values[input.key]);
        return (
          <div key={input.key} className="contents">
            <dt className="text-sm">{labelOf(input)}</dt>
            <dd data-private="" dir="auto" className="min-w-0 font-semibold break-words">
              {input.type === 'person' ? knownPerson(values[input.key]) : option ? (arabic && option.label_ar) || option.label : values[input.key]}
            </dd>
          </div>
        );
      })}
    </dl>
  );
}
