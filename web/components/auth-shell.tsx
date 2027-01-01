'use client';

/**
 * The card every signed-out page sits in (docs/design/components/TplAuthSignIn):
 * the workspace's logo, or the Whity mark with the product name, then the
 * title and one line under it. Used by sign-in, password reset and invitations.
 *
 * With an `aside` (sign-in, #1734) it becomes two columns on wide screens: the
 * brand panel on the start side and the form on the end side, mirrored by the
 * grid in RTL and stacked, form first, on phones. Whity's own console shows the
 * lockup; a white-labelled workspace (`isWhiteLabel`) shows its own logo, gets
 * `.wy-theme-partner` and the "Built on Whity" credit at the foot, and never
 * the Whity patterns.
 */

import { Mark } from '@whity/ui/mark';
import { Lockup } from '@whity/ui/lockup';
import { TenantLogo } from '@whity/ui/tenant-logo';
import { BuiltOnWhity } from '@whity/ui/built-on-whity';
import { OperatorCreditLine } from '@/components/operator-credit';
import { LanguageSwitcher, useTranslation } from '@whity/features/i18n';
import { ReportAtFoot } from '@/components/problem-reports/report-problem';
import { useBranding } from '@/lib/branding-context';
import type { Branding } from '@/lib/branding';
import { SkinSignIn } from '@/components/skin/skin-sign-in';

/**
 * A workspace shown under its own name or logo is white-labelled. A main
 * colour alone is not: Whity's own console may set one (app.whity.dev does)
 * and is still Whity.
 */
export function isWhiteLabel(branding: Branding): boolean {
  return (
    branding.siteName.trim() !== 'Whity' || branding.logoWideUrl !== null || branding.logoSquareUrl !== null
  );
}

export function AuthShell({
  title,
  subtitle,
  icon,
  aside,
  children,
}: {
  title: string;
  subtitle?: string;
  /** A round state icon above the title (an outcome, TplWelcomeWorkspace); centred layout only. */
  icon?: React.ReactNode;
  /** The brand panel. Turns the page into the two-column sign-in layout. */
  aside?: React.ReactNode;
  children: React.ReactNode;
}) {
  const branding = useBranding();
  const t = useTranslation('auth');

  // WHIT-1722: the skin's own sign-in layout and artwork, for every signed-out page (WHIT-1739).
  if (branding.skin) {
    return (
      <SkinSignIn title={title} subtitle={subtitle} icon={icon} verify={Boolean(aside)} skin={branding.skin}>
        {children}
        <ReportAtFoot known={false} className="mt-6" />
      </SkinSignIn>
    );
  }

  if (aside) {
    const partner = isWhiteLabel(branding);
    return (
      <div
        data-brand={partner ? 'partner' : 'whity'}
        className={partner ? 'wy-theme-partner grid min-h-screen bg-background lg:grid-cols-2' : 'grid min-h-screen bg-background lg:grid-cols-2'}
      >
        {/* From 1024px the brand side sits at the start and the form at the end
            (TplSignInTwoColumn, WHIT-1044); on phones the form comes first. */}
        <main className="flex flex-col bg-card px-4 pt-4 pb-8 sm:px-10 lg:order-last lg:min-h-screen">
          <div className="flex justify-end">
            <LanguageSwitcher
              variant="dropdown"
              className="h-10 cursor-pointer rounded-control border border-input bg-card px-2.5 text-sm text-foreground outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30"
            />
          </div>
          <div className="flex flex-1 items-center justify-center py-8">
            <div className="w-full max-w-sm space-y-6">
              <div className="space-y-5">
                {partner ? (
                  <TenantLogo
                    name={branding.siteName}
                    src={branding.logoWideUrl ?? branding.logoSquareUrl}
                    darkSrc={branding.logoWideUrl ? branding.logoWideDarkUrl : branding.logoSquareDarkUrl}
                    shape={branding.logoWideUrl ? 'wide' : 'square'}
                    size={branding.logoWideUrl ? 40 : 32}
                    // WHIT-1553: a larger slot on sign-in, set by the workspace's logo size.
                    height="sign-in"
                  />
                ) : (
                  <Lockup size={32} />
                )}
                <div className="space-y-1">
                  <h1 className="font-heading text-2xl font-semibold text-heading">{title}</h1>
                  {subtitle ? <p className="text-muted-foreground">{subtitle}</p> : null}
                </div>
              </div>
              {children}
            </div>
          </div>
          {/* WHIT-932: the workspace's plan may remove the credit. */}
          {partner && branding.builtOnWhity ? (
            <footer className="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
              <BuiltOnWhity label={t('join.builtOn', 'Built on Whity')} />
              <OperatorCreditLine credit={branding.credit} />
            </footer>
          ) : null}
          <ReportAtFoot known={false} className="mt-3 self-center" />
        </main>
        {aside}
      </div>
    );
  }

  return (
    <div className="flex min-h-screen flex-col items-center justify-center gap-4 bg-background p-4">
      <div className="w-full max-w-md space-y-5 rounded-card border border-border bg-card p-6 shadow-sm sm:p-8">
        <div className="flex flex-col items-center gap-4 text-center">
          {branding.logoWideUrl ? (
            <TenantLogo
              name={branding.siteName}
              src={branding.logoWideUrl}
              darkSrc={branding.logoWideDarkUrl}
              shape="wide"
              height="sign-in"
            />
          ) : (
            <span className="flex items-center gap-2 text-lg font-semibold text-foreground">
              <Mark size={32} label="" />
              {branding.siteName}
            </span>
          )}
          {icon}
          <div className="space-y-1">
            <h1 className="font-heading text-xl font-semibold text-heading">{title}</h1>
            {subtitle ? <p className="text-sm text-muted-foreground">{subtitle}</p> : null}
          </div>
        </div>
        {children}
      </div>
      <ReportAtFoot known={false} />
    </div>
  );
}
