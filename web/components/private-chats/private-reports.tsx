'use client';

/**
 * Reported messages (WHIT-1745, design section 51 §8), for the managers of a
 * group and the people who hold `chat:moderate`. They see the message with up
 * to five before it and nothing else of the chat, so nothing here leads into it.
 * The server leaves out every report that names the reader.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Skeleton } from '@whity/ui/skeleton';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { AdminHeader } from '@/components/admin/admin-header';
import { MessageAttachments } from '@/components/chat/attachments';
import { ChatError } from '@/components/chat/chat-api';
import { MessageBody } from '@/components/chat/message-parts';
import { AccessDenied } from '@/components/ui/access-denied';
import { nameInSentence } from '@/lib/chat-format';
import { cn } from '@/lib/utils';
import { privateChatApi, SESSION_BASE, type PrivateChatApi, type PrivateReport, type PrivateReportDetail, type ReportAction, type StopFor } from './private-chat-api';
import { privateErrorText, reasonLabel, usePrivateName } from './words';

export function PrivateReports({ selected, onSelect }: { selected: number | null; onSelect: (id: number | null) => void }) {
  const t = useTranslation('chat');
  const api = useMemo(() => privateChatApi(SESSION_BASE), []);
  const { dateTime } = useDateDisplay();
  const nameOf = usePrivateName();
  const [handledToo, setHandledToo] = useState(false);
  const [reports, setReports] = useState<PrivateReport[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notMine, setNotMine] = useState(false);
  const asked = useRef(0);

  const load = useCallback(async () => {
    const mine = ++asked.current;
    try {
      const all = await api.reports(handledToo);
      if (mine !== asked.current) return;
      setReports(all);
      setError(null);
    } catch (e) {
      if (mine !== asked.current) return;
      if (e instanceof ChatError && [401, 403, 404].includes(e.status)) setNotMine(true);
      else setError(privateErrorText(t, e, t('private.reports.failed', 'The reports didn’t load. Check your connection and try again.')));
    }
  }, [api, handledToo, t]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the server's answer, once it is here
    void load();
  }, [load]);

  if (notMine) return <AccessDenied description={t('private.reports.denied', 'Reported messages are for the people who handle them.')} />;

  return (
    <div data-testid="private-reports">
      <AdminHeader
        title={t('private.reports.title', 'Reported messages')}
        description={t('private.reports.description', 'You see each reported message with up to five before it, and nothing else of the chat. A report that names you goes to somebody else.')}
      />
      <div className="flex min-h-96 overflow-hidden rounded-card border border-border bg-card max-sm:-mx-4 max-sm:rounded-none max-sm:border-x-0">
        <nav aria-label={t('private.reports.title', 'Reported messages')} className={cn('w-full shrink-0 border-e border-border md:w-[21.25rem]', selected !== null && 'hidden md:block')}>
          <label className="flex min-h-12 cursor-pointer items-center gap-3 border-b border-border px-4 text-sm">
            <Switch checked={handledToo} onCheckedChange={setHandledToo} />
            {t('private.reports.handledToo', 'Show handled ones too')}
          </label>
          {error !== null ? (
            <div className="p-4">
              <AreaError message={error} retryLabel={t('action.retry', 'Try again')} onRetry={() => void load()} />
            </div>
          ) : reports === null ? (
            <div className="grid gap-3 p-4" aria-busy="true">
              <Skeleton className="h-14 w-full" />
              <Skeleton className="h-14 w-full" />
            </div>
          ) : reports.length === 0 ? (
            <EmptyFirstTime
              icon="check"
              title={t('private.reports.none', 'Nothing to look at')}
              description={t('private.reports.noneBody', 'When somebody reports a message, and you may handle it, it shows here and in your Inbox.')}
            />
          ) : (
            <ul>
              {reports.map((r) => (
                <li key={r.id}>
                  <button
                    type="button"
                    aria-current={r.id === selected}
                    className={cn('grid min-h-16 w-full gap-0.5 border-b border-border px-4 py-2.5 text-start hover:bg-muted/60', r.id === selected && 'bg-muted')}
                    onClick={() => onSelect(r.id)}
                    data-testid="private-report-row"
                  >
                    <span className="flex items-center gap-2">
                      <span className="min-w-0 flex-1 truncate font-medium">{reasonLabel(t, r.reason)}</span>
                      <Badge variant={r.outcome === null ? 'warning' : 'secondary'}>{r.outcome === null ? t('private.reports.waiting', 'To handle') : t('private.reports.handled', 'Handled')}</Badge>
                    </span>
                    <span className="truncate text-sm text-muted-foreground">
                      {[nameInSentence(r.about?.name ?? ''), r.group ? nameInSentence(nameOf(r.group)) : t('private.reports.direct', 'One to one')].filter(Boolean).join(' · ')}
                    </span>
                    <span className="text-sm text-muted-foreground">
                      <bdi>{dateTime(r.created_at)}</bdi>
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </nav>
        {selected === null ? (
          <p className="hidden flex-1 place-content-center p-6 text-center text-sm text-muted-foreground md:grid">{t('private.reports.choose', 'Choose a report to read it.')}</p>
        ) : (
          <Report key={selected} api={api} id={selected} onBack={() => onSelect(null)} onChanged={() => void load()} />
        )}
      </div>
    </div>
  );
}

function outcomeLine(t: TranslateFn, action: string): string {
  switch (action) {
    case 'remove':
      return t('private.outcome.remove', 'The message was removed');
    case 'stop':
      return t('private.outcome.stop', 'The person was stopped from writing');
    case 'close':
      return t('private.outcome.close', 'The chat was closed');
    default:
      return t('private.outcome.dismissed', 'Nothing was wrong, so nothing changed');
  }
}

/** What an earlier wording of the reported message is, and until when it stood. */
function wasLine(t: TranslateFn, was: 'changed' | 'taken_back' | 'removed', time: string): string {
  switch (was) {
    case 'changed':
      return t('private.reports.wasChanged', 'Before it was changed, {time}', { time });
    case 'taken_back':
      return t('private.reports.wasTakenBack', 'Taken back, {time}', { time });
    default:
      return t('private.reports.wasRemoved', 'Removed, {time}', { time });
  }
}

