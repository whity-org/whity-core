/**
 * The proposal catalog and the provider price book as the web uses them
 * (WHIT-1476, design section 44 §4, §9, PQ.3-PQ.5, PQ.15-PQ.17). Types come
 * from the generated schema; every call goes through the typed `api` client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state);
 * a refused write keeps the server's sentence for 409 and 422, which says what
 * to change (text missing in one language, an option still needed).
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type ProposalCatalog = Schemas['ProposalCatalog'];
export type ProposalGroup = Schemas['ProposalGroup'];
export type ProposalOption = Schemas['ProposalOption'];
export type ProposalOptionVersion = Schemas['ProposalOptionVersion'];
export type ProposalTemplate = Schemas['ProposalTemplate'];
export type ProposalPriceEntry = Schemas['ProposalPriceEntry'];
export type ProposalPriceCheck = Schemas['ProposalPriceCheck'];
export type DraftRequest = Schemas['ProposalDraftRequest'];
export type PriceRequest = Schemas['ProposalPriceEntryUpdateRequest'];

export const PROPOSALS_READ = 'proposals:read';
export const PROPOSALS_CATALOG = 'proposals:catalog';

export const PRICE_UNITS = ['month', 'year', 'once', 'per_1000', 'per_unit'] as const;
export type PriceUnit = (typeof PRICE_UNITS)[number];

/** Text in both languages, as every field of the catalog holds it. */
export interface Bilingual {
  en?: string;
  ar?: string;
}

/** A refused request, with the HTTP status and the server's sentence. */
export class ProposalsRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly code: string | null = null,
    /** What the server said about it, such as the options that need this one. */
    public readonly details: Record<string, unknown> = {}
  ) {
    super(message);
    this.name = 'ProposalsRequestError';
  }
}

export interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

export function refused(result: Result, fallback: string): ProposalsRequestError {
  const error = result.error as { error?: unknown; details?: Record<string, unknown> } | null | undefined;
  const text = typeof error?.error === 'string' && error.error !== '' ? error.error : null;
  const code = typeof error?.details?.code === 'string' ? error.details.code : null;
  return new ProposalsRequestError(fallback, result.response.status, text, code, error?.details ?? {});
}

export function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

export function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

export interface PriceList {
  data: ProposalPriceEntry[];
  stale: number;
  missing: number;
}

export interface PublishedReady {
  published: { option_id: number; key: string }[];
  waiting: { option_id: number; key: string; reason: string }[];
}

const path = (id: number) => ({ params: { path: { id } } });

