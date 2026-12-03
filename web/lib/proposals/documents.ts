/**
 * Proposals to customers as the web uses them (WHIT-1481, design section 44
 * §5, §7, §10): drafting, picking options, sending, and the customer's
 * answers. Prices always come from the server; a change answers the whole
 * proposal as it now stands, so the page never works out a total itself.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { read, refused, send, type ProposalCatalog } from '@/lib/proposals/api';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Proposal = Schemas['Proposal'];
export type ProposalSummary = Schemas['ProposalSummary'];
export type ProposalItem = Schemas['ProposalItem'];
export type ProposalContract = Schemas['ProposalContract'];
export type ProposalRunningCost = Schemas['ProposalRunningCost'];
export type ProposalEvidence = Schemas['ProposalEvidence'];
export type ProposalRate = Schemas['ProposalRate'];
export type ProposalRateWorking = Schemas['ProposalRateWorking'];
export type ProposalRateMade = Schemas['ProposalRateMade'];
export type ProposalCapacityEstimate = Schemas['ProposalCapacityEstimate'];
export type ProposalCalibratedOption = Schemas['ProposalCalibratedOption'];
export type ProposalHours = Schemas['ProposalHours'];
export type ProposalSetup = Schemas['ProposalSetup'];
export type ProposalTotals = Proposal['totals'];
export type ProposalStatus = Proposal['status'];
export type ProposalLanguage = Proposal['language'];

export const PROPOSALS_WRITE = 'proposals:write';
export const PROPOSALS_RATES = 'proposals:rates';

export const PROPOSAL_STATUSES: ProposalStatus[] = ['draft', 'waiting_approval', 'sent', 'partly_accepted', 'accepted', 'declined', 'expired', 'cancelled'];

/** The proposal after a pick, with what came and went because of it. */
export interface Picked {
  proposal: Proposal;
  added: string[];
  removed: string[];
}

export interface Sent {
  proposal: Proposal;
  /** False when it went for approval first. */
  sent: boolean;
  link: string | null;
  documentId: number | null;
  emailed: boolean;
}

export interface Rates {
  current: ProposalRate | null;
  /** Worked out by the monthly look, waiting for a person. */
  proposed: ProposalRate | null;
  history: ProposalRate[];
}

/** Typed instead of the logged hours; `minutes` is worked out by the server. */
export type TypedEstimate = Omit<ProposalCapacityEstimate, 'minutes'>;

/** Months as 2026-06; left out, the server takes the last six that ended. */
export interface WorkingQuery {
  from?: string;
  to?: string;
  estimate?: TypedEstimate | null;
}

const path = (id: number) => ({ params: { path: { id } } });
const item = (id: number, optionId: number) => ({ path: { id, optionId } });
const phase = (id: number, phaseId: number) => ({ params: { path: { id, phaseId } } });

function picked(result: { data?: unknown; error?: unknown; response: Response }, fallback: string): Picked {
  const proposal = send<Proposal>(result, fallback);
  const body = result.data as { added?: string[]; removed?: string[] };
  return { proposal, added: body.added ?? [], removed: body.removed ?? [] };
}

