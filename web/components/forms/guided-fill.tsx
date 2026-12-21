'use client';

/**
 * The guided way to fill a form (WHIT-1688, beta): one question per screen, a large
 * icon, big tap targets for choices, a progress bar, and Back and Next.
 *
 * It is another way to draw the same form, not another form. The answers, the draft,
 * which questions are asked ({@link fieldVisibility}) and what blocks sending are the
 * ones {@link FormFill} uses, so somebody can switch between the two at any point and
 * lose nothing. The server decides what is acceptable, as it does for the normal form.
 *
 * Mobile first: the question fills the screen and Back and Next sit at the foot,
 * under the thumb. A screen reader hears the question's heading on each screen, the
 * progress bar says how far along it is, and choices are radio buttons or checkboxes.
 */

import { useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon, type IconName } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { localizedText } from '@whity/ui/localized-text';
import { GUIDED_OPTION_ICONS } from '@whity/features/forms';
import {
  FormField, type Answer, type FileUploader, type KnownFiles, type ReferenceOption
} from '@/components/forms/form-fields';
import { fieldVisibility } from '@/components/forms/form-conditions';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { VersionSwitch } from '@/components/forms/version-switch';
import {
  isUnanswered, meansNotApplicable, ReviewAnswer, type FillableField, type FormSectionSpec
} from '@/components/forms/form-fill';

/** A choice with more options than this is a list to pick from, not a set of cards. */
const CARDS_MAX = 8;

/**
 * Icons a form author may put on an option. The server keeps only these
 * ({@see \Whity\Core\Form\GuidedMode::ICONS}), so a stored name always draws.
 */
export const OPTION_ICONS: readonly IconName[] = GUIDED_OPTION_ICONS;

const YES_WORDS = new Set(['yes', 'y', 'true', 'نعم', 'agree', 'approve', 'approved']);
const NO_WORDS = new Set(['no', 'n', 'false', 'لا', 'disagree', 'reject', 'rejected']);

/** The question's icon, from what kind of answer it takes. */
export function questionIcon(field: FillableField): IconName {
  switch (field.field_type) {
    case 'textarea':
      return 'comment';
    case 'number':
      return 'field';
    case 'date':
      return 'calendar';
    case 'file':
      return 'attach';
    case 'signature':
      return 'signature';
    case 'checkbox':
      return 'checkbox';
    case 'select':
      return 'list-bullet';
    case 'multiselect':
      return 'list-todo';
    case 'ou_ref':
      return 'org';
    case 'profile_ref':
      return 'user';
    case 'repeating':
      return 'table';
    default:
      return 'text';
  }
}

type Option = { value?: string; label?: unknown; icon?: unknown } | string;

/**
 * An option's icon: the one the author chose, or one read from what the option
 * means (Yes, No, Not applicable), or none.
 */
export function optionIcon(option: Option): IconName | null {
  if (typeof option !== 'string' && typeof option.icon === 'string' && (OPTION_ICONS as readonly string[]).includes(option.icon)) {
    return option.icon as IconName;
  }
  const value = (typeof option === 'string' ? option : String(option.value ?? '')).trim().toLowerCase();
  if (YES_WORDS.has(value)) return 'check';
  if (NO_WORDS.has(value)) return 'close';
  if (meansNotApplicable(value)) return 'minus';

  return null;
}

function optionValue(option: Option): string {
  return typeof option === 'string' ? option : String(option.value ?? '');
}