export const proposalsApi = {
  catalogs: async (archived = false) =>
    read<ProposalCatalog[]>(await api.GET('/api/v1/proposals/catalogs', { params: { query: archived ? { archived: 'true' } : {} } }), 'The catalogs could not be loaded'),
  catalog: async (id: number, archived = false) =>
    read<ProposalCatalog>(await api.GET('/api/v1/proposals/catalogs/{id}', { params: { path: { id }, query: archived ? { archived: 'true' } : {} } }), 'The catalog could not be loaded'),
  createCatalog: async (body: Schemas['ProposalCatalogRequest']) => send<ProposalCatalog>(await api.POST('/api/v1/proposals/catalogs', { body }), 'The catalog could not be added'),
  updateCatalog: async (id: number, body: Schemas['ProposalCatalogUpdateRequest']) =>
    send<ProposalCatalog>(await api.PATCH('/api/v1/proposals/catalogs/{id}', { ...path(id), body }), 'The catalog could not be saved'),
  publishReady: async (catalogId: number) =>
    send<PublishedReady>(await api.POST('/api/v1/proposals/catalogs/{id}/publish', { ...path(catalogId), body: {} }), 'The options could not be published'),
  createGroup: async (catalogId: number, body: Schemas['ProposalGroupRequest']) =>
    send<ProposalGroup>(await api.POST('/api/v1/proposals/catalogs/{id}/groups', { ...path(catalogId), body }), 'It could not be added'),
  updateGroup: async (id: number, body: Schemas['ProposalGroupUpdateRequest']) =>
    send<ProposalGroup>(await api.PATCH('/api/v1/proposals/groups/{id}', { ...path(id), body }), 'It could not be saved'),
  option: async (id: number) => read<ProposalOption>(await api.GET('/api/v1/proposals/options/{id}', path(id)), 'The option could not be loaded'),
  createOption: async (catalogId: number, body: Schemas['ProposalOptionRequest']) =>
    send<ProposalOption>(await api.POST('/api/v1/proposals/catalogs/{id}/options', { ...path(catalogId), body }), 'The option could not be added'),
  updateOption: async (id: number, body: Schemas['ProposalOptionUpdateRequest']) =>
    send<ProposalOption>(await api.PATCH('/api/v1/proposals/options/{id}', { ...path(id), body }), 'The option could not be saved'),
  saveDraft: async (id: number, body: DraftRequest) =>
    send<ProposalOption>(await api.PATCH('/api/v1/proposals/options/{id}/draft', { ...path(id), body }), 'The draft could not be saved'),
  discardDraft: async (id: number) => send<ProposalOption>(await api.DELETE('/api/v1/proposals/options/{id}/draft', path(id)), 'The draft could not be thrown away'),
  publish: async (id: number, note: string) =>
    send<ProposalOption>(await api.POST('/api/v1/proposals/options/{id}/publish', { ...path(id), body: { note } }), 'The option could not be published'),
  createTemplate: async (catalogId: number, body: Schemas['ProposalTemplateRequest']) =>
    send<ProposalTemplate>(await api.POST('/api/v1/proposals/catalogs/{id}/templates', { ...path(catalogId), body }), 'The template could not be added'),
  updateTemplate: async (id: number, body: Schemas['ProposalTemplateUpdateRequest']) =>
    send<ProposalTemplate>(await api.PATCH('/api/v1/proposals/templates/{id}', { ...path(id), body }), 'The template could not be saved'),
  prices: async (filter: { q?: string; stale?: boolean; archived?: boolean } = {}): Promise<PriceList> => {
    const query: Record<string, string> = {};
    if (filter.q && filter.q.trim() !== '') query.q = filter.q.trim();
    if (filter.stale) query.stale = 'true';
    if (filter.archived) query.archived = 'true';
    const result = await api.GET('/api/v1/proposals/price-book', { params: { query } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The price book could not be loaded');
    return result.data as PriceList;
  },
  createPrice: async (body: Schemas['ProposalPriceEntryRequest']) => send<ProposalPriceEntry>(await api.POST('/api/v1/proposals/price-book', { body }), 'The price could not be added'),
  updatePrice: async (id: number, body: PriceRequest) =>
    send<ProposalPriceEntry>(await api.PATCH('/api/v1/proposals/price-book/{id}', { ...path(id), body }), 'The price could not be saved'),
  priceChecks: async (id: number) => read<ProposalPriceCheck[]>(await api.GET('/api/v1/proposals/price-book/{id}/checks', path(id)), 'The history could not be loaded'),
};

/** The server's sentence for a refusal worth showing (409, 422), else our own words. */
export function proposalsErrorText(error: unknown): string {
  if (error instanceof ProposalsRequestError) {
    return (error.status === 422 || error.status === 409) && error.serverMessage !== null ? error.serverMessage : error.message;
  }
  return error instanceof Error ? error.message : String(error);
}

/** Where a suggested rate, usual hours or a customer's answers waiting in the inbox open; null for anything else. */
export function proposalsInboxHref(item: { resource_type?: string | null; resource_id?: string | null; meta?: unknown }): string | null {
  if (item.resource_type === 'proposal' && item.resource_id) return `/sales/proposals/${encodeURIComponent(item.resource_id)}`;
  if (item.resource_type === 'proposal_option') return '/sales/proposals/calibration';
  const catalog = (item.meta as { catalog_id?: unknown } | null | undefined)?.catalog_id;
  return item.resource_type === 'proposal_rate' && typeof catalog === 'number' ? `/sales/settings/rates/${catalog}` : null;
}

/** Arabic digits a person typed, as the ones the server reads. */
export function westernDigits(text: string): string {
  return text.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0));
}

/** "30", "1.5" or "1:30" typed by a person → minutes, or null when it can't be read. */
export function parseHours(typed: string): number | null {
  const v = westernDigits(typed).trim();
  const clock = /^(\d{1,4}):([0-5]\d)$/.exec(v);
  if (clock) return Number(clock[1]) * 60 + Number(clock[2]);
  return /^\d{1,4}(\.\d{1,4})?$/.test(v) ? Math.round(Number(v) * 60) : null;
}

/** Minutes as hours: 1800 → "30", 90 → "1:30". */
export function hoursText(minutes: number): string {
  const m = minutes % 60;
  return m === 0 ? String(minutes / 60) : `${Math.floor(minutes / 60)}:${String(m).padStart(2, '0')}`;
}

/** Basis points as the percentage people type: 4000 → "40", 1250 → "12.5". */
export function percentText(bp: number | null | undefined): string {
  return bp == null ? '' : String(bp / 100);
}

/** A percentage typed by a person → basis points; null when empty; NaN when it isn't one. */
export function parsePercent(typed: string): number | null {
  const v = westernDigits(typed).replace('%', '').trim();
  if (v === '') return null;
  return /^\d{1,3}(\.\d{1,2})?$/.test(v) && Number(v) <= 100 ? Math.round(Number(v) * 100) : Number.NaN;
}

/** A short key from an English name: "App foundation" → "app-foundation". */
export function keyFrom(name: string): string {
  return name
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 60)
    .replace(/-+$/g, '');
}

/** Text with its blank languages left out, ready to send. */
export function filled(text: Bilingual): Bilingual {
  const en = text.en?.trim() ?? '';
  const ar = text.ar?.trim() ?? '';
  return { ...(en !== '' ? { en } : {}), ...(ar !== '' ? { ar } : {}) };
}

/** Whether text is there in one language and missing in the other. */
export function oneLanguageOnly(text: Bilingual): boolean {
  const { en, ar } = filled(text);
  return (en === undefined) !== (ar === undefined);
}

/** What a list shows for an option: its current version, or its draft when it never had one. */
export function shownVersion(option: ProposalOption): ProposalOptionVersion | null {
  return option.current ?? option.draft ?? null;
}
