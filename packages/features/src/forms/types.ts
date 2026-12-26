/**
 * The shapes the forms API returns and the builder edits. Only what the screens
 * read is typed; the server owns the rest.
 */

import type { Transport } from "../record"

export type { Transport }

/** `{ en, ar }` and any other language a workspace offers. */
export type LocalizedMap = Record<string, string | undefined>

export type FormStatus = "draft" | "published" | "archived"

export interface FormSectionDef {
  key: string
  title: LocalizedMap
  description: LocalizedMap
}

export interface FormRow {
  id: number
  form_key: string
  name: LocalizedMap | null
  description: string | null
  description_i18n: LocalizedMap | []
  submit_label: LocalizedMap | null
  reference_format: string | null
  /** WHIT-1017: when the reference is given. Absent on an older server, which meant on submit. */
  reference_assign?: "submit" | "approval"
  sections: FormSectionDef[]
  status: FormStatus
  version: number
  route_template_id: number | null
  created_at: string
  updated_at: string
  public_enabled: boolean
  public_slug: string | null
  /** WHIT-1618: the short end of the address; absent from an older server. */
  public_alias?: string | null
  public_url: string | null
  public_opens_at: string | null
  public_closes_at: string | null
  /** Present once the server offers the switch (WHIT-859). */
  open_to_members?: boolean
  /** WHIT-920: the public link asks visitors to sign in first. */
  public_requires_sign_in?: boolean
  /** WHIT-921: the "Final document template" a route's final document stage uses when it names none. */
  final_template_id?: number | null
  /** WHIT-921: whether the person who sent it can open its final document. */
  final_document_to_applicant?: boolean
  /** WHIT-1713: email the person who sent it the note and a link when it is sent back. Absent from an older server. */
  sent_back_email?: boolean
  /** WHIT-1970: how many working days an answer usually takes; null says nothing. Absent from an older server. */
  usual_answer_days?: number | null
  /** WHIT-1762: reminders to people who started it and did not send it. Absent from an older server. */
  draft_reminders?: boolean
  /** WHIT-1713: the workspace's own words in the approval email; null keeps the standard sentence. */
  approved_email?: LocalizedMap | null
  /** Questions a person chose to keep out of that document. */
  document_left_out?: string[]
  submission_count?: number
  /** The heading the person filling it in reads; null shows the name (WHIT-944). */
  title?: LocalizedMap | null
  banner?: FormBannerValue | null
  /** WHIT-1707: the guided way on this form; null follows the workspace. Absent from an older server. */
  guided_fill?: GuidedFillMode | null
  /** In a test, how many of every 100 people start in the guided way. */
  guided_share?: number
}

export type GuidedFillMode = "off" | "offered" | "test"

/** One version's side of a test of the guided way (WHIT-1707). */
export interface GuidedVersionResults {
  opened: number
  started: number
  finished: number
  finished_share?: number | null
  median_active_seconds?: number | null
  median_elapsed_seconds?: number | null
  switched: number
  switched_share?: number | null
  finished_in_other: number
  stopped: number
  stopped_most_at?: { step: number; review: boolean; title?: LocalizedMap | null; people: number } | null
  /** WHIT-1710: suggested answers kept and changed in the finished forms; null when none had any. */
  suggestions?: { forms: number; kept: number; changed: number; kept_each: number; changed_each: number } | null
}

export interface GuidedTestResults {
  mode: GuidedFillMode
  share: number
  since?: string | null
  normal: GuidedVersionResults
  guided: GuidedVersionResults
  not_counted: { already_started: number; staff: number }
  enough: number
  conclusion: "too_few" | "no_clear_difference" | "guided_faster" | "normal_faster"
}

/**
 * The picture at the top of a form: a pattern drawn from the brand colour, or an
 * uploaded image. A PATCH sends `{ kind: "image" }` back to keep the uploaded one.
 */
export type FormBannerValue =
  | { kind: "pattern"; style: string; seed: number }
  | { kind: "image"; image_url?: string }

export type FieldKind =
  | "text"
  | "textarea"
  | "number"
  | "date"
  | "select"
  | "multiselect"
  | "checkbox"
  | "file"
  | "profile_ref"
  | "ou_ref"
  | "repeating"
  | "signature"

