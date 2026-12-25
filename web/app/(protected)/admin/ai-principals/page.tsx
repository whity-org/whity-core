'use client';

import Link from 'next/link';
import { useMemo, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { TechnicalDetails } from '@whity/ui/display-preferences';
import { Icon } from '@whity/ui/icon';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { AccessDeniedPanel, AreaError, EmptyFirstTime, LoadingRows } from '@whity/ui/page-states';
import { SearchField } from '@whity/ui/search-field';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import { MCP_CLIENTS, type McpClientId } from '@whity/features/mcp';
import { useDateDisplay } from '@whity/features/datetime';
import { useAuth } from '@/lib/auth-context';
import { api, apiFetch } from '@/lib/api/client';
import { isReadPermission } from '@/components/agents/workspace-agents';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { MCP_TOKENS_MANAGE } from '@/lib/capabilities';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { AdminHeader } from '@/components/admin/admin-header';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { ConnectWizard } from './connect-wizard';
import { RevokeAiPrincipalModal } from './revoke-modal';
import { AskFirstRequirement, AsksFirst, setAsksFirst } from './ask-first';
import type { AiPrincipal, AiPrincipalListResponse, ConnectedApp, OwnMcpTokenRow } from './types';

const asRow = (app: ConnectedApp): AiPrincipal => ({
  id: -app.id,
  appId: app.id,
  jti: `app-${app.id}`,
  userId: app.personId,
  tenantId: 0,
  name: app.name,
  principalKind: app.kind,
  scope: [],
  expiresAt: null,
  createdAt: app.firstUsedAt,
  lastUsedAt: app.lastUsedAt,
  asksFirst: app.asksFirst,
});

/** The apps that sign in; one with a key is in the list of keys. */
async function signedInApps(path: string): Promise<AiPrincipal[] | null> {
  const response = await apiFetch(path);
  if (!response.ok) return null;
  const { apps } = (await response.json()) as { apps: ConnectedApp[] };
  return apps.filter((app) => app.kind === 'oauth' && app.revokedAt === null).map(asRow);
}

/** Scope entries that don't narrow what an app reaches: capabilities and the agent's grant. */
const NOT_NARROWING = ['tools:call', 'resources:read', 'prompts:read', 'grant:'];

/**
 * Connected AI apps (A20, TplConnectedApps; was AI principals): outside apps
 * signed in to Whity, each for one person. The connect wizard issues the
 * credential (WHIT-697); disconnecting asks first (tier 2). Kind and the user
 * number are technical details (A.3). "May do" puts the app's scope in words;
 * the app's own page (What it may do) holds the grant.
 */
export default function AiPrincipalsPage() {
  const { user } = useAuth();
  const { hasPermission } = useCapabilities();
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const canManage = hasPermission(MCP_TOKENS_MANAGE);

  // `?connect=gemini` opens that app's setup, so a message or a help page can link straight to it.
  const requested = useSearchParams()?.get('connect') ?? null;
  const [linkedApp, setLinkedApp] = useState<McpClientId | null>(
    () => MCP_CLIENTS.find((client) => client.id === requested && client.signIn !== undefined)?.id ?? null,
  );
  const [isWizardOpen, setIsWizardOpen] = useState(linkedApp !== null);
  const [renewing, setRenewing] = useState<AiPrincipal | null>(null);
  const [revoking, setRevoking] = useState<AiPrincipal | null>(null);
  const { addToast } = useToast();
  /** The app about to stop asking first, once the person confirms. */
  const [loosening, setLoosening] = useState<AiPrincipal | null>(null);
  const [query, setQuery] = useState('');
  // Everyone may see and manage their own connections; the list of everyone's is for `mcp:tokens:manage`.
  const [chosenView, setChosenView] = useState<'mine' | 'everyone'>('mine');
  const view = canManage ? chosenView : 'mine';

  // Sort and search run on the client over one fetch of the server's largest
  // page; `GET /api/v1/admin/mcp/tokens` also accepts `sort`, `dir` and `q`
  // (#1102) when this table is wired for server-side paging.
  const { data: loaded, loading, error, refetch } = useFetch(async () => {
    const apps = await signedInApps(view === 'mine' ? '/api/v1/mcp/apps' : '/api/v1/admin/mcp/apps');
    if (view === 'mine') {
      const response = await apiFetch('/api/v1/mcp/tokens');
      if (!response.ok) throw new Error(t('aiPrincipals.error.load', 'The connected apps could not be loaded.'));
      const body = (await response.json()) as { tokens?: OwnMcpTokenRow[]; ask_first_required?: boolean };
      const keys = (body.tokens ?? []).map(
        (row, index): AiPrincipal => ({
          id: index,
          jti: row.jti,
          userId: user?.id ?? 0,
          tenantId: 0,
          name: row.name,
          principalKind: row.principal_kind,
          scope: row.scope,
          expiresAt: row.expires_at,
          createdAt: row.created_at,
          lastUsedAt: row.last_used_at,
          asksFirst: row.asks_first,
        }),
      );
      return { rows: [...(apps ?? []), ...keys], required: body.ask_first_required === true, partial: apps === null };
    }
    const response = await apiFetch('/api/v1/admin/mcp/tokens?per_page=100');
    if (response.status === 403) throw new Error('forbidden');
    if (!response.ok) throw new Error(t('aiPrincipals.error.load', 'The connected apps could not be loaded.'));
    const rule = await apiFetch('/api/v1/admin/mcp/ask-first');
    const required = rule.ok && ((await rule.json()) as { required?: boolean }).required === true;
    return {
      rows: [...(apps ?? []), ...(((await response.json()) as AiPrincipalListResponse).data ?? [])],
      required,
      partial: apps === null,
    };
  }, [view, user?.id]);
  const required = loaded?.required === true;

  // Names, never ids: the people the apps are for. Only the list of everyone's
  // shows them, and only someone who may read users can resolve them.
  const people = useFetch<Record<number, string>>(async () => {
    if (view !== 'everyone') return {};
    const result = await fetchAllPagesTyped<{ id: number; name?: string; email?: string }>((query) =>
      api.GET('/api/v1/users', { params: { query } })
    );
    const names: Record<number, string> = {};
    for (const person of result.items) names[person.id] = person.name || person.email || '';
    return names;
  }, [view]);

  const principals = useMemo(() => loaded?.rows ?? [], [loaded]);
  const shown = useMemo(() => {
    const needle = query.trim().toLowerCase();
    return needle === '' ? principals : principals.filter((principal) => principal.name.toLowerCase().includes(needle));
  }, [principals, query]);

  const isMine = (principal: AiPrincipal): boolean => user !== null && principal.userId === user.id;

  const whoFor = (principal: AiPrincipal): string => {
    if (isMine(principal)) return t('aiPrincipals.for.you', 'You');
    return people.data?.[principal.userId] || t('aiPrincipals.for.other', 'Another person');
  };

  /**
   * The wizard's three choices, read back from what it issued: everything the
   * person can do, reads only, or a narrower list. An app's writes ask first
   * whichever it is, so this says what it reaches, not what it runs alone.
   */
  const mayDo = (principal: AiPrincipal): string => {
    if (principal.appId !== undefined) {
      return isMine(principal)
        ? t('aiPrincipals.mayDo.signInYou', 'What you agreed to when signing in')
        : t('aiPrincipals.mayDo.signIn', 'What this person agreed to when signing in');
    }
    const narrowing = principal.scope.filter((entry) => !NOT_NARROWING.some((prefix) => entry === prefix || entry.startsWith(prefix)));
    if (narrowing.length === 0) {
      if (isMine(principal)) {
        return principal.principalKind === 'ai-agent'
          ? t('aiPrincipals.mayDo.agentYou', 'What you allow it')
          : t('aiPrincipals.mayDo.everythingYou', 'Everything you can do');
      }
      return principal.principalKind === 'ai-agent'
        ? t('aiPrincipals.mayDo.agent', 'What this person allows it')
        : t('aiPrincipals.mayDo.everything', 'Everything this person can do');
    }
    return narrowing.every(isReadPermission) ? t('aiPrincipals.mayDo.readOnly', 'Only looks things up') : t('aiPrincipals.mayDo.some', 'Some areas only');
  };

  const change = async (principal: AiPrincipal, asks: boolean) => {
    if (await setAsksFirst(principal, asks)) {
      addToast(
        asks
          ? t('aiPrincipals.ask.on', '{name} now asks before it changes anything.', { name: principal.name })
          : t('aiPrincipals.ask.off', '{name} now changes things without asking.', { name: principal.name }),
        'success'
      );
      refetch();
    } else {
      addToast(t('aiPrincipals.ask.error', 'That could not be saved. Try again.'), 'error');
    }
  };

  const allColumns: DataTableColumn<AiPrincipal>[] = [
    {
      accessorKey: 'name',
      header: t('aiPrincipals.table.app', 'App'),
      enableSorting: true,
      cell: (row: AiPrincipal) => (
        <span className="flex items-center gap-3">
          <span aria-hidden="true" className="flex size-9 shrink-0 items-center justify-center rounded-control bg-primary-tint text-sm font-semibold text-primary-tint-foreground">
            {row.name.charAt(0).toUpperCase()}
          </span>
          <span className="min-w-0">
            {row.principalKind === 'ai-agent' ? (
              <Link href={`/admin/ai-principals/${encodeURIComponent(row.jti)}`} className="font-medium text-link hover:underline">
                {row.name}
              </Link>
            ) : (
              <span className="font-medium">{row.name}</span>
            )}
            <TechnicalDetails>
              <span dir="ltr" className="block font-mono text-xs text-muted-foreground">
                {row.principalKind} · {row.jti}
              </span>
            </TechnicalDetails>
          </span>
        </span>
      ),
    },
    {
      id: 'for',
      header: t('aiPrincipals.table.for', 'For'),
      cell: (row: AiPrincipal) => (
        <span>
          {whoFor(row)}
          <TechnicalDetails>
            <span dir="ltr" className="block font-mono text-xs text-muted-foreground">
              {t('aiPrincipals.table.userId', 'User ID')} {row.userId}
            </span>
          </TechnicalDetails>
        </span>
      ),
    },
    {
      id: 'mayDo',
      header: t('aiPrincipals.table.mayDo', 'May do'),
      cell: (row: AiPrincipal) => <span className="text-sm">{mayDo(row)}</span>,
    },
    {
      id: 'asksFirst',
      header: t('aiPrincipals.table.changes', 'Changes'),
      cell: (row: AiPrincipal) => (
        <AsksFirst principal={row} required={required} onAskFirst={isMine(row) ? () => change(row, true) : undefined} />
      ),
    },
    // #1068: dates go together when this tenant hides them.
    ...dates.dateColumns<AiPrincipal>([
      {
        id: 'lastUsedAt',
        header: t('aiPrincipals.table.lastUsed', 'Last used'),
        value: (row) => row.lastUsedAt,
        withTime: true,
        enableSorting: true,
      },
      {
        id: 'expiresAt',
        header: t('aiPrincipals.table.expires', 'Expires'),
        value: (row) => row.expiresAt,
        withTime: false,
        enableSorting: true,
      },
    ]),
  ];

  // Everyone's own list is all for the same person, so it has no For column.
  const columns = view === 'mine' ? allColumns.filter((column) => column.id !== 'for') : allColumns;

  const rowActions = (principal: AiPrincipal) => {
    return (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="ghost" size="icon" aria-label={t('aiPrincipals.row.menu', 'More actions')}>
            <Icon name="more" size={16} />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          {/* Renewing issues a new token as the caller, so it is offered only
              on the caller's own connections: renewing a colleague's would
              silently move their app onto the admin's account. */}
          {isMine(principal) && principal.appId === undefined && (
            <DropdownMenuItem onClick={() => setRenewing(principal)}>{t('aiPrincipals.action.renew', 'Renew')}</DropdownMenuItem>
          )}
          {isMine(principal) && principal.asksFirst === true && !required && (
            <DropdownMenuItem onClick={() => setLoosening(principal)}>
              {t('aiPrincipals.action.dontAsk', 'Stop asking me first')}
            </DropdownMenuItem>
          )}
          <DropdownMenuItem className="text-destructive focus:text-destructive" onClick={() => setRevoking(principal)}>
            {t('aiPrincipals.action.disconnect', 'Disconnect')}
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    );
  };

  const connect = (
    <div className="flex flex-wrap items-center gap-2">
      <Button variant="outline" asChild>
        <Link href="/admin/ai-principals/new-agent-key">
          <Icon name="robot" size={16} />
          {t('aiPrincipals.header.agentKey', 'New key for an agent')}
        </Link>
      </Button>
      <Button onClick={() => setIsWizardOpen(true)}>
        <Icon name="link" size={16} />
        {t('aiPrincipals.header.connect', 'Connect an AI app')}
      </Button>
    </div>
  );

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('aiPrincipals.title', 'Connected AI apps')}
        description={
          view === 'mine'
            ? t('aiPrincipals.description.mine', 'The AI apps connected to your account. An app can never do more than you can, and you can disconnect it at any time.')
            : t('aiPrincipals.description', 'Outside AI apps signed in to {product}, each for one person. An app can never do more than that person can.')
        }
        action={connect}
      />
      {canManage && (
        <Tabs value={view} onValueChange={(value) => setChosenView(value as 'mine' | 'everyone')}>
          <TabsList aria-label={t('aiPrincipals.tabs.label', 'Connected AI apps')}>
            <TabsTrigger value="mine">{t('aiPrincipals.tabs.mine', 'My apps')}</TabsTrigger>
            <TabsTrigger value="everyone">{t('aiPrincipals.tabs.everyone', 'Everyone’s apps')}</TabsTrigger>
          </TabsList>
        </Tabs>
      )}

      {view === 'everyone' && loaded !== null && error === null && <AskFirstRequirement required={required} onChanged={refetch} />}
      {loaded?.partial === true && (
        <AreaError
          message={t('aiPrincipals.error.signedIn', 'The apps that sign in could not be loaded, so they are missing from this list.')}
          retryLabel={t('agents.retry', 'Try again')}
          onRetry={refetch}
        />
      )}

      {error === 'forbidden' ? (
        <AccessDeniedPanel
          title={t('aiPrincipals.denied.title', 'You can’t see connected apps')}
          description={t('aiPrincipals.denied.description', 'Only people who manage AI connections for this workspace can. Ask them for access.')}
        />
      ) : error !== null ? (
        <AreaError message={error} retryLabel={t('agents.retry', 'Try again')} onRetry={refetch} />
      ) : loading ? (
        <LoadingRows
          headers={[t('aiPrincipals.table.app', 'App'), t('aiPrincipals.table.lastUsed', 'Last used')]}
          label={t('agents.loading', 'Loading…')}
        />
      ) : principals.length === 0 ? (
        <EmptyFirstTime
          icon="link"
          moment="spot-mcp"
          title={t('aiPrincipals.empty.title', 'No AI apps connected')}
          description={t('aiPrincipals.empty.description', 'Connect Claude, ChatGPT, Cursor or another app so it can work with your data, asking you first for changes.')}
        />
      ) : (
        <>
          <SearchField
            className="w-full max-w-sm"
            value={query}
            onValueChange={setQuery}
            label={t('aiPrincipals.searchPlaceholder', 'Search connected apps')}
            placeholder={t('aiPrincipals.searchPlaceholder', 'Search connected apps')}
            clearLabel={t('agents.search.clear', 'Clear search')}
          />
          <DataTable
            columns={columns}
            data={shown}
            getRowId={(principal) => String(principal.id)}
            rowActions={rowActions}
            pagination={{ pageSize: 10 }}
            emptyState={{
              title: t('aiPrincipals.filtered.title', 'No apps match'),
              description: t('aiPrincipals.filtered.description', 'Try another name.'),
            }}
          />
        </>
      )}

      <ConnectWizard
        isOpen={isWizardOpen || renewing !== null}
        onOpenChange={(open) => {
          setIsWizardOpen(open);
          if (!open) {
            setRenewing(null);
            setLinkedApp(null);
          }
        }}
        onConnected={refetch}
        initialApp={linkedApp}
        renew={
          renewing === null
            ? null
            : { jti: renewing.jti, name: renewing.name, scope: renewing.scope, asksFirst: renewing.asksFirst ?? true }
        }
      />

      {loosening !== null && (
        <ConfirmAction
          open
          onOpenChange={(open) => !open && setLoosening(null)}
          title={t('aiPrincipals.ask.confirm.title', 'Let {name} change things without asking?', { name: loosening.name })}
          description={t(
            'aiPrincipals.ask.confirm.description',
            'It will create, change and delete at once, in your name, wherever your account can.'
          )}
          confirmLabel={t('aiPrincipals.ask.confirm.yes', 'Stop asking me')}
          cancelLabel={t('aiPrincipals.ask.confirm.no', 'Keep asking me')}
          onConfirm={async () => {
            await change(loosening, false);
            setLoosening(null);
          }}
        />
      )}

      {revoking !== null && (
        <RevokeAiPrincipalModal
          isOpen
          onOpenChange={(open) => !open && setRevoking(null)}
          principal={revoking}
          own={view === 'mine'}
          onSuccess={() => {
            setRevoking(null);
            refetch();
          }}
        />
      )}
    </div>
  );
}
