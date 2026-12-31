/**
 * Money customers pay through a gateway or in cash, as the web uses it
 * (WHIT-1518, design section 45 §7). Payments recorded by hand are in
 * `lib/accounting/api.ts`. Types come from the generated schema.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Taking = Schemas['PaymentIntent'];
export type TakingDetail = Schemas['PaymentIntentDetail'];
export type TakingRequest = Schemas['PaymentIntentRequest'];
export type TakingState = Taking['state'];
export type TakingRefund = TakingDetail['refunds'][number];
export type Gateway = Schemas['PaymentGateway'];
export type GatewayChanges = Schemas['PaymentGatewayUpdateRequest'];

export const PAYMENTS_REFUND = 'payments:refund';
export const PAYMENTS_SETTINGS = 'payments:settings';

/** A refused request, with the code the screen has its own words for. */
export class TakingRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code: string | null = null,
    /** What the server says about the refusal: `why`, and what the sentence names. */
    public readonly about: Readonly<Record<string, unknown>> = {}
  ) {
    super(message);
    this.name = 'TakingRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function body(result: Result, reading = false): unknown {
  if (reading && result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) {
    const error = result.error as { error?: unknown; details?: Record<string, unknown> } | null | undefined;
    throw new TakingRequestError(
      typeof error?.error === 'string' ? error.error : '',
      result.response.status,
      typeof error?.details?.code === 'string' ? error.details.code : null,
      error?.details ?? {}
    );
  }
  return result.data;
}

const read = <T>(result: Result): T => (body(result, true) as { data: T }).data;
const send = <T>(result: Result): T => (body(result) as { data: T }).data;
const at = (id: number) => ({ path: { id } });

export interface TakingQuery {
  state?: TakingState;
  problem?: boolean;
  q?: string;
  limit: number;
  offset: number;
}

export const takingsApi = {
  list: async (p: TakingQuery) =>
    body(
      await api.GET('/api/v1/payments/intents', {
        params: {
          query: {
            ...(p.state !== undefined ? { state: p.state } : {}),
            ...(p.problem === true ? { problem: '1' as const } : {}),
            ...(p.q !== undefined ? { q: p.q } : {}),
            limit: p.limit,
            offset: p.offset,
          },
        },
      }),
      true
    ) as { data: Taking[]; meta: { total: number } },
  get: async (id: number) => read<TakingDetail>(await api.GET('/api/v1/payments/intents/{id}', { params: at(id) })),
  create: async (request: TakingRequest) => send<TakingDetail>(await api.POST('/api/v1/payments/intents', { body: request })),
  capture: async (id: number, amountMinor: number | null) =>
    send<TakingDetail>(
      await api.POST('/api/v1/payments/intents/{id}/capture', { params: at(id), body: amountMinor === null ? {} : { amount_minor: amountMinor } })
    ),
  release: async (id: number) => send<TakingDetail>(await api.POST('/api/v1/payments/intents/{id}/void', { params: at(id) })),
  check: async (id: number) => send<TakingDetail>(await api.POST('/api/v1/payments/intents/{id}/check', { params: at(id) })),
  dealtWith: async (id: number) => send<TakingDetail>(await api.POST('/api/v1/payments/intents/{id}/dealt-with', { params: at(id) })),
  refund: async (id: number, request: Schemas['PaymentRefundRequest']) =>
    send<TakingDetail>(await api.POST('/api/v1/payments/intents/{id}/refunds', { params: at(id), body: request })),
  settleRefund: async (id: number, refund: number, happened: boolean) =>
    send<TakingDetail>(
      await api.POST('/api/v1/payments/intents/{id}/refunds/{refund}/settle', { params: { path: { id, refund } }, body: { happened } })
    ),
  gateways: async () => read<Gateway[]>(await api.GET('/api/v1/payments/gateways')),
  updateGateway: async (gateway: string, changes: GatewayChanges) =>
    send<Gateway>(await api.PATCH('/api/v1/payments/gateways/{gateway}', { params: { path: { gateway } }, body: changes })),
};