export interface FieldOption {
  value: string
  label: LocalizedMap
  /** The icon the guided way shows on this choice (WHIT-1688); one of GUIDED_OPTION_ICONS. */
  icon?: string
}

export interface FieldColumn {
  key: string
  type: string
  label: LocalizedMap
  required?: boolean
  options?: FieldOption[]
}

export interface FieldValidation {
  min?: number
  max?: number
  maxLength?: number
  /** Design 3.4 (FP.8): a limit in words, printed as "142 of 300 words". */
  maxWords?: number
  pattern?: string
  maxFiles?: number
  ou_type?: string
  columns?: FieldColumn[]
  minRows?: number
  maxRows?: number
}

type ConditionValue = string | number | boolean

/**
 * "Show this question only if ...": exactly one operator besides `field`.
 * `notEquals` waits for an answer, like `equals`; `answered` asks once the
 * controller holds any answer (a checkbox once it is ticked).
 */
export type FieldCondition =
  | { field: string; equals: ConditionValue; notEquals?: undefined; in?: undefined; answered?: undefined }
  | { field: string; notEquals: ConditionValue; equals?: undefined; in?: undefined; answered?: undefined }
  | { field: string; in: string[]; equals?: undefined; notEquals?: undefined; answered?: undefined }
  | { field: string; answered: true; equals?: undefined; notEquals?: undefined; in?: undefined }

/** How the builder offers a rule: `in` is edited as `equals` on its first value. */
export type ConditionOperator = "equals" | "notEquals" | "answered"

export type FieldAudience = "applicant" | "staff"

/** One question, as the builder holds it. `id` is absent until saved. */
export interface FieldDraft {
  id?: number
  field_key: string
  field_type: FieldKind
  label: LocalizedMap
  help_text_i18n: LocalizedMap | []
  is_required: boolean
  options: FieldOption[]
  validation: FieldValidation | []
  prefill_source: string | null
  section_key: string | null
  visible_when: FieldCondition | null
  audience: FieldAudience
  /** WHIT-1710: suggested and quick answers in the guided way. Absent from an older server. */
  suggestions?: FieldSuggestions | null
}

/** A date some time after `from`: "today", or the key of another date question. */
export interface SuggestedDateDef {
  from: string
  years?: number
  months?: number
  days?: number
}

/** One suggestion, with exactly one source, and what must hold for it to apply. */
export interface SuggestionRuleDef {
  when?: FieldCondition[]
  value?: string | number | string[]
  date?: SuggestedDateDef
  account?: string
  answer?: string
  last_submission?: true
}

export interface QuickAnswerDef {
  label?: LocalizedMap
  text?: LocalizedMap
  date?: SuggestedDateDef
}

export interface FieldSuggestions {
  suggest?: SuggestionRuleDef[]
  quick?: QuickAnswerDef[]
  own_answer?: true
}

export interface FieldVocabulary {
  field_types: string[]
}

export interface SubmissionRow {
  id: number
  form_id: number
  form_version: number
  submitted_by_profile_id: number | null
  /** The person's name, as the server resolves it. */
  submitted_by_name?: string | null
  document_id: number | null
  reference: string | null
  data: Record<string, unknown> | []
  submitted_at: string
  state?: string
  current_step?: string | null
  /** In the person's own list: it opens on the easy page (WHIT-1867). */
  easy?: boolean
  /** In the office's list: it has waited longer than is usual (WHIT-1970). */
  late?: boolean
  form_key?: string
  form_name?: LocalizedMap | null
}

/** `POST /api/v1/forms/{id}/route-moves` (WHIT-1714): one response, and where it goes. */
export interface RouteMoveItem {
  submission_id: number
  reference: string | null
  from: string | null
  from_step: string | null
  to_step: string | null
  people: number
  waits_for_sender: boolean
  can_move: boolean
  reason: string | null
  message: string | null
}

export interface RouteMoveResult {
  applied: boolean
  route_template_id: number
  items: RouteMoveItem[]
  /** Open responses past the first 100. */
  left: number
}

/** `GET /api/v1/me/form-drafts`: what somebody started and has not sent. */
export interface FormDraftRow {
  form_id: number
  form_name: LocalizedMap | null
  /** The step they were on, counted from 0. */
  step: number | null
  updated_at: string
}

