# Plugin Development

[العربية](Plugin-Development-ar.md)

This is a step-by-step tutorial for building a complete Whity Core plugin from
scratch. By the end you will have a working plugin, `HelloWorld`, that:

- exposes an endpoint for everyone who is signed in, `GET /api/hello`,
- exposes an admin-only endpoint `GET /api/hello/admin`,
- declares permissions in the mandated `resource:action` notation,
- runs custom logic **before a user is created** via the real `user.creating`
  hook, and
- ships a database migration.

**Making a product of your own? Start with [Build your product on Whity](Build-Your-Product.md)
instead.** `whity new` writes a working plugin with a table, an API, a screen and tests, and
`whity dev` runs it, without a copy of Whity's code. This tutorial explains the parts, inside a
checkout of whity-core started as in the [README](../../README.md#quick-start).

The finished reference implementation lives in
[`plugins/HelloWorld/`](../../plugins/HelloWorld) and its test in
[`tests/Plugins/HelloWorldPluginTest.php`](../../tests/Plugins/HelloWorldPluginTest.php).
Every code sample below is copy-paste accurate against the real
[`PluginInterface`](../../sdk/src/PluginInterface.php).

**Steps 1 to 7 are the tutorial.** You make three files, then see the plugin answer in Step 5. From
Step 8 on, the page is for looking things up when you need them. Run every command in the `whity-core`
folder, on Windows in Git Bash. The checkout already has the finished plugin, so first move it out of
the way; Step 7 says how to put it back:

```bash
mv plugins/HelloWorld ../HelloWorld-finished
```

For the bigger picture of how plugins fit into the framework (the "Plugins, Not
Forks" principle and the request runtime flow), see
[Architecture.md](./Architecture.md). For the hook event catalogue see
[HOOK_SYSTEM.md](./HOOK_SYSTEM.md); for permissions see
[PERMISSION_SYSTEM.md](./PERMISSION_SYSTEM.md).

---

## How plugins work (the 60-second version)

A plugin is a PHP class that implements
[`Whity\Sdk\PluginInterface`](../../sdk/src/PluginInterface.php) — the contract
from the standalone [`whity/plugin-sdk`](../../sdk/README.md) package (WC-162).
A plugin depends ONLY on the SDK, never on whity-core, which is what makes it
distributable across Whity-based applications. At startup (and on a hot
reload), [`PluginLoader`](../../src/Core/PluginLoader.php) scans the `plugins/`
directory, uses reflection to find every class that implements the interface,
instantiates it, and registers its capabilities:

- **routes** go into the `Router`,
- **permissions** go into the `PermissionRegistry`,
- **hooks** are subscribed on the `HookManager`,
- **migrations** are returned for the migration runner.

There is **no manual registration step** — dropping a well-formed plugin into
`plugins/` is enough for the loader to discover it.

A plugin MAY additionally implement
[`Whity\Sdk\PluginRequirementsInterface`](../../sdk/src/PluginRequirementsInterface.php)
(SDK 1.1, WC-165) to declare a required SDK constraint, a host CORE-version
constraint (`getCoreConstraint(): '>=0.2 <1.0'`, SDK 1.4 / WC-211), and inter-plugin
dependencies in composer constraint syntax (`getSdkConstraint(): '^1.1'`,
`getPluginDependencies(): ['HelloWorld' => '^1.0']`). The loader evaluates
these with composer/semver against `Whity\Sdk\Sdk::VERSION`,
`Whity\Core\CoreVersion::VERSION`, and the other plugins' versions: satisfied
plugins load in **topological dependency order**;
unsatisfied ones are **quarantined** (`failed` state, no routes/permissions/
hooks registered) with the reason visible in `GET /api/plugins`. Plugins that
declare nothing keep loading exactly as before. See the
[SDK README](../../sdk/README.md) for the versioning policy (1.0 → 1.1 → 1.2,
additive minors).

**A caret on a zero-major version pins the minor.** Before 1.0, `^0.2` means
`>=0.2.0 <0.3.0`, not "0.2 or newer", so the next minor release of core
quarantines the plugin. Write `'>=0.2 <1.0'` if you mean "0.2 or newer". The
loader warns about a constraint like this while the plugin still loads
(`Plugin <name> requires core '^0.2', and on a version below 1.0 a caret pins
the minor …`), so it shows in the log before a release breaks it.

The interface is small and explicit. These are the exact signatures you must
implement:

```php
public function getName(): string;
public function getVersion(): string;
public function getRoutes(): array;
public function getPermissions(): array;
public function getHooks(): array;
public function getMigrations(): array;
```

---

## Step 1 — Scaffold the plugin directory and namespace

Plugins live under `plugins/`. There are two supported layouts:

1. **Single file** directly under `plugins/` (e.g. `plugins/ExamplePlugin.php`).
   The loader maps it to the `Whity\Plugins\` namespace.
2. **Directory** under `plugins/` (e.g. `plugins/HelloWorld/`). The loader maps
   the **directory name to the namespace prefix**. A file at
   `plugins/HelloWorld/HelloWorldPlugin.php` therefore declares the class
   `HelloWorld\HelloWorldPlugin`, and `plugins/HelloWorld/Migrations/Foo.php`
   declares `HelloWorld\Migrations\Foo`.

We will use the directory layout because real plugins usually need more than one
file. Make the folders:

```bash
mkdir -p plugins/HelloWorld/Migrations
```

The next steps put these files in them:

```
plugins/HelloWorld/
├─ HelloWorldPlugin.php              ← implements PluginInterface
└─ Migrations/
   └─ CreateHelloGreetingsTable.php  ← optional schema migration
```

> **Namespace rule.** Because the loader derives the namespace from the
> directory name, the namespace of every class in `plugins/HelloWorld/` must
> start with `HelloWorld\`. This is how
> [`PluginLoader::resolveClassFromFile()`](../../src/Core/PluginLoader.php)
> resolves the fully-qualified class name, and how its dynamic PSR-4 autoloader
> finds the file.

---

## Step 2 — Implement `PluginInterface`

Create `plugins/HelloWorld/HelloWorldPlugin.php`. It names a migration that you add in Step 5, so the
plugin loads only after that:

```php
<?php

declare(strict_types=1);

namespace HelloWorld;

use HelloWorld\Migrations\CreateHelloGreetingsTable;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginInterface;

final class HelloWorldPlugin implements PluginInterface
{
    public function getName(): string
    {
        return 'HelloWorld';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getRoutes(): array
    {
        return [
            [
                'method' => 'GET',
                'path' => '/api/hello',
                'handler' => [$this, 'hello'],
                'requiredRole' => null,
            ],
            [
                'method' => 'GET',
                'path' => '/api/hello/admin',
                'handler' => [$this, 'adminHello'],
                'requiredRole' => 'admin',
            ],
        ];
    }

    public function getPermissions(): array
    {
        return [
            'hello:view',
            'hello:manage',
        ];
    }

    public function getHooks(): array
    {
        return [
            Events::USER_CREATING => [
                'callback' => [$this, 'onUserCreating'],
                'priority' => 10,
            ],
        ];
    }

    public function getMigrations(): array
    {
        return [
            CreateHelloGreetingsTable::class,
        ];
    }

    public function hello(Request $request): Response
    {
        return Response::json([
            'message' => 'Hello, World!',
            'plugin' => $this->getName(),
            'version' => $this->getVersion(),
        ]);
    }

    public function adminHello(Request $request): Response
    {
        return Response::json([
            'message' => 'Hello, administrator!',
            'plugin' => $this->getName(),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function onUserCreating(array $data, array $context): array
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(trim($data['email']));
        }

        $data['hello_world_greeted'] = true;

        return $data;
    }
}
```

The full reference file (with PHPDoc on every method) is
[`plugins/HelloWorld/HelloWorldPlugin.php`](../../plugins/HelloWorld/HelloWorldPlugin.php).

### Routes

`getRoutes()` returns a list of associative arrays. Each route has:

| Key            | Type      | Notes                                                                     |
| -------------- | --------- | ------------------------------------------------------------------------- |
| `method`       | `string`  | HTTP method, e.g. `GET`, `POST`.                                          |
| `path`         | `string`  | Request path **without** the API version segment, e.g. `/api/hello` — served at `/api/v1/hello`. See below. |
| `handler`      | `callable`| `function(Request $request): Response`. A `[$this, 'method']` pair works. |
| `requiredRole` | `?string` | Optional. `null` = everyone signed in to a workspace; `'admin'` = only the `admin` role. For people who aren't signed in, see [Step 12c](#step-12c--take-a-form-from-an-anonymous-visitor-sdk-167) and [12d](#step-12d--answer-a-public-get-sdk-169). |

Handlers receive a [`Request`](../../src/Core/Request.php) and **must return** a
[`Response`](../../src/Core/Response.php). Use `Response::json($data)` for JSON
and `Response::error($message, $status)` for errors. A handler that throws, or
returns something other than a `Response`, is caught by the loader's per-plugin
error boundary and turned into a safe `500` — it cannot crash the host or other
plugins.

#### Declared paths are auto-versioned

**The path you declare is not the path your route is served at.** Every plugin
route is registered through the host's versioned router
([`Router::register()`](../../src/Core/Router.php)), which inserts the API
version immediately after the first path segment:

| Declared in `getRoutes()` | Actually served at        |
| ------------------------- | ------------------------- |
| `/api/hello`              | `/api/v1/hello`           |
| `/api/acme/health`        | `/api/v1/acme/health`     |
| `/api/acme/items/{id}`    | `/api/v1/acme/items/{id}` |

So declare paths **without** `/v1`. Writing `/api/v1/acme/health` yourself gets
you `/api/v1/v1/acme/health`, which is not the path you wanted and not a path
anything will call.

The segment is `/v1` by default and comes from the `Router` constructor rather
than from your plugin, which is the point of the indirection: your routes move
with the platform's API version instead of pinning it.

**The symptom when this bites you.** You `curl` the path you declared, get a
`404`, and conclude your plugin failed to load. Check `GET /api/v1/plugins` (or
the admin Plugins screen) before you go debugging discovery — if your plugin is
listed there, it loaded fine and you are simply calling the unversioned path.
The reference plugin behaves identically: `HelloWorld` declares `/api/hello` and
answers on `/api/v1/hello`.

Core has a handful of deliberately unversioned endpoints — `/api/health`,
`/api/version`, `/api/openapi.json` — registered through a separate
`registerUnversioned()` method. That method is not part of the plugin contract:
**every** plugin route is versioned, and there is no opt-out.

### Who is calling, and in which workspace (SDK 1.87)

The host tells every route handler its context on the `Request`, the same on a
normal request and an MCP tool call:

```php
$workspace = $request->getWorkspaceId(); // null when there is none
$language  = $request->getLanguage();    // 'ar', or 'en' by default
if ($request->isAgent()) {               // or getActorKind(): person, agent, system
    return Response::error('A person has to do this.', 403);
}
```

Use `getWorkspaceId()` rather than an id from the path, query or body. On a
public form or webhook nobody is signed in, so `getActorKind()` is `null`: treat
that as an anonymous caller, not as the host.

### Permissions (`resource:action` colon notation)

`getPermissions()` returns plain permission strings. Whity Core standardises on
**`resource:action` colon notation**, validated against
`/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/` (see
[`PermissionRegistry`](../../src/Core/RBAC/PermissionRegistry.php) and
[PERMISSION_SYSTEM.md](./PERMISSION_SYSTEM.md)). Our plugin declares:

```php
'hello:view'    // resource "hello", action "view"
'hello:manage'  // resource "hello", action "manage"
```

> **Do not use dot notation** (`hello.view`). Dots are the legacy core format
> that migration `016_normalize_permission_notation` reconciles to colons.
> Plugin permissions should be colon-notation from day one.

Declared permissions are recorded in the `PermissionRegistry` under your plugin
name as the source. An administrator then assigns them to roles
(see [PERMISSION_SYSTEM.md](./PERMISSION_SYSTEM.md) for the assignment flow).

#### Checking a permission INSIDE a handler (SDK 1.16)

A route's `requiredPermission` is a flat gate: one question, answered once,
before your handler runs. When you need a second decision *inside* the handler —
"may this caller see archived rows?", "may they act on **this** record?" — ask
the host. Do **not** re-derive it in SQL: real resolution gates on active
membership, walks the OU ancestor chain and the role hierarchy, unions live
delegations, and validates the slug against the registry, so any hand-rolled
version drifts from what is actually enforced and your plugin ends up
disagreeing with the platform about the same caller.

Resolve the host's read-only resolver from the service container:

```php
use Whity\Sdk\Rbac\PermissionResolver;

public function archive(Request $request, array $params = []): Response
{
    $tenantId = TenantContext::getTenantId();
    $actor    = $request->user;
    $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
        ? $actor->profile_id
        : null;

    if ($tenantId === null || $profileId === null) {
        return Response::error('Authentication required', 403); // fail closed
    }

    $rbac = \Whity\app(PermissionResolver::class);
    if (!$rbac->hasPermission($profileId, $tenantId, 'hello:manage')) {
        return Response::error('Insufficient permissions', 403);
    }

    // …
}
```

`hasRole()` and `effectivePermissions()` are also available;
`effectivePermissions()` is exactly the set `hasPermission()` returns `true` for,
so filtering a result set in one pass can never disagree with a per-row check.

All three take an optional `$resourceType` / `$resourceId` pair, so the question
can be narrowed to **one record** instead of the whole tenant — `hasPermission()`
and `effectivePermissions()` since SDK 1.17, `hasRole()` since 1.22:

```php
if (!$rbac->hasRole($profileId, $tenantId, 'approver', 'hello:document', $docId)) {
    return Response::error('Insufficient permissions', 403);
}
```

Pass both or neither (a half-specified resource is not a resource, and collapses
to the tenant-wide answer), declare the type via `PluginResourceTypesInterface`,
and note that a record grant only ever **widens** authority — it is never a
substitute for tenant membership. Per-record role holding therefore needs no
parallel grant table of your own, and no change to core's `memberships`.
The contract is read-only — no cache invalidation, no database handle — and it
grants no authority your plugin does not already have. `\Whity\app()` throws a
`RuntimeException` if the host never registered a resolver, so an unwired host
fails closed rather than silently allowing.

The same holds for host state you resolve by class name. `\Whity\app()`
auto-instantiates only a concrete class that takes **no constructor parameters
at all** and has not declared itself
`Whity\Core\Container\HostWiredService`. Registries carry that marker, so a
missing host registration throws instead of handing you an empty catalogue —
worth knowing, because an empty registry answers every question with a
plausible "no" and your plugin would deny access for a permission it had itself
declared. If your own plugin ships a registry that is only meaningful once
filled at boot, implement the marker on it too.

### Hooks

`getHooks()` maps an **event name** to a subscription. A subscription may be:

- a bare callable: `'event' => [$this, 'method']`, or
- a structured array: `'event' => ['callback' => [$this, 'method'], 'priority' => 10]`, or
- a list of either of the above (to register several listeners on one event).

Lower `priority` numbers run first (default `10`). See the
[Hooks section](#step-4--add-a-hook-that-runs-before-user-creation) below for
the full walkthrough.

### Observe-only listeners

Add `'observe' => true` when a listener only needs to know that something happened
(since SDK 1.89):

```php
public function getHooks(): array
{
    return [
        Events::USER_MEMBERSHIP_ADDED => [
            'callback' => [$this, 'onMemberAdded'],
            'observe' => true,
        ],
    ];
}

public function onMemberAdded(array $data, array $context): void
{
    // Sync your own records. Nothing you return or change reaches the host.
}
```

The host ignores what the listener returns, and changes to its copy of the payload
reach nobody. It cannot refuse the operation either: a `HookVetoException` thrown from
it is logged and the operation carries on. Any other exception is handled as for every
listener. Priority still applies, so give an observer a high number to run after the
listeners that can change the payload.

### What a listener may change

Most events ignore what a listener returns. Only these use it, and only these fields:

| Event | Fields the host reads back |
|---|---|
| `tenant.creating` | `name`, `slug` |
| `role.creating` | `name`, `description`, `permissions` |
| `ou.creating` | `name`, `parent_id`, `description`, `slug`, `ou_type_id` |
| `navigation.register` | `items` |
| `document.issuing`, in a pre-issue check (`check_only` is true) | `checks` |
| `time_window.close_report` | `unfinished` |
| `rbac.resource_grant.verify_resource` | `exists` |
| `membership.customer_inviting` | `annotations` |

A listener on these events can still be observe-only, but then it contributes nothing.
Every other event treats a returned payload as if nothing was returned. Refusing an
operation with `HookVetoException` is a separate mechanism, documented on the events
that honour it.

### Migrations

`getMigrations()` returns an array of migration **class names (FQCNs)**. See
[Step 5](#step-5--ship-a-migration).

---

### Declare what you use, and reach your tables through the context (SDK 1.151)

Implement `Whity\Sdk\Contribute\PluginCapabilitiesInterface` to say which
context services your plugin uses and which of your own tables it reaches
(#1693). Your `PluginContext` scope then gives you only those; anything else
throws `ServiceNotDeclared`. The operator sees the list under your plugin
(`capabilities` in `GET /api/plugins`).

```php
use Whity\Sdk\Context\Service;
use Whity\Sdk\Contribute\PluginCapabilitiesInterface;

final class NorthwindPlugin implements PluginInterface, PluginCapabilitiesInterface
{
    public function getServices(): array
    {
        return [Service::SETTINGS, Service::JOBS, Service::DATABASE];
    }

    public function getTables(): array
    {
        return ['northwind_orders'];   // created by your migrations, with a tenant_id column
    }
}

$db = \Whitypp(PluginContext::class)->for($this)->database();
$db->insert('northwind_orders', ['ref' => 'A-1', 'status' => 'open']);
$open = $db->select('northwind_orders', ['status' => ['open', 'held']], ['ref' => 'asc'], 50);
$db->update('northwind_orders', ['status' => 'paid'], ['ref' => 'A-1']);
```

The host adds `tenant_id = <this workspace>` to every condition and sets it on
every insert; you never write `tenant_id`, and a call that names it, names a
table you didn't declare, uses a column name that isn't plain, or runs with no
workspace in scope is refused with `TableRefused`. A core table, or one another
plugin declared first, is dropped from your declaration with a logged warning.
Conditions are equals, `null` (IS NULL) or a list (IN). For joins, ranges and
aggregates write your own SQL as before, with its own `tenant_id` predicate.

A plugin that doesn't implement the interface keeps every service until 2.0,
which makes the declaration required. People's calendars (1.285) and documents (1.285) need it today. It is least privilege inside the host,
not a sandbox: plugin PHP runs in the host's process, and store review is what
checks a plugin keeps to its declaration.

### A query has a time limit in a web request

In a web request one query may run for 25 seconds and wait 5 seconds for a lock. Then Postgres
stops it and you get a `PDOException` with SQLSTATE `57014` (too long) or `55P03` (lock). You
don't have to catch it: the person reads "This took too long, so we stopped it. Try again in a
moment." in their language, and the server's log names your route and the limit. If you do catch
it and answer with a 5xx, they read the same sentence.

If you answer with a file, read everything from the database before you return the response. A
query that is stopped while a `StreamedResponse` is being sent leaves a file that looks complete.

Work that takes longer belongs in a [background job](#step-10--run-work-in-the-background-async-jobs-sdk-128),
which these limits don't touch. Your migrations have the command line's limits: 30 minutes for a
statement, 5 seconds for a lock. Whoever runs the server sets both with `WEB_QUERY_TIMEOUT` and
`WEB_LOCK_TIMEOUT`.

### Logs, errors, route limits and install callbacks (SDK 1.152)

From the plugin context (#1686):

```php
$ctx = \Whitypp(PluginContext::class)->for($this);
$ctx->log()->warning('Provider answered late', ['provider' => 'polar', 'ms' => 4200]);

try {
    $this->sync();
} catch (ProviderDown $e) {
    $ctx->errors()->report($e, ['provider' => 'polar']);   // a caught error someone should see
}
```

Both pass everything through core's error scrubber (secrets, tokens, emails
and keys whose names suggest a secret are replaced) and the host tags each
record with your plugin and the workspace; you can't set those. Neither throws.
An exception your route or job lets escape is captured by the host already.

Limit a route with `'rateLimit' => 30` in its `getRoutes()` entry: 30 calls a
minute per person (per address when signed out), then 429 with `Retry-After`,
before your handler runs. It adds to the deployment's own limits.

Implement `Whity\Sdk\PluginInstallLifecycleInterface` to hear once per version
that the plugin was installed (`onInstalled($version)`) or upgraded
(`onUpgraded($from, $to)`), after your migrations ran, with no workspace. A
throw is logged and the call is made again next time, so make both idempotent.
Per-workspace set-up belongs in `PluginWorkspaceLifecycleInterface`.

A plugin with tables of its own should implement
`Whity\Sdk\Contribute\WorkspaceExportPart` (SDK 1.244), so an owner who presses
"Download everything" gets its data too. Write each table with
`$export->records('orders', $rows)`, from a generator when it can be large, and
say what you leave out with `leftOut()`. Only this workspace's rows, no secrets,
and nothing an owner can't read in Whity. Without it, the copy says that your
plugin's data is missing.

## Step 3 — Discovery and auto-loading

Nothing to do in this step; it says what Whity does with your file.

You do not register the plugin anywhere. When the application boots,
[`PluginLoader::load()`](../../src/Core/PluginLoader.php) does the work:

1. **Namespace mapping.** For every direct subdirectory of `plugins/`, the
   loader registers a dynamic PSR-4 mapping (`HelloWorld\` → that directory) so
   classes resolve without touching `composer.json`.
2. **Discovery.** It scans recursively, `require`s each PHP file, and uses
   reflection (`ReflectionClass::implementsInterface(PluginInterface::class)`)
   to keep only real plugin classes. Anything that does not implement the
   interface is skipped with a logged warning.
3. **Registration.** Each plugin is instantiated and its routes, permissions,
   and hooks are wired into the core services.

Because resolution is directory-driven, the **only requirement** for discovery
is that your class lives at the right path with the matching namespace and
implements the interface. `HelloWorld\HelloWorldPlugin` at
`plugins/HelloWorld/HelloWorldPlugin.php` satisfies this.

> **Static analysis tip.** Plugins are autoloaded at runtime by the
> `PluginLoader`, not by Composer, so static tools cannot see them by default.
> This repo's [`phpstan.neon`](../../phpstan.neon) adds `scanDirectories:
> [plugins]` so PHPStan can resolve plugin symbols referenced from tests. You do
> not need to add anything to `composer.json` for the plugin to run.

### Hot reload

On FrankenPHP persistent workers a single `PluginLoader` survives many requests.
[`PluginLoader::reload()`](../../src/Core/PluginLoader.php) fingerprints the
plugin tree (mtime + size) and, when it changes, unregisters the old
capabilities and re-registers from disk. **Adding** or **removing** a plugin is
picked up in-process on the next reload without restarting the worker.

**Editing** an already-loaded plugin is different: a PHP class cannot be
redefined inside a live worker. So in development `reload()` detects the content
change, invalidates the file's opcache entry, and requests a **worker recycle**;
the worker finishes the current request on the old code, then breaks the loop so
FrankenPHP respawns a fresh worker that recompiles the new source (WC-212).
Outside development a changed-on-disk plugin never starts executing without a
deploy/restart.

---

## Step 4 — Add a hook that runs before user creation

The file from Step 2 already has this hook; this step explains it. A **hook** is a function of yours
that Whity calls when something happens.

Whity Core dispatches lifecycle hooks at well-defined points. The one that runs
**immediately before a user is inserted** is the real, currently-dispatched
event **`user.creating`**, fired by
[`UsersApiHandler`](../../src/Api/UsersApiHandler.php):

```php
// src/Api/UsersApiHandler.php (core)
try {
    $this->hookManager->dispatch('user.creating', [
        'email' => $email,
        'role_id' => $roleId,
    ]);
} catch (HookVetoException $e) {
    return Response::error('Cannot create user: blocked by an installed plugin', 409, ['reason' => $e->reason()]);
}
```

Since SDK 1.70 `user.creating` is **read-only**. Listeners receive `email` and
`role_id` plus the execution context. The core ignores what they return, so a
listener cannot change the new user's email or role; the role was already
checked against the person creating the user. So the email change in our example has no
effect: it only shows what a hook looks like. To refuse the create, throw
`Whity\Sdk\Hooks\HookVetoException`: nothing is written and the caller gets
`409 Conflict` with your `reason()`. The password is never in any hook payload.
Our plugin subscribes to it:

```php
public function getHooks(): array
{
    return [
        'user.creating' => [
            'callback' => [$this, 'onUserCreating'],
            'priority' => 10,
        ],
    ];
}

public function onUserCreating(array $data, array $context): array
{
    // Read-only hook: this changes only the listener's own copy.
    if (isset($data['email']) && is_string($data['email'])) {
        $data['email'] = strtolower(trim($data['email']));
    }

    // Stamp the payload so the effect is observable.
    $data['hello_world_greeted'] = true;

    return $data; // ALWAYS return the payload from a sync hook.
}
```

Key points (all enforced by the real
[`HookManager`](../../src/Core/Hooks/HookManager.php)):

- **Signature:** `function(array $data, array $context): array`. `$context`
  carries `tenant_id` and `timestamp`, injected automatically — use it for
  tenant-safe logic.
- **Return the array.** A sync hook that returns a non-array leaves the payload
  unchanged; returning the modified array is how you participate in the filter.
- **Priority** controls ordering when multiple listeners share an event (lower
  runs first; default `10`).
- **Payloads are scalar-only.** Pass strings/ints/bools, not objects.

> **Other lifecycle events.** `user.created` (sync, after insert),
> `user.created.async` (queued), and the equivalent `role.*`, `tenant.*`, and
> `ou.*` events are all dispatched by the core API handlers. The full list is in
> [HOOK_SYSTEM.md](./HOOK_SYSTEM.md#events-fired-by-the-core). If you need a
> hook point that the core does not yet dispatch, that dispatch call must be
> added in core first — do not subscribe to an event name that is never fired.

---

## Step 5 — Ship a migration

A **migration** is a small class that makes or changes a table in the database.

`getMigrations()` returns migration class FQCNs. A migration implements the
SDK contract [`Whity\Sdk\MigrationInterface`](../../sdk/src/MigrationInterface.php)
(WC-162): instance `up()` and `down()` methods that each receive a live `\PDO`
connection — so the migration, like the rest of the plugin, depends only on
the SDK.

> **Executed by the runner (WC-164):** `php public/index.php migrate run`
> collects every plugin's declared migrations and executes the pending ones
> after the core migrations — each inside an explicit transaction, recorded in
> `core_schema_migrations` under the per-plugin namespace
> `plugin:<PluginName>:<MigrationClass>`. `migrate status` lists them and
> `migrate rollback` runs your `down()`. Keep statements idempotent
> (`IF NOT EXISTS` / `IF EXISTS`): re-runs and adopting hand-created schema
> are then safe by construction.

Create `plugins/HelloWorld/Migrations/CreateHelloGreetingsTable.php`:

```php
<?php

declare(strict_types=1);

namespace HelloWorld\Migrations;

use Whity\Sdk\MigrationInterface;

final class CreateHelloGreetingsTable implements MigrationInterface
{
    public function up(\PDO $pdo): void
    {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS hello_greetings (
                id SERIAL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                message VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT NOW()
            )
        ');

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_hello_greetings_tenant_id ON hello_greetings(tenant_id)'
        );
    }

    public function down(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS hello_greetings');
    }
}
```

Keep statements idempotent (`IF NOT EXISTS` / `IF EXISTS`) so the migration is
safe to re-run, and always scope tenant data with a `tenant_id` column.

### When `down()` should not lose records (SDK 1.285)

`down()` runs for two reasons: an operator goes back a version, or the plugin was
uninstalled and the 30 days Whity keeps its data are over. You may refuse the first
while there are records. Never refuse the second: the person chose to remove the
plugin, and a refusal leaves its data behind. `removingData()` tells them apart:

```php
public function down(\PDO $pdo): void
{
    $ctx = \Whity\app(\Whity\Sdk\PluginContext::class)->for(new \HelloWorld\HelloWorldPlugin());
    $kept = (int) $pdo->query('SELECT COUNT(*) FROM hello_greetings')->fetchColumn();
    if ($kept > 0 && !$ctx->removingData()) {
        throw new \RuntimeException("{$kept} greetings would be lost. Nothing was removed.");
    }
    $pdo->exec('DROP TABLE IF EXISTS hello_greetings');
}
```

Each migration's `down()` is its own transaction. If a clean-up stops halfway, the
next run carries on with the steps that are left.

### See it work

Restart Whity so it loads the new plugin, wait until it answers again, and run the migration:

```bash
docker compose restart frankenphp
docker compose up -d --wait frankenphp
docker compose exec -T frankenphp php public/index.php migrate run
```

Sign in as the development administrator and call your endpoint. Note the `/v1` in the address:

```bash
curl -c cookies.txt -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' -d '{"email":"admin@example.com","password":"admin123"}' http://localhost:8000/api/v1/login
curl -b cookies.txt http://localhost:8000/api/v1/hello
```

It answers `Hello, World!`. Without the cookie it answers `401`, because a plugin's routes need a
signed-in person unless the route is declared public.

### Adding a column later — don't hand-write the driver branch

`CREATE TABLE IF NOT EXISTS` and `CREATE INDEX IF NOT EXISTS` parse on both
PostgreSQL and SQLite. `ALTER TABLE … ADD COLUMN IF NOT EXISTS` does **not** —
it is a PostgreSQL extension SQLite rejects. So the first time you add a column
to a table you already shipped, the idempotency rule above stops being free and
you need an existence check, which is dialect-specific.

Do not write that check. Use the SDK's
[`Whity\Sdk\Schema\MigrationSchema`](../../sdk/src/Schema/MigrationSchema.php)
trait (SDK 1.23):

```php
use Whity\Sdk\MigrationInterface;
use Whity\Sdk\Schema\MigrationSchema;

final class AddArchivedAtToAcmeItems implements MigrationInterface
{
    use MigrationSchema;

    public function up(\PDO $pdo): void
    {
        $this->addColumnIfMissing($pdo, 'acme_items', 'archived_at', 'TIMESTAMP NULL');
    }

    public function down(\PDO $pdo): void
    {
        $this->dropColumnIfExists($pdo, 'acme_items', 'archived_at');
    }
}
```

`addColumnIfMissing()` / `dropColumnIfExists()` state the shape you want and
leave no branch at the call site. The predicates behind them are available too,
with the same signatures the hand-written versions usually have, so adopting the
trait is deleting a private method and adding a `use` line:

| Method | Answers |
| --- | --- |
| `tableExists($pdo, $table)` | Is there a base table of this name? (Views are not tables.) |
| `columnExists($pdo, $table, $column)` | Does the table have this column? (`false` if the table is absent.) |
| `indexExists($pdo, $index)` | Is there an index of this name? |
| `tableColumns($pdo, $table)` | The table's columns, lowercased, in declaration order. |
| `addColumnIfMissing($pdo, $table, $column, $definition)` | Adds it if absent; returns whether it added. |
| `dropColumnIfExists($pdo, $table, $column)` | Drops it if present; returns whether it dropped. |

Not writing this yourself buys more than the keystrokes. The usual hand-written
PostgreSQL query filters on `table_name` alone, with no schema predicate, so it
answers for a same-named table in **any** schema; and `information_schema` is
privilege-filtered, so a table your role cannot see reads as absent and the
migration tries to create it again. The SDK version reads `pg_catalog` and
confines every lookup to the connection's own search path. Both engines answer
case-insensitively, so your constants' casing cannot change the answer per
engine.

If you are not inside a migration instance — a repair command, a test — call
[`Whity\Sdk\Schema\SchemaInspector`](../../sdk/src/Schema/SchemaInspector.php)
statically; the trait is a thin forward to it. Identifiers are validated
(`[A-Za-z_][A-Za-z0-9_]*`, ≤ 63 chars) because they cannot be bound as
parameters; `$definition` is raw DDL you author and is never a place for a
runtime value. An unsupported driver is refused loudly rather than guessed at.

---

## Step 5b — Writes: upserts and numbering

### Upserts — let the tenant key be added for you

`INSERT … ON CONFLICT … DO UPDATE … RETURNING` is the statement plugins write
most, and the one with the most expensive way to get it slightly wrong. Writing
`ON CONFLICT (client_uuid)` where you meant `ON CONFLICT (tenant_id,
client_uuid)` stops the upsert being a per-tenant operation: another tenant's
insert finds **your** row, takes the `DO UPDATE` branch, and overwrites it. The
unique index will not object if it does not lead with `tenant_id`, and the
tenant-predicate scanner will not either — the statement *does* mention
`tenant_id`, in the value list.

[`Whity\Sdk\Sql\Upsert`](../../sdk/src/Sql/Upsert.php) (SDK 1.24) takes the
tenant id as its own required argument, writes it into the inserted columns
**and** prepends it to the conflict target, so the unscoped form cannot be
expressed:

```php
use Whity\Sdk\Sql\Upsert;

$row = Upsert::tenantScoped(
    $pdo,
    'acme_items',
    $tenantId,
    ['client_uuid' => $uuid, 'name' => $name, 'status' => 'active'],
    ['client_uuid'],       // tenant_id is prepended for you
    ['name', 'status'],    // what a conflict overwrites; null = everything above
    ['id', 'version']      // RETURNING; ['*'] by default, [] to omit
);
```

- An **empty** update list means `DO NOTHING`. When the conflict then fires,
  both engines return **no row**, so `null` means "already there" — not
  "failed". Read that twice; it is the trap.
- For a table with no tenant column (a declared-global counter or catalogue),
  use `Upsert::unscoped()`. The name is the declaration, and unlike an omission
  a reviewer can grep for it.
- Nothing is hidden: `Upsert::buildSql()` returns the exact statement, so you can
  log it, assert on it, or paste it into `psql`.
- Your unique index must actually lead with the tenant column, or the engine
  will refuse the conflict target. That is the schema telling you the truth.

### Numbering — don't build a counter, ask for a number

Do **not** write this:

```php
$current = /* SELECT value FROM my_counters WHERE name = 'invoice' */;
/* UPDATE my_counters SET value = :next … */
return $current + 1;
```

Two clients read `3`. Two clients write `4`. Two documents whose entire purpose
is to be uniquely numbered come out numbered the same, and nothing errors.

The host allocates numbers for you, so there is no table to migrate and no SQL
to get wrong. Resolve
[`Whity\Sdk\Sql\SequenceAllocator`](../../sdk/src/Sql/SequenceAllocator.php)
from the container:

```php
$sequences = \Whity\app(\Whity\Sdk\Sql\SequenceAllocator::class);

$number = $sequences->next($tenantId, 'invoice');          // 1, then 2, then 3 …
$block  = $sequences->nextBlock($tenantId, 'import', 50);  // ['first' => 4, 'last' => 53]
$now    = $sequences->peek($tenantId, 'invoice');          // read without allocating
$cursor = $sequences->nextPlatformWide('acme:change_seq'); // one series for the whole instance
```

Counters are keyed per tenant **and** per name, and are created on first use.
Name them with your plugin's prefix (`acme:invoice`) if a collision with another
plugin's `invoice` would matter to you.

**Guaranteed:** no two successful calls for the same `(tenant, name)` ever
return the same number, under any concurrency, on PostgreSQL and on SQLite.

**Not guaranteed:** gaplessness. Allocation joins your transaction, so a
rollback releases the number — and a concurrent caller that already took the
next one leaves a hole. Unique, monotonic, may skip. If you need a legally
gapless series, that is a domain problem solved with a compensating record, not
an allocation problem.

`peek() + 1` is not a way to get the next number. That is the bug again.

---

## Step 6 — Test the plugin

Plugin tests live under `tests/` and run in the standard PHPUnit suite. Because
plugin classes are not in Composer's PSR-4 map, `require_once` the plugin file
at the top of the test so PHPUnit can instantiate the class directly.

The checkout's [`tests/Plugins/HelloWorldPluginTest.php`](../../tests/Plugins/HelloWorldPluginTest.php)
tests the finished plugin, which does more than yours. Replace what is in it with this shorter test:

```php
<?php

declare(strict_types=1);

namespace Tests\Plugins;

use HelloWorld\HelloWorldPlugin;
use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Http\Request;
use Whity\Sdk\PluginInterface;

require_once dirname(__DIR__, 2) . '/plugins/HelloWorld/HelloWorldPlugin.php';

final class HelloWorldPluginTest extends TestCase
{
    public function testImplementsInterfaceAndExposesPublicRoute(): void
    {
        $plugin = new HelloWorldPlugin();
        $this->assertInstanceOf(PluginInterface::class, $plugin);

        $routes = $plugin->getRoutes();
        $this->assertSame('GET', $routes[0]['method']);
        $this->assertSame('/api/hello', $routes[0]['path']);
    }

    public function testUserCreatingHookNormalisesEmail(): void
    {
        $result = (new HelloWorldPlugin())->onUserCreating(
            ['email' => '  Alice@Example.COM ', 'password' => 'secret', 'role_id' => 2],
            ['tenant_id' => 1, 'timestamp' => time()]
        );

        $this->assertSame('alice@example.com', $result['email']);
        $this->assertTrue($result['hello_world_greeted']);
    }

    public function testLoaderDiscoversPluginAndRegistersRoute(): void
    {
        // Point the loader at the real plugins/ dir; assert only on HelloWorld
        // so the test tolerates other plugins being present.
        $loader = new PluginLoader(
            dirname(__DIR__, 2) . '/plugins',
            $router = new Router(''), // no /v1, so the paths are the ones you declared
            $permissions = new PermissionRegistry(),
            $hooks = new HookManager()
        );
        $loader->load();

        $this->assertNotNull($router->match(new Request('GET', '/api/hello')));
        $this->assertTrue($permissions->exists('hello:view'));
        $this->assertNotEmpty($hooks->getListeners('user.creating'));
    }
}
```

Run it (Docker, no native PHP required; in Git Bash on Windows, put `MSYS_NO_PATHCONV=1` in front):

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.4-cli php vendor/bin/phpunit tests/Plugins/HelloWorldPluginTest.php
```

It ends with `OK`. Without a file name the command runs every test of Whity, and some of those need the
finished plugin.

Static analysis:

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.4-cli \
    php -d memory_limit=1G vendor/bin/phpstan analyse plugins/HelloWorld
```

The reference test verifies the interface contract, both routes, colon-notation
permissions, the migration registration, the `hello()` handler response, and
the `user.creating` hook both directly and via `HookManager::dispatch()`.

---

## Step 7 — Enable / disable via the plugin management API

Plugins are administered through the `/api/plugins` surface
([`PluginsApiHandler`](../../src/Api/PluginsApiHandler.php), wired in
[`public/index.php`](../../public/index.php)). Each endpoint is gated by its OWN
per-action permission (WC-218); the constants live on
[`CorePermissions`](../../src/Core/RBAC/CorePermissions.php). The seeded `admin`
role holds all six out of the box (migration 013).

A plugin runs for every workspace, so everything except the list also needs the **platform
operator**: someone signed in to the System workspace. An administrator of any other workspace gets
`403`, whatever their permissions.

| Method & path                       | Required permission  | Action                                               |
| ----------------------------------- | -------------------- | ---------------------------------------------------- |
| `GET  /api/plugins`                 | `plugins:read`       | List plugins with name, version, status, and counts. |
| `POST /api/plugins/{name}/enable`   | `plugins:enable`     | Enable a plugin by name.                             |
| `POST /api/plugins/{name}/disable`  | `plugins:disable`    | Disable a plugin (unregisters its routes & hooks).   |
| `POST /api/plugins/{id}/re-enable`  | `plugins:enable`     | Re-enable a disabled plugin by id.                   |
| `POST /api/plugins/{id}/uninstall`  | `plugins:uninstall`  | Uninstall a plugin (disable, roll back, remove).     |
| `POST /api/plugins/reload`          | `plugins:reload`     | Reload plugins from disk.                            |

> `plugins:upload` is also defined and seeded; its upload route lands in a later slice.

Sign in to System. The development stack makes this account; the values are `INITIAL_SYSTEM_ADMIN_EMAIL`
and `INITIAL_SYSTEM_ADMIN_PASSWORD`:

```bash
curl -c operator.txt -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' -d '{"email":"system@whity.local","password":"systemadmin123"}' http://localhost:8000/api/v1/login
```

List the plugins, then disable and re-enable HelloWorld:

```bash
curl -b operator.txt http://localhost:8000/api/v1/plugins
curl -b operator.txt -H 'X-Requested-With: XMLHttpRequest' -X POST http://localhost:8000/api/v1/plugins/HelloWorld/disable
curl -b operator.txt -H 'X-Requested-With: XMLHttpRequest' -X POST http://localhost:8000/api/v1/plugins/HelloWorld/enable
```

Disabling unregisters the plugin's routes (so `GET /api/v1/hello` answers `404`)
and removes its hook subscriptions; re-enabling restores them from the retained
instance without a disk reload. The loader also tracks a per-plugin lifecycle
(`Loaded` → `Active` → `Disabled`/`Failed`) that the list endpoint reports.

This lifecycle state is **per-worker**, but the disable/enable change is
**persisted to disk** (a `.php.disabled` rename for single-file plugins, a
`.disabled` sentinel file for directory plugins) so every FrankenPHP worker
converges on the same state on its next reload or restart. For the full
cross-worker propagation model and the operator restart contract, see
[Plugin-Operations.md](./Plugin-Operations.md).

### Put the finished plugin back

```bash
rm -r plugins/HelloWorld
mv ../HelloWorld-finished plugins/HelloWorld
git checkout tests/Plugins/HelloWorldPluginTest.php
rm cookies.txt operator.txt
docker compose restart frankenphp
```

---

## Step 8 — Contribute an admin screen (frontend feature descriptors, SDK 1.2)

Since SDK 1.2 (WC-169) a plugin can declare admin-UI screens the host renders
**with zero per-app frontend code**. Implement the optional sibling interface
`Whity\Sdk\PluginFrontendInterface` next to `PluginInterface`:

```php
use Whity\Sdk\PluginFrontendInterface;

final class HelloWorldPlugin implements PluginInterface, PluginRequirementsInterface, PluginFrontendInterface
{
    public function getFrontendFeatures(): array
    {
        return [[
            'id' => 'hello-greetings',          // unique kebab-case slug
            'label' => 'Greetings',             // menu / screen title
            'icon' => 'message-circle',         // tabler icon (optional)
            'group' => 'plugins',               // nav group (optional)
            'order' => 10,                      // nav order (optional)
            'screen' => 'crud',                 // 'crud' | 'custom'
            'resource' => [
                'basePath' => '/api/hello/greetings',
                'titleField' => 'message',      // names a row in confirmations
            ],
            'requiredPermission' => 'hello:view',
        ]];
    }
}
```

What the host does with it:

- **Navigation**: every validated descriptor gets a sidebar entry automatically
  (`/admin/x/{id}`) via the `navigation.register` chain — `navigation.register`
  itself remains available for bespoke links.
- **Your own nav group** (#2887): put `'navGroup' => ['label' => ['en' =>
  'Assessment', 'ar' => 'التقييم'], 'after' => 'overview']` on one descriptor
  of a `group` and the menus show that heading in the reader's language, with
  the group right after Home instead of below Settings. `after` names any
  group, core's or another of yours; leave it out to keep the group at the end.
  Core's own groups can't be renamed.
- **A count beside the entry** (SDK 1.296): `'count' => ['apiPath' =>
  '/api/orders/waiting']` names one of your GET routes, under the screen's own
  permission. It answers `{"data": {"count": 3, "urgent": true}}` for the
  person asking and the menus show the number; `urgent` turns it red. It is
  asked again on every page change, so keep it to one quick query.
- **Screens kept out of the menus** (#2888): `'nav' => false` on a record or
  detail screen you open from a list. It keeps its address and permission,
  it just isn't a menu item or a page in Ctrl+K.
- **`screen: 'crud'`**: the host renders a schema-driven list/create/edit/delete
  screen for `resource.basePath`, derived at runtime from the published
  OpenAPI spec (declare route `schema`s — see Step 2 — or the screen has
  nothing to derive). Columns, form fields, required flags, enum selects and
  max lengths all come from your declared components.
- **`screen: 'custom'`**: the host app registers a bespoke component for your
  id in its UI registry (`web/lib/plugin-ui-registry.tsx`):
  `registerPluginScreen('my-feature', MyScreen)` in a single app-level file.
  A registered component also OVERRIDES a `crud` screen — that is the
  documented per-app override slot for bespoke UIs (e.g. graph views).

Security model (all fail-closed, validated at load; an invalid descriptor is
dropped with a logged warning and the plugin still loads):

- `requiredPermission` must be a permission the plugin genuinely OWNS: declared
  in its own `getPermissions()`, not a core permission name, and not a name an
  earlier-loaded plugin declared first. Descriptors are UI metadata — they
  grant nothing.
- `GET /api/frontend/features` is the host's descriptor surface and only
  returns features whose `requiredPermission` the **caller** holds
  (server-side `RoleChecker`, fail-closed on unresolved tenant).
- For `crud` screens, `resource.basePath` must be a GET route the plugin
  **actually registered** (a route refused for colliding with a core path
  does not count — first registration wins, plugins load after core), and
  that route's own `requiredPermission` must EQUAL the descriptor's, so the
  menu gate and the data gate can never diverge.
- Route-level `requiredPermission` on plugin routes is enforced by the host's
  RBAC middleware since SDK 1.2; a malformed declaration means the route is
  NOT registered (never served unprotected).
- Grants are persisted RBAC rows: ship a migration that seeds your permissions
  and grants them (see `plugins/HelloWorld/Migrations/GrantGreetingsPermissionsToAdmin.php`
  for the idempotent, reversible pattern).

The full working reference is the HelloWorld plugin: greetings CRUD routes with
typed schemas, the descriptor above, and both migrations.

### An embedded screen that calls its own API (SDK 1.150)

A `screen: 'embed'` page runs in a sandboxed frame with no origin of its own,
so a `fetch()` from it reaches the API with no session. Since SDK 1.150 (#1688)
it calls the plugin's own routes through the app instead. Put the bridge in the
page and use the `whity` global it defines:

```php
use Whity\Sdk\Frontend\FrameBridge;

public function designer(Request $request): Response
{
    $nonce = bin2hex(random_bytes(16));
    $html = '<!doctype html><html><body><ul id="parts"></ul>'
        . '<script nonce="' . $nonce . '">' . FrameBridge::script() . '</script>'
        . '<script nonce="' . $nonce . '">'
        . 'whity.ready().then(() => whity.request("GET", "/api/bom/parts"))'
        . '.then(r => { if (r.ok) { /* draw r.body */ whity.resize(); } });'
        . '</script></body></html>';

    return new Response(200, $html, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; frame-ancestors 'self'",
    ]);
}
```

- `whity.request(method, path, body?)` answers `{ ok, status, body }`. The app
  makes the call with a five-minute token bound to **your plugin's routes**,
  never with the person's cookies; the route's `requiredPermission` is checked
  against the person as usual. A core route or another plugin's route answers
  401, so ask core for data on the server side, before you render.
- `whity.ready()` gives `{ locale, dateLocale, dir, theme, apiBase }` so the page
  can match the app's language, direction and light or dark theme. Write dates
  with `new Intl.DateTimeFormat(ctx.dateLocale, …)` (SDK 1.262) and they read like
  the app's, Arabic month names included.
- `whity.resize()`, `whity.navigate('/admin/x/…')` (app pages only) and
  `whity.toast(message, 'success' | 'error' | 'warning' | 'info')`.
- Keep the frame on your own pages. The app answers whatever page the frame
  shows, so sending it to another site hands that site the same bridge.

Prefer `screen: 'blocks'` when the block vocabulary can say it: it needs no
bridge and inherits the app's theme, direction and every renderer improvement.

---

### Screens for your customers (SDK 1.174)

A workspace's customers sign in to their own **customer area** at `/@handle` (design section 41). Your plugin can add a tab, a card on their Home, or a page there with `Contribute\PluginCustomerScreensInterface`. `plugins/MyCourses` is the working reference: a Courses tab with a count, a "Continue learning" card and a full-screen lesson player.

1. **List the permissions that only ever reach the caller's own records** in `PluginCustomerPermissionsInterface::getCustomerPermissions()`. A screen needs one of them, and a customer sees it while their role holds it.
2. **Mark the routes your screens use** `'customer' => true`, with that `requiredPermission`. The area calls your plugin only with a five-minute token for the workspace in the address, and that token opens these routes and nothing else. A screen that reads or writes any other route is dropped.
3. **Scope by the customer the host names.** `Http\CustomerCall::from($request)` gives the profile, the workspace and the customer's contact ids. Filter every query by them, and answer another customer's id with 404, like one that does not exist:

```php
$call = CustomerCall::from($request);
if ($call === null) {
    return Response::error('Not found', 404);
}
// ... WHERE tenant_id = :workspace AND contact_id IN (...$call->contactIds)
```

4. **Declare the screens** in `getCustomerScreens()`: `placement` `tab`, `home` (blocks only) or `page`; `screen` `blocks` or `embed` (`fullScreen` for a player); optional `count` (`{"count": n}`), `icon` and `order`. An embed's frame gets `audience: 'customer'` and the workspace's `brand` from `whity.ready()`.
5. **Prove it** with `Testing\CustomerIsolationTestCase`: call each customer route as one customer with another customer's ids and expect 404 (`tests/Plugins/MyCoursesCustomerIsolationTest.php`).

Staff can still call your customer routes with their session; then there is no `CustomerCall`, and their permission decides as usual.

## Step 9 — Expose plugin routes as MCP tools

Plugin routes become MCP tools automatically. No extra interface needs to be
implemented.

[`ToolDeriver`](../../src/Mcp/Tools/ToolDeriver.php) reads the live `Router`
at `tools/list` call time (not at construction), so any route your plugin
registers in `getRoutes()` is picked up without any additional work on your
part. The only requirement is that the route carries a non-empty `schema` array
— routes without a `schema` are silently skipped.

### Tool names (operationId)

The tool name presented to AI clients is taken from `schema['operationId']`
when that key is a non-empty string. When it is absent, a name is derived
automatically:

```text
toolName = strtolower(method) . '_' . slug(path)
```

where `slug` replaces non-alphanumeric characters with underscores. Set an
explicit `operationId` to give AI clients a stable, human-readable name:

```php
public function getRoutes(): array
{
    return [
        [
            'method'  => 'GET',
            'path'    => '/api/hello/greetings',
            'handler' => [$this, 'listGreetings'],
            'schema'  => [
                'operationId' => 'listGreetings',         // stable tool name
                'summary'     => 'List greetings',        // tool description
                'parameters'  => [
                    [
                        'name'        => 'page',
                        'in'          => 'query',
                        'required'    => false,
                        'description' => 'Page number',
                        'schema'      => ['type' => 'integer'],
                    ],
                ],
            ],
        ],
        [
            'method'  => 'POST',
            'path'    => '/api/hello/greetings',
            'handler' => [$this, 'createGreeting'],
            'schema'  => [
                'operationId' => 'createGreeting',
                'summary'     => 'Create a greeting',
                'request'     => 'GreetingCreateRequest',  // component name
                'components'  => [
                    'GreetingCreateRequest' => [
                        'type'       => 'object',
                        'properties' => [
                            'message' => ['type' => 'string', 'description' => 'Greeting text'],
                        ],
                        'required'   => ['message'],
                    ],
                ],
            ],
        ],
    ];
}
```

### inputSchema construction

`ToolDeriver` builds the `inputSchema` that AI clients receive by merging:

1. **Path parameters** — extracted automatically from `{name}` or
   `{name:constraint}` segments. Always required.
2. **Query parameters** — declared in `schema['parameters']` with
   `in: query`. Include `required`, `description`, and `schema` on each entry.
3. **Request body** — declared in `schema['request']` as either a component
   name (string, resolved from `schema['components']` on the route or from
   the global components map) or an inline schema array.

For `POST`, `PUT`, and `PATCH` routes, `ToolDeriver` emits a lint warning via
`error_log()` when no request body schema can be resolved. The tool is still
derived, but AI clients receive no parameter guidance for body fields.

### RBAC on MCP tools

`requiredRole` and `requiredPermission` on your route declaration flow through
to MCP automatically:

- **`tools/list` filtering** — protected tools are hidden from callers who
  lack the required grant.
- **`tools/call` enforcement** — `ToolsCallHandler` re-checks the grant via
  `RoleChecker` before invoking the handler, using the same component as the
  HTTP `RbacMiddleware`. MCP and HTTP authorization are always in sync.

```php
[
    'method'              => 'DELETE',
    'path'                => '/api/hello/greetings/{id:\d+}',
    'handler'             => [$this, 'deleteGreeting'],
    'requiredPermission'  => 'hello:manage',
    'schema'              => [
        'operationId' => 'deleteGreeting',
        'summary'     => 'Delete a greeting',
    ],
],
```

An AI client without `hello:manage` will not see `deleteGreeting` in
`tools/list` and will receive a `FORBIDDEN` error if it tries to call it
directly.

### Clearing the worker-boot cache

`ToolDeriver` caches the merged declarations list, tool list, and access map
in static properties for the lifetime of the FrankenPHP worker process
(WC-951d99d3). If your plugin registers routes **after** the cache has already
been populated (for example, during a hot reload), call
`ToolDeriver::clearCache()` to ensure the next `tools/list` or `tools/call`
request picks up the fresh tool list:

```php
use Whity\Mcp\Tools\ToolDeriver;

// After registering plugin routes:
ToolDeriver::clearCache();
```

`PluginLoader` calls this for you during `load()` and `reload()`, so most
plugins never need to call it directly. It is relevant when you register routes
programmatically outside the normal plugin lifecycle.

### Writing a tool by hand (`PluginMcpToolsInterface`)

A derived tool exposes one route. For a workflow ("close the period and report
what it refused"), implement `PluginMcpToolsInterface` and return descriptors
from `getMcpTools()`. The interface's docblock has the full descriptor shape.

The handler's second argument is an `McpToolContext` (SDK 1.46): the tenant the
call is authorized in, and the calling profile. Scope every query to
`$context->tenantId`, exactly as a route handler scopes to its request's tenant.
Never read core's `TenantContext`, and never trust a tenant named in the
arguments.

```php
use Whity\Sdk\Mcp\McpToolContext;

public function getMcpTools(): array
{
    return [[
        'name'               => 'hello_count_greetings',
        'description'        => 'Count the greetings in this workspace.',
        'inputSchema'        => ['type' => 'object'],
        'requiredPermission' => 'hello:read',
        'annotations'        => ['readOnlyHint' => true],
        'handler'            => fn (array $arguments, McpToolContext $context): array => [
            'count' => $this->greetings->countForTenant($context->tenantId),
        ],
    ]];
}
```

Tool names share one namespace with every derived tool, and a derived name
wins a collision, so prefix yours with your plugin's slug. A tool that uses the
context needs SDK `^1.46` in `getSdkConstraint()`: an older host calls the
handler with only the arguments.

For the full MCP server architecture, authentication flow, and operator
guidance see [MCP-Server.md](./MCP-Server.md).

---

### Toolsets, visibility, agent policy and undo (SDK 1.52)

Since SDK 1.52 an MCP client doesn't see every tool up front. It sees a handful of everyday tools plus `search_operations` and `call_operation`, and finds the rest by searching (`docs/design/MCP-TOOL-SURFACE.md`). Four optional keys on a descriptor decide how your tool shows up:

```php
[
    'name'               => 'period_close_lock',       // [A-Za-z0-9_-]{1,64}; start with your plugin's slug
    'description'        => 'Lock a closed period so nothing more can be posted to it.', // at most 500 characters
    'inputSchema'        => [...],
    'handler'            => fn (array $args, McpToolContext $ctx) => ...,
    'requiredPermission' => 'periods:manage',
    'toolset'            => 'locks',                    // under your plugin's toolset: period-close.locks
    'visibility'         => 'discoverable',             // or 'always-on': one read-only tool per plugin, admin-enabled
    'agentPolicy'        => 'propose',                  // 'allow' | 'propose' | 'suggest-only' | 'refuse'
    'undo'               => ['windowSeconds' => 1800, 'operation' => 'period_close_unlock'],
]
```

- **`toolset`:** your tools live in your plugin's toolset (`Plugins\PeriodClose` → `period-close`). You may put a tool in a sub-toolset, but never in core's or another plugin's. Tokens can be limited to toolsets (`toolset:period-close.*`).
- **`visibility`:** almost everything should stay `discoverable`. One read-only tool may ask to be `always-on`, and it shows only after a tenant admin enables it.
- **`agentPolicy`:** caps what an AI agent may do with the tool, on top of the person's scope grant. Use `propose` for anything with effects a person should approve.
- **`undo`:** the tool that reverses this one, and for how long. A write without undo is always Ask first for agents.
- **`resultAfterApproval`** (SDK 1.261): once a person approved the call, the app that asked reads that it is done and a reference, not what your tool answered. Return the record's number under `id` and the app gets it. `'full'` hands over the whole answer: use it only when the answer never holds anything about a person. A route says the same with `'mcp' => ['resultAfterApproval' => 'full']` in its schema.
- **`answersPrivately`** (SDK 1.292): set it to `true` on a tool that returns a `PrivateAnswer`, or under `mcp` in a route's schema, and the host refuses a call that needs a person's approval before it runs, because no copy is kept to hand over afterwards. Without the key core can't know in advance, so an approved call runs and its answer is lost; and since an AI agent always asks first for a tool with no `undo`, an agent can't use such a tool at all: offer a read that hands the answer over.

Implement `PluginMcpToolsetsInterface` to give your toolsets a title (English and Arabic) and a one-line description. Search shows these before any tool:

```php
public function getMcpToolsets(): array
{
    return [
        ['id' => '', 'title' => 'Period close', 'titleAr' => 'إقفال الفترة', 'description' => 'Close accounting periods and lock them.',
            'everydayWords' => ['en' => ['close the month', 'finish the books'], 'ar' => ['إقفال الشهر']]],
        ['id' => 'locks', 'title' => 'Locks', 'titleAr' => 'الأقفال', 'description' => 'Lock and unlock closed periods.'],
    ];
}
```

`everydayWords` (SDK 1.281) holds what a person says when they need the toolset, in both languages. "I want to close the month" has all the words of `close the month`, so the search answers this area and its operations even though no operation is called that. Write what people really say, two to four words each. A single common word (`customers`) would bring your area up in searches that are about something else.

### Telling an AI app how your jobs are done (SDK 1.301)

Implement `Contribute\PluginMcpGuidanceInterface`. `getMcpGuidance()` holds every text, in English and Arabic; `chooseMcpGuidance($toolset, $caller)` picks which of them fit this caller and answers with their ids and whole numbers only. Names, titles and notes can't travel in it, so nobody can write an order to the assistant into a record.

A tool can also name the step after it. Return `Mcp\ToolAnswer::of($data)->next('bakery_plan_baking', ['order' => 7])`, or `ToolAnswer::refuse('why, and what to do instead')->next(...)` when it does nothing. The app reads `nextStep` with the tool and the ids already known, so it does not search again. Arguments that are not ids, numbers or codes are left out, and so is a tool this caller can't reach. Let lists answer short rows with a total, and offer the details by id: an app pays for everything it reads.

- `jobs`: `when` completes "When the person wants …", `tools` are the steps in order (1 to 5), `how` is one line on doing it well. Say there what to ask the person in one message and what to send in one call.
- `avoid`: what costs time for nothing.
- `next`: where the work stands, with `{count}` taking a whole number you give, and the `tool` that carries on.

An app gets at most three jobs, three `avoid` lines and one `next`, and 200 words in all from every product it can reach. A line that names a tool the caller can't reach is left out, also when the name is only in the words. On your own address (`/mcp/<your toolset>`) the jobs are also in the connection's instructions, because some apps never call `init_session`. Guidance gives no rights: each call is checked and asked about as before.

The host refuses a name outside `[A-Za-z0-9_-]{1,64}`, a description over 500 characters, a toolset outside yours, an always-on tool that isn't read-only, and unknown visibility, policy or undo values. Each refusal is logged against your plugin, which still loads. An unprefixed name loads with a deprecation warning.

## Step 10 — Run work in the background (async jobs, SDK 1.28)

Implement [`PluginJobsInterface`](../../sdk/src/PluginJobsInterface.php) to
contribute [`JobInterface`](../../sdk/src/JobInterface.php) handlers to the
host's job registry. The host's own `queue:work` worker discovers them and runs
them beside the core handlers — you do **not** ship a worker of your own.

```php
final class AcmePlugin implements PluginInterface, PluginJobsInterface
{
    /** @return array<string, \Whity\Sdk\JobInterface> */
    public function getJobs(): array
    {
        return [
            'catalog.sync' => new CatalogSyncJob(fn (): \PDO => $this->resolvePdo()),
        ];
    }

    /** @return list<string> */
    public function getSubmittableJobs(): array
    {
        return ['catalog.sync'];
    }
}
```

### Names are namespaced by the host

You declare a **bare** name; the host stamps your plugin's prefix onto it. A
plugin called `Acme` declaring `catalog.sync` is registered — and must be
**enqueued** — as `acme:catalog.sync`. Use
`JobRegistry::canonicalName($this->getName(), 'catalog.sync')` rather than
concatenating it yourself.

This is the same rule the host already applies to resource types, health probes
and settings keys, and it exists for the same two reasons: two plugins can both
declare `sync` without either one running the other's work, and no declaration
can produce a `core.`-prefixed name and take over `core.notifications.deliver`.
The prefix comes from your plugin **name**, which the loader supplies — you can
declare any name you like, but you cannot declare who said it. A declared name
containing `:` is refused for that reason.

A valid declared name is lowercase, starts with a letter, and continues with
letters, digits, underscores or dots: `sync`, `catalog.sync`.

### Submittability fails closed

A declared job is runnable by the worker but **not** reachable from
`POST /api/jobs` unless you list its bare name in `getSubmittableJobs()`. That
mirrors core, where internal handlers (notification delivery, error alerting)
are registered without the flag. Submitting still requires the caller's
`jobs:submit` permission, and the job runs under the **submitting** tenant — so
treat a submittable job's payload as caller-supplied input and validate it.
Listing a name you do not ship is an error, not a no-op.

### Dependencies reach the handler because you build it

Nothing is injected into `handle()` beyond the payload — the host cannot know
what your handler needs. You construct the handler in `getJobs()`, so resolve
what it needs from the service container exactly as a route handler does
(see `resolvePdo()` in Step 2). Pass anything connection-shaped as a **closure**:
handlers are built once at load time and reused for every job a persistent
worker runs, so a PDO captured in the constructor would outlive the host's own
connection recycling.

### What the host guarantees, and what you owe it

[`JobInterface`](../../sdk/src/JobInterface.php) is the full contract; the two
obligations that bite hardest:

- **Be idempotent.** Your handler runs again after it threw. A job whose worker
  was killed in the middle is not run again by itself: it stays stopped until
  whoever runs the installation chooses Run again, and then your handler gets
  the same payload a second time.
- **Signal failure by throwing.** A return value is the job's result; an
  exception is a retry. The last try comes at least five minutes after the one
  before it. When that fails too, whoever runs the installation sees it in their
  Inbox and under System statistics, with Run again and Leave it. The message of
  your exception isn't shown there; it is in the worker's log.

The host restores the enqueuing tenant's `TenantContext` before calling, so
scope your queries to it — and note that the tenant-isolation conformance kit
scans your `Jobs/` directory alongside `Api/`, because an unscoped query in a
background handler is a cross-tenant read with no request behind it.

### One bad plugin cannot stop the worker

The worker that runs your job also delivers core's notifications and error
alerts. A `getJobs()` that throws, or a malformed declaration, is caught: your
plugin contributes **no** jobs (logged, and recorded against your plugin's
lifecycle) and every other plugin — and core — keeps running. The refusal is
whole-declaration rather than per entry, because a half-registered plugin
silently dead-letters the jobs that did not make it.

The working reference is
[`GreetingDigestJob`](../../plugins/HelloWorld/Jobs/GreetingDigestJob.php) in
the HelloWorld plugin, enqueued as `helloworld:greeting_digest`.

---

### Enqueue your own jobs and read their status (SDK 1.91)

```php
$queue = \Whity\app(PluginJobQueue::class)->for($this);
$id = $queue->enqueue('catalog.sync', ['page' => 1], idempotencyKey: 'sync-page-1');
$status = $queue->status($id);
```

Use the bare name from `getJobs()`; the host adds your namespace, so you can't enqueue another plugin's job or a core one. The job runs in the workspace you enqueued it from. With none in scope, the call throws. `status()` and `recent()` show only your plugin's jobs in that workspace, and a finished job stays readable for a day.

### Run a job on a schedule (SDK 1.91)

Implement [`PluginScheduledJobsInterface`](../../sdk/src/Jobs/PluginScheduledJobsInterface.php) and name one of your jobs with a five-field cron expression in UTC:

```php
public function getScheduledJobs(): array
{
    return ['catalog.sync' => '0 * * * *'];
}
```

The host runs it once per workspace at each occurrence, with an empty payload. Schedules appear within a few minutes of the plugin loading and go when it does. A workspace that paused one stays paused. A declaration naming a job you don't ship, or a bad cron expression, is refused whole and logged.

## Step 11 — Put your own events in the audit trail (SDK 1.29)

The host's audit writer subscribes to a hardcoded map of **core** event names,
so before SDK 1.29 nothing your plugin did appeared in the one screen an
operator opens to answer "who did what". Implement
[`PluginEventsInterface`](../../sdk/src/PluginEventsInterface.php) to declare
which of your own events belong there; the host records them through exactly the
path core's own rows go through.

```php
use Whity\Sdk\Hooks\Events;

final class AcmePlugin implements PluginInterface, PluginEventsInterface
{
    /** @return array<string, array{targetType: string, idKey: string|null}> */
    public function getAuditedEvents(): array
    {
        return [
            'task.completed' => ['targetType' => 'task', 'idKey' => 'task_id'],
        ];
    }
}

// …wherever the task is actually completed:
$hooks->dispatch(Events::forPlugin($this->getName(), 'task.completed'), [
    'task_id'   => $taskId,
    'tenant_id' => $tenantId,
    'title'     => $title,   // kept as sanitised audit metadata
]);
```

That writes an `audit_log` row with action `acme:task.completed`, target type
`acme:task`, target id `$taskId`, and the actor and IP the request already
resolved.

### Declare bare, dispatch namespaced

You declare a **bare** name and the host stamps your prefix on **both halves** of
the record — the action and the target type. A `task` target type sitting beside
core's `user` and `role` would read, to an operator filtering the trail, as
something core did to a core record.

The host listens on the **namespaced** name, so that is what you dispatch. Build
it with `Events::forPlugin($this->getName(), 'task.completed')` rather than by
hand: the prefix is a slug of your plugin name (`Acme\Widgets\Plugin` prefixes as
`plugin`), and a name that is nearly right matches no listener and reports
nothing.

Listening on the bare name was considered and rejected. The hook manager tells a
listener nothing about who dispatched, so with two plugins declaring
`task.completed` a single dispatch by one of them would have written an audit row
for both — and a trail that records an event which did not happen is worse than
one that records nothing. Namespacing the trigger also means two plugins can both
dispatch `item.created` without running each other's listeners.

A declared name containing `:` is refused: that would be you writing your own
prefix. A valid one is lowercase, starts with a letter, and continues with
letters, digits, underscores or dots.

### `idKey` is required, including when it is `null`

`targetType` and `idKey` are both mandatory. `idKey` names the payload key
holding the affected record's id and becomes the row's `target_id`; for an event
with no single target, declare `'idKey' => null` explicitly. There is no default,
because `id` is right for core's payloads and wrong for most plugin ones, and
getting it wrong produces a row that names an action and points at nothing while
the write still succeeds.

At runtime the payload is treated as data, not contract: a missing or
non-numeric id records a null `target_id` rather than failing. Auditing must
never break the action it records.

### What the trail does with your payload

`tenant_id` in the payload decides which tenant owns the row (then the hook
context, then the system tenant). Every other scalar is kept as metadata, minus
the id key (already `target_id`) and minus anything matching the writer's
secret/PII filter — the same filter core's rows go through, so a `password`,
`token` or `secret` in your payload never reaches the table.

### One bad declaration costs only you

A `getAuditedEvents()` that throws, or a malformed declaration, is caught: your
plugin's events are simply not audited (logged, and recorded against your
plugin's lifecycle), and core's own auditing and every other plugin's are
untouched. The refusal is whole-declaration rather than per entry, because a
plugin with half its events audited ships a trail that *looks* complete.

Subscriptions are registered with your other hooks, so disabling your plugin
removes them and re-enabling it restores them.

The working reference is `getAuditedEvents()` in
[`HelloWorldPlugin`](../../plugins/HelloWorld/HelloWorldPlugin.php), which
audits `helloworld:greeting.created` when a greeting is created.

---

### Record and read entries directly (SDK 1.92)

When a declared event doesn't fit, write the entry yourself and read your own back:

```php
$trail = \Whity\app(PluginAudit::class)->for($this);
$trail->record('order.refunded', 'order', $orderId, ['amount' => 500]);
$entries = $trail->entries(limit: 20, action: 'order.refunded');
```

Use bare names. The host stores `your_plugin:order.refunded`, and takes the actor, IP address and workspace from the request or job, so nothing you pass can write under another plugin's or core's name, or name someone else as the actor. `entries()` returns only your plugin's rows in the current workspace, including your declared events, newest first; pass the last id as `beforeId` for the next page. With no workspace in scope, both calls throw.

While your code runs for an AI app, every entry comes with an empty `metadata` (SDK 1.263): the app may know what was done, when and by whom, not the values.

## Step 12 — Turn your content into a document (SDK 1.41)

Before SDK 1.41 the SDK had **no rendering surface at all**. A plugin holding
structured content — an invoice, a certificate, a statement of account, a
compliance submission — either shipped JSON and asked somebody to print a web
page, or built its own renderer. Neither is a plugin author's mistake; both are
what a missing seam produces.

Unlike the capability interfaces above, this one you **resolve** rather than
implement:

```php
use Whity\Sdk\Render\DocumentRenderer;
use Whity\Sdk\Render\FlowDocument;
use Whity\Sdk\Render\RenderRejectedException;
use Whity\Sdk\Render\RenderUnavailableException;

$renderer = \Whity\app(DocumentRenderer::class);

if (!$renderer->isAvailable()) {
    // The DEFAULT state of a fresh install: rendering is an optional container
    // and `documents.render_enabled` starts false. Check before you spend a
    // hundred queries assembling a tree nobody can print.
    return Response::error('Document rendering is not enabled here', 503);
}

$document = FlowDocument::create()
    ->withTitle('Statement of account')
    ->withContents()
    ->withListOfTables()
    ->heading(1, 'Summary')
    ->paragraph($summaryText)
    ->table(['Date', 'Reference', 'Amount'], $rows, caption: 'Transactions')
    ->pageBreak()
    ->heading(1, 'Detail')
    ->figure($chartAsDataUri, caption: 'Balance over time');

try {
    $issued = $renderer->issue($document, 'Statement — March 2026');
} catch (RenderRejectedException $e) {
    // Will never succeed unchanged: a ceiling, or a tree the renderer refused.
    // ->clientMessage is written to be shown.
    return Response::error($e->clientMessage, 422);
} catch (RenderUnavailableException) {
    // The tier could not do it. Retryable. Do not lose the user's work.
    return Response::error('Rendering is temporarily unavailable', 503);
}
```

**Arabic and RTL are first-class.** `FlowDocument::rightToLeft()` settles the
direction at creation — which picks the default caption words, the running
footer wording, and the base direction every mixed Arabic/Latin run resolves
against. It is fixed at creation deliberately, so no document can have its
paragraphs resolved two different ways.

**Two outcomes, and the choice matters.** `render()` answers bytes and stores
nothing — right for a preview, an email attachment, an export somebody
downloads and forgets. `issue()` answers an `IssuedDocument`: a record with an
id and an immutable artifact, which routing, verification and the organizer
already understand. Prefer `issue()` when the document is *a thing that
happened* and `render()` when it is *a view of something*. Getting it wrong one
way fills a tenant's storage with drafts; the other way loses the audit trail
for a document somebody acted on.

**You do not name a tenant, and you cannot.** No method takes a tenant id. The
host reads the tenant and the actor from its own request-scoped context, so a
document built from one tenant's content and filed in another's storage has no
expression in this API.

**You do not number anything.** Tables, figures and heading numbers are
assigned by the renderer in document order, and the generated contents list is
page-numbered from where each anchor actually landed. A caller that numbered
its own would have to renumber on every insert, and a disagreement between its
numbers and the generated lists would be invisible until somebody read the
printed document.

**Ceilings are the tenant's, not yours.** `documents.flow_max_blocks`,
`flow_max_table_rows` and `flow_max_bytes` are per-tenant settings; a breach is
a `RenderRejectedException` naming the number, because the number is
configurable and therefore not knowable from your side.

**Where it is available.** In a request, in a queue job and in a CLI command
(since SDK 1.76, #1151). A job runs in its workspace, so a long document
assembled from your own queries belongs in a job rather than a request. Each
process builds one document stack, so a document a job issues is stored where
the same workspace's request would store it. In a job there may be no person:
the document is then recorded with no issuer.

---

## Step 12a — Ship agent presets (SDK 1.61)

A preset is a ready-made agent template, such as a Collections clerk. A workspace admin creates an agent from it at `POST /api/agents` with `presetKey`. The agent is a copy, so a later preset version never changes it. Implement `PluginAgentPresetsInterface`, or add `agentPresets` to `plugin.json` in the same shape, keyed by `key`:

```php
public function getAgentPresets(): array
{
    return [[
        'key'          => 'collections-clerk',
        'version'      => 1,
        'name'         => ['en' => 'Collections clerk', 'ar' => 'موظف التحصيل'],
        'role'         => ['en' => 'Follows up unpaid invoices.', 'ar' => 'يتابع الفواتير غير المدفوعة.'],
        'instructions' => ['en' => 'Group reminders by customer.', 'ar' => 'اجمع التذكيرات حسب العميل.'],
        'tone'         => 'formal',          // plain, formal or brief
        'language'     => 'auto',            // auto, en or ar
        'toolsets'     => ['acme', 'core.documents'],
        'grant'        => ['acme_invoices:read' => 'allow', 'acme_invoices:send' => 'ask'],
    ]];
}
```

The host addresses it as `<plugin toolset root>.<key>` (`acme.collections-clerk`). Name a preset by role, never a person's name. Toolsets must be the plugin's own or core's, and permissions must exist. A bad preset is dropped with a logged reason, and the plugin keeps loading.

**A preset may start a read at Allowed (a permission whose action is `read` or `view`) but never a write.** Only the person using the agent sets a write to Allowed. A preset grants nothing by itself: the agent acts for that person, never above their permissions, and its writes are Ask first.

## Step 12b — Issue from the workspace's templates (SDK 1.56)

Step 12 prints content the plugin lays out itself. Most documents a plugin
issues (an invoice, a receipt, a certificate) should look like the
workspace's own: its letterhead, theme and wording, edited by its people in
the document editor. For those, declare a **template slot** and let each
workspace bind one of its templates to it.

```php
use Whity\Sdk\Documents\DocumentFieldProvider;
use Whity\Sdk\Documents\TemplateSlot;
use Whity\Sdk\PluginDocumentsInterface;

final class InvoicingPlugin implements PluginInterface, PluginDocumentsInterface
{
    public function getTemplateSlots(): array
    {
        return [new TemplateSlot('invoice', ['en' => 'Invoice', 'ar' => 'فاتورة'], 'Invoicing.invoice')];
    }

    /** @return list<DocumentFieldProvider> your record types as merge fields */
    public function getDocumentFieldProviders(): array
    {
        return [new InvoiceFieldProvider(/* ... */)];
    }

    public function issuesInBackground(): bool
    {
        return false;
    }
}
```

- **Slots** are addressed as `<plugin name>.<name>` (`Invoicing.invoice`).
  Each workspace binds a published, workspace-shared template of the slot's
  kind and record type with `PUT /api/document-template-slots/{key}`.
- **Record types** must be `<plugin name>.<type>`. A provider answers for one
  reader: `values()` returns null for a record that doesn't exist *and* for
  one the reader can't see, and a field with no value maps to null. A record
  is referenced as `Invoicing.invoice:4812`.
- A slot for a record type nobody serves, or a record type outside your name,
  is dropped at load with a logged reason; the plugin keeps loading.

Then issue through the host's `Documents` service:

```php
use Whity\Sdk\Documents\DocumentNotIssuedException;
use Whity\Sdk\Documents\Documents;
use Whity\Sdk\Documents\IssueRequest;
use Whity\Sdk\Documents\TemplateRef;

try {
    $issued = \Whity\app(Documents::class)->issue(new IssueRequest(
        TemplateRef::slot('Invoicing.invoice'),
        record: 'Invoicing.invoice:4812',
        values: ['template.note' => 'Thank you for your order'],
        originKey: 'order:4812:invoice',
    ));
    // $issued->documentId, ->replayed, ->contentUrl
} catch (DocumentNotIssuedException $e) {
    // $e->reason: slot_unbound, missing_fields, field_conflict, vetoed, ...
}
```

- It acts as **the person whose request it is**, with their permissions, and
  records them as the issuer.
- **In your jobs, with no person (SDK 1.58).** Return `true` from
  `issuesInBackground()` and a job of yours may issue, but only where the
  workspace allowed it (`PUT /api/document-background-issuing/{plugin}`, by a
  holder of `documents:publish`), only from your own slots, and with only the
  permissions your plugin declares. The document is recorded with no person,
  the system is the audit actor, and the document events carry
  `origin: plugin:<name>`. Otherwise it's `background_not_allowed`; anywhere
  else with no person it's `no_actor`.
- **`originKey`** makes it safe to retry: the same key returns the first
  document (`replayed: true`) instead of issuing a second.
- A value for a field the record filled is refused (`field_conflict`), so
  merge data can't overwrite an amount or a tax number.
- `plugins/HelloWorld` declares a `greeting_card` slot for its greetings as a
  worked example.

**Reading templates (SDK 1.82).** `\Whity\app(\Whity\Sdk\Documents\Templates::class)`
lists and reads the workspace's published templates, so a plugin can offer a
choice of template or check what a template needs before issuing:

```php
use Whity\Sdk\Documents\Templates;
use Whity\Sdk\Documents\TemplateField;

$templates = \Whity\app(Templates::class);
foreach ($templates->list(recordType: 'Invoicing.invoice') as $t) {
    // $t->id, $t->title, $t->kind, $t->lang, $t->publishedVersion, $t->slots
    $ask = $t->requiredValues(); // template.* fields an issue must pass
}
$bound = $templates->forSlot('Invoicing.invoice');
```

- Each `TemplateInfo` describes the **published version**, which is what an
  issue prints, never the draft. Its `fields` are every merge field it prints,
  once each, with a `source`: `template` (pass it in `values`), `record` (the
  record fills it) or `host` (company, today, the number).
- It answers for the same caller as `Documents`: the person in a request, who
  sees what the editor shows them; in your jobs, only templates bound to your
  own slots, where the workspace allowed background issuing. With nobody,
  `canRead()` is false and it returns nothing.
- `list()` returns at most 200, newest first, and takes `kind` and
  `recordType` filters.

**Issuing in bulk (SDK 1.83).** `Documents::issueMany()` issues many documents
from one template as a background job, and `Documents::batch()` reads where it
is:

```php
use Whity\Sdk\Documents\BulkIssueItem;
use Whity\Sdk\Documents\BulkIssueRequest;
use Whity\Sdk\Documents\TemplateRef;

$documents = \Whity\app(\Whity\Sdk\Documents\Documents::class);
$batch = $documents->issueMany(new BulkIssueRequest(
    TemplateRef::slot('Payroll.payslip'),
    array_map(fn ($p) => new BulkIssueItem(record: "Payroll.payslip:{$p->id}"), $payslips),
    batchKey: 'payroll:2026-11',
));
// later
$status = $documents->batch($batch->batchId); // status, counts, a result per item
```

- **Nothing is issued in the call.** The batch is recorded and queued, and
  `queue:work` issues it a chunk at a time. `status` is `queued`, `running`,
  then `done`; `done` means every item has a result, so count `refused` and
  `failed` or read `items`. `failed` (SDK 1.282) means the worker gave up: nothing
  is running, and the items without a result wait until the operator runs it
  again. The person who sent the batch sees that in their Inbox.
- **Each item is checked when it runs**, as the caller who sent the batch:
  a person needs `documents:issue` and is read with the permissions they hold
  then; a background plugin issues only from its own slots, where allowed.
  Each item is preflighted first, and a refusal (`reason`, `message`) writes
  nothing.
- **Safe to retry.** The same `batchKey` returns the batch already started
  (`resubmitted: true`); the same key with different items is
  `batch_key_conflict`. Every item has an origin key (yours, or
  `batch:<batchKey>:<index>`), so a resumed batch replays instead of issuing
  twice.
- At most 500 items per batch; split larger runs into several batches. Only
  the person or plugin that sent a batch can read it.


## Step 12b — Add a card to the home page (SDK 1.62)

Each plugin may add one card to the home page. It names the app, shows one number that matters, a few lines and at most one chart, and links into the app. People can hide it and can't rearrange it. Implement `PluginHomeCardInterface`, or add `homeCard` to `plugin.json` in the same shape:

```php
public function getHomeCard(): ?array
{
    return [
        'label'      => ['en' => 'Stock', 'ar' => 'المخزون'],
        'permission' => 'inventory:read',
        'source'     => '/api/inventory/home-card',
        'screen'     => 'inventory',   // a screen id: where the card opens
        'icon'       => 'package',
    ];
}
```

`source` must be a GET route your plugin registered under that same permission, with no path parameters. A card that breaks this rule is dropped with a logged reason, and the plugin keeps loading. The route answers:

```json
{ "data": {
  "value": "3",
  "caption": "items below reorder level",
  "lines": [{ "label": "Flour, 25 kg", "value": "4 / 6" }],
  "chart": [{ "label": "W1", "value": 4120 }]
} }
```

Only `value` is required, with at most 5 lines and 12 chart points. **The route decides the person's scope:** a branch manager's Stock card counts their branch. Answer in the language of the request's `Accept-Language`, and write amounts as they should appear (`$18,240.50`).

A workspace plugin has no routes, so its `homeCard` names a `record` type instead of a `source`, plus a `caption`. The host counts the records.

---

## Step 12c — Take a form from an anonymous visitor (SDK 1.67)

Declare `'public' => 'form'` on POST `/api/<your slug>/forms/<name>/{key}`. The host resolves the workspace from the key and runs its limits, allowed-sites check and bot check before your handler, so you don't run a proxy that checks a bot token and signs requests. Your handler validates the form's content and reads the workspace from `Whity\Sdk\Http\PublicForm::from($request)`.

See [Public forms for plugins](Plugin-Public-Forms.md).

## Step 12d — Answer a public GET (SDK 1.69)

Declare `'public' => 'read'` on GET `/api/<your slug>/public/<name>/{key}` for something anybody holding a link may see. It uses the same keys and the same tenant rule as a public form, the host runs its limits and the Origin check first, and your handler reads the workspace from `Whity\Sdk\Http\PublicRead::from($request)`. The operator must switch these on with `PLUGIN_PUBLIC_READS=on`; until then the route stays private.

See [Public reads](Plugin-Public-Forms.md#public-reads-sdk-169).

## Step 12d-1 — Take an outside service's calls for one workspace (SDK 1.213)

Declare `'public' => 'webhook'` on POST `/api/<your slug>/webhooks/<name>/{key}`. A workspace admin issues the key in **Settings → Public forms** and pastes the whole address into the outside service. The host resolves the workspace from the key before your handler runs, and your handler reads it from `Whity\Sdk\Http\PublicWebhook::from($request)`. It still verifies the sender's signature with that workspace's own secret.

See [Workspace webhooks](Plugin-Public-Forms.md#workspace-webhooks-sdk-1213).

## Step 12d-1a — Sign in from your own app (SDK 1.255)

Declare `'public' => 'token'` on POST `/api/<your slug>/auth/<name>`, with a `rateLimit` from 1 to 60, for the one call your desktop or phone app makes before it has a session: swapping a one-time code for a token. Nobody is signed in and no workspace is set, so your handler decides everything from the code.

Read [Signing in from a plugin's own app](Plugin-Sign-In-Exchange.md) first. It has the rules, the checklist and how to keep working on older hosts.

## Step 12d-2 — Keep a field in Arabic and English (SDK 1.93)

Declare the property with `Whity\Sdk\I18n\LocalizedText::schema()` and a `crud` screen shows the reader's language in lists and both languages in forms. See [Translatable fields for plugins](Plugin-Localized-Text.md) and `plugins/Glossary`.

---

## Step 12d-3 — Print a date in Arabic (SDK 1.262)

Arabic has two sets of month names, and which one people read depends on their country. Don't write either into your plugin:

```php
$months = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this)->dates()->arabicMonths();
$months->date($day);   // "6 ديسمبر 2026", or "6 كانون الأول 2026" in Jordan, Palestine, Syria, Lebanon and Iraq
$months->name(12);
```

The date is read in its own zone, so convert it to the workspace's first. In a screen use `dateLocale`, from `useWhityHost()` or `whity.ready()`.

### Today and the workspace's time zone (SDK 1.273)

**Never count "today" in UTC; use `$ctx->dates()->today()`.** At 00:30 in Amman it is already the new day there and still yesterday in UTC, so a "due today" list, a daily total or a date on a paper would be a day off for half an hour or more every night.

```php
$dates = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this)->dates();
$dates->timeZone();                     // "Asia/Amman": the workspace's Time zone setting, else the installation's, else "UTC"
$dates->today()->format('Y-m-d');       // the workspace's date now
$dates->today()->modify('+1 day');      // tomorrow there, still in its zone
$at->setTimezone(new \DateTimeZone($dates->timeZone()));   // a stored UTC time, shown in the workspace's
```

Both read the workspace the request or job runs in at each call, so a job that runs for many workspaces gets each one's own day.

- **Read it once per request or job.** Each call reads the workspace's settings. Keep the value in a variable for the request or job; don't call it once per row in a loop. Don't keep it longer than that, or a worker would carry one workspace's day into the next.
- **Require SDK `^1.273`.** On an older host `timeZone()` and `today()` don't exist and the call is a fatal error. Ask for `^1.273` in `getSdkConstraint()`, or check `method_exists($dates, 'today')` and fall back to your own rule.
- **"Start of the day", not always midnight.** `today()` is 00:00, except in the few zones whose clocks jump forward at midnight, where that day starts at 01:00. The date is right either way; compare dates with `format('Y-m-d')`.

---

## Step 12e — Read the workspace's agents (SDK 1.75)

`Whity\Sdk\Agents\Agents` reads the workspace's AI agents and what they did, as the person whose request it is:

```php
$agents = \Whity\app(\Whity\Sdk\Agents\Agents::class);

