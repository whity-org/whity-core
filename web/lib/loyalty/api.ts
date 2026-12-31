/**
 * Loyalty as the web uses it (WHIT-1522, design section 45 §11, MK.29). Types
 * come from the generated schema; every call goes through the typed `api`
 * client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state). A
 * refused write keeps its `code`, which `useLoyaltyError` words in the reader's
 * language, and the server's sentence for what has no code.
 *
 * `external_ref` goes with every write, so one that is sent twice counts once.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type LoyaltyProgram = Schemas['LoyaltyProgram'];
export type LoyaltyProgramBase = Schemas['LoyaltyProgramBase'];
export type LoyaltyProgramRequest = Schemas['LoyaltyProgramRequest'];
export type LoyaltyProgramUpdateRequest = Schemas['LoyaltyProgramUpdateRequest'];
export type LoyaltyReward = Schemas['LoyaltyReward'];
export type LoyaltyRewardRequest = Schemas['LoyaltyRewardRequest'];
export type LoyaltyRewardUpdateRequest = Schemas['LoyaltyRewardUpdateRequest'];
export type LoyaltyMember = Schemas['LoyaltyMember'];
export type LoyaltyEntry = Schemas['LoyaltyEntry'];
export type LoyaltyEntryPage = Schemas['LoyaltyEntryPage'];
export type LoyaltyContact = Schemas['LoyaltyContact'];
export type LoyaltyWritten = Schemas['LoyaltyWritten'];
export type LoyaltySettings = Schemas['LoyaltySettings'];
export type LoyaltyKind = LoyaltyProgramBase['kind'];
export type LoyaltyStatus = LoyaltyProgramBase['status'];

export const LOYALTY_READ = 'loyalty:read';
export const LOYALTY_WRITE = 'loyalty:write';
export const LOYALTY_MANAGE = 'loyalty:manage';

/** A refused loyalty request, with the HTTP status and code the screen branches on. */
export class LoyaltyRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly code: string | null = null,
    public readonly field: string | null = null,
    /** Everything the server said about it: the values its words need. */
    public readonly details: Readonly<Record<string, unknown>> = {}
  ) {
    super(message);
    this.name = 'LoyaltyRequestError';
  }
}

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

/** A new reference for one write; a plain-http install has no `randomUUID`. */
export function newRef(): string {
  const id = typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}${Math.random().toString(16).slice(2)}`;
  return `web-${id}`;
}

export const loyaltyApi = {
  programs: async () => read<LoyaltyProgram[]>(await api.GET('/api/v1/loyalty/programs'), 'The programmes could not be loaded'),
  program: async (id: number) =>
    read<LoyaltyProgram>(await api.GET('/api/v1/loyalty/programs/{id}', { params: { path: { id } } }), 'The programme could not be loaded'),
  createProgram: async (body: LoyaltyProgramRequest) =>
    send<LoyaltyProgram>(await api.POST('/api/v1/loyalty/programs', { body }), 'The programme could not be added'),
  updateProgram: async (id: number, body: LoyaltyProgramUpdateRequest) =>
    send<LoyaltyProgram>(await api.PATCH('/api/v1/loyalty/programs/{id}', { params: { path: { id } }, body }), 'The programme could not be saved'),
  addReward: async (programId: number, body: LoyaltyRewardRequest) =>
    send<LoyaltyReward>(await api.POST('/api/v1/loyalty/programs/{id}/rewards', { params: { path: { id: programId } }, body }), 'The reward could not be added'),
  updateReward: async (id: number, body: LoyaltyRewardUpdateRequest) =>
    send<LoyaltyReward>(await api.PATCH('/api/v1/loyalty/rewards/{id}', { params: { path: { id } }, body }), 'The reward could not be saved'),
  members: async (f: { q?: string; programId?: number | null; limit?: number; offset?: number } = {}) => {
    const query: Record<string, string | number> = { limit: f.limit ?? 50 };
    if (f.offset) query.offset = f.offset;
    if (f.programId) query.program_id = f.programId;
    if (f.q && f.q.trim() !== '') query.q = f.q.trim();
    const result: Result = await api.GET('/api/v1/loyalty/members', { params: { query } });
    read<LoyaltyMember[]>(result, 'The customers could not be loaded');
    return result.data as { data: LoyaltyMember[]; meta: { total: number; limit: number; offset: number } };
  },
  entries: async (memberId: number, before?: number) =>
    read<LoyaltyEntryPage>(
      await api.GET('/api/v1/loyalty/members/{id}/entries', { params: { path: { id: memberId }, query: before ? { before } : {} } }),
      'What happened could not be loaded'
    ),
  contact: async (id: number) =>
    read<LoyaltyContact>(await api.GET('/api/v1/loyalty/contacts/{id}', { params: { path: { id } } }), 'The customer could not be loaded'),
  settings: async () => read<LoyaltySettings>(await api.GET('/api/v1/loyalty/settings'), 'The settings could not be loaded'),
  updateSettings: async (body: LoyaltySettings) => send<LoyaltySettings>(await api.PATCH('/api/v1/loyalty/settings', { body }), 'That was not saved. Try again.'),
  earn: async (body: Schemas['LoyaltyEarnRequest']) =>
    send<LoyaltyWritten>(await api.POST('/api/v1/loyalty/earn', { body }), 'Nothing was added. Try again.'),
  redeem: async (body: Schemas['LoyaltyRedeemRequest']) =>
    send<LoyaltyWritten>(await api.POST('/api/v1/loyalty/redeem', { body }), 'The reward was not recorded. Try again.'),
  adjust: async (memberId: number, body: Schemas['LoyaltyAdjustRequest']) =>
    send<LoyaltyWritten>(await api.POST('/api/v1/loyalty/members/{id}/adjust', { params: { path: { id: memberId } }, body }), 'The balance was not corrected. Try again.'),
  undo: async (entryId: number, body: Schemas['LoyaltyReverseRequest']) =>
    send<LoyaltyWritten>(await api.POST('/api/v1/loyalty/entries/{id}/reverse', { params: { path: { id: entryId } }, body }), 'That was not undone. Try again.'),
};
