/**
 * Types for the AI Principals admin page (WC-0208ce4d).
 *
 * Mirror the public contract returned by
 * `GET /api/v1/admin/mcp/tokens` (AiPrincipalsApiHandler::toPublicToken)
 * and `POST /api/v1/mcp/tokens` (McpTokenHandler::create).
 */

import type { Asks } from './ask-first';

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
  /** Where it asks before it changes anything (WHIT-2352). Null for an agent, which follows its grant. */
  asks?: Asks | null;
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
  /** Whether the workspace has every AI app approved in Whity (WHIT-1892). Absent on an older server. */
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
  asks?: Asks | null;
}