foreach ($agents->list() as $agent) {
    // ['id' => 4, 'slug' => 'collections-clerk', 'name' => ['en' => ..., 'ar' => ...], 'paused' => false, ...]
}
$waiting = $agents->activity(agentId: 4, status: 'waiting', limit: 20);
```

The workspace and the person come from the host, so a plugin can't ask about another workspace or see more than that person could. Somebody with `agents:manage` sees every agent and the workspace's whole activity. Anybody else sees only the agents they use and what agents did on their own behalf. In a job there is no person, and every method returns nothing. Activity never includes a call's arguments.

To react when an agent changes, listen to `Events::AGENT_CREATED`, `AGENT_UPDATED`, `AGENT_ARCHIVED`, `AGENT_RESTORED`, `AGENT_PAUSED` and `AGENT_RESUMED`. The payload is `tenant_id`, `agent_id` and `actor_profile_id`. They fire after the change is saved, and a listener can't refuse or undo it.

Nothing in the SDK creates, changes or grants an agent. People do that on the Agents screen.

### Proposals: events and previews (SDK 1.78)

When an agent's call to one of your tools needs its person's approval, the host files a proposal. Show the person what it would change with a `preview` on the authored tool:

```php
'preview' => function (array $arguments, McpToolContext $context): ?array {
    $shelf = $this->shelves->find($context->tenantId, $arguments['sku']);

    return [['label' => 'Count', 'before' => $shelf['count'], 'after' => $arguments['count']]];
},
```

The approvals card shows each row's `label`, `before` and `after`. The host runs the preview in a transaction it always rolls back, READ ONLY on PostgreSQL: a preview that writes gets no diff and changes nothing. A preview that throws or returns null leaves the proposal without a diff, and never stops it.

**Name what the call acts on.** An AI app can ask for up to 50 calls of one tool as a single card (`call_operation_for_list`, WHIT-1766), and the person ticks the ones they want. Each item goes by the first row of your `preview` when that row has no `before`:

```php
return [
    ['label' => 'Question', 'after' => $question['text']],            // names the item
    ['label' => 'State', 'before' => 'Draft', 'after' => 'Approved'], // what changes
];
```

Without such a row, or when every item would get the same name, the card shows the item's number and the arguments the call carries, with values under names such as `code`, `token` or `password` covered. The preview runs once per item, so keep it to a quick read.

**From SDK 1.249** the same descriptor can also say:

```php
'title'   => 'Approve a question',      // on the card, instead of the description
'titleAr' => 'الموافقة على سؤال',
'version' => fn (array $arguments, McpToolContext $context): string => $this->questions->find($context->tenantId, $arguments['question'])['updated_at'],
'preview' => fn (array $arguments, McpToolContext $context): array => [
    ['label' => 'Question', 'after' => $text],
    ['label' => 'Right answer', 'after' => $answer, 'peopleOnly' => true],
],
```

- `peopleOnly` keeps a row from the agent: `get_proposal` answers `shownToPersonOnly: true` and not what the row says. Any value but `false` counts. An older host doesn't know the mark and would hand the row over, so require `^1.249` when you use it.
- `version` is read when the call is asked for and again just before it runs. When it differs, that call is refused and the person is told that the record changed. Your handler still decides on its own checks: the host can't stop a change in the instant between the two.
- **Without a `version`, nothing is compared**, and an approved call runs over what somebody saved while it waited. Give one to every tool that changes something that exists. For the tools core makes from your own routes you write nothing: from SDK 1.285 a `PUT`, `PATCH` or `DELETE` whose address ends in the record's id is compared when a `GET` of the same address answers with `_version` (see `RecordVersion`) or a sync table's `version`. A `POST` that acts on a record is not.

`Events::AGENT_PROPOSAL_CREATED`, `AGENT_PROPOSAL_DECIDED` and `AGENT_ACTION_UNDONE` tell you a proposal was filed, stopped waiting (`decision` is `approved`, `declined` or `expired`) or what an agent did was undone. The payloads carry ids and the tool's name, never the arguments. They fire after the change, and nothing a listener returns or throws changes it. **Only the person who granted the agent decides a proposal.** No plugin can approve or decline one.

### AI connections (SDK 1.79)

`Whity\Sdk\Mcp\McpConnections::list()` returns the workspace's active AI connections: the apps and workspace agents people connected over MCP, with their name, kind, person, agent, scope and when each was made, expires and was last used. Somebody with `mcp:tokens:manage` sees the whole workspace; anybody else sees their own. It never returns a token, a token id (jti) or a hash: a connection is named by its row id, which can't be used to call as it.

`Events::MCP_CONNECTION_CREATED`, `MCP_CONNECTION_GRANT_CHANGED` and `MCP_CONNECTION_REVOKED` say a connection was made, its grant changed, or it was disconnected (`by` is `owner`, `admin` or `agent_removed`). Ids only, after the change. Connecting and disconnecting stay with people.

### Notify people (SDK 1.90)

Declare the types you send with [`PluginNotificationsInterface`](../../sdk/src/Notification/PluginNotificationsInterface.php), each with an English and an Arabic label, then send through the host's notifier:

```php
public function getNotificationTypes(): array
{
    return ['order.shipped' => ['label' => ['en' => 'Order shipped', 'ar' => 'تم شحن الطلب']]];
}

