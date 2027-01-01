/**
 * Customer referrals as the staff screens use them (WHIT-1551): the settings,
 * who invited whom, the perks that wait for a person, a customer's code, a code
 * typed at the counter, and how it is doing. Errors work as in `./api`.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';
import { LoyaltyRequestError } from '@/lib/loyalty/api';

type Schemas = components['schemas'];

export type Referral = Schemas['Referral'];
export type ReferralPerk = Schemas['ReferralPerk'];
export type ReferralSettings = Schemas['ReferralSettings'];
export type ReferralSettingsRequest = Schemas['ReferralSettingsRequest'];
export type ReferralSummary = Schemas['ReferralSummary'];
export type ReferralCode = Schemas['ReferralCode'];
export type ReferralOutcome = Schemas['ReferralOutcome'];
export type ReferralStatus = Referral['status'];
export type ReferralApproval = ReferralSettings['approval'];

export const REFERRALS_VIEW = 'loyalty:referrals:view';
export const REFERRALS_MANAGE = 'loyalty:referrals:manage';

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function refused(result: Result, fallback: string): LoyaltyRequestError {
  const error = result.error as { error?: unknown; details?: Record<string, unknown> } | null | undefined;
  const text = typeof error?.error === 'string' && error.error !== '' ? error.error : null;
  const code = typeof error?.details?.code === 'string' ? error.details.code : null;
  const field = typeof error?.details?.field === 'string' ? error.details.field : null;
  return new LoyaltyRequestError(fallback, result.response.status, text, code, field, error?.details ?? {});
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  return send<T>(result, fallback);
}

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

export const referralsApi = {
  settings: async () => read<ReferralSettings>(await api.GET('/api/v1/loyalty/referrals/settings'), 'The referral settings could not be loaded'),
  updateSettings: async (body: ReferralSettingsRequest) =>
    send<ReferralSettings>(await api.PATCH('/api/v1/loyalty/referrals/settings', { body }), 'The referral settings were not saved'),
  list: async (f: { status?: ReferralStatus | 'waiting' | null; contactId?: number; limit?: number; offset?: number } = {}) => {
    const query: Record<string, string | number> = { limit: f.limit ?? 50 };
    if (f.status) query.status = f.status;
    if (f.contactId) query.contact_id = f.contactId;
    if (f.offset) query.offset = f.offset;
    const result: Result = await api.GET('/api/v1/loyalty/referrals', { params: { query } });
    read<Referral[]>(result, 'The referrals could not be loaded');
    return result.data as { data: Referral[]; meta: { total: number; limit: number; offset: number } };
  },
  summary: async (dates: { from: string; to: string }) =>
    read<ReferralSummary>(await api.GET('/api/v1/loyalty/referrals/summary', { params: { query: dates } }), 'The figures could not be loaded'),
  approve: async (id: number) =>
    send<Referral>(await api.POST('/api/v1/loyalty/referrals/{id}/approve', { params: { path: { id } } }), 'The perks were not given. Try again.'),
  reject: async (id: number) =>
    send<Referral>(await api.POST('/api/v1/loyalty/referrals/{id}/reject', { params: { path: { id } } }), 'That was not refused. Try again.'),
  code: async (contactId: number) =>
    read<ReferralCode>(await api.GET('/api/v1/loyalty/referrals/contacts/{id}/code', { params: { path: { id: contactId } } }), 'The code could not be loaded'),
  attach: async (contactId: number, code: string) =>
    send<ReferralOutcome>(await api.POST('/api/v1/loyalty/referrals/attach', { body: { contact_id: contactId, code } }), 'The code was not added. Try again.'),
};
