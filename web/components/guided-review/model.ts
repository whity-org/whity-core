/**
 * What the easy review pages read (WHIT-1858): the same answer the ordinary
 * route page uses, with the parts only these pages need.
 */
import type { ChangedFile } from '@/components/documents/changed-files';
import type { FillableField, FormSectionSpec } from '@/components/forms/form-fill';
import type { Answer, ReferenceOption } from '@/components/forms/form-fields';
import type { MyOpinion } from '@/components/documents/route-opinions';
import type { DocumentRoute, RouteRecipient, RouteStep } from '@/components/documents/routing-wire';

export interface GuidedFile {
  id: number;
  field_key: string;
  filename: string | null;
  content_type?: string;
  byte_size?: number;
}

export interface TrailEvent {
  id: number;
  step_id: number | null;
  action: string;
  actor_profile_id: number | null;
  note: string | null;
  verdict: 'approved' | 'rejected' | null;
  occurred_at: string;
}

/** The days the issued document shows instead of the ones the applicant wrote. */
export interface CertificateDates {
  start: { wrote: string; printed: string } | null;
  end: { wrote: string; printed: string } | null;
}

export interface GuidedRoute extends DocumentRoute {
  guided?: boolean;
  can_send_back?: boolean;
  steps: (RouteStep & { allow_send_back?: boolean })[];
  /** What is open here for the reader, or for somebody away they decide for. */
  my_item?: { step_id: number; on_behalf_of: string | null } | null;
  finalisation?: { status: 'waiting' | 'done' | 'failed' } | null;
  /** Somebody prints and signs it by hand; the applicant hears of an approval only then (WHIT-1866). */
  certificate?: { approved: boolean; told_at: string | null; told_by: number | null; place: string | null; can_tell: boolean; dates?: CertificateDates | null } | null;
  trail: TrailEvent[];
  recipients: RouteRecipient[];
  changes: {
    seen_version: number | null;
    /** When that version was sent, once something changed on a form. */
    seen_at?: string;
    current_version: number | null;
    /** `files`: on a file question, what happened to each of them (WHIT-2337). */
    changes: { key: string; before: unknown; after: unknown; files?: ChangedFile[] }[];
  };
}

export interface GuidedForm {
  fields: FillableField[];
  files: GuidedFile[];
  data: Record<string, unknown> | [];
  headline?: string | null;
  references?: Partial<Record<string, ReferenceOption[]>>;
  sections?: FormSectionSpec[];
  hidden?: string[];
}

export interface GuidedView {
  subject: { id: number; title: string | null; names?: Record<string, string>; version?: number | null; author_profile_id?: number | null; can_send_back?: boolean; form?: GuidedForm | null };
  routes: GuidedRoute[];
  people: Record<string, string>;
  my_opinions?: MyOpinion[];
}

/**
 * The route these pages show, or null for the ordinary page: the person holds
 * or held a stage of it.
 */
export function guidedRoute(view: GuidedView, viewerId: number | null): GuidedRoute | null {
  if (view.subject.form == null) return null;
  return (
    view.routes.find(
      (route) =>
        route.guided === true &&
        typeof route.superseded_by_route_id !== 'number' &&
        (route.my_item != null || route.recipients.some((item) => item.profile_id === viewerId && item.role !== 'author')),
    ) ?? null
  );
}

/**
 * The route whose certificate somebody signs now. It opens on these pages even
 * when they were turned off since, or for whoever manages forms: it is the only
 * place where the applicant is told.
 */
export function certificateRoute(view: GuidedView): GuidedRoute | null {
  return view.subject.form == null ? null : (view.routes.find((route) => route.certificate?.approved === true) ?? null);
}

/**
 * The opinion somebody was asked for and gives on these pages (WHIT-1864):
 * first while it is waited for, and after it was sent only when nothing else
 * on the application is theirs.
 */
