'use client';

/**
 * Making, changing, checking in on and closing a goal (WHIT-1512, design
 * section 48 §3). A goal is one sentence, an owner, a period and a way to tell
 * it is reached, so the form asks for each; progress from a KPI takes a
 * target in the KPI's own unit.
 */

import { useState } from 'react';
import { LoadProblem } from '@/components/load-problem';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { useLocalName } from '@/components/crm/deal-bits';
import { useFetch } from '@/hooks/useFetch';
import { goalsApi, type GoalChoices, type GoalRecord, type GoalRequest } from '@/lib/goals/api';
import { dayKey } from '@/lib/time/api';
import { Button } from '@whity/ui/button';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { Choice, Field, NONE, NumberField, Shell, plainNumber, useProblem } from './kpi-dialogs';

type Props = { onOpenChange: (open: boolean) => void; onSaved: (goal: GoalRecord) => void };

export function NewGoalDialog({ onOpenChange, onSaved, parentId }: Props & { parentId?: number }) {
  const t = useTranslation('admin');
  const choices = useFetch(() => goalsApi.choices(), []);
  if (choices.data) return <NewGoalForm choices={choices.data} onOpenChange={onOpenChange} onSaved={onSaved} parentId={parentId} />;
  return (
    <Shell title={t('goals.goal.new', 'Add a goal')} description={t('goals.goal.newHint', 'One sentence, a period, and how to tell it is reached.')} problem={null} footer={null} onOpenChange={onOpenChange} testId="goal-new-loading">
      {choices.error ? (
        <LoadProblem forbidden={choices.forbidden} message={t('goals.goal.error.choices', 'What a goal can be made of could not be loaded.')} onRetry={() => void choices.refetch()} area={t('goals.area', 'goals and KPIs')} />
      ) : (
        <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      )}
    </Shell>
  );
}

