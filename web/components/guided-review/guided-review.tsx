'use client';

/**
 * The easy review pages (WHIT-1858): one application read section by section in
 * large text, with who has it over every page and the next step always in view
 * (WHIT-2156). They are the first page of a
 * route whose template has them on; "Show everything" opens the ordinary one,
 * on the same address with `whole=1`.
 *
 * Which page is open is in the address, so the browser's Back works.
 */
import { useEffect, useState, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { useDateDisplay } from '@whity/features/datetime';
import { ContentDirection } from '@whity/ui/content-direction';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { ChangedFiles } from '@/components/documents/changed-files';
import { RouteStuck } from '@/components/documents/route-stuck';
import { RouteNews, RouteWhereLine, useRouteWhere, useWhereText } from '@/components/documents/route-where';
import { useRouteOpinions } from '@/components/documents/route-opinions';
import type { Answer } from '@/components/forms/form-fields';
import { EasyButton, EasyLink, EasyLoading, EasyNote, EasyPage, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { Ask, AskCheck, AskSent, NOTHING_ASKED, type AskedOf, type Asking } from './asking';
import { Paper, ToldReady } from './certificate';
import { Deciding, isDecisionPage, useDecision, type Decided } from './deciding';
import { ReviewHead } from './head';
import { useReviewNotes } from './notes';
import { ANYTHING_ELSE, letterText, SendBack, SendBackCheck, useLetter } from './sending-back';
import { OnPaper } from './papers';
import { Buttons, SentPage } from './parts';
import { Check, Choose, Final, SentOn, Summary, type Sent } from './passing-on';
import { useQuestions } from './questions';
import { AnswerText, Section, type Remarks, type Shared } from './reading';
import { reviewerNotes, useAnsweredLine } from './reviewer-notes';
import { ReadingBar, SectionNumbers, type BarLink } from './sections';
import { useNotesCounted } from '@/lib/notes-counted';
import { useSettled } from './settled';
import { arrival, firstByOther, lastSentBack, lastWritten, readingSections, type GuidedForm, type GuidedRoute, type GuidedView } from './model';

interface Props {
  view: GuidedView & { subject: { form: GuidedForm } };
  route: GuidedRoute;
  viewerId: number | null;
  version: number;
  onChanged: () => void;
}

export function GuidedReview({ view, route, viewerId, version, onChanged }: Props) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const pathname = usePathname() ?? '';
  const at = useSearchParams().get('at') ?? '';
  const router = useRouter();
  // Kept over the pages that ask for it and show it.
  const [summary, setSummary] = useState('');
  const [values, setValues] = useState<Record<string, string>>({});
  const [sent, setSent] = useState<Sent | null>(null);
  const [asking, setAsking] = useState<Asking>(NOTHING_ASKED);
  const [back, setBack] = useState<Record<string, string>>({});
  // The arrival it was sent back from: a later one is a new round.
  const [gone, setGone] = useState<number | null>(null);
  const [asked, setAsked] = useState<AskedOf | null>(null);
  const [question, setQuestion] = useState('');
  const [reason, setReason] = useState('');
  const [decided, setDecided] = useState<{ what: Decided; who: string | null } | null>(null);
  // Why a decision here did not count: somebody else's came first.
  const [late, setLate] = useState<string | null>(null);
  const [place, setPlace] = useState<string | null>(null);
  const [told, setTold] = useState(false);
  const { date } = useDateDisplay();
  const answeredLine = useAnsweredLine();
  const whereText = useWhereText();
  const notesCounted = useNotesCounted();
  const opinions = useRouteOpinions(route, viewerId, version);
  const where = useRouteWhere(route.id, version);
  const { form } = view.subject;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);

  const nameOf = (id: number | null | undefined) => (id == null ? '' : view.people[String(id)] || t('record.person.former', 'A former member'));
  const formName = localizedText(view.subject.names ?? null, arabic ? 'ar' : 'en', 'en', '') || (view.subject.title ?? t('subject.untitled', 'Request'));
  const applicant = view.subject.author_profile_id != null ? nameOf(view.subject.author_profile_id) : '';
  const page = (to: string) => `${pathname}?at=${to}`;

  const mine = route.my_item ?? null;
  const came = arrival(route);
  const changed = mine !== null && came?.action === 'resubmitted' && route.changes.changes.length > 0;
  const decides = route.steps.find((step) => step.id === mine?.step_id)?.decision === true;
  const decision = useDecision(route.id, version, mine !== null && decides);
  const certificate = route.certificate ?? null;
  // Just approved here, or waiting for a signature since.
  const signs = certificate?.can_tell === true || (certificate !== null && decided?.what === 'approved');
  const choosing = mine !== null && !decides;
  // Theirs alone, until they send them.
  const notes = useReviewNotes(route.id, choosing);
  const letterParts = useLetter(form, content, notes.notes, opinions.data, back);
  const letter = letterText(letterParts, back[ANYTHING_ELSE] ?? '');
  const shared = { view, route, form, content, page, nameOf };
  const questions = useQuestions(route.id, choosing);
  // The reviewers' notes, one after the other in the order of the form.
  const theirs = choosing ? reviewerNotes(sections, opinions.data) : [];
  const read = /^read\.(\d+)$/.exec(at);
  const noteAt = choosing ? /^opinions(?:\.(\d+))?$/.exec(at) : null;
  // On a note: the one asked for, else the first that still needs them.
  const onNote =
    noteAt === null || theirs.length === 0 ? null
    : noteAt[1] !== undefined ? Math.min(Math.max(1, Number(noteAt[1])), theirs.length)
    : Math.max(1, theirs.findIndex(({ part }) => part.decision === null) + 1);
  // The address says which, so deciding about it doesn't move on by itself: they press "Next note".
  const unnamed = noteAt !== null && noteAt[1] === undefined ? onNote : null;
  useEffect(() => {
    if (unnamed !== null) router.replace(`${pathname}?at=opinions.${unnamed}`, { scroll: false });
  }, [unnamed, pathname, router]);
  const written = came?.action === 'forwarded' ? lastWritten(route, came) : null;
  const summed = mine !== null && written !== null && (written.note ?? '').trim() !== '';
  const returned = mine !== null && came?.action === 'returned' ? came : null;
  // Returned to be sorted out: what they can do with it comes first, under the question it was returned with.
  const first = mine === null ? (certificate?.can_tell ? 'paper' : certificate?.told_at != null ? 'toldready' : 'where') : changed ? 'changed' : summed ? 'summary' : returned !== null && choosing ? 'choose' : 'read';
  const open =
    read ? 'read'
    : at === 'changed' && route.changes.changes.length > 0 ? 'changed'
    : at === 'check' && sent !== null ? 'sent'
    : told && (at === 'tell' || at === 'paper') ? 'toldnow'
    : signs && certificate?.told_at == null && (at === 'paper' || at === 'tell') ? 'paper'
    : decided !== null && isDecisionPage(at) ? 'decided'
    : mine !== null && decides && isDecisionPage(at) ? 'deciding'
    : noteAt !== null ? (opinions.data === null && !opinions.failed ? 'loading' : theirs.length === 0 ? 'choose' : 'read')
    : choosing && (at === 'choose' || at === 'final' || at === 'ask') ? at
    : at === 'backcheck' && gone !== null && (mine === null || came?.id === gone) ? 'backsent'
    : choosing && (at === 'back' || at === 'backcheck') ? (at === 'back' || letter.trim() === '' ? 'back' : 'backcheck')
    : choosing && at === 'askcheck' ? (asked !== null ? 'asksent' : asking.people.length === 0 ? 'ask' : 'askcheck')
    // Opened again without the summary, such as after a reload: write it first.
    : choosing && at === 'check' ? (summary.trim() === '' ? 'final' : 'check')
    : first;
  const onward = decides
    ? { label: t('easyReview.toDecision', 'Make the decision'), href: page('decide') }
    : { label: t('easyReview.forward', 'Forward or send back'), href: page('choose') };
  // Read again on each page that shows it, once the notes typed before it are saved.
  const found = useSettled(route.id, mine !== null && ['choose', 'back', 'final', 'summary', 'deciding'].includes(open), notes.settled, [version, open]);
  const settled = found ?? null;
  const passing = { view, route, page, nameOf, returned, settled, content };

  const person = applicant || t('easyReview.theApplicant', 'the applicant');

  let body: ReactNode;
  let bar: ReactNode = null;
  if (found === undefined) {
    body = <EasyLoading />;
  } else if (open === 'deciding' && isDecisionPage(at)) {
    body = (
      <Deciding
        key={at}
        at={at}
        route={route}
        page={page}
        decision={decision}
        title={form.headline ?? formName}
        applicant={person}
        question={question}
        reason={reason}
        onQuestion={setQuestion}
        onReason={setReason}
        settled={settled}
        content={content}
        last={page('read.1')}
        onRefused={(why) => {
          setLate(why);
          onChanged();
        }}
        onDecided={(what, who) => {
          setDecided({ what, who });
          onChanged();
          if (what === 'approved' && certificate !== null) router.replace(page('paper'));
        }}
      />
    );
  } else if (open === 'decided' && decided !== null) {
    body = <DecisionDone routeId={route.id} decided={decided} applicant={person} />;
  } else if (open === 'paper') {
    body = (
      <Paper
        key="paper"
        route={route}
        version={version}
        fresh={decided?.what === 'approved'}
        applicant={person}
        place={place}
        onPlace={setPlace}
        onRefused={onChanged}
        onTold={() => {
          setTold(true);
          onChanged();
        }}
      />
    );
  } else if (open === 'toldnow') {
    body = <SentPage key="toldnow" routeId={route.id} title={t('easyReview.tell.done', '{who} is told', { who: person })} line={t('easyReview.tell.finished', 'The application is finished.')} />;
  } else if (open === 'toldready') {
    body = <ToldReady route={route} page={page} nameOf={nameOf} />;
  } else if (open === 'where') {
    body = <WhereItIs {...shared} viewerId={viewerId} unsent={summary.trim() || question.trim() || reason.trim() || (Object.keys(back).length > 0 ? letter : '')} where={where.data} onChanged={onChanged} />;
  } else if (open === 'changed') {
    body = <Changed {...shared} next={mine === null ? null : <EasyButton main {...onward} />} />;
  } else if (open === 'loading') {
    body = <EasyLoading />;
  } else if (open === 'summary' && written !== null) {
    body = <Summary written={written} page={page} nameOf={nameOf} settled={settled} content={content} next={onward} />;
  } else if (open === 'choose') {
    body = <Choose key="choose" {...passing} where={where.data} opinions={opinions.data} version={version} emailed={questions.data?.emailed ?? null} last={page('read.1')} />;
  } else if (open === 'ask') {
    body = (
      <Ask
        key="ask"
        route={route}
        page={page}
        version={version}
        asking={asking}
        opinions={opinions.data}
        onAsking={(now) => {
          setAsked(null);
          setAsking(now);
        }}
        onChanged={onChanged}
      />
    );
  } else if (open === 'askcheck') {
    body = (
      <AskCheck
        key="askcheck"
        route={route}
        page={page}
        version={version}
        asking={asking}
        onRefused={onChanged}
        onSent={(done) => {
          setAsked(done);
          setAsking(NOTHING_ASKED);
          onChanged();
        }}
      />
    );
  } else if (open === 'asksent' && asked !== null) {
    body = (
      <AskSent
        key="asksent"
        route={route}
        page={page}
        asked={asked}
        onTakenBack={() => {
          setAsked(null);
          onChanged();
          router.replace(page('choose'));
        }}
      />
    );
  } else if (open === 'back') {
    body = <SendBack key="back" page={page} parts={letterParts} text={letter} other={back[ANYTHING_ELSE] ?? ''} undecided={opinions.data?.undecided ?? 0} who={person} returned={returned} nameOf={nameOf} settled={settled} content={content} onWrite={(key, text) => setBack((now) => ({ ...now, [key]: text }))} />;
  } else if (open === 'backcheck') {
    body = (
      <SendBackCheck
        key="backcheck"
        route={route}
        page={page}
        version={version}
        who={applicant || t('easyReview.theApplicant', 'the applicant')}
        text={letter}
        onRefused={onChanged}
        onSent={() => {
          setGone(came?.id ?? 0);
          setBack({});
          onChanged();
        }}
      />
    );
  } else if (open === 'backsent') {
    body = <SentPage key="backsent" routeId={route.id} title={t('where.sentTo', 'Sent to {who}', { who: applicant || t('easyReview.theApplicant', 'the applicant') })} line={t('easyReview.backSent', 'When it is sent again, it comes to you first. Nothing is needed from you until then.')} />;
  } else if (open === 'final') {
    body = <Final key="final" {...passing} where={where.data} summary={summary} values={values} onSummary={setSummary} onValue={(key, value) => setValues((now) => ({ ...now, [key]: value }))} />;
  } else if (open === 'check') {
    body = (
      <Check
        key="check"
        route={route}
        page={page}
        where={where.data}
        summary={summary}
        values={values}
        version={version}
        onRefused={onChanged}
        onSent={(done) => {
          setSent(done);
          setSummary('');
          onChanged();
        }}
      />
    );
  } else if (open === 'sent' && sent !== null) {
    body = (
      <SentOn
        key="sent"
        route={route}
        sent={sent}
        onTakenBack={(back) => {
          setSent(null);
          onChanged();
          // Refused: somebody has worked on it, and the first page says who.
          router.replace(back ? page('choose') : pathname);
        }}
      />
    );
  } else {
    const current = onNote;
    const n = current !== null ? theirs[current - 1].section : Math.min(Math.max(1, Number(read?.[1] ?? 1)), sections.length);
    const counts = sections.map((section, i) => theirs.filter((one) => one.section === i + 1).length + section.fields.filter((field) => (notes.notes?.[field.field_key] ?? '').trim() !== '').length);
    const remarks: Remarks | null = choosing
      ? {
          routeId: route.id,
          notes,
          words: { saved: t('easyReview.note.saved', 'Saved. The applicant reads it when you send the application back.'), before: t('easyReview.note.mine', 'The applicant reads it when you send the application back.') },
          reviewers: theirs,
          current,
          reload: opinions.reload,
          questions,
        }
      : null;
    body = (
      <>
        <SectionNumbers sections={sections} n={n} counts={counts} content={content} page={page} />
        <Section
          key={n}
          files={`/api/v1/routes/${route.id}/files`}
          form={form}
          content={content}
          n={n}
          section={sections[n - 1]}
          total={sections.length}
          remarks={remarks}
          note={
            n === 1 && returned?.note ? (
              <EasyNote icon="undo">
                <span className="font-semibold">{t('easyReview.returnedBy', 'Returned by {name}:', { name: nameOf(returned.actor_profile_id) })}</span>{' '}
                <span dir="auto" className="whitespace-pre-line">{returned.note}</span>
              </EasyNote>
            ) : null
          }
        />
      </>
    );
    const start = mine === null || changed || summed || returned !== null ? pathname : REVIEWS_PATH;
    const before: BarLink = n > 1
      ? { label: t('easyReview.previousSection', 'Previous section'), href: page(`read.${n - 1}`), icon: 'chevron-left', wide: mine !== null }
      : { label: t('easyReview.back', 'Back'), href: start, icon: 'chevron-left', wide: mine !== null };
    const after: BarLink | null = n < sections.length ? { label: t('easyReview.nextSection', 'Next section'), href: page(`read.${n + 1}`) } : null;
    if (theirs.length > 0) {
      // From note to note, wherever in the application they are.
      const previous = current !== null ? current - 1 : theirs.findLastIndex((one) => one.section < n) + 1;
      const next = current !== null ? (current < theirs.length ? current + 1 : 0) : theirs.findIndex((one) => one.section >= n) + 1;
      bar = (
        <ReadingBar
          back={previous > 0 ? { label: t('easyReview.opinions.previous', 'Previous note'), href: page(`opinions.${previous}`), icon: 'chevron-left' } : { ...before, wide: false }}
          count={current !== null ? t('easyReview.note.count', 'Note {n} of {total}', { n: current, total: theirs.length }) : notesCounted(theirs.length)}
          main={next > 0 ? { label: current === null && previous === 0 ? t('easyReview.opinions.first', 'First note') : t('easyReview.opinions.next', 'Next note'), href: page(`opinions.${next}`) } : onward}
          other={next > 0 ? { ...onward, under: true } : after && { ...after, wide: true }}
        />
      );
    } else if (mine === null) {
      bar = after === null && n === 1 ? null : <ReadingBar back={before} main={after} />;
    } else {
      bar = <ReadingBar back={before} main={after ?? onward} other={after === null ? null : { ...onward, under: true }} />;
    }
  }

  const answered = choosing ? answeredLine(opinions.data) : '';
  const cameBack = came?.action === 'resubmitted' ? date(came.occurred_at) : null;
  const now =
    mine !== null ? (decides ? t('easyReview.now.decide', 'With you for the decision.') : t('easyReview.now.you', 'With you now.'))
    : signs && certificate?.told_at == null ? t('easyReview.now.approved', 'Approved.')
    : null;
  const line =
    mine !== null
      ? [
          choosing && cameBack !== null && t('easyReview.now.changes', '{who} sent the changes on {date}.', { who: person, date: cameBack }),
          answered,
          decides && certificate !== null && t('easyReview.now.certificate', 'Then: the certificate.'),
        ]
          .filter(Boolean)
          .join(' ')
      : signs && certificate?.told_at == null
        ? t('easyReview.now.print', 'The certificate is ready to print.')
        : where.data?.now != null && open !== 'where'
          ? whereText(where.data.now)
          : '';

  return (
    // One block, not a grid: the bar stays in view for as long as all of this is.
    <div data-easy-sizes="" data-slot="guided-review" className="mx-auto w-full max-w-[53.75rem]">
      <div className="grid gap-6">
        <ReviewHead title={form.headline ?? formName} by={[applicant, form.headline ? formName : ''].filter(Boolean).join(arabic ? '، ' : ', ')} now={now} line={line} />
        {mine?.on_behalf_of != null && (
          <EasyNote icon="user">{t('easyReview.standIn', '{name} is away, so this waits for you.', { name: mine.on_behalf_of })}</EasyNote>
        )}
        {mine !== null && noteAt === null && (open !== 'read' || read === null || read[1] === '1') && <RouteNews where={where.data} steps={route.steps} />}
        {late !== null && mine === null && (
          <div role="status">
            <EasyNote icon="user">{late}</EasyNote>
          </div>
        )}
        {body}
        <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
          <EasyLink href={REVIEWS_PATH} label={t('easyReview.toList', 'Back to the list')} />
          <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
          {mine !== null && <OnPaper routeId={route.id} />}
        </nav>
      </div>
      {bar}
    </div>
  );
}

