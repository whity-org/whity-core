'use client';

/**
 * A step nobody can answer any more (WHIT-2118): everybody it waits for lost
 * their access. Whity asks the step's own rule again every hour; what is left is
 * for an administrator to give to somebody, or for the sender to take back.
 * What was sent back to a sender who is gone can also be ended (WHIT-2132).
 */

import { useEffect, useId, useState } from 'react';
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SearchField } from '@whity/ui/search-field';
import { Textarea } from '@whity/ui/textarea';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useToast } from '@/lib/toast-context';
import { useTakeBack, type RouteWhere } from './route-where';

type Choices = components['schemas']['RouteMoveChoicesResponse']['data'];

const MAX_REASON = 4000;
const SEARCH_WAIT_MS = 250;

export function RouteStuck({ routeId, where, onChanged }: { routeId: number; where: RouteWhere | null; onChanged: () => void }) {
  const t = useTranslation('documents');
  const takeBack = useTakeBack();
  const [moving, setMoving] = useState(false);
  const [ending, setEnding] = useState(false);
  const [busy, setBusy] = useState(false);
  // An older server sends nothing about it.
  const stuck = where?.stuck ?? null;
  if (stuck === null || (!stuck.can_move && !stuck.can_take_back && !stuck.can_end)) return null;
  const mayTakeBack = stuck.can_take_back && where?.take_back?.can !== true;

  async function back() {
    setBusy(true);
    await takeBack(routeId);
    setBusy(false);
    // Also when it was refused: somebody has it now, and the page shows who.
    onChanged();
  }

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border p-3" data-slot="route-stuck">
      <div className="min-w-0 flex-1 basis-60 space-y-1" role="status">
        <p className="text-sm font-medium">
          {stuck.sent_back ? t('where.senderGone', 'Whoever sent this can’t change it now') : stuck.stage === null ? t('where.noOneLeft', 'Nobody can answer this now') : t('where.noOneLeftAt', 'Nobody can do "{step}" now', { step: stuck.stage })}
        </p>
        <p className="text-xs text-muted-foreground">
          {stuck.sent_back
            ? stuck.can_move
              ? t('where.senderGone.form', 'It was sent back to them, and they have no access any more. Somebody else can change it and send it again, or you can end it.')
              : t('where.senderGone.document', 'It was sent back to them, and they have no access any more. End it here; the document stays, and can be sent again.')
            : stuck.can_move
            ? t('where.noOneLeft.move', 'Everybody it waits for has lost their access. What was already decided stays.')
            : t('where.noOneLeft.sender', 'Administrators were told. You can wait, or take it back and send it again.')}
        </p>
      </div>
      <div className="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
        {stuck.can_move && (
          <Button variant="outline" className="max-sm:h-12" disabled={busy} onClick={() => setMoving(true)}>
            {t('where.move', 'Move it to somebody')}
          </Button>
        )}
        {stuck.can_end && (
          <Button variant="outline" className="max-sm:h-12" disabled={busy} onClick={() => setEnding(true)}>
            {t('where.end', 'End it')}
          </Button>
        )}
        {mayTakeBack && (
          <Button variant="outline" className="max-sm:h-12" loading={busy} disabled={busy} onClick={() => void back()}>
            {t('where.takeBack', 'Take it back')}
          </Button>
        )}
      </div>
      {moving && <MoveTo routeId={routeId} stepId={stuck.step_id} toChange={stuck.sent_back} onClose={() => setMoving(false)} onChanged={onChanged}
          onEnd={
            stuck.can_end
              ? () => {
                  setMoving(false);
                  setEnding(true);
                }
              : undefined
          }
        />}
      {ending && <EndIt routeId={routeId} withdraws={stuck.can_move} onClose={() => setEnding(false)} onChanged={onChanged} />}
    </div>
  );
}

