'use client';

/**
 * `/@handle/sell` (design section 45 §4.2, MK.5, SU.1): a platform's page for
 * workspaces that want to sell on it, in its own brand. `proxy.ts` serves it
 * from here. Anyone can read it; applying needs an account and a workspace, so
 * the button signs in first and comes back to this page.
 */

import { use } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { PublicOutcome } from '@/components/auth/public-outcome';
import { PublicShell } from '@/components/auth/public-shell';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { useAuth } from '@/lib/auth-context';
import type { WorkspaceBrand } from '@/lib/branding-context';
import { rememberCustomerAreaReturn } from '@/lib/customer-area-return';
import { applyHref, platformApi, sellPath } from '@/lib/platform/api';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';
import { localizedText } from '@whity/ui/localized-text';

export default function SellPage({ params }: { params: Promise<{ handle: string }> }) {
  const handle = use(params).handle.toLowerCase();
  const t = useTranslation('customer');
  const language = useLanguageCode();
  const router = useRouter();
  const { user, isLoading } = useAuth();
  const platform = useFetch(() => platformApi.publicPage(handle), [handle]);

  if (platform.loading) {
    return (
      <PublicShell wide>
        <div className="h-64 animate-pulse rounded-card bg-muted" aria-busy="true" />
      </PublicShell>
    );
  }
  if (platform.error || platform.data === null) {
    return (
      <PublicShell>
        {platform.error ? (
          <PublicOutcome icon="offline" tone="muted" title={t('sell.failed', 'This page didn’t load')} description={t('sell.failedBody', 'Check your connection and try again.')}>
            <Button onClick={() => void platform.refetch()}>{t('sell.retry', 'Try again')}</Button>
          </PublicOutcome>
        ) : (
          <PublicOutcome
            icon="store"
            tone="muted"
            testId="sell-gone"
            title={t('sell.gone', 'This page isn’t open')}
            description={t('sell.goneBody', 'Check the address you were given, or ask the business that sent it to you.')}
          />
        )}
      </PublicShell>
    );
  }

  const { name: names, about: abouts, categories, takes_applications: open, joins_at_once: atOnce, brand } = platform.data;
  const name = localizedText(names, language);
  const about = localizedText(abouts, language);
  const start = () => {
    if (user) {
      router.push(applyHref(handle));
      return;
    }
    rememberCustomerAreaReturn(sellPath(handle));
    router.push(`/login?next=${encodeURIComponent(sellPath(handle))}`);
  };
  const steps = [
    t('sell.step.keep', 'You keep your own workspace, with your stock, money and customers.'),
    atOnce ? t('sell.step.atOnce', 'Apply here, and you can sell at once.') : t('sell.step.apply', 'Apply here. A person reads it, and you hear back by email.'),
    t('sell.step.see', '{name} sees what you sell here, never your books, staff or other customers.', { name }),
  ];

  return (
    <PublicShell wide brand={(brand as WorkspaceBrand | null) ?? null}>
      <Card className="border-t-4 border-t-primary">
        <CardContent className="space-y-6 py-8" data-testid="sell-page">
          <div className="space-y-3">
            <h1 className="text-2xl font-semibold">{t('sell.title', 'Sell on {name}', { name })}</h1>
            {about && <UserText className="block whitespace-pre-line text-muted-foreground">{about}</UserText>}
          </div>
          {categories.length > 0 && (
            <div className="space-y-2">
              <h2 className="font-semibold">{t('sell.categories', 'What is sold here')}</h2>
              <ul className="flex flex-wrap gap-2">
                {categories
                  .filter((category) => category.level === 1)
                  .map((category) => (
                    <li key={category.key}>
                      <Badge variant="outline">
                        <span dir="auto">{localizedText(category.name, language)}</span>
                      </Badge>
                    </li>
                  ))}
              </ul>
            </div>
          )}
          {open ? (
            <>
              <ul className="list-disc space-y-2 ps-5">
                {steps.map((step) => (
                  <li key={step}>{step}</li>
                ))}
              </ul>
              <div className="space-y-4">
                <Button size="lg" className="w-full sm:w-auto" onClick={start} disabled={isLoading} data-testid="sell-start">
                  {user ? t('sell.start', 'Start') : t('sell.signIn', 'Sign in and start')}
                </Button>
                {!user && !isLoading && (
                  <p className="text-sm text-muted-foreground">
                    {t('sell.noAccount', 'No workspace yet?')}{' '}
                    <Link href="/register" className="text-primary underline-offset-4 hover:underline">
                      {t('sell.register', 'Make one')}
                    </Link>
                    {t('sell.registerThen', ', then open this page again.')}
                  </p>
                )}
              </div>
            </>
          ) : (
            <p data-testid="sell-closed">{t('sell.closed', '{name} adds its vendors by invitation. Ask them to invite your workspace by its @handle.', { name })}</p>
          )}
        </CardContent>
      </Card>
    </PublicShell>
  );
}
