'use client';

/**
 * Reviewing a subject that travels on a route without a document (WHIT-920).
 *
 * A form submission no longer raises a document when it is sent: its route
 * travels on the submission, and the finalise step makes the document later. So
 * the person a route reached opens it here rather than in the document library:
 * the answers, what changed since the version they last acted on, the trail,
 * and their own item, which they answer with the same panel a document route
 * uses — plus sending it back to the person who sent it, for changes.
 *
 * Everything comes from `GET /api/v1/routes?subject_type=…&subject_id=…`, which
 * 404s anybody the route never reached.
 */

import { use, useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { usePathname, useSearchParams } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { PageHeader } from '@whity/ui/page-header';
import { DiscussInChat, recordLink } from '@/components/chat/discuss-in-chat';
import { AreaError } from '@whity/ui/page-states';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Textarea } from '@whity/ui/textarea';
import { RecordTimeline, RecordTimelineItem } from '@whity/features/record';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';
import { useDirection } from '@/lib/direction-context';
import { ContentDirection } from '@whity/ui/content-direction';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useToast } from '@/lib/toast-context';
import { MAX_NOTE_LENGTH, RouteActPanel } from '@/components/documents/route-act-panel';
import { ChangedFiles, type ChangedFile } from '@/components/documents/changed-files';
import { handedOnText } from '@/components/documents/route-stuck';
import { RecordedContentCard, RecordedValue, type RecordedContent, type RecordedKind } from '@/components/documents/recorded-content';
import { RouteNewsFor, useChangedSince } from '@/components/documents/route-where';
import { MyOpinions, opinionsBeforeSending, RouteOpinionsPanel, useRouteOpinions, type MyOpinion } from '@/components/documents/route-opinions';
import type { DocumentRoute, RouteRecipient } from '@/components/documents/routing-wire';
import { GivingOpinion, OpinionEnded } from '@/components/guided-review/giving-opinion';
import { GuidedReview } from '@/components/guided-review/guided-review';
import { CertificateNotice } from '@/components/guided-review/certificate';
import { AnswerText } from '@/components/guided-review/reading';
import { certificateRoute, guidedOpinion, guidedRoute, type GuidedForm, type GuidedRoute, type GuidedView } from '@/components/guided-review/model';
import type { Answer } from '@/components/forms/form-fields';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Localized = Record<string, string> | string | null | undefined;

interface SubjectField {
  field_key: string;
  field_type: string;
  label: Localized;
  options?: Array<{ value: string; label: Localized }>;
}

interface TrailEntry {
  id: number;
  action: string;
  actor_profile_id: number | null;
  note: string | null;
  verdict: 'approved' | 'rejected' | null;
  to_author: boolean;
  occurred_at: string;
  /** WHIT-2118: who a `handed_on` entry gave the step to. */
  asked_profile_ids?: number[];
  /** WHIT-2133: whose item was moved, and whether the actor had moved it to themselves. */
  moved_from_profile_ids?: number[];
  took_over?: boolean;
}

/** WHIT-921: what the route's final document stage did — the engine's act, not a person's. */
interface RouteFinalisation {
  status: 'waiting' | 'done' | 'failed';
  reason: string | null;
  subject_version: number | null;
  content_hash: string | null;
  has_pdf: boolean;
  reached_at: string;
  finalised_at: string | null;
  /** Whether the viewer may ask for another try. */
  can_retry?: boolean;
}

interface ChangedValue {
  key: string;
  /** WHIT-2039: on anything but a form, what it is called and how it is written. */
  label?: string;
  kind?: RecordedKind;
  before: unknown;
  after: unknown;
  /** WHIT-2337: on a file question, what happened to each file. */
  files?: ChangedFile[];
}

interface SubjectRoute extends DocumentRoute {
  /** Whether this route can send it back to anybody (absent on an older server). */
  can_send_back?: boolean;
  /** WHIT-921: null until the route reaches its final document stage. */
  finalisation?: RouteFinalisation | null;
  trail: TrailEntry[];
  recipients: RouteRecipient[];
  changes: {
    seen_version: number | null;
    seen_at?: string;
    current_version: number | null;
    changes: ChangedValue[];
  };
}

