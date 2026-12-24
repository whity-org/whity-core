'use client';

/**
 * The easy review pages (WHIT-1858): one application read section by section in
 * large text, with where it is over every page. They are the first page of a
 * route whose template has them on; "Show everything" opens the ordinary one,
 * on the same address with `whole=1`.
 *
 * Which page is open is in the address, so the browser's Back works.
 */
import { useState, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { ContentDirection } from '@whity/ui/content-direction';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { RouteNews, RouteWhereLine, useRouteWhere, useWhereText } from '@/components/documents/route-where';
import { useRouteOpinions } from '@/components/documents/route-opinions';
import type { Answer } from '@/components/forms/form-fields';
import { EasyButton, EasyButtons, EasyLink, EasyNote, EasyPage, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { Ask, AskCheck, AskSent, NOTHING_ASKED, type AskedOf, type Asking } from './asking';
import { WhereLine } from './line';
import { useReviewNotes } from './notes';
import { ANYTHING_ELSE, letterText, SendBack, SendBackCheck, useLetter } from './sending-back';
import { SentPage } from './parts';
import { Opinions } from './opinions-read';
import { Check, Choose, Final, SentOn, Summary, type Sent } from './passing-on';
import { AnswerText, Section, type Shared } from './reading';
import { arrival, firstByOther, lastSentBack, lastWritten, lineSteps, readingSections, type GuidedForm, type GuidedRoute, type GuidedView } from './model';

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
  const [sent, setSent] = useState<Sent | null>(null);
  const [asking, setAsking] = useState<Asking>(NOTHING_ASKED);
  const [back, setBack] = useState<Record<string, string>>({});
  // The arrival it was sent back from: a later one is a new round.
  const [gone, setGone] = useState<number | null>(null);
  const [asked, setAsked] = useState<AskedOf | null>(null);
  const opinions = useRouteOpinions(route, viewerId, version);
  const where = useRouteWhere(route.id, version);
  const { form } = view.subject;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);

  const nameOf = (id: number | null | undefined) => (id == null ? '' : view.people[String(id)] || t('record.person.former', 'A former member'));
  const formName = view.subject.title ?? t('subject.untitled', 'Request');
  const applicant = view.subject.author_profile_id != null ? nameOf(view.subject.author_profile_id) : '';
  const page = (to: string) => `${pathname}?at=${to}`;

  const mine = route.my_item ?? null;
  const came = arrival(route);
  const changed = mine !== null && came?.action === 'resubmitted' && route.changes.changes.length > 0;
  const decides = route.steps.find((step) => step.id === mine?.step_id)?.decision === true;
  // What a decider does is still on the ordinary page.
  const choosing = mine !== null && !decides;
  // Theirs alone, until they send them.
  const notes = useReviewNotes(route.id, choosing);
  const letterParts = useLetter(form, content, notes.notes, opinions.data, back);
  const letter = letterText(letterParts, back[ANYTHING_ELSE] ?? '');
  const shared = { view, route, form, content, page, nameOf };
  const read = /^read\.(\d+)$/.exec(at);
  const written = came?.action === 'forwarded' ? lastWritten(route, came) : null;
  const summed = mine !== null && written !== null && (written.note ?? '').trim() !== '';
  const first = mine === null ? 'where' : changed ? 'changed' : summed ? 'summary' : 'read';
  const open =
    read ? 'read'
    : at === 'changed' && route.changes.changes.length > 0 ? 'changed'
    : at === 'check' && sent !== null ? 'sent'
    : choosing && /^opinions(\.\d+)?$/.test(at) ? 'opinions'
    : choosing && (at === 'choose' || at === 'final' || at === 'ask') ? at
    : at === 'backcheck' && gone !== null && (mine === null || came?.id === gone) ? 'backsent'
    : choosing && (at === 'back' || at === 'backcheck') ? (at === 'back' || letter.trim() === '' ? 'back' : 'backcheck')
    : choosing && at === 'askcheck' ? (asked !== null ? 'asksent' : asking.people.length === 0 ? 'ask' : 'askcheck')
    // Opened again without the summary, such as after a reload: write it first.
    : choosing && at === 'check' ? (summary.trim() === '' ? 'final' : 'check')
    : first;
  const onward = decides
    ? { label: t('easyReview.toDecision', 'To the decision'), href: `${pathname}?${WHOLE_PAGE}` }
    : { label: t('easyReview.whatNow', 'What should happen now?'), href: page('choose') };
  const returned = mine !== null && came?.action === 'returned' ? came : null;
  const passing = { view, route, page, nameOf, returned };

  let body: ReactNode;
  if (open === 'where') {
    body = <WhereItIs {...shared} viewerId={viewerId} unsent={summary.trim() || (Object.keys(back).length > 0 ? letter : '')} where={where.data} onChanged={onChanged} />;
  } else if (open === 'changed') {
    body = <Changed {...shared} next={mine === null ? null : <EasyButton main {...onward} />} />;
  } else if (open === 'summary' && written !== null) {
    body = <Summary written={written} page={page} nameOf={nameOf} next={{ ...onward, label: t('easyReview.summary.done', 'I’ve read it') }} />;
  } else if (open === 'choose') {
    body = <Choose key="choose" {...passing} where={where.data} opinions={opinions.data} last={page(`read.${sections.length}`)} />;
  } else if (open === 'opinions') {
    body = <Opinions key={at} at={at} form={form} content={content} page={page} opinions={opinions} />;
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
    body = <SendBack key="back" page={page} parts={letterParts} text={letter} other={back[ANYTHING_ELSE] ?? ''} undecided={opinions.data?.undecided ?? 0} onWrite={(key, text) => setBack((now) => ({ ...now, [key]: text }))} />;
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
    body = <Final key="final" {...passing} where={where.data} summary={summary} onSummary={setSummary} />;
  } else if (open === 'check') {
    body = (
      <Check
        key="check"
        {...passing}
        summary={summary}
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
    const n = Math.min(Math.max(1, Number(read?.[1] ?? 1)), sections.length);
    body = (
      <Section
        key={n}
        routeId={route.id}
        form={form}
        content={content}
        page={page}
        hint={t('easyReview.note.hint', 'Write a note beside any answer. Only you see it until you send it.')}
        n={n}
        section={sections[n - 1]}
        total={sections.length}
        previous={n > 1 ? page(`read.${n - 1}`) : mine === null || changed || summed ? pathname : REVIEWS_PATH}
        notes={notes}
        note={
          n === 1 && mine !== null && came?.action === 'returned' && came.note ? (
            <EasyNote icon="undo">
              <span className="font-semibold">{t('easyReview.returnedBy', 'Returned by {name}:', { name: nameOf(came.actor_profile_id) })}</span>{' '}
              <span dir="auto" className="whitespace-pre-line">{came.note}</span>
            </EasyNote>
          ) : null
        }
        last={mine === null ? null : <EasyButton main {...onward} />}
      />
    );
  }

  return (
    <div data-easy-sizes="" data-slot="guided-review" className="mx-auto grid w-full max-w-[53.75rem] gap-6">
      <WhereLine
        title={form.headline ?? formName}
        by={[applicant, form.headline ? formName : ''].filter(Boolean).join(arabic ? '، ' : ', ')}
        steps={lineSteps(view, route, viewerId, opinions.data, where.data)}
        viewerId={viewerId}
      />
      {mine?.on_behalf_of != null && (
        <EasyNote icon="user">{t('easyReview.standIn', '{name} is away, so this waits for you.', { name: mine.on_behalf_of })}</EasyNote>
      )}
      {mine !== null && (open !== 'read' || read === null || read[1] === '1') && <RouteNews where={where.data} steps={route.steps} />}
      {body}
      <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
        <EasyLink href={REVIEWS_PATH} label={t('easyReview.toList', 'Back to the list')} />
        <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
      </nav>
    </div>
  );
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
          const line = (value: unknown) => <AnswerText form={form} content={content} fieldKey={change.key} value={value as Answer | undefined} />;
          return (
            <section key={change.key} className="grid gap-4 rounded-card border border-border bg-card p-5 sm:p-6">
              <h2 className="font-semibold">{localizedText(field?.label ?? null, content.lang, 'en', change.key)}</h2>
              <dl className="grid gap-3.5">
                <div className="grid">
                  <dt className="text-sm font-medium">{t('easyReview.before', 'Before')}</dt>
                  <dd className="min-w-0 break-words whitespace-pre-line">{line(change.before)}</dd>
                </div>
                <div className="grid rounded-control bg-success-tint px-4 py-3.5">
                  <dt className="text-sm font-medium">{t('easyReview.now', 'Now')}</dt>
                  <dd className="min-w-0 font-semibold break-words whitespace-pre-line">{line(change.after)}</dd>
                </div>
              </dl>
            </section>
          );
        })}
      </ContentDirection>
      <EasyButtons>
        {next}
        <EasyButton label={t('easyReview.readAll', 'Read it all again')} href={page('read.1')} />
      </EasyButtons>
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
            : t('easyReview.first.other', '{name} was first, so this is not waiting for you', { name });
  return (
    <EasyPage wide title={title}>
      {first !== null && <p>{t('easyReview.first.nothing', 'Nothing more is needed from you.')}</p>}
      {where?.now != null && (where.take_back !== null || where.can_ask_return === true ? <RouteWhereLine routeId={route.id} where={where} steps={route.steps} onChanged={onChanged} /> : <p>{whereText(where.now)}</p>)}
      {unsent !== '' && (
        <section className="grid gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
          <h2 className="font-semibold">{t('easyReview.first.unsent', 'What you wrote was not sent')}</h2>
          <p dir="auto" className="break-words whitespace-pre-line">{unsent}</p>
        </section>
      )}
      <EasyButtons>
        <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </EasyButtons>
    </EasyPage>
  );
}