/** A file somebody attached. Download it from the submission's `files/{id}` address. */
export interface SubmissionFile {
  id: number
  field_key: string
  content_type: string
  byte_size: number
  filename: string | null
}

/** WHIT-920: where the caller's own submission is — stages, outcomes, and the notes written for them. */
export interface SubmissionProgress {
  state: string
  stages: Array<{
    position: number
    /** Null when the route gives the stage no name. */
    label: string | null
    status: "done" | "current" | "waiting" | "sent_back" | "not_approved"
    outcome: "approved" | "rejected" | null
    /** WHIT-921: the stage that makes the final document. */
    kind?: "finalise"
    /** WHIT-1873: when it came to this stage, or when a finished one was dealt with. */
    since?: string | null
    /** Only when the workspace shows who reviewed it. */
    reviewers?: string[]
  }>
  notes: Array<{
    kind: "sent_back" | "not_approved" | "note"
    note: string
    stage: string | null
    stage_position?: number | null
    at: string
    from?: string | null
  }>
  /** WHIT-1970: how many working days the office says an answer usually takes. */
  usual_answer_days?: number | null
  /** The office has had it for longer than that. */
  longer_than_usual?: boolean
  can_resubmit: boolean
  resume_from: "sender" | "start" | null
  shows_reviewers: boolean
  /**
   * WHIT-921: the route's final document, once its final stage is reached.
   * `can_open`: the PDF exists and the form lets the applicant have it.
   * `to_applicant`: the form lets them have it, made yet or not (WHIT-1613);
   * absent from an older server.
   */
  final_document?: { status: "waiting" | "ready" | "failed"; can_open: boolean; to_applicant?: boolean } | null
}

/** WHIT-921: a published document template a form's final document can be made with. */
export interface FinalTemplateOption {
  id: number
  title: string
}

/** A field the template prints that nothing on the form fills. */
export interface DocumentFitNeed {
  path: string
  label: string
  reason: "not_asked" | "staff_only" | "other_record"
  /** The question to add for it, or null when a question can't fill it. */
  field_key: string | null
}

/** How a form and its final document template fit, both ways. */
export interface DocumentFit {
  hidden: false
  template: { id: number; title: string; lang: string; published: boolean }
  filled: number
  needs: DocumentFitNeed[]
  unused: Array<{ field_key: string; label: LocalizedMap; in_draft: boolean; left_out: boolean }>
  can_edit_template: boolean
  route_uses_other_template: boolean
}

export interface SubmissionDetail extends SubmissionRow {
  fields: FieldDraft[]
  files?: SubmissionFile[]
  form_version_now: number | null
  /** On the caller's own submission only (WHIT-920). */
  progress?: SubmissionProgress | null
}

export interface FormsScreenCaps {
  /** `forms:manage`. Without it the screens are read-only. */
  canManage: boolean
}

export type FormsResult<T> = { ok: true; data: T } | { ok: false; status: number; message: string; reason?: string }

export type NotifyType = "success" | "error" | "warning" | "info"

/** What a client hands every forms screen: its transport, its toast and its router. */
export interface FormsScreenEnv {
  transport: Transport
  notify: (message: string, type: NotifyType, action?: { label: string; onClick: () => void }) => void
  navigate: (path: string) => void
}

/** `GET /api/v1/forms/{id}/responses/summary`: counts only, never free text. */
/** WHIT-1762: who started a form and has not sent it, as numbers only. */
export interface UnfinishedSummary {
  total: number
  steps: Array<{ key: string | null; title: LocalizedMap | null; count: number }>
  /** Stopped at the last step, before sending. */
  review: number
  /** How many of them have had no reminder and can get one. */
  can_remind: number
}

/** WHIT-2151: which response a form's Responses start with. */
export type ResponsesOrder = "newest" | "oldest"

export interface ResponsesSummary {
  total: number
  per_week: Array<{ week: string; count: number }>
  routing: { not_routed: number; in_progress: number; completed: number; withdrawn?: number }
  questions: Array<{
    field_key: string
    label: LocalizedMap
    options: Array<{ value: string; label: LocalizedMap | null; count: number }>
  }>
}