type Ended = 'cancelled' | 'moved_on';

interface SubjectView {
  subject: {
    type: string;
    id: number;
    title: string | null;
    /** The form's name in each language (absent on an older server, and on other kinds). */
    names?: Record<string, string>;
    document_id: number | null;
    version: number | null;
    can_send_back: boolean;
    form?: {
      fields: SubjectField[];
      files: Array<{ id: number; field_key: string; filename: string | null }>;
      data: Record<string, unknown> | [];
    } | null;
    /** WHIT-2039: what the version recorded, on anything without a form or a document (absent on an older server). */
    content?: RecordedContent | null;
  };
  routes: SubjectRoute[];
  people: Record<string, string>;
  /** WHIT-1712: what the viewer was asked an opinion on, newest first (absent on an older server). */
  my_opinions?: MyOpinion[];
  /** WHIT-1871: how their last request ended, when nobody waits for their opinion any more. */
  opinion_ended?: Ended | null;
}

function text(value: Localized, preferArabic: boolean): string {
  if (value === null || value === undefined) return '';
  if (typeof value === 'string') return value;
  return (preferArabic ? value.ar || value.en : value.en || value.ar) ?? Object.values(value)[0] ?? '';
}

export default function RouteSubjectPage({ params }: { params: Promise<{ type: string; id: string }> }) {
  const { type, id } = use(params);
  const t = useTranslation('documents');
  const { user } = useAuth();
  const { dir } = useDirection();
  const preferArabic = dir === 'rtl';
  const { dateTime } = useDateDisplay();
  const viewerProfileId = user?.id ?? null;
  const search = useSearchParams();
  const whole = search.get('whole') === '1';
  const at = search.get('at');
  const pathname = usePathname() ?? '';

  const [view, setView] = useState<SubjectView | null>(null);
  const [failed, setFailed] = useState<'missing' | 'error' | Ended | null>(null);
  const [version, setVersion] = useState(0);

  const load = useCallback(async () => {
    setFailed(null);
    try {
      // `id` is the URL segment, passed through as given (the spec calls it a number).
      const { data, response, error } = await api.GET('/api/v1/routes', {
        params: { query: { subject_type: type, subject_id: id as unknown as number } },
      });
      if (response.status === 404) {
        setFailed('missing');
        return;
      }
      if (response.status === 410) {
        setFailed((error as { opinion_ended?: Ended } | undefined)?.opinion_ended ?? 'missing');
        return;
      }
      const body = (data ?? null) as { data?: SubjectView } | null;
      if (!response.ok || !body?.data) {
        setFailed('error');
        return;
      }
      setView(body.data);
    } catch {
      setFailed('error');
    }
  }, [id, type]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void load();
  }, [load, version]);

  const nameOf = useCallback(
    (profileId: number | null) =>
      profileId === null
        ? t('record.person.gone', 'An account that no longer exists')
        : view?.people[String(profileId)] || t('record.person.former', 'A former member'),
    [t, view]
  );

  if (failed === 'missing') {
    return (
      <Card>
        <CardHeader>
          <CardTitle>{t('subject.missing.title', 'This could not be found')}</CardTitle>
          <CardDescription>{t('subject.missing.body', 'It does not exist, or it was never sent to you.')}</CardDescription>
        </CardHeader>
      </Card>
    );
  }
  if (failed === 'error') {
    return <AreaError message={t('subject.error', 'This could not be loaded.')} retryLabel={t('subject.retry', 'Try again')} onRetry={() => void load()} />;
  }
  if (failed !== null) {
    return <OpinionEnded how={failed} whole={false} />;
  }
  if (view === null) {
    return <p className="text-sm text-muted-foreground">{t('subject.loading', 'Loading…')}</p>;
  }

  // WHIT-1858: where an administrator turned easy review on, its pages come
  // first for the people of that route. `whole=1` is this page, as it always was.
  const easy = view as unknown as GuidedView;
  const easyRoute = guidedRoute(easy, viewerProfileId) ?? (at === 'paper' || at === 'tell' ? certificateRoute(easy) : null);
  const asked = guidedOpinion(easy, easyRoute);
  if (asked !== null && !whole) {
    return <GivingOpinion view={easy as GuidedView & { subject: { form: GuidedForm } }} opinion={asked} onChanged={() => setVersion((current) => current + 1)} />;
  }
  if (easyRoute !== null && !whole) {
    return (
      <GuidedReview
        view={easy as GuidedView & { subject: { form: GuidedForm } }}
        route={easyRoute}
        viewerId={viewerProfileId}
        version={version}
        onChanged={() => setVersion((current) => current + 1)}
      />
    );
  }

  if (view.opinion_ended && !whole) {
    return <OpinionEnded how={view.opinion_ended} whole />;
  }

  // The form's name in the reader's language, as the easy pages and the Inbox show it.
  const title = localizedText(view.subject.names ?? null, preferArabic ? 'ar' : 'en', 'en', '') || (view.subject.title ?? t('subject.untitled', 'Request'));
  const form = view.subject.form ?? null;
  const answers = form === null || Array.isArray(form.data) ? {} : form.data;
  const fieldByKey = new Map((form?.fields ?? []).map((field) => [field.field_key, field]));
  const labelOf = (key: string) => text(fieldByKey.get(key)?.label, preferArabic) || key;
  // WHIT-1379: the answers read in the form's language and direction, not the interface's.
  const content = contentLanguage((form?.fields ?? []).map((field) => field.label), preferArabic ? 'ar' : 'en');
  // The same words for an answer as on the easy pages, tables and people included (WHIT-2039).
  const answerOf = (key: string, value: unknown) =>
    easy.subject.form != null && fieldByKey.has(key) ? (
      <AnswerText form={easy.subject.form} content={content} fieldKey={key} value={(value ?? undefined) as Answer | undefined} />
    ) : // A question the form no longer has.
    typeof value === 'string' || typeof value === 'number' ? (
      <bdi>{value}</bdi>
    ) : (
      '—'
    );

  // A form's answer is worded by its question; anything else comes worded from the server.
  const changed = (change: ChangedValue, value: unknown) =>
    change.kind === undefined ? answerOf(change.key, value) : typeof value === 'string' ? <RecordedValue kind={change.kind} value={value} /> : '—';
  const changedSince = ({ changes }: SubjectRoute) =>
    changes.changes.length > 0 || (form === null && changes.seen_version !== null && changes.current_version !== null && changes.seen_version < changes.current_version);

  return (
    <div className="space-y-6">
      {(easyRoute !== null || asked !== null) && (
        <Button asChild variant="outline">
          <Link href={pathname}>{t('easyReview.toEasy', 'Back to the easy pages')}</Link>
        </Button>
      )}
      <PageHeader
        title={title}
        description={
          view.subject.type === 'form_submission'
            ? t('subject.formSubmission', 'A form somebody sent. It has no document yet: one is made when its route is finished.')
            : undefined
        }
        action={
          // Somebody only asked for an opinion is not in the chat about it (WHIT-1712).
          view.subject.type === 'form_submission' && !(view.routes.length === 0 && (view.my_opinions ?? []).length > 0) ? (
            <DiscussInChat link={recordLink('form_submission', id, view.subject.title ?? t('subject.untitled', 'Request'))} />
          ) : undefined
        }
      />

      <MyOpinions opinions={view.my_opinions ?? []} onSent={() => setVersion((current) => current + 1)} />

      {form !== null && (
        <Card>
          <CardHeader>
            <CardTitle>{t('subject.answers', 'Answers')}</CardTitle>
            {view.subject.version !== null && (
              <CardDescription>{t('subject.version', 'Version {number}', { number: view.subject.version })}</CardDescription>
            )}
          </CardHeader>
          <CardContent>
            <ContentDirection content={content}>
              <dl className="space-y-4">
                {form.fields.map((field) => {
                  const files = form.files.filter((file) => file.field_key === field.field_key);
                  const routeId = view.routes[0]?.id ?? view.my_opinions?.[0]?.route_id;
                  return (
                    <div key={field.field_key} className="space-y-0.5">
                      <dt className="text-sm font-medium">{labelOf(field.field_key)}</dt>
                      <dd data-private="" className="text-sm text-muted-foreground">
                        {field.field_type === 'file' && files.length > 0 && routeId !== undefined ? (
                          <span className="flex flex-col items-start gap-2 pt-1">
                            {files.map((file) => (
                              <Button key={file.id} asChild variant="outline" className="h-auto min-h-10 max-w-full whitespace-normal break-all text-start">
                                <a href={`/api/v1/routes/${routeId}/files/${file.id}`} download>
                                  {t('subject.download', 'Download {name}', { name: file.filename ?? t('subject.attachedFile', 'attached file') })}
                                </a>
                              </Button>
                            ))}
                          </span>
                        ) : (
                          answerOf(field.field_key, answers[field.field_key])
                        )}
                      </dd>
                    </div>
                  );
                })}
              </dl>
            </ContentDirection>
          </CardContent>
        </Card>
      )}

      {form === null && view.subject.document_id === null && <RecordedContentCard content={view.subject.content ?? null} version={view.subject.version} />}

      {view.routes.map((route) => (
        <Card key={route.id}>
          <CardHeader>
            <CardTitle>{route.title === view.subject.title ? title : route.title}</CardTitle>
            {isMoved(route) && (
              <CardDescription>{t('subject.moved', 'Moved to another route. Nobody works on this one any more, and what happened on it stays here.')}</CardDescription>
            )}
          </CardHeader>
          <CardContent className="space-y-6">
            {changedSince(route) && (
              <section className="space-y-2 rounded-control border border-border p-3" aria-label={t('subject.changes', 'What changed since you last saw it')}>
                <h3 className="text-sm font-medium">
                  {t('subject.changes.title', 'Changed since version {seen}', { seen: route.changes.seen_version ?? 0 })}
                </h3>
                {route.changes.changes.length === 0 && (
                  <p className="text-sm">{t('subject.changes.since', 'What changed can’t be shown here. Read all of it again.')}</p>
                )}
                {route.changes.changes.some((change) => change.files === undefined) && (
                  <ul className="space-y-1 text-sm">
                    {route.changes.changes
                      .filter((change) => change.files === undefined)
                      .map((change) => (
                        <li key={change.key} className="break-words">
                          <span className="font-medium">{change.label ?? labelOf(change.key)}</span>
                          {': '}
                          <span className="text-muted-foreground line-through">{changed(change, change.before)}</span>
                          {' → '}
                          <span>{changed(change, change.after)}</span>
                        </li>
                      ))}
                  </ul>
                )}
                {route.changes.changes.map(
                  (change) =>
                    change.files !== undefined && (
                      <div key={change.key} className="space-y-1 pt-1 text-sm max-sm:text-base">
                        <h4 className="font-medium">{labelOf(change.key)}</h4>
                        <ChangedFiles label={labelOf(change.key)} files={change.files} address={`/api/v1/routes/${route.id}/files`} version={route.changes.seen_version} sentAt={route.changes.seen_at} />
                      </div>
                    )
                )}
              </section>
            )}

            <CertificateNotice route={route as unknown as GuidedRoute} nameOf={nameOf} />

            <RouteWork
              route={route}
              viewerProfileId={viewerProfileId}
              canSendBack={route.can_send_back ?? view.subject.can_send_back}
              version={version}
              onActed={() => setVersion((current) => current + 1)}
            />

            <EnteredValues route={route} preferArabic={preferArabic} nameOf={nameOf} />

            <section className="space-y-2">
              <h3 className="text-sm font-medium">{t('subject.trail', 'What happened')}</h3>
              <RecordTimeline>
                {route.trail.map((entry) => (
                  <RecordTimelineItem
                    key={entry.id}
                    title={
                      <span className="font-sans">
                        {entry.action === 'handed_on'
                          ? handedOnText(t, preferArabic, (entry.asked_profile_ids ?? []).map(nameOf), entry.note !== null, entry.to_author, (entry.moved_from_profile_ids ?? []).map(nameOf))
                          : trailWord(t, entry, view.routes.some((other) => other.superseded_by_route_id === route.id))}
                        {entry.verdict !== null && (
                          <Badge variant={entry.verdict === 'approved' ? 'success' : 'secondary'} className="ms-2">
                            {entry.verdict === 'approved' ? t('subject.approved', 'Approved') : t('subject.rejected', 'Not approved')}
                          </Badge>
                        )}
                      </span>
                    }
                    meta={
                      <>
                        <bdi>{entry.action === 'handed_on' && entry.note === null ? 'Whity' : nameOf(entry.actor_profile_id)}</bdi>
                        {entry.took_over === true && <> · {t('record.trail.tookOver', 'Had moved it to themselves')}</>} · {dateTime(entry.occurred_at) ?? ''}
                      </>
                    }
                    detail={entry.note ?? undefined}
                  />
                ))}
                {/* WHIT-921: the final document, made by Whity and attributed
                    to nobody, because nobody acted at that stage. */}
                {route.finalisation != null && (
                  <RecordTimelineItem
                    key="final-document"
                    title={
                      <span className="font-sans">
                        {route.finalisation.status === 'done'
                          ? t('subject.final.done', 'Final document made')
                          : route.finalisation.status === 'failed'
                            ? t('subject.final.failed', 'The final document could not be made')
                            : t('subject.final.waiting', 'Final document waiting')}
                      </span>
                    }
                    meta={
                      <>
                        <bdi>{t('subject.final.by', '{product}')}</bdi> · {dateTime(route.finalisation.finalised_at ?? route.finalisation.reached_at) ?? ''}
                      </>
                    }
                    detail={
                      route.finalisation.status !== 'done' && route.finalisation.reason !== null
                        ? finalReason(t, route.finalisation.reason)
                        : route.finalisation.subject_version !== null && route.finalisation.content_hash !== null
                        ? (
                            <span className="wrap-anywhere">
                              {t('subject.final.version', 'From version {version} · SHA-256 {hash}', {
                                version: String(route.finalisation.subject_version),
                                hash: route.finalisation.content_hash,
                              })}
                            </span>
                          )
                        : undefined
                    }
                  />
                )}
              </RecordTimeline>
              {route.finalisation?.can_retry === true && (
                <TryFinalAgain routeId={route.id} onQueued={() => setVersion((current) => current + 1)} />
              )}
              {route.finalisation?.has_pdf === true && (
                <p className="text-sm">
                  <a
                    href={`/api/v1/routes/${route.id}/final-document`}
                    target="_blank"
                    rel="noreferrer"
                    className="text-link underline-offset-4 hover:underline"
                  >
                    {t('subject.final.open', 'Open the final document')}
                  </a>
                </p>
              )}
            </section>
          </CardContent>
        </Card>
      ))}
    </div>
  );
}

