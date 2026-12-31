# MCP Client Connection Guide

How to connect an AI client to the Whity Core MCP endpoint.

Related: [MCP-Server](MCP-Server.md) · [MCP-Operator-Runbook](MCP-Operator-Runbook.md).

---

## Connect an AI app (recommended)

Most people should never need the rest of this page. In the admin, open **AI principals** and choose **Connect an AI app**. You need `mcp:tokens:manage`, as for issuing a token any other way.

1. **Which app?** Pick yours from the gallery: Claude Code, Cursor, VS Code, Windsurf, Codex CLI, Gemini CLI, n8n, or *Another app* for anything that speaks MCP over HTTP. *Gemini* connects by signing in, with no key: see [Gemini](#gemini). Claude and ChatGPT also connect only by signing in; the guided steps for them are still to come, so they show as *Coming soon*.
2. **What may it do?** Choose one:
   - *Everything I can do* issues the three capabilities.
   - *Read only* adds every `:read` permission.
   - *Choose areas* gives *No access*, *View* or *View and change* per resource. *View and change* issues `resource:*`.

   Under the choice is the list of actions an app with that scope would get. It is computed by the same filter `tools/list` applies, so it is exact for you. *Choose areas* with nothing selected is refused: a scope with no permission entry is not narrowed at all, so it would quietly mean everything.
3. **Connect.** You get the setup for that exact app, easiest first:
   - a one-click install link where the app has one;
   - the command to paste;
   - the settings file and where it lives.

   The token appears once, inside this setup. It is never shown again.
4. **Test.** The page waits until the app first reaches the server and then says **Connected**. That happens on the first call that passes authentication, the MCP switches and the rate limit. If nothing happens after a minute, it suggests what to check.

Before any of this, the wizard checks `GET /api/mcp/connect`. If MCP is off for the server (`MCP_ENABLED`) or for your organization (**Settings → Integrations**), it says which in plain words and won't issue a token that can't work yet.

To **renew** one of your own connections before it expires, choose **Renew** on its row. Pick the app again to get the new setup; the access stays the same. The old token keeps working until the new one first connects, and is revoked then. Renew is offered only on your own connections, because a new token is always issued to the person asking. Renewing a colleague's connection would silently move their app onto your account.

The connections table shows **Last used** for every token. A call refreshes it at most once a minute.

### Gemini

Gemini signs in (OAuth) instead of using a token, so it needs `MCP_OAUTH_ISSUER` to be set on the server. Without it, the app shows as *Sign-in is not set up on this server*.

1. In **Connected AI apps**, choose **Connect an AI app**, then **Gemini**. The link `/admin/ai-principals?connect=gemini` opens this directly.
2. **On a computer**, choose **Copy the address and open Gemini**. It copies the `/mcp` address and opens `https://gemini.google.com/apps`, the page Google's help links as the Connected Apps settings. Google documents no link that fills in the address, and none that opens the Gemini phone app on that screen: the phone app has no place to add a custom app, so on a phone the link only opens the app.
3. If the page does not open on its own: at the bottom, *Settings*, then *Connected Apps* (or *Personal Intelligence*, then *Connected Apps*). Under *Custom apps*, choose *Add a custom app*, paste the address and choose *Next*.
4. Sign in with Whity ID. With more than one workspace, the consent screen offers **All my workspaces** (first, and preselected), or any of them that you tick. Either way Gemini works as the person who signed in, and can do only what they can.
5. The Whity page then says *Gemini is connected to Olive Grove*, or *Gemini is connected to all your workspaces*. From then on it also works in the Gemini app on the phone: type `@` and pick Whity.

Google's own rules ([help page](https://support.google.com/gemini/answer/17209137), checked 6 December 2026): a personal Google account (not work or school), 18 or over, in the United States; Gemini in English; *History* on. Custom apps are added **only in the Gemini web app** at gemini.google.com; once added they work in the web app and the phone app. If the server does not support dynamic client registration Gemini asks for credentials under *Advanced features*; Whity ID supports it, so nothing goes there.

The page learns of the connection from the app's first handshake, counted for an hour per person and app, per workspace or once for all of them (`GET /api/mcp/connect/sign-ins/{app}` answers `workspaces` and `all`). A signed-in connection has no token here, so it isn't in the connections table: disconnect it in Gemini, or in the Whity ID account.

### One connection, all workspaces

Owner decision, 6 December 2026. An app that signs in (Gemini, or any MCP client using `MCP_OAUTH_ISSUER`) gets a token for one workspace (`tenant_id`) or for all of the person's workspaces (no `tenant_id`, chosen as *All my workspaces* on the consent screen).

- A token with `tenant_id`, or a token for someone with one workspace, gets no extra tools and no extra text. Its tool results carry `_meta["whity/workspace"]` too, so an app can tell which workspace its connection is for.
- A token without `tenant_id`, for someone with several, covers all of them. The app gets two more tools, **`list_workspaces`** and **`choose_workspace`** (by id, `@handle` or name), on every tool list (`/mcp`, `?tools=full`, `?tools=discover`).
- A token may also name **some** of them, in `whity_workspaces` (a list of ids), when the person ticked several but not all. It works like a token for all, with only those listed and chosen; one the person has left is dropped, and when none is left the token is refused, never widened. A list that cannot be read is refused too. The list wins over `tenant_id`; the sign-in server sends `tenant_id` with one of them as well, so a Whity from before this stays in that one.
- Until the person chooses, every other tool answers with the list of workspaces and asks for a choice, and resources are not read. Nothing is done in a workspace nobody picked.
- The choice is remembered per person and app (the token's `client_id`), in `mcp_workspace_choices`, so the next conversation starts where the last one ended.
- Every tool result then ends with `Workspace: Olive Grove (@olive-grove)` and carries `_meta["whity/workspace"]` (`id`, `name`, `handle`).
- An app may name the workspace a request is for, in the request's own `_meta["whity/workspace"]` (`{"id": 7}`), on `tools/call` and `resources/read`. If the connection would act in another one, the request is refused before anything runs, and the refusal is in the audit log of the workspace it would have acted in (`mcp.workspace.refused`). Whity Desktop does this on every call. Without it, nothing changes.
- **The choice is shared.** Everyone who uses the same sign-in from the same app shares it: choosing another workspace in one conversation moves all the others. So every call can name its own `workspace` (id, `@handle` or name): that one call works there, after the same checks as if it were chosen (membership, the AI switch, an app whose access was removed, limits), and the choice stays as it was. A workspace this connection can't work in is refused, in the same words whether or not it exists, and is in the audit log. An answer names the workspace it used.
  - **Where the name goes:** beside `operationId` for `call_operation`; among the arguments for every other tool. An operation with a `workspace` argument of its own (such as a cash payment) keeps it, and is told with `in_workspace` when it is called directly.
  - **A change must name one** when the connection covers several workspaces. Without it nothing runs, and the answer lists the workspaces by name and id and says how to send the same call again. Reading without a name uses the chosen workspace. A request with `_meta["whity/workspace"]` has already named one. A connection to one workspace works as before.
  - **A proposal belongs to its workspace.** Its card, its answer and `get_proposal` name that workspace, and only there can it be read, approved or declined. The same change for another workspace is a new request, also with the same idempotency key.
- The membership is checked on **every call**. Suspended or removed from the chosen workspace, the app must choose again; it never falls back to an older choice. Workspaces with MCP turned off are not offered. The system workspace (0) is never offered and cannot be chosen.
- A workspace agent's own address (`/mcp/agents/<slug>`) still needs one workspace.

### Where the app connects

The wizard hands out `APP_URL` + `/mcp`.
- **Headless deployments:** `APP_URL` is the backend itself.
- **Deployments where the bundled admin serves the public origin:** the web tier forwards `/mcp` to the backend. It forwards the bearer and the body, never the browser's cookies.

If `APP_URL` is unset, the wizard warns and uses the address of the page instead.

### Search and call: use `/mcp`

The endpoint `https://your-whity-host/mcp` gives the app `init_session`, a few everyday tools, and `search_operations` and `call_operation`, which reach everything else on demand. It stays small however many plugins are installed, so this is the URL to use. See MCP-Server, *Search and call*.

| You want | Use |
|---|---|
| The recommended connection | `/mcp` |
| Every operation as its own tool (the list before WHIT-750) | `/mcp?tools=full` |
| Only the two search tools | `/mcp?tools=discover` |
| To limit what the app sees to some areas | `/mcp?toolsets=core.forms,acme.*` |
| A hard boundary, or a client that handles very few tools | A split, such as `/mcp/forms` |

`?toolsets=` only narrows the list. To limit what a token can actually call, issue it with `toolset:` entries in its scope:

```json
{"name": "forms-bot", "scope": ["tools:call", "toolset:core.forms", "toolset:acme.*"]}
```

`GET /api/mcp/splits` lists the splits you can reach, with their URLs. A split is served at `/mcp/<split>`, and what is outside it doesn't exist there.

### When a call answers with a proposal

If you connect as an agent rather than as yourself, a write may not run straight away. `tools/call` then returns a normal result whose JSON has a top-level `proposal`, with an `id` and `status: "waiting"`. Nothing has happened yet: tell the person it's waiting for them. `get_proposal {id}` says whether it was approved, declined or expired. Once approved, `result` says whether it is done, which operation it was and a `reference`: the proposal's number, and the record's when there is one. What the operation answered is for the person, in Approvals.

### When you need the person's choice

Ask with `ask_person` and go on with other work; it waits in the person's Whity Inbox and their phone tells them. Read the answer later with `read_answers`. No answer is never a yes, and an answer is never an approval. See [MCP server](MCP-Server.md).

### When a new tool is missing

An app keeps the list of tools it got when it connected, so after an update it may not show a new one yet. The assistant can use it all the same: `search_operations` finds Whity's own tools too, and `call_operation` runs them by name (`ask_person`, for example). On `?tools=guided`, call the tool by its own name.

To see it in the list, start a new session in the app. Reconnect only if that doesn't help. On `/mcp`, `?tools=guided` and `?tools=full`, Whity tells the app when the list has changed, but not every app listens.

### Per-app setup, and what is not yet confirmed

The setups come from `@whity/features/mcp`, so the desktop shell or your own frontend can offer the same ones. They were checked against each vendor's documentation on 2026-10-28.

| App | Setup | Notes |
|---|---|---|
| Claude Code | `claude mcp add --transport http <name> <url> --header "Authorization: Bearer <token>"`, or `.mcp.json` | |
| Cursor | Install link `cursor://anysphere.cursor-deeplink/mcp/install?name=…&config=<base64>`, or `~/.cursor/mcp.json` | The link is **unconfirmed** for a remote server with headers: Cursor documents it only for local servers. The file always works. |
| VS Code | Install link `vscode:mcp/install?<json>`, or `.vscode/mcp.json` (top-level key `servers`) | The link is **unconfirmed** for `type: http` with `headers`. |
| Windsurf | `mcp_config.json` with `serverUrl` | |
| Codex CLI | `~/.codex/config.toml`, `[mcp_servers.<name>]` with `http_headers` | `codex mcp add` documents only OAuth flags. |
| Gemini CLI | `gemini mcp add --transport http --header … <name> <url>`, or `~/.gemini/settings.json` with `httpUrl` | `url` there means SSE, which is the wrong transport. |
| n8n | MCP Client Tool: endpoint, *HTTP Streamable*, *Bearer Auth*, the token | The transport field is **unconfirmed** from n8n's own docs (they still describe SSE only). |
| Gemini | Sign-in, from `https://gemini.google.com/apps` on a computer | Not yet confirmed with a real account: Google allows custom apps only for US personal accounts, and only adds them in the web app. |
| Claude, ChatGPT | — | Sign-in (OAuth) only. Claude's static request headers are a limited beta; ChatGPT documents no static bearer. Tracked by WHIT-698. |

Where a link is unconfirmed, the wizard still offers it, but always shows the copy-paste setup underneath it.

### The API behind the wizard

Both endpoints require `mcp:tokens:manage`. Neither is in the OpenAPI catalogue, so neither is an MCP tool: an agent should not walk itself through credential setup.

```bash
# Where to connect, whether it can work yet, and the preset scopes.
curl -s https://your-whity-host/api/v1/mcp/connect -H "Authorization: Bearer <your-access-token>"
# → {"endpoint": "https://your-whity-host/mcp", "serverEnabled": true, "tenantEnabled": true,
#    "presets": {"everything": [...], "readOnly": [...]}, "areas": [{"area": "users", "permissions": [...]}]}

# The tools a token with this scope would offer you. Refused with 422 exactly where issuing would be.
curl -s -X POST https://your-whity-host/api/v1/mcp/connect/preview \
  -H "Authorization: Bearer <your-access-token>" -H "Content-Type: application/json" \
  -d '{"scope": ["tools:call", "users:read"]}'
# → {"tools": [{"name": "get_api_v1_users", "description": "List users"}, ...]}
```

`GET /api/mcp/tokens` returns `last_used_at` for each token: null until its first call.

---

## Endpoint

```
POST /mcp
```

The endpoint accepts JSON-RPC 2.0 messages: single request objects, notifications (no `id`), and batch arrays. Every call requires:

```
Content-Type: application/json
Authorization: Bearer <mcp-token>
```

Send `Accept: application/json, text/event-stream` as well. The MCP spec requires it,
and it is how the server delivers change notifications: when your cached tool, resource
or prompt list has gone stale, the POST response comes back as an event stream carrying
the `notifications/*/list_changed` frames ahead of your JSON-RPC response. Omit it and
you get plain JSON, but you will never be told your cached lists have moved.

`GET /mcp` returns **405**. This server offers no standing SSE stream — a held
connection would occupy one of eight FrankenPHP workers for its lifetime — so
notifications ride POST responses instead.

---

## Obtaining a bearer token

The wizard above does this for you. By hand: MCP tokens are long-lived (90 days) and are issued via the management API using a human-user access token (the cookie or Bearer token your browser session uses).

**Issue a token:**

```bash
curl -s -X POST https://your-whity-host/api/v1/mcp/tokens \
  -H "Authorization: Bearer <your-access-token>" \
  -H "Content-Type: application/json" \
  -d '{"name": "my-agent", "scope": ["tools:call"]}'
```

Response (`201 Created`):

```json
{
  "jti":        "01HXYZ...",
  "token":      "eyJ...",
  "name":       "my-agent",
  "scope":      ["tools:call"],
  "expires_at": "2026-09-01T00:00:00+00:00"
}
```

Store the `token` value. It is only returned once; it cannot be retrieved after issuance but can be revoked by `jti`.

`scope` must name at least one capability: `tools:call`, `resources:read` or `prompts:read`.
You may add permission names (`users:read`, or `users:*`) to restrict the token further. Scopes
never grant more than your own role allows. See the operator runbook's
[Choosing a scope](MCP-Operator-Runbook.md#choosing-a-scope).

**List active tokens:**

```bash
curl -s https://your-whity-host/api/v1/mcp/tokens \
  -H "Authorization: Bearer <your-access-token>"
```

**Revoke a token:**

```bash
curl -s -X DELETE https://your-whity-host/api/v1/mcp/tokens/<jti> \
  -H "Authorization: Bearer <your-access-token>"
```

---

## Protocol

The endpoint speaks every [MCP](https://modelcontextprotocol.io/) version from **2025-03-26** to **2026-07-28** over JSON-RPC 2.0. Legacy clients negotiate with `initialize`. A 2026-07-28 client sends its version in each request's `_meta` with the matching headers, and can call `server/discover` first. See MCP-Server, *Protocol*, for what each version adds.

### Available methods

| Method | Description |
| --- | --- |
| `initialize` | Legacy versions only: negotiate protocol version and capabilities |
| `server/discover` | Supported versions, capabilities and server identity (required by 2026-07-28) |
| `ping` | Legacy versions only: check server reachability (returns an empty result) |
| `tools/list` | List tools the caller is permitted to use |
| `tools/call` | Invoke a tool by name |
| `resources/list` | List static resources and resource templates |
| `resources/read` | Read a resource by URI |
| `prompts/list` | List available prompts |
| `prompts/get` | Retrieve a prompt by name |
| `notifications/cancelled` | Notify the server that a previous request is cancelled (notification, no response) |

### Request shape

```json
{
  "jsonrpc": "2.0",
  "id":      1,
  "method":  "<method>",
  "params":  { }
}
```

Omit `id` to send a notification (no response is returned).

### Response shape (success)

```json
{
  "jsonrpc": "2.0",
  "id":      1,
  "result":  { }
}
```

### Response shape (error)

```json
{
  "jsonrpc": "2.0",
  "id":      1,
  "error": {
    "code":    -32001,
    "message": "Unauthenticated"
  }
}
```

---

## Minimal curl walkthrough

The examples below show a complete interaction from `initialize` through `tools/list` to a `tools/call`.

### 1. Initialize

```bash
curl -s -X POST https://your-whity-host/mcp \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <mcp-token>" \
  -d '{
    "jsonrpc": "2.0",
    "id": 1,
    "method": "initialize",
    "params": {
      "protocolVersion": "2025-03-26",
      "capabilities": {},
      "clientInfo": { "name": "my-agent", "version": "1.0" }
    }
  }'
```

Response:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "result": {
    "protocolVersion": "2025-03-26",
    "capabilities": {
      "tools":     { "listChanged": true },
      "resources": { "subscribe": false, "listChanged": true },
      "prompts":   { "listChanged": true }
    },
    "serverInfo": { "name": "whity-core", "version": "1.0" }
  }
}
```

### 2. List tools

```bash
curl -s -X POST https://your-whity-host/mcp \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <mcp-token>" \
  -d '{"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}}'
```

Response (abbreviated):

```json
{
  "jsonrpc": "2.0",
  "id": 2,
  "result": {
    "tools": [
      {
        "name": "get_api_users",
        "description": "Get /api/users",
        "inputSchema": {
          "type": "object",
          "properties": {
            "page":     { "type": "integer", "description": "Page number" },
            "per_page": { "type": "integer", "description": "Items per page" }
          }
        }
      }
    ]
  }
}
```

### 3. Call a tool

```bash
curl -s -X POST https://your-whity-host/mcp \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <mcp-token>" \
  -d '{
    "jsonrpc": "2.0",
    "id": 3,
    "method": "tools/call",
    "params": {
      "name": "get_api_users",
      "arguments": { "page": 1, "per_page": 10 }
    }
  }'
```

Response:

```json
{
  "jsonrpc": "2.0",
  "id": 3,
  "result": {
    "isError": false,
    "content": [
      {
        "type": "text",
        "text": "{\"data\": [{\"id\": 1, \"email\": \"alice@example.com\"}], ...}"
      }
    ]
  }
}
```

When the underlying HTTP handler returns a 4xx or 5xx response, `isError` is `true` and `content[0].text` contains the handler's error body.

---

## Batch requests

Multiple calls can be combined into a single HTTP request as a JSON array:

```bash
curl -s -X POST https://your-whity-host/mcp \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <mcp-token>" \
  -d '[
    {"jsonrpc": "2.0", "id": 1, "method": "ping", "params": {}},
    {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}}
  ]'
