'use client';

import { useEffect, useState } from 'react';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import type { DateDisplay } from '@whity/features/datetime';
import { Icon } from '@whity/ui/icon';

/**
 * What Settings › Connect a tool shares between its list, its New key sheet
 * and a key's page (WHIT-1470, design section 43 §7).
 */

/** The page's translate function: these screens' words live in the `admin` domain. */
export function useFeedTranslation(): TranslateFn {
  const t = useTranslation('admin');
  return t;
}

export type Expiry = '90d' | '1y' | 'never';

export interface FeedDatasetInfo {
  name: string;
  title: { en: string; ar: string };
  readable: boolean;
}

export interface FeedOverview {
  address: string;
  enabled: boolean;
  deployment_enabled: boolean;
  can_turn_off: boolean;
  is_owner: boolean;
  expiries: Expiry[];
  datasets: FeedDatasetInfo[];
}

export interface FeedKey {
  id: number;
  name: string;
  prefix: string;
  made_by: { profile_id: number; name: string | null };
  datasets: string[] | '*';
  expires_at: string | null;
  last_used_at: string | null;
  last_used_tool: string | null;
  requests_today: number | null;
  revoked_at: string | null;
  revoked_by: string | null;
  created_at: string | null;
  status: 'active' | 'expired' | 'revoked';
}

export interface FeedKeyDetail extends FeedKey {
  usage: { day: string; requests: number; rows: number }[];
  datasets_now: FeedDatasetInfo[];
  address: string;
}

export interface MadeKey extends FeedKey {
  secret: string;
  address: string;
}

/** A dataset's title in the reader's language. */
export function datasetTitle(dataset: { title: { en: string; ar: string } }, language: string | null): string {
  return (language ?? "en").startsWith('ar') ? dataset.title.ar : dataset.title.en;
}

/** The server's message, or the fallback. */
export async function errorText(response: Response, fallback: string): Promise<string> {
  try {
    const body = (await response.json()) as { error?: unknown };
    if (typeof body.error === 'string' && body.error !== '') return body.error;
  } catch {
    // no JSON body
  }
  return fallback;
}

/** "Power BI, 2 hours ago", or a dash when the key was never used or dates are hidden. */
export function lastUsed(key: FeedKey, t: TranslateFn, dates: DateDisplay): string {
  if (key.last_used_at === null) return t('dataFeed.lastUsed.never', 'Not used yet');
  const when = dates.relative(key.last_used_at, {
    seconds: (count) => t('dataFeed.when.seconds', '{count} seconds ago', { count }),
    minutes: (count) => t('dataFeed.when.minutes', '{count} minutes ago', { count }),
    hours: (count) => t('dataFeed.when.hours', '{count} hours ago', { count }),
    days: (count) => t('dataFeed.when.days', '{count} days ago', { count }),
  });
  if (key.last_used_tool && when) return t('dataFeed.lastUsed.toolWhen', '{tool}, {when}', { tool: key.last_used_tool, when });
  return when ?? key.last_used_tool ?? '—';
}

export function expiryText(key: FeedKey, t: TranslateFn, dates: DateDisplay): string {
  if (key.status === 'revoked') return t('dataFeed.status.revoked', 'Revoked');
  if (key.expires_at === null) return t('dataFeed.expiry.never', 'Never');
  if (key.status === 'expired') return t('dataFeed.status.expired', 'Expired');
  return dates.date(key.expires_at) ?? '—';
}

export function datasetsText(key: FeedKey, t: TranslateFn): string {
  if (key.datasets === '*') return t('dataFeed.datasets.all', 'All they can see');
  return key.datasets.join(', ');
}

/** True under 640px, where the page uses the phone's rows and bottom sheets (PW.1). */
export function usePhoneWidth(): boolean {
  const [phone, setPhone] = useState(false);
  useEffect(() => {
    const query = window.matchMedia('(max-width: 639px)');
    const update = () => setPhone(query.matches);
    update();
    query.addEventListener('change', update);
    return () => query.removeEventListener('change', update);
  }, []);
  return phone;
}

/** The tools the New key sheet explains, in its tab order. */
export const TOOLS = ['powerbi', 'powerbiService', 'excelWindows', 'excelMac', 'tableau'] as const;
export type Tool = (typeof TOOLS)[number];

