'use client';

/**
 * After an approval that ends with a certificate signed by hand (WHIT-1866):
 * print it, sign it, then tell the applicant where to collect it. Until then
 * the applicant reads that the application is still in progress.
 */
import { useState } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyCard, EasyFailed, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api, apiFetch } from '@/lib/api/client';
import { REVIEWS_PATH, usePaperWords } from '@/lib/guided-reviews';
import { printPdf, readsPdfHere } from '@/lib/print-pdf';
import type { CertificateDates, GuidedRoute } from './model';
import { AskAboutPaper, type PaperState, type Stands } from './paper-state';
import { Buttons } from './parts';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Certificate = components['schemas']['RouteCertificateResponse']['data'];

/** The server's own limit. */
const MAX_PLACE = 500;

function useCertificate(routeId: number, version: number) {
  return useFetch<Certificate>(async () => {
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/certificate', { params: { path: { routeId } } });
    if (!response.ok || !data?.data) throw new Error('certificate');
    return data.data;
  }, [routeId, version]);
}

interface Pages {
  route: GuidedRoute;
  version: number;
  page: (to: string) => string;
}

/** Beside the certificate: what the applicant wrote, when the document shows another day. */
function DatesSet({ dates }: { dates: CertificateDates | null | undefined }) {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  if (dates == null) return null;
  const day = (iso: string) => date(iso) ?? iso;
  return (
    <div data-slot="certificate-dates" className="grid gap-0.5 text-sm">
      <p className="font-medium">{t('easyReview.dates.title', 'Whity set these dates when it was approved, because they had passed')}</p>
      {dates.start !== null && <p>{t('easyReview.dates.start', 'Start: the applicant wrote {wrote}. The document shows {printed}.', { wrote: day(dates.start.wrote), printed: day(dates.start.printed) })}</p>}
      {dates.end !== null && <p>{t('easyReview.dates.end', 'End: the applicant wrote {wrote}. The document shows {printed}.', { wrote: day(dates.end.wrote), printed: day(dates.end.printed) })}</p>}
    </div>
  );
}

export function Paper({
  route,
  version,
  fresh,
  applicant,
  place,
  onPlace,
  onTold,
  onRefused,
}: Omit<Pages, 'page'> & {
  /** Approved a moment ago: they print it first. Later, what became of it is asked at once. */
  fresh: boolean;
  applicant: string;
  /** Null until somebody wrote here. */
  place: string | null;
  onPlace: (place: string) => void;
  onTold: () => void;
  onRefused: () => void;
}) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const changedSince = useChangedSince();
  const certificate = useCertificate(route.id, version);
  const router = useRouter();
  const paperWords = usePaperWords();
  const { dateTime } = useDateDisplay();
  const [asking, setAsking] = useState<boolean | null>(null);
  const [start, setStart] = useState<Stands | null | undefined>(undefined);
  const [answered, setAnswered] = useState<PaperState | null>(null);
  const [busy, setBusy] = useState<'print' | 'tell' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  if (certificate.data === null) return certificate.error ? <EasyFailed onRetry={() => void certificate.refetch()} /> : <EasyLoading />;
  const { document, emailed } = certificate.data;
  const paper = answered ?? certificate.data.paper;
  // Opens with what the button says, never with an older answer that contradicts it.
  const printed = () => (paper.printed ? undefined : null);
  const ask = (from?: Stands | null) => {
    setStart(from);
    setAsking(true);
  };
  const { signed } = paper;
  const asks = asking ?? (!fresh && paper.at === null);
  const state = paper.at === null ? null : paperWords(paper);
  const address = `/api/v1/routes/${route.id}/final-document`;
  // Where the last one was collected, until they write something else.
  const where = place ?? certificate.data.place;

  async function print() {
    // Opened by the press itself, or the browser would stop it as a pop-up.
    if (!readsPdfHere()) {
      window.open(address, '_blank');
      ask(printed());
      return;
    }
    setBusy('print');
    setProblem(null);
    try {
      const response = await apiFetch(address);
      if (!response.ok) throw new Error('certificate');
      printPdf(new Blob([await response.arrayBuffer()], { type: 'application/pdf' }));
      ask(printed());
    } catch {
      setProblem(t('easyReview.paper.printFailed', 'The certificate did not open. Try again.'));
    } finally {
      setBusy(null);
    }
  }

  async function tell() {
    if (!signed) {
      setProblem(null);
      ask('signed');
      return;
    }
    if (where.trim() === '') {
      setProblem(t('easyReview.tell.missing', 'Write where it can be collected.'));
      return;
    }
    setBusy('tell');
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/certificate', {
        params: { path: { routeId: route.id } },
        body: { place: where.trim(), ...(route.state === undefined ? {} : { seen: route.state }) },
      });
      if (response.ok) {
        onTold();
        return;
      }
      setProblem(changedSince(response.status, error) ?? whyRefused(error, failed));
      onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(null);
    }
  }

  if (document === 'waiting') {
    return (
      <EasyPage wide title={t('easyReview.paper.waiting', 'The certificate is being made')}>
        <p>{t('easyReview.paper.waiting.line', 'It is approved. The certificate takes a few minutes. You find it on your list too.')}</p>
        <Buttons>
          <EasyButton main label={t('easyReview.paper.look', 'Look again')} loading={certificate.loading} onClick={() => void certificate.refetch()} />
          <EasyButton label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        </Buttons>
      </EasyPage>
    );
  }

  return (
    <EasyPage wide title={t('easyReview.paper.title', 'Print the certificate and sign it')}>
      {document === 'ready' ? (
        <EasyCard>
          <h2 className="font-semibold">{t('easyReview.paper.first', '1. Print it')}</h2>
          <div className="sm:justify-self-start">
            <Buttons>
              <EasyButton main={!paper.printed && !signed} icon="print" label={paper.printed ? t('easyReview.paper.again', 'Print it again') : t('easyReview.paper.print', 'Print the certificate')} loading={busy === 'print'} disabled={busy !== null} onClick={() => void print()} />
            </Buttons>
          </div>
          <DatesSet dates={certificate.data.dates} />
        </EasyCard>
      ) : (
        <EasyNote icon="alert">{t('easyReview.paper.failed', 'Whity could not make the certificate. An administrator can try again under “Show everything”. If you have a certificate on paper, you can sign that one.')}</EasyNote>
      )}
      <EasyCard>
        <h2 className="font-semibold">{t('easyReview.paper.second', '2. Sign it by hand')}</h2>
        {state !== null && (
          <div className="grid gap-0.5">
            <p dir="auto" className="font-medium break-words">{state}</p>
            <p className="text-sm">{t('easyReview.paper.saidBy', '{name}, {when}', { name: paper.by ?? t('where.somebody', 'Somebody'), when: dateTime(paper.at ?? '') ?? '' })}</p>
          </div>
        )}
        <div className="sm:justify-self-start">
          <Buttons>
            <EasyButton icon={signed ? 'edit' : 'check'} label={signed ? t('easyReview.paper.change', 'Change this') : t('easyReview.paper.sign', 'It is printed and signed')} onClick={() => ask(signed ? undefined : 'signed')} />
          </Buttons>
        </div>
      </EasyCard>
      <EasyCard>
        <EasyText
          label={t('easyReview.tell.where', '3. Where can the applicant collect it?')}
          hint={emailed ? t('easyReview.tell.hint', 'The place, the days and the hours. {who} gets this in an email. The certificate itself is not in the email.', { who: applicant }) : t('easyReview.backcheck.noEmail', 'No email goes to {who}. They find it when they open Whity.', { who: applicant })}
          value={where}
          onChange={onPlace}
          maxLength={MAX_PLACE}
          rows={3}
        />
      </EasyCard>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        <EasyButton main={paper.printed || signed || document !== 'ready'} icon="mail" label={t('easyReview.paper.tell', 'Tell {who} it is ready', { who: applicant })} loading={busy === 'tell'} disabled={busy !== null} onClick={() => void tell()} />
        {signed ? <EasyButton label={t('easyReview.paper.later', 'Do this later')} href={REVIEWS_PATH} /> : <EasyButton label={t('easyReview.paper.later', 'Do this later')} onClick={() => ask()} />}
      </Buttons>
      <AskAboutPaper
        open={asks}
        routeId={route.id}
        paper={paper}
        start={start}
        print={document === 'ready' ? { busy: busy === 'print', problem, onPrint: () => void print() } : null}
        onAnswered={(now) => {
          setAnswered(now);
          setAsking(false);
          setProblem(null);
          if (!now.signed) router.push(REVIEWS_PATH);
        }}
        onRefused={onRefused}
      />
    </EasyPage>
  );
}