/**
 * What the viewer can do on one route: the opinions they asked for (WHIT-1712),
 * the act, and sending it back with the notes they kept.
 */
function RouteWork({
  route,
  viewerProfileId,
  canSendBack,
  version,
  onActed,
}: {
  route: SubjectRoute;
  viewerProfileId: number | null;
  canSendBack: boolean;
  version: number;
  onActed: () => void;
}) {
  const opinions = useRouteOpinions(route, viewerProfileId, version);

  if (isMoved(route)) return <RouteOpinionsPanel routeId={route.id} state={opinions} />;

  return (
    <>
      <RouteOpinionsPanel routeId={route.id} state={opinions} route={route} onStale={onActed} />
      <RouteActPanel
        documentId={route.document_id ?? 0}
        route={route}
        recipients={route.recipients}
        viewerProfileId={viewerProfileId}
        actionsUrl={`/api/v1/routes/${route.id}/actions`}
        opinions={opinionsBeforeSending(opinions)}
        onActed={onActed}
      />
      <SendBack
        route={route}
        viewerProfileId={viewerProfileId}
        canSendBack={canSendBack}
        suggestedNote={opinions.data?.note ?? ''}
        undecided={opinions.data?.undecided ?? 0}
        onSent={onActed}
      />
    </>
  );
}

