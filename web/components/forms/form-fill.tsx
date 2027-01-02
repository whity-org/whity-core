'use client';

/**
 * Asking a form's questions, shared by the two pages it can be filled on (F.2).
 *
 * A form with one section is one page. A form with several shows one section at a
 * time, with Back and Continue at the foot and Review as the last step, so a long form
 * is never one long page. Up to {@link STEPPER_STEPS_MAX} steps are drawn with the
 * Stepper; a longer form gets one compact row instead ({@link FillHeader}), because a
 * Stepper that long is a list of every section stacked above the questions (WHIT-943). Which questions are asked comes from {@link fieldVisibility}: a
 * hidden question is not drawn, not checked and not sent.
 *
 * The server decides what is acceptable. Continue only checks that required questions
 * on this step are answered, so somebody is told on the step they are on rather than
 * after the last one. Anything else comes back from the server, and a refusal about
 * one question takes the reader to it.
 */

import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Stepper } from '@whity/ui/stepper';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  FormField, type Answer, type FileUploader, type FormFieldSpec, type KnownFiles, type LocalizedText, type ReferenceOption
} from '@/components/forms/form-fields';
import { FilesOnTheWay } from '@/components/files/add-files';
import { PageFilesContext, placeOn, stillComing, useFileQueue, useSendOnceIn, type PageFiles } from '@/components/files/use-file-queue';
import { heldIn, withFile } from '@/lib/files/answer';
import { acceptOf, SIGNED_IN_RULES, type FileRules } from '@/lib/files/check-file';
import { filesElsewhere } from '@/components/forms/use-file-again';
import { FILES_AT_ONCE_MIN, FilesAtOnce, type FileQuestion } from '@/components/forms/files-at-once';
import { fieldVisibility, type FieldConditionRule } from '@/components/forms/form-conditions';
import type { TableRow } from '@/components/forms/form-field-kinds';
import { cellId, focusQuestion, hasText, isUnanswered, useAnswerChecks } from '@/components/forms/form-checks';
import { ReportOffer } from '@/components/problem-reports/report-problem';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { contentLanguage, localizedText, localizedTextLanguage, type ContentLanguage } from '@whity/ui/localized-text';
import { GuidedFill } from '@/components/forms/guided-fill';
import { SuggestedNote } from '@/components/forms/suggested-answer';
import {
  countSuggestions, localToday, settle, touched, type SuggestedMarks, type Suggestions
} from '@/components/forms/suggestions';
import { FillHeader, type FillSection, type FindableQuestion, type LeaveForm } from '@/components/forms/fill-header';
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

/** The guided way offers to mark the rest of a section Not applicable from this many. */
const GUIDED_NOT_APPLICABLE_MIN = 3;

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

/** How many files a file question takes. */
function filesTaken(field: FillableField): number {
  return Math.max(field.validation?.maxFiles ?? 1, 1);
}

const NO_MARKS: SuggestedMarks = {};

/** An answer taken back: an empty list for several choices, or nothing typed. */
export function clearedAnswer(field: FillableField): Answer {
  return field.field_type === 'multiselect' || field.multi_valued ? [] : '';
}

/** A box in focus is never under the bars that stay in place at the top and bottom. */
export const CLEAR_OF_THE_BARS = '[&_:is(input,textarea,button)]:scroll-mt-24 [&_:is(input,textarea,button)]:scroll-mb-24';

/**
 * Tells the page's frame that a form is being filled in, so its own bars give way
 * (globals.css): search has nothing for somebody answering questions. With the row that
 * holds Finish later, a phone's bottom bar goes too.
 */
export function fillingMark(leave: LeaveForm | undefined, headed: boolean) {
  return leave === undefined ? {} : { 'data-form-filling': headed ? 'full' : 'bar' };
}

