'use client';

import { usePathname } from 'next/navigation';
import { AuthGate } from '@/components/auth-gate';
import { Sidebar } from '@/components/sidebar';
import { BrandBar } from '@/components/skin/brand-bar';
import { useBranding } from '@/lib/branding-context';
import { TopBar } from '@/components/shell/top-bar';
import { AppCommandPalette } from '@/components/shell/app-command-palette';
import { WebExtensionOverlays } from '@/lib/plugin-web-extensions';
import { MaintenanceNotice } from '@/components/shell/maintenance-notice';
import { PlanLimitBanner } from '@/components/billing/plan-limit-banner';
import { WorkspaceTrialBanner } from '@/components/billing/workspace-trial-banner';
import { NameQuestion } from '@/components/auth/name-question';
import { TwoStepReminderBanner } from '@/components/auth/two-step-reminder-banner';
import { WorkspacePauseBanner, WorkspacePauseGate, WorkspacePauseProvider } from '@/components/billing/workspace-pause';
import { EASY_PAGE_ID, EasyPhoneBar, EasyTopBar } from '@/components/easy/easy-frame';
import { EasyPartsHost } from '@/components/easy/easy-parts';
import { EasyQuestion } from '@/components/easy/easy-question';
import { useEasyMode } from '@/lib/easy-mode';
import { useDisplayPreferences } from '@whity/ui/display-preferences';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@whity/ui/utils';
import { MORE_PATH, PhoneNav } from '@/components/shell/phone-nav';
import { PageSearchHost } from '@/components/shell/page-search';
import { DataTableLabels } from '@/components/shell/data-table-labels';
import { LiveUpdates } from '@/components/shell/live-updates';
import { PushOffer } from '@/components/pwa/push-offer';
import { LookQuestion } from '@/components/looks/look-question';
import { SplashAfterSignIn } from '@/components/splash/splash-after-sign-in';
import { AppSwitchSheet } from '@/components/pwa/app-switch-sheet';
import { CustomerAreaReturn } from '@/components/customer-area/customer-area-return';
import { ReportInBar } from '@/components/problem-reports/report-problem';
import { CustomerPages } from '@/components/customer-area/customer-pages';

/**
 * The standard app shell: sidebar + a padded, max-width content column; on a
 * phone (under 640px) the tab bar instead of the sidebar (`PwNav`).
 *
 * The authentication/first-run rules live in `<AuthGate>` (shared with
 * `app/(editor)/layout.tsx`, the full-screen shell), so this layout is now only
 * about CHROME.
 */
export default function ProtectedLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <AuthGate>
      {/* WHIT-1416: back to the customer area page sign-in started from. */}
      <CustomerAreaReturn />
      {/* WHIT-1495: hears when a chat changes, and says the person is here. */}
      <LiveUpdates />
      {/* WHIT-1812: Easy or Full, first in the queue after sign-in, where a workspace asks. */}
      <EasyQuestion />
      {/* WHIT-1619: a customer's form pages wear the customer area, not the staff menu. */}
      <CustomerPages staff={<StaffShell>{children}</StaffShell>}>{children}</CustomerPages>
    </AuthGate>
  );
}

/**
 * `fixed inset-0` (not `h-screen`, which is only a same-magnitude
 * *coincidence* with the viewport, not a binding to it) takes the shell
 * out of document flow entirely: it always exactly covers the viewport
 * no matter how tall its content wants to be, so `body` never grows past
 * one viewport height and the window itself can never scroll. `main`'s
 * own `overflow-auto` remains the ONLY scroll container — without this,
 * a tall page (e.g. Settings after WC-fbdc31a2 added the email-addresses
 * card) grows `body` too, producing a second, outer window scrollbar
 * that clips the fixed sidebar out of view as you scroll it.
 * Being fixed, it also ignores body's safe-area padding (#1733), so it
 * carries the insets itself (physical sides: the notch doesn't mirror).
 * Under 640px the phone's tab bar (PwNav) takes the bottom 4.5rem and the
 * search field (WHIT-1813) the 3.5rem above it, so the shell stops above them and `main`, sticky save bars included, ends where
 * the bar begins; while the keyboard is open the bar is `hidden` and the
 * room comes back.
 *
 * In easy mode (WHIT-1800) the easy bars take the place of the sidebar, the top
 * bar and the tab bar, and the asks that can wait are left out. The page keeps
 * its place in the tree, so changing mode never opens it again and never loses
 * what was typed. A browser that doesn't know the person yet waits for the answer,
 * a few seconds at most, rather than showing the full app first.
 */
