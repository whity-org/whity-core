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
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyButtons, EasyCard, EasyFailed, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api, apiFetch } from '@/lib/api/client';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { printPdf, readsPdfHere } from '@/lib/print-pdf';
import { saidBy } from './asking';
import { FileAnswer } from './file-answer';
import type { GuidedRoute } from './model';
import { EmailCard, Fact, Quoted } from './parts';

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

export function Paper({ route, version, page, signed, onSigned }: Pages & { signed: boolean; onSigned: (signed: boolean) => void }) {
  const t = useTranslation('documents');
  const router = useRouter();
  const certificate = useCertificate(route.id, version);
  const [printed, setPrinted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  if (certificate.data === null) return certificate.error ? <EasyFailed onRetry={() => void certificate.refetch()} /> : <EasyLoading />;
  const { document } = certificate.data;
  const address = `/api/v1/routes/${route.id}/final-document`;

  async function print() {
    // Opened by the press itself, or the browser would stop it as a pop-up.
    if (!readsPdfHere()) {
      window.open(address, '_blank');
      setPrinted(true);
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const response = await apiFetch(address);
      if (!response.ok) throw new Error('certificate');
      printPdf(new Blob([await response.arrayBuffer()], { type: 'application/pdf' }));
      setPrinted(true);
    } catch {
      setProblem(t('easyReview.paper.printFailed', 'The certificate did not open. Try again.'));
    } finally {
      setBusy(false);
    }
  }

  if (document === 'waiting') {
    return (
      <EasyPage wide title={t('easyReview.paper.waiting', 'The certificate is being made')}>
        <p>{t('easyReview.paper.waiting.line', 'It is approved. The certificate takes a few minutes. You find it on your list too.')}</p>
        <EasyButtons>
          <EasyButton main label={t('easyReview.paper.look', 'Look again')} loading={certificate.loading} onClick={() => void certificate.refetch()} />
          <EasyButton label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        </EasyButtons>
      </EasyPage>
    );
  }

  return (
    <EasyPage wide title={t('easyReview.paper.title', 'Print the certificate and sign it')}>
      {document === 'ready' ? (
        <>
          <FileAnswer address={address} file={{ id: 0, field_key: '', filename: t('easyReview.paper.name', 'Certificate'), content_type: 'application/pdf' }} />
          <EasyButtons>
            <EasyButton icon="print" label={printed ? t('easyReview.paper.again', 'Print it again') : t('easyReview.paper.print', 'Print')} loading={busy} disabled={busy} onClick={() => void print()} />
          </EasyButtons>
        </>
      ) : (
        <EasyNote icon="alert">{t('easyReview.paper.failed', 'Whity could not make the certificate. An administrator can try again under “Show everything”. If you have a certificate on paper, you can sign that one.')}</EasyNote>
      )}
      <label className="flex min-h-16 cursor-pointer items-center gap-4 rounded-card border border-input bg-card px-5 py-3.5 hover:bg-muted has-checked:border-primary has-checked:ring-2 has-checked:ring-primary has-checked:ring-inset has-focus-visible:outline-2 has-focus-visible:outline-offset-4 has-focus-visible:outline-ring">
        <input
          type="checkbox"
          className="peer sr-only"
          checked={signed}
          onChange={(event) => {
            setProblem(null);
            onSigned(event.target.checked);
          }}
        />
        <span aria-hidden="true" className="grid size-7 shrink-0 place-items-center rounded-control border-2 border-input text-primary-foreground peer-checked:border-primary peer-checked:bg-primary peer-checked:[&>svg]:block">
          <Icon name="check" size={20} className="hidden" />
        </span>
        <span className="min-w-0 font-semibold">{t('easyReview.paper.signed', 'I signed the printed certificate by hand')}</span>
      </label>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        <EasyButton
          main
          label={t('easyReview.paper.tell', 'Tell the applicant it’s ready')}
          onClick={() => (signed ? router.push(page('tell')) : setProblem(t('easyReview.paper.missing', 'Print it, sign it, then tick the box.')))}
        />
        <EasyButton label={t('easyReview.paper.later', 'Do this later')} href={REVIEWS_PATH} />
      </EasyButtons>
    </EasyPage>
  );
}

export function TellReady({ route, version, page, applicant, place, onPlace, onTold, onRefused }: Pages & { applicant: string; place: string | null; onPlace: (place: string) => void; onTold: () => void; onRefused: () => void }) {
  const t = useTranslation('documents');
  const changedSince = useChangedSince();
  const certificate = useCertificate(route.id, version);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  if (certificate.data === null) return certificate.error ? <EasyFailed onRetry={() => void certificate.refetch()} /> : <EasyLoading />;
  const { emailed, email } = certificate.data;
  // Where the last one was collected, until they write something else.
  const where = place ?? certificate.data.place;

  async function send() {
    if (where.trim() === '') {
      setProblem(t('easyReview.tell.missing', 'Write where it can be collected.'));
      return;
    }
    setBusy(true);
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
      setProblem(changedSince(response.status, error) ?? saidBy(error, failed));
      onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={t('easyReview.tell.title', 'Tell {who} the certificate is ready?', { who: applicant })}>
      <EasyText label={t('easyReview.tell.where', 'Where can it be collected?')} hint={t('easyReview.tell.hint', 'The place, the days and the hours.')} value={where} onChange={onPlace} maxLength={MAX_PLACE} rows={3} />
      {emailed && email !== null && (
        <EmailCard to={applicant} language={email.language} subject={email.subject} button={email.button}>
          <p className="font-semibold">{email.heading}</p>
          <p className="break-words">
            {email.before}
            <strong className="font-semibold">
              <bdi>{email.title}</bdi>
            </strong>
            {email.after}
          </p>
          {where.trim() !== '' && <Quoted>{where.trim()}</Quoted>}
        </EmailCard>
      )}
      <ul className="grid gap-3">
        {emailed ? (
          <Fact icon="mail">{t('easyReview.tell.notInside', 'The certificate itself is not in the email.')}</Fact>
        ) : (
          <Fact icon="mail">{t('easyReview.backcheck.noEmail', 'No email goes to {who}. They find it when they open Whity.', { who: applicant })}</Fact>
        )}
        <Fact icon="alert">{t('easyReview.tell.once', 'This can’t be taken back.')}</Fact>
      </ul>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        <EasyButton main icon="mail" label={t('easyReview.tell.send', 'Tell {who}', { who: applicant })} loading={busy} disabled={busy} onClick={() => void send()} />
        <EasyButton icon="chevron-left" label={t('easyReview.tell.back', 'Back to the certificate')} href={page('paper')} />
      </EasyButtons>
    </EasyPage>
  );
}

/** Once it was said: who told the applicant, when, and where it waits. */
export function ToldReady({ route, page, nameOf }: { route: GuidedRoute; page: (to: string) => string; nameOf: (id: number | null | undefined) => string }) {
  const t = useTranslation('documents');
  const told = useTold(route, nameOf);
  return (
    <EasyPage wide title={t('easyReview.toldReady', 'The applicant knows the certificate is ready')}>
      {told !== null && <p>{told}</p>}
      <EasyCard>
        <h2 className="font-semibold">{t('easyReview.toldReady.where', 'Where it can be collected')}</h2>
        <p dir="auto" className="break-words whitespace-pre-line">{route.certificate?.place}</p>
      </EasyCard>
      <EasyButtons>
        <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </EasyButtons>
    </EasyPage>
  );
}

function useTold(route: GuidedRoute, nameOf: (id: number | null | undefined) => string): string | null {
  const t = useTranslation('documents');
  const { dateTime } = useDateDisplay();
  const at = route.certificate?.told_at ?? null;
  return at === null ? null : t('easyReview.toldReady.by', '{name} told them on {when}.', { name: nameOf(route.certificate?.told_by), when: dateTime(at) ?? '' });
}

/** On the ordinary page: where the certificate is, and the way to it for whoever signs. */
export function CertificateNotice({ route, nameOf }: { route: GuidedRoute; nameOf: (id: number | null | undefined) => string }) {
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
      </div>
      {certificate.can_tell && (
        <Button asChild>
          <Link href={`${pathname}?at=paper`}>{t('easyReview.open.certificate', 'Go to the certificate')}</Link>
        </Button>
      )}
    </section>
  );
}