$notice = new Notice(
    ['en' => 'Your order shipped', 'ar' => 'تم شحن طلبك'],
    ['en' => 'It is on its way.', 'ar' => 'طلبك في الطريق.'],
    ['order_id' => $orderId],
);
\Whity\app(PluginNotifier::class)->for($this)->toRole('order.shipped', $roleId, $notice);
```

`toPerson`, `toRole` and `toUnit` (the unit and those below it) return how many people were notified. The host decides the rest:

- The workspace is the one the request or job runs in. With none in scope, the call throws.
- Only active members of that workspace are reached. Anyone else counts as nobody, so check the returned number rather than expecting an error.
- Your type is stored as `your_plugin:order.shipped`, so it can't be mistaken for another plugin's or for a core notice, and it always respects a person's opt-outs, even if you name it `security.alert`.
- Pass the plugin itself to `for()`. An object the host didn't load is refused.
- A single send reaches at most 1000 people.
- Each person gets the subject and body in their own language, or the workspace's when they have none.

**By email (SDK 1.141, #2209).** Every notice lands in the inbox. Add `'emailDefault' => true` to a type to also email it to people who never chose for that type:

```php
'task.assigned' => [
    'label' => ['en' => 'A task was given to you', 'ar' => 'أُسندت إليك مهمة'],
    'emailDefault' => true,
],
```

Left out, it is false: nobody gets that type by email until they turn it on in Preferences › Notifications, so existing plugins send no email on upgrade. A person's own choice for the type always wins, and turning every email off, or the workspace turning its email off, stops it like any core email. The email has the workspace's brand and carries only the Notice's subject and body, never `data`. You still name people by profile id: the host finds the address, and `toPerson()` returns the same count whether or not an email went. A failed email is retried by the delivery job and never thrown to you.

Declared types and their labels are listed in `GET /api/me/notification-preferences` as `plugin_types`, with `email_default`.

To react to routes and forms (SDK 1.94), listen to `Events::DOCUMENT_ROUTED`, `DOCUMENT_ROUTE_ACTED`, `ROUTE_SENT_BACK`, `ROUTE_RESUBMITTED`, `ROUTE_SIGNED`, `ROUTE_COMPLETED` (with `outcome`: `approved`, `rejected` or null) and `DOCUMENT_FINALISED`, and to `Events::FORM_SUBMITTED`, `SUBMISSION_REVIEWED` and `SUBMISSION_WITHDRAWN`. They fire after the change is saved and carry ids only, because a submission holds personal data and may be anonymous. A route payload names its `subject_type` and `subject_id`; `document_id` is null for a form submission with no document yet. A form submission's final document also fires `document.issuing` and `document.issued` with `origin: route`, so a listener can refuse it or read its id.

### What your code reads for an AI app (SDK 1.263)

When an AI app calls a tool or a resource you wrote, or a route of yours offered as a tool, core's services answer your code with what the app may read:

- Lists of people leave out the ones the workspace keeps private.
- `AuditTrail::entries()` has an empty `metadata`.
- `WorkspaceSetup` needs a permission the app was given, not only its person's.

A `preview` and a `version` follow the same rule, `peopleOnly` rows too, because the app reads a preview through `get_proposal`. For a person on the web, an API key or a job, nothing is left out. Your own tables are yours: core can't know what in them is private, so decide in your handler, where `McpToolContext` says who is calling.

### Prompts and resources for agents (SDK 1.80)

Prompts (`PluginMcpInterface`) and resources (`PluginMcpResourcesInterface`) put your text straight into an AI agent's context, so the host serves them only from a **Verified** plugin the operator has granted **agent context**:

```bash
whity-cli plugin agent-context grant HelloWorld
```

The grant is install-wide, only the operator can make it, and it's audited. Until then your prompts and resources are not listed. Each prompt and resource must declare `requiredPermission`: one that doesn't is refused at load. The permission is checked for every caller, and a token limited to other permissions doesn't see it.

```php
public function getMcpResources(): array
{
    return [[
        'path'               => 'prices/current',   // whity-plugin://<your slug>/prices/current
        'name'               => 'Current prices',
        'mimeType'           => 'text/csv',
        'requiredPermission' => 'prices:read',
        'read'               => fn (McpToolContext $context): string => $this->prices->csv($context->tenantId),
    ]];
}
```

Scope what `read` returns to `$context->tenantId`. At most 1 MB is served. A revoke (`agent-context revoke <name>`) applies to the next call. A new grant applies once workers reload plugins (`plugin reload`) or restart.

## Step 12f — Read your settings, and take a secret from a screen (SDK 1.88)

Declare keys with `PluginSettingsInterface`, then read and write them for the
current workspace. No call names a workspace, and only your own keys resolve:

```php
$settings = \Whity\app(\Whity\Sdk\Settings\PluginSettings::class)->for($this);
$interval = $settings->get('sync_interval'); // int, as declared
$settings->set('sync_interval', 600);        // checked against the declaration
$settings->reset('sync_interval');           // follow the deployment's value again
```

`Events::PLUGIN_SETTINGS_CHANGED` fires after a change, including one made on a
settings screen. It carries `tenant_id` (null for a deployment-wide change),
`plugin`, `key` and `actor_profile_id`, never the value.

For an API key or password, implement `PluginSecretFieldsInterface` and put a
`secretField` block on a screen:

```php
public function getSecretFields(): array
{
    return ['api_key' => ['permission' => 'acme:settings:manage']];
}