/**
 * WHIT-1016: the values people entered at the stages that ask for them, such
 * as a committee meeting number, with who entered each and when.
 */
function EnteredValues({
  route,
  preferArabic,
  nameOf,
}: {
  route: SubjectRoute;
  preferArabic: boolean;
  nameOf: (profileId: number | null) => string;
}) {
  const t = useTranslation('documents');
  const { dateTime } = useDateDisplay();
  const entered = route.values ?? [];
  if (entered.length === 0) return null;
  const labels = new Map<string, string>();
  // WHIT-1163: a choice shows its option's label, not the value it is stored as.
  const choices = new Map<string, Map<string, string>>();
  for (const step of route.steps) {
    for (const input of step.inputs ?? []) {
      labels.set(input.key, (preferArabic && input.label_ar) || input.label);
      if (input.type === 'choice') {
        choices.set(input.key, new Map((input.options ?? []).map((o) => [o.value, (preferArabic && o.label_ar) || o.label])));
      }
    }
  }

  return (
    <section className="space-y-2" aria-labelledby={`route-values-${route.id}`}>
      <h3 id={`route-values-${route.id}`} className="text-sm font-medium">
        {t('subject.values', 'Entered during review')}
      </h3>
      <dl className="space-y-2">
        {entered.map((value) => (
          <div key={value.key} className="space-y-0.5">
            <dt className="text-sm text-muted-foreground">{labels.get(value.key) ?? value.key}</dt>
            <dd data-private="" className="text-sm">
              <span className="font-medium">{choices.get(value.key)?.get(value.value) ?? value.value}</span>
              <span className="ms-2 text-muted-foreground">
                <bdi>{nameOf(value.entered_by)}</bdi> · {dateTime(value.entered_at) ?? ''}
              </span>
            </dd>
          </div>
        ))}
      </dl>
    </section>
  );
}