export const proposalDocumentsApi = {
  list: async (filter: { status?: ProposalStatus | null; contactId?: number; dealId?: number; q?: string; limit?: number; offset?: number } = {}) => {
    const query: Record<string, string | number> = {};
    if (filter.status) query.status = filter.status;
    if (filter.contactId) query.contact_id = filter.contactId;
    if (filter.dealId) query.deal_id = filter.dealId;
    if (filter.q && filter.q.trim() !== '') query.q = filter.q.trim();
    if (filter.limit) query.limit = filter.limit;
    if (filter.offset) query.offset = filter.offset;
    const result = await api.GET('/api/v1/proposals', { params: { query: query as never } });
    read<ProposalSummary[]>(result, 'The proposals could not be loaded');
    return result.data as { data: ProposalSummary[]; total: number };
  },
  get: async (id: number) => read<Proposal>(await api.GET('/api/v1/proposals/{id}', path(id)), 'The proposal could not be loaded'),
  create: async (body: Schemas['ProposalCreateRequest']) => {
    const result = await api.POST('/api/v1/proposals', { body });
    const proposal = send<Proposal>(result, 'The proposal could not be started');
    return { proposal, skipped: (result.data as { skipped?: string[] }).skipped ?? [] };
  },
  update: async (id: number, body: Schemas['ProposalUpdateRequest']) => send<Proposal>(await api.PATCH('/api/v1/proposals/{id}', { ...path(id), body }), 'The proposal could not be saved'),
  add: async (id: number, optionId: number) => picked(await api.POST('/api/v1/proposals/{id}/items', { ...path(id), body: { option_id: optionId } }), 'The option could not be added'),
  change: async (id: number, optionId: number, body: Schemas['ProposalItemUpdateRequest']) =>
    send<Proposal>(await api.PATCH('/api/v1/proposals/{id}/items/{optionId}', { params: item(id, optionId), body }), 'The option could not be changed'),
  remove: async (id: number, optionId: number, withDependents = false) =>
    picked(
      await api.DELETE('/api/v1/proposals/{id}/items/{optionId}', { params: { ...item(id, optionId), query: (withDependents ? { with_dependents: 'true' } : {}) as never } }),
      'The option could not be taken out'
    ),
  refresh: async (id: number, what: { rate: boolean; versions: boolean }) =>
    send<Proposal>(await api.POST('/api/v1/proposals/{id}/refresh', { ...path(id), body: what }), 'The proposal could not be updated'),
  send: async (id: number, options: { email: boolean; confirmStale: boolean }): Promise<Sent> => {
    const result = await api.POST('/api/v1/proposals/{id}/send', { ...path(id), body: { email: options.email, confirm_stale: options.confirmStale } });
    const proposal = send<Proposal>(result, 'The proposal could not be sent');
    const body = result.data as { sent: boolean; link: string | null; document_id: number | null; emailed: boolean };
    return { proposal, sent: body.sent, link: body.link, documentId: body.document_id, emailed: body.emailed };
  },
  reopen: async (id: number) => send<Proposal>(await api.POST('/api/v1/proposals/{id}/reopen', { ...path(id), body: {} as never }), 'The proposal could not be taken back'),
  cancel: async (id: number) => send<Proposal>(await api.POST('/api/v1/proposals/{id}/cancel', { ...path(id), body: {} as never }), 'The proposal could not be withdrawn'),
  newLink: async (id: number) => send<{ link: string }>(await api.POST('/api/v1/proposals/{id}/link', { ...path(id), body: {} as never }), 'A new link could not be made').link,
  /** Questions customers haven't answered, the expired ones too. */
  setups: async () => read<ProposalSetup[]>(await api.GET('/api/v1/proposals/setups'), 'The questions sent to customers could not be loaded'),
  sendSetup: async (body: Schemas['ProposalSetupRequest']) => {
    const result = await api.POST('/api/v1/proposals/setups', { body });
    send<ProposalSetup>(result, 'The questions could not be sent');
    return result.data as { data: ProposalSetup; link: string; emailed: boolean };
  },
  newSetupLink: async (id: number) => {
    const result = await api.POST('/api/v1/proposals/setups/{id}/link', { ...path(id), body: { email: false } });
    send<ProposalSetup>(result, 'A new link could not be made');
    return result.data as { data: ProposalSetup; link: string; emailed: boolean };
  },
  withdrawSetup: async (id: number) => send<ProposalSetup>(await api.POST('/api/v1/proposals/setups/{id}/withdraw', { ...path(id), body: {} as never }), 'The questions could not be withdrawn'),
  decide: async (id: number, phaseId: number, body: Schemas['ProposalDecisionRequest']) =>
    send<Proposal>(await api.POST('/api/v1/proposals/{id}/phases/{phaseId}/decision', { ...phase(id, phaseId), body }), 'The answer could not be recorded'),
  acceptOnPaper: async (id: number, phaseId: number, name: string, file: File) => {
    const form = new FormData();
    form.append('name', name);
    form.append('file', file, file.name);
    return send<Proposal>(
      await api.POST('/api/v1/proposals/{id}/phases/{phaseId}/paper', { ...phase(id, phaseId), body: form as never, bodySerializer: (b: unknown) => b as FormData }),
      'The signed copy could not be recorded'
    );
  },
  evidence: async (id: number, phaseId: number) => read<ProposalEvidence>(await api.GET('/api/v1/proposals/{id}/phases/{phaseId}/evidence', phase(id, phaseId)), 'It could not be loaded'),
  scan: async (id: number, phaseId: number): Promise<Blob> => {
    const result = await api.GET('/api/v1/proposals/{id}/phases/{phaseId}/scan', { ...phase(id, phaseId), parseAs: 'blob' });
    if (!result.response.ok) throw refused(result, 'The scan could not be loaded');
    return result.data as unknown as Blob;
  },
  /** Its PDF, or null where this server makes none. */
  print: async (id: number): Promise<Blob | null> => {
    const result = await api.POST('/api/v1/proposals/{id}/print', { ...path(id), body: {} as never, parseAs: 'blob' });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'The proposal could not be printed');
    return result.response.status === 202 ? null : (result.data as unknown as Blob);
  },
  rates: async (catalogId: number) => read<Rates>(await api.GET('/api/v1/proposals/catalogs/{id}/rate', path(catalogId)), 'The hourly rate could not be loaded'),
  approveRate: async (catalogId: number, body: Schemas['ProposalRateRequest']) =>
    send<ProposalRate>(await api.POST('/api/v1/proposals/catalogs/{id}/rate', { ...path(catalogId), body }), 'The hourly rate could not be saved'),
  working: async (catalogId: number, { estimate, ...months }: WorkingQuery) =>
    read<ProposalRateWorking>(
      await api.GET('/api/v1/proposals/catalogs/{id}/rate/working', { params: { path: { id: catalogId }, query: { ...months, ...(estimate ?? {}) } as never } }),
      'The rate could not be worked out'
    ),
  saveRateSetup: async (catalogId: number, body: Schemas['ProposalRateSetupRequest']) =>
    send<unknown>(await api.PATCH('/api/v1/proposals/catalogs/{id}/rate/setup', { ...path(catalogId), body }), 'It could not be saved'),
  approveWorking: async (catalogId: number, body: Schemas['ProposalRateWorkingRequest']) =>
    send<ProposalRate>(await api.POST('/api/v1/proposals/catalogs/{id}/rate/working', { ...path(catalogId), body }), 'The hourly rate could not be saved'),
  rateMade: async (rateId: number) => read<ProposalRateMade>(await api.GET('/api/v1/proposals/rates/{id}/working', path(rateId)), 'It could not be loaded'),
  approveSuggestedRate: async (rateId: number) =>
    send<ProposalRate>(await api.POST('/api/v1/proposals/rates/{id}/approve', { ...path(rateId), body: {} as never }), 'The hourly rate could not be saved'),
  dismissSuggestedRate: async (rateId: number) =>
    send<unknown>(await api.POST('/api/v1/proposals/rates/{id}/dismiss', { ...path(rateId), body: {} as never }), 'It could not be turned down'),
  calibration: async () => read<ProposalCalibratedOption[]>(await api.GET('/api/v1/proposals/calibration', {}), 'The finished work could not be loaded'),
  acceptHours: async (optionId: number, minutes: number) =>
    send<unknown>(await api.POST('/api/v1/proposals/calibration/{id}/accept', { ...path(optionId), body: { minutes } }), 'The usual hours could not be changed'),
  dismissHours: async (optionId: number) =>
    send<unknown>(await api.POST('/api/v1/proposals/calibration/{id}/dismiss', { ...path(optionId), body: {} as never }), 'It could not be saved'),
  hours: async (id: number) => read<ProposalHours>(await api.GET('/api/v1/proposals/{id}/hours', path(id)), 'The hours could not be loaded'),
  finish: async (id: number, itemId: number, finished: boolean) =>
    send<ProposalHours>(await api.PATCH('/api/v1/proposals/{id}/hours/{itemId}', { params: { path: { id, itemId } }, body: { finished } }), 'It could not be saved'),
  deliver: async (id: number, phaseId: number, delivered: boolean) =>
    send<ProposalHours>(await api.POST('/api/v1/proposals/{id}/phases/{phaseId}/delivered', { ...phase(id, phaseId), body: { delivered } }), 'It could not be saved'),
  makeTasks: async (id: number) => send<ProposalHours>(await api.POST('/api/v1/proposals/{id}/tasks', { ...path(id), body: {} as never }), 'The tasks could not be made'),
};