// In a blocks screen:
['type' => 'secretField', 'secret' => 'api_key', 'label' => 'API key']
```

The host draws the field, checks the permission and stores the value in your
`SecretStore` for that person's workspace. The browser only learns whether it is
set. A block naming a secret you did not declare drops the screen at load.

## Step 12g — Take a deposit or sync a calendar (SDK 1.98)

Core has a calendar with services, availability and bookings (ADR 0017). Two
optional interfaces let a store plugin extend it without touching its tables.

**A payment before a booking is confirmed.** Implement
`PluginBookingPaymentInterface` and return a `Calendar\BookingPaymentStep`.
`requirement(BookingQuote)` returns a `PaymentRequirement` (amount in minor
units, currency, label such as "Deposit") or null to confirm at once. When it
asks for payment, core saves the booking as `pending_payment`, holds the slot
for the workspace's `calendar.payment_hold_minutes`, and calls
`start(PendingBooking, $returnUrl)` for the URL to send the customer to. When
your provider says the money arrived, call
`\Whity\app(\Whity\Sdk\Calendar\Bookings::class)->confirmPaid($tenantId, $bookingId, $ref)`.
It returns false if the hold lapsed and the time was taken since: refund then.
Call `release()` when the payment will not happen. One deployment has one
payment step. A workspace that chose a gateway for its deposits uses that instead:
to take payments in general, write a gateway ([Payments](Payments.md), SDK 1.193).

**Busy times from outside.** Implement `PluginCalendarBusyInterface::busyTimes()`
and return `BusyInterval`s in UTC. Core asks when it lists free times and again
inside the person's lock before saving a booking, so answer from a cache. A
throw is read as "not busy" and logged; an answer slower than 1.5 seconds is
logged.

**Keep a calendar in step with an outside one (SDK 1.285).** Use
`$ctx->calendar()`; every call names the person and acts for that person alone.
Call `switchOn($request)` when they connect: only the person themself can, and
until then their calendar reads as empty. Declare `calendar` in `getServices()`,
also when you declare nothing else yet: the page that turns the plugin on says it. Call `switchOff()` when they leave.
Bookings come as a service and a time, without the customer.
`keepOutside($profileId, new OutsideEvent(...))` keeps an outside event keyed by
your own reference and answers whether anything changed. `Events::BOOKING_*` and
`Events::CALENDAR_EVENT_*` (ids only) say when something changed here: read it
with `find()` or `between()` and write it out. Keep each item's `version`, so
your own writes don't come back as changes. When the person changed their own
event outside, `changeOwn()` and `cancelOwn()` do it here as that person; they
throw `CalendarRefused` with `CHANGED` if it changed here too, and
`NOT_CHANGEABLE` for a booking or a meeting.

`$ctx->documentFiles()` (SDK 1.285) works the same way for finished documents:
declare `documentFiles`, call `switchOn($request)` when the person connects and
`switchOff()` when they leave. Until they switch it on themselves, `list()` is
empty and `find()` and `pdf()` give null, whoever you name, an administrator
too. After that you get only the documents that person may see, asked again at
every call. The activity log names your plugin as the one who read, for that
person.

## Step 12g-2 — Print a receipt or a label (SDK 1.291)

`$ctx->printing()` prints on a printer in the shop, without the browser's print
window. Declare `printing` in `getServices()`, also when you declare nothing
else yet. An admin then sees your plugin in Settings › Printers and chooses the
printers it may use. There is none until they do.

```php
use Whity\Sdk\Printing\{Printing, PrintRefused, Receipt};

