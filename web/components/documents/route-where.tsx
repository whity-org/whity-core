'use client';

/**
 * Where something goes, where it is now, and taking it back (WHIT-1856).
 *
 * The server works out all three from the same rules it sends by, at
 * `GET /api/v1/routes/{routeId}/where`: who gets it next, who has it now, and
 * whether the reader may still take back what they sent. Nothing here guesses.
 */

import { useCallback, useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { RouteNow } from './routing-wire';

export type RouteWhere = components['schemas']['RouteWhereResponse']['data'];
export type RouteNext = NonNullable<RouteWhere['next']>;

type Translate = ReturnType<typeof useTranslation>;

/** Long enough to read the name and press the button. */
const SENT_TOAST_MS = 10_000;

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
          const who = whoText(t, arabic, now.people, now.more, now.stage) || t('where.nextStage', 'the next stage');
          return when === null ? t('where.with', 'With {who}', { who }) : t('where.withSince', 'With {who}, since {when}', { who, when });
        }
        case 'with_author':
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

/** Where it is, for somebody it is not waiting on, with taking it back while that is possible. */
export function RouteWhereLine({ routeId, where, onTakenBack }: { routeId: number; where: RouteWhere; onTakenBack: () => void }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { dateTime } = useDateDisplay();
  const whereText = useWhereText();
  const takeBack = useTakeBack();
  const [busy, setBusy] = useState(false);
  const { now, take_back: mine } = where;
  if (now === null) return null;

  const can = mine !== null && mine.can;
  // They sent it to a stage nobody is at: say so, or it looks finished.
  const nobody = can && now.state !== 'waiting';
  const sentAt = mine === null ? null : dateTime(mine.sent_at);
  const title = nobody
    ? t('where.nobody', 'Nobody has it')
    : can
      ? t('where.sentTo', 'Sent to {who}', { who: whoText(t, arabic, now.people, now.more, now.stage) })
      : whereText(now);
  const detail = nobody
    ? t('where.nobody.detail', 'The stage you sent it to has no one in it. Take it back, or ask an administrator to add somebody and then send it again.')
    : can
      ? [sentAt === null ? null : t('where.sentAt', 'With them since {when}.', { when: sentAt }), t('where.canTakeBack', 'You can take it back until somebody there works on it.')]
          .filter(Boolean)
          .join(' ')
      : mine !== null && mine.reason === 'acted'
        ? t('where.acted', '{name} has worked on it since you sent it, so you can’t take it back. If it has to change, ask them to return it to you.', {
            name: mine.by || t('where.somebody', 'Somebody'),
          })
        : null;

  async function run() {
    setBusy(true);
    const back = await takeBack(routeId);
    setBusy(false);
    // Also when it was refused: somebody has worked on it, and the page shows who.
    if (back || can) onTakenBack();
  }

  return (
    <div
      className="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border p-3"
      role="status"
      data-slot="route-where"
      data-state={nobody ? 'nobody' : now.state}
    >
      <div className="min-w-0 flex-1 basis-60 space-y-1">
        <p className="text-sm font-medium">{title}</p>
        {detail !== null && <p className="text-xs text-muted-foreground">{detail}</p>}
      </div>
      {can && (
        <Button variant="outline" className="max-sm:h-12 max-sm:w-full" loading={busy} disabled={busy} onClick={() => void run()}>
          {t('where.takeBack', 'Take it back')}
        </Button>
      )}
    </div>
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
            <p className="text-muted-foreground">{t('where.canTakeBack', 'You can take it back until somebody there works on it.')}</p>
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