function NewGoalForm({ choices, onOpenChange, onSaved, parentId }: Props & { choices: GoalChoices; parentId?: number }) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const { busy, problem, setProblem, run } = useProblem();
  const [title, setTitle] = useState('');
  const [reason, setReason] = useState('');
  const [level, setLevel] = useState<GoalRequest['level']>(choices.levels[0] ?? 'workspace');
  const [branch, setBranch] = useState<string | undefined>(choices.branches[0] ? String(choices.branches[0].id) : undefined);
  const [person, setPerson] = useState<string | undefined>(undefined);
  const [from, setFrom] = useState<string | null>(choices.today);
  const [to, setTo] = useState<string | null>(null);
  const [source, setSource] = useState<GoalRequest['progress_from']>(choices.kpis.length > 0 ? 'kpi' : 'hand');
  const [kpiId, setKpiId] = useState<string | undefined>(undefined);
  const [start, setStart] = useState('');
  const [target, setTarget] = useState('');
  const [parent, setParent] = useState(parentId ? String(parentId) : NONE);
  const [every, setEvery] = useState<'week' | 'month'>('week');
  const kpi = choices.kpis.find((k) => String(k.id) === kpiId);

  const save = () => {
    if (title.trim() === '') return setProblem(t('goals.goal.needTitle', 'Write the goal in one sentence, such as “Ten paying companies by 31 March”.'));
    if (from === null || to === null) return setProblem(t('goals.goal.needPeriod', 'Choose when it starts and when it should be reached by.'));
    if (level === 'branch' && !branch) return setProblem(t('goals.goal.needBranch', 'Choose the branch or team.'));
    if (level === 'person' && !person) return setProblem(t('goals.goal.needPerson', 'Choose whose goal it is.'));
    if (source === 'kpi' && (!kpi || plainNumber(target) === '')) return setProblem(t('goals.goal.needKpi', 'Choose the KPI and the number it should reach.'));
    return run(async () => {
      onSaved(
        await goalsApi.create({
          title: title.trim(),
          reason: reason.trim(),
          level,
          ...(level === 'branch' ? { branch_id: Number(branch) } : {}),
          ...(level === 'person' ? { person_profile_id: Number(person) } : {}),
          parent_id: parent === NONE ? null : Number(parent),
          period_from: from,
          period_to: to,
          progress_from: source,
          ...(source === 'kpi' && kpi ? { kpi_id: kpi.id, target_value: plainNumber(target), ...(plainNumber(start) !== '' ? { start_value: plainNumber(start) } : {}) } : {}),
          check_in_every: every,
        })
      );
    });
  };

  const levels = {
    workspace: t('goals.form.company', 'The whole company'),
    branch: t('goals.goal.level.branch', 'A branch or team'),
    person: t('goals.goal.level.person', 'A person'),
  };
  const sources: Array<{ value: GoalRequest['progress_from']; label: string; hint: string }> = [
    ...(choices.kpis.length > 0 ? [{ value: 'kpi' as const, label: t('goals.goal.from.kpi', 'From a KPI'), hint: t('goals.goal.from.kpiHint', 'The way covered from where the number starts to its target') }] : []),
    { value: 'goals', label: t('goals.goal.from.goals', 'From the goals below it'), hint: t('goals.goal.from.goalsHint', 'The average of the goals that support this one') },
    { value: 'hand', label: t('goals.goal.from.hand', 'Typed at each check-in'), hint: t('goals.goal.from.handHint', 'The owner says how far it has come; the goal shows who typed it') },
  ];

  return (
    <Shell
      title={t('goals.goal.new', 'Add a goal')}
      description={t('goals.goal.newHint', 'One sentence, a period, and how to tell it is reached.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="goal-new"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="goal-save">
            {t('goals.goal.new', 'Add a goal')}
          </Button>
        </>
      }
    >
      <Input id="goal-title" label={t('goals.goal.title', 'The goal')} placeholder={t('goals.goal.titleExample', 'Ten paying companies by 31 March')} value={title} onChange={(e) => setTitle(e.target.value)} data-testid="goal-title" />
      <Field id="goal-reason" label={t('goals.goal.reason', 'Why it matters (optional)')}>
        <Textarea id="goal-reason" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
      </Field>

      <div className="grid gap-4 sm:grid-cols-2">
        {choices.levels.length > 1 && (
          <Choice id="goal-level" label={t('goals.goal.level', 'Whose goal')} value={level} onChange={(v) => setLevel(v as GoalRequest['level'])} options={choices.levels.map((l) => ({ value: l, label: levels[l] }))} />
        )}
        {level === 'branch' && (
          <Choice id="goal-branch" label={t('goals.goal.branch', 'Branch or team')} placeholder={t('goals.form.choose', 'Choose')} value={branch} onChange={setBranch} options={choices.branches.map((b) => ({ value: String(b.id), label: b.name }))} />
        )}
        {level === 'person' && (
          <Choice id="goal-person" label={t('goals.goal.person', 'Person')} placeholder={t('goals.form.choose', 'Choose')} value={person} onChange={setPerson} options={choices.people.map((p) => ({ value: String(p.profile_id), label: p.name }))} />
        )}
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        <DatePicker label={t('goals.goal.from', 'Starts')} value={from ?? undefined} onChange={(d) => setFrom(d ? dayKey(d) : null)} />
        <DatePicker label={t('goals.goal.to', 'Reach it by')} value={to ?? undefined} onChange={(d) => setTo(d ? dayKey(d) : null)} />
      </div>

      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">{t('goals.goal.progressFrom', 'How progress is counted')}</legend>
        <RadioGroup value={source} onValueChange={(v) => setSource(v as GoalRequest['progress_from'])}>
          {sources.map((s) => (
            <label key={s.value} htmlFor={`goal-source-${s.value}`} className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-[[data-state=checked]]:border-primary">
              <RadioGroupItem id={`goal-source-${s.value}`} value={s.value} className="mt-1" data-testid={`goal-source-${s.value}`} />
              <span>
                <span className="block text-sm font-medium">{s.label}</span>
                <span className="block text-sm text-muted-foreground">{s.hint}</span>
              </span>
            </label>
          ))}
        </RadioGroup>
      </fieldset>

      {source === 'kpi' && (
        <>
          <Choice id="goal-kpi" label={t('goals.goal.kpi', 'KPI')} placeholder={t('goals.form.choose', 'Choose')} value={kpiId} onChange={setKpiId} options={choices.kpis.map((k) => ({ value: String(k.id), label: localName(k.names, k.name) }))} />
          {kpi && (
            <div className="grid gap-4 sm:grid-cols-2">
              <NumberField id="goal-start" label={t('goals.goal.start', 'Starts from (its latest number if empty)')} unit={kpi.unit as 'number' | 'percent' | 'money'} currency={kpi.currency} value={start} onChange={setStart} />
              <NumberField id="goal-target" label={t('goals.goal.target', 'Should reach')} unit={kpi.unit as 'number' | 'percent' | 'money'} currency={kpi.currency} value={target} onChange={setTarget} />
            </div>
          )}
        </>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        {choices.parents.length > 0 && (
          <Choice
            id="goal-parent"
            label={t('goals.goal.parent', 'Supports')}
            value={parent}
            onChange={setParent}
            options={[{ value: NONE, label: t('goals.goal.noParent', 'No goal above it') }, ...choices.parents.map((p) => ({ value: String(p.id), label: p.title }))]}
          />
        )}
        <Choice
          id="goal-every"
          label={t('goals.goal.every', 'Check in')}
          value={every}
          onChange={(v) => setEvery(v as 'week' | 'month')}
          options={[
            { value: 'week', label: t('goals.goal.everyWeek', 'Every week') },
            { value: 'month', label: t('goals.goal.everyMonth', 'Every month') },
          ]}
        />
      </div>
    </Shell>
  );
}

export function EditGoalDialog({ goal, onOpenChange, onSaved }: Props & { goal: GoalRecord }) {
  const t = useTranslation('admin');
  const { busy, problem, setProblem, run } = useProblem();
  const [title, setTitle] = useState(goal.title);
  const [reason, setReason] = useState(goal.reason);
  const [to, setTo] = useState<string | null>(goal.period_to);
  const [target, setTarget] = useState(goal.kpi?.target ?? '');
  const [every, setEvery] = useState(goal.check_in_every);

  const save = () => {
    if (title.trim() === '' || to === null) return setProblem(t('goals.goal.needTitle', 'Write the goal in one sentence, such as “Ten paying companies by 31 March”.'));
    return run(async () => {
      onSaved(
        await goalsApi.update(goal.id, {
          title: title.trim(),
          reason: reason.trim(),
          check_in_every: every,
          ...(to !== goal.period_to ? { period_to: to } : {}),
          ...(goal.can.edit_target && plainNumber(target) !== '' && plainNumber(target) !== goal.kpi?.target ? { target_value: plainNumber(target) } : {}),
        })
      );
    });
  };

  return (
    <Shell
      title={t('goals.goal.edit', 'Change the goal')}
      description={t('goals.goal.editHint', 'A change of a date or a target is kept on the goal’s page, with who made it.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="goal-edit"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="goal-edit-save">
            {t('action.save', 'Save')}
          </Button>
        </>
      }
    >
      <Input id="goal-edit-title" label={t('goals.goal.title', 'The goal')} value={title} onChange={(e) => setTitle(e.target.value)} />
      <Field id="goal-edit-reason" label={t('goals.goal.reason', 'Why it matters (optional)')}>
        <Textarea id="goal-edit-reason" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <DatePicker label={t('goals.goal.to', 'Reach it by')} value={to ?? undefined} onChange={(d) => setTo(d ? dayKey(d) : null)} />
        <Choice
          id="goal-edit-every"
          label={t('goals.goal.every', 'Check in')}
          value={every}
          onChange={(v) => setEvery(v as 'week' | 'month')}
          options={[
            { value: 'week', label: t('goals.goal.everyWeek', 'Every week') },
            { value: 'month', label: t('goals.goal.everyMonth', 'Every month') },
          ]}
        />
        {goal.can.edit_target && goal.kpi && (
          <NumberField id="goal-edit-target" label={t('goals.goal.target', 'Should reach')} unit={goal.kpi.unit} currency={goal.kpi.currency} value={target} onChange={setTarget} />
        )}
      </div>
    </Shell>
  );
}

export function CheckInDialog({ goal, onOpenChange, onSaved }: Props & { goal: GoalRecord }) {
  const t = useTranslation('admin');
  const { busy, problem, setProblem, run } = useProblem();
  const [view, setView] = useState<'on_track' | 'unsure' | 'off_track'>('on_track');
  const [body, setBody] = useState('');
  const [progress, setProgress] = useState('');
  const hand = goal.progress_from === 'hand';

  const save = () => {
    if (body.trim() === '') return setProblem(t('goals.checkIn.needBody', 'Write a sentence or two: what moved, and what is in the way.'));
    return run(async () => {
      onSaved(await goalsApi.checkIn(goal.id, { view, body: body.trim(), ...(hand && plainNumber(progress) !== '' ? { progress: plainNumber(progress) } : {}) }));
    });
  };

  const views = [
    { value: 'on_track' as const, label: t('goals.view.onTrack', 'On track') },
    { value: 'unsure' as const, label: t('goals.view.unsure', 'Not sure') },
    { value: 'off_track' as const, label: t('goals.view.offTrack', 'Off track') },
  ];

  return (
    <Shell
      title={t('goals.checkIn.title', 'Check in')}
      description={t('goals.checkIn.hint', 'Your view is shown beside the counted verdict, so neither hides the other.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="goal-check-in"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="goal-check-in-save">
            {t('goals.checkIn.save', 'Save the check-in')}
          </Button>
        </>
      }
    >
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">{t('goals.checkIn.view', 'How sure are you?')}</legend>
        <RadioGroup value={view} onValueChange={(v) => setView(v as typeof view)} className="flex flex-wrap gap-3">
          {views.map((v) => (
            <label key={v.value} htmlFor={`goal-view-${v.value}`} className="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border px-3 has-[[data-state=checked]]:border-primary">
              <RadioGroupItem id={`goal-view-${v.value}`} value={v.value} data-testid={`goal-view-${v.value}`} />
              <span className="text-sm">{v.label}</span>
            </label>
          ))}
        </RadioGroup>
      </fieldset>
      <Field id="goal-check-in-body" label={t('goals.checkIn.body', 'What moved, and what is in the way')}>
        <Textarea id="goal-check-in-body" rows={3} value={body} onChange={(e) => setBody(e.target.value)} data-testid="goal-check-in-body" />
      </Field>
      {hand && <NumberField id="goal-check-in-progress" label={t('goals.checkIn.progress', 'How far it has come')} unit="percent" value={progress} onChange={setProgress} />}
    </Shell>
  );
}

export function CloseGoalDialog({ goal, onOpenChange, onSaved }: Props & { goal: GoalRecord }) {
  const t = useTranslation('admin');
  const { busy, problem, run } = useProblem();
  const [result, setResult] = useState<'reached' | 'missed' | 'dropped'>(goal.verdict === 'reached' ? 'reached' : goal.verdict === 'missed' ? 'missed' : 'reached');
  const [lesson, setLesson] = useState('');
  const results = [
    { value: 'reached' as const, label: t('goals.goal.verdict.reached', 'Reached') },
    { value: 'missed' as const, label: t('goals.goal.verdict.missed', 'Missed') },
    { value: 'dropped' as const, label: t('goals.goal.verdict.dropped', 'Dropped') },
  ];

  return (
    <Shell
      title={t('goals.close.title', 'Close the goal')}
      description={t('goals.close.hint', 'It stays readable, and its numbers stop changing.')}
      problem={problem}
      onOpenChange={onOpenChange}
      testId="goal-close"
      footer={
        <>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void run(async () => onSaved(await goalsApi.close(goal.id, { result, lesson: lesson.trim() })))} loading={busy} data-testid="goal-close-save">
            {t('goals.close.save', 'Close the goal')}
          </Button>
        </>
      }
    >
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">{t('goals.close.result', 'How did it end?')}</legend>
        <RadioGroup value={result} onValueChange={(v) => setResult(v as typeof result)} className="flex flex-wrap gap-3">
          {results.map((r) => (
            <label key={r.value} htmlFor={`goal-result-${r.value}`} className="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border px-3 has-[[data-state=checked]]:border-primary">
              <RadioGroupItem id={`goal-result-${r.value}`} value={r.value} />
              <span className="text-sm">{r.label}</span>
            </label>
          ))}
        </RadioGroup>
      </fieldset>
      <Field id="goal-lesson" label={t('goals.close.lesson', 'What was learned')}>
        <Textarea id="goal-lesson" rows={2} value={lesson} onChange={(e) => setLesson(e.target.value)} data-testid="goal-lesson" />
      </Field>
    </Shell>
  );
}