$receipt = Receipt::make()                       // rightToLeft() for Arabic
    ->title('Example Bakery')
    ->text('Receipt 1042, 27 Dec 2026, 09:42')
    ->line()
    ->pair('2 × Bread', '$3.00')
    ->pair('1 × Cappuccino', '$2.80')
    ->total('Total', '$5.80')
    ->text('Thank you!', Receipt::CENTER, bold: true)
    ->qr('https://example.com/r/1042');

try {
    $print = $ctx->printing()->receipt($request, $receipt, 'sale-1042', printer: $chosen);
} catch (PrintRefused $refused) {
    if ($refused->reason === PrintRefused::CHOOSE) {
        $printers = $ctx->printing()->printers($request, Printing::RECEIPT);   // id, name, online, maxCopies
        // Show their names, and ask again with the id the person chose.
    }
}
```

- **You never name a computer or an address**, and can't send a printer's own
  commands: only lines, codes and, on a label, parts with a place.
- **It prints with the rights of the person whose request you pass.** They need
  `printers:print` and a role the printer was given to. Whity asks again when the
  computer takes the print. An AI app and an API key are refused.
- **In a job** there is no person. Pass null inside
  `PluginActor::act()`, and it prints as your plugin's own role: ask for
  `printers:print` for that role (`CorePermissionRequestsInterface`), and an
  admin chooses the role for the printer.
- **The key is your name for this one print.** The same key never prints twice in
  a workspace, whoever asks: you get the print it already made, with `already`
  true. Whity remembers a key until 30 days after its print ended, and always
  while it can still print. When somebody else asked for it, you hear its state
  and nothing more. With anything else on it, it is `KEY_REUSED`.
- **A key is used up whatever became of its print**, also when it failed, expired
  or was cancelled. Asking again with the same key prints nothing: you get the
  old answer, with `already` true. For "Print again", use a new key, such as
  `sale-1042-again-1`. After `UNKNOWN` it may be on paper already, so ask the
  person to look at the printer first.
- **`status($request, 'sale-1042')`** says how it went. "Sent" means that the printer took
  it. Never print again by yourself.
- **Labels** go the same way with `labels($request, [$label, …], $key)`. A
  `Label::ofSize(50, 30)` must be the size the printer is set up for: nothing is
  scaled. See [Printers](Printers.md) for its parts.

## Step 12h — Keep your customers or suppliers as core contacts (SDK 1.119)

Core's Contacts already holds customers and suppliers (`is_customer`,
`is_supplier`) with tags and the workspace's own fields. Keep your records
linked to a contact instead of keeping a second address book.

**Declare your own fields.** Implement `PluginContactFieldsInterface`:

```php
public function getContactFields(): array
{
    return [
        ['key' => 'supplier_code', 'label' => ['en' => 'Supplier code', 'ar' => 'رمز المورّد'], 'type' => 'text', 'inList' => true],
        ['key' => 'distributor_account', 'label' => ['en' => 'Distributor account', 'ar' => 'حساب الموزّع'], 'type' => 'text'],
        ['key' => 'supplier_kind', 'label' => ['en' => 'Supplier kind', 'ar' => 'نوع المورّد'], 'type' => 'select',
            'options' => ['Distributor', 'PCB house', 'Manufacturer']],
    ];
}
```

Each key is named under your plugin: `supplier_code` from `Northwind` becomes
`northwind.supplier_code`. Use that full key everywhere. `type` is one of the
custom field kinds (`text`, `textarea`, `number`, `date`, `select`,
`multiselect`, `checkbox`, `profile_ref`); both labels are required.
`Manifest\ContactFieldValidator::errors()` runs the host's checks in your own
tests.

Custom fields belong to a workspace. Your fields are made in a workspace when
it turns your plugin on (before your `onWorkspaceEnabled()` runs, so it can
fill them) and, where you were already on, the first time its contact fields
are used. When the workspace turns you off, or you are removed, they are
archived and every value is kept; turning you on brings them back. Core never
overwrites what the workspace changed on them (the label, list column or
order), and they don't count toward its 50 fields. People see them on the
contact screens, marked "From Northwind", and can match a spreadsheet column to
them in an import. They can't archive them. Be careful with `required`: a
required field is required on every contact the workspace adds, customers
too.

**Read and write contacts** through the host service, with no HTTP call and no
session:

```php
use Whity\Sdk\Contacts\ContactRejected;
use Whity\Sdk\Contacts\Contacts;

