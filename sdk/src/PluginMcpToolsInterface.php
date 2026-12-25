<?php

declare(strict_types=1);

namespace Whity\Sdk;

/**
 * Optional HAND-AUTHORED MCP tool contribution point for plugins (SDK v1.43).
 *
 * A plugin MAY implement this interface — in addition to {@see PluginInterface}
 * — to declare MCP tools it writes itself, rather than tools derived from its
 * route declarations. Purely additive: plugins that do not implement it load
 * exactly as before, and their routes are derived exactly as before.
 *
 * WHY BOTH KINDS EXIST
 * --------------------
 * Derived tools expose an API SURFACE. The host generates one per route with a
 * schema, at near-zero authoring cost, and the tool list stays honest as routes
 * change — the right default, and it remains the default.
 *
 * Hand-authored tools expose a WORKFLOW surface. Fewer tools, each carrying
 * domain semantics, instructions and guardrails that no route signature
 * implies: "close the period and report what it refused" is one tool with one
 * description, not four endpoints a model must sequence correctly by reading
 * their operationIds.
 *
 * Neither subsumes the other. A tool derived from a route cannot describe a
 * multi-step process, and a hand-authored tool cannot stay in step with a route
 * table automatically. A platform hosting third-party plugins wants both.
 *
 * Descriptor shape
 * ----------------
 * Each entry of the returned list is an associative array:
 *
 * - `name` (string, REQUIRED, non-empty): the tool name the model calls.
 *   De-duplicated across derived tools, core, and all plugins. DERIVED TOOLS
 *   WIN a collision — a route-backed tool is the one the OpenAPI document and
 *   the typed clients already describe, so silently shadowing it would make two
 *   published surfaces disagree. The authored duplicate is dropped with a
 *   logged warning; see {@see self::suppressesDerivedMcpTools()} for the
 *   deliberate way to take the name.
 * - `description` (string, REQUIRED): what the tool does, in the terms the
 *   model needs. This is the whole reason for authoring by hand — say what the
 *   workflow is FOR and what it will refuse, not what the endpoint is called.
 * - `inputSchema` (array, REQUIRED): a JSON Schema object describing the
 *   arguments. Validated by the host before the handler runs, with the same
 *   validator derived tools use, so a handler never sees arguments of the
 *   wrong shape.
 * - `handler` (callable, REQUIRED):
 *   `fn(array $arguments, \Whity\Sdk\Mcp\McpToolContext $context): mixed`.
 *   `$context` (SDK 1.46) carries the tenant the call is authorized in and the
 *   calling profile; scope every query to `$context->tenantId`, the same way a
 *   route handler scopes to its request's tenant. A one-parameter handler
 *   written for an older SDK still works, since PHP ignores the extra argument.
 *   Return a value the host will encode as the tool result. THROWING IS SAFE —
 *   the host catches, logs, and answers the caller with an internal-error
 *   result rather than letting one plugin's tool break the dispatcher.
 * - `requiredRole` (string, optional): only callers holding this role may see
 *   (`tools/list`) or invoke (`tools/call`) the tool.
 * - `requiredPermission` (string, optional): the same, checked against the
 *   caller's permission set. Both may be set; both are checked.
 *
 * - `open` (bool, optional): state that any authenticated MCP principal may
 *   invoke this tool.
 * - `annotations` (array, optional, SDK 1.45): MCP tool annotations — `title`
 *   (string) and the booleans `readOnlyHint`, `destructiveHint`,
 *   `idempotentHint` and `openWorldHint`. Clients use them to run read-only
 *   tools without asking and to confirm before destructive ones, so declare
 *   `readOnlyHint: true` on a tool that only reads. The host derives nothing
 *   for an authored tool (it has no HTTP method to go on), and omitted hints
 *   take the spec's cautious defaults. Hints only: they never change who may
 *   call the tool. Unknown keys and wrong types are dropped. From SDK 1.71 they
 *   do not decide whether an AI agent must ask first either: the host treats
 *   every authored tool as a write for agents, so each agent call is a
 *   proposal a person approves unless the tool declares an `undo` and the
 *   person's grant allows it. A read an agent should run unasked belongs on a
 *   GET route, whose tool the host knows only reads.
 *
 * SDK 1.52 (WHIT-752, docs/design/MCP-TOOL-SURFACE.md §5.7), all optional:
 *
 * - `toolset` (string): a sub-toolset of the plugin's own, relative
 *   (`'locks'`) or absolute (`'period-close.locks'`). Default: the plugin's
 *   root toolset. A toolset outside the plugin's own is REFUSED. Describe your
 *   toolsets with {@see PluginMcpToolsetsInterface}.
 * - `visibility` (`'discoverable'` | `'always-on'`, default `'discoverable'`).
 *   Most tools are found through `search_operations`. ONE tool per plugin may
 *   be `'always-on'`, listed directly next to search, and only when it is
 *   read-only (`annotations.readOnlyHint: true`) and a tenant admin has
 *   enabled it. A second always-on tool is demoted with a warning.
 * - `agentPolicy` (`'allow'` | `'propose'` | `'suggest-only'` | `'refuse'`,
 *   default `'allow'`): a ceiling on what an AI agent may do with the tool.
 *   `'allow'` leaves it to the person's scope grant; `'propose'` always makes
 *   it a proposal a person approves; `'suggest-only'` only its suggestion
 *   variant; `'refuse'` never for agents. People's own clients are unaffected.
 * - `undo` (array): `['windowSeconds' => int, 'operation' => '<tool name that
 *   reverses it>']`, or `'handler' => callable` instead of `operation`. A
 *   write with no undo is always Ask first for agents, whatever the grant.
 *
 * SDK 1.78 (WHIT-991), optional:
 *
 * - `preview` (callable): `fn(array $arguments, McpToolContext $context): ?array`.
 *   When an agent's call becomes a proposal, the host runs it to show the
 *   person deciding what the call would change: a list of rows, each
 *   `['label' => string, 'before' => mixed (optional), 'after' => mixed]`. The
 *   host keeps only those keys, as text of at most 500 characters, and at most
 *   50 rows. It runs in a transaction the host always rolls back, READ ONLY on
 *   PostgreSQL, so a preview that writes gets no diff and changes nothing.
 *   Sending mail or notifications, queueing jobs and dispatching events are
 *   refused while it runs, and it has two seconds: a slower preview is
 *   discarded.
 *   Returning null leaves the proposal without a diff. One that throws, or is
 *   discarded, never stops the agent from asking, but the person is told the
 *   change couldn't be shown and can't approve it until it shows (WHIT-1641).
 *   A preview informs the person and nothing else: no
 *   plugin can approve, decline or change a proposal.
 *
 *   The app that asked reads the rows through `get_proposal`, so from SDK 1.263
 *   (WHIT-1849) core's services answer a preview, and `version`, as they answer
 *   the tool: private people left out, activity entries without their values.
 *   That holds for `peopleOnly` rows too.
 *
 * SDK 1.249 (WHIT-1766), optional:
 *
 * - `'peopleOnly' => true` on a row of `preview`: the person sees the row, and
 *   the agent is only told that something was shown to them. Any value but
 *   `false` counts. An older host knows no such mark and hands the row to the
 *   agent, so a plugin that uses it must require `"whity/plugin-sdk": "^1.249"`.
 * - `version` (callable): `fn(array $arguments, McpToolContext $context): string|int|null`.
 *   The version of the record the call acts on, such as its `updated_at` or a
 *   counter; null when it has none. The host reads it when the call is asked for
 *   and again just before an approved call runs, and refuses the call when the
 *   two differ. Run like `preview`. When it throws, the call is not asked for,
 *   and an approved one is not run.
 * - `title` and `titleAr` (string, at most 80 characters): the tool in plain
 *   words for the person, in English and Arabic, on the approvals card and in
 *   the activity. Without them the card shows `description`.
 *
 * SDK 1.261 (WHIT-1844), optional:
 *
 * - `resultAfterApproval` (`'full'`): once a person approved the call, the app that
 *   asked reads only that it is done, the operation and a reference: the proposal's
 *   number, and the record's when the answer has a whole number under `id`, at the
 *   top or in `data`. With `'full'` it reads everything the tool answered. Use it
 *   only when the answer never holds anything about a person. Any other value is
 *   refused.
 *
 * SDK 1.274 (WHIT-1892), optional:
 *
 * - `answersPrivately` (bool): the tool answers with a {@see \Whity\Sdk\Http\PrivateAnswer}.
 *   The host keeps no copy of one, so once a person approved the call there would be
 *   nobody to give it to. With `true` the host refuses such a call before it runs,
 *   where it would have to ask a person first, and says why. An app that does not ask
 *   first is given the answer as before. To let an asking app have it, offer a read of
 *   its own that hands it over: reads are not asked about. Not together with
 *   `resultAfterApproval`.
 *
 * SDK 1.275 (WHIT-1991), optional:
 *
 * - `limitCheck` (callable): `fn(array $calls, int $waiting, McpToolContext $context): ?array`.
 *   Whether a limit of yours refuses the call, asked before a person is asked to
 *   approve it and once more when they say yes. `$calls` holds the arguments of each
 *   call, one for a single call and all of them for a list: count them together.
 *   `$waiting` is how many more calls of this tool already wait for the same person;
 *   it is 0 at the yes. Answer null when nothing refuses it, else
 *   `['say' => 'Your plan has room for 1 more course. You asked for 13.', 'sayAr' => '…', 'left' => 1]`:
 *   the reason in English (at most 300 characters) and in Arabic, and how many are
 *   left when you know. The person and the app that asks both read it, so say
 *   nothing the person in `$context` may not know. Refused when asked for, nothing
 *   reaches the person; refused at the yes, nothing runs and it keeps waiting. Run
 *   like `preview`. When it throws or is too slow, the call goes on without it, so
 *   keep the same check in the handler: that one decides.
 *
 * Budgets, REFUSED at load: `name` must match `[A-Za-z0-9_-]{1,64}` (some
 * model APIs refuse anything else) and `description` is at most 500
 * characters. New names should start with the plugin's slug and an
 * underscore (`period_close_lock`); an unprefixed name loads with a
 * deprecation warning and is refused from SDK 2.0.
 *
 * A DESCRIPTOR MUST DECLARE ITS AUDIENCE. `requiredRole`, `requiredPermission`
 * or `open: true` — a tool declaring none of the three is REFUSED at load.
 *
 * A derived tool inherits its route's RBAC gate, and a route that declares no
 * permission is visibly open in the route table and in the route-catalogue CI
 * check. An authored tool has no route, so an omitted permission would be
 * visible nowhere: callable by every authenticated principal, with nothing
 * saying so. `open: true` is therefore a sentence somebody wrote, not a
 * default anybody fell into.
 *
 * Descriptors with a missing or empty `name`, a missing `description`, a
 * non-array `inputSchema` or a non-callable `handler` are dropped with a
 * logged warning. A `getMcpTools()` call that throws is caught, logged, and
 * treated as if the plugin contributed nothing — the plugin itself continues
 * to load normally, exactly as with {@see PluginMcpInterface}.
 *
 * @deprecated 1.161 Use {@see \Whity\Sdk\Contribute\PluginMcpToolsInterface}, the same type under the name it keeps in 2.0 (D6).
 *             This name keeps working through 2.0.x.
 */
interface PluginMcpToolsInterface
{
    /**
     * @return list<array<string, mixed>> Hand-authored MCP tool descriptors.
     */
    public function getMcpTools(): array;

    /**
     * Whether to STOP deriving tools from this plugin's own routes.
     *
     * Return true when the authored tools are the intended surface and the
     * route-derived ones would duplicate them — the common case for a plugin
     * that wraps several of its own endpoints in one workflow tool, where
     * publishing both leaves a model to guess which to call.
     *
     * Scoped to the plugin's OWN routes. A plugin cannot suppress derivation
     * for core routes or for another plugin's, which is why this is a boolean
     * here rather than a list of names to remove.
     *
     * Returning true is also how an authored tool may legitimately TAKE the
     * name of one of the plugin's own derived tools: with derivation off there
     * is no collision to lose. Say so deliberately rather than relying on
     * shadowing.
     */
    public function suppressesDerivedMcpTools(): bool;
}
