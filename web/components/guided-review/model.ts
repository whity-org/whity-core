/**
 * What the easy review pages read (WHIT-1858): the same answer the ordinary
 * route page uses, with the parts only these pages need.
 */
import type { FillableField, FormSectionSpec } from '@/components/forms/form-fill';
import type { Answer, ReferenceOption } from '@/components/forms/form-fields';
import type { MyOpinion } from '@/components/documents/route-opinions';
import type { RouteWhere } from '@/components/documents/route-where';
import type { DocumentRoute, RouteRecipient, RouteStep } from '@/components/documents/routing-wire';
import type { components } from '@whity/api-client';

type RouteOpinions = components['schemas']['RouteOpinionsResponse']['data'];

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

export interface GuidedRoute extends DocumentRoute {
  guided?: boolean;
  can_send_back?: boolean;
  steps: (RouteStep & { allow_send_back?: boolean })[];
  /** What is open here for the reader, or for somebody away they decide for. */
  my_item?: { step_id: number; on_behalf_of: string | null } | null;
  finalisation?: { status: 'waiting' | 'done' | 'failed' } | null;
  /** Somebody prints and signs it by hand; the applicant hears of an approval only then (WHIT-1866). */
  certificate?: { approved: boolean; told_at: string | null; told_by: number | null; place: string | null; can_tell: boolean } | null;
  trail: TrailEvent[];
  recipients: RouteRecipient[];
  changes: { seen_version: number | null; current_version: number | null; changes: { key: string; before: unknown; after: unknown }[] };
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

export type LineKind = 'sent' | 'changes' | 'review' | 'opinions' | 'decision' | 'refused' | 'document' | 'told';

export interface LineStep {
  key: string;
  kind: LineKind;
  /** The stage's own name, when it has one. */
  label: string | null;
  people: { id: number; name: string }[];
  more: number;
  state: 'done' | 'now' | 'next';
}

/** Names on one step of the line before it says how many more there are. */
const NAMES = 2;

/**
 * Where the application is, from the route itself: nothing here knows one
 * organisation's stages. One step is "now"; a finished application has none.
 */
export function lineSteps(view: GuidedView, route: GuidedRoute, viewerId: number | null, opinions: RouteOpinions | null, where: RouteWhere | null): LineStep[] {
  const steps = [...route.steps].sort((a, b) => a.position - b.position);
  const decision = steps.find((step) => step.decision);
  const open = route.recipients.filter(forReview);
  const holder = steps.find((step) => open.some((item) => item.step_id === step.id));
  const withAuthor = holder === undefined && route.recipients.some((item) => item.open && item.role === 'author');
  const verdict = holder || withAuthor ? null : (route.trail.findLast((event) => event.step_id === decision?.id && event.verdict !== null)?.verdict ?? null);
  // Sent on to a stage nobody is in: it is there, with no name.
  const sentOn = route.trail.findLast((event) => event.action === 'forwarded')?.step_id;
  const empty = verdict === null && !withAuthor ? steps.find((step) => step.position > (steps.find((one) => one.id === sentOn)?.position ?? 0)) : undefined;
  const at = holder ?? empty;

  const person = (id: number, name?: string) => ({ id, name: name || view.people[String(id)] || '' });
  const some = (people: { id: number; name: string }[]) => {
    const once = [...new Map(people.map((one) => [one.id, one])).values()];
    // The reader sees their own name first.
    once.sort((a, b) => Number(b.id === viewerId) - Number(a.id === viewerId));
    return { people: once.slice(0, NAMES), more: Math.max(0, once.length - NAMES) };
  };
  const author = view.subject.author_profile_id != null ? some([person(view.subject.author_profile_id)]) : some([]);
  const stateOf = (step: RouteStep): LineStep['state'] =>
    withAuthor ? 'next' : at === undefined ? 'done' : step.id === at.id ? 'now' : step.position < at.position ? 'done' : 'next';
  const peopleAt = (step: RouteStep) => {
    const holding = open.filter((item) => item.step_id === step.id).map((item) => person(item.profile_id));
    if (holding.length > 0) return some(holding);
    if (stateOf(step) === 'done') {
      const acted = route.trail.findLast((event) => event.step_id === step.id && ['forwarded', 'acknowledged'].includes(event.action));
      return some(acted?.actor_profile_id != null ? [person(acted.actor_profile_id)] : []);
    }
    const next = where?.next;
    return next != null && next.position === step.position ? some(next.people.map((one) => person(one.profile_id, one.name))) : some([]);
  };

  const line: LineStep[] = [
    { key: 'sent', kind: withAuthor ? 'changes' : 'sent', label: null, ...author, state: withAuthor ? 'now' : 'done' },
  ];
  for (const step of steps) {
    if (step.kind === 'finalise' || step.kind === 'deliver') continue;
    const here: LineStep = { key: `step-${step.id}`, kind: step.decision ? 'decision' : 'review', label: step.label, ...peopleAt(step), state: stateOf(step) };
    // Only those who hold this stage are told who was asked.
    if (step.opinion_role_id == null || opinions === null) {
      line.push(here);
      continue;
    }
    const asked = opinions.opinions.filter((opinion) => opinion.status === 'waiting' || opinion.status === 'answered');
    const waiting = here.state === 'now' && asked.some((opinion) => opinion.status === 'waiting');
    const given: LineStep = {
      key: `opinions-${step.id}`,
      kind: 'opinions',
      label: null,
      ...some(asked.map((opinion) => person(opinion.reviewer.profile_id, opinion.reviewer.name))),
      state: waiting ? 'now' : asked.length > 0 ? 'done' : 'next',
    };
    if (asked.length === 0) line.push(here, ...(here.state === 'done' ? [] : [given]));
    // While they are waited for it is with them; once all have answered they lie behind, so the line never runs backwards.
    else if (waiting) line.push({ ...here, state: 'done' }, given);
    else line.push(given, here);
  }
  if (verdict === 'rejected') return [...line, { key: 'refused', kind: 'refused', label: null, ...author, state: 'now' }];

  const document = steps.find((step) => step.kind === 'finalise');
  // One signed by hand is there once somebody said so.
  const made = route.certificate != null ? route.certificate.told_at !== null : route.finalisation?.status === 'done';
  if (document) line.push({ key: 'document', kind: 'document', label: document.label, people: [], more: 0, state: verdict === null ? 'next' : made ? 'done' : 'now' });
  line.push({ key: 'told', kind: 'told', label: null, ...author, state: verdict === 'approved' && (document === undefined || made) ? 'done' : 'next' });
  return line;
}