$contacts = \Whity\app(Contacts::class); // null before SDK 1.119

$supplier = $contacts?->findByField($tenantId, 'northwind.supplier_code', 'DK-0042')
    ?? $contacts?->create($tenantId, [
        'name' => 'Example Components',
        'is_customer' => false,
        'is_supplier' => true,
        'fields' => ['northwind.supplier_code' => 'DK-0042', 'northwind.supplier_kind' => 'Distributor'],
    ], $actingProfileId);

try {
    $contacts?->update($tenantId, $supplier->id, ['fields' => ['northwind.distributor_account' => 'ACC-991']], $actingProfileId);
} catch (ContactRejected $e) {
    // $e->status (403, 404, 422) and $e->field ('fields.northwind.distributor_account')
}

$suppliers = $contacts?->list($tenantId, ['is_supplier' => true, 'field' => ['northwind.supplier_kind' => 'Distributor']]);
```

Writes take the same body as `POST /api/contacts` and are checked the same
way: `$actingProfileId` must be in the workspace and hold `contacts:write`
(and a field's own edit permission, when it has one), and the contact records
who added it. In a job, act as the person who set the job up. Reads are not
permission-checked: show a person only what their own `contacts:read` allows.
`findByField()` matches the whole value, ignoring case, and returns the live
contact with the lowest id.

## Step 12i — Put leave on the calendar, and ask who is away (SDK 1.120)

A plugin that runs its own leave requests (a manager decides, then HR) can
land approved leave on core's calendar as real time off, and drop its own
record of who is away. Time off from here is the same as Calendar › Time off:
the person has no free times in bookings, and team views and "who's in" show
them as away. A busy event from `CalendarEvents::upsertExternal()` is not
time off.

```php
use Whity\Sdk\Calendar\TimeOff;
use Whity\Sdk\Calendar\TimeOffRejected;
use Whity\Sdk\Delegation\Away;

