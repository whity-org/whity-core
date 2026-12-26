'use client';

/**
 * Where something goes, where it is now, and changing it or taking it back
 * (WHIT-1856).
 *
 * The server works out all of it from the same rules it sends by, at
 * `GET /api/v1/routes/{routeId}/where`: who gets it next, who has it now, and
 * what the reader may still do about what they sent. Nothing here guesses.
 */

import { useCallback, useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { RouteStepValues } from './route-step-values';
import type { DocumentRoute, RouteNow } from './routing-wire';

export type RouteWhere = components['schemas']['RouteWhereResponse']['data'];
export type RouteNext = NonNullable<RouteWhere['next']>;

type Translate = ReturnType<typeof useTranslation>;

/** Long enough to read the name and press the button. */
const SENT_TOAST_MS = 10_000;

/** The server's ceiling on a note, from `DocumentRoutingApiHandler`. */
const MAX_NOTE = 4000;

/** Names in the confirmation before it says how many more there are. */
const NAMES_SHOWN = 6;

export interface RouteWhereState {
  data: RouteWhere | null;
  failed: boolean;
  reload: () => Promise<void>;
}

/** Asks again whenever `version` changes, which is whenever the route's people did. */
export function useRouteWhere(routeId: number, version: unknown): RouteWhereState {
  const [data, setData] = useState<RouteWhere | null>(null);
  const [failed, setFailed] = useState(false);

  const reload = useCallback(async () => {
    try {
      const { data: body, response } = await api.GET('/api/v1/routes/{routeId}/where', { params: { path: { routeId } } });
      const answer = response.ok && body?.data !== undefined && 'now' in body.data ? body.data : null;
      setData(answer);
      setFailed(answer === null);
    } catch {
      setData(null);
      setFailed(true);
    }
  }, [routeId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void reload();
  }, [reload, version]);

  return { data, failed, reload };
}

/** The names as they are read out: "Dana, Omar stands in" alone, "Dana (Omar stands in)" among others. */
function withStandIns(t: Translate, now: RouteNow): string[] {
  const alone = now.people.length === 1 && now.more === 0 && !now.stage;
  return now.people.map((name) => {
    const standIn = now.stand_ins?.find((one) => one.for === name)?.name;
    if (standIn === undefined) return name;
    return alone
      ? t('where.standsIn', '{name}, {standIn} stands in', { name, standIn })
      : t('where.standsInAmong', '{name} ({standIn} stands in)', { name, standIn });
  });
}

/** "Head Lina, Head", "Rana, Sami and 2 more, Coordinator", or the stage alone. */
function whoText(t: Translate, arabic: boolean, people: string[], more: number, stage: string | null): string {
  const comma = arabic ? '، ' : ', ';
  const names = people.map((name) => name || t('record.person.former', 'A former member')).join(comma);
  const who = names !== '' && more > 0 ? t('where.andMore', '{names} and {count} more', { names, count: more }) : names;
  return [who, stage ?? ''].filter((part) => part !== '').join(comma);
}

/** Where it is now, in one line, for the route's page and the Done list. */
export function useWhereText(): (now: RouteNow) => string {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { dateTime } = useDateDisplay();
  return useCallback(
    (now) => {
      const when = now.since === null ? null : dateTime(now.since);
      switch (now.state) {
        case 'waiting': {
          const who = whoText(t, arabic, withStandIns(t, now), now.more, now.stage) || t('where.nextStage', 'the next stage');
          return when === null ? t('where.with', 'With {who}', { who }) : t('where.withSince', 'With {who}, since {when}', { who, when });
        }
        case 'with_author':
          // WHIT-2132: whoever sent it has no access any more, so somebody else changes it.
          if (now.instead && now.people.length > 0) {
            const who = whoText(t, arabic, now.people, now.more, null);
            return when === null
              ? t('where.instead', 'With {who}, to change it instead of whoever sent it', { who })
              : t('where.insteadSince', 'With {who}, to change it instead of whoever sent it, since {when}', { who, when });
          }
          return when === null
            ? t('where.author', 'With the person who applied, for changes')
            : t('where.authorSince', 'With the person who applied, for changes, since {when}', { when });
        case 'withdrawn':
          return t('where.withdrawn', 'Withdrawn');
        default:
          return now.outcome === 'approved'
            ? t('where.approved', 'Finished: approved')
            : now.outcome === 'rejected'
              ? t('where.rejected', 'Finished: not approved')
              : t('where.finished', 'Finished');
      }
    },
    [t, arabic, dateTime]
  );
}

/** Takes back what the reader sent. True when it is with them again. */
export function useTakeBack(): (routeId: number) => Promise<boolean> {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  return useCallback(
    async (routeId) => {
      const failed = t('where.takeBack.failed', 'It could not be taken back. Try again.');
      try {
        const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', {
          params: { path: { routeId } },
          body: { action: 'taken_back' },
        });
        if (!response.ok) {
          // The server's own sentence says who has worked on it since.
          const said = (error as { error?: unknown } | null | undefined)?.error;
          addToast(typeof said === 'string' && said !== '' ? said : failed, 'error', 8000);
          return false;
        }
        addToast(t('where.takeBack.done', 'It is back with you.'), 'success');
        return true;
      } catch {
        addToast(failed, 'error');
        return false;
      }
    },
    [t, addToast]
  );
}

