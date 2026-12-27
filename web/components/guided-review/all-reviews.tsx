'use client';

/** Every application the reader has a part in, how far each one is, and who has it now (WHIT-2156). */
import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { EasyAnchor } from '@/components/easy/easy-parts';
import { useDays, usePaperWords } from '@/lib/guided-reviews';
import { useCounted } from '@/lib/easy-words';
import { cn } from '@/lib/utils';
import { useNames } from './parts';

export type ReviewProgress = components['schemas']['ReviewProgressResponse']['data'];
type Application = ReviewProgress['applications'][number];

/** Before "Show 5 more". */
const SHOWN = 7;

const GROUPS = ['you', 'reviewers', 'decision', 'others', 'applicant', 'nobody', 'finished'] as const;
type Group = (typeof GROUPS)[number];

/** A certificate waits for whoever decided. */
const groupOf = (one: Application): Group => (one.with === 'certificate' ? 'decision' : one.with);

export function AllReviews({ applications }: { applications: Application[] }) {
  const t = useTranslation('documents');
  const [group, setGroup] = useState<Group | null>(null);
  const [all, setAll] = useState(false);
  // One name for everybody who decides, when they all have the same.
  const deciders = [...new Set(applications.map((one) => one.decider).filter(Boolean))];
  const decider = deciders.length === 1 ? (deciders[0] as string) : null;
  const words: Record<Group, string> = {
    you: t('easyReview.all.you', 'With you'),
    reviewers: t('easyReview.all.reviewers', 'With reviewers'),
    decision: decider === null ? t('easyReview.all.decision', 'With whoever decides') : t('where.with', 'With {who}', { who: decider }),
    others: t('easyReview.all.others', 'With others'),
    applicant: t('easyReview.all.applicant', 'With the applicant'),
    nobody: t('easyReview.all.nobody', 'With nobody'),
    finished: t('where.finished', 'Finished'),
  };
  const count = (one: Group) => applications.filter((item) => groupOf(item) === one).length;
  const listed = group === null ? applications : applications.filter((item) => groupOf(item) === group);
  const shown = all ? listed : listed.slice(0, SHOWN);
  const chip = (key: Group | null, label: string, n: number) => (
    <Button
      key={key ?? 'all'}
      variant="outline"
      active={group === key}
      aria-pressed={group === key}
      className="h-auto min-h-12 rounded-full px-5 text-base"
      onClick={() => {
        setGroup(key);
        setAll(false);
      }}
    >
      {label} <span className="tabular-nums">{n}</span>
    </Button>
  );
  return (
    <div className="grid gap-5">
      <div role="group" aria-label={t('easyReview.all.filter', 'Show')} className="flex flex-wrap gap-2.5">
        {chip(null, t('easyReview.all.all', 'All'), applications.length)}
        {GROUPS.filter((one) => count(one) > 0).map((one) => chip(one, words[one], count(one)))}
      </div>
      <ul className="grid overflow-hidden rounded-card border border-border bg-card">
        {shown.map((one) => (
          <li key={one.route_id} className="border-t border-border first:border-t-0">
            <Row item={one} />
          </li>
        ))}
      </ul>
      {shown.length < listed.length && (
        <Button variant="outline" className="h-auto min-h-14 px-6 py-3.5 text-base whitespace-normal sm:justify-self-start" onClick={() => setAll(true)}>
          {t('easyReview.all.more', 'Show {n} more', { n: listed.length - shown.length })}
        </Button>
      )}
      <p className="text-sm">
        {decider === null
          ? t('easyReview.all.parts', 'The five parts: sent, first check, reviewers, decision, certificate.')
          : t('easyReview.all.partsWith', 'The five parts: sent, first check, reviewers, {who}, certificate.', { who: decider })}
      </p>
    </div>
  );
}