export function FormFill({
  fields,
  sections,
  answers: given,
  onAnswersChange,
  suggestions,
  suggestedMarks = NO_MARKS,
  preferArabic,
  references,
  upload,
  fileRules = SIGNED_IN_RULES,
  knownFiles: knownByPage,
  onFileReplaced,
  submitLabel,
  submit,
  initialStep = 0,
  onStepChange,
  footer,
  comeBack,
  guidedAvailable = false,
  version,
  onVersionChange,
  onPlaceChange,
  resuming = false,
  leave,
  onAtStart,
}: {
  fields: FillableField[];
  sections: FormSectionSpec[];
  answers: Record<string, Answer>;
  /**
   * The answers and, where the form suggests any, what became of each suggestion.
   * `byPerson` is false when they only switched version, with suggestions filled in.
   */
  onAnswersChange: (answers: Record<string, Answer>, marks: SuggestedMarks, byPerson: boolean) => void;
  /** Suggested and quick answers in the guided way (WHIT-1710). */
  suggestions?: Suggestions;
  suggestedMarks?: SuggestedMarks;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
  upload?: FileUploader;
  /** The kinds and the size of file this surface takes. The server decides. */
  fileRules?: FileRules;
  /** Names and sizes of attached files, by reference, such as a draft's (WHIT-1684). */
  knownFiles?: KnownFiles;
  /** They pressed Replace on a file, and the new one is in: both by their reference (WHIT-2337). */
  onFileReplaced?: (reference: string, by: string) => void;
  submitLabel: string;
  /** Sends the answers. Resolves with a refusal, or null once the server has them. */
  submit: (answers: Record<string, Answer>, suggested?: { kept: number; changed: number }) => Promise<RefusalBody | null>;
  /** The step to open on, when somebody is carrying on from a draft. */
  initialStep?: number;
  onStepChange?: (step: number) => void;
  /** Beside the buttons: "Draft saved at 10:42". */
  footer?: React.ReactNode;
  /** WHIT-1762: that they can stop here and come back, said on a long step or one that asks for files. */
  comeBack?: React.ReactNode;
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
  /** Where "Finish later" goes. With it, the page's own bars make room for the form. */
  leave?: LeaveForm;
  /** Whether they are at the form's start, where its title and description show. Keep it stable. */
  onAtStart?: (atStart: boolean) => void;
}) {
  const t = useTranslation('forms');
  const refusalMessage = useRefusalMessage();
  // The answers as they are now: an upload that finishes late mustn't put back the
  // answers from when it started.
  const latest = useRef({ answers: given, marks: suggestedMarks });
  const top = useRef<HTMLDivElement>(null);
  const heading = useRef<HTMLHeadingElement>(null);

  const [stepIndex, setStepIndex] = useState(initialStep);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  // Where in a question to land: the empty cell of a table row, by question.
  const errorTargets = useRef<Record<string, string>>({});
  // Where focus goes once the step it is on is drawn: a question, or the step's heading.
  const [landing, setLanding] = useState<{ on: string | null } | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // Set when Continue or Send was blocked, so the summary lists what is missing.
  const [blocked, setBlocked] = useState(false);
  // Just come back to a form begun earlier: what is still needed is said once, until they move on (WHIT-2069).
  const [cameBack, setCameBack] = useState(resuming);
  // The questions the last Mark the rest as Not applicable filled, for Undo.
  const [markedNotApplicable, setMarkedNotApplicable] = useState<string[]>([]);
  // The guided way (WHIT-1688): the same answers drawn one question at a time.
  const [guided, setGuided] = useState(() => guidedAvailable && (version != null ? version === 'guided' : rememberedGuided()));
  const [switchedHere, setSwitchedHere] = useState(false);
  // A form with one section has no review step of its own, but the guided way does.
  const [guidedReview, setGuidedReview] = useState(false);

  const ordered = useMemo(() => fields.slice().sort((a, b) => a.position - b.position), [fields]);
  // Suggestions are worked out as the form is drawn: an untouched one follows the answers
  // it depends on, and opening a form changes nothing the person would have to save.
  const [today] = useState(() => localToday());
  const guiding = guidedAvailable && guided;
  const settled = useMemo(
    () => settle(ordered, suggestions, given, suggestedMarks, { today, starting: guiding }),
    [ordered, suggestions, given, suggestedMarks, today, guiding]
  );
  const { answers, marks } = settled;
  useLayoutEffect(() => {
    latest.current = settled;
  }, [settled]);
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

  // A long form's sections, or the choice of version, take the one row at the top.
  const compact = stepped && steps.length + 1 > STEPPER_STEPS_MAX;
  const headed = compact || guidedAvailable;

  useLayoutEffect(() => {
    if (!guided) onAtStart?.(current === 0);
  }, [guided, current, onAtStart]);

  // After the draw, never beside it: a slow draw left the question out of the page when focus
  // looked for it, and somebody on a keyboard was left nowhere (WHIT-2001).
  useEffect(() => {
    if (landing === null) return;
    const { on } = landing;
    requestAnimationFrame(() => {
      if (on !== null) {
        focusQuestion(on, errorTargets.current[on]);

        return;
      }
      top.current?.scrollIntoView?.({ block: 'start' });
      // The new step's heading takes focus, so a screen reader starts at its title.
      heading.current?.focus({ preventScroll: true });
    });
  }, [landing]);

  const placeKey = steps[stepped ? current : 0]?.section.key ?? null;
  const placeReview = onReview || (guided && guidedReview);
  useEffect(() => {
    onPlaceChange?.(placeKey, placeReview);
  }, [onPlaceChange, placeKey, placeReview]);

  /** Hands the page new answers, with every untouched suggestion worked out from them. */
  function change(next: Record<string, Answer>, nextMarks: SuggestedMarks, byPerson = true) {
    latest.current = settle(ordered, suggestions, next, nextMarks, { today, starting: guiding });
    onAnswersChange(latest.current.answers, latest.current.marks, byPerson);
  }

  function answerQuestion(fieldKey: string, value: Answer) {
    change({ ...latest.current.answers, [fieldKey]: value }, touched(suggestions, latest.current, fieldKey, value));
    if (fieldErrors[fieldKey] !== undefined) {
      setFieldErrors((errors) => {
        const rest = { ...errors };
        delete rest[fieldKey];

        return rest;
      });
    }
  }

  /** WHIT-1875: one of the files chosen together, on the question they gave it. */
  function attachTo(fieldKey: string, file: File) {
    const field = byKey.get(fieldKey);
    if (field !== undefined) void queue.add([file], placeOn(() => pageFiles, fieldKey, filesTaken(field), () => heldIn(latest.current.answers[fieldKey])));
  }

  function switchVersion(to: FormVersion) {
    // What was suggested goes with them to the normal form, still marked as suggested.
    if (to === 'normal' && Object.values(marks).includes('filled')) change(answers, marks, false);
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

  // The files they are adding, for both ways of filling the form and every step of it.
  const files = useFileQueue(upload, (slot, arrived, replaces, pressed) => {
    // First, so the answers that hold it are kept and sent with it.
    if (pressed && replaces !== undefined) onFileReplaced?.(replaces, arrived);
    const field = ordered.find((candidate) => candidate.field_key === slot);
    if (field !== undefined) answerQuestion(slot, withFile(latest.current.answers[slot], arrived, filesTaken(field), replaces));
  });
  const { queue } = files;
  const knownFiles = useMemo<KnownFiles>(
    () => ({ ...Object.fromEntries(Object.entries(files.state.known).map(([key, file]) => [key, { filename: file.name, byte_size: file.size }])), ...knownByPage }),
    [files.state.known, knownByPage]
  );
  const pageFiles: PageFiles = {
    ...files,
    rules: fileRules,
    known: knownFiles,
    all: asked.filter((field) => field.field_type === 'file').flatMap((field) => heldIn(answers[field.field_key]).map((held) => ({ slot: field.field_key, reference: held }))),
    labelOf,
    valueOf: (slot) => latest.current.answers[slot],
  };
  const sending = useSendOnceIn(
    files,
    (slot) => byKey.has(slot),
    () => void handleSubmit(),
    (slot) => {
      const at = steps.findIndex((step) => step.fields.some((field) => field.field_key === slot));
      setFieldErrors({ [slot]: t('files.stuck', 'A file here was not added. Try again, choose another or remove it, then send.') });
      if (stepped && at >= 0) goTo(at, slot);
      else requestAnimationFrame(() => focusQuestion(slot));
    },
    () => nothingMissing()
  );

  const checkAll = useAnswerChecks(labelOf, preferArabic ? 'ar' : 'en', suggestions);
  /** A file on its way answers its question as far as going on is concerned. Send waits for it. */
  const check: typeof checkAll = (toCheck, given) => checkAll(toCheck.filter((field) => !stillComing(files, field.field_key)), given);

  function stepTitle(section: FormSectionSpec, index: number): string {
    return localizedText(section.title, preferArabic ? 'ar' : 'en') || t('step.untitled', 'Part {number}', { number: index + 1 });
  }

  /** Opens a step. With `focusKey`, that question takes focus instead of the heading. */
  function goTo(index: number, focusKey?: string) {
    // They went to look at something, so it isn't sent behind their back.
    sending.stop();
    setCameBack(false);
    setStepIndex(index);
    onStepChange?.(index);
    setFormError(null);
    setMarkedNotApplicable([]);
    setLanding({ on: focusKey ?? null });
    if (focusKey === undefined) setBlocked(false);
  }

  /** Blocked on this step: the summary appears and the first missing question takes focus. */
  function showBlocked(toCheck: FillableField[], errors: Record<string, string>) {
    setBlocked(true);
    const first = toCheck.find((field) => errors[field.field_key] !== undefined);
    if (first !== undefined) requestAnimationFrame(() => focusQuestion(first.field_key, errorTargets.current[first.field_key]));
  }

  function requiredErrors(toCheck: FillableField[]): Record<string, string> {
    const { errors, targets } = check(toCheck, answers);
    errorTargets.current = targets;

    return errors;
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

  /** Everything asked has its answer, or a file on its way. If not, it takes them to the first that doesn't. */
  function nothingMissing(): boolean {
    const errors = requiredErrors(asked);
    setFieldErrors(errors);
    if (!stepped) {
      if (Object.keys(errors).length > 0) {
        showBlocked(asked, errors);

        return false;
      }
    } else {
      const firstMissing = steps.findIndex((step) => step.fields.some((field) => errors[field.field_key] !== undefined));
      if (firstMissing >= 0) {
        const firstKey = steps[firstMissing].fields.find((field) => errors[field.field_key] !== undefined)?.field_key;
        setBlocked(true);
        goTo(firstMissing, firstKey);

        return false;
      }
    }

    return true;
  }

  async function handleSubmit() {
    if (submitting || !nothingMissing()) return;

    setSubmitting(true);
    setBlocked(false);
    setFormError(null);
    try {
      // Only what was asked: the server would drop the rest, but an answer somebody
      // typed before changing their mind should not leave this browser.
      const toSend = Object.fromEntries(
        asked.flatMap((field) => (answers[field.field_key] === undefined ? [] : [[field.field_key, answers[field.field_key]]]))
      );
      const suggested = countSuggestions(asked, marks);
      const refusal = await (suggested === undefined ? submit(toSend) : submit(toSend, suggested));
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

  /** What All sections lists, and what Find a question looks through. */
  const find = {
    sections: steps.map(
      (step, index): FillSection => ({
        title: stepTitle(step.section, index),
        done:
          step.fields.some((field) => !isUnanswered(field, answers[field.field_key])) &&
          step.fields.every((field) => !field.is_required || !isUnanswered(field, answers[field.field_key])),
      })
    ),
    questions: steps.flatMap((step, index) =>
      step.fields.map(
        (field): FindableQuestion => ({
          key: field.field_key,
          label: labelOf(field.field_key),
          section: index,
          answered: !isUnanswered(field, answers[field.field_key]),
        })
      )
    ),
  };

  const visibleFields = stepped ? (steps[current]?.fields ?? []) : asked;
  const section = stepped ? steps[current]?.section : undefined;
  const sectionDescription = localizedText(section?.description, preferArabic ? 'ar' : 'en');

  // What is missing on this step, in the order it is asked.
  const missingHere = onReview ? [] : visibleFields.filter((field) => fieldErrors[field.field_key] !== undefined);
  const showSummary = blocked && missingHere.length > 0;
  // A file they don't have yet mustn't keep them from the other questions (WHIT-1959). Sending
  // still asks for it. An answer that is wrong, rather than missing, is put right here.
  const canSkip = stepped && !onReview && missingHere.every((field) => isUnanswered(field, answers[field.field_key]));
  // WHIT-2069: everything Send would stop at, over all steps, so nobody has to press it to find out.
  const sendStopsAt = stepped && (onReview || cameBack) ? check(asked, answers).errors : {};
  const stillNeeded = asked.filter((field) => sendStopsAt[field.field_key] !== undefined);
  const answeredHere = visibleFields.filter((field) => !isUnanswered(field, answers[field.field_key])).length;
  // Mark the rest as Not applicable: single choices with an n_a option nobody has answered.
  const notApplicableHere = onReview
    ? []
    : visibleFields.flatMap((field) => {
        const value = notApplicableValue(field);

        return value !== null && isUnanswered(field, answers[field.field_key]) ? [{ key: field.field_key, value }] : [];
      });

  // What Attach several files together offers: this step's file questions.
  const fileQuestions: FileQuestion[] = onReview
    ? []
    : visibleFields
        .filter((field) => field.field_type === 'file')
        .map((field) => {
          const held = answers[field.field_key] === true ? filesTaken(field) : heldIn(answers[field.field_key]).length;
          const coming = files.state.files.filter((file) => file.slot === field.field_key && file.state !== 'refused').length;

          return {
            key: field.field_key,
            label: labelOf(field.field_key),
            names: typeof field.label === 'string' ? [field.label] : [field.label?.en ?? '', field.label?.ar ?? ''],
            room: Math.max(filesTaken(field) - held - coming, 0),
          };
        });

  function markRestNotApplicable() {
    if (notApplicableHere.length === 0) return;
    const next = { ...answers };
    let nextMarks = marks;
    for (const entry of notApplicableHere) {
      next[entry.key] = entry.value;
      nextMarks = touched(suggestions, { answers, marks: nextMarks }, entry.key, entry.value);
    }
    change(next, nextMarks);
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
    change(next, marks);
    setMarkedNotApplicable([]);
  }

  /** Mark the rest as Not applicable, or Undo once it is done. */
  const notApplicableTools =
    markedNotApplicable.length > 0 ? (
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
    ) : null;

  if (guidedAvailable && guided) {
    return (
      <PageFilesContext.Provider value={pageFiles}>
      <GuidedFill
        files={pageFiles}
        fields={fields}
        sections={sections}
        steps={steps}
        find={find}
        leave={leave}
        onAtStart={onAtStart}
        answers={answers}
        onAnswer={answerQuestion}
        suggestions={suggestions}
        marks={marks}
        today={today}
        preferArabic={preferArabic}
        references={references}
        upload={upload}
        knownFiles={knownFiles}
        notApplicableTools={notApplicableHere.length >= GUIDED_NOT_APPLICABLE_MIN || markedNotApplicable.length > 0 ? notApplicableTools : null}
        submitLabel={submitLabel}
        submit={submit}
        initialFieldKey={openingQuestion()}
        focusOnOpen={switchedHere}
        footer={footer}
        comeBack={comeBack}
        onPlaceChange={(sectionKey, review) => {
          setGuidedReview(review);
          const at = review ? reviewIndex : steps.findIndex((step) => step.section.key === sectionKey);
          if (stepped && at >= 0 && at !== current) {
            setStepIndex(at);
            setMarkedNotApplicable([]);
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
      </PageFilesContext.Provider>
    );
  }

  const onTheWay = queue.waiting() > 0;

  return (
    <PageFilesContext.Provider value={pageFiles}>
    <form
      noValidate
      {...fillingMark(leave, headed)}
      className={`space-y-6 ${CLEAR_OF_THE_BARS}`}
      onSubmit={(event) => {
        event.preventDefault();
        if (stepped && !onReview) {
          handleContinue();
        } else {
          sending.press();
        }
      }}
    >
      {/* Clear of the page's own bar, which stays at the top while the form scrolls. */}
      <div ref={top} className="mb-0 scroll-mt-(--shell-top,0px)" />

      {headed && (
        <FillHeader
          words={compact ? t('step.of', 'Step {number} of {total}', { number: current + 1, total: steps.length + 1 }) : ''}
          shortWords={t('step.ofShort', '{number} of {total}', { number: current + 1, total: steps.length + 1 })}
          at={current}
          total={stepped ? steps.length + 1 : 1}
          sections={stepped ? [...find.sections, { title: t('step.review', 'Review'), done: false }] : []}
          current={current}
          questions={find.questions}
          onSection={(index) => goTo(index)}
          onQuestion={(key) => goTo(stepped ? steps.findIndex((step) => step.fields.some((field) => field.field_key === key)) : 0, key)}
          leave={leave}
          version={guidedAvailable ? 'normal' : undefined}
          onSwitch={() => switchVersion('guided')}
        />
      )}

      {stepped && steps.length + 1 <= STEPPER_STEPS_MAX && (
        <Stepper
          label={t('step.label', 'Steps of this form')}
          stepOfLabel={(number, total) => t('step.of', 'Step {number} of {total}', { number, total })}
          current={current}
          steps={[
            ...steps.map((step, index) => ({
              label: stepTitle(step.section, index),
              // Gone past without an answer it needs (WHIT-1959): no tick yet.
              unfinished: step.fields.some((field) => field.is_required && isUnanswered(field, answers[field.field_key])),
            })),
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

      {stillNeeded.length > 0 && !showSummary && (
        <StillNeeded
          questions={stillNeeded.map((field) => ({ key: field.field_key, label: labelOf(field.field_key) }))}
          onOpen={(key) => goTo(steps.findIndex((step) => step.fields.some((field) => field.field_key === key)), key)}
        />
      )}
      {stepped && cameBack && !onReview && stillNeeded.length === 0 && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-control bg-muted px-3 py-2 text-sm" data-testid="nothing-missing">
          <p>{t('fill.nothingMissing', 'Every question that needs an answer has one. Check your answers and send the form.')}</p>
          <Button type="button" variant="outline" size="sm" onClick={() => goTo(reviewIndex)}>
            {t('fill.toReview', 'Go to Review')}
          </Button>
        </div>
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
                    <dd data-private="" className="text-sm">
                      <ReviewAnswer field={field} value={answers[field.field_key]} preferArabic={preferArabic} references={references} knownFiles={knownFiles} />
                      {marks[field.field_key] === 'filled' && (
                        <span className="block text-muted-foreground">{t('suggest.note', 'Suggested, change it if needed')}</span>
                      )}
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
          {comeBack !== undefined && (visibleFields.length >= ANSWERED_COUNT_MIN || visibleFields.some((field) => field.field_type === 'file')) && (
            <p className="rounded-control bg-muted px-3 py-2 text-sm" data-testid="come-back">
              {comeBack}
            </p>
          )}
          {(visibleFields.length >= ANSWERED_COUNT_MIN || notApplicableHere.length > 0 || markedNotApplicable.length > 0) && (
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
              {visibleFields.length >= ANSWERED_COUNT_MIN ? (
                <p className="text-sm text-muted-foreground" aria-live="polite">
                  <span data-testid="answered-count">
                    {t('fill.answeredCount', '{answered} of {total} answered', { answered: answeredHere, total: visibleFields.length })}
                  </span>
                  {answeredHere < visibleFields.length && (
                    <span className="ms-2 font-medium text-foreground" data-testid="left-count">
                      {t('fill.left', '{count} left', { count: visibleFields.length - answeredHere })}
                    </span>
                  )}
                </p>
              ) : (
                <span />
              )}
              {notApplicableTools}
            </div>
          )}
          {upload !== undefined && fileQuestions.length >= FILES_AT_ONCE_MIN && (
            <FilesAtOnce key={current} questions={fileQuestions} accept={acceptOf(fileRules)} onAttach={attachTo} />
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
                fileRules={fileRules}
                problem={queue.waiting(field.field_key) === 0 ? fieldErrors[field.field_key] : undefined}
                filesElsewhere={filesElsewhere(fields, answers, knownFiles, field.field_key)}
                onChange={(value) => answerQuestion(field.field_key, value)}
              />
              {/* Only on what the guided way filled in before they switched here. */}
              {marks[field.field_key] === 'filled' && (
                <SuggestedNote
                  label={labelOf(field.field_key)}
                  onClear={() => {
                    answerQuestion(field.field_key, clearedAnswer(field));
                    requestAnimationFrame(() => focusQuestion(field.field_key));
                  }}
                />
              )}
              {fieldErrors[field.field_key] !== undefined && (field.field_type !== 'file' || upload === undefined) && (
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
              ? t('fill.missingOne', '1 question needs an answer.')
              : t('fill.missingMany', '{count} questions need an answer.', { count: missingHere.length })}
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
          {canSkip && (
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              <Button type="button" variant="outline" size="sm" onClick={() => goTo(current + 1)}>
                {t('fill.skipForNow', 'Go on and answer later')}
              </Button>
              <span className="text-muted-foreground">{t('fill.skipNote', 'You need it before you can send.')}</span>
            </div>
          )}
        </div>
      )}

      {formError !== null && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}
      <ReportOffer message={formError} />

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
        {onTheWay && <FilesOnTheWay waiting={sending.waiting} />}
      </div>
    </form>
    </PageFilesContext.Provider>
  );
}

/** How many questions are named at once; the rest are counted. */
const STILL_NEEDED_SHOWN = 5;

/** What is left before the form can be sent (WHIT-2069), each a way to its question. */
function StillNeeded({ questions, onOpen }: { questions: { key: string; label: string }[]; onOpen: (key: string) => void }) {
  const t = useTranslation('forms');
  const more = questions.length - STILL_NEEDED_SHOWN;

  return (
    <div className="space-y-2 rounded-control bg-muted px-3 py-2 text-sm" data-testid="still-needed">
      <p className="font-medium">
        {questions.length === 1
          ? t('fill.neededOne', 'Before you can send, 1 question still needs an answer:')
          : t('fill.neededMany', 'Before you can send, {count} questions still need an answer:', { count: questions.length })}
      </p>
      <ul className="space-y-1">
        {questions.slice(0, STILL_NEEDED_SHOWN).map((question) => (
          <li key={question.key}>
            <button
              type="button"
              className="text-start text-sm underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
              onClick={() => onOpen(question.key)}
            >
              {question.label}
            </button>
          </li>
        ))}
        {more > 0 && <li className="text-muted-foreground">{t('fill.neededMore', 'And {count} more.', { count: more })}</li>}
      </ul>
    </div>
  );
}

export function ReviewAnswer({
  field,
  value,
  preferArabic,
  references,
  knownFiles,
}: {
  field: FillableField;
  value: Answer | undefined;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
  knownFiles?: KnownFiles;
}) {
  const t = useTranslation('forms');
  const { date } = useDateDisplay();
  const nothing = <span className="text-muted-foreground">{t('review.noAnswer', 'No answer')}</span>;

  /** A stored choice as the person picked it, never the value kept for it. */
  function choiceLabel(options: FillableField['options'] | null | undefined, one: string): string {
    const chosen = options?.find((option) => typeof option !== 'string' && option.value === one);

    return (chosen !== undefined && typeof chosen !== 'string' ? localizedText(chosen.label, preferArabic ? 'ar' : 'en') : '') || one;
  }

  if (field.field_type === 'checkbox') {
    return <>{value === true ? t('field.yes', 'Yes') : t('review.no', 'No')}</>;
  }
  if (value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) return nothing;
  if (field.field_type === 'date' && typeof value === 'string' && value.trim() !== '') {
    return <>{date(value) ?? '—'}</>;
  }
  if (field.field_type === 'file') {
    // The answer is an opaque reference, so the files are named when they are known here.
    const names = (Array.isArray(value) ? (value as string[]) : [String(value)]).flatMap((one) => knownFiles?.[one]?.filename ?? []);
    if (names.length > 0 && names.length === (Array.isArray(value) ? value.length : 1)) {
      return <bdi className="break-words">{names.join(', ')}</bdi>;
    }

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
                      : choiceLabel(column.options ?? [], String(cell));

                return `${label}: ${cell === true ? t('field.yes', 'Yes') : shown}`;
              })
              .join(' · ')}
          </li>
        ))}
      </ul>
    );
  }

  const optionText = (one: string): string =>
    references?.[field.field_type]?.find((option) => option.value === one)?.label ?? choiceLabel(field.options, one);

  if (Array.isArray(value)) return <>{(value as string[]).map(optionText).join(', ')}</>;

  return <>{typeof value === 'string' ? optionText(value) : String(value)}</>;
}
