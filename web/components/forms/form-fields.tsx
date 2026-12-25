'use client';

/**
 * The field rendering shared by the two pages a form can be filled on.
 *
 * There are two, and they differ in more than who may open them:
 *
 *   /f/{slug}   — anyone, signed in or not. Prefill CANNOT resolve here (the
 *                 API refuses to, and sends none), so nothing on the page can
 *                 quietly identify the person filling it.
 *   /forms/{id} — a signed-in member filling a published form. Prefill DOES
 *                 resolve, from their own saved details.
 *
 * Keeping the inputs in one place means those two pages can never drift into
 * validating or presenting the same field differently — which, for a form whose
 * answers end up in the same table, would be a difference nobody could see.
 */

import { useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Input } from '@whity/ui/input';
import { Textarea } from '@whity/ui/textarea';
import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import { localizedText } from '@whity/ui/localized-text';
import { UseFileAgain, type AttachedFile } from '@/components/forms/use-file-again';
import type { SignatureAppearance } from '@/components/documents/signature-drawing';
import {
  RepeatingField,
  SeveralFilesField,
  SignatureField,
  humanSize,
  type TableColumn,
  type TableRow,
} from '@/components/forms/form-field-kinds';

/** Radix selects cannot hold an empty value, so "nothing chosen" has its own. */
const NO_CHOICE = '__none__';

