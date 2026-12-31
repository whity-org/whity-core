/**
 * web/'s RolesAdapter implementation (Path B feature-extraction pilot) — wires
 * the data-source-agnostic `RolesScreen` (@whity/features/roles) to the
 * REST API via web's own cookie-authenticated `apiFetch` (silent token refresh
 * on 401, same as every other authenticated fetch in this app).
 *
 * A desktop/Tauri client implements the exact same `RolesAdapter` against its
 * own transport (`invoke('remote_request', …)`) — only the `Transport` differs.
 * The `createRolesAdapter` factory below holds the logic BOTH clients share: the
 * `per_page=100` cap, the `{ data }` unwrap, and the 404→'not-manageable'
 * mapping (WC-110/WC-222) are written once here, over a transport-agnostic
 * `{ status, body }` seam, so the desktop adapter is just a different transport
 * passed to the same shape. Same idea as the adapter in
 * `plugins/DemoCatalog/web/whity-web-extension.tsx`.
 */

import { isLastReportHandler } from '@/lib/last-report-handler';
import { apiFetch } from '@/lib/api/client';
import { RefusedAnswer } from '@/lib/refused-text';
import type {
  Permission,
  Role,
  RoleActivityEntry,
  RoleActivityResult,
  RoleAssignment,
  RoleAssignmentsPage,
  RoleCreateInput,
  RoleListPage,
  RoleListQuery,
  RoleScope,
  RoleUpdateInput,
  RoleWithPermissions,
  RolesAdapter,
  Transport,
} from '@whity/features/roles';

function isOk(status: number): boolean {
  return status >= 200 && status < 300;
}

/** Narrow `{ data: T }`; returns undefined for any other shape. */
function unwrapData<T>(body: unknown): T | undefined {
  if (typeof body === 'object' && body !== null && 'data' in body) {
    return (body as { data: T }).data;
  }
  return undefined;
}

/** A guard against a server that never reports its last page. */
const MAX_PERMISSION_PAGES = 20;

/** `pagination.totalPages` from a paginated body, when it carries one. */
function paginationTotalPages(body: unknown): number | undefined {
  if (typeof body !== 'object' || body === null || !('pagination' in body)) return undefined;
  const pagination = (body as { pagination: unknown }).pagination;
  if (typeof pagination !== 'object' || pagination === null) return undefined;
  const totalPages = (pagination as { totalPages?: unknown }).totalPages;
  return typeof totalPages === 'number' ? totalPages : undefined;
}

/** The machine code of a refusal (`details.code`), when the body carries one. */
function refusalCode(body: unknown): unknown {
  return (body as { details?: { code?: unknown } } | null)?.details?.code;
}

/** A server-supplied error message, when the body carries one. */
function serverMessage(body: unknown): string {
  if (typeof body === 'object' && body !== null && 'message' in body) {
    const message = (body as { message: unknown }).message;
    if (typeof message === 'string') return message;
  }
  return '';
}

/**
 * Fill `createdAt` from the wire's `created_at`.
 *
 * `Role.createdAt` has been declared since the Path-B extraction while the API
 * has always sent snake_case (`RolesApiHandler::list()`/`get()` select the raw
 * column). Nothing read it — the roles table shows name/description/count — so
 * the type was quietly untrue until #882's record page put "Created" on screen
 * and got `undefined`. Normalizing HERE rather than renaming the column keeps
 * the published `Role`/`RoleDetail` contract untouched for every other consumer,
 * and this factory is already where the wire shape is translated (the `{data}`
 * unwrap, the `per_page` cap, the 404 sentinel).
 */
function withCreatedAt<T extends { createdAt?: string }>(row: T): T {
  const raw = (row as { created_at?: unknown }).created_at;
  if (row.createdAt !== undefined || typeof raw !== 'string') return row;
  return { ...row, createdAt: raw };
}

/**
 * The `pagination.total` an envelope carries, or 0 when it carries none.
 *
 * Read rather than derived from `data.length`: for `/roles/{id}/assignments`
 * (#882) the total is the ROLE'S HEADCOUNT while the array is only the page the
 * caller asked for, and counting the array is exactly the mistake the endpoint
 * exists to make unnecessary.
 */
function paginationTotal(body: unknown): number {
  return paginationNumber(body, 'total', 0);
}

/** One numeric field of the `pagination` envelope, or `fallback` when absent. */
function paginationNumber(body: unknown, field: string, fallback: number): number {
  if (typeof body !== 'object' || body === null || !('pagination' in body)) return fallback;
  const pagination = (body as { pagination: unknown }).pagination;
  if (typeof pagination !== 'object' || pagination === null || !(field in pagination)) {
    return fallback;
  }
  const value = (pagination as Record<string, unknown>)[field];
  return typeof value === 'number' ? value : fallback;
}

