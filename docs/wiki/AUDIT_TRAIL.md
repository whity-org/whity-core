# Audit Trail

Whity Core records a tenant-scoped, append-only **security audit trail** (WC-34): who did what, in which tenant, and when. It captures authentication and authorization-relevant actions so administrators have a queryable history for incident response and compliance. This page is grounded in the current source.

Related: [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [TENANT_ISOLATION](TENANT_ISOLATION.md) · [HOOK_SYSTEM](HOOK_SYSTEM.md) · [Architecture](Architecture.md).

## The pieces

| Component | Responsibility | File |
| --- | --- | --- |
| `audit_log` table | Append-only storage for audit entries. | `database/migrations/016_create_audit_log.php` |
| `AuditLogger` | The single writer. Subscribes to CRUD hooks and exposes `record()`. | `src/Core/Audit/AuditLogger.php` |
| `AuditContext` | Request-scoped holder for the acting user id + client IP. | `src/Core/Audit/AuditContext.php` |
| `AuditOrigin` | Process-scoped provenance (`cli`) stamped on rows that did not come from a web request. | `src/Core/Audit/AuditOrigin.php` |
| `AuditLogApiHandler` | Queryable, RBAC-protected read API. | `src/Api/AuditLogApiHandler.php` |
| `audit:read` permission | Gates the read API. | `src/Core/RBAC/CorePermissions.php` |

## Schema

```sql
CREATE TABLE audit_log (
    id            SERIAL PRIMARY KEY,
    tenant_id     INTEGER NOT NULL,        -- no foreign key since migration 347: the trail outlives its workspace
    actor_user_id INTEGER NULL,            -- nullable: failed logins / system actions
    action        VARCHAR(100) NOT NULL,   -- stable key, e.g. auth.login.success
    target_type   VARCHAR(100) NULL,       -- affected entity type (role/user/tenant/ou)
    target_id     INTEGER NULL,            -- affected entity id (null for logins)
    metadata      JSONB NOT NULL DEFAULT '{}'::jsonb,
    ip_address    VARCHAR(45) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_audit_log_tenant_created ON audit_log (tenant_id, created_at DESC, id DESC);
CREATE INDEX idx_audit_log_tenant_action  ON audit_log (tenant_id, action);
```

Notes:

- `tenant_id` is a plain column. Until migration 347 (WHIT-1339) it cascaded with the tenant, so deleting a workspace deleted its history, including who deleted it. Workspace ids are never reused, so a deleted workspace's rows stay its own. The **system tenant (id 0)** owns cross-tenant/system records (e.g. a failed login with no resolved tenant).
- **The database refuses UPDATE and DELETE** on `audit_log` (and TRUNCATE on PostgreSQL), on both engines (migration 348). There is no retention purge; one would have to be a migration that replaces the triggers with a sanctioned archive path, once a retention period is decided.
- `actor_user_id` is **nullable and intentionally not a foreign key** — a failed login has no authenticated user, and an audit record must survive deletion of the user it refers to (deleting the evidence with the subject would defeat the trail).
- `metadata` carries action-specific context and **never** stores secrets or PII: the writer drops any key whose name suggests a password/hash/secret/token/code before persisting.
- The composite `(tenant_id, created_at DESC, id DESC)` index backs the primary access pattern — a tenant's newest-first listing.

## AuditLogger — the single writer

`AuditLogger` (`src/Core/Audit/AuditLogger.php`) is **process-scoped infrastructure** (one instance shared across the requests a FrankenPHP worker serves). It is the only writer to `audit_log`; handlers do not insert audit rows directly. Two paths feed it:

1. **Hook subscription** — `AuditLogger::subscribe($hookManager)` listens (at priority 50, after the default listeners) to the post-action lifecycle hooks the CRUD handlers already fire and turns each into a row:

   | Hook | Audit action | Target |
   | --- | --- | --- |
   | `role.created` / `role.updated` / `role.deleted` | same | `role` |
   | `user.created` / `user.updated` / `user.deleted` | same | `user` |
   | `tenant.created` / `tenant.updated` / `tenant.deleted` | same | `tenant` |
   | `ou.created` / `ou.updated` / `ou.deleted` | same | `ou` |
   | `ou.role_assigned` / `ou.role_removed` | same | `ou` (role id in metadata) |

   The listeners always return the data unchanged, so the hook filter chain is never disturbed.

2. **Explicit `record()` calls** — the auth/2FA endpoints do not fire hooks, so `AuthHandler` and `TwoFactorHandler` call `record()` directly for: `auth.login.success`, `auth.login.failure`, `auth.login.2fa_required`, `auth.2fa.verify_success`, `auth.2fa.verify_failure`, `auth.2fa.enabled`, `auth.2fa.disabled`.

3. **Plugin declarations** — `AuditLogger::subscribeFromSource()`, driven by the plugin loader from a plugin's [`PluginEventsInterface`](../../sdk/src/PluginEventsInterface.php) declaration (SDK 1.29). The map in (1) is core's and hardcoded, so a plugin's own domain events reached the trail never; its only alternatives were a second writer on this table or a private activity log nobody reads.

`record()` is **fail-soft**: a write error is logged via PSR-3 and swallowed so auditing can never break the action it is recording.

### Plugin-declared events

A plugin declares **bare** event names; the host stamps the declaring plugin's slug onto **both** the action and the target type, from the plugin name the loader supplies rather than anything the plugin returns:

```php
public function getAuditedEvents(): array
{
    return ['task.completed' => ['targetType' => 'task', 'idKey' => 'task_id']];
}
```

→ action `acme:task.completed`, target type `acme:task`, `target_id` from the payload's `task_id`.

Consequences an operator can rely on:

- **No plugin can forge or shadow a core action.** A declaration can never produce the bare `user.deleted` core writes; a declared name containing `:` is refused outright, since that would be a plugin writing its own prefix.
- **Every row is attributable to one plugin.** The host listens on the *namespaced* event name, so the plugin dispatches `Events::forPlugin($this->getName(), 'task.completed')`. Listening on the bare name would credit every plugin declaring `task.completed` whenever any one of them dispatched, and a trail recording an event that did not happen is worse than one recording nothing.
- **Plugin rows go through the same writer.** Same tenant resolution (payload `tenant_id` → hook context → system tenant), same secret/PII filter, same fail-soft write. There is still exactly one writer on this table.
- **A bad declaration is contained.** A declaration that throws or is malformed costs that plugin its subscriptions — whole-declaration, never half — and costs core's auditing and every other plugin's nothing.
- **Disabling a plugin stops auditing it.** The subscriptions are registered with the plugin's other hooks, so `disablePlugin()` removes them and re-enabling restores them.

Filtering the trail on a plugin is therefore a prefix match: everything `acme:` is that plugin's, and nothing else can appear under it. See [Plugin-Development.md](./Plugin-Development.md) Step 11 for the plugin-author view.

### Actor & IP resolution

The actor id and client IP are request-specific, but the logger subscribes to hooks deep inside handlers and has no access to the `Request`. `AuditContext` (`src/Core/Audit/AuditContext.php`) bridges this: `EnforceTenantIsolation` (which already decodes the JWT first) sets the actor/IP once per request, and the logger reads them when it writes. Like `TenantContext`, this is the sanctioned exception to the "no request state in statics" rule on persistent workers and is **reset between requests** (by the HTTP kernel's reflective reset and explicitly in the worker loop's `finally`). The auth path passes the actor/IP explicitly to `record()` because it knows the user before the request context is populated (login is a public route).

### Origin: telling a shell command apart from a web request (#844)

Both entry points audit core CRUD: `public/index.php` and the CLI kernel (`BaseCommand::setupKernel()`) each subscribe the writer to the same hooks. A CLI invocation has no authenticated principal, though, so the row it writes has to answer "who" honestly:

- **`actor_user_id` is never invented.** Nothing authenticated, so the column is `NULL`. A synthetic "system user" id would read exactly like a real account to anyone querying the trail later, and nothing could separate the two after the fact.
- **The row records its provenance instead.** A logger built for a non-web entry point is given an `AuditOrigin`, and every row it writes carries `"_origin": "cli"` plus `"_origin_command": "tenant"` in its metadata. Two flat keys rather than a nested object, because both readers want scalars: the admin screen joins the details cell as `key: value` pairs, and a future JSONB index wants `metadata->>'_origin'`. Only the command WORD is stored, never its arguments: a command line routinely carries secrets (`--admin-password=…`) and the trail is readable by any tenant admin with `audit:read`.
- **The stamp cannot be forged.** It is applied after the caller's metadata is sanitised and assigned rather than merged, so a hook payload — or a plugin's declared event, which travels the same path — cannot overwrite where a row came from.

An empty actor column therefore has two readings, and they are distinguished by data rather than guesswork:

| Row | `actor_user_id` | `ip_address` | `metadata._origin` |
| --- | --- | --- | --- |
| A person over HTTP | profile id | client IP | absent |
| A pre-auth HTTP action (failed login) | `NULL` | client IP | absent |
| An operator's shell command | `NULL` | `NULL` | `"cli"` (+ `_origin_command`) |

### A platform administrator in somebody's workspace

A row about a workspace written by somebody acting from the System workspace carries `"_platform_admin": true` (WHIT-2127). The writer sets it, from the request's own workspace and actor; a payload that brings the key loses it. The screen, the downloads and the API's `actor.name` then read "Sara Example (platform administrator)".

The row stands in the workspace it is about. `role.updated` and `role.deleted` name the role's owner in `tenant_id`; for a role shared by all workspaces they carry `used_in_workspaces`, and each of those gets the row beside the System workspace's own (the list itself is never stored). What is done to a person's account (`AuditLogger::recordAboutPerson()`) is in every workspace they are active staff in, never where they are only a customer.

It does not record looking, and rows from before stay as they were.

Web rows are unchanged — the absence of `_origin` is what "this came from an HTTP request" means, and it is also what every row written before #844 means. If the CLI ever authenticates a real operator (an `--as` flag, a dedicated CLI service principal), `AuditContext` will carry them and the row records **both** the actor and the origin; the origin describes the process, never the person.

**Out of scope, deliberately:** `seed` and `migrate` build no kernel and dispatch no hooks, so a bootstrap writes no audit rows. Fixture data is not activity, and hundreds of actor-less `user.created` rows on day one would bury the first genuine administrator action.

## Query API

`GET /api/audit-logs` (`src/Api/AuditLogApiHandler.php`) is the read endpoint:

- **RBAC**: gated on `audit:read` at the route boundary (`RbacMiddleware`) and re-checked in the handler as defence in depth.
- **Tenant scoping**: every query is scoped to the caller's tenant. The **system tenant (id 0)** sees entries across all tenants; every other tenant sees only its own. An unresolved tenant context fails closed (403).
- **Filters** (query params): `action`, `actor` (actor_user_id), `target_type`, `from`/`to` (inclusive `created_at` bounds), `page`, `per_page` (default 25, max 100).
- **Ordering**: newest first (`created_at DESC, id DESC`).
- **Response**: `{ data: [...], pagination: { page, perPage, total, totalPages } }`.
- **A connected AI app** (a call over MCP) reads that something was done, when and by whom, on every one of these reads, its person's own activity included. `metadata` then has at most `tool`, `outcome`, `_origin` and `_platform_admin`, `ipAddress` is null, and a record is named only when core can look it up. A private person, and the connection they named, has no name (WHIT-1844). Web screens and API keys read the rows whole. A plugin's own entries, read while it runs for an AI app, have no `metadata` (WHIT-1849).

See the OpenAPI spec (`public/openapi.json`) for the full request/response contract.

## Hash chain (tamper evidence)

Migration 348 adds `audit_log_seals` (one seal per row: the previous seal's hash and this row's hash, version 1 covering a fixed column list) and `audit_log_chain` (where sealing got to). Both refuse UPDATE and DELETE except the one-row head.

- `core.audit.seal` (queued every five minutes by `schedule:run`) seals rows older than five minutes, in id order, a few batches per run, and logs the head: `[audit] chain head audit_id=… seals=… hash=…`. Keep those lines off the host: they are what shows a rewrite by someone who could also rewrite the database.
- `whity-cli audit:seal [--settle=<seconds>]` does the same now.
- `whity-cli audit:verify` recomputes the chain from the first seal. Exit 1 names the first row that was changed or removed. Rows below the head with no seal (a transaction that committed after sealing passed its id) are reported, not hidden.

Sealing is after the fact, not at insert, so audit writes never wait on one install-wide lock. On an existing install the first runs seal the backlog a batch at a time; the migration itself reads no audit row.

## Admin UI

`web/app/(protected)/admin/audit-logs` lists entries with the filters and pagination, matching the other admin pages' loading/empty/error states and design tokens. A sidebar entry (`Audit Logs`, registered via the `navigation.register` hook in `public/index.php`) links to it.

## Summary

- `audit_log` is an append-only, tenant-scoped trail: the database refuses UPDATE and DELETE, rows outlive their workspace, a hash chain shows tampering (`whity-cli audit:verify`), `actor_user_id` is nullable, `metadata` is secret/PII-free.
- `AuditLogger` is the single writer: it subscribes to the core CRUD hooks, is called explicitly by the auth/2FA endpoints, and subscribes to the events plugins declare; it is fail-soft and worker-safe.
- Plugin-declared events are namespaced under the declaring plugin (action `acme:task.completed`, target type `acme:task`) from the name the loader supplies, so no plugin can forge a core action or another plugin's.
- `AuditContext` carries the per-request actor/IP and is reset between requests.
- Rows written outside a web request carry an `AuditOrigin` (`metadata._origin`) instead of an invented actor, so an empty `actor_user_id` is readable rather than ambiguous. `seed`/`migrate` write nothing.
- `GET /api/audit-logs` is gated on `audit:read`, tenant-scoped (system tenant 0 sees all), filterable and paginated.
