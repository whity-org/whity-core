'use client';

/**
 * The guided way to fill a form (WHIT-1688, beta): one question per screen, a large
 * icon, big tap targets for choices, a progress bar, and Back and Next. On a long form
 * short questions share a screen ({@link guidedScreens}), sections are steps, and the
 * last screen lists sections rather than every answer.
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

import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon, type IconName } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { localizedText, localizedTextLanguage } from '@whity/ui/localized-text';
import { GUIDED_OPTION_ICONS } from '@whity/features/forms';
import {
  FormField, type Answer, type FileUploader, type KnownFiles, type ReferenceOption
} from '@/components/forms/form-fields';
import { FilesOnTheWay } from '@/components/files/add-files';
import { stillComing, useSendOnceIn, type PageFiles } from '@/components/files/use-file-queue';
import { filesElsewhere } from '@/components/forms/use-file-again';
import { cellId, focusQuestion, isUnanswered, useAnswerChecks } from '@/components/forms/form-checks';
import { QuickAnswers, SuggestedNote } from '@/components/forms/suggested-answer';
import { countSuggestions, type SuggestedMarks, type Suggestions } from '@/components/forms/suggestions';
import { guidedScreens, isRowChoice, LONG_FORM_MIN } from '@/components/forms/guided-screens';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { FillHeader, InterfaceDirection, type FillSection, type FindableQuestion, type LeaveForm } from '@/components/forms/fill-header';
import {
  clearedAnswer, meansNotApplicable, notApplicableValue, CLEAR_OF_THE_BARS, fillingMark, ReviewAnswer, type FillableField, type FormSectionSpec
} from '@/components/forms/form-fill';

/** A choice with more options than this is a list to pick from, not a set of cards. */
const CARDS_MAX = 8;
/** Long enough to see what was chosen, before the next question takes its place. */
export const MOVE_ON_AFTER_MS = 250;
const MOVED_ON_GUARD_MS = 600;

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
  files,
  fields,
  sections,
  steps,
  find,
  leave,
  onAtStart,
  answers,
  onAnswer,
  suggestions,
  marks,
  today,
  preferArabic,
  references,
  upload,
  knownFiles,
  notApplicableTools,
  submitLabel,
  submit,
  initialFieldKey,
  focusOnOpen = false,
  onExit,
  onPlaceChange,
  footer,
  comeBack,
}: {
  /** The files they are adding, kept by the form so both ways share them. */
  files: PageFiles;
  fields: FillableField[];
  sections: FormSectionSpec[];
  /** The sections with something to ask right now, and what they ask. */
  steps: Array<{ section: FormSectionSpec; fields: FillableField[] }>;
  /** The sections and questions All sections lists. */
  find: { sections: FillSection[]; questions: FindableQuestion[] };
  leave?: LeaveForm;
  onAtStart?: (atStart: boolean) => void;
  answers: Record<string, Answer>;
  onAnswer: (fieldKey: string, value: Answer) => void;
  /** Suggested and quick answers (WHIT-1710), and which are still as suggested. */
  suggestions?: Suggestions;
  marks: SuggestedMarks;
  today: string;
  preferArabic: boolean;
  references?: Partial<Record<string, ReferenceOption[]>>;
  upload?: FileUploader;
  knownFiles?: KnownFiles;
  /** Mark the rest of this section as Not applicable, when there is enough to mark. */
  notApplicableTools?: React.ReactNode;
  submitLabel: string;
  submit: (answers: Record<string, Answer>, suggested?: { kept: number; changed: number }) => Promise<RefusalBody | null>;
  /** The question to open on, mid-form; null for the last screen, nothing for the first question. */
  initialFieldKey?: string | null;
  /** They switched here, so a screen reader starts at the question. */
  focusOnOpen?: boolean;
  /** Back to the normal form, at the question they were on (null on the last screen). */
  onExit: (fieldKey: string | null) => void;
  /** The section the current question is in, or the last screen, so a draft reopens there. */
  onPlaceChange?: (sectionKey: string | null, review: boolean) => void;
  footer?: React.ReactNode;
  /** That they can stop here and come back (WHIT-1762). */
  comeBack?: React.ReactNode;
}) {
  const t = useTranslation('forms');
  const refusalMessage = useRefusalMessage();
  const language = preferArabic ? 'ar' : 'en';
  const top = useRef<HTMLDivElement>(null);
  const heading = useRef<HTMLHeadingElement>(null);
  const questions = useRef<HTMLDivElement>(null);

  const ordered = useMemo(() => fields.slice().sort((a, b) => a.position - b.position), [fields]);
  /** Every question asked right now, in the form's order: sections first, then any left over. */
  const asked = useMemo(() => steps.flatMap((step) => step.fields), [steps]);
  const allScreens = useMemo(() => guidedScreens(ordered, sections), [ordered, sections]);
  const long = ordered.length >= LONG_FORM_MIN;

  const [currentKey, setCurrentKey] = useState<string | null>(() =>
    initialFieldKey === null || asked.some((field) => field.field_key === initialFieldKey)
      ? (initialFieldKey ?? null)
      : (asked[0]?.field_key ?? null)
  );
  const [focusFirst] = useState(focusOnOpen);
  useEffect(() => {
    if (focusFirst) heading.current?.focus({ preventScroll: true });
  }, [focusFirst]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // Set while they change something from the last screen: the questions asked when they
  // left it. Next then goes back there, not through every question again.
  const [checking, setChecking] = useState<Set<string> | null>(null);
  // The single choice just tapped, which moves on by itself after a moment.
  const [chosen, setChosen] = useState<string | null>(null);
  const movedAt = useRef(0);

  const askedKeys = new Set(asked.map((field) => field.field_key));
  const visible = allScreens.map((screen) => screen.keys.some((key) => askedKeys.has(key)));
  /** The first screen from `from` on with something to ask, or one past the last. */
  const screenFrom = (from: number): number => {
    const found = from < 0 ? -1 : visible.indexOf(true, from);

    return found >= 0 ? found : allScreens.length;
  };
  // When an answer hides the screen they are on, the next one takes its place.
  const screenAt = screenFrom(currentKey === null ? -1 : allScreens.findIndex((screen) => screen.keys.includes(currentKey)));
  const screen = allScreens[screenAt] ?? null;
  const onReview = screen === null;
  const here = screen === null ? [] : screen.keys.flatMap((key) => asked.find((field) => field.field_key === key) ?? []);
  const firstHere = here[0]?.field_key;
  const previousAt = screenAt > 0 ? visible.lastIndexOf(true, screenAt - 1) : -1;

  const atStart = !onReview && previousAt < 0;
  useLayoutEffect(() => onAtStart?.(atStart), [onAtStart, atStart]);

  const total = asked.length + 1;
  const index = onReview ? asked.length : asked.findIndex((field) => field.field_key === firstHere);
  const stepAt = onReview ? steps.length : steps.findIndex((step) => step.fields.some((field) => field.field_key === firstHere));
  const step = steps[stepAt];
  const bySection = long && steps.length > 1;
  /** How far through the sections they are, counting the part of this one behind them. */
  const progress =
    step === undefined
      ? 1
      : (stepAt + step.fields.findIndex((field) => field.field_key === firstHere) / Math.max(step.fields.length, 1)) / steps.length;

  function labelOf(fieldKey: string): string {
    const found = ordered.find((candidate) => candidate.field_key === fieldKey);

    return (found !== undefined ? localizedText(found.label, language) : '') || fieldKey;
  }

  const checkAll = useAnswerChecks(labelOf, language, suggestions);
  const check: typeof checkAll = (toCheck, given) => checkAll(toCheck.filter((field) => !stillComing(files, field.field_key)), given);
  const sending = useSendOnceIn(
    files,
    (slot) => askedKeys.has(slot),
    () => void send(),
    (slot) => {
      setChecking(new Set(askedKeys));
      show(slot, { errors: { [slot]: t('files.stuck', 'A file here was not added. Try again, choose another or remove it, then send.') } });
    },
    () => nothingMissing()
  );

  function sectionTitle(at: number): string {
    return localizedText(steps[at]?.section.title, language);
  }

  /** Opens the screen a question is on, or the last screen. */
  function show(key: string | null, problem?: { errors: Record<string, string>; target?: string }) {
    sending.stop();
    setCurrentKey(key);
    setErrors(problem?.errors ?? {});
    setFormError(null);
    setChosen(null);
    const holding = steps.find((candidate) => candidate.fields.some((field) => field.field_key === key));
    onPlaceChange?.(holding?.section.key ?? null, key === null);
    requestAnimationFrame(() => {
      top.current?.scrollIntoView?.({ block: 'start' });
      if (problem !== undefined && key !== null) focusQuestion(key, problem.target);
      else heading.current?.focus({ preventScroll: true });
    });
  }

  function showScreen(at: number) {
    show(allScreens[at]?.keys.find((key) => askedKeys.has(key)) ?? null);
  }

  function next() {
    if (screen === null) return;
    const problems = check(here, answers);
    const first = here.find((field) => problems.errors[field.field_key] !== undefined)?.field_key;
    if (first !== undefined) {
      setChosen(null);
      setErrors(problems.errors);
      requestAnimationFrame(() => focusQuestion(first, problems.targets[first]));

      return;
    }
    if (checking !== null) {
      // Straight back to the last screen, by way of anything their change opened up.
      const seen = new Set([...checking, ...screen.keys]);
      setChecking(seen);
      const open = asked.find(
        (field) =>
          !screen.keys.includes(field.field_key) &&
          isUnanswered(field, answers[field.field_key]) &&
          (field.is_required || !seen.has(field.field_key))
      );
      show(open?.field_key ?? null);

      return;
    }
    showScreen(screenFrom(screenAt + 1));
  }

  // A tapped single choice shows as chosen for a moment, then moves on. The timer
  // calls the newest `next`, which knows the answer and what it opened or hid.
  const goOn = useRef(next);
  useEffect(() => {
    goOn.current = next;
  });
  useEffect(() => {
    if (chosen === null) return;
    const timer = setTimeout(() => {
      movedAt.current = Date.now();
      goOn.current();
    }, MOVE_ON_AFTER_MS);

    return () => clearTimeout(timer);
  }, [chosen]);

  /** Everything asked has its answer, or a file on its way. If not, it opens the first that doesn't. */
  function nothingMissing(): boolean {
    const problems = check(asked, answers);
    const first = asked.find((field) => problems.errors[field.field_key] !== undefined)?.field_key;
    if (first !== undefined) {
      setChecking(new Set(askedKeys));
      show(first, { errors: problems.errors, target: problems.targets[first] });

      return false;
    }

    return true;
  }

  async function send() {
    if (submitting || !nothingMissing()) return;

    setSubmitting(true);
    setFormError(null);
    try {
      const toSend = Object.fromEntries(
        asked.flatMap((candidate) => (answers[candidate.field_key] === undefined ? [] : [[candidate.field_key, answers[candidate.field_key]]]))
      );
      const suggested = countSuggestions(asked, marks);
      const refusal = await (suggested === undefined ? submit(toSend) : submit(toSend, suggested));
      if (refusal === null) return;

      const message = refusalMessage(
        refusal,
        labelOf,
        t('fill.submitFailed', 'This could not be submitted. Please check your answers and try again.')
      );
      const refused = refusal.details?.field_key;
      if (refused !== undefined && askedKeys.has(refused)) {
        const params = refusal.details?.params;
        setChecking(new Set(askedKeys));
        show(refused, {
          errors: { [refused]: message },
          // A refusal about one cell of a table row lands on that cell.
          target:
            typeof params?.row === 'number' && typeof params.column === 'string'
              ? cellId(refused, params.row - 1, params.column)
              : undefined,
        });
      } else {
        setFormError(message);
      }
    } catch {
      setFormError(t('fill.submitFailedConnection', 'This could not be submitted. Check your connection and try again.'));
    } finally {
      setSubmitting(false);
    }
  }

  function answer(fieldKey: string, value: Answer) {
    // They have started on this screen, so the next tap on Next is meant for it.
    movedAt.current = 0;
    onAnswer(fieldKey, value);
    setErrors((was) => {
      const rest = { ...was };
      delete rest[fieldKey];

      return rest;
    });
    setFormError(null);
  }

  /** Enter in a box goes to the next box on the screen, and to the next screen from the last. */
  function nextBox(event: React.KeyboardEvent) {
    if (event.key !== 'Enter' || !(event.target instanceof HTMLInputElement) || event.nativeEvent.isComposing) return;
    const boxes = [...(questions.current?.querySelectorAll<HTMLElement>('input:not([type="file"]):not([disabled]), textarea') ?? [])];
    const following = boxes[boxes.indexOf(event.target) + 1];
    if (following === undefined) return;
    event.preventDefault();
    following.focus();
  }

  function question(field: FillableField, main: boolean) {
    const key = field.field_key;
    const help = localizedText(Array.isArray(field.help_text_i18n) ? null : field.help_text_i18n, language) || field.help_text;
    const Heading = main ? 'h2' : 'h3';
    const multiple = field.field_type === 'multiselect' || field.multi_valued;
    const cards =
      (field.field_type === 'select' || field.field_type === 'multiselect') &&
      field.options.length > 0 &&
      (multiple || field.options.length <= CARDS_MAX);
    const value = answers[key];
    // On a screen of its own, a tap on a choice is all there is to do.
    const movesOn = !multiple && screen?.keys.length === 1;

    return (
      <div key={key} id={`question-${key}`} tabIndex={-1} className={main ? 'space-y-5 outline-none' : 'space-y-3 outline-none'}>
        <div className="flex items-start gap-3">
          <span
            className={`grid flex-none place-items-center bg-primary-tint text-primary-tint-foreground ${main ? 'size-14 rounded-2xl' : 'size-10 rounded-xl'}`}
            aria-hidden
          >
            <Icon name={questionIcon(field)} size={main ? 28 : 20} />
          </span>
          <div className={`min-w-0 space-y-1 ${main ? '' : 'self-center'}`}>
            <Heading
              {...(main ? { ref: heading, tabIndex: -1, 'data-testid': 'guided-heading' } : {})}
              id={`guided-q-${key}`}
              className={`font-semibold break-words outline-none ${main ? 'text-xl' : 'text-base'}`}
            >
              {labelOf(key)}
              {field.is_required && (
                <span className="ms-1 text-destructive" aria-hidden>
                  *
                </span>
              )}
            </Heading>
            {field.is_required && <span className="sr-only">{t('guided.required', 'Required')}</span>}
            {help !== null && help !== '' && <p className="text-sm text-muted-foreground">{help}</p>}
          </div>
        </div>

        {field.field_type === 'checkbox' ? (
          <ChoiceCards
            labelledBy={`guided-q-${key}`}
            multiple={false}
            inRow={!main}
            options={[
              { value: 'true', label: t('field.yes', 'Yes'), icon: 'check' },
              { value: 'false', label: t('review.no', 'No'), icon: 'close' },
            ]}
            selected={value === true ? ['true'] : value === false ? ['false'] : []}
            onChange={(values) => answer(key, values[0] === 'true')}
            onTap={movesOn ? () => setChosen(key) : undefined}
          />
        ) : cards ? (
          <ChoiceCards
            labelledBy={`guided-q-${key}`}
            multiple={multiple}
            inRow={!main && isRowChoice(field)}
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
                ? (Array.isArray(value) ? (value as string[]) : [])
                : typeof value === 'string' && value !== ''
                  ? [value]
                  : []
            }
            onChange={(values) => answer(key, multiple ? values : (values[0] ?? ''))}
            onTap={movesOn ? () => setChosen(key) : undefined}
          />
        ) : (
          // Every other kind of question draws the control the normal form draws,
          // larger, so typing a date or attaching a file works the same in both.
          <div className="text-base [&_input]:min-h-11">
            <FormField
              field={field}
              value={value}
              preferArabic={preferArabic}
              references={references}
              upload={upload}
              knownFiles={knownFiles}
              fileRules={files.rules}
              problem={files.queue.waiting(key) === 0 ? errors[key] : undefined}
              filesElsewhere={filesElsewhere(fields, answers, knownFiles, key)}
              labelShown={false}
              onChange={(given) => answer(key, given)}
            />
          </div>
        )}

        {marks[key] === 'filled' && (
          <SuggestedNote
            label={labelOf(key)}
            onClear={() => {
              answer(key, clearedAnswer(field));
              requestAnimationFrame(() => focusQuestion(key));
            }}
          />
        )}
        {suggestions?.[key] !== undefined && suggestions[key].quick.length > 0 && (
          <QuickAnswers
            field={field}
            label={labelOf(key)}
            quick={suggestions[key].quick}
            answers={answers}
            today={today}
            language={language}
            // Put in the language the question is asked in, whatever the page around it is in.
            textLanguage={localizedTextLanguage(field.label, language) ?? language}
            onAnswer={(given) => answer(key, given)}
          />
        )}
        {errors[key] !== undefined && (field.field_type !== 'file' || upload === undefined) && (
          <p className="text-sm text-destructive" role="alert">
            {errors[key]}
          </p>
        )}
        {main && movesOn && (cards || field.field_type === 'checkbox') && (
          <p className="text-sm text-muted-foreground">{t('guided.movesOn', 'Tap an answer to go on.')}</p>
        )}
      </div>
    );
  }

  function reviewRow(field: FillableField) {
    return (
      <div key={field.field_key} className="flex items-start justify-between gap-3 rounded-xl border border-border/60 bg-card p-3 shadow-2xs">
        <div className="min-w-0">
          <dt className="text-sm text-muted-foreground">{labelOf(field.field_key)}</dt>
          <dd data-private="" className="text-sm break-words">
            <ReviewAnswer field={field} value={answers[field.field_key]} preferArabic={preferArabic} references={references} knownFiles={knownFiles} />
          </dd>
        </div>
        <Button
          type="button"
          variant="ghost"
          size="sm"
          aria-label={`${t('review.change', 'Change')} ${labelOf(field.field_key)}`}
          onClick={() => {
            setChecking(new Set(askedKeys));
            show(field.field_key);
          }}
        >
          {t('review.change', 'Change')}
        </Button>
      </div>
    );
  }

  const single = screen?.single ?? false;
  // Everything here was suggested, so one tap agrees with the whole screen.
  const looksRight = here.length > 0 && here.every((field) => marks[field.field_key] === 'filled');
  const suggestedLeft = onReview ? asked.filter((field) => marks[field.field_key] === 'filled') : [];
  const title = step === undefined ? '' : sectionTitle(stepAt);
  // The section's introduction, on its first screen, as the normal form shows it.
  const intro = step?.fields[0]?.field_key === firstHere ? localizedText(step?.section.description, language) : '';

  return (
    <form
      noValidate
      className={`flex min-h-[min(36rem,80dvh)] flex-col gap-5 max-sm:min-h-[calc(100dvh-5rem)] ${CLEAR_OF_THE_BARS}`}
      {...fillingMark(leave, true)}
      data-testid="guided-fill"
      onKeyDown={nextBox}
      onSubmit={(event) => {
        event.preventDefault();
        if (onReview) {
          sending.press();
        } else if (Date.now() - movedAt.current > MOVED_ON_GUARD_MS) {
          // A tap on Next just as a choice moved on by itself would skip a question.
          next();
        }
      }}
    >
      {/* Clear of the page's own bar, which stays at the top while the form scrolls. */}
      <div ref={top} className="-mb-5 scroll-mt-(--shell-top,0px)" />
      <FillHeader
        words={
          onReview
            ? t('guided.lastStep', 'Last step: check and send')
            : bySection
              ? t('guided.sectionOf', 'Section {number} of {total}', { number: stepAt + 1, total: steps.length })
              : t('guided.questionOf', 'Question {number} of {total}', { number: index + 1, total: asked.length })
        }
        shortWords={
          onReview
            ? t('step.review', 'Review')
            : bySection
              ? t('step.ofShort', '{number} of {total}', { number: stepAt + 1, total: steps.length })
              : t('step.ofShort', '{number} of {total}', { number: index + 1, total: asked.length })
        }
        at={index}
        total={total}
        progress={bySection ? progress : undefined}
        sections={steps.length > 1 ? [...find.sections, { title: t('step.review', 'Review'), done: false }] : []}
        current={stepAt}
        questions={find.questions}
        onSection={(at) => {
          setChecking(null);
          show(steps[at]?.fields[0]?.field_key ?? null);
        }}
        onQuestion={(key) => {
          setChecking(null);
          show(key, { errors: {} });
        }}
        leave={leave}
        version="guided"
        onSwitch={() => onExit((here.find((field) => isUnanswered(field, answers[field.field_key])) ?? here[0])?.field_key ?? null)}
      />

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
          {suggestedLeft.length > 0 && (
            <section className="space-y-3" aria-labelledby="suggested-left" data-testid="suggested-left">
              <div className="space-y-1">
                <h3 id="suggested-left" className="text-base font-semibold">
                  {t('suggest.reviewTitle', 'Suggested answers to check ({count})', { count: suggestedLeft.length })}
                </h3>
                <p className="text-sm text-muted-foreground">
                  {t('suggest.reviewIntro', 'These were filled in for you and you have not changed them. You are sending them as your own answers.')}
                </p>
              </div>
              <dl className="space-y-3">{suggestedLeft.map(reviewRow)}</dl>
              <h3 className="pt-2 text-base font-semibold">{t('suggest.reviewAll', 'All your answers')}</h3>
            </section>
          )}
          {bySection ? (
            // A hundred answers in one list is too long to check, so each section opens on its own.
            <div className="space-y-3">
              {steps.map((part, at) => {
                const empty = part.fields.filter((field) => isUnanswered(field, answers[field.field_key])).length;

                return (
                  <ReviewSection
                    key={part.section.key ?? `step-${at}`}
                    title={sectionTitle(at) || t('step.untitled', 'Part {number}', { number: at + 1 })}
                    number={at + 1}
                    answered={part.fields.length - empty}
                    empty={empty}
                  >
                    {part.fields.map(reviewRow)}
                  </ReviewSection>
                );
              })}
            </div>
          ) : (
            <dl className="space-y-3">{asked.map(reviewRow)}</dl>
          )}
        </div>
      ) : (
        <div ref={questions} className="flex-1 space-y-5" key={screenAt}>
          {single ? (
            title !== '' && <p className="text-sm font-medium text-muted-foreground">{title}</p>
          ) : (
            <h2 ref={heading} tabIndex={-1} className="text-xl font-semibold outline-none" data-testid="guided-heading">
              {title || t('guided.several', 'A few short questions')}
            </h2>
          )}
          {intro !== '' && <p className="text-sm text-muted-foreground">{intro}</p>}
          {comeBack !== undefined && (long || here.some((field) => field.field_type === 'file')) && (
            <p className="rounded-control bg-muted px-3 py-2 text-sm" data-testid="come-back">
              {comeBack}
            </p>
          )}
          {long && here.some((field) => notApplicableValue(field) !== null) && notApplicableTools}
          <div className={single ? 'space-y-6' : 'space-y-8'}>{here.map((field, at) => question(field, single && at === 0))}</div>
        </div>
      )}

      {formError !== null && (
        <p className="text-sm text-destructive" role="alert">
          {formError}
        </p>
      )}

      {footer !== undefined && <div className="text-sm text-muted-foreground">{footer}</div>}
      {files.queue.waiting() > 0 && <FilesOnTheWay waiting={sending.waiting} />}

      {/* Under the thumb on a phone: Back and Next share the bottom row, above the page's own bar. */}
      <InterfaceDirection className="sticky bottom-(--shell-bottom,0px) z-10 -mx-1 flex gap-3 bg-card/95 px-1 py-3 backdrop-blur-sm">
        <Button type="button" variant="outline" size="lg" className="flex-1" disabled={previousAt < 0} onClick={() => showScreen(previousAt)}>
          <Icon name="chevron-left" size={20} aria-hidden />
          {t('step.back', 'Back')}
        </Button>
        {onReview ? (
          <Button type="submit" size="lg" className="flex-1" disabled={submitting}>
            {submitting ? t('fill.submitting', 'Submitting…') : submitLabel}
          </Button>
        ) : (
          <Button type="submit" size="lg" className="flex-1">
            {checking !== null ? t('guided.done', 'Done') : looksRight ? t('suggest.looksRight', 'Looks right') : t('guided.next', 'Next')}
            <Icon name={checking !== null ? 'check' : 'chevron-right'} size={20} aria-hidden />
          </Button>
        )}
      </InterfaceDirection>
    </form>
  );
}