/**
 * An option's price before anything is taken off, as the server works it out
 * (§5.3): hours × the rate, to the nearest step, ties up. Only for options
 * not picked yet; a picked one carries the server's own price.
 */
export function listPriceMinor(minutes: number, rateMinor: number, stepMinor: number): number {
  const step = stepMinor > 0 ? stepMinor : 1;
  return Math.floor((2 * minutes * rateMinor + 60 * step) / (120 * step)) * step;
}

/** The totals in their fixed order (§5.3), leaving out what is nothing. */
export type TotalKey = 'built_alone' | 'reuse' | 'credit' | 'care' | 'net' | 'tax' | 'total';

export function totalRows(totals: ProposalTotals, taxBp: number): { key: TotalKey; minor: number }[] {
  const rows: { key: TotalKey; minor: number }[] = [];
  if (totals.reuse_minor > 0 || totals.credit_minor > 0 || totals.care_minor > 0) rows.push({ key: 'built_alone', minor: totals.built_alone_minor });
  if (totals.reuse_minor > 0) rows.push({ key: 'reuse', minor: -totals.reuse_minor });
  if (totals.credit_minor > 0) rows.push({ key: 'credit', minor: -totals.credit_minor });
  if (totals.care_minor > 0) rows.push({ key: 'care', minor: totals.care_minor });
  rows.push({ key: 'net', minor: totals.net_minor });
  if (taxBp > 0) rows.push({ key: 'tax', minor: totals.tax_minor });
  rows.push({ key: 'total', minor: totals.total_minor });
  return rows;
}

/** A catalog's published options of a group, in its order. */
export function publishedOptions(catalog: ProposalCatalog, groupId: number) {
  return (catalog.options ?? []).filter((o) => o.group_id === groupId && o.archived_at === null && o.current != null);
}
