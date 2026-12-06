'use client';

/**
 * Applying to a platform for the workspace that is open (design section 45
 * §4.2, MK.5). `/@handle/sell` leads here once the person has signed in. It
 * always says which workspace is applying, and another can be chosen first.
 */

import { use } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { ApplicationForm } from '@/components/platform/application-form';
import { Labelled, useLocalName } from '@/components/platform/bits';
import { useCurrentWorkspace } from '@/components/settings/scope';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useAuth } from '@/lib/auth-context';
import { PLATFORM_MEMBERSHIP, platformApi, type PlatformSignup } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';

const PAGE = '/admin/settings/platform';

export default function ApplyPage({ params }: { params: Promise<{ handle: string }> }) {
  const handle = decodeURIComponent(use(params).handle).toLowerCase();
  const t = useTranslation('admin');
  const name = useLocalName();
  const router = useRouter();
  const toast = useToast();
  const workspace = useCurrentWorkspace();
  const { memberships, switchTenant } = useAuth();
  const { has, loading } = useCapabilities();
  const mayApply = has(PLATFORM_MEMBERSHIP);
  const platform = useFetch(() => platformApi.publicPage(handle), [handle]);
  const signup = useFetch(() => (mayApply ? platformApi.signup(handle) : Promise.resolve(null)), [handle, mayApply, workspace.id]);

  const title = platform.data ? t('marketplace.apply.title', 'Sell on {platform}', { platform: name(platform.data.name) }) : t('marketplace.apply.titlePlain', 'Sell on a platform');
  const choose =
    memberships.length > 1 ? (
      <div className="max-w-md">
        <Labelled id="apply-workspace" label={t('marketplace.apply.workspace', 'Which workspace will sell there?')}>
          <FieldSelect
            id="apply-workspace"
            value={workspace.id === undefined ? '' : String(workspace.id)}
            onChange={(id) => {
              // Stay here, in the other workspace.
              switchTenant(Number(id), { land: false }).catch(() => toast.addToast(t('marketplace.apply.switchFailed', 'That workspace could not be opened. Try again.'), 'error'));
            }}
            options={memberships.map((one) => ({ value: String(one.tenant_id), label: one.tenant_names ? name(one.tenant_names as Record<string, string>, one.tenant_name) : one.tenant_name }))}
          />
        </Labelled>
      </div>
    ) : (
      <p>
        {t('marketplace.apply.for', 'You are applying for:')} <UserText className="font-semibold">{workspace.name}</UserText>
      </p>
    );

  let body: React.ReactNode;
  if (platform.error || signup.error) {
    body = (
      <LoadProblem
        forbidden={signup.forbidden}
        message={t('marketplace.error.load', 'The platform could not be loaded.')}
        onRetry={() => {
          void platform.refetch();
          void signup.refetch();
        }}
        area={t('marketplace.membershipArea', 'selling on a platform')}
      />
    );
  } else if (!loading && !mayApply) {
    body = <NoAccess area={t('marketplace.membershipArea', 'selling on a platform')} permission={PLATFORM_MEMBERSHIP} />;
  } else if (platform.loading || signup.loading || loading) {
    body = <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  } else if (platform.data === null) {
    body = (
      <Alert>
        <AlertDescription>{t('marketplace.apply.gone', 'There is no open platform at this address. Check the link you were given.')}</AlertDescription>
      </Alert>
    );
  } else if (signup.data && signup.data.can_apply) {
    body = (
      <Card>
        <CardContent className="pt-6">
          <ApplicationForm
            key={workspace.id}
            handle={handle}
            signup={signup.data}
            onSent={() => {
              toast.addToast(t('marketplace.apply.sent', 'Sent.'), 'success');
              router.push(PAGE);
            }}
          />
        </CardContent>
      </Card>
    );
  } else if (signup.data) {
    body = <CannotApply why={signup.data.why_not} />;
  }

  return (
    <div className="max-w-2xl space-y-6 pb-16">
      <AdminHeader title={title} />
      {choose}
      {body}
    </div>
  );
}

/** Why this workspace can't apply, in the reader's language, and where to go from here. */
function CannotApply({ why }: { why: PlatformSignup['why_not'] }) {
  const t = useTranslation('admin');
  const words: Record<string, string> = {
    invited: t('marketplace.whyNot.invited', 'This platform has invited your workspace already. Read what it offers and accept it.'),
    not_open: t('marketplace.whyNot.closed', 'This platform isn’t taking applications now.'),
    already_vendor: t('marketplace.whyNot.already', 'Your workspace is on a platform already, or has applied to one. It can be on one at a time.'),
  };
  return (
    <div className="space-y-4" data-testid="cannot-apply">
      <Alert>
        <AlertDescription>{words[why?.code ?? ''] ?? why?.message}</AlertDescription>
      </Alert>
      <Button asChild>
        <Link href={PAGE}>{t('marketplace.whyNot.see', 'See where you stand')}</Link>
      </Button>
    </div>
  );
}