/** One section on the last screen of a long form: how much of it is answered, and its answers when opened. */
function ReviewSection({
  title,
  number,
  answered,
  empty,
  children,
}: {
  title: string;
  number: number;
  answered: number;
  empty: number;
  children: React.ReactNode;
}) {
  const t = useTranslation('forms');

  return (
    <details className="group rounded-xl border border-border bg-card" data-testid="review-section">
      <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-xl px-3 py-2 outline-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring [&::-webkit-details-marker]:hidden">
        <span className="grid size-10 flex-none place-items-center rounded-xl bg-primary-tint text-sm font-semibold text-primary-tint-foreground" aria-hidden>
          {number}
        </span>
        <span className="min-w-0 flex-1">
          <span className="block text-base font-semibold break-words">{title}</span>
          <span className="block text-sm text-muted-foreground">
            {empty === 0
              ? t('guided.sectionAnswered', '{answered} answered', { answered })
              : t('guided.sectionEmpty', '{answered} answered, {empty} left empty', { answered, empty })}
          </span>
        </span>
        <Icon name="chevron-down" size={20} className="flex-none group-open:rotate-180" aria-hidden />
      </summary>
      <dl className="space-y-3 p-3 pt-1">{children}</dl>
    </details>
  );
}

/**
 * Choices as large cards with an icon: radio buttons for one answer, checkboxes for
 * several. Arrow keys move between them; one tap chooses.
 */
