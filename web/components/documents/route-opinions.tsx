'use client';

/**
 * Opinions on a form somebody sent (WHIT-1712).
 *
 * Two readers, two components. {@link RouteOpinionsPanel} is for whoever holds
 * the step that collects opinions: they ask people, take a request back, and
 * keep, edit or remove each answer. {@link MyOpinions} is for somebody who was
 * asked: they read the submission on the same page and send one opinion.
 *
 * The server decides who gets which: a reviewer's page carries no route and no
 * trail, and the panel's endpoint answers a 404 to everybody but the holders.
 */

import { useCallback, useEffect, useState } from 'react';
import { ActorChip } from '@whity/ui/actor-chip';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Checkbox } from '@whity/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { localizedText } from '@whity/ui/localized-text';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { Input } from '@/components/ui/input';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { OpinionsBeforeSending } from './route-where';
import { RouteNewsFor, useChangedSince } from './route-where';
import type { DocumentRoute, RouteRecipient } from './routing-wire';

type RouteOpinion = components['schemas']['RouteOpinion'];
type RouteOpinions = components['schemas']['RouteOpinionsResponse']['data'];
export type MyOpinion = components['schemas']['MyRouteOpinion'];

type Translate = ReturnType<typeof useTranslation>;

/** The server's ceilings: `RouteOpinions::MAX_TEXT`, `RouteStepOpinions::MAX_DAYS` and `RouteOpinions::MAX_AT_ONCE`. */
const MAX_TEXT = 4000;
const MAX_DAYS = 90;
const MAX_AT_ONCE = 20;

export interface RouteOpinionsState {
  data: RouteOpinions | null;
  failed: boolean;
  reload: () => Promise<void>;
  /** The form that asks people, opened from here or from the confirmation before sending (WHIT-1856). */
  asking: boolean;
  setAsking: (open: boolean) => void;
}

/** What a reviewer thinks of the whole application, when the easy pages asked (WHIT-1864). */
export function useOverallWords(): Record<NonNullable<RouteOpinion['overall']>, string> {
  const t = useTranslation('documents');
  return {
    good: t('opinions.overall.good', 'Good as it is'),
    changes: t('opinions.overall.changes', 'It needs changes'),
    against: t('opinions.overall.against', 'It should not go ahead'),
  };
}

/** The server's own sentence for a refusal, or ours when it sent none. */
function refusalText(error: unknown, fallback: string): string {
  const said = (error as { error?: unknown } | null | undefined)?.error;
  return typeof said === 'string' && said !== '' ? said : fallback;
}

/**
 * The opinions on a route, for somebody who holds or held a step that collects
 * them. Nothing is asked of the server for anybody else, who would get a 404.
 */
export function useRouteOpinions(
  route: DocumentRoute & { recipients: RouteRecipient[] },
  viewerProfileId: number | null,
  version: number
): RouteOpinionsState {
  const collecting = route.steps.filter((step) => (step.opinion_role_id ?? null) !== null).map((step) => step.id);
  const mine =
    viewerProfileId !== null && route.recipients.some((item) => item.profile_id === viewerProfileId && collecting.includes(item.step_id ?? -1));
  const [data, setData] = useState<RouteOpinions | null>(null);
  const [failed, setFailed] = useState(false);
  const [asking, setAsking] = useState(false);
  const routeId = route.id;

  const reload = useCallback(async () => {
    if (!mine) return;
    try {
      const { data: body, response } = await api.GET('/api/v1/routes/{routeId}/opinions', { params: { path: { routeId } } });
      setFailed(!response.ok && response.status !== 404);
      setData(response.ok ? (body?.data ?? null) : null);
    } catch {
      setFailed(true);
    }
  }, [mine, routeId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void reload();
  }, [reload, version]);

  return { data, failed, reload, asking, setAsking };
}