/**
 * A {@link RoleListQuery} as a query string.
 *
 * `sort`/`dir` and `q` are written ONLY when present, which is the whole
 * contract: `ListQuery` treats an unrecognised or empty `sort` as "no sort was
 * asked for" and falls back to the endpoint's default ordering, so sending an
 * empty one would have the screen present the endpoint's default as the sort
 * the reader chose.
 */
function listQueryString(query: RoleListQuery): string {
  const params = new URLSearchParams();
  params.set('page', String(query.page));
  params.set('per_page', String(query.perPage));
  if (query.sort !== undefined && query.sort !== '') {
    params.set('sort', query.sort);
    params.set('dir', query.dir ?? 'asc');
  }
  if (query.q !== undefined && query.q !== '') {
    params.set('q', query.q);
  }
  return params.toString();
}

/**
 * The ownership fields a create request carries for a given scope (#888).
 *
 * Three states, three distinct wire forms, and none of them is "the field is
 * there but empty": an omitted scope sends NO fields, a named tenant sends
 * `tenant_id`, and global sends `global: true`. `tenant_id: null` is deliberately
 * not producible here — the server rejects it with a 400 precisely so that
 * whether a client serialises an unset optional as `null` or drops it can never
 * decide which tenant a role lands in.
 */
function scopeFields(scope: RoleScope | undefined): Record<string, number | boolean> {
  if (scope === undefined || scope === 'own') return {};
  if (scope === 'global') return { global: true };
  return { tenant_id: scope };
}

/** Narrow a `/me/capabilities` payload to its permission slugs (fail-closed). */
function parsePermissionSlugs(body: unknown): string[] {
  const data = unwrapData<unknown>(body);
  if (typeof data !== 'object' || data === null || !('permissions' in data)) {
    return [];
  }
  const permissions = (data as { permissions: unknown }).permissions;
  if (!Array.isArray(permissions)) return [];
  return permissions.filter((p): p is string => typeof p === 'string');
}

/**
 * The shared adapter factory — a thin function over a {@link Transport}. Both
 * the web adapter (below) and the desktop adapter build a `RolesAdapter` by
 * passing their own transport here, so the unwrap/cap/404 logic lives in one
 * place.
 */