/**
 * Why an act was refused because it changed after the reader opened it, or because
 * nobody can do the next step, or null when neither is why. The time is the reader's own.
 */
export function useChangedSince(): (status: number, body: unknown) => string | null {
  const t = useTranslation('documents');
  const { dateTime } = useDateDisplay();
  return useCallback(
    (status, body) => {
      const { changed_at: at, code, decided_by: by, step } = (body ?? {}) as { changed_at?: unknown; code?: unknown; decided_by?: unknown; step?: unknown };
      if (code === 'already_decided') {
        return typeof by === 'string' && by !== ''
          ? t('where.alreadyDecidedBy', '{name} already decided this. Nothing more is needed from you.', { name: by })
          : t('where.alreadyDecided', 'This is already decided. Nothing more is needed from you.');
      }
      if (code === 'nobody_at_step') {
        // WHIT-1373: nothing moved, so the same button works once somebody is there.
        return typeof step === 'string' && step !== ''
          ? t(
              'where.stuckAt',
              'Nobody can do "{step}" now. Ask an administrator to give somebody this role, or to choose somebody else for it on the route, then try again. Somebody who was invited has to accept first.',
              { step }
            )
          : t(
              'where.stuckNext',
              'Nobody can do the next step now. Ask an administrator to give somebody this role, or to choose somebody else for it on the route, then try again. Somebody who was invited has to accept first.'
            );
      }
      return status === 409 && typeof at === 'string' ? t('where.changedSince', 'This was changed at {when}. Look at it first.', { when: dateTime(at) ?? '' }) : null;
    },
    [t, dateTime]
  );
}

/** The same news inside a dialog or a page that doesn't ask where the route is itself. */
export function RouteNewsFor({ route }: { route: DocumentRoute }) {
  const where = useRouteWhere(route.id, route.state);
  return <RouteNews where={where.data} steps={route.steps} />;
}

/** What the sender did since it came, for whoever has it now. */
export function RouteNews({ where, steps }: { where: RouteWhere | null; steps: DocumentRoute['steps'] }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { dateTime } = useDateDisplay();
  const changed = where?.changed ?? null;
  const asked = where?.return_asked ?? null;
  if (changed === null && (asked === null || asked.mine)) return null;
  const somebody = t('where.somebody', 'Somebody');
  const inputs = steps.flatMap((step) => step.inputs ?? []);
  const differs = [
    ...(changed?.note ? [{ key: 'note', label: t('where.changed.note', 'Note'), before: changed.note.before ?? '', after: changed.note.after ?? '' }] : []),
    ...(changed?.values ?? []).map((value) => {
      const input = inputs.find((one) => one.key === value.key);
      const option = (text: string) => {
        const found = (input?.options ?? []).find((one) => one.value === text);
        return found === undefined ? text : (arabic && found.label_ar) || found.label;
      };
      return { key: `value-${value.key}`, label: (arabic && input?.label_ar) || input?.label || value.key, before: option(value.before), after: option(value.after) };
    }),
  ];

  return (
    <div className="space-y-3 rounded-control border border-border p-3 text-sm" role="status" data-slot="route-news">
      {changed !== null && (
        <div className="space-y-2">
          <span className="block font-medium">{t('where.changedAt', 'Changed at {when}', { when: dateTime(changed.at) ?? '' })}</span>
          <p>{t('where.changed.by', '{name} changed what they sent you.', { name: changed.by || somebody })}</p>
          {differs.length > 0 && (
            <dl className="space-y-2">
              {differs.map((one) => (
                <div key={one.key} className="border-s border-border ps-3">
                  <dt className="font-medium">{one.label}</dt>
                  <dd className="whitespace-pre-wrap break-words">
                    <span className="sr-only">{t('where.changed.before', 'Before:')} </span>
                    <del dir="auto" className="block text-muted-foreground">{one.before || t('where.changed.empty', 'Nothing')}</del>
                    <span className="sr-only">{t('where.changed.now', 'Now:')} </span>
                    <ins dir="auto" className="block no-underline">{one.after || t('where.changed.empty', 'Nothing')}</ins>
                  </dd>
                </div>
              ))}
            </dl>
          )}
        </div>
      )}
      {asked !== null && !asked.mine && (
        <p>
          <span className="block font-medium">{t('where.asksReturn', '{name} asks you to return it', { name: asked.by || somebody })}</span>
          {t('where.asksReturn.detail', 'Return it if something has to change. If not, go on with it.')}
        </p>
      )}
    </div>
  );
}