/** What the confirmation before sending says about the opinions, or null where none are asked for. */
export function opinionsBeforeSending({ data, setAsking }: RouteOpinionsState): OpinionsBeforeSending | null {
  if (data === null || !data.can_ask) return null;
  const thisRound = data.opinions.filter((opinion) => !opinion.used && (opinion.status === 'waiting' || opinion.status === 'answered'));
  return {
    asked: thisRound.length,
    waiting: thisRound.filter((opinion) => opinion.status === 'waiting').length,
    undecided: data.undecided,
    onAsk: data.reviewers.length > 0 ? () => setAsking(true) : null,
  };
}

/** What the holder of the step sees and does. Nothing at all where there is nothing to say. */
export function RouteOpinionsPanel({
  routeId,
  state,
  route,
  onStale,
}: {
  routeId: number;
  state: RouteOpinionsState;
  /** What the reader is looking at, and reading it again when it changed under them (WHIT-1856). */
  route?: DocumentRoute;
  onStale?: () => void;
}) {
  const t = useTranslation('documents');
  const { data, failed, reload, asking, setAsking } = state;

  if (failed) {
    return (
      <Alert variant="destructive">
        <AlertDescription className="flex flex-wrap items-center gap-2">
          {t('opinions.error', 'The opinions could not be loaded.')}
          <Button variant="outline" size="sm" onClick={() => void reload()}>
            {t('subject.retry', 'Try again')}
          </Button>
        </AlertDescription>
      </Alert>
    );
  }
  if (data === null || (!data.can_ask && data.opinions.length === 0)) return null;

  return (
    <section className="space-y-3" aria-labelledby={`route-opinions-${routeId}`} data-slot="route-opinions">
      <div className="space-y-1">
        <h3 id={`route-opinions-${routeId}`} className="text-sm font-medium">
          {t('opinions.title', 'Opinions')}
        </h3>
        <p className="text-sm text-muted-foreground">
          {data.can_ask
            ? t('opinions.help', 'Decide on your own, or ask people what they think first. Only the people at this stage read their answers.')
            : t('opinions.past', 'Only the people who held this stage read these.')}
        </p>
      </div>

      {data.opinions.length > 0 && (
        <ul className="space-y-3">
          {data.opinions.map((opinion) => (
            <OpinionRow key={opinion.id} opinion={opinion} onChanged={reload} />
          ))}
        </ul>
      )}

      {data.can_ask &&
        (data.reviewers.length > 0 ? (
          <Button variant="outline" onClick={() => setAsking(true)}>
            {t('opinions.ask', 'Ask for an opinion')}
          </Button>
        ) : (
          <p className="text-sm text-muted-foreground">
            {whyNobody(t, data.nobody)}
          </p>
        ))}

      {asking && (
        <AskDialog
          routeId={routeId}
          route={route}
          onStale={onStale}
          reviewers={data.reviewers}
          defaultDays={data.default_days}
          onClose={() => setAsking(false)}
          onAsked={reload}
        />
      )}
    </section>
  );
}

/** Why nobody can be asked, and what to do about it (WHIT-1856). */
function whyNobody(t: Translate, nobody: RouteOpinions['nobody'] | undefined): string {
  const role = nobody?.role ?? t('opinions.nobody.thisRole', 'the role this stage asks');
  switch (nobody?.reason) {
    case 'all_asked':
      return t('opinions.nobodyLeft', 'Everybody who can be asked has been asked.');
    case 'left_out':
      return t('opinions.nobody.leftOut', 'There is nobody to ask. Only you, the person who applied, or people named in the form have the role “{role}”. Ask an administrator to give it to somebody else, or decide on your own.', { role });
    case 'invited': {
      const invited = t('opinions.nobody.invited', 'There is nobody to ask yet. People invited to the role “{role}” who haven’t accepted: {count}. They can be asked once they accept, or decide on your own.', { role, count: nobody.invited });
      return nobody.invited_people.length === 0
        ? invited
        : `${invited} ${t('opinions.nobody.who', 'Invited: {people}.', { people: nobody.invited_people.slice(0, 5).join(', ') + (nobody.invited_people.length > 5 ? '…' : '') })}`;
    }
    default:
      return t('opinions.nobody', 'There is nobody to ask: no one has the role “{role}” yet. Ask an administrator to give it to somebody, or decide on your own.', { role });
  }
}

