'use client';

/**
 * One vendor (design section 45 §4.2, MK.4, MK.5), on section 21's record page
 * until the brand team's card arrives.
 *
 * - Waiting: Approve is the main button, Refuse is outline. What it sent is read
 *   on this page, and that application is the one decided.
 * - Approved: change its terms, suspend it, remove it. Suspended: let it back.
 * - Facts: its plan, commission and where that comes from, categories, payment.
 * - Every application it made, with its answers and what became of it.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { BasisPoints, Fact, PaymentState, Problem, VendorStatusBadge, useCommissionFrom, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { useCategoryNames } from '@/components/platform/fields';
import { usePlatform } from '@/components/platform/platform-frame';
import { VendorReasonDialog, VendorTermsDialog, type ReasonAction } from '@/components/platform/vendor-dialogs';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_VENDORS, platformApi, type PlatformApplication, type PlatformField, type PlatformVendorDetail } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';

type Open = 'approve' | 'terms' | ReasonAction | null;

export default function VendorPage({ params }: { params: Promise<{ id: string }> }) {
  const id = Number(use(params).id);
  const t = useTranslation('admin');
  const vendor = useFetch(() => platformApi.vendor(id), [id]);

  if (vendor.error) {
    return (
      <LoadProblem
        forbidden={vendor.forbidden}
        message={t('marketplace.error.vendor', 'This vendor could not be loaded. It may not be on your platform.')}
        onRetry={() => void vendor.refetch()}
        area={t('marketplace.area', 'the platform')}
      />
    );
  }
  if (vendor.data === null) return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;

  return <VendorRecord vendor={vendor.data} onChanged={() => void vendor.refetchSilent()} />;
}

function VendorRecord({ vendor, onChanged }: { vendor: PlatformVendorDetail; onChanged: () => void }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const errorText = usePlatformErrorText();
  const commissionFrom = useCommissionFrom();
  const { has } = useCapabilities();
  const { platform, refetch } = usePlatform();
  const plans = useFetch(() => platformApi.plans(true), []);
  const categories = useFetch(() => platformApi.categories(), []);
  const categoryNames = useCategoryNames(categories.data?.data);
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const waiting = vendor.status === 'applied' ? vendor.applications.find((application) => application.outcome === null) : undefined;
  const plan = plans.data?.find((one) => one.id === vendor.plan?.id);

  const changed = (message: string) => {
    setOpen(null);
    toast.addToast(message, 'success');
    onChanged();
    refetch();
  };
  const act = async (work: () => Promise<unknown>, then: () => void) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      then();
    } catch (e) {
      setProblem(errorText(e));
    } finally {
      setBusy(false);
    }
  };
  const withdraw = () =>
    act(
      () => platformApi.withdraw(vendor.id),
      () => {
        toast.addToast(t('marketplace.withdraw.done', 'Invitation taken back.'), 'success');
        refetch();
        router.push('/platform/vendors');
      }
    );
  const resume = () =>
    act(
      () => platformApi.resume(vendor.id),
      () => changed(t('marketplace.resume.done', 'It can sell again.'))
    );

  let actions: React.ReactNode;
  if (!has(PLATFORM_VENDORS)) {
    actions = undefined;
  } else if (waiting) {
    actions = (
      <>
        <Button variant="outline" onClick={() => setOpen('refuse')} data-testid="vendor-refuse">
          {t('marketplace.refuse.action', 'Refuse')}
        </Button>
        <Button onClick={() => setOpen('approve')} data-testid="vendor-approve">
          <Icon name="check" />
          {t('marketplace.approve.action', 'Approve')}
        </Button>
      </>
    );
  } else if (vendor.status === 'invited') {
    actions = (
      <>
        <Button variant="outline" loading={busy} onClick={() => void withdraw()} data-testid="vendor-withdraw">
          {t('marketplace.withdraw.action', 'Take back the invitation')}
        </Button>
        <Button onClick={() => setOpen('terms')} data-testid="vendor-terms">
          <Icon name="edit" />
          {t('marketplace.terms.action', 'Change terms')}
        </Button>
      </>
    );
  } else if (vendor.status === 'approved' || vendor.status === 'suspended') {
    actions = (
      <>
        <Button variant="outline" onClick={() => setOpen('remove')} data-testid="vendor-remove">
          {t('marketplace.remove.action', 'Remove')}
        </Button>
        {vendor.status === 'approved' && (
          <Button variant="outline" onClick={() => setOpen('suspend')} data-testid="vendor-suspend">
            {t('marketplace.suspend.action', 'Suspend')}
          </Button>
        )}
        <Button variant={vendor.status === 'approved' ? 'default' : 'outline'} onClick={() => setOpen('terms')} data-testid="vendor-terms">
          <Icon name="edit" />
          {t('marketplace.terms.action', 'Change terms')}
        </Button>
        {vendor.status === 'suspended' && (
          <Button loading={busy} onClick={() => void resume()} data-testid="vendor-resume">
            {t('marketplace.resume.action', 'Let it sell again')}
          </Button>
        )}
      </>
    );
  }

  return (
    <div className="space-y-6 pb-16">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: name(platform.name, t('marketplace.title', 'Platform')), href: '/platform' },
              { label: t('marketplace.tab.vendors', 'Vendors'), href: '/platform/vendors' },
              { label: vendor.name },
            ]}
          />
        }
        title={vendor.name}
        action={actions}
      />

      <div className="flex flex-wrap items-center gap-3">
        <VendorStatusBadge status={vendor.status} />
        <bdi dir="ltr" className="text-muted-foreground">
          @{vendor.handle}
        </bdi>
      </div>

      <Problem>{problem}</Problem>

      <dl className="grid grid-cols-1 gap-4 rounded-lg border border-border bg-card p-5 sm:grid-cols-2 lg:grid-cols-3" data-testid="vendor-facts">
        <Fact label={t('marketplace.column.plan', 'Plan')}>
          {vendor.plan ? <span dir="auto">{name(vendor.plan.name)}</span> : <span className="text-muted-foreground">{t('marketplace.terms.noPlan', 'No plan')}</span>}
        </Fact>
        <Fact label={t('marketplace.column.commission', 'Commission')}>
          <BasisPoints value={vendor.commission_bp} /> <span className="text-sm font-normal text-muted-foreground">{commissionFrom(vendor, plan)}</span>
        </Fact>
        {vendor.payment && (
          <Fact label={t('marketplace.column.payment', 'Payment')}>
            <PaymentState payment={vendor.payment} />
          </Fact>
        )}
        <Fact label={t('marketplace.terms.categories', 'Sells in')}>
          {vendor.category_ids.length > 0 ? (
            <span dir="auto">{categoryNames(vendor.category_ids)}</span>
          ) : (
            <span className="text-muted-foreground">{t('marketplace.noCategories', 'No categories chosen')}</span>
          )}
        </Fact>
        {vendor.decided_at && (
          <Fact label={t('marketplace.decided', 'Last decision')}>
            <span className="inline-flex flex-wrap items-center gap-2">
              {vendor.decided_by && <Avatar name={vendor.decided_by.name} personId={vendor.decided_by.id} size={24} />}
              {vendor.decided_by && <span>{vendor.decided_by.name}</span>}
              <span className="font-normal text-muted-foreground">{dates.date(vendor.decided_at)}</span>
            </span>
          </Fact>
        )}
        {vendor.reason && (
          <Fact label={t('marketplace.reason.given', 'The reason given')} wide>
            <UserText className="whitespace-pre-line">{vendor.reason}</UserText>
          </Fact>
        )}
      </dl>

      {vendor.applications.length > 0 && (
        <section className="space-y-3" aria-labelledby="vendor-applications">
          <h2 id="vendor-applications" className="text-lg font-semibold">
            {t('marketplace.applications', 'What it sent')}
          </h2>
          <ul className="space-y-3">
            {vendor.applications.map((application) => (
              <li key={application.id}>
                <Application application={application} questions={vendor.questions} />
              </li>
            ))}
          </ul>
        </section>
      )}

      {open === 'terms' && <VendorTermsDialog vendor={vendor} applicationId={null} onClose={() => setOpen(null)} onDone={() => changed(t('marketplace.saved', 'Saved.'))} />}
      {open === 'approve' && waiting && (
        <VendorTermsDialog vendor={vendor} applicationId={waiting.id} onClose={() => setOpen(null)} onDone={() => changed(t('marketplace.approve.done', 'Approved. It has been told.'))} />
      )}
      {(open === 'refuse' || open === 'suspend' || open === 'remove') && (
        <VendorReasonDialog
          vendor={vendor}
          action={open}
          applicationId={waiting?.id ?? null}
          onClose={() => setOpen(null)}
          onDone={() => changed(t('marketplace.reason.done', 'Done. It has been told why.'))}
        />
      )}
    </div>
  );
}

/** One application: who sent it, its answers, and what became of it. */
function Application({ application, questions }: { application: PlatformApplication; questions: PlatformField[] }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const dates = useDateDisplay();
  const outcome = {
    approved: { look: 'success', text: t('marketplace.outcome.approved', 'Approved') },
    refused: { look: 'destructive', text: t('marketplace.outcome.refused', 'Refused') },
    withdrawn: { look: 'outline', text: t('marketplace.outcome.withdrawn', 'Taken back') },
  } as const;
  const became = application.outcome === null ? null : outcome[application.outcome as keyof typeof outcome];
  const said = (question: PlatformField, value: unknown): string => {
    if (typeof value === 'boolean') return value ? t('marketplace.yes', 'Yes') : t('marketplace.no', 'No');
    const choice = question.choices.find((one) => one.value === value);
    return choice ? name(choice.label) : String(value);
  };
  // An answer to a plugin that is off now has no question to show it by.
  const answers = questions.filter((question) => application.answers[question.key] !== undefined);

  return (
    <div className="space-y-4 rounded-lg border border-border bg-card p-5" data-testid={`application-${application.id}`}>
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        {application.applicant && <Avatar name={application.applicant.name} personId={application.applicant.id} size={24} />}
        <span className="font-medium">{application.applicant?.name ?? t('marketplace.someone', 'Someone who has left')}</span>
        {application.applied_at && <span className="text-sm text-muted-foreground">{dates.date(application.applied_at)}</span>}
        <Badge variant={became?.look ?? 'warning'}>{became?.text ?? t('marketplace.outcome.waiting', 'Waiting')}</Badge>
      </div>
      {answers.length > 0 && (
        <dl className="grid gap-4 sm:grid-cols-2">
          {answers.map((question) => (
            <Fact key={question.key} label={name(question.label)}>
              <UserText className="whitespace-pre-line">{said(question, application.answers[question.key])}</UserText>
            </Fact>
          ))}
        </dl>
      )}
      {application.reason && (
        <p className="text-sm text-muted-foreground">
          <UserText>{application.reason}</UserText>
        </p>
      )}
      {application.form_submission_id !== null && (
        <Link
          href={`/admin/routes/form_submission/${application.form_submission_id}`}
          className="inline-flex min-h-10 items-center text-link underline-offset-4 hover:underline"
          data-testid="application-form"
        >
          {t('marketplace.readForm', 'Read its answers to your form')}
        </Link>
      )}
    </div>
  );
}