/** What was decided, and who was told. */
function DecisionDone({ routeId, decided, applicant }: { routeId: number; decided: { what: Decided; who: string | null }; applicant: string }) {
  const t = useTranslation('documents');
  const { what } = decided;
  const who = decided.who ?? '';
  if (what === 'returned') {
    return <SentPage routeId={routeId} title={t('easyReview.done.returned', 'Returned to {who}', { who })} line={t('easyReview.done.returned.line', 'It comes back to you with an answer.')} />;
  }
  const line = who === '' || who === applicant ? t('easyReview.told', 'Told: {who}', { who: applicant }) : t('easyReview.decide.toldBoth', 'Told: {who} and {other}', { who: applicant, other: who });
  return <SentPage routeId={routeId} title={what === 'approved' ? t('easyReview.done.approved', 'The application is approved') : t('easyReview.done.refused', 'The application is refused')} line={line} />;
}

/** What the applicant changed after it was sent back: before and now. */
function Changed({ route, form, content, page, next }: Shared & { next: ReactNode }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const asked = lastSentBack(route);
  const { changes } = route.changes;
  const n = changes.length;
  return (
    <EasyPage wide title={t('easyReview.changed', 'What changed since you sent it back')}>
      <p>
        {counted(n, {
          one: t('easyReview.changed.one', '1 answer changed. The rest is as you read it.'),
          two: t('easyReview.changed.two', '2 answers changed. The rest is as you read it.'),
          few: t('easyReview.changed.few', '{n} answers changed. The rest is as you read it.', { n }),
          other: t('easyReview.changed.other', '{n} answers changed. The rest is as you read it.', { n }),
        })}
      </p>
      {asked !== null && (
        <section className="grid gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
          <h2 className="text-sm font-medium">{t('easyReview.youAsked', 'What was asked for')}</h2>
          <p dir="auto" className="whitespace-pre-line">{asked.note}</p>
        </section>
      )}
      <ContentDirection content={content} className="grid gap-4">
        {changes.map((change) => {
          const field = form.fields.find((one) => one.field_key === change.key);
          const label = localizedText(field?.label ?? null, content.lang, 'en', change.key);
          const line = (value: unknown) => <AnswerText form={form} content={content} fieldKey={change.key} value={value as Answer | undefined} />;
          return (
            <section key={change.key} className="grid gap-4 rounded-card border border-border bg-card p-5 sm:p-6">
              <h2 className="font-semibold">{label}</h2>
              {change.files !== undefined ? (
                <ChangedFiles label={label} files={change.files} address={`/api/v1/routes/${route.id}/files`} version={route.changes.seen_version} sentAt={route.changes.seen_at} />
              ) : (
                <dl className="grid gap-3.5">
                  <div className="grid">
                    <dt className="text-sm font-medium">{t('easyReview.before', 'Before')}</dt>
                    <dd data-private="" className="min-w-0 break-words whitespace-pre-line">{line(change.before)}</dd>
                  </div>
                  <div className="grid rounded-control bg-success-tint px-4 py-3.5">
                    <dt className="text-sm font-medium">{t('easyReview.now', 'Now')}</dt>
                    <dd data-private="" className="min-w-0 font-semibold break-words whitespace-pre-line">{line(change.after)}</dd>
                  </div>
                </dl>
              )}
            </section>
          );
        })}
      </ContentDirection>
      <Buttons>
        {next}
        <EasyButton label={t('easyReview.readAll', 'Read it all again')} href={page('read.1')} />
      </Buttons>
    </EasyPage>
  );
}