function StatusBadge({ opinion, t }: { opinion: RouteOpinion; t: Translate }) {
  if (opinion.status === 'waiting') {
    return opinion.late ? (
      <Badge variant="warning">{t('opinions.status.late', 'Late')}</Badge>
    ) : (
      <Badge variant="secondary">{t('opinions.status.waiting', 'Waiting for an answer')}</Badge>
    );
  }
  if (opinion.status === 'cancelled') return <Badge variant="secondary">{t('opinions.status.cancelled', 'Taken back')}</Badge>;
  if (opinion.status === 'moved_on') return <Badge variant="secondary">{t('opinions.status.movedOn', 'Ended without an answer')}</Badge>;
  if (opinion.parts?.length === 0) return <Badge variant="success">{t('opinions.status.noNotes', 'Answered, no notes')}</Badge>;
  if (opinion.decision === 'kept') return <Badge variant="success">{t('opinions.status.kept', 'Kept')}</Badge>;
  if (opinion.decision === 'edited') return <Badge variant="success">{t('opinions.status.edited', 'Kept with your changes')}</Badge>;
  if (opinion.decision === 'removed') return <Badge variant="secondary">{t('opinions.status.removed', 'Removed')}</Badge>;
  return <Badge variant="warning">{t('opinions.status.answered', 'Answered, not used yet')}</Badge>;
}

function historyWord(t: Translate, kind: RouteOpinion['history'][number]['kind']): string {
  switch (kind) {
    case 'original':
      return t('opinions.history.original', 'Wrote it');
    case 'kept':
      return t('opinions.history.kept', 'Kept it as written');
    case 'edited':
      return t('opinions.history.edited', 'Changed it');
    default:
      return t('opinions.history.removed', 'Removed it');
  }
}

