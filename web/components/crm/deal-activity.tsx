'use client';

/**
 * Activity on a deal, a contact or a company (design section 42 §8, CR.22-CR.23):
 *
 * - The composer: a Note, Call, Email, Meeting or Task, done now or planned for
 *   later with someone to do it. A call keeps its direction, outcome and
 *   length. Mentioning someone tells them. A task can also go to Taskaat
 *   (T.1-T.4): Whity keeps no second task engine.
 * - Next steps: what is planned, soonest first, red when past due, each with
 *   Done.
 * - The timeline: everything that happened, newest first, with filters: the
 *   notes, calls, emails, meetings and tasks, stage changes and won or lost,
 *   and the quotes, invoices and bookings the reader may see.
 */

import { useState } from 'react';
import Link from 'next/link';
import { NewTaskDialog } from '@/components/tasks/new-task-dialog';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { ACTIVITY_KINDS, DEALS_WRITE, LEADS_WRITE, crmApi, type ActivityKind, type CrmActivity } from '@/lib/crm/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon, type IconName } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useDealPeople, useLocalName } from './deal-bits';
import { useCrmErrorText } from './use-crm-refusal';

const NONE = '__none';
type Filter = 'all' | 'note' | 'call' | 'email' | 'meeting' | 'task' | 'stage';
type Item = Record<string, unknown> & { type: string; at: string; id: string };

const KIND_ICON: Record<string, IconName> = {
  note: 'edit',
  call: 'phone',
  email: 'mail',
  meeting: 'calendar',
  task: 'check',
  stage: 'arrow-right',
  quote: 'invoice',
  invoice: 'money',
  booking: 'calendar',
};

export function DealActivity({
  subject,
  id,
  canTaskaat = false,
  primary = true,
  readOnly = false,
}: {
  subject: 'deal' | 'contact' | 'lead';
  id: number;
  canTaskaat?: boolean;
  primary?: boolean;
  /** A converted or not-a-fit lead: its history only. */
  readOnly?: boolean;
}) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  // Activities change through the deal routes; a lead takes new ones with leads:write.
  const canWrite = has(DEALS_WRITE) && !readOnly;
  const canLog = !readOnly && (subject === 'lead' ? has(LEADS_WRITE) : canWrite);
  const [filter, setFilter] = useState<Filter>('all');
  const timeline = useFetch(() => crmApi.timeline(subject, id), [subject, id]);

  const filters: [Filter, string][] = [
    ['all', t('activity.filter.all', 'All')],
    ['note', t('activity.filter.notes', 'Notes')],
    ['call', t('activity.filter.calls', 'Calls')],
    ['email', t('activity.filter.emails', 'Emails')],
    ['meeting', t('activity.filter.meetings', 'Meetings')],
    ['task', t('activity.filter.tasks', 'Tasks')],
    ...(subject === 'lead' ? [] : ([['stage', t('activity.filter.changes', 'Changes')]] as [Filter, string][])),
  ];
  const items = ((timeline.data?.items ?? []) as Item[]).filter((i) => filter === 'all' || i.type === filter);

  return (
    <section className="space-y-5" data-testid="deal-activity">
      {canLog && (
        <ActivityComposer
          dealId={subject === 'deal' ? id : null}
          contactId={subject === 'contact' ? id : null}
          leadId={subject === 'lead' ? id : null}
          canTaskaat={canTaskaat}
          primary={primary}
          onSaved={timeline.refetch}
        />
      )}

      {(timeline.data?.next ?? []).length > 0 && (
        <div className="space-y-2" data-testid="next-steps">
          <h3 className="text-sm font-semibold">{t('activity.next', 'Next steps')}</h3>
          <ul className="divide-y divide-border rounded-lg border border-dashed border-border">
            {(timeline.data?.next ?? []).map((a) => (
              <NextStep key={a.id} activity={a} canWrite={canWrite} onDone={timeline.refetch} showDeal={subject === 'contact'} />
            ))}
          </ul>
        </div>
      )}
      {timeline.data !== null && (timeline.data.next ?? []).length === 0 && subject === 'deal' && (
        <p className="text-sm text-warning-text" data-testid="no-next-step">
          {t('activity.noNext', 'No next step. Plan one so this deal doesn’t go quiet.')}
        </p>
      )}

      <div className="flex flex-wrap gap-2" role="group" aria-label={t('activity.filter.label', 'Show')}>
        {filters.map(([key, label]) => (
          <Button
            key={key}
            size="sm"
            variant="outline"
            aria-pressed={filter === key}
            className={filter === key ? 'border-primary bg-primary/10 text-primary' : undefined}
            onClick={() => setFilter(key)}
          >
            {label}
          </Button>
        ))}
      </div>

      {timeline.error ? (
        <Alert variant="destructive">
          <AlertDescription>{t('activity.error', 'The timeline could not be loaded.')}</AlertDescription>
        </Alert>
      ) : items.length === 0 && timeline.data !== null ? (
        <p className="text-sm text-muted-foreground">{t('activity.empty', 'Nothing here yet. Write a note or log a call above.')}</p>
      ) : (
        <ol className="space-y-3" data-testid="timeline">
          {items.map((item) => (
            <TimelineItem key={item.id} item={item} canWrite={canWrite} onChanged={timeline.refetch} showDeal={subject === 'contact'} />
          ))}
        </ol>
      )}
    </section>
  );
}