export function guidedOpinion(view: GuidedView, route: GuidedRoute | null): MyOpinion | null {
  if (view.subject.form == null) return null;
  const mine = (view.my_opinions ?? []).filter((opinion) => opinion.guided === true);
  return mine.find((opinion) => opinion.status === 'waiting') ?? (route === null ? (mine[0] ?? null) : null);
}

export interface ReadingSection {
  /** Null for the questions outside every section. */
  key: string | null;
  title: FormSectionSpec['title'];
  description: FormSectionSpec['description'];
  fields: FillableField[];
}

/** The form's own pages, without the questions that weren't asked. */
export function readingSections(form: GuidedForm): ReadingSection[] {
  const hidden = new Set(form.hidden ?? []);
  const byKey = new Map(form.fields.filter((field) => !hidden.has(field.field_key)).map((field) => [field.field_key, field]));
  const sections = form.sections?.length ? form.sections : [{ key: null, field_keys: form.fields.map((field) => field.field_key) }];
  return sections
    .map((section) => ({
      key: section.key ?? null,
      title: section.title ?? null,
      description: section.description ?? null,
      fields: section.field_keys.flatMap((key) => byKey.get(key) ?? []),
    }))
    .filter((section) => section.fields.length > 0);
}

/** What the server calls a note about one question: this, then the question's key (`RouteOpinions::FIELD`). */
export const FIELD_PART = 'field:';

/** A question's own number, when its words start with one: "3.6 Where…", "1.2a) When…". */
export function numbered(question: string): [number: string, words: string] {
  const found = /^\s*(\d+(?:\.\d+)*\.?[a-z]?)[.):]?\s+(?=\S)/iu.exec(question);
  return found === null || !/[.a-z)]/iu.test(found[0].trim()) ? ['', question] : [found[1].replace(/\.$/, ''), question.slice(found[0].length)];
}

export function answersOf(form: GuidedForm): Record<string, Answer | undefined> {
  return Array.isArray(form.data) ? {} : (form.data as Record<string, Answer | undefined>);
}

const forReview = (item: RouteRecipient) => item.open && item.role !== 'author';

/** The act that brought the open item to the reader: sent, passed on, returned, or sent again with changes. */
export function arrival(route: GuidedRoute): TrailEvent | null {
  const stepId = route.my_item?.step_id;
  const item = route.recipients.find((one) => forReview(one) && one.step_id === stepId);
  return route.trail.find((event) => event.id === item?.created_by_event_id) ?? null;
}

/** What came with it, as its sender last left it: they may change it until somebody works on it. */
export function lastWritten(route: GuidedRoute, came: TrailEvent): TrailEvent {
  return (
    route.trail.findLast((event) => event.action === 'changed' && event.id > came.id && event.step_id === came.step_id && event.actor_profile_id === came.actor_profile_id) ?? came
  );
}

/** Somebody else holding the same stage was first: what they did, which closed the reader's own item. */
export function firstByOther(route: GuidedRoute, viewerId: number | null): TrailEvent | null {
  if (route.my_item != null) return null;
  const mine = route.recipients.findLast((item) => item.profile_id === viewerId && item.role !== 'author');
  const event = route.trail.find((one) => one.id === mine?.closed_by_event_id);
  return event === undefined || event.actor_profile_id === null || event.actor_profile_id === viewerId ? null : event;
}

/** What was last asked of the applicant, for the page that shows the changes. */
export function lastSentBack(route: GuidedRoute): TrailEvent | null {
  return route.trail.findLast((event) => event.action === 'sent_back' && event.note !== null) ?? null;
}

/** The applicant's line: the stages, and nobody in them. */
export type LineKind = 'sent' | 'changes' | 'review' | 'refused' | 'document';

export interface LineStep {
  key: string;
  kind: LineKind;
  /** The stage's own name, when it has one. */
  label: string | null;
  state: 'done' | 'now' | 'next';
}

