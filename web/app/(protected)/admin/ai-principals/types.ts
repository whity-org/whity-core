/**
 * Types for the AI Principals admin page (WC-0208ce4d).
 *
 * Mirror the public contract returned by
 * `GET /api/v1/admin/mcp/tokens` (AiPrincipalsApiHandler::toPublicToken)
 * and `POST /api/v1/mcp/tokens` (McpTokenHandler::create).
 */

export interface AiPrincipal {
  id: number;
  jti: string;
  userId: number;
  tenantId: number;
  name: string;
  principalKind: string;
  scope: string[];
  expiresAt: string | null;
  createdAt: string | null;
  /** WHIT-697: null until an app first calls the server with it. */
  lastUsedAt: string | null;
  /** Whether it asks before it changes anything (WHIT-1892). Null for an agent, which follows its grant. */
  asksFirst?: boolean | null;
  /** Set for an app that signs in, which has no key: its id in `GET /api/v1/mcp/apps`. */
  appId?: number;
}

/** One row of `GET /api/v1/mcp/apps` and `GET /api/v1/admin/mcp/apps` (ConnectedApps::list). */
export interface ConnectedApp {
  id: number;
  name: string;
  /** `oauth` for an app that signs in; the others are in the list of keys too. */
  kind: string;
  personId: number;
  firstUsedAt: string;
  lastUsedAt: string;
  revokedAt: string | null;
  asksFirst: boolean | null;
}

export interface AiPrincipalPagination {
  page: number;
  perPage: number;
  total: number;
  totalPages: number;
}

export interface AiPrincipalListResponse {
  data: AiPrincipal[];
  pagination: AiPrincipalPagination;
}

/**
 * `GET /api/v1/mcp/connect` (McpConnectHandler::info, WHIT-697): where an app
 * connects, whether it can yet, and the scope behind each preset.
 */
export interface McpConnectInfo {
  /** Null when the deployment's APP_URL is unset. */
  endpoint: string | null;
  serverEnabled: boolean;
  tenantEnabled: boolean;
  /** Whether apps can connect by signing in here (WHIT-1528). Absent on an older server. */
  signIn?: boolean;
  /** Whether the workspace makes every AI app ask first (WHIT-1892). Absent on an older server. */
  askFirstRequired?: boolean;
  presets: {
    everything: string[];
    /** Null when no read permission exists to narrow to. */
    readOnly: string[] | null;
  };
  areas: { area: string; permissions: string[] }[];
}

/** One of the caller's workspaces in `GET /api/v1/mcp/connect/sign-ins/{app}`. */
export interface McpSignInWorkspace {
  id: number;
  name: string;
  /** Sign-ins by the app within the last hour. */
  count: number;
}

/** One entry of `POST /api/v1/mcp/connect/preview`. */
export interface McpPreviewTool {
  name: string;
  description: string;
  plainName: string;
  plainNameAr: string | null;
}

/** One entry of `GET /api/v1/mcp/tokens` — the caller's own tokens, snake_case. */
export interface OwnMcpToken {
  jti: string;
  name: string;
  last_used_at: string | null;
}

/**
 * One row of `GET /api/v1/mcp/tokens` (McpTokenService::listForUser): the
 * caller's own connections, snake_case, open to anyone signed in.
 */
export interface OwnMcpTokenRow {
  jti: string;
  name: string;
  principal_kind: string;
  scope: string[];
  expires_at: string | null;
  created_at: string | null;
  last_used_at: string | null;
  asks_first?: boolean | null;
}
