# MCP Server

Whity Core exposes a [Model Context Protocol](https://modelcontextprotocol.io/) endpoint that AI clients can use to call platform tools, read resources, and run prompts — all with the same tenant isolation and RBAC that govern the regular HTTP API. This document is the authoritative reference for the implementation; file paths are cited throughout so the source can be read alongside this text.

Related: [MCP-Client-Connection](MCP-Client-Connection.md) · [MCP-Operator-Runbook](MCP-Operator-Runbook.md) · [Plugin-Development](Plugin-Development.md) (§ MCP contribution point) · [TENANT_ISOLATION](TENANT_ISOLATION.md) · [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md).

---

## Architecture

The MCP surface is not a separate process. It is served by the same FrankenPHP persistent worker that handles ordinary HTTP requests, via a dedicated route:

```text
POST /mcp   ← JSON-RPC 2.0 message (request, notification, or batch)
GET  /mcp   ← 405: this server offers no standing SSE stream
```

There is deliberately no standing server-to-client stream. Under FrankenPHP a held
connection occupies a worker for its whole life, and there are eight of them —
eight subscribed MCP clients would leave nothing to serve HTTP with. Server-initiated
notifications are instead framed onto the **POST response** as `text/event-stream`,
which the MCP spec allows and which writes a complete body in one pass rather than
pinning a worker. See [Change notifications](#change-notifications).

The call path is:

```text
POST /mcp
  └─ McpTransportHandler::handlePost()          src/Mcp/Transport/McpTransportHandler.php
       └─ Dispatcher::handle()                  src/Mcp/JsonRpc/Dispatcher.php
            ├─ TokenValidator::validateMcpToken()
            ├─ TenantContext::setTenantId()
            ├─ McpRateLimiter::checkAndRecord()
            └─ MethodHandler (by method name)
                 ├─ initialize          → InitializeHandler
                 ├─ tools/list          → ToolsListHandler
                 ├─ tools/call          → ToolsCallHandler
                 ├─ resources/list      → ResourcesListHandler
                 ├─ resources/read      → ResourcesReadHandler
                 ├─ prompts/list        → PromptsListHandler
                 ├─ prompts/get         → PromptsGetHandler
                 ├─ ping                → PingHandler
                 └─ notifications/cancelled → CancelledNotificationHandler
```

`McpTransportHandler` (`src/Mcp/Transport/McpTransportHandler.php`) is a thin HTTP layer: it gates on `Content-Type: application/json`, extracts the Bearer token from the `Authorization` header, delegates to the `Dispatcher`, and maps transport-level exceptions (`McpRateLimitException` → 429, `McpFeatureDisabledException` → 403) to HTTP status codes. All JSON-RPC parsing, auth, tenant context, and method routing live in the `Dispatcher`.

`NullMcpDispatcher` (`src/Mcp/Transport/NullMcpDispatcher.php`) is wired when MCP is disabled at the infrastructure level; it returns an empty string for every call so the transport layer can still return 503 cleanly.

---

## Tool derivation

`ToolDeriver` (`src/Mcp/Tools/ToolDeriver.php`) converts route declarations into MCP tool definitions at `tools/list` call time. It reads from two sources:

1. **Static declarations** — passed to the constructor as `$staticDeclarations` (the core API route list).
2. **Router-native routes** — the `Router` is queried at derivation time (not at construction), so plugin routes registered after `ToolDeriver` is built are picked up automatically.

Only declarations with a non-empty `schema` array are included. A route declaration with `schema: null` or `schema: []` is silently skipped.

### operationId (tool name)

The tool name is taken directly from `schema['operationId']` when that key is a non-empty string. When `operationId` is absent, a deterministic name is derived:

```text
name = strtolower(method) . '_' . slug(path)
```

where `slug(path)` replaces every run of non-alphanumeric characters with an underscore and strips leading/trailing underscores. Routing constraints in path segments (`{id:\d+}`) are stripped before slugging, so `/api/users/{id:\d+}` and `/api/users/{id}` both yield the same operationId.

This logic mirrors `SchemaGenerator::operationId()` so MCP tool names stay in sync with the OpenAPI spec.

**Examples:**

| HTTP | Derived operationId |
| --- | --- |
| `GET /api/users` | `get_api_users` |
| `POST /api/users` | `post_api_users` |
| `GET /api/users/{id:\d+}` | `get_api_users_{id}` |
| `schema['operationId'] = 'listUsers'` | `listUsers` |

### Tool description

The `description` field is taken from `schema['summary']` when present. When absent, a human-readable summary is generated from the HTTP method:

| Method | Generated prefix |
| --- | --- |
| `GET` | `Get` |
| `POST` | `Create` |
| `PUT` / `PATCH` | `Update` |
| `DELETE` | `Delete` |

The result is `"{prefix} {path}"`, e.g. `Get /api/users`.

### Annotations (read-only, destructive, idempotent)

Every derived tool carries MCP `annotations`, so a client can run reads without asking and confirm before destructive calls (WHIT-706). `title` is the route's summary. The hints come from the HTTP method:

| Method | readOnlyHint | destructiveHint | idempotentHint |
|---|---|---|---|
| GET | true | — | — |
| PUT | false | true | true |
| DELETE | false | true | true |
| POST, PATCH | false | *unset* | false |

`openWorldHint` is `false` on every tool: they act on this server's own data.

`destructiveHint` is left unset on POST and PATCH on purpose. The spec reads an unset hint as `true`, and a POST here is as often an action (trash, revoke, disable two-factor) as a create, so these keep their confirmation prompt. A route that is genuinely additive declares it:

```php
'schema' => [
    'summary'         => 'Add a comment',
    'mcp_annotations' => ['destructiveHint' => false],
],
```

`mcp_annotations` overrides any derived hint, and its `title` replaces the summary. A plugin-authored tool (`PluginMcpToolsInterface`, SDK 1.45) declares `annotations` in its descriptor. Nothing is derived for it, since it has no HTTP method. Unknown keys and non-boolean hints are dropped. Annotations are hints: RBAC, scope and the per-call checks are unchanged. Nor do they decide whether an AI agent must ask first: core decides that itself (WHIT-912, SDK 1.71). A core route reads only when core declares it does; a plugin route reads only when its method is GET or HEAD, and a `readOnlyHint: true` on any other method is published as `false`; a plugin-authored tool is a write for agents. Core's decision travels as `_meta["dev.whity/readsOnly"]`.

### inputSchema construction

`buildInputSchema()` assembles a flat JSON Schema `object` by merging three sources in order:

1. **Path parameters** — extracted from `{name}` or `{name:constraint}` segments of the route path. Always required. Type is `integer` when the constraint is `\d+` or `[0-9]+`; `string` otherwise. Each is described: by the route's own `in: path` entry in `schema['parameters']` when it has one, otherwise from the collection segment before it (`/api/users/{id}` gives "ID of the user.", `/api/meetings/{id}/agenda/{itemId}` gives "ID of the agenda item.").

2. **Query parameters** — declared in `schema['parameters']` with `in: query`. Optional unless `required: true`. Each parameter's type and description come from its `schema` sub-key.

3. **Request body** — resolved from `schema['request']`, which may be:
   - a **string component name**: looked up in the global `$components` map first, then in `schema['components']` on the route declaration itself.
   - an **inline schema array**: merged directly (bodies with a `content` key are skipped as they represent multipart or custom content types that cannot be expressed as a flat object).

   The resolved body schema's `properties` and `required` arrays are merged into the accumulator.

The final result always has `"type": "object"`. A `properties` key is omitted when the tool has no declared parameters. A `required` array is omitted when no parameters are required.

**Argument descriptions** (WHIT-711): an agent fills a tool in from its argument descriptions, so every argument of a core tool must have one. Describe a body field in its `CoreApiSchemas` component, with `'description' => '...'` inside a literal or `+ ['description' => '...']` after a helper such as `self::int()`. `ToolArgumentDescriptionsTest` fails on an undescribed argument. Its `KNOWN_UNDOCUMENTED` list holds the backlog that existed when the gate was added. It may only shrink: describing a listed field fails the test until the entry is removed.

**Lint warning**: when a `POST`, `PUT`, or `PATCH` route has no resolvable request body, `ToolDeriver` emits a warning via `error_log()` (or the injected `$warn` closure). This surfaces missing schema coverage at derivation time rather than silently producing a parameter-free tool.

### Worker-boot cache

`ToolDeriver` stores the merged declarations list, the derived tools list, and the RBAC access map in three static properties (`$declarationsCache`, `$toolsCache`, `$accessMapCache`). These are populated on the first call and reused for the lifetime of the FrankenPHP worker process (WC-951d99d3), so the `Router` is queried at most once per worker.

Call `ToolDeriver::clearCache()` after registering plugin routes to ensure the next `tools/list` or `tools/call` request picks up the freshly registered tools.

---

## Search and call (the default since WHIT-750)

Core alone derives over 300 operations, about 150 KB of definitions every agent would load before doing anything, and every plugin adds more. Several clients handle far fewer, and agents pick tools less reliably past about 50 (WHIT-707). So a client connecting to **`/mcp`** gets `init_session` (WHIT-794: call it first; it briefs the model on who it acts as, which areas it can reach, what needs a person's approval, how to work here and its limits, built from the same filter as `tools/list`), a handful of everyday read-only tools (get a document, list templates, search records), and two tools that reach everything else:

| Tool | Does |
|---|---|
| `search_operations` | `{query?, toolset?, operationId?, limit?}`. With a query: matches by what they do, each with operationId, title, a short summary, toolset, whether it reads or deletes, and its agent policy. When the query has all the words of a saying a plugin declared for its area (`everydayWords`), also `areas`: that area's title and description, with its operations when none matched by itself. With an empty query: the areas (toolsets) the caller can search. With `operationId`: that one operation in full, including its input schema. |
| `call_operation` | Calls one operation: `{operationId, arguments}`. Refusals and unknown names come back as tool errors the model can read. |
| `call_operation_for_list` | Asks the person to approve up to 50 calls of one operation together: `{operationId, items}`. Nothing runs until they approve. See [A list for one approval](#a-list-for-one-approval). |

| URL | `tools/list` returns |
|---|---|
| `/mcp` | the always-on tools, `get_proposal`, `ask_person` and `read_answers`, then `search_operations`, `call_operation` and `call_operation_for_list` |
| `/mcp?tools=full` | every operation the caller may call (the list before WHIT-750) |
| `/mcp?tools=discover` | only `search_operations` and `call_operation` |
| `/mcp?tools=guided` | `init_session`, `search_operations`, `get_proposal`, `ask_person`, `read_answers`, `call_operation_for_list`, then every operation the caller may call as its own tool; no `call_operation` (each operation keeps its own read/destructive annotations, as connector directories require) |
| `?toolsets=core.forms,acme.*` | limits the list and search to those toolsets, in any mode (calls are not limited; the token's own `toolset:` scope is what restricts) |

The bare URL's mode is one constant, `ToolSurfaceRequest::BARE_MODE`. Calling an operation by its own name with `tools/call` works in every mode. The WHIT-707 tools `search_tools`, `describe_tool` and `call_tool` still answer, unlisted, for one minor release.

Search folds Arabic spellings and matches area titles in Arabic. Its ranking is held by `McpSearchEvalTest`: about 40 everyday requests, each of which must find its operation in the top three.

**Nothing here decides access.** Search reads the list through `ToolsListHandler::listFor()`, the same filter `tools/list` applies (exposure, token toolsets and permissions, RBAC), so an operation the caller couldn't call can't be found either. Hidden and unknown names answer alike. `call_operation` hands the call to the real `ToolsCallHandler`, which re-checks everything and audits it.

The transport picks a separate `Dispatcher` per mode, so the mode never sits in worker-global state. Resources, prompts, auth, the tenant switch and rate limits are identical. The search-and-call lists change only when the always-on set does, so those dispatchers announce no `list_changed`.

### Toolsets and visibility

Every operation belongs to one toolset: `core.<area>` for core (`core.forms`, `core.documents`), `<pluginKey>[.<sub>]` for a plugin. Toolsets organise search results, token scope and splits. They never grant access: that stays with each operation's permission or role.

A tool's `_meta` says where it sits: `dev.whity/toolset`, `dev.whity/visibility`, `dev.whity/agentPolicy` and, when it can be undone, `dev.whity/undoWindowSeconds`. Clients ignore keys they don't know.

| Visibility | Means |
|---|---|
| `always-on` | Listed directly at `/mcp`. Core picks its own; a plugin's tool is listed only once a workspace's administrator turns it on. |
| `discoverable` | The default. Found through `search_operations`. |
| `off` | Not offered. |

Plugins declare these on a tool descriptor (`toolset`, `visibility`, `agentPolicy`, `undo`) and name their toolsets with `PluginMcpToolsetsInterface` (SDK 1.52).

### Budgets

| What | Limit | Enforced |
|---|---|---|
| Operation name | `[A-Za-z0-9_-]{1,64}` | Authored tools are refused at registration; derived names by CI |
| Description | 500 characters | Authored tools are refused; derived core by CI; derived plugin tools warn at load |
| `inputSchema` | 8 KB encoded | A warning at load; CI for core |
| Plugin always-on tools | 1 per plugin, read-only, turned on by an administrator | Extras are demoted with a warning at load |
| The list at `/mcp` | 14 tools and 10 KB encoded | At runtime, per workspace. Past the cap, plugin tools drop out of the list and stay searchable. |
| `?tools=full` | None | Opt-in |

### Splits

A split serves one slice of the server at its own URL, with the same auth, RBAC, audit and rate limits. It is for narrow clients and hard boundaries; `/mcp` stays the recommended connection. A split runs search and call too, and what is outside it doesn't exist there: search can't find it and calling it answers "unknown tool". The same holds for its resources and prompts: they are not listed, and reading one answers "not found" or "unknown prompt". `?toolsets=` narrows a list; a split is a boundary.

| Source | URL |
|---|---|
| Core areas | `/mcp/documents`, `forms`, `convening`, `people`, `inbox`, `admin`, `billing`, `security`, `platform` |
| A plugin's toolset | `/mcp/<toolset id>`, or `/mcp/x-<id>` when the id collides with a reserved name |
| Composite, named by the operator | `MCP_SPLITS=sales=core.forms,acme.*;ops=core.time` |
| A workspace agent | `/mcp/agents/<slug>` |

### Making a plugin a directory connector

A plugin opts in by declaring its root toolset (`getMcpToolsets()`) with a `title`, a `titleAr`, a `description` and `guided: true` (the same as `listMode: 'guided'`). Core derives everything else: the connector's name from the title, one tool per operation with `readOnlyHint` and `destructiveHint` from each route's HTTP method, and the per-area read and edit levels below. On a plugin route, a declared `mcp_annotations` that contradicts the method (a write labelled read-only, a DELETE labelled not destructive) is refused and reported. A plugin's own tool declares its labels; on a guided toolset an unlabelled one is listed as a write, and one labelled read-only runs in a read-only transaction, so a write it tries is refused. Two optional keys: `writesNeedApproval: true` turns writes from AI apps in that toolset into proposals a person accepts, and `toolListLimit` (10 to 500) caps how many operations the split lists as tools, with the rest found through `search_operations`.

A plugin toolset can declare `listMode: 'guided'` so its split serves guided mode when the URL names no mode. A split's Protected Resource Metadata also carries `scope_groups`: its areas (toolsets), each with the access `levels` it offers, `read` (`toolset:<id>:read`, only the area's read-only tools) and `edit` (`toolset:<id>`, all of them), and those scopes are added to `scopes_supported`. An authorization server's consent screen can offer No access / Read / Read and edit per area and put the chosen scopes in the token, which narrows the caller's RBAC (never widens it). Levels follow each tool's `readOnlyHint`, not its permission, because a write is often gated by a read permission. Sub-toolsets served as their own split (`split: true`) are left out. The chosen areas hold for tools, resources and prompts. A token that names no area keeps the person's whole role at that address; one that names only areas this server doesn't know reaches nothing. A resource a plugin offers through `getMcpResources()` belongs to the plugin's root toolset, so a token needs the root (`toolset:<plugin>`), not only one of its areas; a plugin's prompt comes with any of its areas. A workspace agent gets the narrower of the token's areas and its own.

A split that serves one plugin toolset is named by that toolset's declared title (`PluginMcpToolsetsInterface`): `serverInfo.title` in `initialize` and `resource_name` in its Protected Resource Metadata, so an app shows the product's name ("Example Learning"). Core and operator splits keep "Whity · <split>".

`GET /api/mcp/splits` lists the splits the signed-in person can reach, with their URLs. Each split is its own OAuth resource, with Protected Resource Metadata at `/.well-known/oauth-protected-resource/mcp/<split>`. A token whose `aud` names a split works only there; a token for `/mcp` works on every split.

### Agents

A person's own client acts as that person. An **agent** (principal kind `ai-agent`) acts for a person under a grant: a core agent credential, a workspace agent, or a Whity ID client an operator marked as an agent (`whity_agent: true` on its token).

For each permission a grant says Off, Ask first or Allowed. New grants start with reads Allowed and writes Ask first, and an agent can never do more than its person.

- **Ask first** files a proposal instead of running: `tools/call` returns `{proposal: {id, status: "waiting", ...}}`. The person approves, edits or declines it at `/api/me/agent-proposals`; only they can, and it expires after 7 days. The agent follows it with `get_proposal`, which says that it is done and gives a reference, not what the operation answered (WHIT-1844). An operation whose answer never holds anything about a person can answer in full: `'mcp' => ['resultAfterApproval' => 'full']` in the route's schema, or `resultAfterApproval` on a plugin's tool (SDK 1.261). An operation that says `answersPrivately` (SDK 1.292) is refused instead of asked for: nobody could be given its answer afterwards.
- **What the assistant is not sure of** (WHIT-2192). `call_operation` and `call_operation_for_list` take `doubts: {notChecked, against}`: what it did not check, and its best reason against. Where operations are called by their own names, a client sends the same object as `_meta["dev.whity/doubts"]`. Whity cuts each to 300 characters of plain text and gives them back as `doubts` on the proposal; what isn't text is left out and the call still waits. They are the assistant's own words: they change neither what runs nor the `fingerprint`, and asking again for the same thing doesn't replace them.
- **A write with no undo is always Ask first**, whatever the grant says. An operation that declares an undo may be Allowed.
- **Undo.** An operation declares `undo` (`windowSeconds`, the reversing `operation`, its `arguments` as JSON Pointers into `{arguments, result, before}`, and optionally a `read`). What the agent runs is recorded, and its person can undo it inside the window with `POST /api/me/agent-actions/{id}/undo`, as themselves. It is refused if what it changed has changed since. So far: creating and editing tags, tag groups and forms, for 30 minutes.

#### A list for one approval

`call_operation_for_list {operationId, items}` (WHIT-1766) is for doing the same thing to several items. It always files one proposal, for an agent and for a person's own app alike, whatever the grant says, and the answer carries the address of Approvals.

- One operation, 1 to 50 items (`AgentProposalsApiHandler::BULK_LIMIT`), no two the same. Every item is checked first; if one could not run, nothing is asked and the answer says which.
- Refused in a list: operations that only read, ones that need the person to confirm it is them (tier 3), and decisions on people's applications. That last rule is one constant, `ProposalList::DECISIONS_ALLOWED`.
- The person unticks what they don't want and approves the rest: `POST /api/me/agent-proposals/{id}/approve {"items": [1, 3]}`. Without `items` a list is refused, so a screen that can't show it can't approve it.
- The kept items run one by one with today's permissions, each with its own audit entry and its own undo. Five that fail in a row stop the rest.
- Each item is saved as started just before it runs. If the run is cut short, that item reads `unsure`, never `not_run`: it may have been done, so the app is told not to repeat it. While a run is going, items read `running`.
- A plugin can keep a row of the preview for the person (`peopleOnly`) and name each item's version, so an item that changed after the card was made is refused (SDK 1.249). Core does the same when an invoice or a quote is issued or sent, or a bill posted: the draft must still say what it said when the app asked. The same goes for a record of a record type that is changed (trash, restore, retire, delete, bulk). See [Plugin development](Plugin-Development.md).
- The whole list stands on the page, with Approve under it.
- `get_proposal` then gives each item's outcome and the number of its record, not what it answered, and names in `leftOut` the ones the person left out.
- `get_proposal` without an `id` lists what this app asked for, for this person, that still waits: its state, summary, dates and a link to Approvals, not its arguments or preview. Other apps' and other people's requests are never in it.
- It belongs to the person, the workspace and the app that asked, and expires after 7 days.

The approval and undo routes are never on the MCP surface: an agent can't approve its own proposal or undo what it did. See `docs/design/MCP-TOOL-SURFACE.md` §5.11.

### Asking the person a question (WHIT-2274)

When an assistant needs a choice rather than a permission, it asks with `ask_person` and goes on with other work. The question waits in the person's Inbox under To do, with one notification on their devices.

- `ask_person` takes `question`, two to four `options` and `suggested` (from 1), and may take `why`, `reason`, `notChecked`, `against`, an https `link`, `due` (a time with its time zone) and `urgent`. It goes to the person the connection acts for. There is nobody else to choose.
- Every call can name its `workspace` on a connection to several, and a change must (WHIT-2304); the answer names the workspace it used. See MCP-Client-Connection, *One connection, all workspaces*.
- **Asking needs no approval**, because it changes nothing. For the same reason **an answer is never an approval**: a change still waits in Approvals. No answer is never a yes. Never ask for passwords, codes or keys.
- **Several assistants on one connection** each pass a short `name` ("Marketing"), the same one in both tools. Each name has its own questions and reads only its own answers; without a name, an assistant gets only what was asked without one, and `underOtherNames` counts the rest. The name is a label Whity can't check: people always see it in quotation marks after the connected app's real name, and it gives no access.
- **Three open questions for each name, and 60 for the whole connection.** Without a name, all share three. The database holds both limits, so many calls at the same moment can't pass them. The same question sent again while it waits is not asked twice.
- `read_answers` gives new answers and what still waits. Reading marks an answer as read, and the person can't change it after. `{id}` reads one again; `{takeBack}` takes back an open one.
- **Only a signed-in person answers**, at `/api/me/agent-questions/{id}`. AI apps, agents and API keys are refused there, and there is no tool for it. Questions from a connection that lost its access stop waiting.
- The first question notifies at once. What is asked in the next 30 minutes comes together in one notification. It opens the question and never answers it, follows the person's quiet hours, and has its own switch.

Whity can't wake an assistant: it sees the answer the next time it looks.

### A person's own app asks first (WHIT-1892)

An app connected in a person's own name, with a key from the wizard or by signing in, asks before it changes anything. The call becomes a proposal like an agent's, in that person's Approvals, or is asked in the app's chat (next section). Reading never asks. `AskFirst` decides:

| Who calls | Does a change ask? |
| --- | --- |
| Signed-in person in a browser (`session`) | No: it is the person, not an app |
| App with a personal key (`user`) | As the key says (`mcp_tokens.asks_first`) |
| App that signs in (`oauth`) | As the app's row says (`mcp_connected_apps.asks_first`); without a row it asks |
| Agent (`ai-agent`) | As its grant says |
| Any app or agent, when the workspace requires it | Yes |

- The person chooses in the wizard and changes it later on **Connected AI apps**: `PATCH /api/mcp/tokens/{jti}/ask-first` or `PATCH /api/mcp/apps/{id}`, both `{"asks": "chat"|"whity"|"never"}` (the older `{"asksFirst": bool}` still works: true is `whity`, false is `never`). It applies from the next call. Connections made before migration 522 don't ask until their person turns it on.
- An app that signs in again after its access was removed is a new connection, so it asks. So does one that was removed and is allowed again, whatever its person chose before, and one that enters another workspace for the first time.
- People with `mcp:tokens:manage` can require it for every app and agent: `PUT /api/admin/mcp/ask-first` with `{"required": bool}`. While it is required, turning it off for one app answers 409.
- Only a signed-in person approves, declines or changes any of this. An AI app, an agent or an API key gets 403, also when it is another app of the same person.
- An approved call runs once, with the rights the person has at that moment. It doesn't run when the connection was removed, its key was revoked or expired, the person left the workspace or they lost the permission. One that waits half an hour before it goes is checked the same way when it goes, and comes back to the person if it may not. An app that signs in may have signed in again with less since it asked: the smaller of the two scopes counts (`McpScope::narrower()`). Core knows the newer scope from the app's first call with it (`mcp_connected_apps.scope`).
- A plugin's tool in an area with `writesNeedApproval` asks once, for the area, and runs as it did before. Its other tools follow the connection. A change is any tool that doesn't declare `readOnlyHint: true`, so a tool that only reads must say so. Core's own POST routes that only check or preview say it with `mcp_annotations`; a plugin's POST route can't.
- For the same change to several items, an app asks once with `call_operation_for_list` (up to 50 items on one card, and the person can leave some out). Separate proposals for changes that can be undone can be approved together; the others are opened one by one.

### Everyday changes are asked in the chat (WHIT-2352)

Each connection has one of three choices (`AskFirst::modeFor()`): `chat`, the default, `whity` or `never`. `asks_how` is null for a person who never chose, which reads as `chat`. Coming back after its access was removed, an app asks again, where its person last had it ask.

A change is settled in the chat only when all of this is true; otherwise it waits in Whity, and the answer says why in one line:

- The person's choice is `chat`, and the workspace doesn't have AI apps approved in Whity (`mcp.ask_first_required`). Agents, the system workspace, a connection without a row, lists and areas with `writesNeedApproval` never use the chat.
- `ChatChanges` lets it in: it can be undone and touches nothing sensitive (`ProposalTier::ORDINARY`), or its product marked it `everyday` ([Plugin development](Plugin-Development.md)). Deletes, operations without a permission of their own, tier 3, private answers, secrets, and anything about money, access, members, sharing, links, keys, webhooks, connections or settings are never in. `ChatChangesTest` walks core's real operations and names every one that is.
- The call is on protocol 2026-07-28 and its own `_meta` declares form elicitation (`io.modelcontextprotocol/clientCapabilities`).
- Everything it changes fits in the question: one plain paragraph under 4,000 characters.
- The app asked fewer than 30 questions within the hour.

The answer is `resultType: "input_required"` with one `elicitation/create` request without fields, and a `requestState`. The app repeats the same call with `inputResponses` and `requestState`. The state is a random code, kept only as a hash (`mcp_chat_questions`) with the person, app, workspace, operation, a hash of the exact arguments and the record's version. It works once, for ten minutes. On a yes every check runs again; when the record changed meanwhile, it asks again. On a no nothing happens and nothing waits. A retry key keeps the result, never the question.

The app carries both the question and the answer, so an app that is wrong can answer by itself. That is why only everyday work is in. An app that can't show the question asks in Whity; there is no weaker way.

The connect wizard hands out the plain `/mcp`. Loading every action at once (`?tools=full`) is an opt-in, and it warns when the access chosen exposes more tools than the app is reported to handle (40 for Cursor) or more than about 60 for any app.

## Authentication

### Bearer tokens

Every call to `POST /mcp` must carry an MCP bearer token:

```http
Authorization: Bearer <mcp-token>
```

The `Dispatcher` checks auth before JSON parsing, so an unauthenticated caller learns nothing about the request shape. It gets HTTP **401** with `WWW-Authenticate` and the `UNAUTHENTICATED` (-32001) JSON-RPC error.

### OAuth sign-in (ADR-0015)

Apps such as Claude and ChatGPT connect by pasting the URL and signing in, which needs OAuth. whity-core is the **protected resource**; the authorization server is configuration:

- `MCP_OAUTH_ISSUER` names it (default plan: Whity-Auth). Unset means OAuth is off.
- With it set (and `APP_URL` known), `/.well-known/oauth-protected-resource` and `/.well-known/oauth-protected-resource/mcp` serve RFC 9728 metadata. Fields: `resource` = `APP_URL/mcp`, `authorization_servers` = the issuer, `scopes_supported` = the MCP capabilities, `bearer_methods_supported` = `header`.
- The server's own metadata document also carries `sso_client_id` when the operator (never a workspace) set up one single sign-on client at that issuer, so the issuer can match the installation to its entry there. It is not a secret.
- The 401 challenge names that metadata: `Bearer resource_metadata="…/.well-known/oauth-protected-resource/mcp", scope="tools:call resources:read prompts:read"`.
- The web tier forwards both documents when the bundled admin serves the public origin.

The access tokens it issues are accepted on `/mcp` alongside MCP tokens (`OAuthAccessTokenVerifier`):

- **Signature:** firebase/php-jwt against the issuer's JWKS. The JWKS location comes from `MCP_OAUTH_JWKS_URI`, or from the issuer's RFC 8414 metadata, falling back to OIDC discovery; either document's `issuer` must match. Keys are cached and refreshed once when a token names an unknown `kid`. Only asymmetric keys (RSA, EC, OKP) are used.
- **Claims:** `exp` is required, `iss` must equal the issuer, and `aud` must include `APP_URL/mcp`. A token for another resource is refused.
- **Who:** `(iss, sub)` is looked up in the global-trust links of `external_identities`, the table single sign-on keeps. So the issuer must also be configured as an operator (system-tenant) identity provider, and each person signs in to Whity with it once, or links it in My settings › Password and two-step. That works with single sign-on off too, when the operator turns on `auth.sso_link_only`. The operator can also let people be matched by email, see below (WHIT-2340); a link made that way stops while its person must link by hand. A tenant's own identity provider never answers here.
- **Which workspaces:** the ones listed in `whity_workspaces` when present (see MCP-Client-Connection, *One connection, all workspaces*); else the `tenant_id` claim (renamed with `MCP_OAUTH_TENANT_CLAIM`) when present, else the person's only active workspace. An active membership is always required. The system tenant cannot be reached with an OAuth token.
- **Removed apps:** an app somebody removed stays out until it is allowed again under Connected AI apps: by its person when they removed it, by an administrator when one did. A person who removed an app can also connect it anew, if the server sends the optional `connected_at` claim: Unix time, when they last allowed the app, the same on every renewed token. Without that claim signing in again is not enough, because Whity can't tell it from a renewed token. A refused app gets a plain message, not a 401, so it does not ask the person to sign in over and over.
- **Scope:** `scope` (or `scp`), keeping only `tools:call`, `resources:read` and `prompts:read`.
- **Answers:** a token that fails verification gets the usual 401, so the app signs in again. A genuine token that can't be used (no linked account, several workspaces and no claim, no MCP scope) gets **403** with a message that says what to fix, because signing in again would not help.

The principal's `principalKind` is `oauth`; RBAC, the per-tenant MCP switch, rate limits and audit apply exactly as for an MCP token.

#### Workspace lookup for the consent screen (WHIT-802)

To let a person pick the workspace that goes into the access token as `tenant_id`, the authorization server asks this instance which workspaces they belong to: `GET /api/v1/oauth/workspaces` (`OAuthWorkspacesHandler`).

- **Assertion:** `Authorization: Bearer <JWT>`, signed by the authorization server with a key from its published JWKS and verified exactly like an access token (`IssuerJwtVerifier`, shared with `OAuthAccessTokenVerifier`; asymmetric keys only). The header `typ` must be `whity-workspaces+jwt`, so an access token (`at+jwt`) can't be replayed here. `iss` must equal `MCP_OAUTH_ISSUER`, `aud` must be exactly `APP_URL/api/v1/oauth/workspaces` (a string, or an array containing it), `exp` is required and at most 120 seconds after `iat`, and `sub` is the person at the authorization server.
- **Who:** `(iss, sub)` through the global-trust links of `external_identities`, as for access tokens. A tenant identity provider's link never resolves.
- **Answer (200):** `{"linked": true, "workspaces": [{"id": 3, "name": "Example Bakery", "slug": "example-bakery"}], "several": true}`. `several` says that this instance keeps a token to the workspaces its `whity_workspaces` claim lists; without it the consent screen must offer only one workspace or all. Only active memberships, never the system tenant, in workspace id order; `slug` may be `null`. An unlinked subject gets `{"linked": false, "workspaces": [], "several": true}`, so the consent screen can tell the person to sign in to Whity once first.
- **Errors:** a missing, invalid or expired assertion gets a bare **401** with no detail. With OAuth off (`MCP_OAUTH_ISSUER` or `APP_URL` unset) the route answers **404**, like the metadata documents.
- **Access:** machine to machine. There is no user RBAC; the authorization server's signing key is the authorisation. The route skips tenant resolution (no workspace is chosen yet), is covered by the kernel's per-IP rate limit, and is never an MCP tool (`'mcp' => ['expose' => false]`).

#### Matching people by email (WHIT-2340)

Off by default. `auth.ai_app_email_match` (Settings → Single sign-on, the platform's own workspace) lets somebody who allows an AI app at the authorization server be linked here without signing in with it once first. It works while single sign-on or `auth.sso_link_only` is on. `Core\Identity\AiAppMatch` is the one rule; the routes below, `/mcp` and the counts on the settings page all ask it.

**Whose people.** `auth.ai_app_email_match_who` is `members` (the default) or `members_customers`. It decides who is matched, listed and counted. Somebody who is a member in one workspace and a customer in another counts as a member. With members only, a customer gets the answer of an unmatched person. An unknown stored value means members only.

**Who is matched.** The authorization server states the address with `email_verified: true`, and exactly one active account here has it, confirmed by the person themselves (`profile_emails.shown_by` is `link`, `code`, `provider` or `earlier`, no administrator vouched for it since, no conflict). They have an active membership in a workspace other than the system one. Never matched: owners and anybody with administrative power in any workspace, people with two-step or who must turn it on, members of the system workspace, service accounts, and accounts linked to or governed by another provider account. Administrative power is any permission `CustomerSafeRole::isPrivilegedPermission()` keeps from customers, however it reaches the person: a role, the role it builds on, their unit's roles, a role at one record, a permission lent to them. A suspended administrator counts. These people link their account themselves.

**Later.** `external_identities.linked_via` is `ai_app` on a link made here and NULL on every other. Such a link stops counting for AI apps while its person is a member of the system workspace, has administrative power, or has or must turn on two-step: `/mcp` refuses with the message for an unlinked account, the workspaces call answers as for an unlinked person, and the link call answers `{"linked": false}`. It is asked on each use, so nothing is cleaned up and the link works again when the reason is gone. A new address, a change between member and customer, and turning either setting off change nothing about a link that is made. Linking the same account under My settings makes it the person's own, which never stops; the page tells them when that is needed. Links with NULL are never asked about. Signing in to the site with the provider is not affected.

**Before turning it on.** The settings page shows, for both choices, how many people would be shared, matched and left to link by hand. `whity-cli identity:ai-app-match` prints the same numbers and no names. An authorization server may limit how many people it reads; Whity ID reads at most 20,000 and refuses a longer list whole, which the page says.

Three calls, each with an assertion as above, its own `typ`, and `aud` the exact URL without its query:

| Call | `typ` | Answer |
| --- | --- | --- |
| `GET /api/v1/oauth/workspaces` with `email`, `email_verified` | `whity-workspaces+jwt` | For a match, `"linked": false, "linkable": true` and the person's workspaces. Saves nothing. For anybody else the answer is the one for an unlinked person, with no reason. |
| `POST /api/v1/oauth/link`, empty body, with `sub`, `email`, `email_verified`, `jti` | `whity-link+jwt`, at most 60 seconds | `{"linked": true}`, also when it was linked already, or `{"linked": false}` with no reason. The rule is asked again with the account locked. The `jti` (at most 64 characters) works once: a used one gets 401. 503 means nothing was saved, so try again with a new `jti`. |
| `GET /api/v1/identity/people?after=&limit=` | `whity-people+jwt` | `{"people": [{"id": "12", "name": "…", "email": "…", "language": "ar"}], "next": "12"}`, at most 200 at a time, `next` is `null` on the last page, and `language` is `null` for somebody who never chose one. Active people with an active membership of the chosen kind and an address they have confirmed. Members of the system workspace and service accounts are left out. |

With the setting off, the last two answer **404** and the address in the first is not read. Linking makes no account and no session. It is audited as `auth.identity.linked` with `via: ai_app`, and the person sees it in My settings › Password and two-step, where they can remove it.

MCP tokens are 90-day HS256 JWTs with `aud: mcp` and `type: mcp`. They are issued, listed, and revoked through a dedicated REST sub-API:

| Method | Path | Action |
| --- | --- | --- |
| `POST` | `/api/mcp/tokens` | Issue a new MCP token |
| `GET` | `/api/mcp/tokens` | List active tokens for the current user |
| `DELETE` | `/api/mcp/tokens/{jti}` | Revoke a token by JTI |

These endpoints require a valid human-user access token (cookie or Bearer). The issued MCP tokens are then used as Bearer tokens on `POST /mcp` for machine-to-machine calls from AI clients. See `src/Mcp/Auth/McpTokenHandler.php` and `src/Mcp/Auth/McpTokenService.php`.

Token JTIs are tracked in the `mcp_tokens` table. Revocation inserts the JTI into the shared `revoked_tokens` table, consistent with access/refresh token revocation.

### McpPrincipal

`TokenValidator::validateMcpToken()` returns an `McpPrincipal` on success (`src/Mcp/Auth/McpPrincipal.php`):

| Field | Type | Description |
| --- | --- | --- |
| `userId` | `int` | User the token was issued to |
| `tenantId` | `int` | Tenant the token is scoped to |
| `principalKind` | `string` | Principal kind (`user` for current phase) |
| `scope` | `string[]` | Granted scopes, e.g. `['tools:call']`. Interpreted by `McpScope`: capabilities open method families, permission names narrow RBAC (ADR-0006, Amendment 1) |
| `jti` | `string` | JWT ID — unique revocation handle |

`McpPrincipal` is immutable and carries no static/global state, making it worker-safe by construction.

---

## Tenant scoping

After token validation the `Dispatcher` calls `TenantContext::setTenantId($principal->tenantId)`, locking the worker thread's tenant context to the principal's tenant for the duration of the request. `TenantContext` is a request-scoped static holder (see `src/Core/Tenant/TenantContext.php`).

`TenantContext::reset()` is called in the `Dispatcher`'s `finally` block, guaranteeing that tenant state is cleared even when `McpRateLimitException` propagates out. This mirrors the pattern used by the HTTP kernel and the worker loop to prevent tenant bleed across FrankenPHP persistent-worker requests.

The per-tenant MCP opt-in closure (`$tenantMcpEnabled`) is evaluated inside the same `try` block, after `setTenantId()` and before rate limiting. When the closure returns `false`, `McpFeatureDisabledException` is thrown and caught by `McpTransportHandler`, which returns HTTP 403.

---

## RBAC

Route declarations carry `requiredRole` and `requiredPermission` keys. `ToolDeriver::buildAccessMap()` reads these from the merged declarations at derivation time and builds a map of `toolName → {requiredRole, requiredPermission}`.

### tools/list filtering

`ToolsListHandler` (`src/Mcp/Tools/ToolsListHandler.php`) filters the tool list so callers only see tools they are permitted to use:

- Tools with no `requiredRole` and no `requiredPermission` are visible to all callers including unauthenticated ones.
- Protected tools are hidden when the bearer token is absent or invalid, or when `RoleChecker` denies the required grant.

Filtering is **soft-auth**: a missing or invalid token never throws; it simply restricts the visible set to open tools. RBAC is still **hard-enforced** in `ToolsCallHandler` when a tool is invoked.

### tools/call enforcement

`ToolsCallHandler` (`src/Mcp/Tools/ToolsCallHandler.php`) re-validates the bearer token to obtain the principal, then enforces the matched route's access controls via `RoleChecker` — the same component the HTTP `RbacMiddleware` uses, so MCP RBAC can never diverge from HTTP authorization:

1. `requiredPermission` is checked first via `RoleChecker::hasPermission()`.
2. When only `requiredRole` is set, `RoleChecker::hasRole()` is checked.
3. On denial, `McpException(ErrorCode::FORBIDDEN)` is thrown.

The authorization check reads access controls from the live `matched` route (the result of `Router::match()`), not solely from the declaration cache, so a plugin that changes its route's access requirements after worker boot is covered on the next request after `clearCache()`.

### Retries and idempotency keys (WHIT-931)

A client that times out and sends a write again would otherwise run it twice. To make a retry safe, send an idempotency key in the request's `_meta`, the place MCP keeps for metadata that isn't a tool argument (so it never meets the tool's `inputSchema`). The MCP spec defines no idempotency key of its own, so the key carries Whity's prefix, as the spec asks for custom `_meta` keys:

```json
{
  "jsonrpc": "2.0", "id": 7, "method": "tools/call",
  "params": {
    "name": "post_api_forms",
    "arguments": { "name": "Leave request" },
    "_meta": { "dev.whity/idempotencyKey": "3f7c2a9e-0b1d-4c55-9a51-6f0e2d8b1c44" }
  }
}
```

A plain `"idempotencyKey"` in `_meta` is accepted too. Use a new random key (a UUID) for each new call and the same key for every retry of it. A key is a non-empty string of at most 255 characters.

A key belongs to one workspace, one principal (the person, or the agent for its person) and one tool. Core writes the key down before the call runs, then:

| A call sent again with the same key… | Answer |
| --- | --- |
| while the first is still running | error `-32004` (`CALL_IN_PROGRESS`): try again shortly with the same key |
| after the first finished | the first call's result, with `_meta["dev.whity/replayed"] = true`; nothing runs again |
| with other arguments | error `-32602` (`INVALID_PARAMS`): a key names one call |

Arguments are compared after sorting object keys, so the same arguments in another order are the same call. A call that fails (a protocol error, or a result with `isError: true`) keeps nothing, so the same key can try again. A key still "running" after 15 minutes belongs to a process that died, and the next retry takes it over. Keys are kept for 24 hours: `schedule:run` queues `core.mcp.call_keys_prune` hourly, and a retry later than that runs as a new call. A replayed result counts no agent work.

**Private answers are not kept (WHIT-1734).** When the answer is private, a retry with the same key gets a result with `isError: true` that says the call already ran and its answer was handed over; nothing runs again. A `GET` runs again instead. An answer is private when its route sends `Cache-Control: no-store` or a hand-written tool returns `Whity\Sdk\Http\PrivateAnswer`; it carries `_meta["dev.whity/notKept"] = true`. An approved proposal keeps only that such a call ran, and no undo is recorded for it. The audit log has a call's arguments and never its answer.

**Private people are left out (WHIT-1735).** A role can be private: an administrator turns on "Keep these people private" on the role, or the plugin that made the role declares it. Somebody whose active roles in the workspace are all private, such as a learner at a school, is a private person. Core's lists, searches and pickers of people leave them out for a connected AI app, and opening their account answers 404. Numbers stay: how many people hold a role still counts everybody. People in Whity see the lists as before, and API keys are not affected. A name that is part of another record, such as a document or a meeting, is not covered yet. [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md#private-roles-whit-1735) has the rule.

**Ask first without a key.** Most clients send no key. An agent's Ask-first call that matches a proposal still waiting (the same agent, person, tool and arguments) answers with that proposal, marked `alreadyWaiting: true`, instead of adding a second card to the person's approvals. Once the person decides, or the proposal expires, the same call asks again. A unique index on waiting proposals (`agent_proposals.arguments_hash`, migration 308) keeps this true when two arrive at once.

---

## Rate limiting

`McpRateLimiter` (`src/Mcp/RateLimit/McpRateLimiter.php`) enforces two independent fixed-window budgets, checked after authentication and before JSON parsing:

| Counter | Key | Default limit | Window |
| --- | --- | --- | --- |
| Tenant | `mcp:rate:tenant:{tenantId}` | 300 calls | 60 seconds |
| Principal | `mcp:rate:principal:{userId}` | 60 calls | 60 seconds |

Both counters are incremented atomically via `SharedStoreInterface::increment()` (the same interface `LoginThrottleService` uses). The tenant counter is checked first. When either limit is exceeded `McpRateLimitException` is thrown with a `retryAfterSeconds` value; `McpTransportHandler` maps this to HTTP 429 with a `Retry-After` header.

Fixed-window semantics: the TTL is set once on the first call in the window and never extended. The window resets atomically when the TTL elapses — no manual cleanup pass is needed.

---

## Security model

### Exception message isolation

`Dispatcher::dispatch()` catches all `\Throwable` from method handlers and returns `ErrorCode::INTERNAL_ERROR` with the fixed message `"Internal error"` — handler exception messages are never forwarded to the caller. Only `McpException` (thrown explicitly by method handlers for protocol-level errors) carries a caller-visible message, and those messages are intentionally minimal.

### Tenant bleed prevention

`TenantContext::setTenantId()` locks the context after the first call. Any subsequent attempt to set a different tenant within the same request throws a `RuntimeException`. `TenantContext::reset()` in the `Dispatcher`'s `finally` block clears the lock, preventing tenant state from persisting across requests on a shared FrankenPHP worker.

### AuditContext

`ToolsCallHandler` calls `AuditContext::set($principal->userId, null)` before invoking the tool, routing the AI principal's identity into the audit context. Any hook-fired audit entries written by mutation tools (e.g. `user.created`) therefore record the MCP actor rather than null. `AuditContext` is reset between requests by `HttpKernel::resetRequestState()` (WC-181) and the worker loop's `finally` block.

### Audit logging of tool calls

`ToolsCallHandler` records an `mcp.tools.call` audit entry in a `finally` block that wraps the entire tool execution, so the entry is written whether the call succeeds, fails RBAC, or encounters an internal error:

```json
{
  "action":        "mcp.tools.call",
  "tenant_id":     42,
  "actor_user_id": 7,
  "target_type":   "tool",
  "metadata": {
    "tool": "post_api_users",
    "fields": ["email"]
  }
}
```

The log keeps which of the operation's own fields were sent (a field inside another reads `lines.quantity`), how many others came with them (`other_fields`; their names are the caller's text, so they stay out), and `record`, the number of the record when the call names one with `id`. It never keeps a value (WHIT-2052). A decided request keeps its other fields: `core.agents.decided_secrets`, queued hourly by `schedule:run`, empties the secret ones once nobody can undo what was done (WHIT-2092). Log entries from before this hold `args`. The log is sealed, so they stay as they are, and secret fields in them are covered wherever they are shown or exported (`SecretFields`).

### Argument errors

Arguments that fail the tool's inputSchema come back as a tool result with `isError: true`, not as JSON-RPC -32602, because MCP classes input validation errors as tool execution errors so the model can correct its call (WHIT-710). The text names the problem and lists the expected arguments:

```
Invalid arguments for post_api_users: Missing required argument: email. Expected: email (string, required), name (string).
```

The route handler never runs and the call is audited as before. An unknown tool name is still -32601 at the top level. Through `call_operation`, an unknown name returns a tool error pointing at `search_operations`.

### Application error containment

When a route handler throws inside `ToolsCallHandler::executeResolved()`, the exception is caught and `isError: true` content with the message `"Internal error"` is returned as an MCP result — the caller knows the tool failed but learns nothing about the underlying cause.

---

## Resources

`ResourceDeriver` (`src/Mcp/Resources/ResourceDeriver.php`) derives MCP resources from `GET` route declarations:

- Routes **without** path parameters become static resources (listed under `resources`).
- Routes **with** path parameters become resource templates (listed under `resourceTemplates`).

URI scheme: `whity-api:///api/v1/path`. Routing constraints are stripped from URI templates to produce RFC 6570-compliant `{id}` placeholders.

`ResourceDeriver` is stateless — all computation is per-call on the stack, so there is no worker-boot cache to clear.

---

## Prompts

Built-in prompts are registered via `CorePrompts::register()` (`src/Mcp/Prompts/CorePrompts.php`) at worker boot and stored in `PromptRegistry`. Each prompt has an optional `requiredRole` or `requiredPermission`; `PromptsListHandler` filters accordingly. The four built-in prompts are:

| Name | Access | Purpose |
| --- | --- | --- |
| `onboarding-walkthrough` | open | Initial tenant setup guide |
| `role-audit` | `admin` role | RBAC configuration audit |
| `relation-query` | `relations:read` | Relation graph exploration |
| `permission-summary` | `users:read` | Per-user effective permissions |

---

## Protocol

The endpoint serves every MCP version from **2025-03-26** to **2026-07-28** (WHIT-708). Both eras share one endpoint and need no per-connection memory. `McpProtocol` (`src/Mcp/Protocol/McpProtocol.php`) holds the version list and what each version changes.

### Which version a request speaks

The Dispatcher reads it from each request, never from an earlier one:

1. A version in `params._meta["io.modelcontextprotocol/protocolVersion"]` makes it a **2026-07-28** request. It must be a version this server speaks, and its headers must match the body: `MCP-Protocol-Version`, `Mcp-Method`, and `Mcp-Name` for `tools/call`, `prompts/get` and `resources/read` (a `=?base64?…?=` value is decoded first). Otherwise the request gets HTTP 400 with `HeaderMismatch` (-32020) or `UnsupportedProtocolVersion` (-32022, `data.supported` lists the versions).
2. Otherwise the `MCP-Protocol-Version` header names a legacy version (2025-06-18 or 2025-11-25), as negotiated by `initialize`.
3. A request with neither speaks 2025-03-26, whose clients send no header.

The version is then written into the request's `params._meta`, where every handler can read it.

### Legacy versions: `initialize`

`initialize` answers with the client's requested version when the server speaks it, else the newest legacy version (2025-11-25):

```json
{
  "protocolVersion": "2025-06-18",
  "capabilities": {
    "tools":     { "listChanged": true },
    "resources": { "subscribe": false, "listChanged": true },
    "prompts":   { "listChanged": true }
  },
  "serverInfo": { "name": "whity-core", "version": "<CoreVersion>" }
}
```

Batches work only on 2025-03-26, since 2025-06-18 removed them. A batch sent with a later version header gets 400. A notification gets `202 Accepted` with no body.

### What each version adds to a response

| From | Added |
|---|---|
| 2025-06-18 | Tools carry a top-level `title` (also kept in `annotations.title`). A `tools/call` result whose text is a JSON object also carries it as `structuredContent`; the text block stays. |
| 2026-07-28 | Every result has `resultType: "complete"` and `_meta["io.modelcontextprotocol/serverInfo"]`. List results and `resources/read` carry `ttlMs: 60000` and `cacheScope: "private"`. `structuredContent` may be any JSON value. Resource-not-found is -32602. `initialize`, `ping` and `logging/setLevel` don't exist (404). `server/discover` returns the supported versions, capabilities and identity. |

**No `outputSchema` is declared.** A declared schema obliges every result to conform, and the route response schemas aren't yet checked against what handlers return (WHIT-120). Clients that validate would reject correct data.

**No `subscriptions/listen`.** It holds a response stream open indefinitely, and under FrankenPHP that pins a worker; this is also why GET `/mcp` answers 405. A 2026 client is therefore offered no `listChanged`, gets no `list_changed` pushes, and refreshes lists using `ttlMs`. Legacy clients keep their notifications on POST responses, as before.

---

## Change notifications

MCP clients cache the discovery lists at connection time. A client that connected
before a plugin rebuild used to keep its stale tool definitions indefinitely — which
is how records were once written double-encoded against a server that had been
serving the corrected schema all along (#952).

The server now emits the spec's list-change notifications:

| Notification | Sent when |
| --- | --- |
| `notifications/tools/list_changed` | the derived tool catalogue differs from the one this client was last told about |
| `notifications/resources/list_changed` | likewise for the resource catalogue |
| `notifications/prompts/list_changed` | likewise for the prompt catalogue |

**Where.** On `/mcp`, `?tools=full` and `?tools=guided`. `?tools=discover` lists two fixed tools and announces nothing.

**An app that doesn't listen.** Whity's own tools (`DiscoveryTools::ownTools()`) are also found by
`search_operations` and run by `call_operation`, exactly as by their own name, so an app with an
older list can use them. `call_operation_for_list` refuses them.

**How it is decided.** The signal is content-derived, not event-driven: each worker
hashes the catalogue it would actually serve (`src/Mcp/Notifications/CatalogSignature.php`)
and compares that against what the calling client has already been told. This is what
makes it safe across the worker pool — a worker that has not yet picked up a plugin
change computes the old signature and stays silent, so no client is ever told about a
catalogue the answering worker cannot then serve. The "already told" marker lives in
the shared store, so one change produces one notification per client rather than one
per worker.

**How it is delivered.** On the client's next `POST /mcp`, provided the client
advertised `Accept: text/event-stream` (the MCP spec requires conformant clients to).
The response becomes an SSE body carrying the notification frames first and the
JSON-RPC response last. A client that did not offer to read an event stream is left
alone and keeps receiving plain JSON.

**What it costs when nobody is listening.** Nothing. There are no connections to
push to and no work is done on the reload path; a reload that no client ever follows
up on produces no notification and no error.

**What fires it.** Any change to the content of a served list: a plugin install,
update, or uninstall; an administrative enable or disable; a `POST /api/plugins/reload`
that finds a disk change; the per-request hot reload in development; and a deploy
that changes core routes. Reverts are announced too — an install followed by an
uninstall announces twice, because a client told about the second catalogue has its
record of the first retired.

**What does not fire it.** A worker boot on an unchanged catalogue (otherwise eight
workers would announce eight times); a reload that finds no disk change; ordinary
requests; and a plugin tripping the runtime error boundary, which leaves its
declarations registered and short-circuited — its behaviour changed, its tool
definitions did not. A caller whose *permissions* changed also sees a different
`tools/list` without any notification: that is a grant change, not a registry
change.

**Bound.** The shared store is a counter store with no value semantics, so what is
recorded is "this client has been told about this catalogue", not "the catalogue I
last served". Retiring a client's stale records on the way past covers reverts
within what a worker has observed (`CatalogSignature::RECENT_LIMIT`, the last 8
catalogues per list); beyond that a record expires on its own after
`ListChangedNotifier::SEEN_TTL_SECONDS` (24h). The failure mode at expiry is one
redundant `tools/list` round trip, which is the direction a correctness fix should
fail in.

---

## Error codes

Defined in `src/Mcp/JsonRpc/ErrorCode.php`:

| Constant | Value | Meaning |
| --- | --- | --- |
| `PARSE_ERROR` | `-32700` | JSON-RPC 2.0: the body could not be parsed as JSON |
| `INVALID_REQUEST` | `-32600` | JSON-RPC 2.0: the request object is structurally invalid |
| `METHOD_NOT_FOUND` | `-32601` | JSON-RPC 2.0: unknown method name |
| `INVALID_PARAMS` | `-32602` | JSON-RPC 2.0: method-specific parameter validation failed |
| `INTERNAL_ERROR` | `-32603` | JSON-RPC 2.0: unhandled server-side error (no details exposed) |
| `RATE_LIMITED` | `-32000` | MCP: call budget exhausted (HTTP 429) |
| `UNAUTHENTICATED` | `-32001` | MCP: bearer token absent or invalid (HTTP 401) |
| `RESOURCE_NOT_FOUND` | `-32002` | MCP: referenced resource URI not found |
| `FORBIDDEN` | `-32003` | MCP: caller does not have the required role/permission |
| `CALL_IN_PROGRESS` | `-32004` | MCP: a `tools/call` with this idempotency key is still running; retry with the same key |
