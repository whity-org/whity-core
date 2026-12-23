<?php

declare(strict_types=1);

namespace Whity\Sdk;

/**
 * The plugin contract for the Whity platform (SDK v1.0).
 *
 * Plugins implement this interface — and only this interface — to register
 * their capabilities (routes, permissions, hooks, and migrations) with a host
 * application. The SDK is a standalone package: implementing a plugin requires
 * `whity/plugin-sdk`, never the host framework itself, which is what makes a
 * plugin distributable across Whity-based applications.
 *
 * Route handlers receive a {@see \Whity\Sdk\Http\Request} and return a
 * {@see \Whity\Sdk\Http\Response}; hook names are catalogued as constants on
 * {@see \Whity\Sdk\Hooks\Events}; migrations implement
 * {@see \Whity\Sdk\MigrationInterface}.
 */
interface PluginInterface
{
    /**
     * Get the unique name of the plugin
     *
     * @return string Plugin name
     */
    public function getName(): string;

    /**
     * Get the version of the plugin
     *
     * @return string Plugin version (e.g., '1.0.0')
     */
    public function getVersion(): string;

    /**
     * Get the routes defined by the plugin
     *
     * Each route should be an associative array with:
     * - 'method' (string): HTTP method (e.g., 'GET', 'POST')
     * - 'path' (string): Request path; `{param}` placeholders (optionally
     *   constrained, e.g. `{id:\d+}`) capture path segments
     * - 'handler' (callable): Handler callback:
     *   function(\Whity\Sdk\Http\Request $request, array $params = []): \Whity\Sdk\Http\Response
     *   where $params holds the captured path parameters (name => value)
     * - 'requiredRole' (string|null, optional): Required role name or null
     * - 'requiredPermission' (string|null, optional, host-enforced since 1.2):
     *   a `resource:action` permission (matching
     *   /^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/) the host's RBAC middleware
     *   enforces before the handler runs — a caller without it receives a 403
     *   naming the missing permission. A malformed value fails CLOSED: the
     *   host refuses to register the route rather than serve it unprotected.
     * - 'schema' (array, optional, since 1.1.1): typed OpenAPI declaration the
     *   host's generator reads — 'summary' (string), 'tags' (list<string>),
     *   'request' (component name or inline JSON-Schema array),
     *   'responses' (map of status => component name | inline array |
     *   {description: ...} object), and 'components' (map of component name =>
     *   JSON-Schema definition contributed to components.schemas).
     *
     *   **MCP typed contracts (WC-d93f7ea2)**: For a POST/PUT/PATCH route to
     *   appear as a fully typed MCP tool, the `schema['request']` key MUST be
     *   provided. When `schema['request']` is a component name (string), the
     *   corresponding schema MUST be resolvable — either through the global
     *   components map or, preferably, through a `schema['components']` entry
     *   on the same route. A missing or unresolvable request schema causes
     *   the host to emit a derivation-time lint warning and produces an MCP
     *   tool with no body parameters, which gives AI clients no guidance on
     *   the expected request shape. Inline schemas (array) are always resolved.
     * - 'public' (bool, optional, host-enforced since core 0.2.11): `true`
     *   makes the route reachable WITHOUT a session or tenant, for a webhook
     *   from an outside service that cannot hold one. Accepted for exactly one
     *   shape: method POST, path `/api/<your plugin's slug>/webhooks/<name>`
     *   (<name> matching `[a-z0-9][a-z0-9-]{0,62}`, no parameters), and no
     *   requiredPermission or requiredRole. Any other route asking to be public
     *   is NOT registered (fail-closed, with a logged reason), as is any value
     *   other than the boolean `true`. Public means only "no tenant
     *   resolution": YOUR HANDLER MUST AUTHENTICATE THE SENDER, by verifying
     *   its signature over the raw request body with `hash_equals` BEFORE
     *   decoding or acting on anything in it, and must work out which tenant
     *   an event concerns from data it trusts, never from the caller's say-so.
     *   It must not THROW on unverified input either: it answers anybody.
     *   Only the declared POST, and only while this plugin's own route is
     *   the one that answers that path, is admitted without a tenant.
     *   On an older host the key is ignored and the route stays private.
     *
     *   `'form'` (SDK 1.67, core 0.2.26) is the other accepted value, for a form an
     *   anonymous browser submits. Accepted for exactly one shape: method POST, path
     *   `/api/<your plugin's slug>/forms/<name>/{key}` (<name> as above), and no
     *   requiredPermission or requiredRole; anything else is NOT registered, with a
     *   logged reason. YOU DO NOT CHECK ANYTHING BUT THE FORM'S CONTENT: before your
     *   handler runs the host resolves the tenant from `{key}`, applies its per-IP
     *   limit, its ceiling per form and tenant, a body cap and JSON-only rule, the
     *   Origin check and the bot check, and strips cookies and Authorization. Read
     *   the tenant from {@see Http\PublicForm::from()}, never from the request. Your
     *   handler answers strangers, so it must return a 4xx on bad input rather than
     *   throw. A workspace admin issues the key. An older host doesn't register
     *   the route or keeps it private, so it is never public by accident: use
     *   {@see PluginRequirementsInterface::getCoreConstraint()} to refuse to load there.
     *
     *   `'read'` (SDK 1.69, WHIT-704) is the third, for something anybody holding a
     *   link may see. Accepted for exactly one shape: method GET, path
     *   `/api/<your plugin's slug>/public/<name>/{key}` (<name> as above, and not
     *   the name of one of your forms), and no requiredPermission or requiredRole;
     *   anything else is NOT registered, with a logged reason. The key is the same
     *   kind a form uses, issued by a workspace admin. Before your handler runs the
     *   host resolves the tenant from `{key}`, applies a per-IP limit and a ceiling
     *   per read and tenant, checks the Origin when the caller sends one, and strips
     *   cookies and Authorization. Read the tenant from
     *   {@see Http\PublicRead::from()}, never from the request. OFF BY DEFAULT: the
     *   route stays private (sign-in required, and then still refused) until the
     *   instance's operator sets `PLUGIN_PUBLIC_READS=on`. Return only what anybody
     *   with the link may see, and a 4xx on bad input rather than a throw.
     *
     *   `'token'` (SDK 1.255, WHIT-1810) is for signing in from your own app:
     *   the app swaps a one-time code for a token before it has a session.
     *   Accepted for exactly one shape: method POST, path
     *   `/api/<your plugin's slug>/auth/<name>` (<name> as above, no
     *   parameters), a 'rateLimit' from 1 to 60, and no requiredPermission or
     *   requiredRole; anything else is NOT registered, with a logged reason.
     *   There is no session, no workspace and no signed-in person: YOUR HANDLER
     *   DECIDES EVERYTHING FROM THE CODE, which must be random, used once,
     *   short-lived and bound to the app with PKCE. A plugin installed from a
     *   store needs a live Verified mark. A host older than 1.255 refuses the
     *   whole route, so leave 'public' out there. Read
     *   docs/wiki/Plugin-Sign-In-Exchange.md first.
     * - 'service' (string, optional, SDK 1.84): makes the route a SERVICE route,
     *   called server to server by another service of the deployment's trusted
     *   issuer (Whity ID), never by a person. The value is the scope it needs,
     *   shaped `area:verb` like a permission. The host admits the request only
     *   with a bearer JWT that:
     *     - is from that issuer, signed with an asymmetric key from its JWKS;
     *     - has this deployment's API (APP_URL + /api/v1) as its audience;
     *     - is for a client on the operator's `SERVICE_TOKEN_CLIENTS`;
     *     - lives at most ten minutes;
     *     - carries the scope.
     *   Anything else gets 401, a person's session included. Read the verified
     *   caller from {@see Http\ServiceCall::from()}. There is no tenant and no
     *   signed-in user. Only the issuer's own client may act for a person
     *   (`sub_on_behalf` in its token, {@see Http\ServiceCall::$onBehalfOf});
     *   any other client sending it is refused. Resolve that person with
     *   {@see Identity\LinkedPeople}, which answers only through the issuer
     *   that signed the call and only for workspaces where that person holds
     *   the permission you ask for. No requiredPermission or requiredRole, and not
     *   public: a declaration with either is NOT registered. Service routes
     *   are never MCP tools.
     * - 'rateLimit' (int, optional, SDK 1.152, #1686): the most calls a minute
     *   one person may make to this route (one address, when nobody is signed
     *   in), from 1 to 10000. Past it the host answers 429 with `Retry-After`
     *   before your handler runs. It is on top of the deployment's own limits,
     *   never instead of them. Any other value is ignored with a logged warning
     *   and the route registers without its own limit.
     * - 'customer' (bool, optional, SDK 1.174, WHIT-1424): the route serves a
     *   workspace's CUSTOMERS in their customer area (design section 41). The
     *   area calls a plugin only with a short-lived customer token, and that
     *   token opens ONLY routes declaring `'customer' => true`; every other
     *   route answers 404 to it. Needs a requiredPermission (one you list in
     *   {@see Contribute\PluginCustomerPermissionsInterface}), and cannot be
     *   public or a service route; a declaration breaking that is NOT
     *   registered, with a logged reason. Read the caller from
     *   {@see Http\CustomerCall::from()} and answer only their own records.
     *   Staff may call it with their session as usual (no CustomerCall then).
     *
     * @return array<array{method: string, path: string, handler: callable, requiredRole?: ?string, requiredPermission?: ?string, schema?: array<string, mixed>, service?: string, rateLimit?: int, customer?: bool}>
     */
    public function getRoutes(): array;

    /**
     * Get the permissions declared by the plugin
     *
     * Returns an array of permission strings in `resource:action` colon
     * notation (validated against /^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/).
     *
     * @return array<string>
     */
    public function getPermissions(): array;

    /**
     * Get the hook subscriptions defined by the plugin
     *
     * Returns an associative array mapping event names (see
     * {@see \Whity\Sdk\Hooks\Events}) to subscriptions. A subscription can be:
     * - A callable: function(array $data, array $context): array
     * - An array containing:
     *   - 'callback' (callable): The callback function
     *   - 'priority' (int, optional): Execution priority (default 10)
     *   - 'observe' (bool, optional, SDK 1.89): true makes the listener
     *     observe-only: its return value is ignored, it cannot change the
     *     payload and it cannot veto
     * - An array of callables or arrays as described above
     *
     * @return array<string, callable|array{callback: callable, priority?: int, observe?: bool}|array<callable|array{callback: callable, priority?: int, observe?: bool}>>
     */
    public function getHooks(): array;

    /**
     * Get the migrations defined by the plugin
     *
     * Returns an array of migration class names (FQCNs). Each class implements
     * {@see \Whity\Sdk\MigrationInterface}.
     *
     * @return array<string>
     */
    public function getMigrations(): array;
}
