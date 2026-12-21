'use client';

/**
 * Asking a form's questions, shared by the two pages it can be filled on (F.2).
 *
 * A form with one section is one page. A form with several shows one section at a
 * time, with Back and Continue at the foot and Review as the last step, so a long form
 * is never one long page. Up to {@link STEPPER_STEPS_MAX} steps are drawn with the
 * Stepper; a longer form (an ethics application has ten sections) gets a compact "Step
 * 3 of 11" with a progress bar and a menu of its sections instead, because a Stepper
 * that long is a list of every section stacked above the questions (WHIT-943). Which questions are asked comes from {@link fieldVisibility}: a
 * hidden question is not drawn, not checked and not sent.
 *
 * The server decides what is acceptable. Continue only checks that required questions
 * on this step are answered, so somebody is told on the step they are on rather than
 * after the last one. Anything else comes back from the server, and a refusal about
 * one question takes the reader to it.
 */

import { useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Stepper } from '@whity/ui/stepper';
import { Icon } from '@whity/ui/icon';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  FormField, type Answer, type FileUploader, type FormFieldSpec, type KnownFiles, type LocalizedText, type ReferenceOption
} from '@/components/forms/form-fields';
import { fieldVisibility, type FieldConditionRule } from '@/components/forms/form-conditions';
import type { TableRow } from '@/components/forms/form-field-kinds';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { contentLanguage, localizedText, localizedTextLanguage, type ContentLanguage } from '@whity/ui/localized-text';
import { GuidedFill } from '@/components/forms/guided-fill';
import { VersionSwitch } from '@/components/forms/version-switch';
import type { FormVersion } from '@/components/forms/use-guided-test';

/** This browser's choice of the guided way, kept so the next form opens the same way. */
const GUIDED_CHOICE_KEY = 'whity:forms:guided';

function rememberedGuided(): boolean {
  try {
    return window.localStorage.getItem(GUIDED_CHOICE_KEY) === '1';
  } catch {
    return false;
  }
}

function rememberGuided(on: boolean) {
  try {
    if (on) window.localStorage.setItem(GUIDED_CHOICE_KEY, '1');
    else window.localStorage.removeItem(GUIDED_CHOICE_KEY);
  } catch {
    // A browser that keeps nothing still switches; it just won't remember.
  }
}

export interface FormSectionSpec {
  key: string | null;
  field_keys: string[];
  title?: LocalizedText | null;
  description?: LocalizedText | null;
}

export type FillableField = FormFieldSpec & { visible_when?: FieldConditionRule | null };

type ShownText = Parameters<typeof localizedText>[0];

/**
 * WHIT-1379: the language a form reads in for this reader, from the texts it
 * shows (its title, questions and section titles), each counted in the language
 * actually shown. An English form in the Arabic interface reads left to right;
 * an Arabic one in the English interface right to left.
 */
export function formContentLanguage(
  form: { title?: ShownText; name?: ShownText },
  fields: ReadonlyArray<{ label?: ShownText }>,
  sections: ReadonlyArray<{ title?: ShownText }>,
  preferArabic: boolean
): ContentLanguage {
  const language = preferArabic ? 'ar' : 'en';
  const heading = localizedTextLanguage(form.title ?? null, language) !== null ? form.title : form.name;

  return contentLanguage([heading, ...fields.map((field) => field.label), ...sections.map((section) => section.title)], language);
}

/** The Stepper is for 3 to 6 steps (register, 2.6); a longer form gets the compact indicator. */
const STEPPER_STEPS_MAX = 6;

/** A step with at least this many questions says how many are answered. */
export const ANSWERED_COUNT_MIN = 6;

/**
 * Option values that mean "not applicable", for Mark the rest as Not applicable and
 * the guided way's icons. `n_a` is the declared one; the rest are what the builder
 * makes from a choice written "N/A" or "Not applicable", the same words a printout
 * already treats as not applicable (FormPrintout::NA_WORDS).
 */
