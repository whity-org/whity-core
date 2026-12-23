'use client';

/**
 * Home (A01; TplHome, TplHomeMember, TplAdminDashboard). One home, built per
 * person (H.1): each card appears only when the person can see what it shows.
 *
 * Each part decides for itself whether it appears, except where the page has to
 * lay it out around another part.
 */

import { useState } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding } from '@/lib/branding-context';
import { SkinArt } from '@/components/skin/skin-art';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { AgentsToday } from './agents-today';
import { AppointmentsReportCard } from '@/components/calendar/appointments-report-card';
import { SalesPipelineCard } from '@/components/crm/sales-pipeline-card';
import { FinishSettingUp } from './finish-setting-up';
import { TemplateExamples } from './template-examples';
import { TemplateUpdateNotices } from '@/components/workspace-templates/template-updates';
import { HomeApps } from './home-apps';
import { MyGoals } from './my-goals';
import { PlatformCards } from './platform-cards';
import { RecentDocuments } from './recent-documents';
import { partOfDay } from './relative-time';
import { useDashboard, type DashboardSetup } from './use-dashboard';
import { WaitingForYou } from './waiting-for-you';
import { localizedText } from '@whity/ui/localized-text';
import { PageTitle } from '@whity/ui/page-title';
import { SkinSlot } from '@/lib/plugin-web-extensions';
import { EasyHome } from '@/components/easy/easy-home';
import { EasyOr } from '@/components/easy/easy-parts';

/** No app setup points yet: one array, so the card doesn't refetch every render. */
const NO_SETUP: DashboardSetup[] = [];

/** The system tenant's id: its people are the platform's operators. */
const SYSTEM_TENANT_ID = 0;

/** In easy mode Home is one next step and a few large actions (docs/design/53-easy-mode.md section 4). */
export default function DashboardPage() {
  const greeting = useGreeting();
  return (
    <EasyOr easy={<EasyHome greeting={greeting} />}>
      <FullHome greeting={greeting} />
    </EasyOr>
  );
}

function useGreeting(): string {
  const t = useTranslation('common');
  const { user } = useAuth();
  // The first name, as the card greets: "Good morning, Rana".
  const name = user?.display_name?.trim().split(/\s+/)[0];
  return name
    ? {
        morning: t('dashboard.greeting.morningName', 'Good morning, {name}', { name }),
        afternoon: t('dashboard.greeting.afternoonName', 'Good afternoon, {name}', { name }),
        evening: t('dashboard.greeting.eveningName', 'Good evening, {name}', { name }),
      }[partOfDay()]
    : {
        morning: t('dashboard.greeting.morning', 'Good morning'),
        afternoon: t('dashboard.greeting.afternoon', 'Good afternoon'),
        evening: t('dashboard.greeting.evening', 'Good evening'),
      }[partOfDay()];
}

function FullHome({ greeting }: { greeting: string }) {
  const dates = useDateDisplay();
  const { memberships, user } = useAuth();
  const capabilities = useCapabilitiesContext();
  const homeArt = useBranding().skin?.art.home;
  // Bumped when a decision is made so Agents today follows Waiting for you.
  const [refreshKey, setRefreshKey] = useState(0);
  // What apps add (SDK 1.115): setup points and widgets, shared by two parts.
  const dashboard = useDashboard();

  const currentLanguage = useLanguageCode();
  const membership = memberships.find((m) => m.tenant_id === user?.tenant_id);
  const workspace = membership
    ? localizedText(membership.tenant_names, currentLanguage, membership.tenant_name_language, membership.tenant_name)
    : undefined;
  // Through the shared date display, so a workspace that hides dates shows none.
  const date = dates.date(new Date().toISOString());

  return (
    <div className="grid gap-6">
      <header className="flex items-center justify-between gap-4">
        <div className="min-w-0">
          <h1 className="font-heading text-3xl font-semibold text-heading"><PageTitle>{greeting}</PageTitle></h1>
          <p className="mt-1 text-sm text-muted-foreground">{[date, workspace].filter((part) => part).join(' · ')}</p>
        </div>
        {/* SDK 1.256: the brand's own drawing. */}
        {homeArt && <SkinArt art={homeArt} data-slot="skin-home-art" className="h-16 w-auto max-w-[35%] shrink-0 object-contain sm:h-24" />}
      </header>

      {/* WHIT-1722: a product's own welcome, with its skin. */}
      <SkinSlot name="home.hero" className="empty:hidden" />

      {capabilities.has('settings:write') && <TemplateUpdateNotices />}
      {capabilities.has('settings:write') && <TemplateExamples />}

      <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
        <div className="grid gap-6">
          <WaitingForYou onChange={() => setRefreshKey((key) => key + 1)} />
          <RecentDocuments />
        </div>
        <div className="grid gap-6">
          <AgentsToday refreshKey={refreshKey} />
          {/* WHIT-1512: the person's own goals, for people who see goals. */}
          {capabilities.has('goals:read') && <MyGoals />}
          {/* WHIT-1437 (AP.8): this month's appointments, for people who see the reports. */}
          {capabilities.has('calendar:reports') && <AppointmentsReportCard />}
          {capabilities.has('deals:read') && <SalesPipelineCard />}
          <FinishSettingUp canSetUp={capabilities.has('settings:write')} apps={dashboard.data?.setup ?? NO_SETUP} />
        </div>
      </div>

      {/* Platform cards are for operators: the system tenant, with stats:read. */}
      {user?.tenant_id === SYSTEM_TENANT_ID && capabilities.has('stats:read') && <PlatformCards />}

      <HomeApps dashboard={dashboard.data} onDashboardChange={dashboard.refetch} />
    </div>
  );
}