$timeOff = \Whity\app(TimeOff::class);   // null on a host older than 1.120

// HR approved leave request 123: 22 to 24 November, whole days in Amman.
try {
    $id = $timeOff?->create(
        $tenantId,
        $personId,
        '2026-11-22T00:00:00+03:00',
        '2026-11-25T00:00:00+03:00',     // the end is exclusive
        'Annual leave',
        $hrProfileId,                    // acting person: the final approver
        'northwind.leave:123',              // your reference
    );
} catch (TimeOffRejected $e) {
    // $e->reason: forbidden, not_staff, invalid_times, invalid_ref, ref_conflict
}

// The request was withdrawn.
$row = $timeOff?->byExternalRef($tenantId, 'northwind.leave:123');
if ($row !== null) {
    $timeOff->cancel($tenantId, $row['id'], $actingProfileId);
}
```

- **Who may.** Each write runs as `$actingProfileId` with the time-off
  route's checks: `calendar:write` for one's own time off, and
  `calendar:manage` too for anybody else's. The person must be staff of the
  workspace.
- **Times.** Instants with an offset or `Z`; the end is exclusive; at most a
  year. For whole days, pass the person's local midnights.
- **Your reference makes it safe to retry.** While time off with your
  `externalRef` exists in the workspace, `create()` returns its id (moving it
  to the new times and reason if they changed) and never adds a second, even
  when two retries race. A reference that names someone else's time off is
  refused with `ref_conflict`. Cancelling frees the reference.
- `forPerson($tenantId, $profileId, $fromUtc, $toUtc)` lists a person's time
  off in a range, times in UTC.

**Who decides while someone is away.** `\Whity\app(Away::class)->at($tenantId,
$profileId, $atUtc)` returns null when the person is in, or `from`, `until`,
`standInProfileId`, `covers`, `source` (`away` or `time_off`) and `timeOffId`.
Their "I'm away" period (Settings › Delegations) names the stand-in; time off
alone has none. Send one of your approvals to the stand-in only when `covers`
holds `Away::COVER_PLUGINS` (the person chose "Approvals in plugins"), and
still check the stand-in's own permissions: anything above what they may
approve waits for the person. A plugin can read this, never set it.

## Step 12j — Use core's items and stock (SDK 1.127)

Inventory is core (WHIT-1232, design section 31). A till, an online shop, a salon or a clinic plugin uses core's items, places and stock instead of keeping its own, through `$ctx->inventory()` (SDK 1.127). On an older host it throws `Context\ServiceUnavailable`.

```php
use Whity\Sdk\Inventory\{MoveLine, MoveRequest};

// The workspace is the one this call runs in (a route, an MCP tool, a job):
// no method takes a workspace id, so a plugin never reaches another one.
$ctx = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this);
$inventory = $ctx->inventory();

$match = $inventory->items()->findByBarcode($scanned);         // item, variant_id, unit
$customer = $inventory->locations()->virtual('customer');      // the other end of a sale

$moves = $inventory->stock()->move(new MoveRequest(
    actingProfileId: $cashierProfileId,                         // must hold stock:adjust
    lines: [new MoveLine($match['variant_id'], '2', $shopId, $customer->id, unit: $match['unit'])],
    sourceType: 'sale',                                          // stored as "<your plugin>.sale"
    sourceId: $receiptId,
    idempotencyKey: 'receipt-' . $receiptId,                     // a retry posts nothing twice
));
```

What to know:

- **Stock is a ledger.** Every change is a move from one place to another, and moves are never changed. A sale goes to the virtual `customer` place, waste to `loss`, a delivery comes from `supplier`. To undo, call `$inventory->stock()->reverse($moves[0]->batchKey, $profileId)`, which posts the same moves the other way.
- **Your moves carry your name.** The context's `stock()` is bound to the plugin the loader loaded, and the host prefixes `sourceType` with its name. History filters by `source_type` (`pos.sale`). `\Whity\app(Stock::class)` only reads: writing through it is refused with reason `use_plugin_context`.
- **Quantities are exact.** Send decimals as text (`'2.5'`) in a unit code (`kg`, `bag`) or the item's base unit; the host converts with whole-number fractions. `Quantity` gives you steps and decimals back, never floats.
- **Writes act as a person.** `Items::create()` and `update()` need `inventory:write`; `Stock::move()` and `reverse()` need `stock:adjust`. The plan's item limit (`inventory.items.max`, each variant counted) counts your items too; it only warns, so a create is never refused for it.
- **Refusals** throw `InventoryRejected` with a stable `reason` (`no_workspace`, `forbidden`, `not_found`, `invalid`, `conflict`, `vetoed`); branch on it, not on the message.
- **Adjust, count and transfer** (SDK 1.128). `$inventory->operations()` does what people do on the Inventory page: `adjust($placeId, 'damaged', [['variant_id' => $v, 'change' => '-2']], $profileId)`, `startCount()`, `recordCount()` and `finishCount()`, `transfer($fromId, $toId, $lines, $profileId)` and `receive()`. Each returns an `Operation` with a `number` (`ADJ-0001`) and a `status`. An adjustment or a count's differences worth more than the workspace's value comes back `waiting_approval` and posts once approved; don't treat that as a failure. They need `stock:adjust`, `stock:count` and `stock:transfer`.
- **Order from suppliers** (SDK 1.129). `$inventory->orders()->createPurchase($supplierContactId, $placeId, [['variant_id' => $v, 'quantity' => '24', 'unit' => 'bag']], $profileId)` drafts a purchase order (the supplier's price fills a line without one); `submit()` sends it and `receive()` takes in what arrived, at the order's cost. They need `purchases:write`. `inventory.order.submitting` lets you refuse an order (a budget, a blocked supplier).
- **Batches and expiry** (SDK 1.137). For an item whose `tracking` is `lot`, stock you bring in names its batch: `new MoveLine($variantId, '24', $supplier, $shop, lotCode: 'B-0412', expiresOn: '2027-03-31')`. Stock you take out may name one (`lotCode`), or core takes the batches that expire first. `$inventory->lots()->expiring()` lists what is expiring; listen for `stock.lot.expiring` and `stock.lot.expired` to act on it.
- **Listen or refuse.** `stock.moved` (and `stock.moved.async` after commit) tells you what posted. `stock.moving` runs before, inside the transaction; throw `HookVetoException` to refuse the whole post (the caller gets 409 with your reason). `inventory.item.created`, `updated` and `archived` follow the items; `inventory.operation.done`, `inventory.count.differences`, `stock.level.below_reorder` and `stock.level.restored` follow operations and reorder levels (SDK 1.128).

## Step 12k — Post to core's books (SDK 1.154)

Accounting is core (WHIT-1318, design section 32). A payroll, point-of-sale or rental plugin posts its money to the workspace's own books instead of keeping a ledger of its own, through `$ctx->accounting()` (SDK 1.154). On an older host it throws `Context\ServiceUnavailable`. A plugin that declares its services (`PluginCapabilitiesInterface`) lists `Service::ACCOUNTING`; without it the call throws `ServiceNotDeclared`.

```php
use Whity\Sdk\Accounting\{EntryRequest, EntryRequestLine};

$ctx = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this);
$books = $ctx->accounting();

