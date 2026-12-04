'use client';

import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import type { DateDisplay } from '@whity/features/datetime';
import { Badge } from '@whity/ui/badge';

/**
 * What Settings › Connections shares between its page, its New key sheet and a
 * key's page (WHIT-1497, design section 46 §3 and §9).
 */

/** These screens' words live in the `admin` domain. */
export function useConnectionsTranslation(): TranslateFn {
  const t = useTranslation('admin');
  return t;
}

export type Level = 'read' | 'write';
export type Expiry = '90d' | '1y' | 'never';
export type Scopes = Record<string, Level>;

export interface ScopeArea {
  key: string;
  title: { en: string; ar: string };
  mine: Level | null;
}

export interface KeyRole {
  id: number;
  name: string;
  areas: Record<string, Level | null>;
}

export interface ServiceAccount {
  id: number;
  name: string;
  role: { id: number; name: string };
}

export interface ConnectionsOverview {
  address: string;
  can_manage: boolean;
  expiries: Expiry[];
  areas: ScopeArea[];
  roles: KeyRole[];
  service_accounts: ServiceAccount[];
}

export interface ApiKey {
  id: number;
  name: string;
  prefix: string;
  kind: 'personal' | 'service';
  acts_as: { profile_id: number; name: string | null };
  role: { id: number; name: string } | null;
  made_by: { profile_id: number; name: string | null } | null;
  scopes: Scopes;
  can_now: Record<string, Level | null>;
  expires_at: string | null;
  last_used_at: string | null;
  last_used_agent: string | null;
  calls_today: number | null;
  revoked_at: string | null;
  revoked_by: string | null;
  created_at: string | null;
  status: 'active' | 'expired' | 'revoked' | 'stopped';
}

export interface ApiKeyDetail extends ApiKey {
  usage: { day: string; calls: number }[];
  address: string;
  roles: KeyRole[];
}

export interface MadeApiKey extends ApiKey {
  secret: string;
  address: string;
}

export function areaTitle(area: ScopeArea | undefined, key: string, language: string | null): string {
  if (!area) return key;
  return (language ?? 'en').startsWith('ar') ? area.title.ar : area.title.en;
}

export function levelText(level: Level | null, t: TranslateFn): string {
  if (level === 'write') return t('connections.level.write', 'Read and write');
  if (level === 'read') return t('connections.level.read', 'Read');
  return t('connections.level.none', 'No access');
}

/** "Contacts, Stock (read only)", in one line for the list. */
export function scopesText(scopes: Scopes, areas: ScopeArea[], language: string | null, t: TranslateFn): string {
  return Object.entries(scopes)
    .map(([key, level]) => {
      const title = areaTitle(areas.find((area) => area.key === key), key, language);
      return level === 'write' ? title : t('connections.scope.readOnly', '{area} (read only)', { area: title });
    })
    .join((language ?? 'en').startsWith('ar') ? '، ' : ', ');
}

/** "3 hours ago"; a dash when dates are hidden. */
export function ago(value: string, t: TranslateFn, dates: DateDisplay): string {
  return (
    dates.relative(value, {
      seconds: (count) => t('dataFeed.when.seconds', '{count} seconds ago', { count }),
      minutes: (count) => t('dataFeed.when.minutes', '{count} minutes ago', { count }),
      hours: (count) => t('dataFeed.when.hours', '{count} hours ago', { count }),
      days: (count) => t('dataFeed.when.days', '{count} days ago', { count }),
    }) ?? '—'
  );
}

export function keyLastUsed(key: ApiKey, t: TranslateFn, dates: DateDisplay): string {
  return key.last_used_at === null ? t('connections.lastUsed.never', 'Not used yet') : ago(key.last_used_at, t, dates);
}

export function keyExpiry(key: ApiKey, t: TranslateFn, dates: DateDisplay): string {
  return key.expires_at === null ? t('connections.expiry.never', 'Never') : (dates.date(key.expires_at) ?? '—');
}

/** Nothing for a key that works; a word for one that doesn't. */
export function KeyStatus({ status, t }: { status: ApiKey['status']; t: TranslateFn }) {
  if (status === 'active') return null;
  return (
    <Badge variant="secondary">
      {status === 'revoked'
        ? t('connections.status.revoked', 'Revoked')
        : status === 'expired'
          ? t('connections.status.expired', 'Expired')
          : t('connections.status.stopped', 'Stopped')}
    </Badge>
  );
}

/**
 * What to say when the server refused, in the reader's language. The server
 * names the field it stopped at; its own sentence is English only.
 */
export async function refusalText(response: Response, fallback: string, t: TranslateFn): Promise<string> {
  let field: unknown = null;
  try {
    const body = (await response.json()) as { field?: unknown; details?: { field?: unknown } };
    field = body.details?.field ?? body.field;
  } catch {
    // no JSON body
  }
  switch (field) {
    case 'name':
      return t('connections.refused.name', 'Give the key a name of up to 120 characters.');
    case 'scopes':
      return t('connections.refused.scopes', 'The key can only be for things its person or service account can do. Reload the page and choose again.');
    case 'service_account':
      return t('connections.refused.account', 'Choose a service account, or give the new one a name.');
    case 'role_id':
      return t('connections.refused.role', 'Choose a role for the service account. It can only have permissions you have yourself.');
    default:
      return fallback;
  }
}