function ChoiceCards({
  labelledBy,
  multiple,
  inRow = false,
  options,
  selected,
  onChange,
  onTap,
}: {
  labelledBy: string;
  multiple: boolean;
  /** One row of short choices, on a screen with other questions. */
  inRow?: boolean;
  options: Array<{ value: string; label: string; icon: IconName | null }>;
  selected: string[];
  onChange: (values: string[]) => void;
  /** A choice was tapped or clicked, not reached with the keyboard or a screen reader. */
  onTap?: () => void;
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
    <div role={multiple ? 'group' : 'radiogroup'} aria-labelledby={labelledBy} className={inRow ? 'grid auto-cols-fr grid-flow-col gap-2' : 'grid gap-3 sm:grid-cols-2'}>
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
            onClick={(event) => {
              choose(option.value);
              if (event.detail > 0) onTap?.();
            }}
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
            className={`${
              inRow
                ? 'flex min-h-14 flex-wrap items-center justify-center gap-x-2 rounded-xl px-2 py-2 text-center'
                : `flex items-center gap-3 rounded-2xl px-4 text-start ${options.length > CARDS_MAX ? 'min-h-14 py-2' : 'min-h-16 py-3'}`
            } border-2 border-input bg-card text-base font-medium outline-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring data-[state=on]:border-primary data-[state=on]:bg-primary-tint data-[state=on]:text-primary-tint-foreground`}
          >
            {!inRow ? (
              <span className="grid size-10 flex-none place-items-center rounded-xl bg-muted text-foreground" aria-hidden>
                {option.icon !== null ? <Icon name={option.icon} size={24} /> : <span className="text-sm">{at + 1}</span>}
              </span>
            ) : (
              option.icon !== null && <Icon name={option.icon} size={20} aria-hidden />
            )}
            <span className={inRow ? 'min-w-0' : 'min-w-0 flex-1'}>{option.label}</span>
            {on && !inRow && <Icon name="check" size={20} aria-hidden />}
          </button>
        );
      })}
    </div>
  );
}
