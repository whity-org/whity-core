# API keys

How another program, such as a website or an accounting system, calls Whity's API (WHIT-1497, design section 46 §3). Reporting tools use feed keys instead: Settings › Connect a tool.

Related: [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [TENANT_ISOLATION](TENANT_ISOLATION.md) · [Headless](Headless.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md)

## Make a key

Settings › Connections › New key. The key is shown once; only its hash is stored.

| Kind | Acts as | Stops when |
| --- | --- | --- |
| Personal | the person who made it | they leave, are suspended, or lose `api_keys:use` |
| Service account | an account with a role of its own, which cannot sign in, is on no people list and takes no seat | it is revoked or expires |

`api_keys:use` makes personal keys. `api_keys:manage` adds service accounts, keys that never expire, and everyone else's keys. Roles that hold `settings:write` (Owner and Admin) get both. Nobody can give a service account a role with permissions they do not hold.

## Call the API

Send the key as a bearer token, over HTTPS:

```bash
curl -H "Authorization: Bearer wak_…" https://your-workspace.example/api/v1/connections/this-key
```

`this-key` answers with the workspace, the key's scopes, and what it can do at this moment (`can_now`). A key belongs to one workspace, so no other header is needed. Never put a key in the address: such a call is refused, because addresses end up in logs.

## What a key can reach

A key has one or more areas, each with `read` or `write` (read and write):

| Area | Addresses under `/api/v1` |
| --- | --- |
| `contacts` | `/contacts` |
| `sales` | `/crm`, `/sales`, `/proposals` |
| `money` | `/accounting` |
| `stock` | `/inventory` |
| `calendar` | `/calendar` |
| `documents` | `/documents`, `/document-…` |

A scope narrows and never adds: each call also needs the permission of the key's person or role, read at that moment. Everything else is out of reach of every key, including sign-in and security, members and roles, keys, billing, settings and the operator's pages. So are a person's own acts inside an area: signing and stamping a document, deciding on its route, inviting a contact to sign in. The list is in `src/Core/ApiKeys/ApiKeyScopes.php`; a new route is out of reach until an area there covers it.

Private roles don't change what a key reads. An administrator makes a key on purpose, for a program they chose, so it gets the same lists a person gets. [Private roles](PERMISSION_SYSTEM.md#private-roles-whit-1735) are about connected AI apps.

## Repeat a call safely

A `POST` with an `Idempotency-Key` header (1 to 255 letters, digits or symbols, such as a UUID) runs at most once in 24 hours for that API key. The same call again gets the first answer, with `Idempotency-Replayed: true`.

| Answer | Why |
| --- | --- |
| `409 idempotency_key_running` | the first call is still running; try again after `Retry-After` |
| `409 idempotency_answer_not_kept` | it ran, and its answer was over 1 MB or private (`Cache-Control: no-store`), so no copy was kept |
| `422 idempotency_key_reused` | the header was already used for another address or body |

A call refused with a 4xx, or with 503, frees its header value, so it can be tried again. A 500 does not, because what the call did is not known.

## Limits

120 calls a minute for a key and 600 a minute for all of a workspace's keys. Over that, `429` with `Retry-After`. Five wrong keys in a minute lock the caller's address out for 15 minutes.

Operators can change them with `RATE_LIMIT_API_KEY_LIMIT`, `RATE_LIMIT_API_KEY_WINDOW`, `RATE_LIMIT_API_WORKSPACE_LIMIT` and `RATE_LIMIT_API_WORKSPACE_WINDOW` (seconds). Calls also count on the workspace's `api.calls` meter.

## Refusals

Every refusal has a sentence in `error` and a code in `details.code`.

| Status and code | Meaning |
| --- | --- |
| `401 invalid_key` | unknown, expired or revoked |
| `403 key_owner_lost_access` | the person can no longer use API keys here |
| `403 scope_missing` | the key is not for this; `details.scope` and `details.needs` say what it lacks |
| `403 not_for_keys` | no key can reach this address |
| `403 https_required` | plain HTTP |
| `400 key_in_address` | revoke the key: it is in a log by now |

A `403` without a code is the person's or role's own missing permission.

## Audit

Making, changing and revoking a key are recorded, and so is a key's first call each day. A change made with a key names its person or service account, and says it came through an API key.