```

The response is a JSON array of the non-notification results, in the same order as the non-notification requests.

---

## Error codes

| Code | Constant | HTTP | Meaning |
| --- | --- | --- | --- |
| `-32700` | `PARSE_ERROR` | 200 | Request body is not valid JSON |
| `-32600` | `INVALID_REQUEST` | 200 | Request object is structurally invalid |
| `-32601` | `METHOD_NOT_FOUND` | 200 | Unknown method name or unknown tool |
| `-32602` | `INVALID_PARAMS` | 200 | Method-specific parameter validation failed. Bad **tool arguments** are not this: they come back as a tool result with `isError: true` so the model can fix its call |
| `-32603` | `INTERNAL_ERROR` | 200 | Unhandled server error (no details exposed) |
| `-32000` | `RATE_LIMITED` | 429 | Call budget exhausted; retry after `Retry-After` seconds |
| `-32001` | `UNAUTHENTICATED` | 401 | Bearer token absent or invalid; `WWW-Authenticate` says where to sign in when OAuth is on |
| `-32002` | `RESOURCE_NOT_FOUND` | 200 | Referenced resource URI not found |
| `-32003` | `FORBIDDEN` | 200 | Caller lacks the required role or permission. 403 when a genuine OAuth token can't be used here, with a message saying why |

Note: rate limit (`-32000`) and MCP-disabled (`403`) are the only cases that produce a non-200 HTTP status code. All other errors use HTTP 200 with a JSON-RPC error object in the body.

---

## MCP client library configuration

Use the wizard: it produces the right format for each app (see [Per-app setup](#per-app-setup-and-what-is-not-yet-confirmed)). For a client it does not list, most MCP libraries read this shape:

```json
{
  "mcpServers": {
    "whity": {
      "type": "http",
      "url": "https://your-whity-host/mcp",
      "headers": {
        "Authorization": "Bearer <mcp-token>"
      }
    }
  }
}
```
