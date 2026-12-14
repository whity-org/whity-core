/**
 * KPIs as the web uses them (WHIT-1511, design section 48). Types come from
 * the generated schema; every call goes through the typed `api` client.
 *
 * A number arrives as decimal text ("73194.25") and stays text: it is null
 * when the person may not see it, which a page says in words, never as zero.
 */

import type { components } from '@whity/api-client';
import { moneyText } from '@whity/ui/money/currency';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Kpi = Schemas['Kpi'];
export type KpiRecord = Schemas['KpiRecord'];
export type KpiValue = Schemas['KpiValue'];
export type KpiHistoryValue = Schemas['KpiHistoryValue'];
export type KpiChoices = Schemas['KpiChoices'];
export type KpiRequest = Schemas['KpiRequest'];
export type KpiUpdateRequest = Schemas['KpiUpdateRequest'];
export type KpiValueRequest = Schemas['KpiValueRequest'];
export type KpiTargetsRequest = Schemas['KpiTargetsRequest'];
export type KpiUnit = Kpi['unit'];

export const GOALS_READ = 'goals:read';

/** A refused request with the server's sentence, which says what to change. */
export class KpiRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null
  ) {
    super(message);
    this.name = 'KpiRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function refused(result: Result, fallback: string): KpiRequestError {
  const error = result.error as { error?: unknown } | null | undefined;
  const text = typeof error?.error === 'string' && error.error !== '' ? error.error : null;
  return new KpiRequestError(fallback, result.response.status, text);
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

export interface KpiList {
  data: Kpi[];
  can: { create: boolean };
}

export const kpisApi = {
  list: async (archived: boolean): Promise<KpiList> => {
    const result = await api.GET('/api/v1/kpis', { params: { query: archived ? { archived: 'true' } : {} } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The KPIs could not be loaded');
    return result.data as KpiList;
  },
  choices: async () => read<KpiChoices>(await api.GET('/api/v1/kpis/choices'), 'The choices could not be loaded'),
  get: async (id: number) => read<KpiRecord>(await api.GET('/api/v1/kpis/{id}', { params: { path: { id } } }), 'The KPI could not be loaded'),
  history: async (id: number) => read<KpiHistoryValue[]>(await api.GET('/api/v1/kpis/{id}/values', { params: { path: { id } } }), 'The numbers could not be loaded'),
  create: async (body: KpiRequest) => send<KpiRecord>(await api.POST('/api/v1/kpis', { body }), 'The KPI could not be added'),
  update: async (id: number, body: KpiUpdateRequest) => send<KpiRecord>(await api.PATCH('/api/v1/kpis/{id}', { params: { path: { id } }, body }), 'The KPI could not be saved'),
  setTargets: async (id: number, body: KpiTargetsRequest) => send<KpiRecord>(await api.PUT('/api/v1/kpis/{id}/targets', { params: { path: { id } }, body }), 'The targets could not be saved'),
  enter: async (id: number, body: KpiValueRequest) => send<KpiRecord>(await api.POST('/api/v1/kpis/{id}/values', { params: { path: { id } }, body }), 'The number could not be saved'),
  count: async (id: number) => send<KpiRecord>(await api.POST('/api/v1/kpis/{id}/count', { params: { path: { id } } }), 'The KPI could not be counted'),
};

/** The server's sentence when it refused the request, or null for anything else. */
export function refusalText(error: unknown): string | null {
  return error instanceof KpiRequestError && error.status >= 400 && error.status < 500 ? error.serverMessage : null;
}

/** A number as people read it, always left to right: "$73,194.25", "25.5%", "1,240". */
export function kpiText(value: string, unit: KpiUnit, currency?: string | null): string {
  if (unit === 'money' && currency) {
    return moneyText(Number(value.replace('.', '')), currency);
  }
  const negative = value.startsWith('-');
  const [whole = '0', fraction] = value.replace('-', '').split('.');
  const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (fraction === undefined ? '' : `.${fraction}`);
  return (negative ? '−' : '') + grouped + (unit === 'percent' ? '%' : '');
}