/** WHIT-1714: another route took over from this one. */
function isMoved(route: SubjectRoute): boolean {
  return typeof route.superseded_by_route_id === 'number';
}

function trailWord(t: (key: string, fallback?: string) => string, entry: TrailEntry, movedHere: boolean): string {
  switch (entry.action) {
    case 'issued':
      return movedHere ? t('subject.trail.movedHere', 'Moved here from another route') : t('subject.trail.issued', 'Sent');
    case 'forwarded':
      return t('record.trail.action.forwarded', 'Forwarded');
    case 'acknowledged':
      return t('record.trail.action.acknowledged', 'Acknowledged');
    case 'returned':
      return t('record.trail.action.returned', 'Returned');
    case 'taken_back':
      return t('record.trail.action.takenBack', 'Taken back');
    case 'changed':
      return t('record.trail.action.changed', 'Changed what they sent');
    case 'return_asked':
      return t('record.trail.action.returnAsked', 'Asked for it back');
    case 'noted':
      return entry.to_author ? t('subject.trail.notedToAuthor', 'Note for the sender') : t('record.trail.action.noted', 'Note added');
    case 'sent_back':
      // The note is on the route it came from; this one only goes on waiting.
      if (movedHere && entry.note === null) return t('subject.trail.stillWaiting', 'Still waiting for changes from the sender');
      return t('subject.trail.sentBack', 'Sent back for changes');
    case 'resubmitted':
      return t('subject.trail.resubmitted', 'Sent again with changes');
    default:
      return entry.action;
  }
}

