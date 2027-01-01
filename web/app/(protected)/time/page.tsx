'use client';

/**
 * /time, Work › My time (WHIT-1466, design section 44 §6, PQ.10): a person's
 * own time for one week. A timer on top (start on a code, stop), the week as
 * a grid of codes by days with the totals and the billable part, and the
 * week's entries, each opening to change or delete. The one filled button is
 * Log time. On a phone the grid becomes one row per day.
 *
 * The week starts on the workspace's calendar `week_start`. Section 21's list
 * page until the brand team's card arrives.
 */

import { useEffect, useMemo, useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { TimeEntryDialog } from '@/components/time/time-entry-dialog';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { TIME_LOG, dayKey, hoursMinutes, timeApi, weekOf, type TimeEntry } from '@/lib/time/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useTimeErrorText } from '@/components/time/use-time-refusal';

const WEEK_DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

export default function MyTimePage() {
  const t = useTranslation('admin');
  const timeErrorText = useTimeErrorText();
  const localName = useLocalName();
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const [anchor, setAnchor] = useState(() => new Date());
  const [firstDay, setFirstDay] = useState(1);
  const [editing, setEditing] = useState<TimeEntry | 'new' | null>(null);
  const [timerCode, setTimerCode] = useState<number | null>(null);
  const [timerBusy, setTimerBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());

  useEffect(() => {
    void api.GET('/api/v1/calendar/settings').then((r) => {
      const start = (r.data as { data?: { week_start?: string } } | undefined)?.data?.week_start;
      const index = start ? WEEK_DAYS.indexOf(start) : -1;
      if (index >= 0) setFirstDay(index);
    });
  }, []);

  const days = useMemo(() => weekOf(anchor, firstDay), [anchor, firstDay]);
  const codes = useFetch(() => timeApi.codes(), []);
  const entries = useFetch(() => timeApi.entries(days[0], days[6]), [days[0], days[6]]);
  const timer = useFetch(() => timeApi.timer(), []);

  // The running timer's minutes move on while the page is open.
  useEffect(() => {
    if (!timer.data) return;
    const id = window.setInterval(() => setNow(Date.now()), 30000);
    return () => window.clearInterval(id);
  }, [timer.data]);

  if (!accessLoading && !has(TIME_LOG)) {
    return <NoAccess area={t('time.area', 'your time')} permission={TIME_LOG} />;
  }

  const list = entries.data?.data ?? [];
  const today = dayKey(new Date());
  const byCode = new Map<number, { name: string; perDay: Record<string, number>; total: number }>();
  const perDay: Record<string, number> = {};
  for (const e of list) {
    const row = byCode.get(e.time_code_id) ?? { name: localName(e.code_names, e.code_name), perDay: {}, total: 0 };
    row.perDay[e.work_date] = (row.perDay[e.work_date] ?? 0) + e.minutes;
    row.total += e.minutes;
    byCode.set(e.time_code_id, row);
    perDay[e.work_date] = (perDay[e.work_date] ?? 0) + e.minutes;
  }
  const rows = [...byCode.entries()];
  const total = entries.data?.total_minutes ?? 0;
  const billable = entries.data?.billable_minutes ?? 0;
  const shift = (weeks: number) => setAnchor((a) => new Date(a.getFullYear(), a.getMonth(), a.getDate() + weeks * 7));
  const refresh = () => {
    entries.refetch();
    timer.refetch();
  };

  const startTimer = async () => {
    const code = timerCode ?? codes.data?.[0]?.id ?? null;
    if (code === null) return;
    setTimerBusy(true);
    setProblem(null);
    try {
      await timeApi.start(code);
      setNow(Date.now());
      refresh();
    } catch (e) {
      setProblem(timeErrorText(e));
    } finally {
      setTimerBusy(false);
    }
  };

  const stopTimer = async () => {
    setTimerBusy(true);
    setProblem(null);
    try {
      await timeApi.stop();
      refresh();
    } catch (e) {
      setProblem(timeErrorText(e));
    } finally {
      setTimerBusy(false);
    }
  };

  const running = timer.data ?? null;
  const runningMinutes = running?.running_since ? Math.max(0, Math.floor((now - Date.parse(running.running_since.replace(' ', 'T') + 'Z')) / 60000)) : 0;

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('time.title', 'My time')}
        description={t('time.description', 'The hours you work, against what they were for. Billable time sets the hourly rate proposals are priced at.')}
        action={
          <Button onClick={() => setEditing('new')} disabled={!codes.data} data-testid="time-new">
            <Icon name="plus" />
            {t('time.new', 'Log time')}
          </Button>
        }
      />

      <section className="flex flex-wrap items-end gap-3 rounded-lg border p-4" aria-label={t('time.timer.label', 'Timer')} data-testid="time-timer">
        {running ? (
          <>
            <div className="me-auto">
              <p className="text-sm text-muted-foreground">{t('time.timer.running', 'Running')}</p>
              <p className="font-medium">
                <UserText>{localName(running.code_names, running.code_name)}</UserText>{' '}
                <bdi dir="ltr" className="font-mono">
                  {hoursMinutes(runningMinutes)}
                </bdi>
              </p>
            </div>
            <Button variant="outline" onClick={() => void stopTimer()} loading={timerBusy} data-testid="time-stop">
              <Icon name="square" />
              {t('time.timer.stop', 'Stop')}
            </Button>
          </>
        ) : (
          <>
            <div className="w-full space-y-1.5 sm:w-64">
              <label htmlFor="timer-code" className="text-sm font-medium">
                {t('time.timer.code', 'Start a timer on')}
              </label>
              <Select value={String(timerCode ?? codes.data?.[0]?.id ?? '')} onValueChange={(v) => setTimerCode(Number(v))}>
                <SelectTrigger id="timer-code" data-testid="timer-code">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {(codes.data ?? []).map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {localName(c.names, c.name)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <Button variant="outline" onClick={() => void startTimer()} loading={timerBusy} disabled={!codes.data} data-testid="time-start">
              <Icon name="play" />
              {t('time.timer.start', 'Start')}
            </Button>
          </>
        )}
      </section>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <div className="flex flex-wrap items-center gap-2">
        <Button variant="outline" size="sm" onClick={() => shift(-1)} aria-label={t('time.week.previous', 'Previous week')}>
          <Icon name="chevron-left" />
        </Button>
        <Button variant="outline" size="sm" onClick={() => setAnchor(new Date())}>
          {t('time.week.this', 'This week')}
        </Button>
        <Button variant="outline" size="sm" onClick={() => shift(1)} aria-label={t('time.week.next', 'Next week')}>
          <Icon name="chevron-right" />
        </Button>
        <span className="ms-2 font-medium">
          {dates.calendarLabel(days[0], 'dayMonth')} – {dates.calendarLabel(days[6], 'dayMonth')}
        </span>
        <span className="ms-auto text-sm text-muted-foreground" data-testid="time-week-total">
          {t('time.week.total', 'Week: {total}, billable {billable}', { total: hoursMinutes(total), billable: hoursMinutes(billable) })}
        </span>
      </div>

      {entries.error ? (
        <LoadProblem forbidden={entries.forbidden} message={t('time.error.list', 'Your time could not be loaded.')} onRetry={entries.refetch} area={t('time.area', 'your time')} />
      ) : (
        <>
          {/* Desktop: codes by days. */}
          <div className="hidden overflow-x-auto rounded-lg border sm:block">
            <table className="w-full text-sm" data-testid="time-grid">
              <thead>
                <tr className="border-b bg-muted/40">
                  <th className="h-12 px-3 text-start font-medium">{t('time.grid.code', 'For')}</th>
                  {days.map((d) => (
                    <th key={d} className={`h-12 px-3 text-end font-medium ${d === today ? 'text-primary' : ''}`}>
                      {dates.calendarLabel(d, 'weekdayDay')}
                    </th>
                  ))}
                  <th className="h-12 px-3 text-end font-medium">{t('time.grid.total', 'Total')}</th>
                </tr>
              </thead>
              <tbody>
                {rows.length === 0 ? (
                  <tr>
                    <td colSpan={9} className="px-3 py-8 text-center text-muted-foreground">
                      {entries.loading ? t('time.loading', 'Loading…') : t('time.empty', 'No time logged this week. Log time, or start the timer.')}
                    </td>
                  </tr>
                ) : (
                  rows.map(([id, row]) => (
                    <tr key={id} className="h-12 border-b">
                      <td className="px-3">
                        <UserText>{row.name}</UserText>
                      </td>
                      {days.map((d) => (
                        <td key={d} className="px-3 text-end font-mono">
                          <bdi dir="ltr">{row.perDay[d] ? hoursMinutes(row.perDay[d]) : ''}</bdi>
                        </td>
                      ))}
                      <td className="px-3 text-end font-mono font-medium">
                        <bdi dir="ltr">{hoursMinutes(row.total)}</bdi>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
              {rows.length > 0 && (
                <tfoot>
                  <tr className="h-12 bg-muted/40 font-medium">
                    <td className="px-3">{t('time.grid.day', 'Day')}</td>
                    {days.map((d) => (
                      <td key={d} className="px-3 text-end font-mono">
                        <bdi dir="ltr">{perDay[d] ? hoursMinutes(perDay[d]) : ''}</bdi>
                      </td>
                    ))}
                    <td className="px-3 text-end font-mono">
                      <bdi dir="ltr">{hoursMinutes(total)}</bdi>
                    </td>
                  </tr>
                </tfoot>
              )}
            </table>
          </div>

          {/* Every entry of the week, newest first; on a phone this is the whole view, by day. */}
          <section className="space-y-4" aria-label={t('time.entries', 'Entries')}>
            {days
              .slice()
              .reverse()
              .filter((d) => list.some((e) => e.work_date === d))
              .map((d) => (
                <div key={d} className="space-y-1">
                  <h2 className="flex items-center justify-between text-sm font-medium">
                    <span>{dates.calendarLabel(d, 'fullDate')}</span>
                    <bdi dir="ltr" className="font-mono">
                      {hoursMinutes(perDay[d] ?? 0)}
                    </bdi>
                  </h2>
                  <ul className="divide-y rounded-lg border">
                    {list
                      .filter((e) => e.work_date === d)
                      .map((e) => (
                        <li key={e.id}>
                          <button
                            type="button"
                            className="flex min-h-12 w-full items-center gap-3 px-3 py-2 text-start hover:bg-muted/40"
                            onClick={() => setEditing(e)}
                            disabled={e.running_since !== null}
                            data-testid="time-entry"
                          >
                            <span className="flex-1">
                              <UserText className="block">{localName(e.code_names, e.code_name)}</UserText>
                              {e.note !== '' && <UserText className="block text-sm text-muted-foreground">{e.note}</UserText>}
                            </span>
                            {e.running_since !== null ? (
                              <span className="text-sm text-primary">{t('time.timer.running', 'Running')}</span>
                            ) : e.billable ? (
                              <span className="text-sm text-muted-foreground">{t('time.billable', 'Billable')}</span>
                            ) : null}
                            {e.locked && <Icon name="lock" className="text-muted-foreground" aria-label={t('time.locked', 'Locked')} />}
                            <bdi dir="ltr" className="font-mono">
                              {hoursMinutes(e.minutes)}
                            </bdi>
                          </button>
                        </li>
                      ))}
                  </ul>
                </div>
              ))}
            {list.length === 0 && !entries.loading && (
              <p className="text-center text-sm text-muted-foreground sm:hidden">{t('time.empty', 'No time logged this week. Log time, or start the timer.')}</p>
            )}
          </section>
        </>
      )}

      {editing !== null && codes.data && (
        <TimeEntryDialog
          entry={editing === 'new' ? undefined : editing}
          day={days.includes(today) ? today : days[0]}
          codes={codes.data}
          onOpenChange={(open) => {
            if (!open) setEditing(null);
          }}
          onSaved={() => {
            setEditing(null);
            refresh();
          }}
        />
      )}
    </div>
  );
}