/** Ending what nobody is left to change. A form is withdrawn; a document stays. */
export function EndIt({ routeId, withdraws, onClose, onChanged }: { routeId: number; withdraws: boolean; onClose: () => void; onChanged: () => void }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { addToast } = useToast();
  const id = useId();
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);

  async function end() {
    setBusy(true);
    setRefusal(null);
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/end', { params: { path: { routeId } }, body: { reason: reason.trim() } });
      if (!response.ok) {
        const said = (error as { error?: unknown } | null | undefined)?.error;
        setRefusal(!arabic && typeof said === 'string' && said !== '' ? said : t('where.end.refused', 'It can’t be ended now. Somebody may have it already: close this and look again.'));
        return;
      }
      addToast(t('where.end.done', 'It was ended.'), 'success');
      onClose();
      onChanged();
    } catch {
      setRefusal(t('where.end.failed', 'It could not be ended. Try again.'));
    } finally {
      setBusy(false);
    }
  }

  function close() {
    onClose();
    if (refusal !== null) onChanged();
  }

  return (
    <Dialog open onOpenChange={(open) => !open && close()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg" data-slot="route-end">
        <DialogHeader>
          <DialogTitle>{t('where.end.title', 'End this?')}</DialogTitle>
          <DialogDescription>
            {withdraws
              ? t('where.end.form', 'Nobody decides on it any more, and this can’t be undone. What was sent stays on record as withdrawn, with your name and the reason.')
              : t('where.end.document', 'Nobody decides on it any more. The document stays, and can be sent again. Your name and the reason stay on record.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-1">
          <label htmlFor={`${id}-reason`} className="text-sm font-medium">
            {t('where.move.reason', 'Why')}
          </label>
          <Textarea id={`${id}-reason`} dir="auto" rows={3} maxLength={MAX_REASON} value={reason} onChange={(event) => setReason(event.target.value)} />
        </div>
        {refusal !== null && (
          <p className="text-sm text-error-text" role="alert">
            {refusal}
          </p>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={close}>
            {t('subject.cancel', 'Cancel')}
          </Button>
          <Button variant="destructive" loading={busy} disabled={busy || reason.trim() === ''} onClick={() => void end()}>
            {t('where.end', 'End it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Gives a step nobody can answer to somebody; with `from`, what one person still has (WHIT-2133). */
export function MoveTo({
  routeId,
  stepId,
  toChange,
  from,
  onClose,
  onChanged,
  onEnd,
}: {
  routeId: number;
  stepId: number;
  toChange: boolean;
  from?: { itemId: number; name: string };
  onClose: () => void;
  onChanged: () => void;
  /** Where it can be ended instead, offered when nobody may take it. */
  onEnd?: () => void;
}) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { addToast } = useToast();
  const { user } = useAuth();
  const { hasPermission } = useCapabilities();
  const itemId = from?.itemId;
  const id = useId();
  const [words, setWords] = useState('');
  const [choices, setChoices] = useState<Choices | null>(null);
  const [failed, setFailed] = useState(false);
  // Nobody at all may take it, whatever is searched for.
  const [nobody, setNobody] = useState(false);
  const [chosen, setChosen] = useState<{ id: number; name: string } | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);

  useEffect(() => {
    let current = true;
    const wait = setTimeout(
      () => {
        void (async () => {
          try {
            const { data, response } = await api.GET('/api/v1/routes/{routeId}/move-to', { params: { path: { routeId }, query: { ...(words.trim() === '' ? {} : { q: words.trim() }), ...(itemId === undefined ? {} : { item_id: itemId }) } } });
            if (!current) return;
            setFailed(!response.ok || data === undefined);
            setChoices(response.ok && data !== undefined ? data.data : null);
            setNobody(response.ok && data !== undefined && words.trim() === '' && data.data.people.length === 0 && !data.data.more);
          } catch {
            if (current) setFailed(true);
          }
        })();
      },
      words === '' ? 0 : SEARCH_WAIT_MS
    );
    return () => {
      current = false;
      clearTimeout(wait);
    };
  }, [routeId, itemId, words]);

  // Whoever was chosen stays in the list while the search changes.
  const people = choices === null ? [] : chosen !== null && !choices.people.some((one) => one.id === chosen.id) ? [chosen, ...choices.people] : choices.people;

  async function move() {
    if (chosen === null) return;
    const wrong = t('where.move.failed', 'It could not be moved. Try again.');
    setBusy(true);
    setRefusal(null);
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/move-to', {
        params: { path: { routeId } },
        body: { step_id: stepId, profile_id: chosen.id, reason: reason.trim(), ...(itemId === undefined ? {} : { item_id: itemId }) },
      });
      if (!response.ok) {
        const said = (error as { error?: unknown } | null | undefined)?.error;
        setRefusal(!arabic && typeof said === 'string' && said !== '' ? said : t('where.move.refused', 'It can’t go to them now. Somebody may have it already: close this and look again.'));
        return;
      }
      addToast(
        chosen.id === user?.id ? t('where.move.doneToYou', 'It is with you now.') : t('where.move.done', 'Moved to {name}. They were told.', { name: chosen.name }),
        'success'
      );
      onClose();
      onChanged();
    } catch {
      setRefusal(wrong);
    } finally {
      setBusy(false);
    }
  }

  function close() {
    onClose();
    // It was refused, so what the page shows is old.
    if (refusal !== null) onChanged();
  }

  return (
    <Dialog open onOpenChange={(open) => !open && close()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-lg" data-slot="route-move-to">
        <DialogHeader>
          <DialogTitle>{from === undefined ? t('where.move', 'Move it to somebody') : t('where.handOver.title', 'Hand over from {name}', { name: from.name === '' ? t('where.somebody', 'Somebody') : from.name })}</DialogTitle>
          <DialogDescription>
            {toChange
              ? t('where.move.change', 'They can read and change all the answers, and send it again. The record shows who wrote what, your name and the reason.')
              : from !== undefined
              ? t('where.handOver.body', 'The new person answers it instead, and can read everything on it. The person who has it and whoever sent it are told, without the reason. Your name and the reason stay on record.')
              : t('where.move.body', 'They decide this step instead, and can read everything on it. Your name and the reason stay on record.')}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <SearchField
              inPlace
              value={words}
              onValueChange={setWords}
              label={t('where.move.search', 'Search people by name')}
              placeholder={t('where.move.search', 'Search people by name')}
              clearLabel={t('where.move.clear', 'Clear the search')}
            />
            {failed ? (
              <p className="text-sm text-error-text" role="alert">{t('where.move.noList', 'The people could not be loaded. Close this and try again.')}</p>
            ) : choices === null ? (
              <p className="text-sm text-muted-foreground" role="status">{t('where.move.loading', 'Loading people')}</p>
            ) : nobody && chosen === null ? (
              <div className="space-y-3">
                <p className="text-sm text-muted-foreground" role="status">
                  {t('where.move.nobodyHere', 'Nobody here may take it: the others sent it, dealt with it already, or are left out of this step. Somebody new can.')}
                </p>
                <div className="flex flex-wrap gap-2 max-sm:flex-col">
                  {hasPermission('users:write') && (
                    <Button variant="outline" className="max-sm:h-12" asChild>
                      <Link href="/admin/users">{t('where.move.invite', 'Invite somebody')}</Link>
                    </Button>
                  )}
                  {onEnd !== undefined && (
                    <Button variant="outline" className="max-sm:h-12" onClick={onEnd}>
                      {t('where.end', 'End it')}
                    </Button>
                  )}
                </div>
              </div>
            ) : people.length === 0 ? (
              <p className="text-sm text-muted-foreground" role="status">{t('where.move.nobody', 'Nobody found who can take it.')}</p>
            ) : (
              <RadioGroup
                value={chosen === null ? '' : String(chosen.id)}
                onValueChange={(value) => setChosen(people.find((one) => String(one.id) === value) ?? null)}
                className="grid max-h-64 gap-0 overflow-y-auto rounded-control border border-border"
                aria-label={t('where.move.who', 'Who takes it over')}
              >
                {people.map((one) => (
                  <label key={one.id} htmlFor={`${id}-${one.id}`} className="flex min-h-10 cursor-pointer items-center gap-2 px-3 text-sm max-sm:min-h-12">
                    <RadioGroupItem id={`${id}-${one.id}`} value={String(one.id)} />
                    <bdi>{one.name}</bdi>
                  </label>
                ))}
              </RadioGroup>
            )}
            {choices?.more === true && <p className="text-xs text-muted-foreground">{t('where.move.more', 'There are more people. Search by name to find them.')}</p>}
          </div>
          {chosen !== null && chosen.id === user?.id && (
            <p className="text-sm text-muted-foreground" role="status">
              {t('where.move.toYou', 'You are taking it yourself. The other administrators are told, and the record shows it beside your answer.')}
            </p>
          )}
          {(!nobody || chosen !== null) && (
            <div className="space-y-1">
              <label htmlFor={`${id}-reason`} className="text-sm font-medium">
                {t('where.move.reason', 'Why')}
              </label>
              <Textarea id={`${id}-reason`} dir="auto" rows={3} maxLength={MAX_REASON} value={reason} onChange={(event) => setReason(event.target.value)} />
            </div>
          )}
          {refusal !== null && (
            <p className="text-sm text-error-text" role="alert">
              {refusal}
            </p>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={close}>
            {t('subject.cancel', 'Cancel')}
          </Button>
          {(!nobody || chosen !== null) && (
            <Button loading={busy} disabled={busy || chosen === null || reason.trim() === ''} onClick={() => void move()}>
              {t('where.move.go', 'Move it')}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** What the trail says about a step given to somebody else. Never an unnamed actor: with no reason, no person did it. */
export function handedOnText(
  t: (key: string, fallback?: string, vars?: Record<string, string | number>) => string,
  arabic: boolean,
  names: string[],
  byPerson: boolean,
  toChange = false,
  from: string[] = []
): string {
  const who = names.length === 0 ? t('where.somebody', 'Somebody') : names.join(arabic ? '، ' : ', ');
  if (toChange) return t('record.trail.action.givenToChange', 'Given to {names} to change, because whoever sent it has no access any more', { names: who });
  if (byPerson && from.length > 0) return t('record.trail.action.movedFrom', 'Moved from {from} to {names}', { from: from.join(arabic ? '، ' : ', '), names: who });
  return byPerson
    ? t('record.trail.action.movedTo', 'Moved to {names}, because nobody at this step could answer', { names: who })
    : t('record.trail.action.askedInstead', 'Asked {names}, because nobody at this step could answer', { names: who });
}