function Report({ api, id, onBack, onChanged }: { api: PrivateChatApi; id: number; onBack: () => void; onChanged: () => void }) {
  const t = useTranslation('chat');
  const { dateTime } = useDateDisplay();
  const nameOf = usePrivateName();
  const [report, setReport] = useState<PrivateReportDetail | null>(null);
  const [failed, setFailed] = useState<{ text: string; gone: boolean } | null>(null);
  const [actions, setActions] = useState<ReportAction[]>([]);
  const [stopFor, setStopFor] = useState<StopFor>('day');
  const [asking, setAsking] = useState<'decide' | 'dismiss' | 'open' | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(async () => {
    try {
      setReport(await api.reportDetail(id));
      setFailed(null);
    } catch (e) {
      setFailed({ text: privateErrorText(t, e, t('private.reports.openFailed', 'This report didn’t open. Check your connection and try again.')), gone: e instanceof ChatError && e.status === 404 });
    }
  }, [api, id, t]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the server's answer, once it is here
    void load();
  }, [load]);

  const back = (
    <Button variant="ghost" size="sm" className="justify-self-start max-sm:min-h-12 md:hidden" onClick={onBack}>
      <Icon name="chevron-left" size={18} />
      {t('private.reports.back', 'All reports')}
    </Button>
  );
  if (failed !== null) {
    return (
      <section className="grid flex-1 content-start gap-4 p-4 sm:p-6">
        {back}
        {failed.gone ? (
          <EmptyFirstTime
            icon="lock"
            title={t('private.reports.gone', 'This report isn’t for you')}
            description={t('private.reports.goneBody', 'It names you, or you no longer handle reports for this chat.')}
          />
        ) : (
          <AreaError message={failed.text} retryLabel={t('action.retry', 'Try again')} onRetry={() => void load()} />
        )}
      </section>
    );
  }
  if (report === null) {
    return (
      <section className="grid flex-1 content-start gap-3 p-6" aria-busy="true">
        <Skeleton className="h-10 w-2/3" />
        <Skeleton className="h-48 w-full" />
      </section>
    );
  }

  const left = t('private.reports.somebody', 'Somebody who has left');
  const about = report.about?.name ?? left;
  const run = async (what: () => Promise<PrivateReportDetail>) => {
    setNotice(null);
    try {
      setReport(await what());
      onChanged();
    } catch (e) {
      setNotice(privateErrorText(t, e, t('private.error.change', 'That wasn’t saved. Try again.')));
      // Somebody else may have handled it meanwhile.
      if (e instanceof ChatError && e.status === 409) void load();
    } finally {
      setAsking(null);
    }
  };
  // Taken back or removed before it was reported: only its earlier words are here.
  const gone = report.messages.length > 0 && report.messages.every((m) => m.message_id !== report.message_id || m.was !== null);
  const offered: [ReportAction, string][] = gone ? [] : [['remove', t('private.decide.remove', 'Remove the message for everybody')]];
  if (report.type === 'direct') offered.push(['close', t('private.decide.close', 'Close this chat: nobody writes in it, both can read it')]);
  else if (report.about !== null) offered.push(['stop', t('private.decide.stop', 'Stop {name} from writing in this group', { name: nameInSentence(about) })]);
  const howLong: [StopFor, string][] = [
    ['day', t('private.stop.day', 'For 1 day')],
    ['week', t('private.stop.week', 'For 1 week')],
    ['undone', t('private.stop.undone', 'Until a manager lets them')],
  ];
  const error = notice !== null && (
    <p role="alert" className="text-sm text-error-text">
      {notice}
    </p>
  );

  return (
    <section aria-label={reasonLabel(t, report.reason)} className="grid min-w-0 flex-1 content-start gap-5 p-4 sm:p-6" data-testid="private-report">
      {back}
      <header className="grid gap-1">
        <h2 className="text-lg font-semibold">{reasonLabel(t, report.reason)}</h2>
        <p className="text-sm text-muted-foreground">
          {[report.group ? nameInSentence(nameOf(report.group)) : t('private.reports.direct', 'One to one'), t('private.reports.about', 'About {name}', { name: nameInSentence(about) })].join(' · ')}
        </p>
        <p className="text-sm text-muted-foreground">
          {t('private.reports.by', 'Reported by {name}, {time}', { name: nameInSentence(report.reported_by?.name ?? left), time: dateTime(report.created_at) ?? '' })}
        </p>
        {report.note !== null && (
          <blockquote dir="auto" className="mt-2 border-s-2 border-border ps-3 text-start">
            {report.note}
          </blockquote>
        )}
      </header>

      {report.outcome === null ? (
        <>
          <ol className="grid gap-3" aria-label={t('private.reports.messages', 'The reported message and those before it')}>
            {report.messages.map((m, i) => {
              const it = m.message_id === report.message_id;
              return (
                // The reported message is there once for every wording it had.
                <li key={i} className={cn('grid gap-1 rounded-card border border-border p-3', it ? 'bg-card ring-2 ring-ring' : 'bg-muted/40')} data-testid={it ? 'private-reported-message' : undefined}>
                  <span className="flex flex-wrap items-center gap-2 text-sm">
                    <strong className="font-semibold">{m.author?.name ?? left}</strong>
                    <bdi className="text-muted-foreground">{dateTime(m.sent_at)}</bdi>
                    {it && <Badge variant="warning">{t('private.reports.this', 'Reported')}</Badge>}
                    {m.was !== null && <Badge variant="secondary">{wasLine(t, m.was, dateTime(m.until) ?? '')}</Badge>}
                  </span>
                  {m.body !== '' && <MessageBody text={m.body} mentions={[]} />}
                  <MessageAttachments t={t} attachments={m.files.map((f) => ({ ...f, width: null, height: null, duration_ms: null, transcript: null, message_id: m.message_id, url: api.reportFileUrl(id, f.id) }))} />
                </li>
              );
            })}
          </ol>

          <div role="group" aria-label={t('private.decide.title', 'What should happen?')} className="grid gap-1 border-t border-border pt-4">
            <p aria-hidden="true" className="font-semibold">
              {t('private.decide.title', 'What should happen?')}
            </p>
            {gone && <p className="text-sm text-muted-foreground">{t('private.reports.isGone', 'The message isn’t in the chat any more, so there is nothing to remove.')}</p>}
            {offered.map(([action, label]) => (
              <label key={action} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm max-sm:min-h-12 max-sm:text-lg">
                <Checkbox checked={actions.includes(action)} onCheckedChange={(on) => setActions((now) => (on === true ? [...now, action] : now.filter((a) => a !== action)))} />
                {label}
              </label>
            ))}
            {actions.includes('stop') && (
              <RadioGroup value={stopFor} onValueChange={(v) => setStopFor(v as StopFor)} aria-label={t('private.stop.howLong', 'For how long')} className="grid gap-1 ps-7">
                {howLong.map(([value, label]) => (
                  <label key={value} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm max-sm:min-h-12 max-sm:text-lg">
                    <RadioGroupItem value={value} />
                    {label}
                  </label>
                ))}
              </RadioGroup>
            )}
          </div>
          {error}
          <div className="flex flex-wrap gap-2 max-sm:[&_button]:min-h-12 max-sm:[&_button]:flex-1">
            <Button disabled={actions.length === 0} onClick={() => setAsking('decide')}>
              {t('private.decide.do', 'Do this')}
            </Button>
            <Button variant="outline" onClick={() => setAsking('dismiss')}>
              {t('private.decide.dismiss', 'Nothing is wrong')}
            </Button>
          </div>
        </>
      ) : (
        <div className="grid gap-2 rounded-card border border-border bg-muted/40 p-4" data-testid="private-report-outcome">
          <ul className="grid gap-1">
            {report.outcome.map((action) => (
              <li key={action}>{outcomeLine(t, action)}</li>
            ))}
          </ul>
          <p className="text-sm text-muted-foreground">
            {t('private.reports.handledBy', 'Handled by {name}, {time}. The copy of the messages was deleted.', { name: nameInSentence(report.decided_by ?? left), time: dateTime(report.decided_at) ?? '' })}
          </p>
          {error}
          {report.can_open_again && (
            <Button variant="outline" className="justify-self-start max-sm:min-h-12" onClick={() => setAsking('open')}>
              {t('private.openAgain', 'Open this chat again')}
            </Button>
          )}
        </div>
      )}

      <ConfirmAction
        open={asking !== null}
        onOpenChange={(open) => !open && setAsking(null)}
        title={
          asking === 'open'
            ? t('private.decide.openTitle', 'Open this chat again?')
            : asking === 'dismiss'
              ? t('private.decide.dismissTitle', 'Finish without changing anything?')
              : t('private.decide.confirmTitle', 'Finish this report?')
        }
        description={
          asking === 'open'
            ? t('private.decide.openBody', 'Both can write in it again. What was removed stays removed.')
            : asking === 'dismiss'
              ? t('private.decide.dismissBody', 'The message stays. Whoever reported it sees that it was handled, and the copy you are reading is deleted.')
              : actions.includes('remove')
                ? t('private.decide.confirmRemove', 'A removed message can’t be brought back. Whoever reported it sees that it was handled, and the copy you are reading is deleted.')
                : t('private.decide.confirmBody', 'Whoever reported it sees that it was handled, and the copy you are reading is deleted.')
        }
        confirmLabel={asking === 'open' ? t('private.openAgain', 'Open this chat again') : asking === 'dismiss' ? t('private.decide.dismiss', 'Nothing is wrong') : t('private.decide.do', 'Do this')}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant={asking === 'decide' && actions.includes('remove') ? 'destructive' : 'default'}
        onConfirm={() => run(() => (asking === 'open' ? api.openAfterReport(id) : asking === 'dismiss' ? api.decide(id, []) : api.decide(id, actions, actions.includes('stop') ? stopFor : undefined)))}
      />
    </section>
  );
}