/** Where it is, for somebody it is not waiting on, with what the sender can still do about it. */
export function RouteWhereLine({
  routeId,
  where,
  steps,
  onChanged,
}: {
  routeId: number;
  where: RouteWhere;
  steps: DocumentRoute['steps'];
  onChanged: () => void;
}) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { dateTime } = useDateDisplay();
  const { addToast } = useToast();
  const whereText = useWhereText();
  const takeBack = useTakeBack();
  const actOnSent = useActOnSent();
  const [busy, setBusy] = useState<'back' | 'ask' | null>(null);
  const [changing, setChanging] = useState(false);
  const { now, take_back: mine } = where;
  // An older server sends none of what follows.
  const sent = where.sent ?? null;
  if (now === null) return null;

  const can = mine !== null && mine.can;
  // They sent it to a stage nobody is at: say so, or it looks finished.
  const nobody = can && now.state !== 'waiting';
  const at = (when: string | null | undefined) => (when == null ? null : dateTime(when));
  const sentAt = at(mine?.sent_at);
  const changedAt = can ? at(sent?.changed_at) : null;
  const askedAt = where.return_asked?.mine === true ? at(where.return_asked.at) : null;
  const holders = whoText(t, arabic, now.people, now.more, null) || now.stage || t('where.nextStage', 'the next stage');
  const title = nobody
    ? t('where.nobody', 'Nobody has it')
    : can
      ? t('where.sentTo', 'Sent to {who}', { who: whoText(t, arabic, withStandIns(t, now), now.more, now.stage) })
      : whereText(now);
  const details = nobody
    ? [t('where.nobody.detail', 'The stage you sent it to has no one in it. Take it back, or ask an administrator to add somebody and then send it again.')]
    : can
      ? [
          sentAt === null ? null : t('where.sentAt', 'With them since {when}.', { when: sentAt }),
          changedAt === null ? null : t('where.youChanged', 'You changed it at {when}.', { when: changedAt }),
          t('where.canChange', 'You can change what you sent, or take it back, until somebody there works on it.'),
        ]
      : mine !== null && mine.reason === 'acted'
        ? [
            t('where.acted', '{name} has worked on it since you sent it, so you can’t change it or take it back.', {
              name: mine.by || t('where.somebody', 'Somebody'),
            }),
            askedAt !== null
              ? t('where.youAsked', 'You asked for it back at {when}. They decide whether to return it.', { when: askedAt })
              : where.can_ask_return
                ? t('where.canAsk', 'If something has to change, ask for it back.')
                : now.state === 'finished'
                  ? t('where.tooLate', 'It is finished, so nobody can return it to you.')
                  : null,
          ]
        : [];
  const own = where.own_request_with ?? null;
  if (own !== null) details.push(t('where.ownRequest', 'You sent this, so you can’t answer it for {name}. It waits for them until they are back.', { name: own || t('where.somebody', 'Somebody') }));
  const detail = details.filter(Boolean).join(' ');

  async function run() {
    setBusy('back');
    const back = await takeBack(routeId);
    setBusy(null);
    // Also when it was refused: somebody has worked on it, and the page shows who.
    if (back || can) onChanged();
  }

  async function ask() {
    setBusy('ask');
    const refused = await actOnSent(routeId, { action: 'return_asked' });
    setBusy(null);
    if (refused === null) addToast(t('where.ask.done', 'Asked. They were told.'), 'success');
    else addToast(refused, 'error', 8000);
    // Also when it was refused: it may have moved on, and the page shows where.
    onChanged();
  }

  return (
    <div
      className="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border p-3"
      data-slot="route-where"
      data-state={nobody ? 'nobody' : now.state}
    >
      <div className="min-w-0 flex-1 basis-60 space-y-1" role="status">
        <p className="text-sm font-medium">{title}</p>
        {detail !== '' && <p className="text-xs text-muted-foreground">{detail}</p>}
      </div>
      {(can || where.can_ask_return === true) && (
        <div className="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
          {can && sent !== null && sent.can_change && !nobody && (
            <Button variant="outline" className="max-sm:h-12" disabled={busy !== null} onClick={() => setChanging(true)}>
              {t('where.change', 'Change what you sent')}
            </Button>
          )}
          {can && (
            <Button variant="outline" className="max-sm:h-12" loading={busy === 'back'} disabled={busy !== null} onClick={() => void run()}>
              {t('where.takeBack', 'Take it back')}
            </Button>
          )}
          {where.can_ask_return === true && (
            <Button
              variant="outline"
              className="h-auto min-h-10 whitespace-normal max-sm:min-h-12"
              loading={busy === 'ask'}
              disabled={busy !== null}
              onClick={() => void ask()}
            >
              {t('where.ask', 'Ask {name} to return it', { name: holders })}
            </Button>
          )}
        </div>
      )}
      {changing && sent !== null && (
        <ChangeSent
          routeId={routeId}
          sent={sent}
          inputs={steps.find((step) => step.id === sent.step_id)?.inputs ?? []}
          who={holders}
          onClose={() => setChanging(false)}
          onChanged={onChanged}
        />
      )}
    </div>
  );
}

