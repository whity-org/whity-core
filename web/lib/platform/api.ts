/**
 * Platforms and their vendors as the web uses them (WHIT-1519, design section
 * 45 §4, register MK.2-MK.6). Types come from the generated schema; every call
 * goes through the typed `api` client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state); a
 * refused write becomes a `PlatformRequestError` that keeps the server's
 * sentence, its `code` (`terms_changed`, `wrong_status`, `vetoed`) and the field
 * it is about, for the screen to branch on.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Platform = Schemas['PlatformDetail'];
export type PlatformUpdate = Schemas['PlatformUpdateRequest'];
export type PlatformVendor = Schemas['PlatformVendor'];
export type PlatformVendorDetail = Schemas['PlatformVendorDetail'];
export type PlatformApplication = Schemas['PlatformApplication'];
export type PlatformField = Schemas['PlatformField'];
export type PlatformPayment = Schemas['PlatformPayment'];
export type PlatformPlan = Schemas['PlatformPlan'];
export type PlatformCategory = Schemas['PlatformCategory'];
export type PlatformRule = Schemas['PlatformRule'];
export type PlatformRuleValue = Schemas['PlatformRuleValue'];
export type PlatformReport = Schemas['PlatformReport'];
export type PlatformMembership = Schemas['PlatformMembership'];
export type PlatformPlace = Schemas['PlatformPlace'];
export type PlatformSignup = Schemas['PlatformSignup'];
export type PublicPlatform = Schemas['PublicPlatform'];
export type VendorTerms = Schemas['PlatformVendorTerms'];
export type VendorStatus = PlatformVendor['status'];

export const VENDOR_STATUSES: VendorStatus[] = ['applied', 'invited', 'approved', 'suspended', 'refused', 'left'];

export const PLATFORM_READ = 'platform:read';
export const PLATFORM_VENDORS = 'platform:vendors';
export const PLATFORM_RULES = 'platform:rules';
export const PLATFORM_MEMBERSHIP = 'platform:membership';

/** The plan limits core knows, in the order the plan form asks for them. */
export const LISTINGS_LIMIT = 'listings.max';
export const ORDERS_LIMIT = 'orders.per_month';