/** One Whity select for every single-choice question, so none is a native dropdown. */
function ChoiceSelect({
  id,
  value,
  options,
  onChange,
}: {
  id: string;
  value: string;
  options: Array<{ value: string; label: string }>;
  onChange: (next: string) => void;
}) {
  return (
    <Select value={value === '' ? NO_CHOICE : value} onValueChange={(next) => onChange(next === NO_CHOICE ? '' : next)}>
      <SelectTrigger id={id} className="w-full">
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        <SelectItem value={NO_CHOICE}>—</SelectItem>
        {options.map((option) => (
          <SelectItem key={option.value} value={option.value}>
            {option.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );
}

/** A single choice with this many options or fewer is drawn as buttons, not a dropdown. */
export const CHOICE_BUTTONS_MAX = 3;
/** Past this many characters an option label would crowd the row, so it stays a dropdown. */
const CHOICE_BUTTON_LABEL_MAX = 24;

/**
 * A short single choice (Yes · No · N/A) as one row of buttons: one tap to answer,
 * nothing covering the page. A radio group for assistive technology, and arrow keys
 * move and choose as they do in one. Long checklists are mostly these questions.
 */
function ChoiceButtons({
  id,
  label,
  value,
  options,
  onChange,
}: {
  id: string;
  label: string;
  value: string;
  options: Array<{ value: string; label: string }>;
  onChange: (next: string) => void;
}) {
  const buttons = useRef<(HTMLButtonElement | null)[]>([]);
  const chosen = options.findIndex((option) => option.value === value);
  // The chosen button, or the first, is the one Tab reaches.
  const tabStop = chosen >= 0 ? chosen : 0;

  function move(from: number, step: number) {
    const to = (from + step + options.length) % options.length;
    buttons.current[to]?.focus();
    onChange(options[to].value);
  }

  return (
    // The id is on the group, not a button: a label pointing at a button would choose
    // that option whenever somebody clicked the question's text.
    <div id={id} role="radiogroup" aria-label={label} className="flex flex-wrap gap-2">
      {options.map((option, index) => {
        const on = index === chosen;

        return (
          <button
            key={option.value}
            ref={(element) => {
              buttons.current[index] = element;
            }}
            type="button"
            role="radio"
            aria-checked={on}
            tabIndex={index === tabStop ? 0 : -1}
            data-state={on ? 'on' : 'off'}
            onClick={() => onChange(option.value)}
            onKeyDown={(event) => {
              const forward = event.key === 'ArrowRight' || event.key === 'ArrowDown';
              const back = event.key === 'ArrowLeft' || event.key === 'ArrowUp';
              if (!forward && !back) return;
              event.preventDefault();
              const rtl = getComputedStyle(event.currentTarget).direction === 'rtl';
              const horizontal = event.key === 'ArrowRight' || event.key === 'ArrowLeft';
              move(index, (forward ? 1 : -1) * (rtl && horizontal ? -1 : 1));
            }}
            className="inline-flex h-10 min-w-20 items-center justify-center rounded-control border border-input bg-card px-4 text-sm font-medium text-foreground outline-none select-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring data-[state=on]:border-primary data-[state=on]:bg-primary-tint data-[state=on]:text-primary-tint-foreground"
          >
            {option.label}
          </button>
        );
      })}
    </div>
  );
}

/** Whether a single choice is short enough to draw as {@link ChoiceButtons}. */
export function drawsAsButtons(options: Array<{ label: string }>): boolean {
  return (
    options.length > 0 &&
    options.length <= CHOICE_BUTTONS_MAX &&
    options.every((option) => option.label.length <= CHOICE_BUTTON_LABEL_MAX)
  );
}

/** What was typed decides its direction, so a phone number on an Arabic page isn't shown back to front. */
function typedDirection(value: unknown): 'auto' | undefined {
  return typeof value === 'string' && value !== '' ? 'auto' : undefined;
}

export interface LocalizedText {
  ar?: string;
  en?: string;
  [key: string]: string | undefined;
}

export interface FormFieldSpec {
  field_key: string;
  field_type: string;
  label: LocalizedText | string | null;
  help_text: string | null;
  /** The help text in each language; `help_text` is one of these for older clients. */
  help_text_i18n?: LocalizedText | [] | null;
  is_required: boolean;
  options: Array<{ value?: string; label?: LocalizedText | string } | string>;
  multi_valued: boolean;
  position: number;
  /** Constraints on the answer. `ou_type` narrows which KIND of unit an `ou_ref` accepts. */
  validation?: {
    ou_type?: string;
    /** How many files a `file` question takes. Above 1 the answer is a list. */
    maxFiles?: number;
    /** A `repeating` question's columns and row limit. */
    columns?: TableColumn[];
    maxRows?: number;
  } | null;
}

/** A signature's answer: the typed name and, when drawn, the strokes (design 3.4, FP.7). */
export type Answer = string | string[] | boolean | TableRow[] | { name: string; drawing?: SignatureAppearance };

function optionValue(option: FormFieldSpec['options'][number]): string {
  return typeof option === 'string' ? option : String(option.value ?? '');
}

/**
 * An option's label is a LOCALIZED object, not a string — the server normalises
 * `{"value":"Q1","label":"Q1"}` into `{"value":"Q1","label":{"en":"Q1"}}`, so
 * stringifying it renders "[object Object]" in the dropdown. Falls back to the
 * value, which is always a plain string.
 */
function optionLabel(option: FormFieldSpec['options'][number], preferArabic: boolean): string {
  if (typeof option === 'string') return option;

  return localizedText(option.label, preferArabic ? 'ar' : 'en') || String(option.value ?? '');
}

export interface ReferenceOption {
  value: string;
  label: string;
  /** The option's own kind, so a field can accept only some of them. */
  type?: string | null;
}

/**
 * What the server hands back for one uploaded file.
 *
 * `reference` is what the `file` ANSWER carries — the same string the field
 * would have held if somebody had typed it, which is why no type change was
 * needed on `Answer`. Everything else is for showing the person what was
 * received: they attached a file and are entitled to see that the server agrees
 * about which one.
 */
export interface UploadedFileRef {
  reference: string;
  filename: string | null;
  content_type: string;
  byte_size: number;
  checksum_sha256: string;
}

/**
 * Uploads one file and resolves with the reference to answer with.
 *
 * Supplied BY THE PAGE, not by this component, for the same reason `references`
 * is: the two pages post to different endpoints — `/forms/{id}/uploads` and
 * `/public/forms/{slug}/uploads` — and which one a reader may use is a question
 * about the reader. A component that picked its own endpoint would have to know
 * whether it was being rendered publicly, which is exactly the thing it must not
 * decide.
 *
 * It REJECTS with an Error whose message is the server's own sentence ("That
 * file is too large — the limit is 10 MB."), because the server is the only
 * party that knows the limits and it already writes them for a person.
 */
export type FileUploader = (file: File) => Promise<UploadedFileRef>;

/** What is known about files already attached, by reference: a draft's, or this visit's. */
export type KnownFiles = Partial<Record<string, { filename: string | null; byte_size: number }>>;

/**
 * The kinds the server accepts, as an `accept` attribute.
 *
 * A HINT, not a rule. The server decides from the file's LEADING BYTES and will
 * refuse a renamed `.pdf` this list would have let through — so nothing here is
 * load-bearing, and it is worth having only because a file picker that offers
 * the whole disk makes people choose a file that is then rejected.
 */
export const ACCEPTED_FILE_TYPES =
  'application/pdf,image/png,image/jpeg,.docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document';

/** Mirrors the server's ceiling, for a form that sets no limit of its own. */
const ROWS_MAX = 200;

/** The file already on a submission somebody is changing, which stays unless they replace it. */
function KeptFile({ onReplace }: { onReplace: () => void }) {
  const t = useTranslation('forms');

  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
      <span className="inline-flex items-center gap-1.5 text-sm">
        <Icon name="check" size={16} className="text-primary" aria-hidden />
        {t('field.fileKept', 'Attached earlier. It stays as it is.')}
      </span>
      <Button type="button" variant="outline" size="sm" onClick={onReplace}>
        {t('field.fileReplace', 'Attach another instead')}
      </Button>
    </div>
  );
}

/**
 * A `file` field: a file input that UPLOADS, then holds the reference it got
 * back.
 *
 * A separate component rather than a branch inside {@link FormField} because it
 * is the only field kind with state of its own — in flight, failed, attached —
 * and hooks may not be called conditionally. Keeping them here means the other
 * nine kinds pay nothing for this one.
 *
 * THE ANSWER IS THE REFERENCE, NEVER THE FILE. A file input cannot be given a
 * value programmatically, so re-rendering the page would otherwise lose the
 * attachment silently. What is remembered is the server's reference, which is
 * what the submission actually carries — and the file's name is shown beside it
 * so the person can see that something IS attached rather than inferring it from
 * an input that looks empty.
 *
 * A FAILED UPLOAD CLEARS THE ANSWER. Leaving the previous reference in place
 * after a failed replacement would submit the OLD file while showing an error
 * about the new one — the "renders one thing, does another" failure. Clearing it
 * makes a required field refuse, which is the honest outcome.
 */
function FileField({
  id,
  required,
  value,
  upload,
  known,
  onChange,
}: {
  id: string;
  required: boolean;
  value: string | undefined;
  upload: FileUploader | undefined;
  known?: KnownFiles;
  onChange: (value: Answer) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [attached, setAttached] = useState<{ reference: string; name: string; size: number } | null>(null);
  const input = useRef<HTMLInputElement>(null);
  const t = useTranslation('forms');

  if (upload === undefined) {
    // No uploader means this surface cannot accept files. Say so rather than
    // drawing an input that would do nothing — a control that silently fails is
    // worse than an absent one.
    return (
      <p className="text-sm text-muted-foreground" role="note">
        {t('field.noFiles', 'Files cannot be attached here.')}
      </p>
    );
  }

  // This visit's upload, or one a draft brought back (WHIT-1684). A file that is
  // attached always says so, even when its name isn't known here.
  const file =
    attached !== null && (value === undefined || value === attached.reference)
      ? attached
      : value !== undefined && known?.[value] !== undefined
        ? { name: known[value]?.filename ?? '', size: known[value]?.byte_size ?? 0 }
        : null;
  const holds = !busy && (file !== null || value !== undefined);

  return (
    <div className="space-y-1.5">
      {/* Out of sight while a file is attached: the browser writes "No file chosen" in it
          then, and people attached the same file again (WHIT-1941). */}
      <input
        ref={input}
        id={id}
        type="file"
        accept={ACCEPTED_FILE_TYPES}
        // `required` is passed through for assistive technology; both fill pages
        // set `noValidate`, and the browser could not see the attachment anyway
        // — the input's own value is cleared as soon as a file is picked.
        required={required && value === undefined}
        disabled={busy}
        tabIndex={holds ? -1 : undefined}
        className={
          holds
            ? 'sr-only'
            : 'block w-full text-sm file:me-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium hover:file:bg-secondary/80'
        }
        onChange={(e) => {
          const picked = e.target.files?.[0];
          if (picked === undefined) return;
          // Cleared so the same file can be tried again after a failure.
          e.target.value = '';

          setBusy(true);
          setError(null);
          void upload(picked)
            .then((stored) => {
              setAttached({ reference: stored.reference, name: stored.filename ?? picked.name, size: stored.byte_size });
              onChange(stored.reference);
            })
            .catch((cause: unknown) => {
              setAttached(null);
              // The answer is cleared, not left pointing at whatever was
              // attached before — see the component docblock.
              onChange('');
              setError(
                cause instanceof Error
                  ? cause.message
                  : t('field.uploadFailed', 'That file could not be uploaded. Please try again.')
              );
            })
            .finally(() => setBusy(false));
        }}
      />

      {busy && (
        <p className="text-sm text-muted-foreground" role="status">
          {t('field.uploading', 'Uploading…')}
        </p>
      )}

      {holds && (
        <div className="space-y-2">
          <p className="flex items-start gap-1.5 text-sm" role="status">
            <Icon name="check" size={16} className="mt-0.5 shrink-0 text-primary" aria-hidden />
            <span className="min-w-0 break-words" data-testid={`${id}-attached`}>
              {file !== null && file.name !== ''
                ? t('field.attached', 'Attached: {name} ({size})', { name: file.name, size: humanSize(file.size) })
                : t('review.attached', 'Attached')}
            </span>
          </p>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="outline" size="sm" onClick={() => input.current?.click()}>
              {t('field.fileReplace', 'Attach another instead')}
            </Button>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => {
                setAttached(null);
                onChange('');
                input.current?.focus();
              }}
            >
              {t('field.remove', 'Remove')}
            </Button>
          </div>
        </div>
      )}

      {error !== null && (
        <p className="text-xs text-destructive" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

export function FormField({
  field,
  value,
  preferArabic,
  onChange,
  references,
  upload,
  knownFiles,
  filesElsewhere = [],
  labelShown = true,
}: {
  field: FormFieldSpec;
  value: Answer | undefined;
  preferArabic: boolean;
  onChange: (value: Answer) => void;
  /**
   * Choices for reference fields (`ou_ref`, `profile_ref`), keyed by field type.
   * Supplied by the page, because only the page knows whether the reader is
   * entitled to see the list at all — the PUBLIC page never supplies any, and
   * the API strips reference fields from a public form for the same reason: a
   * picker of real units or real people is a directory, handed to a stranger.
   */
  references?: Partial<Record<string, ReferenceOption[]>>;
  /**
   * How a `file` field uploads. Supplied by the page for the same reason
   * `references` is — the two fill pages post to different endpoints — and
   * OMITTED means this surface cannot take files, which the field says out loud
   * rather than drawing an input that would do nothing.
   *
   * Both pages supply one. A `file` field is served publicly as well as
   * internally: unlike the person and unit pickers beside it, a file input reads
   * nothing about the organisation, so it is not the oracle they are.
   */
  upload?: FileUploader;
  /** Names and sizes of files already attached, so a draft's files show what they are. */
  knownFiles?: KnownFiles;
  /** Files on the form's other questions, offered while this one has none. */
  filesElsewhere?: AttachedFile[];
  /** False when the page already shows the question and its help; the label is then only read out. */
  labelShown?: boolean;
}) {
  const t = useTranslation('forms');
  const label = localizedText(field.label, preferArabic ? 'ar' : 'en') || field.field_key;
  // Empty translations come back from the server as `{}`, or `[]` from an older one.
  const translatedHelp = Array.isArray(field.help_text_i18n) ? null : field.help_text_i18n;
  const help = localizedText(translatedHelp, preferArabic ? 'ar' : 'en') || field.help_text;
  const id = `field-${field.field_key}`;
  const multiple = field.field_type === 'multiselect' || field.multi_valued;

  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className={labelShown ? 'text-sm font-medium' : 'sr-only'}>
        {label}
        {field.is_required && (
          <span className="ms-1 text-destructive" aria-hidden>
            *
          </span>
        )}
      </label>

      {labelShown && help !== null && help !== '' && <p className="text-xs text-muted-foreground">{help}</p>}

      {field.field_type === 'repeating' ? (
        <RepeatingField
          value={Array.isArray(value) ? (value as TableRow[]) : []}
          maxRows={field.validation?.maxRows ?? ROWS_MAX}
          onChange={onChange}
          renderCell={(row, onCell, rowIndex) =>
            (field.validation?.columns ?? []).map((column) => (
              <FormField
                key={column.key}
                field={{
                  field_key: `${field.field_key}-${rowIndex}-${column.key}`,
                  field_type: column.type,
                  label: column.label,
                  help_text: null,
                  is_required: column.required === true,
                  options: column.options ?? [],
                  multi_valued: false,
                  position: 0,
                }}
                value={row[column.key]}
                preferArabic={preferArabic}
                onChange={(cell) => onCell({ ...row, [column.key]: cell })}
                // WHIT-1162: a person column draws the same picker as a person question.
                references={references}
              />
            ))
          }
        />
      ) : field.field_type === 'signature' ? (
        <SignatureField
          id={id}
          required={field.is_required}
          value={typeof value === 'object' && value !== null && 'name' in value ? value.name : ''}
          drawing={typeof value === 'object' && value !== null && 'drawing' in value ? (value.drawing as SignatureAppearance | null) : null}
          onChange={(name, drawing) => onChange(drawing !== null && drawing.strokes.length > 0 ? { name, drawing } : { name })}
        />
      ) : field.field_type === 'file' && value === true && upload !== undefined ? (
        // Already on the submission they are changing (WHIT-920).
        <KeptFile onReplace={() => onChange('')} />
      ) : field.field_type === 'file' && (field.validation?.maxFiles ?? 1) > 1 ? (
        <SeveralFilesField
          id={id}
          accept={ACCEPTED_FILE_TYPES}
          max={field.validation?.maxFiles ?? 1}
          value={Array.isArray(value) ? (value as string[]) : []}
          upload={upload}
          known={knownFiles}
          onChange={onChange}
        />
      ) : field.field_type === 'file' ? (
        // AN UPLOAD, not a text box. Before this branch existed a `file` field
        // fell through to the `<Input type="text">` at the bottom, so the form
        // asked somebody to "upload your paper" and gave them a place to type a
        // storage key they had no way to obtain.
        <FileField
          id={id}
          required={field.is_required}
          value={typeof value === 'string' && value !== '' ? value : undefined}
          upload={upload}
          known={knownFiles}
          onChange={onChange}
        />
      ) : field.field_type === 'textarea' ? (
        <Textarea
          id={id}
          rows={4}
          required={field.is_required}
          dir={typedDirection(value)}
          value={typeof value === 'string' ? value : ''}
          onChange={(e) => onChange(e.target.value)}
        />
      ) : field.field_type === 'checkbox' ? (
        <div className="flex items-center gap-2">
          <Checkbox
            id={id}
            checked={value === true}
            onCheckedChange={(checked) => onChange(checked === true)}
          />
          <span className="text-sm text-muted-foreground">{t('field.yes', 'Yes')}</span>
        </div>
      ) : multiple ? (
        // CHECKBOXES, not a multiple-choice dropdown. A native multi-select is a list
        // box you operate by ctrl-clicking: on a phone it is barely usable, and
        // on a desktop most people never discover that more than one choice was
        // possible — they pick one and move on, and the form quietly collects a
        // single answer to a question that asked for several.
        <div className="space-y-2 rounded-xl border border-border/60 bg-card p-3 shadow-2xs">
          {field.options.map((option, index) => {
            const optValue = optionValue(option);
            const selected = Array.isArray(value) ? (value as string[]) : [];
            const checked = selected.includes(optValue);
            const optId = `${id}-${index}`;

            return (
              <div key={index} className="flex items-center gap-2">
                <Checkbox
                  id={optId}
                  checked={checked}
                  onCheckedChange={(next) => {
                    // Rebuilt from the declared order rather than by appending,
                    // so what is stored reads the way the form reads.
                    const wanted = new Set(selected);
                    if (next === true) {
                      wanted.add(optValue);
                    } else {
                      wanted.delete(optValue);
                    }
                    onChange(
                      field.options.map(optionValue).filter((v) => wanted.has(v))
                    );
                  }}
                />
                <label htmlFor={optId} className="text-sm">
                  {optionLabel(option, preferArabic)}
                </label>
              </div>
            );
          })}
        </div>
      ) : field.field_type === 'ou_ref' || field.field_type === 'profile_ref' ? (
        // A REFERENCE, so the stored value is an id rather than whatever the
        // person typed. Free text here produced "Civil Eng.", "civil", and
        // "Dept of Civil Engineering" for one department, none of which a
        // report can group by.
        <ChoiceSelect
          id={id}
          // A saved answer comes back from the server as a number.
          value={typeof value === 'string' || typeof value === 'number' ? String(value) : ''}
          onChange={onChange}
          options={(references?.[field.field_type] ?? [])
            // A department picker offers departments. Filtering here rather
            // than at the fetch keeps ONE list serving every reference field on
            // the form; a field that names no type still sees everything.
            .filter((option) => {
              const wanted = field.validation?.ou_type;

              return wanted === undefined || wanted === null || option.type === wanted;
            })
            .map((option) => ({ value: option.value, label: option.label }))}
        />
      ) : field.field_type === 'select' ? (
        (() => {
          const choices = field.options.map((option) => ({
            value: optionValue(option),
            label: optionLabel(option, preferArabic),
          }));

          return drawsAsButtons(choices) ? (
            <ChoiceButtons id={id} label={label} value={typeof value === 'string' ? value : ''} onChange={onChange} options={choices} />
          ) : (
            <ChoiceSelect id={id} value={typeof value === 'string' ? value : ''} onChange={onChange} options={choices} />
          );
        })()
      ) : field.field_type === 'date' ? (
        // A PLAIN native date input, not the shared one.
        //
        // `Input type="date"` swaps in a DatePicker that reports its choice by
        // writing to an internal ref and dispatching a native event. That is a
        // lot of moving parts between a person picking a date and this form
        // holding it, and when one of them does not connect the failure is
        // silent in the worst way: the field looks filled, submits empty, and
        // the server says the date is required.
        //
        // A form that somebody outside the organisation may be filling in is
        // the wrong place to depend on that. The browser's own control is
        // plain, works on every device, and hands the value straight back.
        <input
          id={id}
          type="date"
          required={field.is_required}
          className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          value={typeof value === 'string' ? value : ''}
          onChange={(e) => onChange(e.target.value)}
        />
      ) : (
        <Input
          id={id}
          type={field.field_type === 'number' ? 'number' : 'text'}
          // Not `required`: Input draws its own star for that, and the label above
          // already has one.
          aria-required={field.is_required}
          dir={typedDirection(value)}
          value={typeof value === 'string' ? value : ''}
          onChange={(e) => onChange(e.target.value)}
        />
      )}
      {field.field_type === 'file' && upload !== undefined && (value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) && (
        <UseFileAgain
          files={filesElsewhere}
          label={label}
          onUse={(reference) => onChange((field.validation?.maxFiles ?? 1) > 1 ? [reference] : reference)}
        />
      )}
    </div>
  );
}
