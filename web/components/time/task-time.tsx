'use client';

/**
 * Logging time on a Taskaat task opened in Whity (WHIT-1478, design section 44
 * §6, PQ.10). The time goes to the code linked to the task when there is one
 * (each accepted proposal option has its own); otherwise the person says what
 * it was for. The note starts with the task's name, so the entry says what was
 * done. Shown only to people who log time.
 */

import { useState } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { TimeEntryDialog } from '@/components/time/time-entry-dialog';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { TIME_LOG, dayKey, timeApi, type TimeCode } from '@/lib/time/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import { useTimeErrorText } from './use-time-refusal';

export interface TimedTask {
  id: string;
  short_id: string;
  title: string;
}

export function TaskTime({ task }: { task: TimedTask }) {
  const { has } = useCapabilities();
  return has(TIME_LOG) ? <TaskTimeActions task={task} /> : null;
}

function TaskTimeActions({ task }: { task: TimedTask }) {
  const t = useTranslation('admin');
  const timeErrorText = useTimeErrorText();
  const localName = useLocalName();
  const toast = useToast();
  const codes = useFetch(() => timeApi.codes(), []);
  const [chosen, setChosen] = useState<number | null>(null);
  const [logging, setLogging] = useState(false);
  const [starting, setStarting] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const list: TimeCode[] = codes.data ?? [];
  const linked = list.find((c) => c.taskaat_task_ref === task.id || c.taskaat_task_ref === task.short_id) ?? null;
  const code = linked ?? list.find((c) => c.id === chosen) ?? list[0] ?? null;
  const note = `${task.short_id} ${task.title}`.slice(0, 1000);

  const start = async () => {
    if (!code) return;
    setStarting(true);
    setProblem(null);
    try {
      await timeApi.start(code.id, note);
      toast.addToast(t('time.task.started', 'The timer is running. Stop it on My time.'), 'success');
    } catch (e) {
      setProblem(timeErrorText(e));
    } finally {
      setStarting(false);
    }
  };

  // A panel about a task says nothing about time when the codes can't be read: My time explains that.
  if (codes.error || !code) return null;

  return (
    <section aria-labelledby="task-time" className="space-y-2" data-testid="task-time">
      <h3 id="task-time" className="text-sm font-semibold">
        {t('time.task.title', 'Your time')}
      </h3>
      <div className="flex flex-wrap items-center gap-2">
        {linked ? (
          <span className="text-sm">{localName(linked.names, linked.name)}</span>
        ) : (
          <Select value={String(code.id)} onValueChange={(v) => setChosen(Number(v))}>
            <SelectTrigger aria-label={t('time.form.code', 'What it was for')} data-testid="task-time-code">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {list.map((c) => (
                <SelectItem key={c.id} value={String(c.id)}>
                  {localName(c.names, c.name)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}
        <Button type="button" variant="outline" size="sm" onClick={() => setLogging(true)} data-testid="task-time-log">
          <Icon name="clock" />
          {t('time.new', 'Log time')}
        </Button>
        <Button type="button" variant="outline" size="sm" loading={starting} onClick={() => void start()} data-testid="task-time-start">
          <Icon name="play" />
          {t('time.task.start', 'Start a timer')}
        </Button>
      </div>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {logging && (
        <TimeEntryDialog
          day={dayKey(new Date())}
          codes={list}
          startCode={code.id}
          startNote={note}
          onOpenChange={setLogging}
          onSaved={() => {
            setLogging(false);
            toast.addToast(t('time.task.logged', 'Time logged.'), 'success');
          }}
        />
      )}
    </section>
  );
}