export function createRolesAdapter(transport: Transport): RolesAdapter {
  return {
    async listRoles(query: RoleListQuery): Promise<RoleListPage> {
      // ONE page, ordered and searched by the server (#1102). It used to be
      // `per_page=100` with the screen sorting and filtering that slice in the
      // browser, which capped a tenant at a hundred roles and said nothing.
      const { status, body } = await transport.request(
        'GET',
        `/api/v1/roles?${listQueryString(query)}`
      );
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body) || `Failed to fetch roles (${status})`, body);
      }
      const roles = (unwrapData<Role[]>(body) ?? []).map(withCreatedAt);
      return {
        roles,
        // `roles.length` is the PAGE size, never the answer — read the envelope
        // and fall back only to what this page itself proves.
        total: paginationNumber(body, 'total', roles.length),
        totalPages: paginationNumber(body, 'totalPages', 1),
      };
    },

    async getRole(id: number): Promise<RoleWithPermissions> {
      const { status, body } = await transport.request('GET', `/api/v1/roles/${id}`);
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body) || `Failed to fetch role ${id} (${status})`, body);
      }
      const role = unwrapData<RoleWithPermissions>(body);
      if (!role) throw new Error(`Malformed role response for ${id}`);
      return withCreatedAt(role);
    },

    async getRolePermissions(id: number): Promise<Permission[]> {
      const { status, body } = await transport.request('GET', `/api/v1/roles/${id}/permissions`);
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body) || `Failed to fetch role permissions (${status})`, body);
      }
      return unwrapData<Permission[]>(body) ?? [];
    },

    async getRoleAssignments(id: number, limit = 10): Promise<RoleAssignmentsPage> {
      // ONE request answers both halves of "12 users hold this role, most
      // recently user3": `total` is the headcount, `data` is the newest-first
      // page. `per_page` caps the PAGE only — asking for five holders still
      // learns there are twelve — so this never walks pages privately the way
      // counting client-side would (#870).
      const { status, body } = await transport.request(
        'GET',
        `/api/v1/roles/${id}/assignments?per_page=${limit}`
      );
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body) || `Failed to fetch role assignments (${status})`, body);
      }
      return {
        assignments: unwrapData<RoleAssignment[]>(body) ?? [],
        total: paginationTotal(body),
      };
    },

    async getRoleActivity(id: number, limit = 10): Promise<RoleActivityResult> {
      const { status, body } = await transport.request(
        'GET',
        `/api/v1/audit-logs?target_type=role&target_id=${id}&per_page=${limit}`
      );
      // 403 ⇒ the caller holds role-administration but not `audit:read`, which
      // is an ordinary configuration rather than a failure. Mapped to a sentinel
      // exactly like updateRole's 404 → 'not-manageable', so the record page can
      // OMIT the history panel instead of showing an error for a capability the
      // operator deliberately did not grant.
      if (status === 403) return 'forbidden';
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body) || `Failed to fetch role activity (${status})`, body);
      }
      return unwrapData<RoleActivityEntry[]>(body) ?? [];
    },

    async listPermissions(): Promise<Permission[]> {
      // The picker needs the whole catalogue, and the server caps a page at
      // 100 (PaginationParams::MAX_PER_PAGE). Core alone passes 100 once
      // Calendar and Messages are in, so a single page silently dropped the
      // permissions sorting last (users:*). Read every page.
      const all: Permission[] = [];
      for (let page = 1; page <= MAX_PERMISSION_PAGES; page += 1) {
        const { status, body } = await transport.request(
          'GET',
          `/api/v1/permissions?per_page=100&page=${page}`
        );
        if (!isOk(status)) {
          throw new RefusedAnswer(serverMessage(body) || `Failed to fetch permissions (${status})`, body);
        }
        const rows = unwrapData<Permission[]>(body) ?? [];
        all.push(...rows);
        const totalPages = paginationTotalPages(body);
        if (rows.length === 0 || totalPages === undefined || page >= totalPages) break;
      }
      return all;
    },

    async createRole(input: RoleCreateInput): Promise<void> {
      const { scope, ...role } = input;
      const { status, body } = await transport.request('POST', '/api/v1/roles', {
        ...role,
        // The ONE place the wire grammar of #888 is written, for both clients.
        // `scope` is a single closed value in the package so the UI cannot
        // express the states the server rejects; it is unpacked into the two
        // independent fields the endpoint actually takes here, and an omitted
        // scope adds NOTHING to the body — the request stays byte-identical to
        // the pre-#888 one, which is what makes the whole change additive.
        ...scopeFields(scope),
      });
      if (!isOk(status)) {
        // Surface a server validation message when present; an empty message
        // lets the caller fall back to its own translated copy.
        throw new RefusedAnswer(serverMessage(body), body);
      }
    },

    async updateRole(id: number, input: RoleUpdateInput): Promise<'ok' | 'not-manageable' | 'private-role' | 'last-report-handler'> {
      const { status, body } = await transport.request('PATCH', `/api/v1/roles/${id}`, input);
      // 404 ⇒ the role is a global base role not manageable by this tenant
      // (WC-110/WC-222).
      if (status === 404) return 'not-manageable';
      if (status === 409 && refusalCode(body) === 'private_role') return 'private-role';
      if (isLastReportHandler(body)) return 'last-report-handler';
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body), body);
      }
      return 'ok';
    },

    async deleteRole(id: number): Promise<'ok' | 'not-manageable' | 'last-report-handler' | 'in-use' | 'invited'> {
      const { status, body } = await transport.request('DELETE', `/api/v1/roles/${id}`);
      if (status === 404) return 'not-manageable';
      if (status === 409 && refusalCode(body) === 'role_in_use') return 'in-use';
      if (status === 409 && refusalCode(body) === 'role_invited') return 'invited';
      if (isLastReportHandler(body)) return 'last-report-handler';
      if (!isOk(status)) {
        throw new RefusedAnswer(serverMessage(body), body);
      }
      return 'ok';
    },

    async getCapabilities(): Promise<string[]> {
      const { status, body } = await transport.request('GET', '/api/v1/me/capabilities');
      if (!isOk(status)) return [];
      return parsePermissionSlugs(body);
    },
  };
}

/**
 * The web transport: maps a `fetch` `Response` (via the cookie-authenticated
 * `apiFetch`) into the `{ status, body }` seam. JSON is read once; a body-less
 * or non-JSON response yields `body: null` (the factory tolerates it).
 */
const webTransport: Transport = {
  async request(method: string, path: string, body?: unknown) {
    const response = await apiFetch(path, {
      method,
      ...(body !== undefined
        ? { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }
        : {}),
    });
    const parsed: unknown = await response.json().catch(() => null);
    return { status: response.status, body: parsed };
  },
};

export const webRolesAdapter: RolesAdapter = createRolesAdapter(webTransport);