const NOT_APPLICABLE_VALUES = new Set(['n_a', 'not_applicable', 'na', 'n/a', 'n.a.', 'not applicable', 'لا ينطبق']);

/** Whether an option's value means "not applicable". */
export function meansNotApplicable(value: string): boolean {
  return NOT_APPLICABLE_VALUES.has(value.trim().toLowerCase());
}

/** The value of a single choice's "not applicable" option, or null when it has none. */
export function notApplicableValue(field: FillableField): string | null {
  if (field.field_type !== 'select' || field.multi_valued) return null;
  for (const option of field.options) {
    const value = typeof option === 'string' ? option : String(option.value ?? '');
    if (meansNotApplicable(value)) return value;
  }

  return null;
}

/** The id a table cell's control carries, as form-fields names it. */
function cellId(fieldKey: string, rowIndex: number, columnKey: string): string {
  return `field-${fieldKey}-${rowIndex}-${columnKey}`;
}

/**
 * Moves to a question: scrolls it into view and focuses its first control, or
 * `controlId` inside it (an empty cell of a table row).
 */
function focusQuestion(fieldKey: string, controlId?: string) {
  const question = document.getElementById(`question-${fieldKey}`);
  if (question === null) return;
  const target = controlId !== undefined ? document.getElementById(controlId) : null;
  if (target !== null && question.contains(target)) {
    target.scrollIntoView?.({ block: 'center' });
    target.focus({ preventScroll: true });

    return;
  }
  question.scrollIntoView?.({ block: 'center' });
  const control = question.querySelector<HTMLElement>(
    'input:not([type="hidden"]):not([disabled]), textarea, select, button:not([disabled]), [tabindex]:not([tabindex="-1"])'
  );
  (control ?? question).focus({ preventScroll: true });
}

export function hasText(value: unknown): boolean {
  if (typeof value === 'string') return value.trim() !== '';

  return value !== undefined && value !== null && value !== false;
}

export function isUnanswered(field: FillableField, value: Answer | undefined): boolean {
  if (field.field_type === 'checkbox') return value !== true;
  if (value === undefined) return true;
  if (typeof value === 'string') return value.trim() === '';
  // A row with nothing typed in it is dropped by the server, so it can't answer.
  if (field.field_type === 'repeating') {
    return !Array.isArray(value) || !(value as TableRow[]).some((row) => Object.values(row).some(hasText));
  }
  if (field.field_type === 'signature') {
    return typeof value !== 'object' || !('name' in value) || !hasText(value.name);
  }

  return Array.isArray(value) && value.length === 0;
}