/**
 * Send it back to the person who sent it, for changes (WHIT-919's act). Offered
 * to a person holding an open item on a stage that allows it, when the subject
 * has somebody to send it back to: an anonymous submission has nobody.
 */
function SendBack({
  route,
  viewerProfileId,
  canSendBack,
  suggestedNote,
  undecided,
  onSent,
}: {
  route: SubjectRoute;
  viewerProfileId: number | null;
  canSendBack: boolean;
  /** WHIT-1712: the opinions' notes the viewer kept, to start from. */
  suggestedNote: string;
  /** WHIT-1712: opinions that came in and are in no note yet. */
  undecided: number;
  onSent: () => void;
}) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const { addToast } = useToast();
  const [open, setOpen] = useState(false);
  const [note, setNote] = useState('');
  /** What the note was started from, so words the viewer typed are never replaced. */
  const [startedFrom, setStartedFrom] = useState('');
  const [resume, setResume] = useState<'sender' | 'start'>('sender');
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);
  const [lookAgain, setLookAgain] = useState(false);
  const changedSince = useChangedSince();

  const myStep = useMemo(() => {
    if (viewerProfileId === null) return null;
    const item = route.recipients.find((r) => r.profile_id === viewerProfileId && r.open && (r as { role?: string }).role !== 'author');
    if (item === undefined) return null;
    return (route.steps.find((step) => step.id === item.step_id) as (typeof route.steps)[number] & { allow_send_back?: boolean }) ?? null;
  }, [route, viewerProfileId]);

  if (!canSendBack || myStep === null || myStep.allow_send_back === false) return null;

  function start() {
    if (note.trim() === '' || note === startedFrom) {
      setNote(suggestedNote);
      setStartedFrom(suggestedNote);
    }
    setOpen(true);
  }

  async function send() {
    setBusy(true);
    setRefusal(null);
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', {
        params: { path: { routeId: route.id } },
        body: { action: 'sent_back', note: note.trim(), resume_from: resume, ...(route.state === undefined ? {} : { seen: route.state }) },
      });
      const body = (error ?? null) as { error?: string } | null;
      const changed = changedSince(response.status, body);
      if (changed !== null) {
        // The note stays, and the dialog shows what changed.
        setRefusal(changed);
        setLookAgain(true);
        onSent();
        return;
      }
      if (!response.ok) {
        setRefusal(whyRefused(error, t('subject.sendBack.failed', 'It could not be sent back. Try again.')));
        return;
      }
      addToast(t('subject.sendBack.done', 'Sent back for changes.'), 'success');
      setOpen(false);
      setNote('');
      onSent();
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Button variant="outline" onClick={start}>
        {t('subject.sendBack', 'Send back for changes')}
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t('subject.sendBack.title', 'Send back for changes')}</DialogTitle>
            <DialogDescription>
              {t('subject.sendBack.body', 'The person who sent it can change it and send it again. Everybody else holding it stops until then. Earlier approvals stay.')}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            {lookAgain && <RouteNewsFor route={route} />}
            <div className="space-y-1">
              <label htmlFor="send-back-note" className="text-sm font-medium">
                {t('subject.sendBack.note', 'What needs to change')}
              </label>
              <Textarea id="send-back-note" value={note} onChange={(event) => setNote(event.target.value)} rows={suggestedNote === '' ? 4 : 8} />
              <p className="text-xs text-muted-foreground">{t('subject.sendBack.noteHint', 'The person who sent it reads this.')}</p>
              {suggestedNote !== '' && (
                <p className="text-xs text-muted-foreground">
                  {t('subject.sendBack.fromOpinions', 'It starts with the opinions you kept, without anybody’s name. Change it as you like.')}
                </p>
              )}
              {undecided > 0 && (
                <p className="text-xs text-muted-foreground">
                  {t('subject.sendBack.undecided', 'Opinions you have not kept, edited or removed yet: {count}. They are not in this note.', { count: undecided })}
                </p>
              )}
              {note.length > MAX_NOTE_LENGTH && (
                <p className="text-xs text-destructive">
                  {t('subject.sendBack.tooLong', 'This is {used} characters long. At most {max} fit, so make it shorter.', {
                    used: note.length,
                    max: MAX_NOTE_LENGTH,
                  })}
                </p>
              )}
            </div>
            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">{t('subject.sendBack.resume', 'When it comes back')}</legend>
              <RadioGroup value={resume} onValueChange={(value) => setResume(value === 'start' ? 'start' : 'sender')}>
                <label className="flex items-center gap-2 text-sm">
                  <RadioGroupItem value="sender" />
                  {t('subject.sendBack.resume.sender', 'Back to this stage')}
                </label>
                <label className="flex items-center gap-2 text-sm">
                  <RadioGroupItem value="start" />
                  {t('subject.sendBack.resume.start', 'Start again from the first stage')}
                </label>
              </RadioGroup>
            </fieldset>
            {refusal !== null && <p className="text-sm text-destructive">{refusal}</p>}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>
              {t('subject.cancel', 'Cancel')}
            </Button>
            <Button onClick={() => void send()} disabled={busy || note.trim() === '' || note.length > MAX_NOTE_LENGTH}>
              {t('subject.sendBack', 'Send back for changes')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}