function ActivityComposer({
  dealId,
  contactId,
  leadId = null,
  canTaskaat,
  primary,
  onSaved,
}: {
  dealId: number | null;
  contactId: number | null;
  /** A lead's composer posts to the lead (leads:write). */
  leadId?: number | null;
  canTaskaat: boolean;
  /** The page's one filled button (the deal page); outline where the page has its own. */
  primary: boolean;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const toast = useToast();
  const people = useDealPeople();
  const [kind, setKind] = useState<ActivityKind>('note');
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [later, setLater] = useState(false);
  const [due, setDue] = useState('');
  const [assignee, setAssignee] = useState<number | null>(null);
  const [direction, setDirection] = useState<'out' | 'in'>('out');
  const [outcome, setOutcome] = useState('');
  const [minutes, setMinutes] = useState('');
  const [mentions, setMentions] = useState<number[]>([]);
  const [taskaat, setTaskaat] = useState(false);
  const [taskaatTitle, setTaskaatTitle] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const labels: Record<ActivityKind, string> = {
    note: t('activity.kind.note', 'Note'),
    call: t('activity.kind.call', 'Call'),
    email: t('activity.kind.email', 'Email'),
    meeting: t('activity.kind.meeting', 'Meeting'),
    task: t('activity.kind.task', 'Task'),
  };

  const reset = () => {
    setSubject('');
    setBody('');
    setDue('');
    setOutcome('');
    setMinutes('');
    setMentions([]);
    setLater(false);
  };

  const save = async () => {
    setProblem(null);
    if (kind === 'note' && body.trim() === '') {
      setProblem(t('activity.needNote', 'Write the note first.'));
      return;
    }
    if (kind !== 'note' && subject.trim() === '' && body.trim() === '') {
      setProblem(t('activity.needSubject', 'Say what it is about.'));
      return;
    }
    if (later && due === '') {
      setProblem(t('activity.needDue', 'Choose when it is due.'));
      return;
    }
    const length = minutes.trim() === '' ? null : Number(minutes.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)));
    if (length !== null && (!Number.isInteger(length) || length < 0 || length > 1440)) {
      setProblem(t('activity.badMinutes', 'Minutes are a whole number up to 1440.'));
      return;
    }
    setBusy(true);
    try {
      const common = {
        kind,
        subject: subject.trim(),
        body: body.trim(),
        ...(kind === 'call' ? { direction, outcome, duration_minutes: length } : {}),
        ...(kind === 'email' ? { direction } : {}),
        ...(later ? { due_at: new Date(due).toISOString(), ...(assignee !== null ? { assignee_profile_id: assignee } : {}) } : {}),
        mentions,
      };
      await (leadId !== null
        ? crmApi.logLeadActivity(leadId, common)
        : crmApi.logActivity({ ...common, ...(dealId !== null ? { deal_id: dealId } : {}), ...(contactId !== null ? { contact_id: contactId } : {}) }));
      toast.addToast(later ? t('activity.planned', 'Next step planned.') : t('activity.saved', 'Saved to the timeline.'), 'success');
      if (kind === 'task' && taskaat && dealId !== null) setTaskaatTitle(subject.trim() !== '' ? subject.trim() : body.trim());
      reset();
      onSaved();
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-3 rounded-lg border border-border p-4" data-testid="activity-composer">
      <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={t('activity.kind.label', 'What happened')}>
        {ACTIVITY_KINDS.map((k) => (
          <Button
            key={k}
            size="sm"
            variant="outline"
            role="radio"
            aria-checked={kind === k}
            className={kind === k ? 'border-primary bg-primary/10 text-primary' : undefined}
            onClick={() => setKind(k)}
            data-testid={`activity-kind-${k}`}
          >
            <Icon name={KIND_ICON[k]} />
            {labels[k]}
          </Button>
        ))}
      </div>
      {kind !== 'note' && (
        <input
          className="h-10 w-full rounded-control border border-input bg-card px-3 text-sm"
          aria-label={t('activity.subject', 'What about')}
          placeholder={t('activity.subjectHint', 'What about, such as “Tasting on Monday”')}
          value={subject}
          maxLength={200}
          onChange={(e) => setSubject(e.target.value)}
          data-testid="activity-subject"
        />
      )}
      <Textarea
        aria-label={kind === 'note' ? t('activity.note', 'Note') : t('activity.details', 'Details')}
        placeholder={kind === 'note' ? t('activity.noteHint', 'Write a note for the team…') : t('activity.detailsHint', 'What was said (optional)')}
        value={body}
        onChange={(e) => setBody(e.target.value)}
        rows={3}
        maxLength={10000}
        data-testid="activity-body"
      />
      {(kind === 'call' || kind === 'email') && (
        <div className="flex flex-wrap gap-3">
          <Select value={direction} onValueChange={(v) => setDirection(v as 'in' | 'out')}>
            <SelectTrigger className="w-40" aria-label={t('activity.direction', 'Direction')}>
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="out">{kind === 'call' ? t('activity.outCall', 'We called') : t('activity.outEmail', 'We wrote')}</SelectItem>
              <SelectItem value="in">{kind === 'call' ? t('activity.inCall', 'They called') : t('activity.inEmail', 'They wrote')}</SelectItem>
            </SelectContent>
          </Select>
          {kind === 'call' && (
            <>
              <Select value={outcome === '' ? NONE : outcome} onValueChange={(v) => setOutcome(v === NONE ? '' : v)}>
                <SelectTrigger className="w-48" aria-label={t('activity.outcome', 'How it went')}>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={NONE}>{t('activity.outcome.none', 'How it went')}</SelectItem>
                  <SelectItem value="reached">{t('activity.outcome.reached', 'Spoke to them')}</SelectItem>
                  <SelectItem value="no_answer">{t('activity.outcome.noAnswer', 'No answer')}</SelectItem>
                  <SelectItem value="left_message">{t('activity.outcome.message', 'Left a message')}</SelectItem>
                  <SelectItem value="busy">{t('activity.outcome.busy', 'Busy')}</SelectItem>
                </SelectContent>
              </Select>
              <input
                className="h-10 w-28 rounded-control border border-input bg-card px-3 text-sm"
                dir="ltr"
                inputMode="numeric"
                aria-label={t('activity.minutes', 'Minutes')}
                placeholder={t('activity.minutes', 'Minutes')}
                value={minutes}
                onChange={(e) => setMinutes(e.target.value)}
              />
            </>
          )}
        </div>
      )}
      <div className="flex flex-wrap items-center gap-3">
        <label className="flex min-h-10 items-center gap-2 text-sm">
          <input type="checkbox" className="size-4 accent-primary" checked={later} onChange={(e) => setLater(e.target.checked)} data-testid="activity-later" />
          {t('activity.later', 'Plan it for later')}
        </label>
        {later && (
          <>
            <input
              type="datetime-local"
              className="h-10 rounded-control border border-input bg-card px-3 text-sm"
              dir="ltr"
              aria-label={t('activity.due', 'Due')}
              value={due}
              onChange={(e) => setDue(e.target.value)}
              data-testid="activity-due"
            />
            <Select value={assignee !== null ? String(assignee) : NONE} onValueChange={(v) => setAssignee(v === NONE ? null : Number(v))}>
              <SelectTrigger className="w-48" aria-label={t('activity.who', 'Who does it')}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={NONE}>{t('activity.me', 'Me')}</SelectItem>
                {(people.data ?? []).map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {p.display_name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </>
        )}
        <Select value={NONE} onValueChange={(v) => v !== NONE && !mentions.includes(Number(v)) && setMentions([...mentions, Number(v)])}>
          <SelectTrigger className="w-48" aria-label={t('activity.mention', 'Tell someone')}>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value={NONE}>{t('activity.mention', 'Tell someone')}</SelectItem>
            {(people.data ?? []).map((p) => (
              <SelectItem key={p.id} value={String(p.id)}>
                {p.display_name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {mentions.map((m) => (
          <Badge key={m} variant="secondary" className="gap-1">
            @{(people.data ?? []).find((p) => p.id === m)?.display_name ?? m}
            <button type="button" aria-label={t('activity.unmention', 'Don’t tell them')} onClick={() => setMentions(mentions.filter((x) => x !== m))}>
              <Icon name="close" size={12} />
            </button>
          </Badge>
        ))}
        {kind === 'task' && canTaskaat && (
          <label className="flex min-h-10 items-center gap-2 text-sm">
            <input type="checkbox" className="size-4 accent-primary" checked={taskaat} onChange={(e) => setTaskaat(e.target.checked)} />
            {t('activity.taskaat', 'Also add it to a Taskaat board')}
          </label>
        )}
        <Button className="ms-auto" variant={primary ? 'default' : 'outline'} onClick={() => void save()} loading={busy} data-testid="activity-save">
          {later ? t('activity.plan', 'Plan it') : t('activity.save', 'Save')}
        </Button>
      </div>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {taskaatTitle !== null && dealId !== null && (
        <NewTaskDialog
          initialTitle={taskaatTitle}
          initialDetail={`${typeof window !== 'undefined' ? window.location.origin : ''}/sales/deals/${dealId}`}
          onClose={() => setTaskaatTitle(null)}
          onCreated={() => setTaskaatTitle(null)}
        />
      )}
    </div>
  );
}

function NextStep({ activity, canWrite, onDone, showDeal }: { activity: CrmActivity; canWrite: boolean; onDone: () => void; showDeal: boolean }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [now] = useState(() => Date.now());
  const overdue = activity.due_at !== null && activity.due_at !== undefined && new Date(activity.due_at.replace(' ', 'T') + 'Z').getTime() < now;

  return (
    <li className="flex min-h-12 flex-wrap items-center gap-3 px-4 py-2" data-testid={`next-step-${activity.id}`}>
      <Icon name={KIND_ICON[activity.kind] ?? 'check'} />
      <span className="min-w-0 flex-1">
        <UserText className="block font-medium">{activity.subject !== '' ? activity.subject : activity.body}</UserText>
        <span className={`text-sm ${overdue ? 'text-destructive' : 'text-muted-foreground'}`}>
          {dates.dateTime(activity.due_at ?? null) ?? ''}
          {activity.assignee_name ? ` · ${activity.assignee_name}` : ''}
          {showDeal && activity.deal_title ? ` · ${activity.deal_title}` : ''}
        </span>
      </span>
      {canWrite && (
        <Button
          variant="outline"
          size="sm"
          loading={busy}
          onClick={() => {
            setBusy(true);
            void crmApi.completeActivity(activity.id).then(onDone, () => setBusy(false));
          }}
          data-testid={`next-step-done-${activity.id}`}
        >
          <Icon name="check" />
          {t('activity.done', 'Done')}
        </Button>
      )}
    </li>
  );
}

function TimelineItem({ item, canWrite, onChanged, showDeal }: { item: Item; canWrite: boolean; onChanged: () => void; showDeal: boolean }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const name = useLocalName();
  const activity = item.activity as CrmActivity | undefined;

  const outcomes: Record<string, string> = {
    reached: t('activity.outcome.reached', 'Spoke to them'),
    no_answer: t('activity.outcome.noAnswer', 'No answer'),
    left_message: t('activity.outcome.message', 'Left a message'),
    busy: t('activity.outcome.busy', 'Busy'),
  };

  let title = '';
  let who: string | null = null;
  let whoId: number | null = null;
  let extra: React.ReactNode = null;
  if (activity) {
    who = activity.author_name ?? null;
    whoId = activity.created_by_profile_id ?? null;
    if (activity.deleted_at) {
      title = t('activity.deleted', 'Deleted');
    } else {
      const lead = {
        note: t('activity.wroteNote', 'Note'),
        call: activity.direction === 'in' ? t('activity.theyCalled', 'They called') : t('activity.weCalled', 'Call'),
        email: activity.direction === 'in' ? t('activity.theyWrote', 'They wrote') : t('activity.weWrote', 'Email'),
        meeting: t('activity.kind.meeting', 'Meeting'),
        task: t('activity.kind.task', 'Task'),
      }[activity.kind as ActivityKind] ?? activity.kind;
      title = activity.subject !== '' ? `${lead}: ${activity.subject}` : lead;
      extra = (
        <>
          {activity.body !== '' && <UserText className="block whitespace-pre-line text-sm">{activity.body}</UserText>}
          {(activity.outcome !== '' || activity.duration_minutes) && (
            <span className="text-sm text-muted-foreground">
              {[activity.outcome ? outcomes[activity.outcome] : null, activity.duration_minutes ? t('activity.lasted', '{minutes} min', { minutes: activity.duration_minutes }) : null]
                .filter(Boolean)
                .join(' · ')}
            </span>
          )}
          {activity.edited_at && <span className="text-xs text-muted-foreground">{t('activity.edited', 'Edited')}</span>}
        </>
      );
    }
  } else if (item.type === 'stage') {
    who = (item.by_name as string | null) ?? null;
    whoId = (item.by_profile_id as number | null | undefined) ?? null;
    const to = name(item.to_stage_names as Record<string, string> | null, '');
    title =
      item.from_status === null
        ? t('deals.history.created', 'Added in {stage}', { stage: to })
        : item.to_status === 'won'
          ? t('deals.history.won', 'Marked won')
          : item.to_status === 'lost'
            ? t('deals.history.lost', 'Marked lost')
            : item.from_status !== 'open'
              ? t('deals.history.reopened', 'Opened again, in {stage}', { stage: to })
              : t('deals.history.moved', 'Moved from {from} to {to}', { from: name(item.from_stage_names as Record<string, string> | null, ''), to });
  } else if (item.type === 'quote' && item.proposal_id != null) {
    const values = { number: String(item.proposal_number ?? ''), phase: name(item.phase as Record<string, string> | null, '') };
    title =
      values.phase === ''
        ? item.event === 'sent'
          ? t('activity.proposalSent', 'Proposal {number} sent', values)
          : item.event === 'declined'
            ? t('activity.proposalDeclined', 'Proposal {number} declined', values)
            : t('activity.proposalAccepted', 'Proposal {number} accepted', values)
        : item.event === 'sent'
          ? t('activity.phaseSent', 'Proposal {number} sent: {phase}', values)
          : item.event === 'declined'
            ? t('activity.phaseDeclined', 'Proposal {number} declined: {phase}', values)
            : t('activity.phaseAccepted', 'Proposal {number} accepted: {phase}', values);
    extra = <Money minor={Number(item.total_minor)} currency={String(item.currency)} />;
  } else if (item.type === 'quote') {
    title =
      item.event === 'sent'
        ? t('activity.quoteSent', 'Quote {number} sent', { number: String(item.number ?? '') })
        : item.event === 'declined'
          ? t('activity.quoteDeclined', 'Quote {number} declined', { number: String(item.number ?? '') })
          : t('activity.quoteAccepted', 'Quote {number} accepted', { number: String(item.number ?? '') });
    extra = <Money minor={Number(item.total_minor)} currency={String(item.currency)} />;
  } else if (item.type === 'invoice') {
    title = t('activity.invoiceIssued', 'Invoice {number} issued', { number: String(item.number ?? '') });
    extra = <Money minor={Number(item.total_minor)} currency={String(item.currency)} />;
  } else if (item.type === 'booking') {
    title =
      item.attendance === 'no_show'
        ? t('activity.bookingMissed', 'Booking: didn’t come')
        : item.status === 'cancelled'
          ? t('activity.bookingCancelled', 'Booking cancelled')
          : t('activity.booking', 'Booking');
  }

  const href =
    item.type === 'quote' ? (item.proposal_id != null ? `/sales/proposals/${String(item.proposal_id)}` : `/sales/quotes/${String(item.quote_id)}`) : item.type === 'invoice' ? `/money/invoices/${String(item.invoice_id)}` : null;
  const mine = activity && !activity.deleted_at && canWrite;

  return (
    <li className="flex gap-3" data-testid={`timeline-${item.type}`}>
      <span className="mt-1 grid size-8 shrink-0 place-items-center rounded-full bg-muted text-muted-foreground">
        <Icon name={KIND_ICON[item.type] ?? 'edit'} size={16} />
      </span>
      <div className="min-w-0 flex-1 space-y-1">
        <div className="flex flex-wrap items-baseline gap-x-2">
          {href ? (
            <Link href={href} className="font-medium text-link underline-offset-4 hover:underline">
              {title}
            </Link>
          ) : (
            <span className="font-medium">{title}</span>
          )}
          {showDeal && Boolean(activity?.deal_title ?? item.deal_title) ? (
            <span className="text-sm text-muted-foreground">· {String(activity?.deal_title ?? item.deal_title)}</span>
          ) : null}
        </div>
        {extra}
        <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
          {who && (
            <>
              <Avatar name={who} personId={whoId} size={20} />
              <span>{who}</span>
              <span aria-hidden="true">·</span>
            </>
          )}
          <span>{dates.dateTime(item.at) ?? ''}</span>
          {mine && (
            <button
              type="button"
              className="ms-2 text-sm text-muted-foreground underline-offset-4 hover:underline"
              onClick={() => void crmApi.deleteActivity(activity.id).then(onChanged, () => undefined)}
            >
              {t('activity.delete', 'Delete')}
            </button>
          )}
        </div>
      </div>
    </li>
  );
}
