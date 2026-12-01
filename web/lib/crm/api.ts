/**
 * The sales pipeline as the web uses it (WHIT-1451, design section 42,
 * register CR.7-CR.21). Types come from the generated schema; every call goes
 * through the typed `api` client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state);
 * a refused write keeps the server's sentence for 409 and 422, which says what
 * to change (a closed deal, a stage with open deals), and its `code`
 * (`vetoed`, `closed`, `stage_has_deals`) for the screen to branch on.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type CrmDeal = Schemas['CrmDeal'];
export type CrmPipeline = Schemas['CrmPipeline'];
export type CrmStage = Schemas['CrmStage'];
export type CrmLostReason = Schemas['CrmLostReason'];
export type CrmDealRequest = Schemas['CrmDealRequest'];
export type CrmDealUpdateRequest = Schemas['CrmDealUpdateRequest'];
export type CrmPipelineSummary = Schemas['CrmPipelineSummary'];
export type DealStatus = CrmDeal['status'];
export type CrmActivity = Schemas['CrmActivity'];
export type CrmActivityRequest = Schemas['CrmActivityRequest'];
export type CrmTimeline = Schemas['CrmTimeline'];
export type CrmDealLinks = Schemas['CrmDealLinks'];
export type CrmDealQuote = Schemas['CrmDealQuote'];
export type CrmDealInvoice = Schemas['CrmDealInvoice'];
export type CrmLead = Schemas['CrmLead'];
export type CrmLeadRequest = Schemas['CrmLeadRequest'];
export type CrmLeadUpdateRequest = Schemas['CrmLeadUpdateRequest'];
export type CrmLeadConvertRequest = Schemas['CrmLeadConvertRequest'];
export type LeadStatus = 'new' | 'contacted' | 'converted' | 'disqualified';
export const LEAD_STATUSES: LeadStatus[] = ['new', 'contacted', 'converted', 'disqualified'];
export interface LeadConversion {
  lead: CrmLead;
  contact_id: number;
  company_id: number | null;
  deal_id: number | null;
}
export type ActivityKind = 'note' | 'call' | 'email' | 'meeting' | 'task';
export const ACTIVITY_KINDS: ActivityKind[] = ['note', 'call', 'email', 'meeting', 'task'];

export const DEALS_READ = 'deals:read';
export const DEALS_WRITE = 'deals:write';
export const DEALS_MANAGE = 'deals:manage';
export const SETTINGS_WRITE = 'settings:write';
export const LEADS_READ = 'leads:read';
export const LEADS_WRITE = 'leads:write';

export const DEAL_STATUSES: DealStatus[] = ['open', 'won', 'lost'];
export type DealSort = 'updated' | 'created' | 'value' | 'expected_close' | 'title' | 'board';

/** A refused pipeline request, with the HTTP status and code the screen branches on. */
export class CrmRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly code: string | null = null,
    public readonly field: string | null = null
  ) {
    super(message);
    this.name = 'CrmRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function refused(result: Result, fallback: string): CrmRequestError {
  const error = result.error as { error?: unknown; details?: { code?: unknown; field?: unknown } } | null | undefined;
  const text = typeof error?.error === 'string' && error.error !== '' ? error.error : null;
  const code = typeof error?.details?.code === 'string' ? error.details.code : null;
  const field = typeof error?.details?.field === 'string' ? error.details.field : null;
  return new CrmRequestError(fallback, result.response.status, text, code, field);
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

export interface DealFilter {
  pipelineId?: number | null;
  stageId?: number | null;
  status?: DealStatus | null;
  owner?: 'me' | number | null;
  contactId?: number | null;
  companyId?: number | null;
  q?: string;
  closeFrom?: string | null;
  closeTo?: string | null;
  sort?: DealSort;
  direction?: 'asc' | 'desc';
  limit?: number;
  offset?: number;
}

export interface LeadFilter {
  status?: LeadStatus | null;
  owner?: 'me' | number | null;
  source?: string | null;
  q?: string;
  limit?: number;
  offset?: number;
}

export const crmApi = {
  pipelines: async (archived = false) =>
    read<CrmPipeline[]>(
      await api.GET('/api/v1/crm/pipelines', { params: { query: archived ? { archived: 'true' } : {} } }),
      'The pipelines could not be loaded'
    ),
  createPipeline: async (body: Schemas['CrmPipelineRequest']) =>
    send<CrmPipeline>(await api.POST('/api/v1/crm/pipelines', { body }), 'The pipeline could not be added'),
  updatePipeline: async (id: number, body: Schemas['CrmPipelineUpdateRequest']) =>
    send<CrmPipeline>(await api.PATCH('/api/v1/crm/pipelines/{id}', { params: { path: { id } }, body }), 'The pipeline could not be saved'),
  archivePipeline: async (id: number) =>
    send<CrmPipeline>(
      await api.POST('/api/v1/crm/pipelines/{id}/archive', { params: { path: { id } }, body: {} as never }),
      'The pipeline could not be archived'
    ),
  restorePipeline: async (id: number) =>
    send<CrmPipeline>(
      await api.POST('/api/v1/crm/pipelines/{id}/restore', { params: { path: { id } }, body: {} as never }),
      'The pipeline could not be brought back'
    ),
  summary: async (id: number, owner?: 'me' | number | null) =>
    read<CrmPipelineSummary>(
      await api.GET('/api/v1/crm/pipelines/{id}/summary', {
        params: { path: { id }, query: owner ? { owner: String(owner) } : {} },
      }),
      'The pipeline totals could not be loaded'
    ),
  addStage: async (pipelineId: number, body: Schemas['CrmStageRequest']) =>
    send<CrmPipeline>(
      await api.POST('/api/v1/crm/pipelines/{id}/stages', { params: { path: { id: pipelineId } }, body }),
      'The stage could not be added'
    ),
  orderStages: async (pipelineId: number, stageIds: number[]) =>
    send<CrmPipeline>(
      await api.POST('/api/v1/crm/pipelines/{id}/stages/order', { params: { path: { id: pipelineId } }, body: { stage_ids: stageIds } }),
      'The stages could not be reordered'
    ),
  updateStage: async (id: number, body: Schemas['CrmStageUpdateRequest']) =>
    send<CrmPipeline>(await api.PATCH('/api/v1/crm/stages/{id}', { params: { path: { id } }, body }), 'The stage could not be saved'),
  archiveStage: async (id: number, moveToStageId: number | null) =>
    send<CrmPipeline>(
      await api.POST('/api/v1/crm/stages/{id}/archive', { params: { path: { id } }, body: { move_to_stage_id: moveToStageId } }),
      'The stage could not be archived'
    ),
  lostReasons: async (archived = false) =>
    read<CrmLostReason[]>(
      await api.GET('/api/v1/crm/lost-reasons', { params: { query: archived ? { archived: 'true' } : {} } }),
      'The lost reasons could not be loaded'
    ),
  addLostReason: async (name: string | { en?: string; ar?: string }) =>
    send<CrmLostReason[]>(await api.POST('/api/v1/crm/lost-reasons', { body: { name } }), 'The reason could not be added'),
  updateLostReason: async (id: number, body: Schemas['CrmLostReasonUpdateRequest']) =>
    send<CrmLostReason[]>(
      await api.PATCH('/api/v1/crm/lost-reasons/{id}', { params: { path: { id } }, body }),
      'The reason could not be saved'
    ),
  deals: async (f: DealFilter = {}): Promise<{ data: CrmDeal[]; total: number }> => {
    const query: Record<string, string | number> = { limit: f.limit ?? 50 };
    if (f.offset) query.offset = f.offset;
    if (f.pipelineId) query.pipeline_id = f.pipelineId;
    if (f.stageId) query.stage_id = f.stageId;
    if (f.status) query.status = f.status;
    if (f.owner) query.owner = String(f.owner);
    if (f.contactId) query.contact_id = f.contactId;
    if (f.companyId) query.company_id = f.companyId;
    if (f.q && f.q.trim() !== '') query.q = f.q.trim();
    if (f.closeFrom) query.close_from = f.closeFrom;
    if (f.closeTo) query.close_to = f.closeTo;
    if (f.sort) query.sort = f.sort;
    if (f.direction) query.direction = f.direction;
    const result = await api.GET('/api/v1/crm/deals', { params: { query } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The deals could not be loaded');
    return result.data as { data: CrmDeal[]; total: number };
  },
  deal: async (id: number) =>
    read<CrmDeal>(await api.GET('/api/v1/crm/deals/{id}', { params: { path: { id } } }), 'The deal could not be loaded'),
  create: async (body: CrmDealRequest) => send<CrmDeal>(await api.POST('/api/v1/crm/deals', { body }), 'The deal could not be added'),
  update: async (id: number, body: CrmDealUpdateRequest) =>
    send<CrmDeal>(await api.PATCH('/api/v1/crm/deals/{id}', { params: { path: { id } }, body }), 'The deal could not be saved'),
  move: async (id: number, body: Schemas['CrmDealMoveRequest']) =>
    send<CrmDeal>(await api.POST('/api/v1/crm/deals/{id}/move', { params: { path: { id } }, body }), 'The deal could not be moved'),
  win: async (id: number, valueMinor?: number) =>
    send<CrmDeal>(
      await api.POST('/api/v1/crm/deals/{id}/win', { params: { path: { id } }, body: valueMinor === undefined ? {} : { value_minor: valueMinor } }),
      'The deal could not be marked won'
    ),
  lose: async (id: number, lostReasonId: number, note: string) =>
    send<CrmDeal>(
      await api.POST('/api/v1/crm/deals/{id}/lose', { params: { path: { id } }, body: { lost_reason_id: lostReasonId, note } }),
      'The deal could not be marked lost'
    ),
  reopen: async (id: number) =>
    send<CrmDeal>(
      await api.POST('/api/v1/crm/deals/{id}/reopen', { params: { path: { id } }, body: {} as never }),
      'The deal could not be reopened'
    ),
  archive: async (id: number, archived: boolean) =>
    send<CrmDeal>(await api.POST('/api/v1/crm/deals/{id}/archive', { params: { path: { id } }, body: { archived } }), 'The deal could not be changed'),
  timeline: async (subject: 'deal' | 'contact' | 'lead', id: number, only: string[] = []) => {
    const query = only.length > 0 ? { only: only.join(',') } : {};
    if (subject === 'lead') {
      return read<CrmTimeline>(await api.GET('/api/v1/crm/leads/{id}/timeline', { params: { path: { id }, query } }), 'The timeline could not be loaded');
    }
    return subject === 'deal'
      ? read<CrmTimeline>(await api.GET('/api/v1/crm/deals/{id}/timeline', { params: { path: { id }, query } }), 'The timeline could not be loaded')
      : read<CrmTimeline>(await api.GET('/api/v1/crm/contacts/{id}/timeline', { params: { path: { id }, query } }), 'The timeline could not be loaded');
  },
  leads: async (f: LeadFilter = {}): Promise<{ data: CrmLead[]; total: number }> => {
    const query: Record<string, string | number> = { limit: f.limit ?? 50 };
    if (f.offset) query.offset = f.offset;
    if (f.status) query.status = f.status;
    if (f.owner) query.owner = String(f.owner);
    if (f.source) query.source = f.source;
    if (f.q && f.q.trim() !== '') query.q = f.q.trim();
    const result = await api.GET('/api/v1/crm/leads', { params: { query } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The leads could not be loaded');
    return result.data as { data: CrmLead[]; total: number };
  },
  lead: async (id: number) => read<CrmLead>(await api.GET('/api/v1/crm/leads/{id}', { params: { path: { id } } }), 'The lead could not be loaded'),
  createLead: async (body: CrmLeadRequest) => send<CrmLead>(await api.POST('/api/v1/crm/leads', { body }), 'The lead could not be added'),
  updateLead: async (id: number, body: CrmLeadUpdateRequest) =>
    send<CrmLead>(await api.PATCH('/api/v1/crm/leads/{id}', { params: { path: { id } }, body }), 'The lead could not be saved'),
  convertLead: async (id: number, body: CrmLeadConvertRequest) =>
    send<LeadConversion>(await api.POST('/api/v1/crm/leads/{id}/convert', { params: { path: { id } }, body }), 'The lead could not be converted'),
  disqualifyLead: async (id: number, reason: string) =>
    send<CrmLead>(await api.POST('/api/v1/crm/leads/{id}/disqualify', { params: { path: { id } }, body: { reason } }), 'The lead could not be closed'),
  logLeadActivity: async (id: number, body: Schemas['CrmLeadActivityRequest']) =>
    send<CrmActivity>(await api.POST('/api/v1/crm/leads/{id}/activities', { params: { path: { id } }, body }), 'It could not be saved'),
  logActivity: async (body: CrmActivityRequest) =>
    send<CrmActivity>(await api.POST('/api/v1/crm/activities', { body }), 'It could not be saved'),
  updateActivity: async (id: number, body: Schemas['CrmActivityUpdateRequest']) =>
    send<CrmActivity>(await api.PATCH('/api/v1/crm/activities/{id}', { params: { path: { id } }, body }), 'It could not be saved'),
  completeActivity: async (id: number, body: Schemas['CrmActivityDoneRequest'] = {}) =>
    send<CrmActivity>(await api.POST('/api/v1/crm/activities/{id}/done', { params: { path: { id } }, body }), 'It could not be marked done'),
  deleteActivity: async (id: number) =>
    send<{ deleted: boolean }>(await api.DELETE('/api/v1/crm/activities/{id}', { params: { path: { id } } }), 'It could not be deleted'),
  links: async (dealId: number) =>
    read<CrmDealLinks>(await api.GET('/api/v1/crm/deals/{id}/links', { params: { path: { id: dealId } } }), 'The deal’s quotes and invoices could not be loaded'),
  linkQuote: async (dealId: number, quoteId: number) =>
    send<CrmDealQuote[]>(await api.POST('/api/v1/crm/deals/{id}/quotes', { params: { path: { id: dealId } }, body: { quote_id: quoteId } }), 'The quote could not be put on the deal'),
  unlinkQuote: async (dealId: number, quoteId: number) =>
    send<CrmDealQuote[]>(await api.DELETE('/api/v1/crm/deals/{id}/quotes/{quote_id}', { params: { path: { id: dealId, quote_id: quoteId } } }), 'The quote could not be taken off'),
  linkInvoice: async (dealId: number, invoiceId: number) =>
    send<CrmDealInvoice[]>(await api.POST('/api/v1/crm/deals/{id}/invoices', { params: { path: { id: dealId } }, body: { invoice_id: invoiceId } }), 'The invoice could not be put on the deal'),
  unlinkInvoice: async (dealId: number, invoiceId: number) =>
    send<CrmDealInvoice[]>(await api.DELETE('/api/v1/crm/deals/{id}/invoices/{invoice_id}', { params: { path: { id: dealId, invoice_id: invoiceId } } }), 'The invoice could not be taken off'),
  settings: async () => read<Schemas['CrmSettings']>(await api.GET('/api/v1/crm/settings'), 'The pipeline settings could not be loaded'),
  updateSettings: async (body: Schemas['CrmSettings']) =>
    send<Schemas['CrmSettings']>(await api.PATCH('/api/v1/crm/settings', { body }), 'The pipeline settings could not be saved'),
};

/** The server's sentence for a refusal worth showing (409, 422), else our own words. */
export function crmErrorText(error: unknown): string {
  if (error instanceof CrmRequestError) {
    return (error.status === 422 || error.status === 409 || error.status === 403) && error.serverMessage !== null ? error.serverMessage : error.message;
  }
  return error instanceof Error ? error.message : String(error);
}