export function toolName(tool: Tool, t: TranslateFn): string {
  switch (tool) {
    case 'powerbi':
      return t('dataFeed.tool.powerbi', 'Power BI Desktop');
    case 'powerbiService':
      return t('dataFeed.tool.powerbiService', 'Power BI service');
    case 'excelWindows':
      return t('dataFeed.tool.excelWindows', 'Excel on Windows');
    case 'excelMac':
      return t('dataFeed.tool.excelMac', 'Excel on Mac');
    case 'tableau':
      return t('dataFeed.tool.tableau', 'Tableau');
  }
}

/** The steps for one tool. The menus are the tools' English names (Q6). */
export function toolSteps(tool: Tool, t: TranslateFn): string[] {
  switch (tool) {
    case 'powerbi':
      return [
        t('dataFeed.steps.powerbi.one', 'In Power BI Desktop, choose Get data, then OData feed.'),
        t('dataFeed.steps.powerbi.two', 'Paste the feed address and choose OK.'),
        t('dataFeed.steps.powerbi.three', 'Choose Basic. Type key as the user name and paste your key as the password. Choose Connect.'),
        t('dataFeed.steps.powerbi.four', 'Tick the datasets you want, such as Invoices and Contacts, and choose Load.'),
      ];
    case 'powerbiService':
      return [
        t('dataFeed.steps.powerbiService.one', 'Publish your report from Power BI Desktop to the Power BI service.'),
        t('dataFeed.steps.powerbiService.two', 'In the service, open the semantic model’s Settings, then Data source credentials, and choose Edit credentials.'),
        t('dataFeed.steps.powerbiService.three', 'Choose Basic, type key as the user name and paste your key as the password. No gateway is needed.'),
        t('dataFeed.steps.powerbiService.four', 'Turn on Scheduled refresh and choose how often. The figures refresh on their own.'),
      ];
    case 'excelWindows':
      return [
        t('dataFeed.steps.excelWindows.one', 'In Excel, choose Data, then Get Data, From Other Sources, From OData Feed.'),
        t('dataFeed.steps.excelWindows.two', 'Paste the feed address and choose OK.'),
        t('dataFeed.steps.excelWindows.three', 'Choose Basic, type key as the user name and paste your key as the password. Choose Connect.'),
        t('dataFeed.steps.excelWindows.four', 'Pick the datasets and choose Load. Data, then Refresh All, brings in the latest figures.'),
      ];
    case 'excelMac':
      return [
        t('dataFeed.steps.excelMac.one', 'In Excel, choose Data, then Get Data (Power Query), and choose OData.'),
        t('dataFeed.steps.excelMac.two', 'Paste the feed address and choose Next.'),
        t('dataFeed.steps.excelMac.three', 'Choose Basic, type key as the user name and paste your key as the password.'),
        t('dataFeed.steps.excelMac.four', 'Pick the datasets and choose Load. Refresh All brings in the latest figures.'),
      ];
    case 'tableau':
      return [
        t('dataFeed.steps.tableau.one', 'In Tableau, under Connect, choose More, then OData.'),
        t('dataFeed.steps.tableau.two', 'Paste the feed address with a dataset name at its end, such as …/odata/v1/Invoices.'),
        t('dataFeed.steps.tableau.three', 'Choose Username and Password. Type key as the user name and paste your key as the password. Choose Sign In.'),
        t('dataFeed.steps.tableau.four', 'Add each dataset you need the same way and join them in Tableau.'),
      ];
  }
}

/**
 * Where the brand team's screenshot of a step will go (section 43 §13). Until
 * then a plain placeholder, labelled with the interface it shows.
 */
export function ScreenshotPlaceholder({ tool, t }: { tool: Tool; t: TranslateFn }) {
  return (
    <div
      className="flex aspect-[16/9] w-full flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-border bg-muted/40 p-4 text-center text-xs text-muted-foreground"
      data-testid={`data-feed-shot-${tool}`}
    >
      <Icon name="image" size={20} />
      <span>{t('dataFeed.shot.placeholder', 'Screenshot of {tool}, English interface, coming soon', { tool: toolName(tool, t) })}</span>
    </div>
  );
}