export function GuidedFill({
  fields,
  sections,
  answers,
  onAnswersChange,
  preferArabic,
  references,
  upload,
  knownFiles,
  submitLabel,
  submit,
  initialFieldKey,
  focusOnOpen = false,
  onExit,
  onPlaceChange,
  footer,
}: {
  fields: FillableField[];
  sections: FormSectionSpec[];
  answers: Record<string, Answer>;
  onAnswersChange: (answers: Record<string, Answer>) => void;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
  upload?: FileUploader;
  knownFiles?: KnownFiles;
  submitLabel: string;
  submit: (answers: Record<string, Answer>) => Promise<RefusalBody | null>;
  /** The question to open on, mid-form; null for the last screen, nothing for the first question. */
  initialFieldKey?: string | null;
  /** They switched here, so a screen reader starts at the question. */
  focusOnOpen?: boolean;
  /** Back to the normal form, at the question they were on (null on the last screen). */
  onExit: (fieldKey: string | null) => void;
  /** The section the current question is in, or the last screen, so a draft reopens there. */
  onPlaceChange?: (sectionKey: string | null, review: boolean) => void;
  footer?: React.ReactNode;
}) {
  const t = useTranslation('forms');
  const refusalMessage = useRefusalMessage();
  const language = preferArabic ? 'ar' : 'en';
  const heading = useRef<HTMLHeadingElement>(null);

  const ordered = useMemo(() => fields.slice().sort((a, b) => a.position - b.position), [fields]);
  /** Every question asked right now, in the form's order: sections first, then any left over. */
  const asked = useMemo(() => {
    const visibility = fieldVisibility(ordered, answers);
    const shown = ordered.filter((field) => visibility[field.field_key] !== false);
    const byKey = new Map(shown.map((field) => [field.field_key, field]));
    const inSections = sections.flatMap((section) => section.field_keys.flatMap((key) => byKey.get(key) ?? []));
    const listed = new Set(inSections.map((field) => field.field_key));

    return [...inSections, ...shown.filter((field) => !listed.has(field.field_key))];
  }, [ordered, answers, sections]);

  const sectionOf = (fieldKey: string): FormSectionSpec | undefined =>
    sections.find((section) => section.field_keys.includes(fieldKey));

  const [currentKey, setCurrentKey] = useState<string | null>(() =>
    initialFieldKey === null || asked.some((field) => field.field_key === initialFieldKey)
      ? (initialFieldKey ?? null)
      : (asked[0]?.field_key ?? null)
  );
  const [focusFirst] = useState(focusOnOpen);
  useEffect(() => {
    if (focusFirst) heading.current?.focus({ preventScroll: true });
  }, [focusFirst]);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  // An answer can hide the question somebody was on: then the next one asked takes its place.
  const indexOfCurrent = currentKey === null ? asked.length : asked.findIndex((field) => field.field_key === currentKey);
  const hiddenAt = ordered.find((candidate) => candidate.field_key === currentKey)?.position ?? 0;
  const nextAsked = asked.findIndex((candidate) => candidate.position > hiddenAt);
  const index = indexOfCurrent >= 0 ? indexOfCurrent : nextAsked >= 0 ? nextAsked : asked.length;
  const onReview = index >= asked.length;
  const field = onReview ? null : asked[index];
  const total = asked.length + 1;

  function labelOf(fieldKey: string): string {
    const found = ordered.find((candidate) => candidate.field_key === fieldKey);

    return (found !== undefined ? localizedText(found.label, language) : '') || fieldKey;
  }

  function show(nextIndex: number) {
    const next = asked[nextIndex]?.field_key ?? null;
    setCurrentKey(next);
    setError(null);
    onPlaceChange?.(next === null ? null : (sectionOf(next)?.key ?? null), next === null);
    window.scrollTo?.({ top: 0 });
    requestAnimationFrame(() => heading.current?.focus({ preventScroll: true }));
  }

  function missing(candidate: FillableField): string | null {
    if (!candidate.is_required || !isUnanswered(candidate, answers[candidate.field_key])) return null;

    return candidate.field_type === 'checkbox'
      ? t('refusal.mustBeTicked', '{label} must be ticked.', { label: labelOf(candidate.field_key) })
      : t('refusal.required', '{label} is required.', { label: labelOf(candidate.field_key) });
  }

  function next() {
    if (field === null) return;
    const problem = missing(field);
    if (problem !== null) {
      setError(problem);

      return;
    }
    show(index + 1);
  }

  async function send() {
    if (submitting) return;
    const firstMissing = asked.findIndex((candidate) => missing(candidate) !== null);
    if (firstMissing >= 0) {
      show(firstMissing);
      setError(missing(asked[firstMissing]));

      return;
    }

    setSubmitting(true);
    setError(null);
    try {
      const refusal = await submit(
        Object.fromEntries(
          asked.flatMap((candidate) =>
            answers[candidate.field_key] === undefined ? [] : [[candidate.field_key, answers[candidate.field_key]]]
          )
        )
      );
      if (refusal === null) return;

      const message = refusalMessage(
        refusal,
        labelOf,
        t('fill.submitFailed', 'This could not be submitted. Please check your answers and try again.')
      );
      const refusedIndex = asked.findIndex((candidate) => candidate.field_key === refusal.details?.field_key);
      if (refusedIndex >= 0) show(refusedIndex);
      setError(message);
    } catch {
      setError(t('fill.submitFailedConnection', 'This could not be submitted. Check your connection and try again.'));
    } finally {
      setSubmitting(false);
    }
  }

  function answer(value: Answer) {
    if (field === null) return;
    onAnswersChange({ ...answers, [field.field_key]: value });
    setError(null);
  }

  const sectionTitle = field !== null ? localizedText(sectionOf(field.field_key)?.title, language) : '';
  const help = field !== null
    ? localizedText(Array.isArray(field.help_text_i18n) ? null : field.help_text_i18n, language) || field.help_text
    : null;
  const cards =
    field !== null &&
    (field.field_type === 'select' || field.field_type === 'multiselect') &&
    field.options.length > 0 &&
    field.options.length <= CARDS_MAX;
  const multiple = field !== null && (field.field_type === 'multiselect' || field.multi_valued);

  return (
    <form
      noValidate
      className="flex min-h-[min(36rem,80dvh)] flex-col gap-6"
      data-testid="guided-fill"
      onSubmit={(event) => {
        event.preventDefault();
        if (onReview) {
          void send();
        } else {
          next();
        }
      }}
    >
      <VersionSwitch guided onSwitch={() => onExit(field?.field_key ?? null)} />

      <div className="grid gap-2">
        <p className="text-sm text-muted-foreground">
          {onReview
            ? t('guided.lastStep', 'Last step: check and send')
            : t('guided.questionOf', 'Question {number} of {total}', { number: index + 1, total: asked.length })}
        </p>
        <div
          role="progressbar"
          aria-label={t('guided.progress', 'Progress')}
          aria-valuemin={0}
          aria-valuemax={total}
          aria-valuenow={index + 1}
          aria-valuetext={t('guided.questionOf', 'Question {number} of {total}', { number: Math.min(index + 1, asked.length), total: asked.length })}
          className="h-2 overflow-hidden rounded-full bg-muted"
        >
          <div className="h-full rounded-full bg-primary transition-[width]" style={{ width: `${((index + 1) / total) * 100}%` }} />
        </div>
      </div>

      {onReview ? (
        <div className="flex-1 space-y-4">
          <div className="flex items-center gap-3">
            <span className="grid size-14 flex-none place-items-center rounded-2xl bg-primary-tint text-primary-tint-foreground" aria-hidden>
              <Icon name="send" size={28} />
            </span>
            <h2 ref={heading} tabIndex={-1} className="text-xl font-semibold outline-none" data-testid="guided-heading">
              {t('guided.reviewTitle', 'Check your answers')}
            </h2>
          </div>
          <dl className="space-y-3">
            {asked.map((candidate, at) => (
              <div key={candidate.field_key} className="flex items-start justify-between gap-3 rounded-xl border border-border/60 bg-card p-3 shadow-2xs">
                <div className="min-w-0">
                  <dt className="text-sm text-muted-foreground">{labelOf(candidate.field_key)}</dt>
                  <dd className="text-sm">
                    <ReviewAnswer field={candidate} value={answers[candidate.field_key]} preferArabic={preferArabic} references={references} />
                  </dd>
                </div>
                <Button type="button" variant="ghost" size="sm" onClick={() => show(at)}>
                  {t('review.change', 'Change')}
                </Button>
              </div>
            ))}
          </dl>
        </div>
      ) : field !== null ? (
        <div className="flex-1 space-y-5" key={field.field_key}>
          {sectionTitle !== '' && <p className="text-sm font-medium text-muted-foreground">{sectionTitle}</p>}
          <div className="flex items-start gap-3">
            <span className="grid size-14 flex-none place-items-center rounded-2xl bg-primary-tint text-primary-tint-foreground" aria-hidden>
              <Icon name={questionIcon(field)} size={28} />
            </span>
            <div className="min-w-0 space-y-1">
              <h2 ref={heading} tabIndex={-1} id={`guided-q-${field.field_key}`} className="text-xl font-semibold outline-none" data-testid="guided-heading">
                {labelOf(field.field_key)}
                {field.is_required && (
                  <span className="ms-1 text-destructive" aria-hidden>
                    *
                  </span>
                )}
              </h2>
              {field.is_required && <span className="sr-only">{t('guided.required', 'Required')}</span>}
              {help !== null && help !== '' && <p className="text-sm text-muted-foreground">{help}</p>}
            </div>
          </div>

          {field.field_type === 'checkbox' ? (
            <ChoiceCards
              labelledBy={`guided-q-${field.field_key}`}
              multiple={false}
              options={[
                { value: 'true', label: t('field.yes', 'Yes'), icon: 'check' },
                { value: 'false', label: t('review.no', 'No'), icon: 'close' },
              ]}
              selected={answers[field.field_key] === true ? ['true'] : answers[field.field_key] === false ? ['false'] : []}
              onChange={(values) => answer(values[0] === 'true')}
            />
          ) : cards ? (
            <ChoiceCards
              labelledBy={`guided-q-${field.field_key}`}
              multiple={multiple}
              options={field.options.map((option) => ({
                value: optionValue(option as Option),
                label:
                  typeof option === 'string'
                    ? option
                    : localizedText(option.label, language) || String(option.value ?? ''),
                icon: optionIcon(option as Option),
              }))}
              selected={
                multiple
                  ? (Array.isArray(answers[field.field_key]) ? (answers[field.field_key] as string[]) : [])
                  : typeof answers[field.field_key] === 'string' && answers[field.field_key] !== ''
                    ? [answers[field.field_key] as string]
                    : []
              }
              onChange={(values) => answer(multiple ? values : (values[0] ?? ''))}
            />
          ) : (
            // Every other kind of question draws the control the normal form draws,
            // larger, so typing a date or attaching a file works the same in both.
            <div className="text-base [&_input]:min-h-11 [&_label]:sr-only">
              <FormField
                field={field}
                value={answers[field.field_key]}
                preferArabic={preferArabic}
                references={references}
                upload={upload}
                knownFiles={knownFiles}
                onChange={answer}
              />
            </div>
          )}
        </div>
      ) : null}

      {error !== null && (
        <p className="text-sm text-destructive" role="alert">
          {error}
        </p>
      )}

      {footer !== undefined && <div className="text-sm text-muted-foreground">{footer}</div>}

      {/* Under the thumb on a phone: Back and Next share the bottom row. */}
      <div className="sticky bottom-0 -mx-1 flex gap-3 bg-card/95 px-1 py-3 backdrop-blur-sm">
        <Button type="button" variant="outline" size="lg" className="flex-1" disabled={index === 0} onClick={() => show(index - 1)}>
          <Icon name="chevron-left" size={20} aria-hidden />
          {t('step.back', 'Back')}
        </Button>
        {onReview ? (
          <Button type="submit" size="lg" className="flex-1" disabled={submitting}>
            {submitting ? t('fill.submitting', 'Submitting…') : submitLabel}
          </Button>
        ) : (
          <Button type="submit" size="lg" className="flex-1">
            {t('guided.next', 'Next')}
            <Icon name="chevron-right" size={20} aria-hidden />
          </Button>
        )}
      </div>
    </form>
  );
}