/** Once it was said: who told the applicant, when, and where it waits. */
export function ToldReady({ route, page, nameOf }: { route: GuidedRoute; page: (to: string) => string; nameOf: (id: number | null) => string }) {
  const t = useTranslation('documents');
  const told = useTold(route, nameOf);
  return (
    <EasyPage wide title={t('easyReview.toldReady', 'The applicant knows the certificate is ready')}>
      {told !== null && <p>{told}</p>}
      <EasyCard>
        <h2 className="font-semibold">{t('easyReview.toldReady.where', 'Where it can be collected')}</h2>
        <p dir="auto" className="break-words whitespace-pre-line">{route.certificate?.place}</p>
      </EasyCard>
      <DatesSet dates={route.certificate?.dates} />
      <Buttons>
        <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </Buttons>
    </EasyPage>
  );
}

function useTold(route: GuidedRoute, nameOf: (id: number | null) => string): string | null {
  const t = useTranslation('documents');
  const { dateTime } = useDateDisplay();
  const at = route.certificate?.told_at ?? null;
  return at === null ? null : t('easyReview.toldReady.by', '{name} told them on {when}.', { name: nameOf(route.certificate?.told_by ?? null), when: dateTime(at) ?? '' });
}

/** On the ordinary page: where the certificate is, and the way to it for whoever signs. */
export function CertificateNotice({ route, nameOf }: { route: GuidedRoute; nameOf: (id: number | null) => string }) {
  const t = useTranslation('documents');
  const pathname = usePathname() ?? '';
  const told = useTold(route, nameOf);
  const { certificate } = route;
  if (certificate == null || !certificate.approved) return null;
  return (
    <section data-slot="certificate-notice" className="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border p-3 text-sm">
      <div className="min-w-0 space-y-1">
        <p className="font-medium">{told === null ? t('easyReview.notice.waits', 'Approved. The applicant is told when the signed certificate is ready.') : t('easyReview.toldReady', 'The applicant knows the certificate is ready')}</p>
        {told !== null && <p>{told}</p>}
        {certificate.place && <p dir="auto" className="whitespace-pre-line">{certificate.place}</p>}
        <DatesSet dates={certificate.dates} />
      </div>
      {certificate.can_tell && (
        <Button asChild>
          <Link href={`${pathname}?at=paper`}>{t('easyReview.open.certificate', 'Go to the certificate')}</Link>
        </Button>
      )}
    </section>
  );
}