/** Changes or asks about what the reader sent. Null when it went through, or why it did not. */
function useActOnSent(): (
  routeId: number,
  body: { action: 'changed' | 'return_asked'; note?: string; values?: Record<string, string> }
) => Promise<string | null> {
  const t = useTranslation('documents');
  return useCallback(
    async (routeId, body) => {
      const failed = t('where.change.failed', 'That could not be saved. Try again.');
      try {
        const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', { params: { path: { routeId } }, body });
        if (response.ok) return null;
        // The server's own sentence says who has worked on it since, or what is missing.
        const said = (error as { error?: unknown } | null | undefined)?.error;
        return typeof said === 'string' && said !== '' ? said : failed;
      } catch {
        return failed;
      }
    },
    [t]
  );
}

/** The sender's own part of what they sent: their note, and the values their stage asked for. */
function ChangeSent({
  routeId,
  sent,
  inputs,
  who,
  onClose,
  onChanged,
}: {
  routeId: number;
  sent: NonNullable<RouteWhere['sent']>;
  inputs: NonNullable<DocumentRoute['steps'][number]['inputs']>;
  who: string;
  onClose: () => void;
  onChanged: () => void;
}) {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const actOnSent = useActOnSent();
  const [note, setNote] = useState(sent.note ?? '');
  const [values, setValues] = useState<Record<string, string>>(sent.values);
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);
  const same = note.trim() === (sent.note ?? '').trim() && inputs.every((input) => (values[input.key] ?? '') === (sent.values[input.key] ?? ''));

  async function save() {
    setBusy(true);
    setRefusal(null);
    const refused = await actOnSent(routeId, {
      action: 'changed',
      ...(note.trim() === '' ? {} : { note: note.trim() }),
      ...(inputs.length === 0 ? {} : { values: Object.fromEntries(inputs.map((input) => [input.key, values[input.key] ?? ''])) }),
    });
    setBusy(false);
    if (refused !== null) {
      setRefusal(refused);
      return;
    }
    addToast(t('where.change.done', 'Changed. They see it now.'), 'success');
    onClose();
    onChanged();
  }

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg" data-slot="route-change-sent">
        <DialogHeader>
          <DialogTitle>{t('where.change', 'Change what you sent')}</DialogTitle>
          <DialogDescription>
            {t('where.change.body', 'Only what you wrote. The answers of the person who applied stay as they are. {who} sees that you changed it, and what you wrote before stays in the record.', { who })}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          {inputs.length > 0 && (
            <div className="space-y-3">
              <RouteStepValues
                inputs={inputs}
                idPrefix={`route-change-${routeId}`}
                values={values}
                onChange={(key, value) => setValues((current) => ({ ...current, [key]: value }))}
              />
            </div>
          )}
          <div className="space-y-1">
            <label htmlFor={`route-change-note-${routeId}`} className="text-sm font-medium">
              {t('where.change.note', 'Your note')}
            </label>
            <Textarea id={`route-change-note-${routeId}`} dir="auto" rows={4} maxLength={MAX_NOTE} value={note} onChange={(event) => setNote(event.target.value)} />
          </div>
          {refusal !== null && (
            <p className="text-sm text-error-text" role="alert">
              {refusal}
            </p>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('subject.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} disabled={busy || same} onClick={() => void save()}>
            {t('where.change.save', 'Save the change')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** The people a stage reaches, without those the sender has just named in it. */
export function withoutNamed(next: RouteNext, values: Record<string, string>): RouteNext {
  const named = new Set(next.leaves_out.map((key) => values[key]).filter((value) => value !== undefined && value !== ''));
  if (named.size === 0) return next;
  const people = next.people.filter((person) => !named.has(String(person.profile_id)));
  return { ...next, people, total: next.total - (next.people.length - people.length) };
}

/** The word on the button, and in the confirmation's title. */
export function sendLabel(t: Translate, next: RouteNext | null, stageOnRoute: string | null): string {
  if (next === null) return stageOnRoute ? t('where.send', 'Send to {who}', { who: stageOnRoute }) : t('where.sendNext', 'Send to the next stage');
  if (next.asks === null) return next.final_document ? t('where.sendFinish', 'Finish and make the final document') : t('where.sendOn', 'Send it on');
  if (next.total === 1 && next.people[0]?.name) return t('where.send', 'Send to {who}', { who: next.people[0].name });
  if (next.stage !== null) return t('where.send', 'Send to {who}', { who: next.stage });
  return next.total > 1 ? t('where.sendPeople', 'Send to {count} people', { count: next.total }) : t('where.sendNext', 'Send to the next stage');
}

/** What the people who get it can do, in one sentence. */
function asksText(t: Translate, asks: RouteNext['asks']): string | null {
  switch (asks) {
    case 'decide':
      return t('where.asks.decide', 'They approve or reject it. They can also return it to you.');
    case 'sign':
      return t('where.asks.sign', 'They sign it, or decline to.');
    case 'stamp':
      return t('where.asks.stamp', 'They stamp it, or decline to.');
    case 'pass_on':
      return t('where.asks.passOn', 'They read it and send it on. They can also return it to you.');
    case 'confirm':
      return t('where.asks.confirm', 'They confirm they received it. They can also return it to you.');
    default:
      return null;
  }
}

/** What the line under the button says before it is pressed. */
export function sendHint(t: Translate, next: RouteNext | null): string | null {
  if (next === null) return null;
  if (next.problem !== null) return next.problem;
  if (next.asks !== null && next.total === 0) return nobodyThere(t, next);
  return asksText(t, next.asks);
}

function nobodyThere(t: Translate, next: RouteNext): string {
  return next.stage !== null
    ? t('where.nobodyAt', 'Nobody is at {stage} yet, so nobody would get it. Ask an administrator to add somebody first.', { stage: next.stage })
    : t('where.nobodyNext', 'Nobody is at the next stage yet, so nobody would get it. Ask an administrator to add somebody first.');
}

export function useSentToast(): (next: RouteNext, routeId: number, onTakenBack: () => void) => void {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { addToast } = useToast();
  const takeBack = useTakeBack();
  return useCallback(
    (next, routeId, onTakenBack) => {
      if (next.asks === null) {
        addToast(t('where.sent', 'Sent.'), 'success');
        return;
      }
      const people = next.people.slice(0, 3).map((person) => person.name);
      const who = whoText(t, arabic, people, next.total - people.length, next.stage) || t('where.nextStage', 'the next stage');
      addToast(t('where.sentTo', 'Sent to {who}', { who }), 'success', SENT_TOAST_MS, {
        label: t('where.takeBack', 'Take it back'),
        onClick: () => void takeBack(routeId).then(onTakenBack),
      });
    },
    [t, arabic, addToast, takeBack]
  );
}

/** The opinions on the sender's own stage, for the confirmation. */
export interface OpinionsBeforeSending {
  /** Asked in this round, whatever came of it. */
  asked: number;
  waiting: number;
  undecided: number;
  /** Null when there is nobody left to ask. */
  onAsk: (() => void) | null;
}

/** One short confirmation: who gets it, what they can do, and what is still open. */
export function SendConfirm({
  next,
  loading,
  label,
  opinions,
  onClose,
  onSend,
}: {
  next: RouteNext | null;
  loading: boolean;
  label: string;
  opinions: OpinionsBeforeSending | null;
  onClose: () => void;
  onSend: () => void;
}) {
  const t = useTranslation('documents');
  const shown = next?.people.slice(0, NAMES_SHOWN) ?? [];
  const more = (next?.total ?? 0) - shown.length;
  const empty = next !== null && next.asks !== null && next.total === 0;
  const opinionsOpen = opinions !== null && (opinions.asked === 0 || opinions.waiting > 0);
  const asks = next === null || empty ? null : asksText(t, next.asks);

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg" data-slot="route-send-confirm">
        <DialogHeader>
          <DialogTitle>{label}</DialogTitle>
          <DialogDescription>
            {next !== null && next.stage !== null && next.asks !== null
              ? t('where.confirm.stage', 'It goes to this stage: {stage}.', { stage: next.stage })
              : t('where.confirm.body', 'Check who gets it before you send it.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-3 text-sm">
          {loading && <p className="text-muted-foreground">{t('where.confirm.loading', 'Finding out who gets it…')}</p>}
          {!loading && next === null && <p>{t('where.confirm.unknown', 'We can’t show who gets it right now. You can still send it.')}</p>}
          {next?.problem != null && <p className="text-error-text">{next.problem}</p>}
          {empty && next.problem === null && <p className="text-error-text">{nobodyThere(t, next)}</p>}
          {shown.length > 0 && (
            <div className="space-y-1">
              <p className="font-medium">{t('where.confirm.who', 'Who gets it')}</p>
              <ul className="space-y-1">
                {shown.map((person) => (
                  <li key={person.profile_id}>
                    <bdi>{person.name || t('record.person.former', 'A former member')}</bdi>
                  </li>
                ))}
                {more > 0 && <li className="text-muted-foreground">{t('where.confirm.more', 'and {count} more', { count: more })}</li>}
              </ul>
            </div>
          )}
          {asks !== null && <p className="text-muted-foreground">{asks}</p>}
          {next !== null && next.told > 0 && (
            <p className="text-muted-foreground">{t('where.confirm.told', 'People who are only told about it: {count}.', { count: next.told })}</p>
          )}
          {next?.final_document === true && <p className="text-muted-foreground">{t('where.confirm.final', 'The final document is made after this.')}</p>}
          {opinions !== null && (opinionsOpen || opinions.undecided > 0) && (
            <div className="space-y-1 rounded-control border border-border p-3" data-slot="route-send-opinions">
              {opinions.asked === 0 && <p>{t('where.confirm.notAsked', 'You haven’t asked anybody for an opinion.')}</p>}
              {opinions.waiting > 0 && (
                <p>{t('where.confirm.waiting', 'Opinions still not answered: {count}. If you send it now, those people can no longer answer.', { count: opinions.waiting })}</p>
              )}
              {opinions.undecided > 0 && (
                <p>{t('where.confirm.undecided', 'Opinions you haven’t kept, edited or removed yet: {count}.', { count: opinions.undecided })}</p>
              )}
            </div>
          )}
          {next !== null && next.asks !== null && next.problem === null && !empty && (
            <p className="text-muted-foreground">{t('where.canChange', 'You can change what you sent, or take it back, until somebody there works on it.')}</p>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('subject.cancel', 'Cancel')}
          </Button>
          {opinionsOpen && opinions.onAsk !== null && (
            <Button
              variant="outline"
              onClick={() => {
                onClose();
                opinions.onAsk?.();
              }}
            >
              {t('opinions.ask', 'Ask for an opinion')}
            </Button>
          )}
          <Button disabled={loading || next?.problem != null} onClick={onSend}>
            {empty ? t('where.confirm.anyway', 'Send it anyway') : t('where.confirm.send', 'Send')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
