# REST API reference

The map of Whity's REST API: how to call it, what each area of it covers, and where to read the details. Every operation, with its parameters, bodies and answers, is in the **[rendered API reference](https://docs.whity.dev/api/)**, built from `public/openapi.json` each time the docs site is built (WHIT-248).

Related: [API keys](API-Keys.md) · [Webhooks](Webhooks.md) · [Data feed](Data-Feed.md) · [Headless](Headless.md) · [OpenAPI schema generation](OpenAPI-Schema-Generation.md) · [API deprecation and lifecycle](API-Deprecation-Lifecycle.md) · [MCP server](MCP-Server.md)

## The two documents

| | Rendered at | What is in it |
| --- | --- | --- |
| `public/openapi.json` | [docs.whity.dev/api](https://docs.whity.dev/api/), and `/openapi.json` on every deployment | The published contract: every core operation in it was written down by hand, so it is safe to generate a typed client from. Plugin routes come after core's. |
| `/api/openapi.json` | any OpenAPI viewer, pointed at a running deployment | Every route that deployment serves, including core routes nobody has documented yet (marked `x-whity-undocumented`) and the plugins installed there. |

Some core routes are deliberately left out of the published document. The data feed describes itself in OData's own `$metadata`. The pages that make API keys and feed keys are left out because a declared route becomes an agent (MCP) tool, and agents never make or see keys. They are described on this page instead, and in [API keys](API-Keys.md) and [Data feed](Data-Feed.md). The full list, each with its reason, is `KNOWN_UNDOCUMENTED` in `tests/OpenAPI/RouteCatalogueCompletenessTest.php`.

## Calling the API

### Address and version

Everything is under `https://<your Whity address>/api/v1/`; the version is part of the address. A route that is going away answers with `Deprecation: true` and a `Sunset` date for at least six months first ([API deprecation and lifecycle](API-Deprecation-Lifecycle.md)).

### Signing in

| Who is calling | Credential | Sent as | Read more |
| --- | --- | --- | --- |
| Whity's own web app, or a frontend on the same site | session cookies | cookies, plus `X-Requested-With: XMLHttpRequest` on every change | [Headless](Headless.md) |
| A mobile app or a frontend on another site | a 15-minute access token and a refresh token, from `POST /api/v1/login` with `X-Auth-Mode: token` | `Authorization: Bearer eyJ…` | [Headless](Headless.md) |
| Another program: a website, an accounting system, a script | an API key, `wak_…` | `Authorization: Bearer wak_…` | [API keys](API-Keys.md) |
| A reporting tool: Power BI, Excel, Tableau | a feed key, `wfk_…`, on `/odata/v1` only | HTTP Basic, user name `key` | [Data feed](Data-Feed.md) |
| An AI agent | an MCP token | on `/mcp`, not on these addresses | [MCP server](MCP-Server.md) |

A credential belongs to one workspace, and every answer is about that workspace only. A person who belongs to several workspaces signs in to one at a time (`POST /api/v1/auth/switch-tenant`). Never put a key or token in the address: such a call is refused, because addresses end up in logs.

### Bodies and answers

- Send and receive JSON (`Content-Type: application/json`). File uploads are `multipart/form-data`; the reference says which.
- A record comes back in `data`, a list in `data` with paging or totals in `meta`.
- Times are ISO 8601. Money is in normal units with the currency's own decimals (never minor units), next to its currency.
- New fields can be added to an answer at any time. Ignore what you don't know.

### Refusals

A refusal has a sentence in `error` that can be shown to a person, and, where a program needs to tell cases apart, a code in `details.code`:

```json
{ "error": "This key is not for contacts.", "details": { "code": "scope_missing", "scope": "contacts", "needs": "write" } }
```

| Status | Means |
| --- | --- |
| `400` | The request is malformed. |
| `401` | No credential, or one that has expired or been revoked. |
| `403` | The credential works, but its person, role or key may not do this. |
| `404` | No such record in this workspace. A record in another workspace is also `404`. |
| `409` | Not possible in the record's present state. |
| `422` | A value doesn't look right; `details.field` names it. |
| `429` | Too many calls; wait for `Retry-After` seconds. |

### Limits and repeating a call

API keys get 120 calls a minute each and 600 a minute for all of a workspace's keys. A `POST` with an `Idempotency-Key` header runs at most once in 24 hours for that key, and the same call again gets the first answer. Both are described in [API keys](API-Keys.md).

## What the API covers

Each area is a tag in the [rendered reference](https://docs.whity.dev/api/). The counts are operations in `public/openapi.json` for 0.2.33.

### Work with customers

| Area | Addresses under `/api/v1` | Operations |
| --- | --- | --- |
| [contacts](https://docs.whity.dev/api/#/contacts) | `/contacts` | 16 |
| [custom-fields](https://docs.whity.dev/api/#/custom-fields) | `/custom-fields` | 6 |
| [crm](https://docs.whity.dev/api/#/crm): leads, deals, pipelines | `/crm` | 46 |
| [sales](https://docs.whity.dev/api/#/sales): quotes and orders | `/sales` | 18 |
| [proposals](https://docs.whity.dev/api/#/proposals) | `/proposals` | 71 |
| [catalogue](https://docs.whity.dev/api/#/catalogue): services, products, opening hours | `/catalogue`, `/opening-hours` | 30 |
| [calendar](https://docs.whity.dev/api/#/calendar): bookings, staff calendars, public booking | `/calendar` | 113 |
| [loyalty](https://docs.whity.dev/api/#/loyalty) | `/loyalty` | 17 |
| [customer-area](https://docs.whity.dev/api/#/customer-area): what a customer sees when signed in | `/customer-area` | 30 |
| [messages](https://docs.whity.dev/api/#/messages) | `/messages` | 21 |

### Money and stock

| Area | Addresses under `/api/v1` | Operations |
| --- | --- | --- |
| [accounting](https://docs.whity.dev/api/#/accounting): invoices, bills, payments, ledger, reports | `/accounting` | 83 |
| [inventory](https://docs.whity.dev/api/#/inventory): items, stock, purchase orders | `/inventory` | 65 |
| [payments](https://docs.whity.dev/api/#/payments): taking payments | `/payments` | 12 |
| [time-log](https://docs.whity.dev/api/#/time-log) | `/time` | 12 |
| [reports](https://docs.whity.dev/api/#/reports) | `/reports` | 4 |

### Documents, forms and meetings

| Area | Addresses under `/api/v1` | Operations |
| --- | --- | --- |
| [documents](https://docs.whity.dev/api/#/documents): templates, themes, issuing, routing, signing | `/documents`, `/document-…` | 119 |
| [document-route-templates](https://docs.whity.dev/api/#/document-route-templates) | `/document-route-templates` | 6 |
| [forms](https://docs.whity.dev/api/#/forms) | `/forms`, `/form-submissions` | 48 |
| [convening](https://docs.whity.dev/api/#/convening): meetings, bodies, agendas | `/meetings`, `/convening-bodies`, `/agenda-items` | 26 |
| [tasks](https://docs.whity.dev/api/#/tasks) | `/tasks` | 11 |
| [chat](https://docs.whity.dev/api/#/chat) | `/chat` | 79 |

### People and the organisation

| Area | Addresses under `/api/v1` | Operations |
| --- | --- | --- |
| [users](https://docs.whity.dev/api/#/users) | `/users` | 14 |
| [invitations](https://docs.whity.dev/api/#/invitations) | `/invitations`, `/team-invitations` | 9 |
| [roles](https://docs.whity.dev/api/#/roles) and [rbac](https://docs.whity.dev/api/#/rbac) | `/roles`, `/permissions`, `/resource-role-grants` | 14 |
| [user-groups](https://docs.whity.dev/api/#/user-groups) | `/user-groups`, `/group-rules` | 9 |
| [ous](https://docs.whity.dev/api/#/ous): branches and departments | `/ous`, `/ou-types` | 15 |
| [relations](https://docs.whity.dev/api/#/relations) | `/persons`, `/relations` | 11 |
| [delegations](https://docs.whity.dev/api/#/delegations) | `/delegations`, `/away-periods` | 5 |
| [time-windows](https://docs.whity.dev/api/#/time-windows) | `/time-windows` | 12 |
| [taxonomy](https://docs.whity.dev/api/#/taxonomy): tags | `/tags`, `/tag-groups` | 14 |
| [me](https://docs.whity.dev/api/#/me), [home](https://docs.whity.dev/api/#/home), [inbox](https://docs.whity.dev/api/#/inbox), [notifications](https://docs.whity.dev/api/#/notifications) | `/me` | 54 |
| [search](https://docs.whity.dev/api/#/search) | `/search` | 2 |

### Signing in and the workspace

| Area | Addresses under `/api/v1` | Operations |
| --- | --- | --- |
| [auth](https://docs.whity.dev/api/#/auth), [sso](https://docs.whity.dev/api/#/sso), [security](https://docs.whity.dev/api/#/security) | `/auth`, `/2fa-…`, `/identity-providers` | 47 |
| [signup](https://docs.whity.dev/api/#/signup) | `/signup` | 9 |
| [tenants](https://docs.whity.dev/api/#/tenants): the workspace | `/workspace`, `/tenants` | 17 |
| [settings](https://docs.whity.dev/api/#/settings), [languages](https://docs.whity.dev/api/#/languages), [branding](https://docs.whity.dev/api/#/branding), [theme](https://docs.whity.dev/api/#/theme) | `/settings`, `/translations`, `/branding`, `/themes` | 48 |
| [email-domains](https://docs.whity.dev/api/#/email-domains), [storage](https://docs.whity.dev/api/#/storage) | `/email-domains`, `/storage-config` | 8 |
| [audit-logs](https://docs.whity.dev/api/#/audit-logs) | `/audit-logs` | 3 |
| [billing](https://docs.whity.dev/api/#/billing), [plans](https://docs.whity.dev/api/#/plans), [subscription](https://docs.whity.dev/api/#/subscription), [licensing](https://docs.whity.dev/api/#/licensing) | `/billing`, `/plans`, `/subscription`, `/licensing` | 58 |
| [platform-ops](https://docs.whity.dev/api/#/platform-ops): plugins, operator pages | `/plugins`, `/workspace-plugins` | 71 |
| [marketplace](https://docs.whity.dev/api/#/marketplace) | `/platform` | 35 |
| [agents](https://docs.whity.dev/api/#/agents) | `/agents`, `/agent-activity` | 10 |

Addresses under `/api/v1/public/` answer without signing in: public booking pages, forms, quotes a customer accepts, and the like. Each one says so in the reference.

## Connecting other systems

Settings › Connections and Settings › Connect a tool hold the three ways another system works with a workspace. They are free in every workspace.

### API keys: another program calls Whity

The calls a program makes with its key are the ordinary addresses above, within the areas the key is for. Managing keys is done by a person, signed in, and needs `api_keys:use` (their own keys) or `api_keys:manage` (service accounts, keys that never expire, and everyone's keys):

| Call | Does |
| --- | --- |
| `GET /api/v1/connections` | What this person may make: areas and their level, expiries, and for a manager the roles and service accounts. |
| `GET /api/v1/connections/keys` | The keys: a person's own, or all of them for a manager. Never the secret. |
| `POST /api/v1/connections/keys` | Make a key. Body: `name`, `kind` (`personal` or `service`), `scopes` (`{"contacts": "read", "sales": "write"}`), `expiry` (`90d`, `1y` or `never`), and for a service key `service_account` (`{"id": 4}`, or `{"name": "Website", "role_id": 9}`). The answer has `secret`, shown this once. |
| `GET /api/v1/connections/keys/{id}` | A key, with its calls per day for 30 days. |
| `PATCH /api/v1/connections/keys/{id}` | Rename it, or change a service account's `role_id`. |
| `POST /api/v1/connections/keys/{id}/revoke` | Stop it at once. |
| `GET /api/v1/connections/this-key` | Called **with** the key: its workspace, its areas, and what it can do right now (`can_now`). The first call a program makes. |

Areas, limits, `Idempotency-Key` and every refusal code: [API keys](API-Keys.md).

### Webhooks: Whity tells another program

Twelve operations under `/api/v1/connections/webhooks`, all in the [webhooks tag](https://docs.whity.dev/api/#/webhooks) of the rendered reference, need `webhooks:manage`:

| Call | Does |
| --- | --- |
| `GET /api/v1/connections/webhooks` | The webhooks. |
| `GET /api/v1/connections/webhooks/events` | Every event, with the JSON Schema of its body and an example. |
| `POST /api/v1/connections/webhooks` | Make one: `name`, `url` (https, public), `events`, `full_record`. The answer has `secret` (`whsec_…`), shown this once. |
| `GET`, `PATCH`, `DELETE /api/v1/connections/webhooks/{id}` | Read, change or delete one. |
| `GET /api/v1/connections/webhooks/{id}/deliveries` | What was sent in the last 30 days, with every attempt. |
| `POST /api/v1/connections/webhooks/{id}/test` | Send a `webhook.test` now. |
| `POST /api/v1/connections/webhooks/{id}/deliveries/{delivery}/send` | Send a delivery again now. |
| `POST /api/v1/connections/webhooks/{id}/secret` | Replace the secret; the old one also signs for 3 days. |
| `POST /api/v1/connections/webhooks/{id}/pause`, `/resume` | Stop and start sending. |

What a delivery looks like, how to check its signature (Standard Webhooks) and how retries work: [Webhooks](Webhooks.md).

### The data feed: a reporting tool reads Whity

Read-only OData v4 at `https://<your Whity address>/odata/v1/`, with a feed key. Power BI, Excel and Tableau connect to it as an "OData feed" with nothing to install.

| Call | Does |
| --- | --- |
| `GET /odata/v1/` | The datasets this key may read. |
| `GET /odata/v1/$metadata` | Their columns, types, keys and labels (CSDL). |
| `GET /odata/v1/{Dataset}` | Rows, 5,000 a page, with `$select`, `$filter`, `$orderby`, `$top`, `$count`. |
| `GET /odata/v1/{Dataset}/$count` | How many rows. |

Feed keys are made by a person with `feed:use`:

| Call | Does |
| --- | --- |
| `GET /api/v1/feed` | The feed's address, whether it is on, the datasets this person may read, and the expiries they may choose. |
| `PUT /api/v1/feed/settings` | `{"enabled": false}` stops every key at once (owners and admins). |
| `GET`, `POST /api/v1/feed/keys` | List or make keys. Body: `name`, `datasets` (`"*"` or a list), `expiry`. The answer has the key, shown this once. A workspace has at most 25 active. |
| `GET`, `PATCH /api/v1/feed/keys/{id}` | Read one with its use per day, or rename it. |
| `POST /api/v1/feed/keys/{id}/revoke` | Stop it at once. |

Datasets, filters, paging, incremental refresh and limits: [Data feed](Data-Feed.md).

## Generating a client

The TypeScript client in `packages/api-client` is generated from `public/openapi.json`. For another language, point any OpenAPI 3.0 generator at `https://docs.whity.dev/api/openapi.json` or at `/openapi.json` on your own deployment, which matches the version it runs.
