/**
 * The workspace's reports as a screen uses them (WHIT-1524): a report's rows,
 * the same table as an Excel workbook, and the same table printed as a PDF, all
 * for the same choices. The words in it are already in the reader's language.
 */

import type { paths } from '@whity/api-client';
import { api, apiFetch } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

export type ReportTable = paths['/api/v1/reports/{source}/rows']['get']['responses'][200]['content']['application/json']['data'];
export type ReportTableColumn = ReportTable['columns'][number];
export interface ReportDates {
  from: string;
  to: string;
}

/** A refused report; `serverMessage` is worth showing when a choice was wrong. */
export class ReportRequestError extends Error {
  constructor(
    message: string,
    public readonly serverMessage: string | null = null
  ) {
    super(message);
    this.name = 'ReportRequestError';
  }
}

function check(result: { error?: unknown; response: Response }, fallback: string): void {
  if (result.response.ok) return;
  // A report the reader may not open is answered as one that isn't there.
  if (result.response.status === 403 || result.response.status === 404) throw new ForbiddenError();
  const text = (result.error as { error?: unknown } | undefined)?.error;
  throw new ReportRequestError(fallback, result.response.status === 422 && typeof text === 'string' ? text : null);
}

export const workspaceReportsApi = {
  table: async (source: string, query: ReportDates): Promise<ReportTable> => {
    const result = await api.GET('/api/v1/reports/{source}/rows', { params: { path: { source }, query } });
    check(result, 'The report could not be loaded');
    return (result.data as { data: ReportTable }).data;
  },
  workbook: async (source: string, query: ReportDates): Promise<Blob> => {
    const result = await api.GET('/api/v1/reports/{source}/spreadsheet', { params: { path: { source }, query }, parseAs: 'blob' });
    check(result, 'The workbook could not be made');
    return result.data as unknown as Blob;
  },
  /** Null when the document is recorded and its PDF is still being made. */
  pdf: async (source: string, query: ReportDates): Promise<Blob | null> => {
    const result = await api.POST('/api/v1/reports/{source}/document', { params: { path: { source } }, body: { query } });
    check(result, 'The PDF could not be made');
    const url = (result.data as { data?: { content_url?: string | null } } | undefined)?.data?.content_url;
    if (!url) return null;
    const response = await apiFetch(url);
    if (!response.ok) throw new ReportRequestError('The PDF could not be downloaded');
    return response.blob();
  },
};