/** A refused request, with the HTTP status, code and field the screen branches on. */
export class PlatformRequestError extends Error {
  constructor(
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly code: string | null,
    public readonly field: string | null,
    public readonly body: unknown
  ) {
    super(serverMessage ?? 'The request failed');
    this.name = 'PlatformRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

/** What a refused request threw, for a call made outside `platformApi`. */
export function refused(result: Result): PlatformRequestError {
  const error = result.error as { error?: unknown; details?: { code?: unknown; field?: unknown } } | null | undefined;
  const text = (value: unknown) => (typeof value === 'string' && value !== '' ? value : null);
  return new PlatformRequestError(result.response.status, text(error?.error), text(error?.details?.code), text(error?.details?.field), error);
}

function read<T>(result: Result): T {
  if (result.response.status === 403) throw new ForbiddenError();
  return send<T>(result);
}

function send<T>(result: Result): T {
  if (!result.response.ok) throw refused(result);
  return (result.data as { data: T }).data;
}

const one = (id: number) => ({ params: { path: { id } } });
/** These take no body; the client still sends JSON. */
const nothing = { body: {} as never };

export interface VendorFilter {
  status?: VendorStatus | null;
  q?: string;
  limit?: number;
  offset?: number;
}

export const platformApi = {
  // ---- the owner's side ----
  platform: async () => read<Platform | null>(await api.GET('/api/v1/platform')),
  start: async (body: Schemas['PlatformRequest']) => send<Schemas['Platform']>(await api.POST('/api/v1/platform', { body })),
  update: async (body: PlatformUpdate) => send<Schemas['Platform']>(await api.PATCH('/api/v1/platform', { body })),

  vendors: async (f: VendorFilter = {}): Promise<{ data: PlatformVendor[]; total: number }> => {
    const result = await api.GET('/api/v1/platform/vendors', {
      params: {
        query: {
          limit: f.limit ?? 50,
          ...(f.offset ? { offset: f.offset } : {}),
          ...(f.status ? { status: f.status } : {}),
          ...(f.q && f.q.trim() !== '' ? { q: f.q.trim() } : {}),
        },
      },
    });
    const data = read<PlatformVendor[]>(result);
    return { data, total: (result.data as { meta: { total: number } }).meta.total };
  },
  vendor: async (id: number) => read<PlatformVendorDetail>(await api.GET('/api/v1/platform/vendors/{id}', one(id))),
  invite: async (handle: string, terms: VendorTerms) =>
    send<PlatformVendor>(await api.POST('/api/v1/platform/vendors', { body: { handle, ...terms } })),
  changeVendor: async (id: number, body: VendorTerms) => send<PlatformVendor>(await api.PATCH('/api/v1/platform/vendors/{id}', { ...one(id), body })),
  approve: async (id: number, applicationId: number, terms: VendorTerms) =>
    send<PlatformVendor>(await api.POST('/api/v1/platform/vendors/{id}/approve', { ...one(id), body: { application_id: applicationId, ...terms } })),
  refuse: async (id: number, applicationId: number, reason: string) =>
    send<PlatformVendor>(await api.POST('/api/v1/platform/vendors/{id}/refuse', { ...one(id), body: { application_id: applicationId, reason } })),
  suspend: async (id: number, reason: string) =>
    send<PlatformVendor>(await api.POST('/api/v1/platform/vendors/{id}/suspend', { ...one(id), body: { reason } })),
  remove: async (id: number, reason: string) =>
    send<PlatformVendor>(await api.POST('/api/v1/platform/vendors/{id}/remove', { ...one(id), body: { reason } })),
  resume: async (id: number) => send<PlatformVendor>(await api.POST('/api/v1/platform/vendors/{id}/resume', { ...one(id), ...nothing })),
  withdraw: async (id: number) => send<unknown>(await api.POST('/api/v1/platform/vendors/{id}/withdraw', { ...one(id), ...nothing })),

  rules: async () => read<PlatformRule[]>(await api.GET('/api/v1/platform/rules')),
  setRule: async (key: string, value: number | boolean | string, from: string | null) =>
    send<PlatformRule>(await api.PUT('/api/v1/platform/rules/{key}', { params: { path: { key } }, body: { value, ...(from === null ? {} : { from }) } })),
  ruleHistory: async (key: string) => read<PlatformRuleValue[]>(await api.GET('/api/v1/platform/rules/{key}/history', { params: { path: { key } } })),

  plans: async (archived = false) => read<PlatformPlan[]>(await api.GET('/api/v1/platform/plans', { params: { query: archived ? { archived: 'true' } : {} } })),
  addPlan: async (body: Schemas['PlatformPlanRequest']) => send<PlatformPlan>(await api.POST('/api/v1/platform/plans', { body })),
  changePlan: async (id: number, body: Schemas['PlatformPlanUpdateRequest']) =>
    send<PlatformPlan>(await api.PATCH('/api/v1/platform/plans/{id}', { ...one(id), body })),

  categories: async (): Promise<{ data: PlatformCategory[]; fields: PlatformField[] }> => {
    const result = await api.GET('/api/v1/platform/categories');
    const data = read<PlatformCategory[]>(result);
    return { data, fields: (result.data as { meta: { fields: PlatformField[] } }).meta.fields };
  },
  addCategory: async (body: Schemas['PlatformCategoryRequest']) => send<PlatformCategory>(await api.POST('/api/v1/platform/categories', { body })),
  changeCategory: async (id: number, body: Schemas['PlatformCategoryUpdateRequest']) =>
    send<PlatformCategory>(await api.PATCH('/api/v1/platform/categories/{id}', { ...one(id), body })),
  deleteCategory: async (id: number) => send<unknown>(await api.DELETE('/api/v1/platform/categories/{id}', one(id))),

  reports: async () => read<Pick<PlatformReport, 'key' | 'label' | 'columns'>[]>(await api.GET('/api/v1/platform/reports')),
  report: async (key: string, from: string, until: string) =>
    read<PlatformReport>(
      await api.GET('/api/v1/platform/reports/{key}', { params: { path: { key }, query: { ...(from ? { from } : {}), ...(until ? { until } : {}) } } })
    ),

  // ---- the vendor's side ----
  membership: async () => read<PlatformMembership>(await api.GET('/api/v1/platform/membership')),
  accept: async (id: number, terms: string) => send<PlatformMembership>(await api.POST('/api/v1/platform/membership/{id}/accept', { ...one(id), body: { terms } })),
  decline: async (id: number) => send<PlatformMembership>(await api.POST('/api/v1/platform/membership/{id}/decline', { ...one(id), ...nothing })),
  leave: async () => send<PlatformMembership>(await api.POST('/api/v1/platform/leave', nothing)),
  pay: async () => send<{ url: string }>(await api.POST('/api/v1/platform/membership/payment', nothing)),
  refreshPayment: async () => send<PlatformMembership>(await api.POST('/api/v1/platform/membership/payment/refresh', nothing)),
  signup: async (handle: string) => read<PlatformSignup>(await api.GET('/api/v1/platform/signup/{handle}', { params: { path: { handle } } })),
  apply: async (handle: string, body: Schemas['PlatformApplicationRequest']) =>
    send<PlatformMembership>(await api.POST('/api/v1/platform/signup/{handle}', { params: { path: { handle } }, body })),

  /** The public page; null when there is no open platform at this handle. */
  publicPage: async (handle: string): Promise<PublicPlatform | null> => {
    const result = await api.GET('/api/v1/public/platforms/{handle}', { params: { path: { handle } } });
    return result.response.status === 404 ? null : send<PublicPlatform>(result);
  },
};

/** The page where a workspace applies to this platform. */
export function applyHref(handle: string): string {
  return `/admin/settings/platform/apply/${encodeURIComponent(handle)}`;
}

/** The page a platform shares with workspaces that want to sell on it (MK.5). */
export function sellPath(handle: string): string {
  return `/@${handle}/sell`;
}

/** Where an inbox item about a platform opens, or null for anything else. */
export function platformInboxHref(item: { resource_type?: string | null; resource_id?: string | null }): string | null {
  if (item.resource_type === 'platform_invitation') return '/admin/settings/platform';
  return item.resource_type === 'platform_vendor' && item.resource_id ? `/platform/vendors/${encodeURIComponent(item.resource_id)}` : null;
}

/** Basis points as people write them: 1250 is "12.5". */
export function percentText(basisPoints: number): string {
  return String(basisPoints / 100);
}

/** "12.5" in basis points; null when it is not a percentage from 0 to 100. Arabic digits are read too. */
export function parsePercent(text: string): number | null {
  const plain = westernDigits(text).replace(/٫/g, '.').replace(/[%٪]/g, '').trim();
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(plain)) return null;
  const points = Math.round(Number(plain) * 100);
  return points <= 10000 ? points : null;
}

/** A whole number from 0, or null. */
export function parseWhole(text: string): number | null {
  const plain = westernDigits(text).trim();
  return /^\d{1,9}$/.test(plain) ? Number(plain) : null;
}

function westernDigits(text: string): string {
  return text.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660));
}

/**
 * A key for a new plan or category from its name. Links and programs use it and
 * people never see it, so a name with no Latin letters gets a plain one.
 */
export function keyFrom(name: string, taken: readonly string[], plain: string): string {
  const slug = name
    .normalize('NFKD')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^[^a-z]+|-+$/g, '')
    .slice(0, 50)
    .replace(/-+$/, '');
  const base = slug.length >= 2 ? slug : plain;
  let key = base;
  for (let n = 2; taken.includes(key); n++) key = `${base}-${n}`;
  return key;
}
