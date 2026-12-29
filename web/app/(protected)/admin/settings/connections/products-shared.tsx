'use client';

import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import type { DateDisplay } from '@whity/features/datetime';
import { Badge } from '@whity/ui/badge';
import { ago } from './connections-shared';

/**
 * What the Connected products screens share (WHIT-1583, design section 46 §6.1
 * and §9, docs/design/46-connector-framework.md §6).
 */

export type Words = { en: string; ar: string };

export type ConnectionStatus = 'connecting' | 'preview' | 'active' | 'paused' | 'needs_sign_in' | 'failing' | 'disconnected';

export interface OfferedProduct {
  key: string;
  label: Words;
  sign_in:
    | { kind: 'api_key'; fields: { key: string; label: Words; secret: boolean; url: boolean }[] }
    | { kind: 'oauth2'; scopes: string[] };
  jobs: { key: string; label: Words; record_type: string; direction: 'in' | 'out'; every_minutes: number }[];
}

export interface PreviewCounts {
  record_type: string;
  direction: 'in' | 'out';
  matched: number;
  created: number;
  skipped: number;
  failed: number;
  at_least: boolean;
}

export interface ProductConnection {
  id: number;
  provider: string;
  product: Words;
  offered: boolean;
  name: string;
  status: ConnectionStatus;
  sign_in: 'oauth2' | 'api_key';
  account: string | null;
  preview: Record<string, PreviewCounts> | null;
  last_error: string | null;
  attention_since: string | null;
  last_sync_at: string | null;
  disconnected_at: string | null;
  created_at: string | null;
}

export interface SyncLogLine {
  id: number;
  job: string | null;
  kind: string;
  level: 'info' | 'error';
  message: string | null;
  counts: Record<string, number> | null;
  record_type: string | null;
  whity_id: number | null;
  external_id: string | null;
  created_at: string | null;
}

/** A record a stopped sync was sending: it may be on the other side already. */
export interface UnsureRecord {
  id: number;
  record_type: string;
  whity_id: number;
  name: string | null;
  /** The other side has it more than once: a person keeps one there. */
  twice: boolean;
  /** One there that looks like it: a person says whether it is the one. */
  found: { id: string; name: string | null } | null;
  since: string | null;
}

export interface ConnectionDetail extends ProductConnection {
  jobs: {
    key: string;
    label: Words | null;
    record_type: string | null;
    direction: 'in' | 'out' | null;
    every_minutes: number | null;
    last_success_at: string | null;
    failures: number;
    last_error: string | null;
  }[];
  links: number;
  unsure: UnsureRecord[];
  /** Changes to linked records that got no answer three times. */
  not_sent: UnsureRecord[];
  log: SyncLogLine[];
}

export function words(value: Words | null | undefined, language: string | null, fallback = ''): string {
  if (!value) return fallback;
  return (language ?? 'en').startsWith('ar') ? value.ar || value.en : value.en;
}

/** Its state in words: "Working. Last synced 2 minutes ago" (section 46 §9). */
export function stateText(connection: ProductConnection, t: TranslateFn, dates: DateDisplay): string {
  switch (connection.status) {
    case 'connecting':
      return t('products.state.connecting', 'Not signed in yet.');
    case 'preview':
      return t('products.state.preview', 'Connected. Look at the first sync and accept it to start.');
    case 'paused':
      return t('products.state.paused', 'Paused. Nothing syncs until you resume it.');
    case 'needs_sign_in':
      return t('products.state.signIn', 'Stopped. Sign in again so it can go on syncing.');
    case 'failing':
      return t('products.state.failing', 'Having trouble. {product} keeps trying; the log says why.');
    case 'disconnected':
      return t('products.state.disconnected', 'Disconnected. What was synced stays in {product}.');
    default:
      return connection.last_sync_at === null
        ? t('products.state.working', 'Working. The first sync is on its way.')
        : t('products.state.synced', 'Working. Last synced {when}.', { when: ago(connection.last_sync_at, t, dates) });
  }
}

export function ConnectionBadge({ status }: { status: ConnectionStatus }) {
  const t = useTranslation('admin');
  if (status === 'active') return null;
  const text: Record<Exclude<ConnectionStatus, 'active'>, string> = {
    connecting: t('products.badge.connecting', 'Not signed in'),
    preview: t('products.badge.preview', 'Waiting for you'),
    paused: t('products.badge.paused', 'Paused'),
    needs_sign_in: t('products.badge.signIn', 'Sign in again'),
    failing: t('products.badge.failing', 'Having trouble'),
    disconnected: t('products.badge.disconnected', 'Disconnected'),
  };
  return <Badge variant={status === 'needs_sign_in' || status === 'failing' ? 'destructive' : 'secondary'}>{text[status]}</Badge>;
}

/** The kind of record a sync job moves, in words. */
export function recordTypeText(type: string | null, t: TranslateFn): string {
  return type === 'contact' ? t('products.records.contact', 'Contacts') : (type ?? '');
}

/** The server's sentence, or ours when it has none. */
export async function productRefusal(response: Response, fallback: string): Promise<string> {
  try {
    const body = (await response.json()) as { error?: unknown; message?: unknown };
    const said = typeof body.error === 'string' ? body.error : typeof body.message === 'string' ? body.message : null;
    return said ?? fallback;
  } catch {
    return fallback;
  }
}
