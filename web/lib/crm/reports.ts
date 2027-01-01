/**
 * Sales › Reports and the dashboard card as the web uses them (WHIT-1460,
 * design section 42 §9). Every amount is a list of lines, one per currency;
 * the screens never add them up (CU.1).
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { refused } from '@/lib/crm/api';
import { ForbiddenError } from '@/lib/forbidden';

export type CrmReport = components['schemas']['CrmReport'];
export type CrmDashboardCard = components['schemas']['CrmDashboardCard'];

export const DEALS_REPORTS = 'deals:reports';

export type ReportKey = 'by_stage' | 'forecast' | 'win_rate' | 'lost_reasons' | 'sales_cycle' | 'stage_conversion' | 'activity' | 'leads';
export const REPORT_KEYS: ReportKey[] = ['by_stage', 'forecast', 'win_rate', 'lost_reasons', 'sales_cycle', 'stage_conversion', 'activity', 'leads'];
/** Reports that describe now, not a period: no period filter. */
export const SNAPSHOT_REPORTS: ReportKey[] = ['by_stage', 'forecast'];

export type ReportPeriod = 'this_month' | 'last_month' | 'last_3_months' | 'last_6_months' | 'last_12_months';
export const REPORT_PERIODS: ReportPeriod[] = ['this_month', 'last_month', 'last_3_months', 'last_6_months', 'last_12_months'];
export type WinRateBy = 'owner' | 'pipeline' | 'source';

export interface MoneyLine {
  currency: string;
  count?: number;
  value_minor?: number;
  weighted_minor?: number;
  won_minor?: number;
  lost_minor?: number;
  rate?: number | null;
}

/** A report row: its key, its label (text, or {en, ar}) and the report's own fields. */
export interface ReportRow {
  key: string;
  label: string | Record<string, string>;
  money?: MoneyLine[];
  [field: string]: unknown;
}

export interface ReportQuery {
  period?: ReportPeriod | null;
  from?: string | null;
  to?: string | null;
  pipelineId?: number | null;
  owner?: number | 'me' | null;
  by?: WinRateBy | null;
}

function query(q: ReportQuery): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  if (q.from && q.to) {
    out.from = q.from;
    out.to = q.to;
  } else if (q.period) {
    out.period = q.period;
  }
  if (q.pipelineId) out.pipeline_id = q.pipelineId;
  if (q.owner) out.owner = String(q.owner);
  if (q.by) out.by = q.by;
  return out;
}

export const reportsApi = {
  report: async (key: ReportKey, q: ReportQuery): Promise<CrmReport> => {
    const result = await api.GET('/api/v1/crm/reports/{key}', { params: { path: { key }, query: query(q) } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The report could not be loaded');
    return (result.data as { data: CrmReport }).data;
  },
  card: async (): Promise<CrmDashboardCard> => {
    const result = await api.GET('/api/v1/crm/dashboard-card');
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw new Error('The card could not be loaded');
    return (result.data as { data: CrmDashboardCard }).data;
  },
};

/** The spreadsheet's address, in the reader's language. */
export function reportCsvUrl(key: ReportKey, q: ReportQuery, language: string): string {
  const params = new URLSearchParams();
  for (const [k, v] of Object.entries({ ...query(q), format: 'csv', lang: language })) {
    params.set(k, String(v));
  }
  return `/api/v1/crm/reports/${key}?${params.toString()}`;
}

/** A rate, 0 to 1, as "12.5%" with Western digits; "–" when there is nothing to count. */
export function percent(rate: number | null | undefined): string {
  return rate === null || rate === undefined ? '–' : `${(rate * 100).toFixed(1)}%`;
}

/** Days with one decimal, Western digits; "–" when there is nothing to count. */
export function days(value: number | null | undefined): string {
  return value === null || value === undefined ? '–' : value.toFixed(1);
}