function StaffShell({ children }: Readonly<{ children: React.ReactNode }>) {
  // WHIT-1722: a skin may put the navigation across the top instead.
  const skinLayout = useBranding().skin?.shell.layout ?? 'sidebar';
  const easy = useEasyMode();
  const pathname = usePathname();
  const known = useDisplayPreferences().appModeKnown !== false;
  const t = useTranslation('common');
  const layout = easy ? 'topbar' : skinLayout;
  const topbar = layout === 'topbar';
  if (!known) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <p role="status" className="text-lg">{t('authGate.loading', 'Loading...')}</p>
      </div>
    );
  }
  return (
    <PageSearchHost off={easy}>
    <div data-shell-root="" data-shell-layout={layout} className={cn(
        'data-[shell-layout=topbar]:flex-col fixed inset-0 flex overflow-hidden bg-background pt-[env(safe-area-inset-top)] pr-[env(safe-area-inset-right)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)]',
        // The room for a phone's tab bar and search field is "Search on a phone" in globals.css.
        // The easy phone bar stands in the column itself, so it needs no room kept for it.
      )}
    >
      {/* Sidebar - responsive widths handled in component */}
      {/* Shell chrome hides for printing and on a screen in focus mode
          (a plugin's <ScreenLayout focus />): see globals.css. */}
      <div data-shell-chrome="" className="contents">
        {!easy && (topbar ? <BrandBar /> : <Sidebar />)}
      </div>

      {/* Outside the chrome above: filling in a form hides that, and the way out of easy mode stays. */}
      {easy && <EasyTopBar />}

      {/* Main Content */}
      <WorkspacePauseProvider>
      {/* --shell-top is the top bar's height, for whatever sticks below it. */}
      <main className="min-w-0 flex-1 overflow-auto [--shell-top:4.25rem] [[data-shell-layout=topbar]_&]:[--shell-top:0px]">
        {/* WHIT-147: the top bar holds search (⌘K); the palette mounts once per shell. */}
        <div data-shell-chrome="" className="contents">
        {/* The brand bar holds search itself. */}
        {!topbar && <TopBar />}
        <MaintenanceNotice />
        {/* TplPlanLimit (BM.11): past a plan limit, for people who can change the plan. */}
        <PlanLimitBanner />
        {/* WHIT-1207: a further workspace's trial ending, or read-only after it, with Pay. */}
        <WorkspaceTrialBanner />
        {/* 2026-11-22: an expired or canceled workspace: read-only for payers, with Billing. */}
        <WorkspacePauseBanner />
        {/* WC-525: a two-step rule's grace period, with the date and the way to set it up. */}
        <TwoStepReminderBanner />
        {/* WHIT-1980: what somebody nobody has named wants to be called; on Home, once, and they can skip it. */}
        <NameQuestion on="/dashboard" />
        </div>
        {/* Gutters 16px on phones, 24 from 640, 32 from 768 (register 4.5).
            A page marked data-full-width (the calendar, CV.1) takes the whole width. */}
        <div data-shell-content="" {...(easy ? { id: EASY_PAGE_ID, tabIndex: -1 } : {})} className="outline-none p-4 sm:p-6 md:p-8 max-w-7xl has-[[data-full-width]]:max-w-none">
          {/* WHIT-1077: the notifications ask, after sign-in on any page, until answered.
              On a phone it waits for a page with room: a screen marked data-fills-phone
              (Chat) is sized to the screen, and the card would push it below the edge.
              On an easy review page it waits too: that page asks one thing at a time. */}
          {!easy && <PushOffer className="mb-6 max-sm:[[data-shell-content]:has([data-fills-phone])_&]:hidden [[data-shell-content]:has([data-easy-sizes])_&]:hidden print:hidden" />}
          {/* People who can't pay a paused workspace see why, and who can (2026-11-22). */}
          {/* Register EZ.10: a page without an easy version says so. globals.css hides it on an easy one. */}
          {easy && pathname !== MORE_PATH && (
            <p data-easy-ordinary="" className="mb-6 rounded-card border border-border bg-card px-4 py-3 text-sm print:hidden">
              {t('easy.ordinary', 'This is the full page. Home takes you back to the large buttons.')}
            </p>
          )}
          <DataTableLabels>
            <WorkspacePauseGate><EasyPartsHost>{children}</EasyPartsHost></WorkspacePauseGate>
          </DataTableLabels>
          {/* WHIT-2180: a navigation across the top has no room at its end, so it stands under the page. */}
          {topbar && !easy && (
            <div data-shell-chrome="" className="mt-10 flex justify-end print:hidden">
              <ReportInBar />
            </div>
          )}
        </div>
      </main>
      </WorkspacePauseProvider>
      <AppCommandPalette />
      {/* Plugin overlays over every page, such as a tour's step card (beside the page, never in place of it). */}
      <WebExtensionOverlays />
      {/* WHIT-1803: the splash waiting for this person, at most one for each sign-in. */}
      <SplashAfterSignIn easy={easy} />
      {/* WHIT-1819: one question about the look, only while two are compared. */}
      <LookQuestion />
      {easy ? <EasyPhoneBar /> : <PhoneNav />}
      {/* WHIT-1155: on a phone's browser, open the installed app or install it. */}
      {!easy && <AppSwitchSheet />}
    </div>
    </PageSearchHost>
  );
}