export function FormFill({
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
  initialStep = 0,
  onStepChange,
  footer,
  guidedAvailable = false,
  version,
  onVersionChange,
  onPlaceChange,
  resuming = false,
}: {
  fields: FillableField[];
  sections: FormSectionSpec[];
  answers: Record<string, Answer>;
  onAnswersChange: (answers: Record<string, Answer>) => void;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
  upload?: FileUploader;
  /** Names and sizes of attached files, by reference, such as a draft's (WHIT-1684). */
  knownFiles?: KnownFiles;
  submitLabel: string;
  /** Sends the answers. Resolves with a refusal, or null once the server has them. */
  submit: (answers: Record<string, Answer>) => Promise<RefusalBody | null>;
  /** The step to open on, when somebody is carrying on from a draft. */
  initialStep?: number;
  onStepChange?: (step: number) => void;
  /** Beside the buttons: "Draft saved at 10:42". */
  footer?: React.ReactNode;
  /** The guided way is offered beside the normal form (WHIT-1688). */
  guidedAvailable?: boolean;
  /**
   * The version to open in, when the server decided (WHIT-1707): a test, or what this
   * person last switched to. Without it, this browser's own choice.
   */
  version?: FormVersion | null;
  onVersionChange?: (version: FormVersion) => void;
  /** Where they are, in either version: the section's key, or the last step. Keep it stable. */
  onPlaceChange?: (section: string | null, review: boolean) => void;
  /** They are carrying on, so the guided way opens at the first question left to answer. */
  resuming?: boolean;
}) {
  const t = useTranslation('forms');
  const refusalMessage = useRefusalMessage();
  const top = useRef<HTMLDivElement>(null);
  const heading = useRef<HTMLHeadingElement>(null);

  const [stepIndex, setStepIndex] = useState(initialStep);
  // The furthest step reached, so the sections menu can go back to any of them.
  const [reached, setReached] = useState(initialStep);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  // Where in a question to land: the empty cell of a table row, by question.
  const errorTargets = useRef<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // Set when Continue or Send was blocked, so the summary lists what is missing.
  const [blocked, setBlocked] = useState(false);
  // The questions the last Mark the rest as Not applicable filled, for Undo.
  const [markedNotApplicable, setMarkedNotApplicable] = useState<string[]>([]);
  // The guided way (WHIT-1688): the same answers drawn one question at a time.
  const [guided, setGuided] = useState(() => guidedAvailable && (version != null ? version === 'guided' : rememberedGuided()));
  const [switchedHere, setSwitchedHere] = useState(false);
  // A form with one section has no review step of its own, but the guided way does.
  const [guidedReview, setGuidedReview] = useState(false);

  const ordered = useMemo(() => fields.slice().sort((a, b) => a.position - b.position), [fields]);
  const asked = useMemo(() => {
    const visibility = fieldVisibility(ordered, answers);

    return ordered.filter((field) => visibility[field.field_key] !== false);
  }, [ordered, answers]);
  const byKey = useMemo(() => new Map(asked.map((field) => [field.field_key, field])), [asked]);

  /** Sections with nothing to ask right now are left out, so no step is empty. */
  const steps = useMemo(() => {
    const groups = sections
      .map((section) => ({
        section,
        fields: section.field_keys.flatMap((key) => byKey.get(key) ?? []),
      }))
      .filter((group) => group.fields.length > 0);

    // A question no section lists still has to be asked, so it can't fall off the form.
    const listed = new Set(groups.flatMap((group) => group.fields.map((field) => field.field_key)));
    const unlisted = asked.filter((field) => !listed.has(field.field_key));

    return unlisted.length > 0
      ? [...groups, { section: { key: null, field_keys: [] } as FormSectionSpec, fields: unlisted }]
      : groups;
  }, [sections, byKey, asked]);

  const stepped = steps.length > 1;
  const reviewIndex = steps.length;
  // An answer can hide the step somebody was on, so this can't trust the raw index.
  const current = Math.min(stepIndex, stepped ? reviewIndex : 0);
  const onReview = stepped && current === reviewIndex;

  const placeKey = steps[stepped ? current : 0]?.section.key ?? null;
  const placeReview = onReview || (guided && guidedReview);
  useEffect(() => {
    onPlaceChange?.(placeKey, placeReview);
  }, [onPlaceChange, placeKey, placeReview]);

  function switchVersion(to: FormVersion) {
    rememberGuided(to === 'guided');
    onVersionChange?.(to);
    setSwitchedHere(true);
    setGuidedReview(false);
    setGuided(to === 'guided');
  }

  /** The question the guided way opens on: the first unanswered one of this step, or null for the last screen. */
  function openingQuestion(): string | null {
    if (onReview) return null;
    const here = stepped ? (steps[current]?.fields ?? []) : asked;
    const unanswered = resuming || switchedHere ? here.find((field) => isUnanswered(field, answers[field.field_key])) : undefined;

    return (unanswered ?? here[0])?.field_key ?? null;
  }

  function labelOf(fieldKey: string): string {
    const field = ordered.find((candidate) => candidate.field_key === fieldKey);

    return (field !== undefined ? localizedText(field.label, preferArabic ? 'ar' : 'en') : '') || fieldKey;
  }

  function stepTitle(section: FormSectionSpec, index: number): string {
    return localizedText(section.title, preferArabic ? 'ar' : 'en') || t('step.untitled', 'Part {number}', { number: index + 1 });
  }

  /** Opens a step. With `focusKey`, that question takes focus instead of the heading. */
  function goTo(index: number, focusKey?: string) {
    setStepIndex(index);
    setReached((was) => Math.max(was, index));
    onStepChange?.(index);
    setFormError(null);
    setMarkedNotApplicable([]);
    if (focusKey !== undefined) {
      requestAnimationFrame(() => focusQuestion(focusKey, errorTargets.current[focusKey]));

      return;
    }
    setBlocked(false);
    top.current?.scrollIntoView?.({ block: 'start' });
    // The new step's heading takes focus, so a screen reader starts at its title.
    requestAnimationFrame(() => heading.current?.focus({ preventScroll: true }));
  }

  /** Blocked on this step: the summary appears and the first missing question takes focus. */
  function showBlocked(toCheck: FillableField[], errors: Record<string, string>) {
    setBlocked(true);
    const first = toCheck.find((field) => errors[field.field_key] !== undefined);
    if (first !== undefined) requestAnimationFrame(() => focusQuestion(first.field_key, errorTargets.current[first.field_key]));
  }

  /** From the sections menu: back freely, forward only past a complete step. */
  function jumpTo(index: number) {
    if (index > current) {
      const toCheck = steps[current]?.fields ?? [];
      const errors = requiredErrors(toCheck);
      setFieldErrors(errors);
      if (Object.keys(errors).length > 0) {
        showBlocked(toCheck, errors);

        return;
      }
    }
    goTo(index);
  }

  function requiredErrors(toCheck: FillableField[]): Record<string, string> {
    const errors: Record<string, string> = {};
    errorTargets.current = {};
    for (const field of toCheck) {
      if (field.is_required && isUnanswered(field, answers[field.field_key])) {
        errors[field.field_key] =
          field.field_type === 'checkbox'
            ? t('refusal.mustBeTicked', '{label} must be ticked.', { label: labelOf(field.field_key) })
            : t('refusal.required', '{label} is required.', { label: labelOf(field.field_key) });
        continue;
      }
      // A row somebody started must have its required cells, as the server checks.
      const cell = field.field_type === 'repeating' ? emptyRequiredCell(field, answers[field.field_key]) : null;
      if (cell !== null) {
        errors[field.field_key] = t('fill.rowCellRequired', '{label}, row {row}: {column} is required.', {
          label: labelOf(field.field_key),
          row: cell.row + 1,
          column: cell.label,
        });
        errorTargets.current[field.field_key] = cellId(field.field_key, cell.row, cell.column);
      }
    }

    return errors;
  }

  /** The first required cell left empty in a row that has something in it. */
  function emptyRequiredCell(field: FillableField, value: Answer | undefined): { row: number; column: string; label: string } | null {
    if (!Array.isArray(value)) return null;
    const columns = field.validation?.columns ?? [];
    const rows = value as TableRow[];
    for (let row = 0; row < rows.length; row++) {
      if (!Object.values(rows[row] ?? {}).some(hasText)) continue;
      for (const column of columns) {
        if (column.required === true && !hasText(rows[row][column.key])) {
          return {
            row,
            column: column.key,
            label: localizedText(column.label, preferArabic ? 'ar' : 'en') || column.key,
          };
        }
      }
    }

    return null;
  }

  function handleContinue() {
    const toCheck = steps[current]?.fields ?? [];
    const errors = requiredErrors(toCheck);
    setFieldErrors(errors);
    if (Object.keys(errors).length === 0) {
      goTo(current + 1);
    } else {
      showBlocked(toCheck, errors);
    }
  }

  async function handleSubmit() {
    if (submitting) return;

    const errors = requiredErrors(asked);
    setFieldErrors(errors);
    if (!stepped) {
      if (Object.keys(errors).length > 0) {
        showBlocked(asked, errors);

        return;
      }
    } else {
      const firstMissing = steps.findIndex((step) => step.fields.some((field) => errors[field.field_key] !== undefined));
      if (firstMissing >= 0) {
        const firstKey = steps[firstMissing].fields.find((field) => errors[field.field_key] !== undefined)?.field_key;
        setBlocked(true);
        goTo(firstMissing, firstKey);

        return;
      }
    }

    setSubmitting(true);
    setBlocked(false);
    setFormError(null);
    try {
      // Only what was asked: the server would drop the rest, but an answer somebody
      // typed before changing their mind should not leave this browser.
      const refusal = await submit(
        Object.fromEntries(
          asked.flatMap((field) =>
            answers[field.field_key] === undefined ? [] : [[field.field_key, answers[field.field_key]]]
          )
        )
      );
      if (refusal === null) return;

      const message = refusalMessage(
        refusal,
        labelOf,
        t('fill.submitFailed', 'This could not be submitted. Please check your answers and try again.')
      );
      const refusedKey = refusal.details?.field_key;
      const refusedStep = refusedKey === undefined ? -1 : steps.findIndex((step) => step.fields.some((field) => field.field_key === refusedKey));
      if (refusedKey !== undefined && refusedStep >= 0) {
        // A refusal about one cell of a table row lands on that cell.
        const params = refusal.details?.params;
        const inRow = typeof params?.row === 'number' && typeof params.column === 'string';
        errorTargets.current = inRow ? { [refusedKey]: cellId(refusedKey, Number(params.row) - 1, String(params.column)) } : {};
        const column = inRow
          ? (byKey.get(refusedKey)?.validation?.columns ?? []).find((candidate) => candidate.key === params.column)
          : undefined;
        setFieldErrors({
          [refusedKey]:
            inRow && refusal.details?.reason === 'required'
              ? t('fill.rowCellRequired', '{label}, row {row}: {column} is required.', {
                  label: labelOf(refusedKey),
                  row: Number(params.row),
                  column: (column !== undefined ? localizedText(column.label, preferArabic ? 'ar' : 'en') : '') || String(params.column),
                })
              : message,
        });
        if (stepped) {
          goTo(refusedStep, refusedKey);
        } else {
          requestAnimationFrame(() => focusQuestion(refusedKey, errorTargets.current[refusedKey]));
        }
      } else {
        setFormError(message);
      }
    } catch {
      setFormError(t('fill.submitFailedConnection', 'This could not be submitted. Check your connection and try again.'));
    } finally {
      setSubmitting(false);
    }
  }

  const visibleFields = stepped ? (steps[current]?.fields ?? []) : asked;
  const section = stepped ? steps[current]?.section : undefined;
  const sectionDescription = localizedText(section?.description, preferArabic ? 'ar' : 'en');

  // What is missing on this step, in the order it is asked.
  const missingHere = onReview ? [] : visibleFields.filter((field) => fieldErrors[field.field_key] !== undefined);
  const showSummary = blocked && missingHere.length > 0;
  const answeredHere = visibleFields.filter((field) => !isUnanswered(field, answers[field.field_key])).length;
  // Mark the rest as Not applicable: single choices with an n_a option nobody has answered.
  const notApplicableHere = onReview
    ? []
    : visibleFields.flatMap((field) => {
        const value = notApplicableValue(field);

        return value !== null && isUnanswered(field, answers[field.field_key]) ? [{ key: field.field_key, value }] : [];
      });

  function markRestNotApplicable() {
    if (notApplicableHere.length === 0) return;
    const next = { ...answers };
    for (const entry of notApplicableHere) next[entry.key] = entry.value;
    onAnswersChange(next);
    setMarkedNotApplicable(notApplicableHere.map((entry) => entry.key));
    setFieldErrors((errors) => {
      const rest = { ...errors };
      for (const entry of notApplicableHere) delete rest[entry.key];

      return rest;
    });
  }

  /** Takes back only what the action filled and nobody has changed since. */
  function undoNotApplicable() {
    const next = { ...answers };
    for (const key of markedNotApplicable) {
      const field = byKey.get(key);
      if (field !== undefined && answers[key] === notApplicableValue(field)) delete next[key];
    }
    onAnswersChange(next);
    setMarkedNotApplicable([]);
  }

  if (guidedAvailable && guided) {
    return (
      <GuidedFill
        fields={fields}
        sections={sections}
        answers={answers}
        onAnswersChange={onAnswersChange}
        preferArabic={preferArabic}
        references={references}
        upload={upload}
        knownFiles={knownFiles}
        submitLabel={submitLabel}
        submit={submit}
        initialFieldKey={openingQuestion()}
        focusOnOpen={switchedHere}
        footer={footer}
        onPlaceChange={(sectionKey, review) => {
          setGuidedReview(review);
          const at = review ? reviewIndex : steps.findIndex((step) => step.section.key === sectionKey);
          if (stepped && at >= 0 && at !== current) {
            setStepIndex(at);
            setReached((was) => Math.max(was, at));
            onStepChange?.(at);
          }
        }}
        onExit={(fieldKey) => {
          switchVersion('normal');
          setFieldErrors({});
          setBlocked(false);
          const at = fieldKey === null ? reviewIndex : steps.findIndex((step) => step.fields.some((f) => f.field_key === fieldKey));
          goTo(stepped ? (at >= 0 ? at : 0) : 0, fieldKey ?? undefined);
        }}
      />
    );
  }

  return (
    <form
      noValidate
      className="space-y-6"
      onSubmit={(event) => {
        event.preventDefault();
        if (stepped && !onReview) {
          handleContinue();
        } else {
          void handleSubmit();
        }
      }}
    >
      {/* Clear of the switch that stays at the top while the form scrolls. */}
      <div ref={top} className="scroll-mt-24" />

      {guidedAvailable && <VersionSwitch guided={false} onSwitch={() => switchVersion('guided')} />}

      {stepped && steps.length + 1 > STEPPER_STEPS_MAX && (
        <StepProgress
          current={current}
          reached={reached}
          labels={[...steps.map((step, index) => stepTitle(step.section, index)), t('step.review', 'Review')]}
          onJump={jumpTo}
        />
      )}

      {stepped && steps.length + 1 <= STEPPER_STEPS_MAX && (
        <Stepper
          label={t('step.label', 'Steps of this form')}
          stepOfLabel={(number, total) => t('step.of', 'Step {number} of {total}', { number, total })}
          current={current}
          steps={[
            ...steps.map((step, index) => ({ label: stepTitle(step.section, index) })),
            { label: t('step.review', 'Review') },
          ]}
        />
      )}

      {stepped && (
        <h2 ref={heading} tabIndex={-1} className="text-lg font-semibold outline-none" data-testid="step-heading">
          {onReview
            ? t('step.review', 'Review')
            : stepTitle(steps[current]?.section ?? { key: null, field_keys: [] }, current)}
        </h2>
      )}

      {onReview ? (
        <div className="space-y-6">
          <p className="text-sm text-muted-foreground">
            {t('review.intro', 'Check your answers, then send them. You can go back and change anything.')}
          </p>
          {steps.map((step, index) => (
            <section key={step.section.key ?? `step-${index}`} className="space-y-2">
              <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold">{stepTitle(step.section, index)}</h3>
                <Button type="button" variant="ghost" size="sm" onClick={() => goTo(index)}>
                  {t('review.change', 'Change')}
                </Button>
              </div>
              <dl className="space-y-2">
                {step.fields.map((field) => (
                  <div key={field.field_key}>
                    <dt className="text-sm text-muted-foreground">{labelOf(field.field_key)}</dt>
                    <dd className="text-sm">
                      <ReviewAnswer field={field} value={answers[field.field_key]} preferArabic={preferArabic} references={references} />
                    </dd>
                  </div>
                ))}
              </dl>
            </section>
          ))}
        </div>
      ) : (
        <>
          {stepped && sectionDescription !== '' && <p className="text-sm text-muted-foreground">{sectionDescription}</p>}
          {(visibleFields.length >= ANSWERED_COUNT_MIN || notApplicableHere.length > 0 || markedNotApplicable.length > 0) && (
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
              {visibleFields.length >= ANSWERED_COUNT_MIN ? (
                <p className="text-sm text-muted-foreground" aria-live="polite" data-testid="answered-count">
                  {t('fill.answeredCount', '{answered} of {total} answered', { answered: answeredHere, total: visibleFields.length })}
                </p>
              ) : (
                <span />
              )}
              {markedNotApplicable.length > 0 ? (
                <p className="flex flex-wrap items-center gap-2 text-sm" role="status">
                  <span className="text-muted-foreground">
                    {t('fill.markedNotApplicable', '{count} marked Not applicable.', { count: markedNotApplicable.length })}
                  </span>
                  <Button type="button" variant="ghost" size="sm" onClick={undoNotApplicable}>
                    {t('fill.undo', 'Undo')}
                  </Button>
                </p>
              ) : notApplicableHere.length > 0 ? (
                <Button type="button" variant="outline" size="sm" onClick={markRestNotApplicable}>
                  {t('fill.markRestNotApplicable', 'Mark the rest as Not applicable ({count})', { count: notApplicableHere.length })}
                </Button>
              ) : null}
            </div>
          )}
          {visibleFields.map((field) => (
            <div key={field.field_key} id={`question-${field.field_key}`} tabIndex={-1} className="space-y-1.5 outline-none">
              <FormField
                field={field}
                value={answers[field.field_key]}
                preferArabic={preferArabic}
                references={references}
                upload={upload}
                knownFiles={knownFiles}
                onChange={(value) => {
                  onAnswersChange({ ...answers, [field.field_key]: value });
                  if (fieldErrors[field.field_key] !== undefined) {
                    setFieldErrors((errors) => {
                      const rest = { ...errors };
                      delete rest[field.field_key];

                      return rest;
                    });
                  }
                }}
              />
              {fieldErrors[field.field_key] !== undefined && (
                <p className="text-sm text-destructive" role="alert">
                  {fieldErrors[field.field_key]}
                </p>
              )}
            </div>
          ))}
        </>
      )}

      {showSummary && (
        // Not an alert itself: focus moves to the first missing question, whose own
        // message is the alert, so a screen reader hears it once.
        <div
          className="space-y-2 rounded-xl border border-destructive/40 bg-card p-3 text-sm shadow-2xs"
          data-testid="missing-summary"
        >
          <p className="font-medium text-destructive">
            {missingHere.length === 1
              ? t('fill.missingOne', '1 question needs an answer before you can carry on.')
              : t('fill.missingMany', '{count} questions need an answer before you can carry on.', { count: missingHere.length })}
          </p>
          <ul className="space-y-1">
            {missingHere.map((field) => (
              <li key={field.field_key}>
                <button
                  type="button"
                  className="text-start text-sm underline underline-offset-2 hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                  onClick={() => focusQuestion(field.field_key, errorTargets.current[field.field_key])}
                >
                  {labelOf(field.field_key)}
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}

      {formError !== null && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}

      <div className="flex flex-wrap items-center gap-3">
        {footer !== undefined && <div className="me-auto text-sm text-muted-foreground">{footer}</div>}
        {stepped && current > 0 && (
          <Button type="button" variant="outline" onClick={() => goTo(current - 1)}>
            {t('step.back', 'Back')}
          </Button>
        )}
        {stepped && !onReview ? (
          <Button type="submit">{t('step.continue', 'Continue')}</Button>
        ) : (
          <Button type="submit" disabled={submitting}>
            {submitting ? t('fill.submitting', 'Submitting…') : submitLabel}
          </Button>
        )}
      </div>
    </form>
  );
}

/**
 * Where somebody is in a long form: "Step 3 of 11", a bar, and a menu of every
 * section. Sections already reached can be opened again from the menu; the rest wait
 * until Continue gets there.
 */
function StepProgress({
  current,
  reached,
  labels,
  onJump,
}: {
  current: number;
  reached: number;
  labels: string[];
  onJump: (index: number) => void;
}) {
  const t = useTranslation('forms');
  const total = labels.length;

  return (
    <nav aria-label={t('step.label', 'Steps of this form')} className="grid gap-2" data-testid="step-progress">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
        <p className="text-sm text-muted-foreground">
          {t('step.of', 'Step {number} of {total}', { number: current + 1, total })}
        </p>
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button type="button" variant="outline" size="sm">
              {t('step.all', 'All sections')}
              <Icon name="chevron-down" size={16} aria-hidden />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end" className="max-h-[min(28rem,70dvh)] overflow-y-auto">
            {labels.map((label, index) => (
              <DropdownMenuItem
                key={`${index}-${label}`}
                disabled={index > reached}
                aria-current={index === current ? 'step' : undefined}
                className={index === current ? 'font-semibold' : undefined}
                onSelect={() => {
                  if (index !== current) onJump(index);
                }}
              >
                <span className="w-6 flex-none tabular-nums text-muted-foreground">{index + 1}</span>
                <span className="min-w-0 flex-1">{label}</span>
                {index < reached && index !== current && (
                  <>
                    <Icon name="check" size={16} className="text-primary" aria-hidden />
                    <span className="sr-only">{t('step.done', 'Done')}</span>
                  </>
                )}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      </div>
      <div aria-hidden className="h-1.5 overflow-hidden rounded-full bg-muted">
        <div className="h-full rounded-full bg-primary" style={{ width: `${((current + 1) / total) * 100}%` }} />
      </div>
    </nav>
  );
}

export function ReviewAnswer({
  field,
  value,
  preferArabic,
  references,
}: {
  field: FillableField;
  value: Answer | undefined;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
}) {
  const t = useTranslation('forms');
  const { date } = useDateDisplay();
  const nothing = <span className="text-muted-foreground">{t('review.noAnswer', 'No answer')}</span>;

  if (field.field_type === 'checkbox') {
    return <>{value === true ? t('field.yes', 'Yes') : t('review.no', 'No')}</>;
  }
  if (value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) return nothing;
  if (field.field_type === 'date' && typeof value === 'string' && value.trim() !== '') {
    return <>{date(value) ?? '—'}</>;
  }
  // The answer is an opaque reference, and the question itself shows the file's name.
  if (field.field_type === 'file') {
    return Array.isArray(value)
      ? <>{t('review.attachedCount', '{count} attached', { count: value.length })}</>
      : <>{t('review.attached', 'Attached')}</>;
  }
  if (field.field_type === 'signature') {
    return typeof value === 'object' && 'name' in value && value.name.trim() !== '' ? <>{value.name}</> : nothing;
  }
  if (field.field_type === 'repeating') {
    const columns = field.validation?.columns ?? [];
    const rows = (Array.isArray(value) ? (value as TableRow[]) : []).filter((row) => Object.values(row).some(hasText));
    if (rows.length === 0) return nothing;

    return (
      <ul className="space-y-1">
        {rows.map((row, index) => (
          <li key={index}>
            {columns
              .filter((column) => hasText(row[column.key]))
              .map((column) => {
                const cell = row[column.key];
                const label = localizedText(column.label, preferArabic ? 'ar' : 'en') || column.key;

                const shown =
                  column.type === 'date' && typeof cell === 'string'
                    ? (date(cell) ?? '—')
                    : column.type === 'profile_ref'
                      ? (references?.profile_ref?.find((option) => option.value === String(cell))?.label ?? String(cell))
                      : String(cell);

                return `${label}: ${cell === true ? t('field.yes', 'Yes') : shown}`;
              })
              .join(' · ')}
          </li>
        ))}
      </ul>
    );
  }

  const optionText = (one: string): string => {
    for (const option of field.options) {
      if (typeof option === 'string') {
        if (option === one) return option;
      } else if (option.value === one) {
        return localizedText(option.label, preferArabic ? 'ar' : 'en') || one;
      }
    }

    return references?.[field.field_type]?.find((option) => option.value === one)?.label ?? one;
  };

  if (Array.isArray(value)) return <>{(value as string[]).map(optionText).join(', ')}</>;

  return <>{typeof value === 'string' ? optionText(value) : String(value)}</>;
}