function Row({ item }: { item: Application }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { date } = useDateDisplay();
  const sent = date(item.sent_at);
  return (
    <EasyAnchor
      href={`/admin/routes/${encodeURIComponent(item.subject_type)}/${item.subject_id}`}
      className="grid items-center gap-x-6 gap-y-2 px-5 py-4 text-base outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:grid-cols-[minmax(0,1fr)_minmax(0,21rem)]"
    >
      <span className="grid min-w-0 gap-0.5">
        <span className="font-semibold break-words">
          <bdi>{item.headline ?? localizedText(item.form, language, 'en', t('subject.untitled', 'Request'))}</bdi>
        </span>
        <span className="text-sm break-words">{[item.applicant, sent !== null && t('easyReview.list.sent', 'sent {date}', { date: sent })].filter(Boolean).join(comma)}</span>
      </span>
      <span className="grid min-w-0 gap-2">
        <Parts item={item} />
        <Where item={item} />
      </span>
    </EasyAnchor>
  );
}

function Parts({ item }: { item: Application }) {
  const t = useTranslation('documents');
  const total = item.progress.length;
  const now = item.progress.findIndex((one) => one.state === 'now');
  const finished = item.with === 'finished';
  return (
    <span
      role="img"
      aria-label={finished || now < 0 ? t('where.finished', 'Finished') : t('easyReview.all.part', 'Part {n} of {total}', { n: now + 1, total })}
      data-slot="progress-parts"
      className="grid auto-cols-fr grid-flow-col gap-1"
    >
      {item.progress.map((one) => (
        <span
          key={one.part}
          className={cn(
            'h-2.5 rounded-full border',
            one.state === 'now' ? 'border-warning bg-warning'
            : one.state === 'done' ? (finished ? 'border-success bg-success' : 'border-primary bg-primary')
            : 'border-input bg-input',
          )}
        />
      ))}
    </span>
  );
}

/** Who has it, since when, and one more thing worth knowing. */
function Where({ item }: { item: Application }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const names = useNames();
  const days = useDays();
  const paperWords = usePaperWords();
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { date } = useDateDisplay();
  const people = names(item.people.map((name) => ({ name })), item.people.length + item.more);
  const since = date(item.since);
  const due = date(item.due_at);

  let who: string;
  let more: string | null = null;
  switch (item.with) {
    case 'finished':
      who = since === null ? t('where.finished', 'Finished') : t('easyReview.all.finishedOn', 'Finished on {date}', { date: since });
      more = item.outcome === 'approved' ? t('easyReview.all.approved', 'Approved') : item.outcome === 'rejected' ? t('easyReview.all.rejected', 'Not approved') : null;
      break;
    case 'nobody':
      who = t('easyReview.all.nobodyNow', 'Nobody has it now');
      break;
    case 'applicant':
      who = days.with(t('easyReview.theApplicant', 'the applicant'), item.since);
      if (item.sent_notes > 0) {
        const n = item.sent_notes;
        more = counted(n, {
          one: t('easyReview.all.sentBack.one', 'Sent back with 1 note'),
          two: t('easyReview.all.sentBack.two', 'Sent back with 2 notes'),
          few: t('easyReview.all.sentBack.few', 'Sent back with {n} notes', { n }),
          other: t('easyReview.all.sentBack.other', 'Sent back with {n} notes', { n }),
        });
      }
      break;
    case 'reviewers':
      who = item.late ? t('where.with', 'With {who}', { who: people }) : days.with(people, item.since);
      more = due === null ? null : item.late ? t('easyReview.all.wasDue', 'Answer was due {date}', { date: due }) : t('easyReview.all.due', 'Answer due {date}', { date: due });
      break;
    case 'certificate':
      who = days.with(people || t('where.nextStage', 'the next stage'), item.since);
      more = item.paper?.signed || item.paper?.reason ? paperWords(item.paper) : t('easyReview.all.certificate', 'Approved. The certificate is not ready yet.');
      break;
    case 'you':
      who = days.withYou(item.since);
      if (item.undecided > 0) more = t('easyReview.all.answered', 'Reviewers answered');
      break;
    default:
      who = days.with(people || item.decider || t('where.nextStage', 'the next stage'), item.since);
  }
  return (
    <span className="grid min-w-0 gap-0.5">
      <span className="font-semibold break-words">
        {who}
        {item.late && item.due_at !== null && <span className="text-error-text">{`${comma}${days.late(item.due_at)}`}</span>}
      </span>
      {more !== null && <span className="text-sm">{more}</span>}
    </span>
  );
}