function OpinionRow({ opinion, onChanged }: { opinion: RouteOpinion; onChanged: () => Promise<void> }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const { addToast } = useToast();
  const { date, dateTime } = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [draft, setDraft] = useState<string | null>(null);
  const formerMember = t('record.person.former', 'A former member');
  const name = opinion.reviewer?.name || formerMember;
  // Written section by section on the easy pages, it is several rows of the history.
  const original = opinion.original ?? opinion.history[0]?.text ?? '';
  const overall = useOverallWords();

  async function run(call: () => Promise<{ response: Response; error?: unknown }>, done: string) {
    setBusy(true);
    try {
      const { response, error } = await call();
      if (!response.ok) {
        addToast(refusalText(error, t('opinions.failed', 'That could not be saved. Try again.')), 'error');
        return;
      }
      setDraft(null);
      addToast(done, 'success');
      await onChanged();
    } catch {
      addToast(t('opinions.failed', 'That could not be saved. Try again.'), 'error');
    } finally {
      setBusy(false);
    }
  }

  const decide = (decision: 'kept' | 'edited' | 'removed', text?: string) =>
    run(
      () => api.POST('/api/v1/route-opinions/{id}/note', { params: { path: { id: opinion.id } }, body: { decision, text: text ?? null } }),
      decision === 'removed'
        ? t('opinions.removed.done', 'Removed. The original stays in the history.')
        : t('opinions.kept.done', 'Kept for the note to the applicant.')
    );

  const facts = [
    opinion.requested_by !== null
      ? t('opinions.askedBy', 'Asked by {name}', { name: opinion.requested_by?.name || formerMember })
      : null,
    opinion.answered_at !== null
      ? dateTime(opinion.answered_at) !== null
        ? t('opinions.answeredAt', 'answered {when}', { when: dateTime(opinion.answered_at) ?? '' })
        : null
      : opinion.status === 'waiting' && date(opinion.due_at) !== null
        ? t('opinions.due', 'answer due {when}', { when: date(opinion.due_at) ?? '' })
        : null,
    opinion.subject_version !== null ? t('opinions.version', 'on version {number}', { number: opinion.subject_version ?? 0 }) : null,
  ].filter((fact): fact is string => fact !== null);

  return (
    <li className="space-y-2 rounded-control border border-border p-3" data-slot="route-opinion" data-status={opinion.status}>
      <div className="flex flex-wrap items-center gap-2">
        <ActorChip name={name} personId={opinion.reviewer?.profile_id} labels={{ person: t('opinions.person', 'person') }} />
        <StatusBadge opinion={opinion} t={t} />
        {opinion.used && <Badge variant="secondary">{t('opinions.status.used', 'From an earlier round')}</Badge>}
      </div>
      <p className="text-xs text-muted-foreground">{facts.join(' · ')}</p>
      {opinion.message !== null && (
        <p className="text-sm text-muted-foreground">{t('opinions.question', 'Asked: {message}', { message: opinion.message ?? '' })}</p>
      )}
      {opinion.overall != null && <p className="text-sm font-medium">{overall[opinion.overall]}</p>}
      {opinion.answered_at !== null && draft === null && original !== '' && (
        <p dir="auto" className={`whitespace-pre-wrap text-sm ${opinion.decision === 'removed' ? 'text-muted-foreground line-through' : ''}`}>
          {opinion.text ?? original}
        </p>
      )}

      {draft !== null && (
        <div className="space-y-2">
          <label htmlFor={`opinion-note-${opinion.id}`} className="text-sm font-medium">
            {t('opinions.editLabel', 'Your wording for the note to the applicant')}
          </label>
          <Textarea id={`opinion-note-${opinion.id}`} dir="auto" rows={4} maxLength={MAX_TEXT} value={draft} onChange={(event) => setDraft(event.target.value)} />
          <p className="text-xs text-muted-foreground">
            {t('opinions.editHint', 'What {name} wrote stays in the history as it was.', { name })}
          </p>
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" disabled={busy || draft.trim() === ''} onClick={() => void decide('edited', draft.trim())}>
              {t('opinions.saveEdit', 'Save my wording')}
            </Button>
            <Button variant="ghost" disabled={busy} onClick={() => setDraft(null)}>
              {t('subject.cancel', 'Cancel')}
            </Button>
          </div>
        </div>
      )}

      {draft === null && (opinion.can_decide || opinion.can_cancel) && (
        <div className="flex flex-wrap gap-2">
          {opinion.can_decide && opinion.decision !== 'kept' && (
            <Button variant="outline" disabled={busy} onClick={() => void decide('kept')}>
              {opinion.decision === 'edited' ? t('opinions.keepOriginal', 'Keep the original instead') : t('opinions.keep', 'Keep')}
            </Button>
          )}
          {opinion.can_decide && (
            <Button variant="outline" disabled={busy} onClick={() => setDraft(opinion.text ?? original)}>
              {t('opinions.edit', 'Edit')}
            </Button>
          )}
          {opinion.can_decide && opinion.decision !== 'removed' && (
            <Button variant="outline" disabled={busy} onClick={() => void decide('removed')}>
              {t('opinions.remove', 'Remove')}
            </Button>
          )}
          {opinion.can_cancel && (
            <Button
              variant="outline"
              disabled={busy}
              onClick={() =>
                void run(
                  () => api.POST('/api/v1/route-opinions/{id}/cancel', { params: { path: { id: opinion.id } } }),
                  t('opinions.cancelled.done', 'Taken back. {name} no longer has to answer.', { name })
                )
              }
            >
              {t('opinions.takeBack', 'Take the request back')}
            </Button>
          )}
        </div>
      )}

      {opinion.history.length > 1 && (
        <details className="text-sm">
          <summary className="min-h-10 cursor-pointer content-center text-muted-foreground max-sm:min-h-12">{t('opinions.history', 'What happened to this note')}</summary>
          <ol className="space-y-2 pt-1">
            {opinion.history.map((entry, index) => (
              <li key={index} className="border-s border-border ps-3">
                <p className="text-xs text-muted-foreground">
                  {[entry.by?.name || formerMember, historyWord(t, entry.kind), localizedText(entry.title ?? null, language, 'en', ''), dateTime(entry.at)].filter(Boolean).join(' · ')}
                </p>
                {entry.text !== null && entry.kind !== 'kept' && (
                  <p dir="auto" className="whitespace-pre-wrap">
                    {entry.text}
                  </p>
                )}
              </li>
            ))}
          </ol>
        </details>
      )}
    </li>
  );
}