$salaries = $books->accounts()->byCode('6100');
$owed = $books->accounts()->byCode('2300');
if ($books->periods()->isOpen($runDate)) {
    $entry = $books->ledger()->post(new EntryRequest(
        actingProfileId: $payrollOfficerId,                        // must hold accounting:post
        journal: 'GEN',
        date: $runDate,
        lines: [EntryRequestLine::debit($salaries->id, $grossMinor), EntryRequestLine::credit($owed->id, $grossMinor)],
        sourceType: 'payroll_run',                                  // stored as "<your plugin>.payroll_run"
        sourceId: $runId,
        idempotencyKey: 'run-' . $runId,                            // a retry posts nothing twice
    ));
}
```

What to know:

- **The ledger is double entry and append-only.** Each entry's debits equal its credits, in whole minor units of the books' base currency (fils for dinars, cents for dollars). Entries are never changed; `$books->ledger()->reverse($entry->id, $profileId)` posts the mirror.
- **Your entries carry your name.** The context's `ledger()` is bound to the plugin the loader loaded, and the host prefixes `sourceType` with its name. Accounts you add through `$books->accounts()->create()` belong to your plugin. `\Whity\app(Ledger::class)` only reads.
- **Months close.** An entry dated in a closed month, or on or before the lock date, is refused with reason `period_closed`; ask `periods()->isOpen()` first.
- **Writes act as a person.** `post()` and `reverse()` need `accounting:post`; `accounts()->create()` needs `accounting:settings`.
- **Refusals** throw `AccountingRejected` with a stable `reason` (`no_workspace`, `forbidden`, `not_found`, `invalid`, `unbalanced`, `period_closed`, `conflict`, `vetoed`, `use_plugin_context`).
- **Listen or refuse.** `accounting.entry.posted` (and `.async` after commit) tells you what posted; `accounting.entry.posting` runs before, inside the transaction; throw `HookVetoException` to refuse.
- **Invoice instead of posting by hand (SDK 1.155).** A plugin that sells (rentals, bookings, subscriptions) drafts a sales invoice with `$books->invoices()->createDraft([...], $profileId, 'booking-' . $id)` and issues it with `issue()`: core numbers it, taxes each line from its tax category (`$books->taxes()`), posts it and shows it in the customer's invoices. Credit it with `credit()`; an issued invoice is never edited. `accounting.invoice.issuing` lets a plugin refuse one (a credit limit).
- **Record what was paid (SDK 1.156).** A payment plugin records each payment that succeeded with `$books->payments()->recordReceived(new PaymentRequest($profileId, $customerId, $amountMinor, 'whity_pay', invoiceId: $invoiceId, feeMinor: $fee, externalRef: $providerPaymentId))`; the same `externalRef` records once, so a webhook delivered twice is harmless. When the provider pays out, `recordTransfer($clearing->id, $bank->id, $amountMinor, $profileId)` moves it from Money at payment providers to the bank.

## Step 12l — Add a command to team chat (SDK 1.191)

Someone typing `/` in a team chat sees Whity's commands and the ones your plugin adds. Implement `Contribute\PluginChatCommandsInterface` and point each command at one of your own POST routes:

```php
public function getChatCommands(): array
{
    return [[
        'name' => 'stock',
        'description' => ['en' => 'How many are left', 'ar' => 'كم بقي منها'],
        'hint' => ['en' => 'product', 'ar' => 'المنتج'],
        'permission' => 'bakery:read',
        'route' => '/api/bakery/chat/stock',
    ]];
}
```

The route must be registered under the same permission. It is called as the person:

```php
public function stock(Request $request): Response
{
    $typed = (string) (json_decode($request->getBody(), true)['text'] ?? '');
    $product = $this->products->find($typed);
    if ($product === null) {
        return Response::error("There is no product called “{$typed}”.", 404);
    }

    return Response::json(['data' => ['text' => "**{$product->name}**: {$product->left} left", 'share' => true]]);
}
```

- The body is `text` (what they wrote after the command), `chat_id` and `thread_root`. You never get the chat's messages or who is in it.
- `text` in your answer is shown to that person only, formatted like a message. With `share`, they can send it to the chat as their own message.
- A 4xx with a plain `error` sentence is shown to them, and what they typed stays in the box.
- Up to ten commands. `task`, `remind`, `poll`, `away` and `meet` are Whity's. A bad command is dropped with a logged reason.

## Step 12m — Add states to a core record (SDK 1.195)

Some core records go through states: each kind has one machine, with its states, the steps between them, who may take each step, and a history nobody can change. A plugin can put states of its own between two of core's. Implement `Contribute\StateMachineExtensions`:

```php
public function getStateMachineExtensions(): array
{
    return ['order' => [
        'states' => [
            ['key' => 'delivery.on_the_way', 'label' => ['en' => 'On the way', 'ar' => 'في الطريق']],
        ],
        'steps' => [
            ['from' => 'ready', 'to' => 'delivery.on_the_way', 'permission' => 'delivery:drive', 'label' => ['en' => 'Picked up', 'ar' => 'استلمها']],
            ['from' => 'delivery.on_the_way', 'to' => 'completed', 'permission' => 'delivery:drive', 'label' => ['en' => 'Delivered', 'ar' => 'سُلّمت']],
        ],
    ]];
}
```

(Orders arrive with section 45's MK4. `listing`, what a workspace sells, is there since 1.196; the subjects a host has are in its release notes.)

- **Keys** start with your plugin's namespace (`PluginNamespace::slug()`) and a dot. Each step's `permission` is one of your own. `customer: true` lets the customer take it, `automatic: true` lets a job take it with no person, `needs_reason: true` asks for a few words.
- **You only add.** You can't remove or change core's states and steps, use another plugin's, or skip: from your state a record reaches a core state only where core has that step from the state your detour began at, or goes back to that one.
- **A record is never stuck.** Core's own steps stay open while it is in your state, also after your plugin is turned off.
- **A mistake** drops that record's extension whole, with a logged reason. The same check is `Machine::problemsWith()`, so a test finds it first.

Take a step from your own code as a person, or with no person when the step is automatic:

```php
$states = \Whity\app(\Whity\Sdk\States\StateMachines::class);
try {
    $states?->take('order', $orderId, 'delivery.on_the_way', $courierProfileId);
} catch (\Whity\Sdk\States\StateRejected $e) {
    // $e->reason is stable: no_such_step, forbidden, vetoed, conflict…; the message is for people.
}
```

To refuse a step of core's, listen to `order.transitioning` and throw `HookVetoException::forEvent()`; the person sees your reason. `order.transitioned` follows a step that was taken (with an `.async` twin that a queue delivers). Both carry `tenant_id`, `id`, `subject`, `from`, `to`, `reason`, `by` (`person`, `customer`, `system`), `acting_profile_id`, `agent_id` and what the record itself adds; the second also `change_id`.

In tests, give `Testing\FakeStateMachines` a machine, your extension and a record, and take steps with no database.

## Step 12n — Use and extend the menu (SDK 1.196)

What a workspace sells is a list of listings, each on top of an inventory item ([The menu and opening hours](Menu-And-Opening-Hours.md)). Read them and price one choice:

```php
$listings = \Whity\app(\Whity\Sdk\Catalogue\Listings::class);
try {
    $price = $listings?->price($listingId, '2', [$oatMilkId]);
    // $price->totalMinor in $price->currency
} catch (\Whity\Sdk\Catalogue\CatalogueRejected $e) {
    // $e->reason is stable; the message is for the buyer.
}
```

Don't multiply prices yourself: `price()` checks that the listing is on sale, inside its hours and within its smallest and largest amount, and that the add-ons answer every question it asks.

**Price it your own way.** Implement `Contribute\ListingPricingInterface` on your main class and return your rules:

```php
final class PerDay implements \Whity\Sdk\Catalogue\ListingPricing
{
    public function key(): string { return 'rentals.per_day'; }
    public function label(): array { return ['en' => 'Price per day', 'ar' => 'السعر لليوم']; }
    public function price(ListingPriceRequest $r): ListingPrice
    {
        $days = /* from $r->options['from'] and ['to'], which core does not check */;
        if ($days < 1) {
            throw new CatalogueRejected('Choose the days.', field: 'options');
        }
        return new ListingPrice((int) $r->quantity->toDecimal() * $r->priceMinor * $days, ['en' => "$days days", 'ar' => "$days أيام"]);
    }
}
```

The key starts with your plugin's slug and never changes, because listings keep it. The price covers the whole quantity; core adds the add-ons. While your plugin is off, a listing that uses your rule is not on sale, so nobody is charged a price the rule didn't make.

**React.** `catalogue.listing.published` says something is new on the menu. `catalogue.listing.transitioning` lets you refuse a step with a reason, and the state machine (step 12m, subject `listing`) lets you add states.

**Opening hours** come as a value you can ask:

```php
$hours = \Whity\app(\Whity\Sdk\Hours\OpeningHours::class);
$schedule = $hours?->of(OpeningHours::BRANCH, $branchId);
$schedule?->isOpen(new \DateTimeImmutable());   // true when no hours are set
$schedule?->nextOpening(new \DateTimeImmutable());
```

**Bring a whole menu in (SDK 1.208).** An importer from a till makes the sections and the add-on groups first, then puts each listing in its section with the groups it asks. Every write acts as a person who holds `catalogue:write`:

```php
$sections = \Whity\app(\Whity\Sdk\Catalogue\Sections::class);
$groups = \Whity\app(\Whity\Sdk\Catalogue\AddOnGroups::class);
$drinks = $sections?->create(['name' => ['en' => 'Drinks', 'ar' => 'مشروبات']], $profileId);
$milk = $groups?->create([
    'name' => ['en' => 'Milk', 'ar' => 'الحليب'], 'min_choices' => 1, 'max_choices' => 1,
    'choices' => [['name' => 'Whole', 'is_default' => true], ['name' => 'Oat', 'price_minor' => 500]],
], $profileId);
$listings?->create(['name' => 'Latte', 'price_minor' => 3500, 'category_id' => $drinks->id, 'addon_group_ids' => [$milk->id]], $profileId);
```

Keep your own map from the till's ids to ours, and call `update()` for what you have seen before. In a group's `update()`, `choices` is the whole list: keep a choice's `id` to change it, leave one out to remove it. In tests, hand `Testing\FakeSections` and `Testing\FakeAddOnGroups` to `Testing\FakeListings::useSections()` and `useAddOnGroups()`.

## Step 12o — Coupons and offers (SDK 1.197)

If your plugin sells something, let the workspace's coupons count on it ([Coupons and offers](Menu-And-Opening-Hours.md#coupons-and-offers)). Ask what comes off each time the basket changes; nothing is kept:

```php
$promotions = \Whity\app(\Whity\Sdk\Promotions\Promotions::class);
$customer = new Customer(profileId: $profileId, guestKey: $confirmedPhone);
$off = $promotions?->discounts(new Basket('USD', [new BasketLine($listingId, 1200, $categoryId)], $deliveryMinor, $typedCode, $customer, $isFirstOrder));
// $off->totalMinor() comes off; $off->goods->perLine says how much of each line, to the last cent.
// $off->code says why the typed code did not count: branch on ->reason, show the message.
```

Then, **in the transaction that keeps the booking**, count it as used:

```php
try {
    $promotions?->redeem($off, 'rentals.booking', $bookingId, $customer);
} catch (PromotionRejected $e) {
    // Somebody else took the last one. Roll back, and ask for the discounts again.
}
```

`redeem()` locks the promotion and looks at its limits again, so ten people after the last use get one between them. Calling it twice for the same booking counts once. When the booking is cancelled, call `release('rentals.booking', $bookingId)` and the use is free again.

Only give a `guestKey` you confirmed, such as a phone number that got a code: without that, a limit per customer is a limit per phone number somebody typed.

**A condition of your own.** Implement `Contribute\PromotionConditionsInterface` on your main class and return, say, `rentals.members` with a label in both languages. People tick it on a coupon, and core asks your `holds()` each time it prices a basket. Keep it quick and change nothing in it. While your plugin is off, or when `holds()` throws, the coupon doesn't count.

**A coupon for one customer (SDK 1.204).** When somebody earned a discount in your plugin, give them a coupon of their own. Name what earned it: the same source never makes two, so a retried job is safe.

```php
$coupons = \Whity\app(\Whity\Sdk\Promotions\CouponIssuer::class);
$coupon = $coupons?->issue(new NewCoupon(
    $profileId, 'referrals.attribution', $attributionId,
    ['en' => 'Thanks for the friend', 'ar' => 'شكراً على الصديق'],
    percentBp: 1000, expiresAt: new \DateTimeImmutable('+90 days'), codePrefix: 'FRIEND',
));
// $coupon->code is in their area under Rewards; only they can use it.
$coupons?->revoke('referrals.attribution', $attributionId); // a refund: it takes nothing off from now on
```

The person must be a member or a customer of the workspace (`PromotionRejected::NOT_A_CUSTOMER` otherwise). In tests, hand `Testing\FakeCouponIssuer` your `Testing\FakePromotions` and the coupon counts there too.
## Step 12p — Add to a marketplace (SDK 1.198)

A workspace can run a **platform** that other workspaces, its **vendors**, sell on. A workspace is on one platform at most. What a vendor does stays in the vendor's workspace; the platform's own tables are the only ones its owner reads across vendors.

Ask the host service where the workspace stands:

```php
$platforms = \Whity\app(\Whity\Sdk\Platform\Platforms::class);
$place = $platforms?->membership();
if ($place?->sells()) {
    $fee = $platforms->rule($place->platformId, 'delivery.base_fee_minor', $order->createdAt);
}
```

- `owned()` is the platform this workspace runs. Any platform id that is neither its own nor the one it is on is refused with `not_found`, so an id from a request opens nothing.
- `rule()` and `commission()` take a moment: an order keeps the rules of the day it was made.
- `limit('listings.max')` is what the vendor's plan on the platform allows, beside the workspace's own plan. The lower one counts.

Add to every platform with optional interfaces, all in `Whity\Sdk\Contribute`. They count while your plugin is on in the OWNER's workspace:

| Interface | Adds |
|---|---|
| `PlatformRulesInterface` | Typed rules the owner sets. Keys start with your plugin's name: `delivery.base_fee_minor`. |
| `PlatformSignupInterface` | Up to 10 questions for a workspace that applies, after the platform's own form. |
| `PlatformCategoryFieldsInterface` | Up to 10 fields of a category. |
| `PlatformReportsInterface` | Reports, each a `Platform\PlatformReport`: a label, columns and the rows of a period. |
| `PlatformScreensInterface` | Your own screens as tabs of the platform's console. |

Refuse a vendor, or hear about one:

```php
Events::PLATFORM_VENDOR_APPROVING => static function (array $payload): array {
    if (($payload['answers']['delivery.licence_number'] ?? '') === '' && $payload['way'] !== 'invited') {
        throw new HookVetoException(Events::PLATFORM_VENDOR_APPROVING, 'This vendor has not given its licence number.');
    }

    return $payload;
},
```

Every `platform.*` event runs in the workspace that owns the platform, whoever acted, with `tenant_id` (the owner's), `platform_id` and `vendor_id`. The vendor's workspace id is not in it. If your check throws anything else, Whity refuses too. On an open platform a vendor you refuse waits for a person instead of joining at once.

Keep your own rows per platform in a table with `platform_id`, listed with `TenantTableRegistry::withPlatformTable()`; see "The platform predicate" in [Tenant isolation](TENANT_ISOLATION.md). In your tests, `Testing\FakePlatforms` answers and refuses as the host does.

## Step 13 — Declare it in `plugin.json` instead (SDK 1.47)

Everything a plugin only *declares* can live in a JSON file instead of PHP methods: its identity and requirements, permissions, roles, `blocks` screens, owned tables, data types and limits. Put `plugin.json` next to an empty class:

```php
<?php

declare(strict_types=1);

namespace CakeOrders;

final class CakeOrdersPlugin extends \Whity\Sdk\Manifest\ManifestPlugin
{
}
```

```json
{
  "manifest": "whity.plugin/1",
  "plugin": { "name": "CakeOrders", "version": "1.0.0", "label": { "en": "Cake orders", "ar": "طلبات الكيك" } },
  "requires": { "sdk": "^1.47" },
  "permissions": [
    { "slug": "cake_orders:read", "label": { "en": "See cake orders", "ar": "عرض طلبات الكيك" } }
  ],
  "roles": {
    "baker": { "label": { "en": "Baker", "ar": "خباز" }, "permissions": ["cake_orders:read"] }
  },
  "screens": [
    {
      "id": "cake-orders-today",
      "label": { "en": "Today's orders", "ar": "طلبات اليوم" },
      "permission": "cake_orders:read",
      "blocks": [{ "type": "heading", "level": 2, "text": "Today" }]
    }
  ]
}
```

`ManifestPlugin` answers every capability from the file, in the same shape the PHP interfaces return, so the host registers a manifest plugin exactly like any other plugin. The full format is in [`sdk/resources/plugin-manifest.schema.json`](../../sdk/resources/plugin-manifest.schema.json). `Whity\Sdk\Manifest\ManifestValidator` is authoritative.

**The manifest is checked as a whole, and refused as a whole.** A role may grant only permissions the manifest declares. A screen must be gated by one of them, and its blocks must pass the block contract. A data type must live in a table declared under `tables` with scope `tenant`, and a limit's key must start with the plugin's lowercase name. Every label needs `en` and `ar`, and an unknown key anywhere is an error, not a silent no-op. When anything fails, the constructor throws `InvalidManifestException` with every error, and the plugin doesn't load. Loading half of it would leave a role granting a permission that was dropped.

**A role has a name in every language since SDK 1.258.** In PHP, `getRoles()` takes `'label' => ['en' => 'Lab manager', 'ar' => 'مدير المختبر']` beside `description`; in a manifest it is the `label` you already write. People read it wherever Whity names the role, and a workspace can write its own name in Translations, domain `roles`. Without one, `lab_manager` reads "Lab manager" in every language.

**A role can be private since SDK 1.241.** `"private": true` on a role says its holders are private people, such as the learners of a school. Core leaves them out of its lists of people for connected AI apps, and they are not part of team chat. See [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md#private-roles-whit-1735). Your own routes and tools decide for themselves.

**More of it is data since SDK 1.163 (D4).** `plugin.json` also takes `settings`, `notifications`, `jobs`, `dashboard`, `onboarding`, `contactFields` and `themes`, each in the shape its PHP interface returns (`PluginSettingsInterface`, `PluginNotificationsInterface`, `PluginDashboardInterface`, `PluginOnboardingInterface`, `PluginContactFieldsInterface`, `PluginThemesInterface`):

```json
{
  "settings": {
    "lead_days": { "type": "int", "default": 2, "min": 0, "max": 30, "label": { "en": "Days of notice", "ar": "أيام الإشعار" } }
  },
  "notifications": {
    "order_ready": { "label": { "en": "Cake order ready", "ar": "طلب الكيك جاهز" }, "emailDefault": true }
  },
  "jobs": {
    "orders.remind": { "class": "CakeOrders\\RemindJob", "schedule": "0 7 * * *" },
    "orders.export": { "class": "CakeOrders\\ExportJob", "submittable": true }
  },
  "themes": ["themes/harbour.json"]
}
```

A job's `class` implements `JobInterface` and takes no constructor arguments; `schedule` is a five-field cron expression; `submittable` lets a workspace ask for it. A handler that needs collaborators stays in PHP: override `getJobs()` and call the parent for the rest. `themes` lists theme files inside the plugin, each in the format of `schemas/theme/v1.json`. `skins` lists skin folders (SDK 1.238), such as `["skin"]`, each with a `skin.json` ([50-skins](../design/50-skins.md)). An onboarding `status` and a dashboard `source` are GET routes, so a subclass adds them in PHP.

**Check it before you install it.** `whity-cli plugin validate <plugin directory>` runs the same check offline, with no database and no running Whity, and also reads each theme file. It prints every problem with its path and exits non-zero; `--json` gives the result to a script.

**Behaviour stays in PHP, in the same class.** JSON declares no routes, hooks or migrations. Override the method and call the parent to keep the declared part:

```php
public function getRoutes(): array
{
    return [/* your routes and handlers */];
}

public function getPermissions(): array
{
    return [...parent::getPermissions(), 'cake_orders:export'];
}
```

**Reloads.** Editing `plugin.json` changes the plugin tree's fingerprint, so a reload picks it up just as it does a PHP edit.

**Why prefer it.** The declarations become data that tools can read, diff and generate. This is the format Whity Builder publishes, and editor M7's plugin manifest is the same format. Plugin screen and nav labels are English-only in the host today; the manifest already carries the Arabic (`labelAr` on each screen), ready for when the host reads it.

## Checklist

- [ ] Directory `plugins/HelloWorld/` with namespace prefix `HelloWorld\`.
- [ ] Class implements [`PluginInterface`](../../sdk/src/PluginInterface.php)
      exactly (`declare(strict_types=1)`, PSR-12, PHPDoc).
- [ ] Routes return `Response` objects; public route is `GET /api/hello`.
- [ ] Permissions use `resource:action` colon notation.
- [ ] Hooks subscribe only to events the core actually dispatches
      (e.g. `user.creating`) and return the payload.
- [ ] Migrations are idempotent and tenant-scoped. Adding a column to a table
      you already shipped uses `MigrationSchema::addColumnIfMissing()`, not a
      hand-written driver branch (Step 5).
- [ ] Every reference is either enforced by a `FOREIGN KEY` or declared in the
      owning data type's `blocks_delete` / `cascade_delete` —
      `php scripts/ci-undeclared-reference-guard.php path/to/YourPlugin` is
      clean. (This does **not** ask you to add foreign keys; it asks you not to
      have relationships core cannot see.)
- [ ] A test under `tests/` exercises the plugin; full suite + PHPStan are green.
- [ ] (Optional) Frontend feature descriptors validate: own permission, own
      registered GET `basePath`, matching route permission (Step 8).
- [ ] (Optional) MCP-exposed routes carry `operationId`, `summary`, and a
      resolved request schema so AI clients receive full parameter guidance
      (Step 9).
- [ ] (Optional) Async jobs declare **bare** names, are idempotent, scope their
      queries to the restored tenant, and opt into `getSubmittableJobs()` only
      where a tenant may legitimately trigger the work on demand (Step 10).
- [ ] (Optional) Audited events declare **bare** names with an explicit
      `targetType` and `idKey`, and are dispatched via
      `Events::forPlugin($this->getName(), …)` rather than a hand-written
      prefix (Step 11).
- [ ] (Optional) Document rendering checks `isAvailable()` before assembling
      anything expensive, handles `RenderRejectedException` and
      `RenderUnavailableException` **separately** (one is permanent, the other
      is the default state of a fresh install). Long documents are rendered
      in a job, not a request (Step 12).

See [Architecture.md](./Architecture.md) for how this all fits together.

## Distributing a real plugin

Example plugins live in core; **real plugins live in their own repositories**
and install by deploy-copy. The packaging template, install/uninstall steps,
and the deploy-time `generate:openapi` requirement are documented in
[Plugin-Distribution.md](./Plugin-Distribution.md) (established by the
`whity/plugin-announcements` pilot).