/**
 * Choices as large cards with an icon: radio buttons for one answer, checkboxes for
 * several. Arrow keys move between them; one tap chooses.
 */
function ChoiceCards({
  labelledBy,
  multiple,
  options,
  selected,
  onChange,
}: {
  labelledBy: string;
  multiple: boolean;
  options: Array<{ value: string; label: string; icon: IconName | null }>;
  selected: string[];
  onChange: (values: string[]) => void;
}) {
  const buttons = useRef<(HTMLButtonElement | null)[]>([]);
  const firstChosen = options.findIndex((option) => selected.includes(option.value));
  const tabStop = multiple ? -1 : firstChosen >= 0 ? firstChosen : 0;

  function choose(value: string) {
    if (!multiple) {
      onChange([value]);

      return;
    }
    const wanted = new Set(selected);
    if (wanted.has(value)) {
      wanted.delete(value);
    } else {
      wanted.add(value);
    }
    // Stored in the order the form lists them, as the normal form does.
    onChange(options.map((option) => option.value).filter((candidate) => wanted.has(candidate)));
  }

  return (
    <div role={multiple ? 'group' : 'radiogroup'} aria-labelledby={labelledBy} className="grid gap-3 sm:grid-cols-2">
      {options.map((option, at) => {
        const on = selected.includes(option.value);

        return (
          <button
            key={option.value}
            ref={(element) => {
              buttons.current[at] = element;
            }}
            type="button"
            role={multiple ? 'checkbox' : 'radio'}
            aria-checked={on}
            tabIndex={multiple ? 0 : at === tabStop ? 0 : -1}
            data-state={on ? 'on' : 'off'}
            onClick={() => choose(option.value)}
            onKeyDown={(event) => {
              if (multiple) return;
              const forward = event.key === 'ArrowRight' || event.key === 'ArrowDown';
              const back = event.key === 'ArrowLeft' || event.key === 'ArrowUp';
              if (!forward && !back) return;
              event.preventDefault();
              const rtl = getComputedStyle(event.currentTarget).direction === 'rtl';
              const horizontal = event.key === 'ArrowRight' || event.key === 'ArrowLeft';
              const step = (forward ? 1 : -1) * (rtl && horizontal ? -1 : 1);
              const to = (at + step + options.length) % options.length;
              buttons.current[to]?.focus();
              choose(options[to].value);
            }}
            className="flex min-h-16 items-center gap-3 rounded-2xl border-2 border-input bg-card px-4 py-3 text-start text-base font-medium outline-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring data-[state=on]:border-primary data-[state=on]:bg-primary-tint data-[state=on]:text-primary-tint-foreground"
          >
            <span className="grid size-10 flex-none place-items-center rounded-xl bg-muted text-foreground" aria-hidden>
              {option.icon !== null ? <Icon name={option.icon} size={24} /> : <span className="text-sm">{at + 1}</span>}
            </span>
            <span className="min-w-0 flex-1">{option.label}</span>
            {on && <Icon name="check" size={20} aria-hidden />}
          </button>
        );
      })}
    </div>
  );
}