/**
 * WHIT-921: another try at a final document that failed or is still waiting,
 * for somebody who may manage the route. The queue makes it; the page reloads
 * to show it waiting again.
 */
function TryFinalAgain({ routeId, onQueued }: { routeId: number; onQueued: () => void }) {
  const t = useTranslation('documents');
  const refused = useRoutingRefusal();
  const { addToast } = useToast();
  const [busy, setBusy] = useState(false);

  async function retry() {
    setBusy(true);
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/final-document/retry', {
        params: { path: { routeId } },
      });
      if (!response.ok) {
        addToast(refused(error, t('subject.final.retryFailed', 'It could not be tried again. Try once more.')), 'error');
        return;
      }
      addToast(t('subject.final.retried', 'The final document will be made again shortly.'), 'success');
      onQueued();
    } finally {
      setBusy(false);
    }
  }

  return (
    <Button variant="outline" onClick={() => void retry()} disabled={busy}>
      {t('subject.final.retry', 'Try again')}
    </Button>
  );
}

/** WHIT-921: why a final document waits or could not be made, in plain words. */
function finalReason(t: (key: string, fallback?: string) => string, reason: string): string {
  switch (reason) {
    case 'render_unavailable':
      return t('subject.final.reason.renderUnavailable', "PDFs can't be made right now. {product} will try again.");
    case 'error':
      return t('subject.final.reason.error', 'Something went wrong. {product} will try again.');
    case 'pdfs_off':
      return t('subject.final.reason.pdfsOff', 'PDFs are turned off for this workspace.');
    case 'limit':
      return t('subject.final.reason.limit', 'This workspace has reached its limit for PDFs.');
    case 'template_missing':
      return t('subject.final.reason.templateMissing', 'The template for the final document no longer exists.');
    case 'template_unpublished':
      return t('subject.final.reason.templateUnpublished', 'The template for the final document has not been published.');
    case 'render_refused':
      return t('subject.final.reason.renderRefused', '{product} could not lay out the PDF. Try again; if it happens again, tell your workspace administrator.');
    case 'refused_by_plugin':
      return t('subject.final.reason.refusedByPlugin', 'An add-on stopped the final document from being made.');
    case 'gave_up':
      return t('subject.final.reason.gaveUp', '{product} tried many times and stopped.');
    case 'withdrawn':
      return t('subject.final.reason.withdrawn', 'It was withdrawn.');
    default:
      return t('subject.final.reason.other', 'It could not be made.');
  }
}
