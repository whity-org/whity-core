/**
 * WC-235: shared interactive-block submission helper.
 *
 * Extracted from `ActionScreen`'s submit logic so the form-context and
 * action-button renderer can reuse the same POST/PUT → result shape without
 * duplicating the response-parsing logic.
 *
 * `ActionIssue`, `extractIssues`, and `extractError` are exported so
 * `action-screen.tsx` can import them (DRY refactor; ActionScreen behavior
 * including file-download remains unchanged).
 */

import { apiFetch } from '@/lib/api/client';
import { conflictOf, versionHeader, type RecordConflict } from '@/lib/record-version';

/** One issue from a server validation report (best-effort shape). */
export interface ActionIssue {
  severity?: string;
  message?: string;
  item?: number | null;
  column?: string | null;
}

/** Extract an `issues` array from an unknown response body, or return null. */
export function extractIssues(body: unknown): ActionIssue[] | null {
  if (typeof body === 'object' && body !== null && 'issues' in body) {
    const issues = (body as { issues: unknown }).issues;
    if (Array.isArray(issues)) {
      return issues as ActionIssue[];
    }
  }
  return null;
}

/** Extract an `error` string from an unknown response body, or return null. */
export function extractError(body: unknown): string | null {
  if (typeof body === 'object' && body !== null && 'error' in body) {
    const error = (body as { error: unknown }).error;
    if (typeof error === 'string') {
      return error;
    }
  }
  return null;
}

/** The result shape returned by `submitPluginAction`. */
export type SubmitResult =
  | { ok: true }
  | { ok: false; issues?: ActionIssue[]; error?: string; conflict?: RecordConflict };

/**
 * The one sentence a control with no room for a report (a row's button) shows:
 * the server's `error`, else the first of its `issues` that has words.
 */
export function submitErrorText(result: Extract<SubmitResult, { ok: false }>): string | undefined {
  if (result.error) return result.error;
  return result.issues?.find(
    (issue) => typeof issue?.message === 'string' && issue.message.trim() !== ''
  )?.message;
}

/**
 * Submit a JSON payload to an interactive-block endpoint via `apiFetch`.
 *
 * - 2xx           → `{ ok: true }`
 * - 4xx/5xx with `{ issues }` → `{ ok: false, issues }`
 * - 4xx/5xx with `{ error }` → `{ ok: false, error }`
 * - other non-ok  → `{ ok: false, error: 'Request failed (HTTP <status>)' }`
 * - thrown        → `{ ok: false, error: <message> }`
 *
 * The endpoint must be a versioned relative path (`/api/v1/…`) — the host
 * validates and rewrites it before serving; we pass it verbatim to apiFetch.
 */
export async function submitPluginAction(
  endpoint: string,
  method: 'POST' | 'PUT' | 'PATCH' | 'DELETE',
  payload: Record<string, unknown>,
  /** The record being edited, as it was loaded: its version goes along. */
  edited: Record<string, unknown> | null = null
): Promise<SubmitResult> {
  try {
    const response = await apiFetch(endpoint, {
      method,
      headers: { 'Content-Type': 'application/json', ...versionHeader(edited) },
      body: JSON.stringify(payload),
    });

    if (response.ok) {
      return { ok: true };
    }

    const body: unknown = await response.json().catch(() => null);

    const conflict = edited === null ? null : conflictOf(response.status, body);
    if (conflict !== null) {
      return { ok: false, conflict };
    }

    const issues = extractIssues(body);
    if (issues !== null) {
      return { ok: false, issues };
    }

    const error = extractError(body);
    if (error !== null) {
      return { ok: false, error };
    }

    return { ok: false, error: `Request failed (HTTP ${response.status})` };
  } catch (thrown) {
    const error =
      thrown instanceof Error ? thrown.message : 'Request failed';
    return { ok: false, error };
  }
}