/** For somebody it is not waiting on: who has it, and taking it back while that is possible. */
function WhereItIs({ route, page, nameOf, viewerId, unsent, where, onChanged }: Shared & { viewerId: number | null; unsent: string; where: ReturnType<typeof useRouteWhere>['data']; onChanged: () => void }) {
  const t = useTranslation('documents');
  const whereText = useWhereText();
  // Two hold the same stage, and the other one was first.
  const first = firstByOther(route, viewerId);
  const name = nameOf(first?.actor_profile_id);
  const title =
    first === null
      ? t('easyReview.notYours', 'This is not waiting for you')
      : first.verdict !== null
        ? t('easyReview.first.decided', '{name} already decided this', { name })
        : first.action === 'forwarded' || first.action === 'acknowledged'
          ? t('easyReview.first.sentOn', '{name} already sent this on', { name })
          : first.action === 'sent_back'
            ? t('easyReview.first.sentBack', '{name} already sent this back to the applicant', { name })
            : first.action === 'taken_back'
              ? t('easyReview.first.takenBack', '{name} took this back', { name })
              : t('easyReview.first.other', '{name} was first, so this is not waiting for you', { name });
  return (
    <EasyPage wide title={title}>
      {route.certificate?.approved === true && <p>{t('easyReview.notice.waits', 'Approved. The applicant is told when the signed certificate is ready.')}</p>}
      {first !== null && <p>{t('easyReview.first.nothing', 'Nothing more is needed from you.')}</p>}
      {where?.now != null && (where.take_back !== null || where.can_ask_return === true ? <RouteWhereLine routeId={route.id} where={where} steps={route.steps} onChanged={onChanged} /> : <p>{whereText(where.now)}</p>)}
      <RouteStuck routeId={route.id} where={where} onChanged={onChanged} />
      {unsent !== '' && (
        <section className="grid gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
          <h2 className="font-semibold">{t('easyReview.first.unsent', 'What you wrote was not sent')}</h2>
          <p dir="auto" className="break-words whitespace-pre-line">{unsent}</p>
        </section>
      )}
      <Buttons>
        <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </Buttons>
    </EasyPage>
  );
}