function AskDialog({
  routeId,
  route,
  onStale,
  reviewers,
  defaultDays,
  onClose,
  onAsked,
}: {
  routeId: number;
  route?: DocumentRoute;
  onStale?: () => void;
  reviewers: RouteOpinions['reviewers'];
  defaultDays: number;
  onClose: () => void;
  onAsked: () => Promise<void>;
}) {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const [chosen, setChosen] = useState<number[]>([]);
  const [days, setDays] = useState(String(defaultDays));
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);
  const [lookAgain, setLookAgain] = useState(false);
  const changedSince = useChangedSince();
  const wholeDays = /^\d+$/.test(days) ? Number(days) : 0;
  const daysFit = wholeDays >= 1 && wholeDays <= MAX_DAYS;

  async function send() {
    setBusy(true);
    setRefusal(null);
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/opinions', {
        params: { path: { routeId } },
        body: { reviewers: chosen, days: wholeDays, message: message.trim() === '' ? null : message.trim(), ...(route?.state === undefined ? {} : { seen: route.state }) },
      });
      const changed = changedSince(response.status, error);
      if (changed !== null) {
        // What was chosen stays, and the dialog shows what changed.
        setRefusal(changed);
        setLookAgain(true);
        onStale?.();
        return;
      }
      if (!response.ok) {
        setRefusal(refusalText(error, t('opinions.ask.failed', 'They could not be asked. Try again.')));
        return;
      }
      addToast(t('opinions.ask.done', 'Asked. You are told when an answer comes in.'), 'success');
      await onAsked();
      onClose();
    } catch {
      setRefusal(t('opinions.ask.failed', 'They could not be asked. Try again.'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{t('opinions.ask', 'Ask for an opinion')}</DialogTitle>
          <DialogDescription>
            {t('opinions.ask.body', 'Each person reads the whole form and its files, and answers you only. They do not see each other’s answers.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          {lookAgain && route !== undefined && <RouteNewsFor route={route} />}
          <fieldset className="space-y-1">
            <legend className="text-sm font-medium">{t('opinions.ask.who', 'Who to ask')}</legend>
            <div className="max-h-60 overflow-y-auto rounded-control border border-border">
              {reviewers.map((person) => (
                <label key={person.profile_id} className="flex min-h-10 cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-muted max-sm:min-h-12">
                  <Checkbox
                    checked={chosen.includes(person.profile_id)}
                    disabled={!chosen.includes(person.profile_id) && chosen.length >= MAX_AT_ONCE}
                    onCheckedChange={(checked) =>
                      setChosen((current) =>
                        checked === true ? [...current, person.profile_id] : current.filter((id) => id !== person.profile_id)
                      )
                    }
                  />
                  {person.name || t('record.person.former', 'A former member')}
                </label>
              ))}
            </div>
          </fieldset>
          <div className="space-y-1">
            <label htmlFor="opinion-days" className="text-sm font-medium">
              {t('opinions.ask.days', 'Days to answer')}
            </label>
            <div className="max-w-40">
              <Input
                id="opinion-days"
                type="number"
                inputMode="numeric"
                dir="ltr"
                min={1}
                max={MAX_DAYS}
                value={days}
                aria-invalid={!daysFit}
                onChange={(event) => setDays(event.target.value)}
              />
            </div>
            <p className={`text-xs ${daysFit ? 'text-muted-foreground' : 'text-destructive'}`}>
              {t('opinions.ask.daysHint', 'From 1 to {max}. They are reminded once before that, and you are told if they are late.', { max: MAX_DAYS })}
            </p>
          </div>
          <div className="space-y-1">
            <label htmlFor="opinion-message" className="text-sm font-medium">
              {t('opinions.ask.message', 'What to look at (optional)')}
            </label>
            <Textarea id="opinion-message" dir="auto" rows={3} maxLength={MAX_TEXT} value={message} onChange={(event) => setMessage(event.target.value)} />
          </div>
          {refusal !== null && <p className="text-sm text-destructive">{refusal}</p>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('subject.cancel', 'Cancel')}
          </Button>
          <Button disabled={busy || chosen.length === 0 || !daysFit} onClick={() => void send()}>
            {t('opinions.ask.send', 'Ask')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** What somebody who was asked sees: who asked, what about, by when, and one box to answer in. */
export function MyOpinions({ opinions, onSent }: { opinions: MyOpinion[]; onSent: () => void }) {
  return (
    <>
      {opinions.map((opinion) => (
        <MyOpinionCard key={opinion.id} opinion={opinion} onSent={onSent} />
      ))}
    </>
  );
}

function MyOpinionCard({ opinion, onSent }: { opinion: MyOpinion; onSent: () => void }) {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const { date, dateTime } = useDateDisplay();
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);
  const overall = useOverallWords();
  const asker = opinion.requested_by || t('opinions.mine.somebody', 'The person handling this');
  const due = date(opinion.due_at);

  async function send() {
    setBusy(true);
    setRefusal(null);
    try {
      const { response, error } = await api.POST('/api/v1/route-opinions/{id}/answer', {
        params: { path: { id: opinion.id } },
        body: { text: text.trim() },
      });
      if (!response.ok) {
        setRefusal(refusalText(error, t('opinions.mine.failed', 'Your opinion could not be sent. Try again.')));
        return;
      }
      addToast(t('opinions.mine.done', 'Your opinion was sent. Thank you.'), 'success');
      onSent();
    } catch {
      setRefusal(t('opinions.mine.failed', 'Your opinion could not be sent. Try again.'));
    } finally {
      setBusy(false);
    }
  }

  if (opinion.answered_at !== null) {
    const when = dateTime(opinion.answered_at);
    return (
      <Card data-slot="my-opinion" data-status="answered">
        <CardHeader>
          <CardTitle>{t('opinions.mine.sent', 'You sent your opinion')}</CardTitle>
          {when !== null && <CardDescription>{when}</CardDescription>}
        </CardHeader>
        <CardContent className="space-y-1">
          {opinion.overall != null && <p className="text-sm font-medium">{overall[opinion.overall]}</p>}
          <p dir="auto" className="whitespace-pre-wrap text-sm">
            {opinion.text}
          </p>
        </CardContent>
      </Card>
    );
  }

  return (
    <Card data-slot="my-opinion" data-status="waiting">
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2">
          {t('opinions.mine.title', 'Your opinion is asked for')}
          {opinion.late && <Badge variant="warning">{t('opinions.status.late', 'Late')}</Badge>}
        </CardTitle>
        <CardDescription>
          {due !== null
            ? t('opinions.mine.askedBy', '{name} would like to know what you think by {when}.', { name: asker, when: due })
            : t('opinions.mine.asked', '{name} would like to know what you think.', { name: asker })}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-3">
        {opinion.message !== null && (
          <p dir="auto" className="whitespace-pre-wrap rounded-control bg-muted px-3 py-2 text-sm">
            {opinion.message}
          </p>
        )}
        <div className="space-y-1">
          <label htmlFor={`my-opinion-${opinion.id}`} className="text-sm font-medium">
            {t('opinions.mine.label', 'Your opinion')}
          </label>
          <Textarea id={`my-opinion-${opinion.id}`} dir="auto" rows={5} maxLength={MAX_TEXT} value={text} onChange={(event) => setText(event.target.value)} />
          <p className="text-xs text-muted-foreground">
            {t('opinions.mine.hint', 'Only the people handling this read it. The person who applied does not see it or your name. You can send it once.')}
          </p>
        </div>
        {refusal !== null && <p className="text-sm text-destructive">{refusal}</p>}
        <Button className="max-sm:w-full" disabled={busy || text.trim() === ''} onClick={() => void send()}>
          {t('opinions.mine.send', 'Send your opinion')}
        </Button>
      </CardContent>
    </Card>
  );
}
