<?php

/**
 * Whity Core FrankenPHP Entry Point
 *
 * Bootstrap entry point for FrankenPHP persistent workers.
 * Initializes all components and handles incoming HTTP requests in a persistent loop.
 * Also supports console commands when invoked via CLI.
 */

declare(strict_types=1);

// Check if running from CLI
$isCli = php_sapi_name() === 'cli';

if ($isCli && isset($argv[1])) {
    // Handle console commands - load autoloader first
    $command = $argv[1];

    // Load environment variables from .env file (skip if already set)
    $envFile = dirname(__DIR__) . '/.env';
    if (file_exists($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            foreach ($lines as $line) {
                // Skip comments and empty lines
                if (empty(trim($line)) || strpos(trim($line), '#') === 0) {
                    continue;
                }

                // Parse KEY=VALUE format
                if (strpos($line, '=') !== false) {
                    [$key, $value] = explode('=', $line, 2);
                    $key = trim($key);
                    $value = trim($value);

                    // Only set if not already in environment
                    if (!getenv($key) && !isset($_ENV[$key])) {
                        $_ENV[$key] = $value;
                        putenv("{$key}={$value}");
                    }
                }
            }
        }
    }

    // Require composer autoloader
    require dirname(__DIR__) . '/vendor/autoload.php';

    // The service-container helpers (\Whity\app / \Whity\register_service), as
    // bin/whity-cli has always loaded them. They are NOT autoloaded — helpers.php
    // is a plain function file, and the HTTP path below requires it explicitly —
    // so without this line every command dispatched through THIS entry point ran
    // with no container at all: `queue:work` could not register the Database
    // service a plugin's job handler resolves, and any plugin using the
    // documented container seam fatalled on an undefined function rather than
    // failing through the loader's error boundary. Same command reached through
    // whity-cli worked, which is what made it invisible.
    require_once dirname(__DIR__) . '/src/helpers.php';

    if ($command === 'generate:openapi') {
        $className = 'Whity\Console\GenerateOpenApiSchemaCommand';
        exit($className::execute($argv));
    }

    if ($command === 'migrate') {
        $migrationsCommand = new \Whity\Cli\Commands\MigrationsCommand();
        // Remove script name and command name, pass remaining arguments
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'migrate' command
        exit($migrationsCommand->execute($argv));
    }

    if ($command === 'seed') {
        $seedCommand = new \Whity\Cli\Commands\SeedCommand();
        // Remove script name and command name, pass remaining arguments
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'seed' command
        exit($seedCommand->execute($argv));
    }

    if ($command === 'revoked-tokens:cleanup') {
        $db = \Whity\Database\Database::connect();
        $cleanupCommand = new \Whity\Commands\RevokedTokensCleanupCommand($db->getPdo());
        $cleanupCommand->execute();
        exit(0);
    }

    // The safety net under the billing service's notifications (migration 149).
    //
    // Deliveries are best-effort with bounded retries, so this is what makes a
    // missed one cost a delay rather than a customer who paid and cannot get in.
    // Registered as a queue job too, but a deployment that runs no scheduler and
    // no worker would have that job registered, invocable, and never invoked —
    // indistinguishable from working until somebody pays. So it is also a plain
    // command a cron can call, like the two sweeps below.
    //
    // THE PORTAL IS BUILT EXACTLY AS THE HTTP PATH BUILDS IT — by the same
    // factory, so "configured" cannot come to mean two different things and a
    // deployment cannot reconcile against a service it does not otherwise
    // talk to.
    if ($command === 'billing:reconcile-access') {
        $db = \Whity\Database\Database::connect();

        $limit = null;
        foreach ($argv as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--limit=')) {
                $limit = max(1, (int) substr($arg, 8));
            }
        }

        exit((new \Whity\Commands\BillingReconcileAccessCommand(
            $db->getPdo(),
            \Whity\Core\Billing\External\BillingPortalFactory::fromEnvironment(),
        ))->execute($limit));
    }

    // The sweep that keeps a per-device subscription billing for the devices
    // that actually exist. Without it "per device" is a label on a price: a
    // tenant activates nine more scanners and is billed for the three they
    // started with, every month, until somebody notices.
    //
    // Scheduled like the access sweep and for the same reason — it is also
    // registered as a queue job, and a deployment running no worker would have
    // that job registered, invocable and never invoked.
    if ($command === 'billing:sync-device-quantity') {
        $db = \Whity\Database\Database::connect();

        $limit = null;
        foreach ($argv as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--limit=')) {
                $limit = max(1, (int) substr($arg, 8));
            }
        }

        exit((new \Whity\Commands\BillingSyncDeviceQuantityCommand(
            $db->getPdo(),
            \Whity\Core\Billing\External\BillingPortalFactory::fromEnvironment(),
        ))->execute($limit));
    }

    // The sweep that turns what referred customers paid into what affiliates
    // earned. Without something calling it the whole programme is a schema:
    // codes attach to workspaces, workspaces pay, and the commission ledger
    // stays empty — which looks exactly like a programme nobody has used yet.
    //
    // Reads BOTH the local invoice table and the billing service, because a
    // workspace that moved from one to the other earned its referrer money in
    // both places.
    if ($command === 'affiliate:accrue-commissions') {
        $db = \Whity\Database\Database::connect();

        $limit = null;
        foreach ($argv as $arg) {
            if (is_string($arg) && str_starts_with($arg, '--limit=')) {
                $limit = max(1, (int) substr($arg, 8));
            }
        }

        exit((new \Whity\Commands\AffiliateAccrueCommissionsCommand(
            $db->getPdo(),
            \Whity\Core\Billing\External\BillingPortalFactory::fromEnvironment(),
        ))->execute($limit));
    }

    // The retention sweep for form attachments nobody ever submitted (migration
    // 134). A `file` answer's bytes are written BEFORE the submission exists —
    // they have to be — so every abandoned form leaves an object no row will
    // ever reference. See \Whity\Core\Form\FormUploadSweeper for why a TTL beats
    // the alternatives, and docs/wiki/Cron-Operations.md for the schedule.
    //
    // THE DRIVER IS BUILT THE SAME WAY THE HTTP PATH BUILDS IT, and that is
    // load-bearing rather than ceremony: an entitled tenant's uploads live in
    // that tenant's own bucket, so a sweep holding only the platform default
    // would delete the rows and then fail to find the objects — reporting a
    // successful sweep while the storage bill kept growing. Six lines to get
    // the same TenantRoutingStorageDriver the writes used.
    if ($command === 'form-uploads:sweep') {
        $db = \Whity\Database\Database::connect();
        $sweepCommand = new \Whity\Commands\FormUploadsSweepCommand(
            \Whity\Core\Form\FormUploadSweeper::forInstallation(
                $db->getPdo(),
                $_ENV,
                getenv('STORAGE_ROOT') ?: (dirname(__DIR__) . '/storage')
            ),
            new \Whity\Core\Form\UnsentUploadsSwitch(new \Whity\Core\Settings\GlobalSettingsRepository($db->getPdo()))
        );
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'form-uploads:sweep'
        exit($sweepCommand->execute($argv));
    }

    // WHIT-1001: can this deployment print documents, and if not, the fix.
    if ($command === 'render:check') {
        $renderCheckCommand = new \Whity\Cli\Commands\RenderCheckCommand();
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'render:check' command
        exit($renderCheckCommand->execute($argv));
    }

    if ($command === 'update:check') {
        $updateCheckCommand = new \Whity\Cli\Commands\UpdateCheckCommand();
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'update:check' command
        exit($updateCheckCommand->execute($argv));
    }

    if ($command === 'queue:work') {
        $queueWorkCommand = new \Whity\Cli\Commands\QueueWorkCommand();
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'queue:work' command
        exit($queueWorkCommand->execute($argv));
    }

    if ($command === 'schedule:run') {
        $scheduleRunCommand = new \Whity\Cli\Commands\ScheduleRunCommand();
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'schedule:run' command
        exit($scheduleRunCommand->execute($argv));
    }

    // WC-status-page: the service-health collector behind /status. Runs as its
    // own container so it keeps recording while the app tier is unreachable —
    // the one failure an in-app probe structurally cannot observe.
    if ($command === 'health:watch') {
        $healthWatchCommand = new \Whity\Cli\Commands\HealthWatchCommand();
        array_shift($argv); // Remove script name
        array_shift($argv); // Remove 'health:watch' command
        exit($healthWatchCommand->execute($argv));
    }

    echo "Unknown command: {$command}\n";
    echo "Available commands:\n";
    echo "  generate:openapi           Generate OpenAPI 3.0 schema\n";
    echo "  migrate                    Manage database migrations\n";
    echo "  seed                       Seed database with default data\n";
    echo "  revoked-tokens:cleanup     Cleanup expired revoked tokens\n";
    echo "  form-uploads:sweep         Delete form attachments nobody ever submitted\n";
    echo "  billing:reconcile-access   Re-ask the billing service who may use paid features\n";
    echo "  billing:sync-device-quantity  Bill per-device subscriptions for the devices in service\n";
    echo "  affiliate:accrue-commissions  Turn referred customers' payments into affiliate commissions\n";
    echo "  update:check               Compare the core version against the latest GitHub release\n";
    echo "  render:check               Check the document renderer: connected, same version, shared secret\n";
    echo "  queue:work                 Run the durable async job worker loop\n";
    echo "  schedule:run               Run the cron-tick scheduler (exactly-once per minute)\n";
    echo "  health:watch               Sample service health for the public /status page\n";
    exit(1);
}

use Whity\Database\Database;
use Whity\Core\Router;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\PluginLoader;
use Whity\Core\PluginRoleSeeder;
use Whity\Auth\JwtParser;
use Whity\Auth\JwtSecretGuard;
use Whity\Auth\RoleChecker;
use Whity\Auth\AuthHandler;
use Whity\Http\RbacMiddleware;
use Whity\Http\HttpKernel;
use Whity\Http\Cors;
use Whity\Http\SecurityHeaders;
use Whity\Http\WorkerRuntime;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\Middleware\RequestBodyValidator;
use Whity\Api\UsersApiHandler;
use Whity\Api\EmailVerificationHandler;
use Whity\Api\RegisterApiHandler;
use Whity\Core\Identity\EmailVerificationService;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\TenantEmailDomainPolicyService;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Identity\TokenEmailVerificationProvider;
use Whity\Core\Mail\MailerFactory;
use Whity\Api\RolesApiHandler;
use Whity\Api\TenantsApiHandler;
use Whity\Api\PermissionsApiHandler;
use Whity\Api\PluginsApiHandler;
use Whity\Api\MigrationsApiHandler;
use Whity\Api\AdminApiHandler;
use Whity\Api\OusApiHandler;
use Whity\Api\OuTypesApiHandler;
use Whity\Api\DelegationsApiHandler;
use Whity\Api\FrontendFeaturesApiHandler;
use Whity\Api\MeCapabilitiesApiHandler;
use Whity\Api\PermittedActionsApiHandler;
use Whity\Api\NavigationApiHandler;
use Whity\Api\HealthApiHandler;
use Whity\Api\BuildApiHandler;
use Whity\Api\OpenApiHandler;
use Whity\Api\IdentityProvidersApiHandler;
use Whity\Api\TenantEmailDomainApiHandler;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Delegation\DelegationService;
use Whity\Core\Relations\PersonRepository;
use Whity\Core\Relations\RelationRepository;
use Whity\Core\Relations\RelationResolver;
use Whity\Api\PersonsApiHandler;
use Whity\Api\RelationsApiHandler;
use Whity\Api\TwoFactorHandler;
use Whity\Api\AiPrincipalsApiHandler;
use Whity\Api\AuditLogApiHandler;
use Whity\Api\McpToolsAdminHandler;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Log\ErrorLogLogger;
use Whity\Core\Tenant\TenantContext;
use Whity\Auth\TotpService;
use Whity\Auth\BackupCodesService;
use Whity\Auth\TokenValidator;
use Whity\Auth\LoginThrottleService;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\RateLimit\SharedStoreRateLimitStore;
use Whity\Core\RateLimit\RateLimitMiddleware;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Mcp\Auth\McpTokenHandler;
use Whity\Mcp\Auth\OAuth\ProtectedResource;
use Whity\Mcp\Connect\McpConnectHandler;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\Lifecycle\CancelledNotificationHandler;
use Whity\Mcp\McpFeatureDisabledException;
use Whity\Mcp\Notifications\CatalogSignature;
use Whity\Mcp\Notifications\ListChangedNotifier;
use Whity\Mcp\RateLimit\McpRateLimiter;
use Whity\Mcp\Lifecycle\InitializeHandler;
use Whity\Mcp\Lifecycle\DiscoverHandler;
use Whity\Mcp\Lifecycle\PingHandler;
use Whity\Mcp\Prompts\CorePrompts;
use Whity\Mcp\Prompts\PromptRegistry;
use Whity\Mcp\Prompts\PromptsGetHandler;
use Whity\Mcp\Prompts\PromptsListHandler;
use Whity\Mcp\Resources\ResourceDeriver;
use Whity\Mcp\Resources\ResourcesListHandler;
use Whity\Mcp\Resources\ResourcesReadHandler;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Transport\McpTransportHandler;
use Whity\OpenAPI\CoreApiSchemas;

// Load environment variables from .env file (skip if already set)
$envFile = dirname(__DIR__) . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        foreach ($lines as $line) {
            // Skip comments and empty lines
            if (empty(trim($line)) || strpos(trim($line), '#') === 0) {
                continue;
            }

            // Parse KEY=VALUE format
            if (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Only set if not already in environment
                if (!getenv($key) && !isset($_ENV[$key])) {
                    $_ENV[$key] = $value;
                    putenv("{$key}={$value}");
                }
            }
        }
    }
}

// Require composer autoloader
require dirname(__DIR__) . '/vendor/autoload.php';

// Require helpers
require_once dirname(__DIR__) . '/src/helpers.php';

// 0. Capture the worker boot timestamp (drives the health endpoint's uptime).
//    A FrankenPHP worker survives across many requests, so this is the start of
//    the worker process, not of any single request.
$bootTimestamp = time();

// 0b. Build the application PSR-3 logger (WC-18/WC-20 observability). A minimal
//     error_log-backed logger is used so structured audit/observability records
//     (tenant isolation bypass, plugin error boundaries) reach the container's
//     stderr without adding a logging dependency. Wired into TenantContext below
//     and the tenant isolation middleware.
$logger = new ErrorLogLogger();
TenantContext::setLogger($logger);

// WC-d: error tracker for uncaught exceptions. Null until ERROR_TRACKER_DSN
// (or SENTRY_DSN) is configured; when active it captures each uncaught error
// with secret-free context (release, tenant_id, request_id, loaded plugins +
// versions). Selection is config-driven so activation is a deploy-time env change.
$errorTracker = \Whity\Core\Observability\ErrorTrackerFactory::fromEnv($_ENV);

// 1. Initialize database connection. Only web requests get a limit on their
// queries (WHIT-2032): the workers and the command line boot this same file
// (WHITY_HOST_KERNEL_BOOT), and their work may rightly take long.
$db = PHP_SAPI === 'cli' || defined('WHITY_HOST_KERNEL_BOOT') ? Database::connect() : Database::connectForWeb();
// WHIT-2122: the workers start together. Their connections must not all reach their age together.
$db->setMaxLifetimeSeconds(WorkerRuntime::spread($db->getMaxLifetimeSeconds()));
// Expose the shared, lazy, self-healing Database service to plugin route
// handlers (WC-169): plugins resolve it at request time via
// \Whity\app(Database::class) — the same service container the HookManager
// already uses — so they reuse the worker's single connection instead of
// opening their own. Lazy: registering it does not open a socket.
\Whity\register_service(Database::class, $db); // @phpstan-ignore-line

// 2. Initialize router
// WC-206: '/v1' prefix applied to all versioned routes automatically so
// handlers can be registered as '/api/users' and resolve to '/api/v1/users'.
// Infrastructure probes (/api/health, /api/version, /api/openapi.json) use
// registerUnversioned() and are never prefixed.
$router = new Router('/v1');

// 3. Initialize JWT parser
$appEnv = $_ENV['APP_ENV'] ?? 'production';
// Outside development the JWT secret must be present AND >= 32 chars; a missing or
// short secret is brute-forceable, so the app refuses to start (WC-53).
JwtSecretGuard::assertValid(
    isset($_ENV['JWT_SECRET']) ? (string)$_ENV['JWT_SECRET'] : null,
    $appEnv
);
$jwtSecret = $_ENV['JWT_SECRET'] ?? 'dev_secret_key_change_in_production';
$jwtParser = new JwtParser($jwtSecret);

// 3b. Resolve the TOTP secret-encryption key (WC-95).
// Single source of truth shared by the setup/confirm path and the login-validation path so the
// 2FA secret is always encrypted and decrypted with the SAME key. Fails fast in non-development
// when ENCRYPTION_KEY is missing/empty, mirroring the JWT_SECRET guard above.
$totpService = TotpService::fromEnv();

// 4. Initialize permission registry
$permissionRegistry = new PermissionRegistry();
// Eagerly register the canonical core permission set (WC-13/PR #86). A lazy
// fallback exists in the registry, but registering up front is cleaner and makes
// the core catalogue available before the first request.
$permissionRegistry->registerCorePermissions();
// Registered as a service so a plugin resolving the permission catalogue gets
// the SAME instance the plugin loader fills below.
//
// It was not, and the failure was silent: the container's auto-instantiation
// fallback happily built a fresh, EMPTY PermissionRegistry (concrete class, one
// OPTIONAL constructor argument), so `\Whity\app(PermissionRegistry::class)
// ->exists('some_plugin:manage')` answered false for a permission the plugin
// had declared and the loader had accepted. The caller failed closed with
// nothing thrown and nothing logged. The registry is now marked
// {@see \Whity\Core\Container\HostWiredService} so a missing registration
// throws loudly instead of resolving to an empty catalogue — but the fix for
// THIS host is to register the real one, here and in the CLI kernel alike.
\Whity\register_service(PermissionRegistry::class, $permissionRegistry); // @phpstan-ignore-line

// 4b. Initialize hook manager (durable event spine wired in) and register it.
// dispatchAsync now PERSISTS each async event to domain_events + the relay
// outbox (WC-154/#162) via the shared per-worker connection — replacing the
// retired log-only Queue stub that dropped every event. Using the same $db
// connection as the API handlers lets an event enlist in the caller's
// transaction when one is open (transactional outbox).
$hookManager = new HookManager(
    new \Whity\Core\Events\DomainEventStore($db->getPdo()),
    $logger
);
\Whity\register_service(HookManager::class, $hookManager); // @phpstan-ignore-line

// 4c. Resource-type catalogue (WC-712 §2): the vocabulary of which KINDS of
// record may carry a role grant. Constructed AFTER the hook manager so a
// registration is announced on the durable spine; the plugin loader below fills
// it from the plugins actually loaded.
//
// Registered as a service so plugins and handlers resolve the SAME instance the
// loader populated. A second instance would answer "unregistered" for every
// plugin type and silently refuse grants that are in fact declared.
//
// Worker-level state rebuilt per boot, so unloading a plugin removes its types
// with no unregister API — the property PermissionRegistry already relies on.
$resourceTypeRegistry = new \Whity\Core\RBAC\ResourceTypeRegistry($hookManager);
$resourceTypeRegistry->registerCoreResourceTypes();
\Whity\register_service(\Whity\Core\RBAC\ResourceTypeRegistry::class, $resourceTypeRegistry); // @phpstan-ignore-line

// Agent presets (WHIT-815): core's from database/agent-presets; plugin and
// Whity Builder presets join at boot (WHIT-818).
$agentPresetRegistry = new \Whity\Core\Agent\AgentPresetRegistry();
\Whity\register_service(\Whity\Core\Agent\AgentPresetRegistry::class, $agentPresetRegistry); // @phpstan-ignore-line

// 4c-ante. Organizational-unit TYPE catalogue (#822): which KINDS of unit a
// plugin may contribute to a tenant's tree (campus, faculty, clinic, ward).
// Constructed after the hook manager so a registration is announced on the
// durable spine; the plugin loader below fills it from the plugins actually
// loaded, stamping each key with the plugin's own namespace.
//
// Registered as a service for the same reason as the resource-type catalogue:
// a handler that built its own instance would see none of the plugins'
// contributions, and `GET /api/ou-types/catalog` would tell an administrator
// that the type their plugin ships does not exist.
//
// Note this catalogue is NOT the vocabulary — that is per-tenant data in
// `ou_types` (migration 102), because one tenant's faculty is another's region.
// This governs only which keys CODE may contribute.
$ouTypeRegistry = new \Whity\Core\Ou\OuTypeRegistry($hookManager);
$ouTypeRegistry->registerCoreOuTypes();
\Whity\register_service(\Whity\Core\Ou\OuTypeRegistry::class, $ouTypeRegistry); // @phpstan-ignore-line

// 4c-ante-quater. TIME-WINDOW TYPE catalogue (#1070): which KINDS of named
// period a plugin may contribute to a tenant's vocabulary, and how those kinds
// nest. Exactly the shape of the OU-type catalogue above and for exactly the
// same reason: a period vocabulary is tenant data (one deployment reasons in a
// crop year and its growing seasons, another in a kiln campaign and its firing
// runs) and a core enumeration would have to contain both.
//
// This catalogue is NOT the vocabulary — that is per-tenant data in
// `time_window_types` (migration 126). This governs only which keys CODE may
// contribute, and registering it as a service is what keeps
// `GET /api/v1/time-window-types/catalog` from telling an administrator that
// the type their plugin ships does not exist.
$windowTypeRegistry = new \Whity\Core\TimeWindow\WindowTypeRegistry($hookManager);
$windowTypeRegistry->registerCoreWindowTypes();
\Whity\register_service(\Whity\Core\TimeWindow\WindowTypeRegistry::class, $windowTypeRegistry); // @phpstan-ignore-line

// 4c-ante-bis. Document ROUTING RULE catalogue (#947 item 3): WHICH rule kinds a
// route step may name. Core owns two, `role` and `role_below_actor`, and both are
// generic in the strong sense — every deployment has roles and every deployment
// has a unit tree — so both resolve correctly on an install core has never seen.
// The plugin loader below adds whatever plugins contribute, namespaced under the
// plugin name IT supplies, so no plugin can mint a bare kind and shadow core's.
//
// Registered as a service for the same reason the resource-type catalogue is: a
// handler that built its own instance would see none of the plugins'
// contributions, and `GET /api/routing-rules` would tell an author that the kind
// their plugin ships does not exist — while a route already naming it would fail
// to resolve at send time.
//
// The two core resolvers take the PDO handle because they query memberships;
// they are the only routing rules core ships, and anything narrower than "holders
// of a role, optionally within my subtree" is a particular organisation's idea of
// "the next people" and belongs in a plugin.
//
// #999 adds two more core kinds and one shared catalogue. `explicit` is the
// enumerated case expressed as a RULE, so a hand-picked set and a computed set
// are the same object and an admin need not decide up front which they are
// making. `group` dereferences a NAMED USER GROUP — the whole point of the
// feature: one node saying "instructors", not a thousand nodes for a thousand
// instructors.
//
// The construction order below is forced by a genuine cycle: the `group`
// resolver needs the group resolver, which needs THIS REGISTRY to resolve
// whatever kind the group is defined as. It is broken with a closure rather than
// a setter, so a kind a plugin registers later (below, in the loader) is still
// visible to a group defined against it.
$routingRuleRegistry = new \Whity\Core\Document\Routing\RoutingRuleRegistry($hookManager);
$userGroupRepository = new \Whity\Core\Group\UserGroupRepository($db->getPdo());
$groupResolver = new \Whity\Core\Group\GroupResolver(
    $db->getPdo(),
    $userGroupRepository,
    static fn (): \Whity\Core\Document\Routing\RoutingRuleRegistry => $routingRuleRegistry
);
$routingRuleRegistry->registerCoreRoutingRules(
    new \Whity\Core\Document\Routing\RoleRuleResolver($db->getPdo()),
    new \Whity\Core\Document\Routing\RoleBelowActorRuleResolver($db->getPdo()),
    new \Whity\Core\Audience\ExplicitRuleResolver(),
    new \Whity\Core\Group\GroupRuleResolver($groupResolver)
);
\Whity\register_service(\Whity\Core\Document\Routing\RoutingRuleRegistry::class, $routingRuleRegistry); // @phpstan-ignore-line

// WHIT-918 (#1722). WHAT A ROUTE TRAVELS ON. Routes name a subject by type and
// id (migration 224); the provider for a type answers for it. Core registers
// `document` and, since WHIT-920 (#1724), `form_submission`; plugin records follow.
// Registered here AND in BaseCommand::setupKernel(), so the CLI knows them too.
$routeSubjectRegistry = new \Whity\Core\Document\Routing\RouteSubjectRegistry();
$routeSubjectRegistry->register(new \Whity\Core\Document\Routing\DocumentRouteSubject($db->getPdo()));
$routeSubjectRegistry->register(new \Whity\Core\Form\FormSubmissionRouteSubject($db->getPdo()));
\Whity\register_service(\Whity\Core\Document\Routing\RouteSubjectRegistry::class, $routeSubjectRegistry); // @phpstan-ignore-line

// 4b-bis. WHAT A ROUTING STAGE DOES TO THE WORLD (#1032) — the sibling
// catalogue migration 112 specified, beside the rule registry above.
//
// Core ships one kind, `notify`, and its audience is a RULE resolved through
// the registry on the line above rather than a stored list of people: a list is
// resolved once when the route is authored and is wrong from the first
// reorganisation onwards, which is the argument the rule registry itself is
// built on.
//
// The catalogue is registered here; the ENGINE that runs these is wired further
// down beside RoutingNotifications, because it needs the notification
// dispatcher and because both must run AFTER the router's transaction commits.
$routeEffectRegistry = new \Whity\Core\Document\Routing\RouteEffectRegistry();
$routeEffectRegistry->registerCoreEffects(
    new \Whity\Core\Document\Routing\NotifyEffect($routingRuleRegistry)
);
\Whity\register_service(\Whity\Core\Document\Routing\RouteEffectRegistry::class, $routeEffectRegistry); // @phpstan-ignore-line

// 4c-ante-ter. INBOX SOURCE catalogue (#881). The inbox surface belongs to this
// registry rather than to any one subsystem: routing's recipient rows ARE an
// inbox, and shipping them behind their own endpoint would leave a person who
// receives work from several systems with several correct lists whose union
// exists nowhere. Two inbox surfaces would be the same mistake as two audit
// trails.
//
// Core's one source is registered at step 13a-nonies-ter below, where the
// recipient repository it reads is built. Only core may contribute today: the
// plugin-facing half (#881's `PluginInboxSourcesInterface`) is deliberately not
// published yet, because #881's own open question about cross-source ORDERING is
// a question about that interface, and publishing a contract we then have to
// break in a version-pinned SDK is worse than not publishing one.
$inboxSourceRegistry = new \Whity\Core\Inbox\InboxSourceRegistry();
\Whity\register_service(\Whity\Core\Inbox\InboxSourceRegistry::class, $inboxSourceRegistry); // @phpstan-ignore-line

// 4c-bis. Status-page probe catalogue (WC-status-probes): WHICH components this
// deployment samples for /status. Core's four (database, queue, scheduler,
// render) are registered here; the plugin loader below adds whatever plugins
// contribute, namespaced under the plugin name IT supplies.
//
// Registered as a service for the same reason the resource-type catalogue is:
// a handler or plugin that built its own instance would see core's four and
// none of the contributions, and would then render a status page that quietly
// omits half of what is being watched.
$healthProbeRegistry = new \Whity\Core\Health\HealthProbeRegistry($hookManager);
$healthProbeRegistry->registerCoreProbes();
\Whity\register_service(\Whity\Core\Health\HealthProbeRegistry::class, $healthProbeRegistry); // @phpstan-ignore-line

// 4c-ter. Table ownership (WC-723 Piece 1): WHO owns each table. Core claims
// every table its own migrations create BEFORE any plugin loads, so a plugin
// claiming `memberships` loses the race by construction rather than by load
// order. The plugin loader below stamps each plugin's claims from
// $plugin->getName() — a plugin declares WHICH tables, never WHO said so.
//
// This is the foundation the data-type registry stands on: a referential guard
// is an aggregate over the referencing table, so declaring one over a table the
// plugin does not own would read data it cannot otherwise reach.
$tableOwnershipRegistry = new \Whity\Core\Tenant\TableOwnershipRegistry($hookManager);
$tableOwnershipRegistry->registerCoreTables();
\Whity\register_service(\Whity\Core\Tenant\TableOwnershipRegistry::class, $tableOwnershipRegistry); // @phpstan-ignore-line

// 4c-quater. Data-type catalogue (WC-723 Piece 2, `registerDataType`): the declared
// lifecycle and reference graph of plugin-owned records. Constructed with the
// ownership registry above so every declaration is validated against
// loader-stamped ownership, and registered as a service so plugins and handlers
// resolve the SAME instance the loader filled — a second instance would answer
// "unregistered" for every declared type and refuse every lifecycle call.
$dataTypeRegistry = new \Whity\Core\DataType\DataTypeRegistry($tableOwnershipRegistry, $hookManager);
\Whity\register_service(\Whity\Core\DataType\DataTypeRegistry::class, $dataTypeRegistry); // @phpstan-ignore-line

// 4c-quinquies. Plugin-declared SETTINGS catalogue (#713 item 1): the keys a
// plugin contributes to core's OWN settings tables, so a plugin stops building a
// private `tenant_settings` look-alike with no typing and no validation.
//
// Two objects, because there are two different things:
//
//  - PluginSettingsRegistry holds the MUTABLE half — the plugin contributions —
//    as an instance rebuilt per boot from the plugins actually loaded. It is not
//    a static, because a static is per FrankenPHP worker and a key missing from
//    one worker's catalogue does not throw, it reads as "unknown setting" (the
//    #701 / #727 hazard, landing in a layer that fails quietly).
//  - SettingsCatalog is the UNION VIEW over it and core's static const
//    catalogue. Core's ~330 static call sites keep resolving core-only and are
//    untouched; only consumers that treat keys as data — the settings service
//    and the settings API — see both halves.
$pluginSettingsRegistry = new \Whity\Core\Settings\PluginSettingsRegistry($hookManager);
\Whity\register_service(\Whity\Core\Settings\PluginSettingsRegistry::class, $pluginSettingsRegistry); // @phpstan-ignore-line

$settingsCatalog = new \Whity\Core\Settings\SettingsCatalog($pluginSettingsRegistry);
\Whity\register_service(\Whity\Core\Settings\SettingsCatalog::class, $settingsCatalog); // @phpstan-ignore-line

// 4b-bis. Durable async queue (WC-queue): the producer-side QueueService is
// registered so core services, hooks, and plugins enqueue work into the durable
// `jobs` table instead of the old log-only Queue stub. The consumer side
// (JobRegistry + JobRunner) is driven by the `queue:work` worker process
// (separate task); this bootstrap only needs the enqueue facade available.
$queueService = new \Whity\Core\Queue\QueueService(
    new \Whity\Core\Queue\JobRepository($db->getPdo())
);
\Whity\register_service(\Whity\Core\Queue\QueueService::class, $queueService); // @phpstan-ignore-line

// 4c. Initialize the security audit-trail writer (WC-34) and subscribe it to the
// core CRUD lifecycle hooks. This is the SINGLE writer for the audit_log table:
// role/user/tenant/OU mutations are captured by subscribing to the hooks the
// handlers already fire (no per-handler audit code), while the auth/2FA paths —
// which do not fire hooks — receive the same logger and call record() directly.
// It is process-scoped infrastructure; per-request actor/IP live in AuditContext.
// A PLUGIN's own events reach the same trail by declaring them (SDK 1.29): the
// plugin loader is handed this instance below and subscribes it to each
// declaring plugin's events, namespaced under that plugin.
$auditLogger = new AuditLogger($db->getPdo(), $logger);
$auditLogger->subscribe($hookManager);

// Register core navigation items.
//
// GROUPING (#1007): every item carries a `group` and an `order`, and the two
// answer different questions.
//
//  - `group` is WHICH bucket the page belongs to, and it is the server's call
//    because it follows the subsystem the page belongs to: overview, access,
//    documents, records, extend, system.
//  - `order` is where the item sits WITHIN its bucket, restarting at 1 per
//    group. Nothing reads it across groups, so there is no global sequence to
//    keep consistent when a page is added.
//  - which group comes FIRST is deliberately NOT here. That is a layout
//    question with a per-client answer (`NAV_GROUP_ORDER` in
//    web/components/sidebar.tsx; a Flutter nav rail may want another), so the
//    shell decides it and an unrecognised group still renders, last.
//
// Before this, all 22 items shared one group ('admin') and their `order`
// values collided — seven items were `order => 9` — so the sidebar was one
// undifferentiated list whose internal sequence came down to registration
// order and a stable sort. An item with no `group` (the account `settings`
// link) renders last, without a heading, and is never hidden by group
// disclosure.
$hookManager->listen('navigation.register', function ($data, $context) {
    $items = $data['items'] ?? [];
    $items[] = [
        'id' => 'dashboard',
        'label' => 'Dashboard',
        'href' => '/dashboard',
        'icon' => 'dashboard',
        'group' => 'overview',
        'order' => 1,
        // WHIT-872 (H.1): one home for everyone, built per person. Deliberately
        // ungated: the page holds nothing beyond what each card's own route allows,
        // and the plain member's sidebar would otherwise have no way home.
    ];
    $items[] = [
        'id' => 'calendar',
        'label' => 'Calendar',
        'href' => '/calendar',
        'icon' => 'calendar',
        // The Work group (register, section 27: Tasks, Boards, then the
        // team's meetings and appointments), after Tasks and Boards
        // (WHIT-944, ADR 0017).
        'group' => 'work',
        'order' => 3,
        // Mirrors GET /api/calendar/settings and the rest of the read routes.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::CALENDAR_READ,
    ];
    $items[] = [
        'id' => 'tasks',
        'label' => 'Tasks',
        'href' => '/tasks',
        'icon' => 'list-todo',
        // First in the Work group (register, section 27): tasks and boards on
        // Taskaat (A10, WHIT-962).
        'group' => 'work',
        'order' => 1,
        // Mirrors GET /api/taskaat/connection.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TASKS_READ,
    ];
    $items[] = [
        'id' => 'boards',
        'label' => 'Boards',
        'href' => '/boards',
        'icon' => 'columns',
        'group' => 'work',
        // Right after Tasks: the same tasks as columns (T.2).
        'order' => 2,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TASKS_READ,
    ];
    $items[] = [
        'id' => 'time',
        'label' => 'My time',
        'href' => '/time',
        'icon' => 'clock',
        // Work › My time (WHIT-1466, design section 44 §6): the hours a
        // person logs, after the calendar.
        'group' => 'work',
        'order' => 4,
        // Mirrors GET /api/time/entries.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TIME_LOG,
    ];
    $items[] = [
        'id' => 'goals',
        'label' => 'Goals',
        'href' => '/goals',
        'icon' => 'chart',
        // Work › Goals (WHIT-1511, design section 48 §10): the company's KPIs,
        // and its goals (WHIT-1512).
        'group' => 'work',
        'order' => 5,
        // Mirrors GET /api/kpis.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::GOALS_READ,
    ];
    $items[] = [
        'id' => 'contacts',
        'label' => 'Contacts',
        'href' => '/contacts',
        'icon' => 'customer',
        // Customers and suppliers (WHIT-955, design 3.3 A8). First in
        // Operations (register, Work and operations): WHIT-1082 had folded it
        // into Work while it was Operations' only link; Inventory joined it
        // (IV.23, WHIT-1233).
        'group' => 'operations',
        'order' => 1,
        // Mirrors GET /api/contacts.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::CONTACTS_READ,
    ];
    $items[] = [
        'id' => 'inventory',
        'label' => 'Inventory',
        'href' => '/inventory',
        'icon' => 'package',
        // Items, places and stock (WHIT-1232, design section 31): Operations ›
        // Inventory, after Contacts (IV.23).
        'group' => 'operations',
        'order' => 2,
        // Mirrors GET /api/inventory/items.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::INVENTORY_READ,
    ];
    $items[] = [
        'id' => 'catalogue',
        'label' => 'Menu',
        'href' => '/catalogue',
        'icon' => 'store',
        // What the workspace sells, its coupons and its hours (WHIT-1520,
        // design section 45): Operations, after Inventory, which it is made of.
        'group' => 'operations',
        'order' => 3,
        // Mirrors GET /api/catalogue/listings.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::CATALOGUE_READ,
    ];
    $items[] = [
        'id' => 'sales',
        'label' => 'Sales',
        'href' => '/sales',
        'icon' => 'invoice',
        // Quotes (WHIT-1341, design section 34 §3.8, owner answer Q4):
        // Operations › Sales, for every workspace, inventory or not.
        'group' => 'operations',
        'order' => 4,
        // Quotes and, since WHIT-1452, deals (design section 42 §7.1): either
        // opens it; /sales opens the first tab the person may see. Someone at
        // the counter may have loyalty only (WHIT-1522).
        'requiredAnyPermission' => [
            \Whity\Core\RBAC\CorePermissions::DEALS_READ,
            \Whity\Core\RBAC\CorePermissions::QUOTES_READ,
            \Whity\Core\RBAC\CorePermissions::LOYALTY_READ,
        ],
    ];
    $items[] = [
        'id' => 'platform',
        'label' => 'Platform',
        'href' => '/platform',
        'icon' => 'store',
        // The platform this workspace runs (WHIT-1519, design section 45 §4.4,
        // MK.2): Operations › Platform, and only once it has one.
        'group' => 'operations',
        'order' => 6,
        // Mirrors GET /api/platform.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::PLATFORM_READ,
        'visibleIf' => 'owns-a-platform',
    ];
    $items[] = [
        'id' => 'money',
        'label' => 'Money',
        'href' => '/money',
        'icon' => 'money',
        // The books (WHIT-1318, design section 32, `TplMoney`): Operations ›
        // Money, after Sales. Each tab has its own permission, so any one of
        // them opens it; /money opens the first tab the person may see.
        'group' => 'operations',
        'order' => 5,
        'requiredAnyPermission' => [
            \Whity\Core\RBAC\CorePermissions::INVOICES_READ,
            \Whity\Core\RBAC\CorePermissions::PAYMENTS_READ,
            \Whity\Core\RBAC\CorePermissions::BILLS_READ,
            \Whity\Core\RBAC\CorePermissions::ACCOUNTING_READ,
            // Staff who only file their own expense claims (A3b).
            \Whity\Core\RBAC\CorePermissions::EXPENSES_SUBMIT,
        ],
    ];
    $items[] = [
        'id' => 'users',
        'label' => 'Users',
        'href' => '/admin/users',
        'icon' => 'users',
        'group' => 'people',
        'order' => 1,
        // WC-203: mirrors GET /api/users, now gated on users:read permission
        // (migration 022 grants this to admin). requiredRole is cleared so the
        // nav item is visible to any user who holds the permission, not just
        // those with the 'admin' role name.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::USERS_READ,
    ];
    $items[] = [
        'id' => 'roles',
        'label' => 'Roles',
        'href' => '/admin/roles',
        'icon' => 'lock',
        'group' => 'people',
        'order' => 3,
        // Mirrors GET /api/roles, which #988 moved from the 'admin' ROLE NAME to
        // the `roles:read` SLUG. This item was left behind and kept asserting the
        // role, so an instance whose administrative role has been renamed — the
        // whole point of a white-labelled platform — held `roles:read`, could use
        // the Roles screen, and never saw the link to it. A nav item that mirrors
        // a route has to mirror the gate, not the gate the route used to have.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::ROLES_READ,
    ];
    $items[] = [
        'id' => 'ous',
        'label' => 'Organizational Units',
        'href' => '/admin/ous',
        'icon' => 'building-community',
        'group' => 'people',
        'order' => 4,
        // Mirrors GET /api/ous, now gated on ous:read. requiredRole is cleared so
        // the item follows the route it mirrors rather than drifting from it —
        // that drift is what left the ous:* grants vestigial in the first place.
        // Not a visibility change: the only non-admin holder of ous:read was the
        // base `user` role, whose inert grant the revoke migration removes.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::OUS_READ,
    ];
    $items[] = [
        'id' => 'delegations',
        'label' => 'Delegations',
        'href' => '/admin/delegations',
        'icon' => 'share',
        'group' => 'people',
        'order' => 5,
        // WC-34: the delegations admin area is gated on the delegation:manage
        // permission. The nav item carries the requirement so a
        // permission-aware client/consumer can hide it; the page also enforces
        // it server-side via the RBAC-protected API (403 → access-denied state).
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::DELEGATION_MANAGE,
    ];
    $items[] = [
        'id' => 'relations',
        'label' => 'Family Relations',
        'href' => '/admin/relations',
        'icon' => 'users-group',
        'group' => 'people',
        'order' => 6,
        // WC-65: the relations admin area is gated on relations:read. The nav
        // item carries the requirement so a permission-aware client can hide it;
        // the page also enforces it server-side via the RBAC-protected API (a 403
        // renders the access-denied state), matching the delegations pattern.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::RELATIONS_READ,
    ];
    $items[] = [
        'id' => 'tag-groups',
        'label' => 'Tag Groups',
        'href' => '/admin/tag-groups',
        'icon' => 'tags',
        'group' => 'settings',
        'order' => 3,
        // WC-621: the taxonomy admin. The nav item carries tags:read so a
        // permission-aware client hides it; the schema-driven CrudScreen also
        // fails closed (a 403 on the list renders the access-denied state).
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TAGS_READ,
    ];
    $items[] = [
        'id' => 'tags',
        'label' => 'Tags',
        'href' => '/admin/tags',
        'icon' => 'tag',
        'group' => 'settings',
        'order' => 2,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TAGS_READ,
    ];
    // FORMS (migrations 127/128). Three entries because they are three jobs done
    // by three audiences — see CorePermissions' FORMS_* block — and each gates on
    // the permission its own screen's primary fetch requires, so a link somebody
    // can see is a link that works.
    //
    // The hrefs keep their `/admin/x/...` addresses, which the web app's own
    // form pages answer. The `screen:'blocks'` descriptors that once drew these
    // screens are gone (WHIT-1049): every client draws the React pages.
    //
    // Registered HERE rather than left to PluginNavigationBridge: that bridge
    // reads PluginLoader, and these screens are core's, not a plugin's. The
    // ids therefore carry no `plugin-` prefix, and cannot collide with one.
    $items[] = [
        'id' => 'forms-builder',
        'label' => 'Form Builder',
        'icon' => 'forms',
        'href' => '/admin/x/forms-builder',
        'group' => 'documents',
        // Group-local, a unique positive integer (#1007/#1010 — a fractional
        // order is silently skipped by a regroup that matches integers, and a
        // test now enforces the invariant). 1 = Family Relations, 2 = Tag Groups,
        // 3 = Tags, so this is 4 and the catalogue below it is 5.
        'order' => 6,
        // Mirrors POST /api/v1/forms, gated forms:manage. Authoring a form is
        // organisational policy — deciding what everyone must declare — so this
        // entry is deliberately NOT visible to the far larger audience that only
        // fills forms in.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::FORMS_MANAGE,
    ];
    $items[] = [
        'id' => 'forms-catalog',
        'label' => 'Forms',
        'icon' => 'clipboard-list',
        'href' => '/admin/x/forms-catalog',
        'group' => 'documents',
        'order' => 7,
        // Mirrors GET /api/v1/forms and /api/v1/form-submissions, both gated
        // forms:read — the approver's permission, not the author's.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::FORMS_READ,
    ];
    $items[] = [
        'id' => 'my-form-submissions',
        'label' => 'My Submissions',
        'icon' => 'file-check',
        'href' => '/admin/x/my-form-submissions',
        'group' => 'overview',
        // In `overview` beside Dashboard (1) and Inbox (2) rather than in
        // `records`: this is a surface a person opens about THEIR OWN work, like
        // the inbox above it, where the entries in `records` are things somebody
        // administers on behalf of the tenant.
        'order' => 4,
        // Not a permission: a member filling in a form opened to them holds none. Shown
        // to whoever may fill forms in or has already sent one (FormsNavConditions).
        'visibleIf' => 'forms-own-submissions',
    ];
    $items[] = [
        // The catalogue for a member who can't read it through `forms-catalog`, once
        // their workspace has opened a form to them. Same page, so never both.
        'id' => 'member-forms',
        'label' => 'Forms',
        'href' => '/admin/x/forms-catalog',
        'icon' => 'forms',
        'group' => 'overview',
        'order' => 5,
        'visibleIf' => 'forms-open-to-member',
    ];
    $items[] = [
        'id' => 'tenants',
        'label' => 'Workspaces',
        'href' => '/admin/tenants',
        'icon' => 'building',
        'group' => 'platform',
        'order' => 1,
        // A workspace admin may hold tenants:read for their own row, but managing
        // workspaces is the platform's job. /admin/tenants still opens by URL for them.
        'systemTenantOnly' => true,
        // #990: mirrors GET /api/tenants, now gated on tenants:read (migration
        // 138 grants it to every role that may write or delete a tenant).
        // requiredRole is cleared so the item follows the route it mirrors rather
        // than drifting from it — a nav entry that gates on a role name while the
        // route behind it gates on a slug is how a deployment with a renamed
        // administrative role ends up holding the permission and never seeing the
        // link, which is the "menu with a hole in it" failure #1047 describes.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TENANTS_READ,
    ];
    $items[] = [
        'id' => 'tenant-billing',
        'label' => 'Billing',
        'href' => '/billing',
        'icon' => 'receipt',
        // `system`, beside website settings and languages: this is the tenant
        // administering its own account. It is NOT `access` — that group holds
        // the OPERATOR's plan catalogue and promotions, which decide what
        // somebody else is charged.
        'group' => 'platform',
        // 6 — orders are unique within a group, and 1-5 are taken.
        'order' => 5,
        // Gated on the same slug as the route behind it. A nav entry that gated
        // on a role name while the route gates on a slug is how a deployment
        // with a renamed administrative role ends up holding the permission and
        // never seeing the link.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::BILLING_VIEW,
    ];
    $items[] = [
        'id' => 'promotions',
        'label' => 'Promotions',
        'href' => '/admin/promotions',
        'icon' => 'discount',
        'group' => 'platform',
        // 8 — orders are unique within a group, and 7 is billing.
        'order' => 6,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::PLANS_MANAGE,
        // The handler refuses every other tenant, so showing it would only lead to a 403.
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'billing',
        'label' => 'Plans and pricing',
        'href' => '/admin/billing',
        'icon' => 'receipt',
        'group' => 'platform',
        // 7, not 6: `user-groups` holds 6 and orders must be unique within a
        // group — CoreNavigationRegistrationTest fails a collision, because two
        // items sharing an order sit in whatever sequence the array happened to
        // be built in, and that is a menu whose shape changes when an unrelated
        // item is added.
        'order' => 4,
        // Mirrors GET /api/plans, which gates on plans:manage. The ROUTE
        // additionally requires the system tenant, and the screen shows
        // read-only without that — a nav item cannot express "and the system
        // tenant", so it follows the permission its API declares and the server
        // refuses the writes regardless. Showing the catalogue to a tenant admin
        // who cannot change it is better than a link that 403s.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::PLANS_MANAGE,
        // The handler refuses every other tenant, so showing it would only lead to a 403.
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'user-groups',
        'label' => 'User Groups',
        'href' => '/admin/user-groups',
        'icon' => 'users-group',
        'group' => 'people',
        'order' => 2,
        // #1015: mirrors GET /api/user-groups, which is where the page's primary
        // fetch goes, so the link and the screen behind it cannot disagree about
        // who belongs here.
        //
        // In `access` beside Users, Roles and Delegations rather than in
        // `documents`, even though routing is what named groups were built for: a
        // group is a statement about PEOPLE, it is reusable by anything that needs
        // an audience, and filing it under the first consumer would make the
        // second one look like an intruder.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::GROUPS_READ,
    ];
    $items[] = [
        'id' => 'audit-logs',
        'label' => 'Audit Logs',
        'href' => '/admin/audit-logs',
        'icon' => 'history',
        'group' => 'platform',
        'order' => 7,
        // WC-175 (#191): mirrors GET /api/audit-logs, gated on the audit:read
        // permission — so the nav item gates on the same permission.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::AUDIT_READ,
    ];
    $items[] = [
        'id' => 'errors',
        'label' => 'Errors',
        'href' => '/admin/errors',
        'icon' => 'alert-triangle',
        'group' => 'platform',
        'order' => 8,
        // WC-error-tracking: mirrors GET /api/errors, which is operator-only
        // (settings:manage + system tenant, enforced in the handler) — so the
        // nav item gates on the same permission. A tenant admin never sees it.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_MANAGE,
        // The handler refuses every other tenant, so showing it would only lead to a 403.
        'systemTenantOnly' => true,
    ];
    // WHIT-2180: what people told this workspace is not working, and what other
    // workspaces passed on to the people who run the installation.
    $items[] = [
        'id' => 'problem-reports',
        'label' => 'Problem reports',
        'href' => '/admin/problem-reports',
        'icon' => 'flag',
        'group' => 'platform',
        'order' => 3,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::PROBLEM_REPORTS_MANAGE,
    ];
    $items[] = [
        'id' => 'passed-on-problem-reports',
        'label' => 'Passed-on reports',
        'href' => '/admin/passed-on-problem-reports',
        'icon' => 'flag',
        'group' => 'platform',
        'order' => 15,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_MANAGE,
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'notifications',
        'label' => 'Notification log',
        'href' => '/admin/notifications',
        'icon' => 'bell-cog',
        'group' => 'platform',
        'order' => 9,
        // WC-notifications: mirrors GET /api/notification-metrics, which is
        // gated on notifications:manage in the handler — so the nav item gates
        // on the same permission and the link cannot disagree with the screen
        // behind it.
        //
        // In `system` beside Audit Logs rather than in `access`: this is an
        // observability surface about the deployment's own plumbing, not a
        // statement about people.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::NOTIFICATIONS_MANAGE,
    ];
    $items[] = [
        'id' => 'plugins',
        'label' => 'Plugins',
        'href' => '/admin/plugins',
        'icon' => 'plug',
        'group' => 'platform',
        'order' => 2,
        // WC-218: mirrors GET /api/plugins, gated on the plugins:read
        // permission. The nav item carries the requirement so a permission-aware
        // client can hide it; the page also enforces it server-side via the
        // RBAC-protected API (a 403 renders the access-denied state).
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::PLUGINS_READ,
    ];
    $items[] = [
        'id' => 'website-settings',
        'label' => 'Workspace settings',
        'href' => '/admin/settings',
        'icon' => 'settings',
        'group' => 'settings',
        'order' => 1,
        // Website Settings: mirrors GET /api/v1/settings, gated on the
        // settings:read permission (migration grants all three settings perms to
        // admin). The nav item carries the requirement so a permission-aware
        // client hides it; the page also enforces it server-side via the
        // RBAC-protected API (a 403 renders the access-denied state), matching
        // the plugins pattern.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_READ,
    ];
    $items[] = [
        'id' => 'inbox',
        'label' => 'Inbox',
        'href' => '/admin/inbox',
        'icon' => 'inbox',
        'group' => 'overview',
        // Near the top on purpose: this is the surface a person opens daily,
        // where the entries below it are things they go looking for.
        'order' => 2,
        // #978, consuming #881. DELIBERATELY UNGATED — no requiredPermission and
        // no requiredRole.
        //
        // It mirrors GET /api/me/inbox, which is session-gated and
        // unpermissioned, exactly like /api/me/notifications and
        // /api/me/sessions: an inbox row already names exactly one person, so a
        // tenant-wide permission has no work left to do. Gating the nav entry on
        // anything would hide the page from people whose work is IN it —
        // migration 113 makes the same argument about acting on a route ("being
        // a recipient IS the authorization"), and a hidden inbox would strand
        // every item routed to somebody who cannot browse the document library.
        //
        // The page is a consumer of the #881 SOURCE REGISTRY rather than a
        // routing screen, which is why the label is "Inbox" and not "Documents
        // awaiting you": routing is one registered source of possibly several,
        // and #947 refused it a surface of its own precisely so this entry never
        // has to become one entry per source.
    ];
    $items[] = [
        'id' => 'approvals',
        'label' => 'Approvals',
        'href' => '/admin/approvals',
        'icon' => 'rubber-stamp',
        'group' => 'overview',
        'order' => 3,
        // WHIT-809. Ungated like the Inbox: it lists the proposals agents made
        // on the CALLER's behalf (GET /api/me/agent-proposals), and only the
        // granting person may decide them, so there is nobody a permission
        // could usefully keep out.
    ];
    // One chat (design 3.5, UC.1, WHIT-1093): customer conversations moved
    // into Chat, so there is no Messages item; /admin/messages redirects there.
    $items[] = [
        'id' => 'my-messages',
        'label' => 'Messages',
        'href' => '/messages',
        'icon' => 'messages',
        'group' => 'overview',
        'order' => 8,
        // A customer's own conversations (/api/me/messages): ownership is the check.
        'visibleIf' => 'messages-for-customer',
    ];
    $items[] = [
        'id' => 'chat',
        'label' => 'Chat',
        'href' => '/chat',
        'icon' => 'comment',
        'group' => 'overview',
        // After Approvals (3) and the forms items (4, 5), where Messages (7)
        // and Chat (9) stood: one item now, as the 3.5 cards draw it.
        'order' => 6,
        // One chat (UC.1): the team's chats, people and agents together, and
        // for people who may read them the customer conversations. Ungated
        // like its routes; shown to the people who work here, never to
        // customers.
        'visibleIf' => 'chat-for-staff',
    ];
    $items[] = [
        'id' => 'private-chats',
        'label' => 'Chat',
        'href' => '/private-chats',
        'icon' => 'comment',
        'group' => 'overview',
        'order' => 7,
        // For a private person, who has no team chat (WHIT-1745): the chats
        // with the staff who look after them. The staff's are in Chat above.
        'visibleIf' => 'private-chats-for-me',
    ];
    $items[] = [
        'id' => 'document-library',
        'label' => 'Documents',
        'href' => '/admin/document-library',
        'icon' => 'folders',
        'group' => 'documents',
        'order' => 1,
        // #978 (#947 item 5): the ORGANIZER, which browses issued documents —
        // as distinct from Document templates below, where templates are made.
        // Two entries rather than one screen with tabs: designing a template and
        // finding a document somebody issued are different tasks done by
        // different people, and the editor is a full-screen screen in the
        // `(editor)` route group with no app sidebar at all.
        //
        // Mirrors GET /api/documents (DocumentsApiHandler), gated on
        // documents:read. The nav item carries the requirement so a
        // permission-aware client hides it; the API enforces it, and row-level
        // visibility is enforced on top of that by DocumentVisibilityPolicy.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::DOCUMENTS_READ,
    ];
    $items[] = [
        'id' => 'waiting-approvals',
        'label' => 'Waiting for approval',
        'href' => '/admin/waiting-approvals',
        'icon' => 'clock',
        'group' => 'documents',
        'order' => 2,
        // WHIT-2133: for whoever looks after what waits, owners included, whom
        // no single permission describes. Mirrors GET /api/routes/waiting.
        'visibleIf' => 'looks-after-approvals',
    ];
    $items[] = [
        'id' => 'document-sources',
        'label' => 'Notes and wiki',
        'href' => '/admin/document-sources',
        'icon' => 'notes',
        'group' => 'documents',
        'order' => 5,
        // Editor M2: notes and wiki pages written in the block editor. Mirrors
        // GET /api/document-sources (DocumentSourcesApiHandler), gated on
        // documents:read; rows are filtered by DocumentAccessPolicy on top.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::DOCUMENTS_READ,
    ];
    $items[] = [
        'id' => 'saved-blocks',
        'label' => 'Saved blocks',
        'href' => '/admin/document-sources/saved-blocks',
        'icon' => 'stack-2',
        'group' => 'documents',
        'order' => 8,
        // Editor M7 (E.21-E.22): a person's own saved blocks and the workspace
        // library, to rename, delete, see where a synced block is used and
        // edit the original. Mirrors GET /api/saved-blocks, gated documents:read.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::DOCUMENTS_READ,
    ];
    $items[] = [
        'id' => 'document-templates',
        'label' => 'Document templates',
        'href' => '/admin/document-templates',
        'icon' => 'layout-grid',
        'group' => 'documents',
        // Group-local, a unique positive integer (#1007/#1010 — a fractional
        // order is silently skipped by a regroup that matches integers, and a
        // test now enforces the invariant). 1 = Documents, 2 = Waiting
        // for approval, so this is 3.
        'order' => 3,
        // A31: the editor's templates and label sheets — who can see each and
        // why, Whity's starters to use a copy of, and the editor to open them
        // in. The editor is a full-screen screen in the `(editor)` route
        // group with no app sidebar, so the list lives here.
        //
        // Mirrors GET /api/document-sources, gated documents:read, so the nav
        // item gates on the same permission. Copy and delete are gated
        // documents:write and sharing on documents:publish, per-control on the
        // page; the API enforces all three regardless of what the client renders.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::DOCUMENTS_READ,
    ];
    $items[] = [
        'id' => 'document-route-templates',
        'label' => 'Route Templates',
        'href' => '/admin/document-route-templates',
        'icon' => 'sitemap',
        'group' => 'documents',
        // Group-local, a unique positive integer (#1007/#1010 — a fractional
        // order is silently skipped by a regroup that matches integers, and a
        // test now enforces the invariant). 1 = Documents, 2 = Waiting for
        // approval, 3 = Document templates, so this is 4.
        'order' => 4,
        // The node-based flow editor (#1027): the reusable, branching designs a
        // document travels. A sibling of "Templates & Blocks" rather than a tab
        // on it, because the two answer different questions about different
        // records — that one governs what a document LOOKS like, this one governs
        // where it GOES, and they are edited by different people.
        //
        // Gates on route_templates:read, which is what GET
        // /api/document-route-templates requires. Designing is gated
        // route_templates:write per-control on the page, and the API enforces it
        // regardless of what the client renders — a clerk who may route a
        // document should not thereby be able to rewrite where every document
        // goes. Migration 120 grants both to whoever holds `roles:write`, and
        // read additionally to whoever holds `documents:route`.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::ROUTE_TEMPLATES_READ,
    ];
    $items[] = [
        'id' => 'approval-gating',
        'label' => 'Sign-up approvals',
        'href' => '/admin/registrations',
        'icon' => 'user-check',
        'group' => 'people',
        'order' => 7,
        // WC-password-reset-2fa-recovery: unified admin page (tabs: Signup /
        // Password reset / 2FA auth reset — see web/app/(protected)/admin/
        // approval-gating/). Three tabs, three permissions, so the entry shows for
        // whoever holds any of them (design 2.9, A16: the permission, not the role
        // named admin). Each tab enforces its OWN precise permission + tenant scope
        // server-side regardless of nav visibility.
        'requiredAnyPermission' => [
            \Whity\Core\RBAC\CorePermissions::REGISTRATIONS_APPROVE,
            \Whity\Core\RBAC\CorePermissions::PASSWORD_RESETS_APPROVE,
            \Whity\Core\RBAC\CorePermissions::TWO_FACTOR_RECOVERY_APPROVE,
        ],
    ];
    $items[] = [
        // WHIT-820: every member may use an agent for themselves, so this is
        // ungated, like the routes behind it (GET /api/me/agents). Everyone's
        // agents is a tab on this page for agents:manage (design 2.9, A20).
        'id' => 'my-agents',
        'label' => 'Agents',
        'href' => '/admin/my-agents',
        'icon' => 'robot',
        'group' => 'ai',
        'order' => 1,
        // Not for private people (WHIT-1751), whose list is empty.
        'visibleIf' => 'not-a-private-person',
    ];
    $items[] = [
        'id' => 'ai-principals',
        'label' => 'Connected AI apps',
        'href' => '/admin/ai-principals',
        'icon' => 'link',
        'group' => 'ai',
        'order' => 3,
        // Anyone signed in may connect an AI app to their own account and see,
        // renew and disconnect their own connections (GET/POST/DELETE
        // /api/mcp/tokens), so this is ungated like My agents. The list of
        // everyone's connections stays on mcp:tokens:manage
        // (GET /api/v1/admin/mcp/tokens) and is a tab on the page.
    ];
    $items[] = [
        'id' => 'mcp-tools',
        'label' => 'What AI can do',
        'href' => '/admin/mcp-tools',
        'icon' => 'tools',
        'group' => 'ai',
        'order' => 4,
        // WC-0208ce4d: read-only view of MCP tools available in this tenant.
        // Gated on mcp:tokens:manage so only admins who manage AI credentials
        // can see which tools those credentials expose.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::MCP_TOKENS_MANAGE,
    ];
    $items[] = [
        'id' => 'system',
        'label' => 'System',
        'href' => '/admin/stats',
        'icon' => 'activity',
        'group' => 'platform',
        'order' => 14,
        // WHIT-872 (H.3): server statistics, for the platform's operators only.
        // Mirrors GET /api/admin/stats, which takes the same permission and answers
        // only in the system tenant.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::STATS_READ,
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'languages',
        'label' => 'Languages',
        'href' => '/admin/languages',
        'icon' => 'language',
        'group' => 'platform',
        'order' => 10,
        // WC-583: languages are a GLOBAL catalogue (no tenant_id column at
        // all) — create/update/enable/disable is a SYSTEM-TENANT-ONLY
        // PLATFORM capability (mirrors the Feature Flags/Email/Storage
        // settings tabs), so the nav item itself is hidden from every other
        // tenant rather than 403ing on click.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::LANGUAGES_MANAGE,
        'systemTenantOnly' => true,
    ];
    // W.2 and the owner's answer to Q1: the install's email, storage and feature flags
    // live in Platform with Languages. Each page keeps its own address and the same gate
    // as its settings tab (SettingsApiHandler::TABS).
    $items[] = [
        'id' => 'platform-email',
        'label' => 'Email',
        'href' => '/admin/settings/email',
        'icon' => 'mail',
        'group' => 'platform',
        'order' => 11,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_MANAGE,
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'platform-storage',
        'label' => 'Storage',
        'href' => '/admin/settings/storage',
        'icon' => 'database',
        'group' => 'platform',
        'order' => 12,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_MANAGE,
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'platform-feature-flags',
        'label' => 'Feature flags',
        'href' => '/admin/settings/feature-flags',
        'icon' => 'flag',
        'group' => 'platform',
        'order' => 13,
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::SETTINGS_MANAGE,
        'systemTenantOnly' => true,
    ];
    $items[] = [
        'id' => 'translations',
        'label' => 'Translations',
        'href' => '/admin/translations',
        'icon' => 'world',
        'group' => 'settings',
        'order' => 5,
        // WC-583: translation rows ARE tenant-scoped (system default vs a
        // tenant's own override) — unlike Languages above, every tenant
        // holding translations:manage may reach this page to edit its own
        // overrides; the page itself branches on the caller's tenant (system
        // vs regular) for which column is editable.
        'requiredPermission' => \Whity\Core\RBAC\CorePermissions::TRANSLATIONS_MANAGE,
    ];
    $items[] = [
        'id' => 'settings',
        'label' => 'Settings',
        'href' => '/settings',
        'icon' => 'settings',
        'order' => 100,
    ];
    return ['items' => $items];
});

// 5. Initialize role checker(s) and the delegation service (WC-34).
//    The delegation service needs a RoleChecker to bound a grantor's delegable
//    set to their BASE RBAC effective permissions (direct role + hierarchy + OU),
//    so it is given a checker WITHOUT the delegation resolver — this both breaks
//    the construction cycle and prevents transitive re-delegation escalation
//    (you can only delegate what RBAC grants you, never what was delegated TO you).
//    The RoleChecker used by the middleware IS delegation-aware, so a live,
//    non-revoked delegation actually grants access through hasPermission().
$baseRoleChecker = new RoleChecker($db, $permissionRegistry);
$delegationRepository = new DelegationRepository($db->getPdo());
$delegationService = new DelegationService($delegationRepository, $baseRoleChecker, $permissionRegistry);

$roleChecker = new RoleChecker($db, $permissionRegistry, null, $delegationService);
// WHIT-2181: which branches a person's money and stock reads cover.
$branchAccess = \Whity\Core\Branch\BranchAccess::from($db->getPdo(), $roleChecker);
$branchedInvoices = new \Whity\Core\Accounting\BranchedInvoices($db->getPdo(), $branchAccess);
$branchedReports = new \Whity\Core\Report\BranchedReports($branchAccess);
// #2235/#2236/#2241/#2246/#2661: every path that grants a role or a permission
// asks this first against BASE RBAC (non-delegated) permissions, so a caller
// can never permanently launder a temporary/revocable delegation into a role.
$roleGrantGuard = new \Whity\Core\RBAC\RoleGrantGuard($baseRoleChecker);

// 5b. Expose permission RESOLUTION to plugins (WC-712, issue #712).
//     A route's `requiredPermission` is a flat, one-shot gate: it answers a
//     single question before the handler runs. A plugin needing a second
//     decision INSIDE a handler ("may this caller see archived rows?") had no
//     way to ask the host — plugins receive only a raw PDO — so the only option
//     was to re-derive the answer in hand-written SQL. Real resolution is not
//     one join (active-membership gating, OU-ancestor chain, role hierarchy with
//     cycle/depth guards, live delegations, catalogue validation), so any
//     re-derivation drifts and the system ends up holding two different answers
//     to the same authorization question.
//
//     Registered under the SDK interface so an out-of-repo plugin can type-hint
//     it with only whity/plugin-sdk installed, and READ-ONLY (three question
//     methods; no cache invalidation, no DB handle) so it grants no authority.
//
//     It wraps THE SAME delegation-aware $roleChecker the RBAC middleware below
//     enforces with — passing $baseRoleChecker here instead would make a live
//     delegation unlock a route-level gate but not a plugin's in-handler check,
//     reinstating the exact divergence this closes.
$permissionResolver = new \Whity\Core\RBAC\RoleCheckerPermissionResolver($roleChecker, $permissionRegistry);
\Whity\register_service(\Whity\Sdk\Rbac\PermissionResolver::class, $permissionResolver); // @phpstan-ignore-line

// 6. Initialize RBAC middleware
$rbacMiddleware = new RbacMiddleware($jwtParser, $roleChecker);

// 7. Initialize tenant isolation middleware
// Pass the PSR-3 logger (WC-20) so privileged cross-tenant bypasses are audited.
// The membership guard (WC-d4340daf) gates the new {profile_id, active_tenant_id}
// JWT claims against live `memberships` rows (typed 403 on a suspended/revoked
// membership); legacy tokens are unaffected during the dual-claim window.
// API keys (WHIT-1497, design section 46 §3): `Bearer wak_…` in a session
// token's place, narrowed to the key's scopes. HTTPS only, except a development
// server on localhost.
$apiKeys = new \Whity\Core\ApiKeys\ApiKeys($db->getPdo());
$apiKeyLockout = new \Whity\Core\Keys\KeyLockout(
    new DatabaseSharedStore($db->getPdo()),
    hash('sha256', 'whity.apikey.ip|' . $jwtSecret),
    'apikey',
);
$tenantIsolationMiddleware = new EnforceTenantIsolation(
    $jwtParser,
    $logger,
    new \Whity\Auth\ActiveTenantMembershipGuard($db->getPdo()),
    // Admits a plugin's declared webhook only when its own route would run (WHIT-671).
    $router,
    // A signed-out or superseded session's access token stops working at once.
    (new TokenValidator($jwtParser, $db->getPdo()))->isAccessTokenLive(...),
    new \Whity\Core\ApiKeys\ApiKeyGate(
        $apiKeys,
        $apiKeyLockout,
        $roleChecker,
        in_array(strtolower((string) ($_ENV['APP_ENV'] ?? 'production')), ['local', 'development', 'dev', 'testing'], true),
    ),
);

// 8. Initialize HTTP kernel and register middleware
$kernel = new HttpKernel($router, $rbacMiddleware);
// Register middleware in order. The body-envelope validator runs FIRST (WC-189):
// an oversized, wrong-content-type or malformed body is refused with a generic
// 400 before any CSRF/tenant/RBAC/database work, and a valid JSON object is
// stashed on the request for handlers (read via \Whity\Http\JsonBody::parsed()).
// Then the CSRF guard (cheap header check on the state-changing auth POSTs,
// WC-160), then tenant isolation BEFORE RBAC.
// Kernel rate limiting (WC-c0fb3700). One fixed-window engine over the shared
// store, split into two pipeline positions: a pre-auth per-IP limiter that sheds
// flood load before any auth/DB work, and a post-auth per-tenant/per-principal
// limiter that caps an authenticated caller's throughput (its rules read the
// TenantContext/AuditContext that EnforceTenantIsolation populates, and no-op on
// public/unauthenticated requests). Limits are env-tunable; RATE_LIMIT_ENABLED=0
// disables the whole layer. Defaults are generous so normal usage (and the e2e
// suite) is never throttled — operators tighten them per deployment.
$rateLimitEnabled    = (($_ENV['RATE_LIMIT_ENABLED'] ?? '1') !== '0');
// WHIT-1229: relaxed commits — four counter upserts run on EVERY request, and
// waiting for each one's WAL flush was the largest single cost of a page load.
$rateLimitStore      = new SharedStoreRateLimitStore(new DatabaseSharedStore($db->getPdo(), relaxedCounterCommits: true));
// #1049: /api/build joins the infrastructure probes. A monitor that compares it
// against /web-build on an interval is the intended consumer, and a throttled
// 429 there is indistinguishable from the drift it is watching for.
$rateLimitExemptPaths = ['/api/health', '/api/version', '/api/openapi.json', '/api/build'];

$preAuthRateLimiter = new RateLimitMiddleware(
    $rateLimitStore,
    [
        // Platform-wide ceiling: a single shared counter over ALL requests — a
        // safety valve for the whole deployment (esp. a sovereign single-customer
        // box). Generous by default so it never throttles normal load; operators
        // tighten RATE_LIMIT_PLATFORM_* per deployment.
        RateLimitRule::platform(
            (int) ($_ENV['RATE_LIMIT_PLATFORM_LIMIT']  ?? 100000),
            (int) ($_ENV['RATE_LIMIT_PLATFORM_WINDOW'] ?? 60),
        ),
        RateLimitRule::ip(
            (int) ($_ENV['RATE_LIMIT_IP_LIMIT']  ?? 2000),
            (int) ($_ENV['RATE_LIMIT_IP_WINDOW'] ?? 60),
        ),
    ],
    enabled: $rateLimitEnabled,
    exemptPaths: $rateLimitExemptPaths,
    logger: $logger,
);

$postAuthRateLimiter = new RateLimitMiddleware(
    $rateLimitStore,
    [
        // Per-tenant budget is PLAN-DRIVEN: the tenant's ratelimit.rpm entitlement
        // (a plan raises/lowers it), falling back to the RATE_LIMIT_TENANT_*
        // baseline when the plan sets none (entitlement default -1). A fresh
        // EntitlementService here is stateless — $db is available this early,
        // avoiding the boot-order trap of the later shared $entitlementService.
        RateLimitRule::tenantEntitled(
            new \Whity\Core\Entitlement\EntitlementService(
                new \Whity\Core\Entitlement\TenantEntitlementRepository($db->getPdo())
            ),
            (int) ($_ENV['RATE_LIMIT_TENANT_LIMIT']  ?? 10000),
            (int) ($_ENV['RATE_LIMIT_TENANT_WINDOW'] ?? 60),
        ),
        RateLimitRule::principal(
            (int) ($_ENV['RATE_LIMIT_PRINCIPAL_LIMIT']  ?? 2000),
            (int) ($_ENV['RATE_LIMIT_PRINCIPAL_WINDOW'] ?? 60),
        ),
        // API keys (WHIT-1497, design section 46 §3.2): per key, and for all of a
        // workspace's keys together. Other requests have no key and are skipped.
        new RateLimitRule(
            'api_key',
            static fn (): ?string => ($key = \Whity\Core\ApiKeys\ActiveApiKey::current()) === null ? null : (string) $key->keyId,
            (int) ($_ENV['RATE_LIMIT_API_KEY_LIMIT']  ?? 120),
            (int) ($_ENV['RATE_LIMIT_API_KEY_WINDOW'] ?? 60),
        ),
        new RateLimitRule(
            'api_workspace',
            static fn (): ?string => ($key = \Whity\Core\ApiKeys\ActiveApiKey::current()) === null ? null : (string) $key->tenantId,
            (int) ($_ENV['RATE_LIMIT_API_WORKSPACE_LIMIT']  ?? 600),
            (int) ($_ENV['RATE_LIMIT_API_WORKSPACE_WINDOW'] ?? 60),
        ),
        // SDK 1.152 (#1686): a plugin route's own `rateLimit`, per person a minute.
        \Whity\Core\Plugin\PluginRouteLimits::rule($router),
    ],
    enabled: $rateLimitEnabled,
    exemptPaths: $rateLimitExemptPaths,
    logger: $logger,
);

// WHIT-1368: outermost, so its gate is in place before anything names a workspace.
$workspaceLifecycle = new \Whity\Core\Tenant\WorkspaceLifecycle($db->getPdo());
$kernel->use(new \Whity\Http\Middleware\ClosedWorkspaces($workspaceLifecycle, new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo())));
// Pre-auth IP limiter runs FIRST so a flood is shed before body/CSRF/tenant work.
$kernel->use($preAuthRateLimiter);
// A plugin's public form (WHIT-906): before anything that reads a credential, so
// CSRF and the rest see the anonymous request this gate leaves behind.
$publicFormKeyRepository = new \Whity\Core\Plugin\PublicForm\PublicFormKeyRepository($db->getPdo());
$publicFormGlobals = new \Whity\Core\Settings\GlobalSettingsRepository($db->getPdo());
$publicFormBotCheck = new \Whity\Core\Plugin\PublicForm\BotCheck(
    $publicFormGlobals,
    \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
    new \Whity\Core\Http\HttpFetcher(),
);
$publicFormGate = new \Whity\Http\Middleware\PublicFormGate(
    $router,
    $publicFormKeyRepository,
    new DatabaseSharedStore($db->getPdo()),
    $publicFormBotCheck,
    null,
    // A plugin's public GET (WHIT-704) is served only when the operator says so.
    \Whity\Http\Middleware\PublicFormGate::readsEnabledFromEnv($_ENV),
);
$kernel->use($publicFormGate);
// A plugin's sign-in exchange (WHIT-1810): in the same place and for the same
// reason. Marks are read from their cache only, never fetched on a request.
$kernel->use(new \Whity\Http\Middleware\SignInExchangeGate(
    $router,
    new DatabaseSharedStore($db->getPdo()),
    (new \Whity\Core\Plugin\Trust\SignInExchangeTrust(
        $db->getPdo(),
        new \Whity\Core\Plugin\Trust\CodePluginVerification($db->getPdo(), new \Whity\Core\Plugin\Store\StoreMarks(
            $publicFormGlobals,
            new \Whity\Core\Plugin\PluginRecords($db->getPdo()),
            static fn (string $url): ?array => null,
        )),
    ))->allows(...),
));
$kernel->use(new RequestBodyValidator());
$kernel->use(new CsrfGuard());
$kernel->use($tenantIsolationMiddleware);
// Post-auth limiter runs AFTER tenant/principal are resolved, before route dispatch.
$kernel->use($postAuthRateLimiter);
// NOTE: the payment wall is the LAST middleware but is registered further below,
// right after $settingsService is constructed (it depends on it). $kernel->use()
// order == execution order, so registering it after the block above still runs it
// after tenant isolation + the post-auth limiter, immediately before dispatch.

// 9. Initialize plugin loader and load plugins
// Wire the permission registry, hook manager, and logger (WC-9/WC-13) so plugin
// permissions/hooks register through core services and plugin error boundaries
// log structured records via the application logger.
// NOTE: the loader is CONSTRUCTED here (handlers below depend on the instance)
// but plugins are LOADED after every core route is registered — first
// registration wins in the Router (WC-169), so a plugin can never shadow a
// core route by claiming its path.
$pluginLoader = new PluginLoader(
    __DIR__ . '/../plugins',
    $router,
    $permissionRegistry,
    $hookManager,
    $logger,
    new PluginRoleSeeder($db->getPdo(), $logger),
    $resourceTypeRegistry,
    $healthProbeRegistry,
    $tableOwnershipRegistry,
    $dataTypeRegistry,
    $pluginSettingsRegistry,
    // Plugin-declared audited events (SDK 1.29): the loader subscribes this
    // writer to each declaring plugin's own events, beside that plugin's other
    // hook subscriptions, so a plugin's actions land in the SAME audit trail as
    // core's — namespaced under the plugin, and removed again when it is
    // disabled. Built at step 4c above, long before this point.
    $auditLogger,
    // Plugin-contributed OU types (#822): built at step 4c-ante above. The
    // loader stamps each declared slug with the plugin's own namespace.
    $ouTypeRegistry,
    // Plugin-contributed document routing rules (#947 item 3, SDK 1.36): built at
    // step 4c-ante-bis above. Same stamping rule — a plugin declares WHICH kinds,
    // never WHO said so, which is what stops it shadowing `role`.
    $routingRuleRegistry,
    // Plugin-contributed time-window types (#1070): built at step
    // 4c-ante-quater above. Same stamping rule again — a plugin declares WHICH
    // kinds of period it brings, never that a tenant uses them.
    $windowTypeRegistry
);
$pluginLoader->setListenerConnection(static fn (): ?\PDO => $db->isConnected() ? $db->getPdo() : null);

// 9b. Initialize deployment manager

// 10. Register authentication handler
// Inject the shared $totpService (built at step 3b) so the login-path 2FA validation uses the
// SAME encryption key as the setup/confirm path (WC-95).
// WC-0abcc29f: brute-force throttle uses the shared DatabaseSharedStore.
// READINESS CE-7: a new password that has been in a data breach or is too
// common is refused. WHITY_BREACHED_PASSWORDS: `online` (default) asks the
// Have I Been Pwned range API by k-anonymity and falls back to the built-in
// list when it can't be reached; `offline` uses the built-in list only; `off`
// turns the check off.
$breachedPasswordsMode = strtolower((string) ($_ENV['WHITY_BREACHED_PASSWORDS'] ?? getenv('WHITY_BREACHED_PASSWORDS') ?: 'online'));
\Whity\Core\PasswordPolicy::setBreachedPasswords(match ($breachedPasswordsMode) {
    'off' => null,
    'offline' => new \Whity\Core\Identity\BreachedPasswords(),
    default => \Whity\Core\Identity\BreachedPasswords::online(),
});

// Brute-force login throttle thresholds are operator-configurable (like the HTTP
// RATE_LIMIT_* rules); unset falls back to the service defaults (10/20/900s).
$loginThrottle = new LoginThrottleService(
    new DatabaseSharedStore($db->getPdo()),
    (int) ($_ENV['LOGIN_THROTTLE_USER_THRESHOLD']  ?? getenv('LOGIN_THROTTLE_USER_THRESHOLD')  ?: LoginThrottleService::DEFAULT_USER_THRESHOLD),
    (int) ($_ENV['LOGIN_THROTTLE_IP_THRESHOLD']    ?? getenv('LOGIN_THROTTLE_IP_THRESHOLD')    ?: LoginThrottleService::DEFAULT_IP_THRESHOLD),
    (int) ($_ENV['LOGIN_THROTTLE_WINDOW_SECONDS']  ?? getenv('LOGIN_THROTTLE_WINDOW_SECONDS')  ?: LoginThrottleService::DEFAULT_WINDOW_SECONDS),
    limits: new \Whity\Auth\SignInLimits($db->getPdo()),
);
// WC-525: admin-enforced 2FA policy resolver — checked at the session-issuing
// chokepoint inside AuthHandler for every login-completion path.
$twoFactorPolicyResolver = new TwoFactorPolicyResolver($db, $logger);
// WC-desktop-ttl: the settings service is needed by AuthHandler (the device-token
// exchange caps + echoes the per-tenant desktop-login TTL) and by
// DeviceCredentialService below, so it is constructed here — ahead of $authHandler
// (it depends only on $db). It is also reused by the payment wall / mailer /
// settings handlers further down.
$globalSettingsRepository = new \Whity\Core\Settings\GlobalSettingsRepository($db->getPdo());
$settingsService = new \Whity\Core\Settings\SettingsService(
    $globalSettingsRepository,
    new \Whity\Core\Settings\TenantSettingsRepository($db->getPdo()),
    // #713 item 1: resolve against the UNION of core's keys and the loaded
    // plugins' declarations, so a plugin key lands in these same two tables and
    // resolves through this same per-tenant ?? global ?? default chain.
    $settingsCatalog,
    $hookManager,
);
\Whity\register_service(\Whity\Core\Settings\SettingsService::class, $settingsService); // @phpstan-ignore-line
$authHandler = new AuthHandler($db->getPdo(), $jwtParser, null, null, $totpService, $logger, $auditLogger, $loginThrottle, $twoFactorPolicyResolver, $settingsService);
// WHIT-1168: every way in that takes a password refuses while the operator
// has turned password sign-in off (auth.password_sign_in; break-glass
// WHITY_PASSWORD_SIGN_IN=force). Sessions and tokens that exist keep working.
$passwordRoute = static fn (callable $handler): callable => \Whity\Core\Identity\PasswordSignIn::guard($handler, $settingsService);
$router->register('POST', '/api/login', $passwordRoute([$authHandler, 'handle']), null);
// WC-235: public self-service registration — provisions a new tenant + owner
// (profile + primary email + active admin membership). Public + no required
// permission; the global rate-limiter (non-exempt path) throttles abuse.
// WC-235: email verification. The concrete provider issues a hashed, single-use,
// time-boxed token (EmailVerificationService) and delivers the link via the
// configured Mailer (MAIL_TRANSPORT; NullMailer by default). Registration hands
// off to it only when EMAIL_VERIFICATION_ENFORCED=1; the resend/confirm endpoints
// below share the same service. Binding a real provider here is harmless while
// the flag is off (RegisterApiHandler only calls it when enforcement is on).
// $globalSettingsRepository + $settingsService are constructed ABOVE, ahead of
// $authHandler (WC-desktop-ttl). They are reused by the settings/branding/mail
// handlers and the payment wall below; RegisterApiHandler reads the
// instance-governance flags (self-registration open? approval required?) from
// $settingsService — closed by default on a fresh instance. $secretStore holds
// the encryption key so the mail-settings handler can read + decrypt the
// out-of-registry encrypted SMTP password.
$secretStore = \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV);
// WHIT-838 (SDK 1.60): where plugins keep secrets, per workspace, encrypted with
// the platform key. Registered in BaseCommand::setupKernel() too, so jobs reach it.
\Whity\register_service(\Whity\Sdk\Secrets\PluginSecrets::class, new \Whity\Core\Plugin\HostPluginSecrets(
    $db->getPdo(),
    static fn (): \Whity\Core\Security\EncryptedSecretStore => $secretStore,
    $auditLogger,
)); // @phpstan-ignore-line

// WHIT-1016 (SDK 1.88): a plugin reads and writes its own settings for the
// current workspace. Registered in BaseCommand::setupKernel() too, so jobs reach it.
\Whity\register_service(\Whity\Sdk\Settings\PluginSettings::class, new \Whity\Core\Plugin\HostPluginSettings(
    $settingsService,
    static fn (): array => $pluginLoader->getPlugins(),
)); // @phpstan-ignore-line

// WC-error-tracking: UPGRADE the boot-time error tracker now that settings, the
// secret store and the queue exist.
//
// The early construction at the top of this file is env-only on purpose — it has
// to work before the database is reachable, which is exactly when early-boot
// failures happen. From here on, an operator's choice in the admin UI takes
// over: `internal` records into this deployment's own database (no extra
// infrastructure), `sentry` ships to any Sentry-PROTOCOL backend using the
// ENCRYPTED DSN. With error tracking disabled this returns to the env behaviour,
// so a deployment configured purely from the environment is unaffected.
//
// Alerts are ENQUEUED, never sent inline: capture runs on the error path, and
// talking to SMTP there would add latency exactly when the system can least
// afford it (and a broken mail server would then break error capture too).
$errorTracker = \Whity\Core\Observability\ErrorTrackerFactory::live(
    $db->getPdo(),
    static fn(string $key): ?string => $globalSettingsRepository->get($key),
    static fn(string $ciphertext): string => $secretStore->decrypt($ciphertext),
    $_ENV,
    static function (int $groupId, string $reason) use ($db): void {
        try {
            (new \Whity\Core\Queue\JobRepository($db->getPdo()))->enqueue(
                0, // system tenant: error tracking is deployment-wide
                \Whity\Core\Observability\Jobs\NotifyErrorGroupJob::NAME,
                ['group_id' => $groupId, 'reason' => $reason],
                // One alert per group per reason, even if two workers capture
                // the same new error at the same instant.
                ['idempotency_key' => "error-notify:{$groupId}:{$reason}"]
            );
        } catch (\Throwable $e) {
            // Never let a failed enqueue break the request that errored.
            error_log('[error-tracking] could not enqueue alert: ' . $e->getMessage());
        }
    }
);

$pluginLoader->setFaultsAreCollected($errorTracker->isCollecting(...));

// A 5xx a handler answered itself goes on the same list, so the reference the
// person was shown can be looked up (WHIT-1761).
$kernel->recordServerErrors(
    static function (\Whity\Core\Observability\HandledServerError $error, string $reference) use ($errorTracker, $pluginLoader, $db): void {
        // The request has failed, so a transaction still open is one its handler
        // left behind. Postgres would refuse the entry inside it.
        if ($db->getPdo()->inTransaction()) {
            $db->getPdo()->rollBack();
        }
        $errorTracker->captureException(
            $error,
            \Whity\Core\Observability\ErrorContext::gather($pluginLoader->getPluginMetadata(), $reference)
        );
    }
);

// Payment wall (WC-billing) — registered here (not up with the other middleware)
// because it depends on $settingsService just constructed above. It is still the
// LAST $kernel->use(), so it runs AFTER tenant isolation + the post-auth limiter,
// immediately before route dispatch. After tenant resolution it blocks a LAPSED
// tenant's requests per its effective enforcement mode; NEVER walls the system
// tenant, public routes, or the billing/subscription-management routes (so an
// admin can always pay/upgrade — payment can happen externally). Dormant until a
// tenant is lapsed AND has an enforcing mode; env BILLING_WALL_ENABLED is the
// master off switch, BILLING_URL sets the 402 Link target.
$paymentWall = new \Whity\Http\Middleware\PaymentWall(
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    ),
    enabled: (($_ENV['BILLING_WALL_ENABLED'] ?? '1') !== '0'),
    // A LOCKED TENANT MUST STILL BE ABLE TO PAY, and a provider must still be
    // able to tell us they did. Guarding either of these would be a deadlock
    // dressed as security: the wall answers 402, so the payment that would
    // lift the wall can never be made or recorded, and the tenant stays
    // locked forever having paid.
    // `/api/v1/me/capabilities` is the same deadlock one layer up, and it is
    // the one that actually bit. The billing pages are exempt so a locked
    // tenant can reach them — but the screen there decides whether to show the
    // "pay" button by asking what the caller may do, and THAT question was
    // walled. So the page loaded, the prices loaded, and the button said "you
    // do not have permission to pay" to the very person who did.
    //
    // Exempting it is safe in the way the others are: it is read-only and tells
    // a caller only about THEMSELVES — the permissions they already hold in a
    // tenant they are already authenticated for. It grants nothing; it reports.
    //
    // NARROW ON PURPOSE. `/api/v1/me` would be a prefix over notifications,
    // emails, inbox and preferences, quietly unwalling a slice of the product
    // nobody reviewed. This exempts one path and its children, of which there
    // are none.
    exemptPrefixes: \Whity\Http\Middleware\PaymentWall::DEADLOCK_EXEMPT_PREFIXES,
    billingUrl: ($_ENV['BILLING_URL'] ?? getenv('BILLING_URL')) ?: null,
    logger: $logger,
);
$kernel->use($paymentWall);

// The workspace's date today, in its own time zone, for what is counted by day.
$workspaceTodayFor = static function (int $tenantId) use ($settingsService): string {
    $zone = $settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC';
    try {
        return (new \DateTimeImmutable('now', new \DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'UTC')))->format('Y-m-d');
    } catch (\Exception) {
        return gmdate('Y-m-d');
    }
};
// What each workspace has used of what its plan counts.
$usageLedger = new \Whity\Core\Usage\UsageLedger($db->getPdo(), $settingsService);
// Calls made with an API key (WHIT-1497): Idempotency-Key and counting. After
// the wall and the limiter, so a call they refused neither runs nor counts.
$kernel->use(new \Whity\Http\Middleware\ApiKeyCalls(
    new \Whity\Mcp\Tools\McpCallKeys($db->getPdo()),
    $apiKeys,
    $usageLedger,
    $apiKeyLockout,
    $workspaceTodayFor,
    $auditLogger,
));

// WC-email: the Mailer is built from the GLOBAL instance mail.* settings
// (transport none/log/smtp; SMTP password decrypted from the encrypted-secret
// store), replacing the old MAIL_TRANSPORT-env-only wiring. It is built LAZILY,
// per send, via LazyMailer: reading the settings hits the database, and doing
// that at worker boot would let a transient DB issue (or a migration lagging a
// deploy) crash every worker — and would freeze the transport until a restart.
// Building per send instead means boot never touches the DB for mail, settings
// changes take effect immediately, and a settings-read failure degrades to a
// no-op (email is best-effort) rather than taking down the process.
$mailer = new \Whity\Core\Mail\LazyMailer(
    static fn(): \Whity\Core\Mail\Mailer =>
        MailerFactory::fromSettings($settingsService, $globalSettingsRepository, $secretStore, $logger),
    new \Whity\Core\Mail\MailFailures($globalSettingsRepository)
);
$emailVerificationService = new EmailVerificationService($db->getPdo());
$profileEmailRepository = new ProfileEmailRepository($db->getPdo());
// Every link into a frontend page resolves here (FRONTEND_URL, else APP_URL,
// plus a per-link override), so a headless deployment can point them at its
// own frontend. See docs/wiki/Headless.md.
$frontendUrls = \Whity\Core\Http\FrontendUrls::fromEnv();
// WHIT-1623: the OAuth authorization server in force: MCP_OAUTH_ISSUER, else
// the issuer saved by Connect to Whity ID. Read on use, so a connect takes
// effect without a restart.
$mcpOAuthIssuer = new \Whity\Mcp\Auth\OAuth\OAuthIssuer($globalSettingsRepository);
$verifyUrlBase = $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::EMAIL_VERIFICATION);
// EM.1: one sender for every email core sends (E2): a workspace's in its brand
// and language, the instance's own (tenant 0) in the instance's brand. The
// workspace branding source is handed over once the entitlement service exists (below).
$brandedEmailSender = new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $settingsService, $logger);
// E2: the one gate every email asks (operator, workspace, agent and person switches).
$brandedEmailSender->useGate(new \Whity\Core\Mail\EmailGate($settingsService, $db->getPdo()));
$emailVerificationProvider = new TokenEmailVerificationProvider(
    $emailVerificationService,
    $profileEmailRepository,
    $brandedEmailSender,
    $verifyUrlBase,
);
// WHIT-1246: PATCH /api/me sends the confirmation link for a new address.
$authHandler->setEmailVerificationProvider($emailVerificationProvider);
// WC-email: customer lifecycle emails. The subscriber listens on lifecycle hooks
// (welcome on registration today; approval/invitation to follow) and sends via
// the branded EmailLayout, gated per-event on the mail.events.* toggles. Sends
// are best-effort — a failure can never break the originating request.
$emailNotifications = new \Whity\Core\Mail\EmailNotifications(
    $brandedEmailSender,
    $settingsService,
    $frontendUrls->base(),
);
$emailNotifications->subscribe($hookManager);
// SDK 1.99 (WHIT-978): plugins send as the workspace through the same sender.
$workspaceEmails = new \Whity\Core\Mail\SdkWorkspaceEmails($brandedEmailSender);
\Whity\register_service(\Whity\Sdk\Mail\WorkspaceEmails::class, $workspaceEmails); // @phpstan-ignore-line
// SDK 1.285 (WHIT-2073): the plugin that sent an email hears that it came back.
$trackedEmails = new \Whity\Core\Mail\TrackedEmails(
    $workspaceEmails,
    $jwtSecret,
    \Whity\Core\Messaging\CoreMessaging::messageIdHost((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')),
    static fn (int $tenantId): array => $pluginLoader->getPluginsOnForWorkspace($tenantId),
    $logger,
);
\Whity\register_service(\Whity\Sdk\Mail\TrackedEmails::class, $trackedEmails); // @phpstan-ignore-line
// SDK 1.102 (WHIT-985): Whity's own billing emails to a workspace's payers, only from a plugin
// the operator granted (plugins.billing_email_senders), a few a day per workspace at most.
\Whity\register_service(\Whity\Sdk\Mail\BillingEmails::class, new \Whity\Core\Mail\SdkBillingEmails( // @phpstan-ignore-line
    $brandedEmailSender,
    new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker),
    $settingsService,
    new DatabaseSharedStore($db->getPdo()),
    $frontendUrls->base(),
    $logger,
));
$accountSecurityMailer = new \Whity\Core\Mail\AccountSecurityMailer(
    $brandedEmailSender,
    $profileEmailRepository,
    $db->getPdo(),
    $frontendUrls->base() . '/settings',
);
$authHandler->setSecurityMailer($accountSecurityMailer);

$registerHandler = new RegisterApiHandler($db->getPdo(), $settingsService, $emailVerificationProvider, $hookManager, store: new DatabaseSharedStore($db->getPdo()));
$router->register('POST', '/api/register', $passwordRoute([$registerHandler, 'register']), null);

// WC-235: public email verification — (re)send a link + confirm a token. Both are
// unauthenticated (a new owner has no session yet; a confirm link carries no JWT),
// so both are on EnforceTenantIsolation::PUBLIC_ROUTES. Rate-limited via the
// shared store; audited as system-level (tenant 0) identity events.
// WC-9b87: on a successful confirm the handler applies the tenant email-domain
// policy (accept invite / auto-provision membership) for the now-verified email.
// The MembershipRepository is handed the hook manager (#889): auto-provisioning
// a membership from a verified email domain is a real authority grant, and it
// used to happen with nothing recording it. The repository announces the write
// so this path — and the two SSO ones below — are audited without each service
// having to remember to.
$emailDomainPolicy = new TenantEmailDomainPolicyService(
    new TenantEmailDomainsRepository($db->getPdo()),
    new MembershipRepository($db->getPdo(), $hookManager),
    new \Whity\Core\Identity\AssignableRole($db->getPdo())
);
$emailVerificationHandler = new EmailVerificationHandler(
    $emailVerificationService,
    $profileEmailRepository,
    $emailVerificationProvider,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $emailDomainPolicy,
    $authHandler
);
$router->register('POST', '/api/email/request-verification', [$emailVerificationHandler, 'request'], null);
$router->register('POST', '/api/email/verify', [$emailVerificationHandler, 'confirm'], null);
$router->register('POST', '/api/login/2fa', [$authHandler, 'handle2fa'], null);
// ADR 0005 §6: multi-membership tenant selection. Public like /api/login/2fa —
// the caller holds only the short-lived selection cookie (not a full session);
// the handler re-validates the chosen tenant against the caller's active
// memberships before minting the session.
$router->register('POST', '/api/auth/select-tenant', [$authHandler, 'handleSelectTenant'], null);
// WHIT-672: READ the pending selection (same public path, same cookie), so a
// client holding only the selection cookie (every SSO sign-in) can show the choice.
$router->register('GET', '/api/auth/select-tenant', [$authHandler, 'handlePendingSelection'], null);
$router->register('GET', '/api/me', [$authHandler, 'handleMe'], null);
$router->register('PATCH', '/api/me', [$authHandler, 'handleUpdateMe'], null);
$router->register('POST', '/api/auth/refresh', [$authHandler, 'handleRefresh'], null);
$router->register('POST', '/api/auth/logout', [$authHandler, 'handleLogout'], null);
// WHIT-1350: the one-time sign-in link `whity-cli auth operator-link <email>`
// prints for a platform operator with no Whity ID. Public: the signed,
// single-use, 15-minute token is the credential. Not behind the password
// guard: it is the way in when password sign-in is off.
$router->register('POST', '/api/auth/operator-link', [new \Whity\Api\OperatorLinkHandler(
    $db->getPdo(),
    $jwtParser,
    new DatabaseSharedStore($db->getPdo()),
    $authHandler,
    $auditLogger,
), 'open'], null);
// WC-b-logout-others: sign out of all OTHER sessions & devices (bump token_epoch
// then re-mint the current session). Self-authenticating like /me and refresh.
$router->register('POST', '/api/me/logout-others', [$authHandler, 'handleLogoutOthers'], null);
// WC-f8164c87: authenticated tenant switch. Requires a full session (access
// token cookie), validates active membership in the target tenant, re-mints
// session JWT with the new active_tenant_id. NOT a public route — unlike
// select-tenant (which runs pre-session), this runs POST-login with a full
// access token, so it is NOT in PUBLIC_ROUTES and goes through the same
// tenant-isolation middleware as refresh/logout.
$router->register('POST', '/api/auth/switch-tenant', [$authHandler, 'handleSwitchTenant'], null);

// 10b. Register 2FA handler
// Reuses the single $totpService built at step 3b (WC-95) so setup/confirm and login share one key.
$dbWrapper = new \Whity\Auth\DatabaseQueryWrapper($db->getPdo());
$backupCodesService = new BackupCodesService($dbWrapper);
$tokenValidator = new TokenValidator($jwtParser, $db->getPdo());
// WHIT-1834: the web's cookie or an app's bearer token, for customers' own routes.
$requestSession = new \Whity\Auth\RequestSession($tokenValidator);

// 10a-bis. Device (native-client) enrollment + credential exchange (WC-b-device-tokens).
// Management endpoints (register/list/revoke) are session-gated in-handler (cookie
// OR Bearer access token) and scoped to the caller's own profile — NOT public. The
// exchange endpoint IS public: it self-authenticates via the device credential
// (like the MCP bearer surface) and is added to PUBLIC_ROUTES as /api/v1/devices/token.
$deviceService = new \Whity\Auth\DeviceCredentialService($db->getPdo(), $jwtParser, $settingsService);
$deviceHandler = new \Whity\Api\DeviceApiHandler($tokenValidator, $deviceService, $auditLogger);
$router->register('POST',   '/api/devices',       [$deviceHandler, 'register'], null);
$router->register('GET',    '/api/devices',       [$deviceHandler, 'list'], null);
$router->register('DELETE', '/api/devices/{id}',  [$deviceHandler, 'revoke'], null);
$router->register('POST',   '/api/devices/token', [$authHandler, 'handleDeviceTokenExchange'], null);

// 10a-ter. Interactive session management (WC-f-sessions-table). Session-gated
// in-handler (cookie OR Bearer access token), scoped to the caller's own
// profile. Interactive logins only — native devices are managed via /api/devices.
$sessionsHandler = new \Whity\Api\SessionsApiHandler($tokenValidator, new \Whity\Auth\SessionService($db->getPdo()), $auditLogger);
$router->register('GET',    '/api/me/sessions',      [$sessionsHandler, 'list'], null);
$router->register('DELETE', '/api/me/sessions/{id}', [$sessionsHandler, 'revoke'], null);
$router->register('DELETE', '/api/me/sessions',      [$sessionsHandler, 'revokeOthers'], null);
// WHIT-1798: whether something may open in front of the first page after signing in.
$router->register('POST',   '/api/me/after-sign-in', [$sessionsHandler, 'afterSignIn'], null);

// Wrong proofs on disable and regenerate count on their own, with the login
// limits: a stolen session guessing here must not lock the owner out of signing in.
$twoFactorProofThrottle = new LoginThrottleService(
    new DatabaseSharedStore($db->getPdo()),
    (int) ($_ENV['LOGIN_THROTTLE_USER_THRESHOLD']  ?? getenv('LOGIN_THROTTLE_USER_THRESHOLD')  ?: LoginThrottleService::DEFAULT_USER_THRESHOLD),
    (int) ($_ENV['LOGIN_THROTTLE_IP_THRESHOLD']    ?? getenv('LOGIN_THROTTLE_IP_THRESHOLD')    ?: LoginThrottleService::DEFAULT_IP_THRESHOLD),
    (int) ($_ENV['LOGIN_THROTTLE_WINDOW_SECONDS']  ?? getenv('LOGIN_THROTTLE_WINDOW_SECONDS')  ?: LoginThrottleService::DEFAULT_WINDOW_SECONDS),
    'two_factor_proof',
);
$twoFactorHandler = new TwoFactorHandler($db->getPdo(), $totpService, $backupCodesService, $tokenValidator, $auditLogger, $twoFactorProofThrottle);
// READINESS CE-6: the current password on PATCH /me counts against the same budget.
$authHandler->useLifecycle($workspaceLifecycle);
$authHandler->setProofThrottle($twoFactorProofThrottle);
$twoFactorHandler->setSecurityMailer($accountSecurityMailer);
$twoFactorHandler->setSetupKeys(new \Whity\Auth\TwoFactorSetupKeys($totpService, new DatabaseSharedStore($db->getPdo())));
$router->register('POST', '/api/auth/2fa/setup', $passwordRoute([$twoFactorHandler, 'setup']), null);
$router->register('POST', '/api/auth/2fa/confirm', $passwordRoute([$twoFactorHandler, 'confirm']), null);
$router->register('POST', '/api/auth/2fa/disable', [$twoFactorHandler, 'disable'], null);
$router->register('POST', '/api/auth/2fa/regenerate-codes', [$twoFactorHandler, 'regenerateCodes'], null);
$router->register('GET', '/api/auth/2fa/status', [$twoFactorHandler, 'status'], null);

// 10c. Forgotten-password + "lost my 2FA device" recovery
// (WC-password-reset-2fa-recovery). Public, unauthenticated, rate-limited
// endpoints (mirroring the WC-235 email-verification wiring above) plus the
// tenant-scoped admin approval queues.
$passwordResetService = new \Whity\Core\Identity\PasswordResetService($db->getPdo());
$resetUrlBase = $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::PASSWORD_RESET);
$passwordResetMailer = new \Whity\Core\Identity\PasswordResetMailer(
    $brandedEmailSender,
    $resetUrlBase,
);
$passwordResetHandler = new \Whity\Api\PasswordResetHandler(
    $passwordResetService,
    $profileEmailRepository,
    $passwordResetMailer,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $settingsService
);
$router->register('POST', '/api/auth/password/forgot', $passwordRoute([$passwordResetHandler, 'forgot']), null);
$router->register('POST', '/api/auth/password/reset', $passwordRoute([$passwordResetHandler, 'reset']), null);

// AG.1: every gated approval (a password reset, a two-step reset, a Needs
// verifying agent proposal) confirms the approver is who they say, through one
// contract, right before it takes effect.
$gatedApproval = new \Whity\Core\Security\GatedApproval(
    new \Whity\Core\Security\IdentityCheck(
        $db->getPdo(),
        new \Whity\Core\Document\Signing\SigningChallengeRepository($db->getPdo()),
        $totpService,
        new \Whity\Core\Security\IdentityCheckMailer($brandedEmailSender),
        // #2223: the signing limiter, so both "confirm it's you" checks share one budget.
        new \Whity\Core\Document\Signing\SigningAttemptLimiter(new DatabaseSharedStore($db->getPdo())),
    )
);

// WHIT-1781: nobody approves a reset for somebody with access they don't have.
$recoveryAccessRule = new \Whity\Core\Identity\RecoveryAccessRule($roleGrantGuard, new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo()));
$passwordResetApprovalsHandler = new \Whity\Api\PasswordResetApprovalsApiHandler(
    $passwordResetService,
    $roleChecker,
    $auditLogger,
    $recoveryAccessRule,
    $accountSecurityMailer,
    $gatedApproval
);
$router->register('GET',  '/api/password-resets/pending',      [$passwordResetApprovalsHandler, 'listPending'], null, null, CorePermissions::PASSWORD_RESETS_APPROVE);
$router->register('POST', '/api/password-resets/identity-check',  [$passwordResetApprovalsHandler, 'identityCheck'], null, null, CorePermissions::PASSWORD_RESETS_APPROVE);
$router->register('POST', '/api/password-resets/{id:\d+}/approve', [$passwordResetApprovalsHandler, 'approve'], null, null, CorePermissions::PASSWORD_RESETS_APPROVE);
$router->register('POST', '/api/password-resets/{id:\d+}/reject',  [$passwordResetApprovalsHandler, 'reject'],  null, null, CorePermissions::PASSWORD_RESETS_APPROVE);

// WC-797: the administrator-facing half of the same domain. "Send this user a
// reset link" reuses the service and mailer built above rather than adding a
// second way to change someone's password; the coverage endpoint answers
// "would this change leave the tenant with nobody able to approve a reset?".
// Coverage is gated on USERS_READ, not PASSWORD_RESETS_APPROVE — the whole point
// is to warn an administrator who is NOT an approver.
$adminPasswordResetHandler = new \Whity\Api\AdminPasswordResetApiHandler(
    $db->getPdo(),
    $passwordResetService,
    $passwordResetMailer,
    $profileEmailRepository,
    $auditLogger,
    $settingsService,
    $roleChecker
);
$router->register('POST', '/api/users/{id:\d+}/password-reset', $passwordRoute([$adminPasswordResetHandler, 'sendResetLink']),     null, null, CorePermissions::USERS_WRITE);
$router->register('GET',  '/api/password-resets/approver-coverage',  [$adminPasswordResetHandler, 'approverCoverage'], null, null, CorePermissions::USERS_READ);

$twoFactorRecoveryService = new \Whity\Core\Identity\TwoFactorRecoveryService(
    $db->getPdo(),
    $passwordResetService,
    $backupCodesService
);
$twoFactorRecoveryConfirmUrlBase = $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::TWO_FACTOR_RECOVERY);
$twoFactorRecoveryMailer = new \Whity\Core\Identity\TwoFactorRecoveryMailer(
    $brandedEmailSender,
    $twoFactorRecoveryConfirmUrlBase,
);
$twoFactorRecoveryHandler = new \Whity\Api\TwoFactorRecoveryHandler(
    $twoFactorRecoveryService,
    $profileEmailRepository,
    $twoFactorRecoveryMailer,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $settingsService
);
$router->register('POST', '/api/auth/2fa-recovery/request', $passwordRoute([$twoFactorRecoveryHandler, 'request']), null);
$router->register('POST', '/api/auth/2fa-recovery/confirm', $passwordRoute([$twoFactorRecoveryHandler, 'confirm']), null);

$twoFactorRecoveryApprovalsHandler = new \Whity\Api\TwoFactorRecoveryApprovalsApiHandler(
    $twoFactorRecoveryService,
    $roleChecker,
    $auditLogger,
    $recoveryAccessRule,
    $passwordResetMailer,
    // AG.1: each approval confirms the admin is who they say first.
    $gatedApproval,
    $accountSecurityMailer
);
$router->register('GET',  '/api/2fa-recovery/pending',           [$twoFactorRecoveryApprovalsHandler, 'listPending'], null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);
$router->register('POST', '/api/2fa-recovery/{id:\d+}/approve',  [$twoFactorRecoveryApprovalsHandler, 'approve'],     null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);
$router->register('POST', '/api/2fa-recovery/{id:\d+}/reject',   [$twoFactorRecoveryApprovalsHandler, 'reject'],      null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);
$router->register('POST', '/api/2fa-recovery/{id:\d+}/checks',   [$twoFactorRecoveryApprovalsHandler, 'addCheck'],    null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);
$router->register('POST', '/api/2fa-recovery/identity-check',    [$twoFactorRecoveryApprovalsHandler, 'identityCheck'], null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);
// Secondary fallback (no prior request): an admin starts a reset for a named
// profile, e.g. when the locked-out user cannot even receive email and reaches
// an admin out-of-band. It is the first approval; a second admin still approves.
$router->register('POST', '/api/2fa-recovery/force-reset',       [$twoFactorRecoveryApprovalsHandler, 'forceReset'],  null, null, CorePermissions::TWO_FACTOR_RECOVERY_APPROVE);

// 10d. Tenant invitations (WHIT-417 / #797 item 3) — how a tenant administrator
// onboards somebody without an operator typing a password. The admin surface is
// tenant-scoped and gated on the SAME users:read/users:write a role needs to add
// a user by hand; the accept pair is public and unauthenticated, because the
// invitee has no session and may have no account at all.
$invitationService = new \Whity\Core\Identity\InvitationService(
    $db->getPdo(),
    new \Whity\Core\Identity\ProfileProvisioner($db->getPdo()),
    // Accepting an invitation is how most people GET a role here; without this
    // the trail recorded the invitation and never the membership it produced (#889).
    $hookManager
);
$invitationUrlBase = $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::INVITATION_ACCEPT);
$invitationMailer = new \Whity\Core\Identity\InvitationMailer(
    $brandedEmailSender,
    $invitationUrlBase,
    $db->getPdo(),
    $settingsService,
);
$invitationsHandler = new \Whity\Api\InvitationsApiHandler(
    $db->getPdo(),
    $invitationService,
    $roleChecker,
    $auditLogger,
    new DatabaseSharedStore($db->getPdo()),
    $settingsService,
    $invitationMailer
);
$invitationAcceptHandler = new \Whity\Api\InvitationAcceptHandler(
    $invitationService,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $settingsService,
);
$invitationAcceptHandler->useEntry($authHandler->completeInvitationEntry(...));
$invitationAcceptHandler->useReader($authHandler->signedInProfile(...));
// The public pair is registered FIRST so `/invitations/accept` can never be
// shadowed by a future `/invitations/{something}` route.
$router->register('GET',  '/api/invitations/accept', [$invitationAcceptHandler, 'preview'], null);
$router->register('POST', '/api/invitations/accept', [$invitationAcceptHandler, 'accept'], null);
$router->register('POST', '/api/invitations/opened', [$invitationAcceptHandler, 'opened'], null);
$router->register('GET',    '/api/invitations',                  [$invitationsHandler, 'list'],   null, null, CorePermissions::USERS_READ);
$router->register('POST',   '/api/invitations',                  [$invitationsHandler, 'create'], null, null, CorePermissions::USERS_WRITE);
$router->register('POST',   '/api/invitations/check',            [$invitationsHandler, 'check'],  null, null, CorePermissions::USERS_WRITE);
$router->register('POST',   '/api/invitations/{id:\d+}/resend',  [$invitationsHandler, 'resend'], null, null, CorePermissions::USERS_WRITE);
$router->register('DELETE', '/api/invitations/{id:\d+}',         [$invitationsHandler, 'revoke'], null, null, CorePermissions::USERS_WRITE);

// 11. Register API handlers
$usersHandler = new UsersApiHandler($db->getPdo(), $hookManager, null, $roleGrantGuard);
$usersBulkHandler = new \Whity\Api\UsersBulkApiHandler($db->getPdo(), $roleChecker, $hookManager, $auditLogger);
// WC-203: gate users routes on fine-grained permission grants instead of the
// bare 'admin' role. requiredRole is cleared (null) so the check is driven
// entirely by requiredPermission; migration 022 grants all three to admin.
$router->register('GET',    '/api/users',           [$usersHandler, 'list'],   null, null, CorePermissions::USERS_READ);
// #882: read ONE user. The handler has had this method since the identity
// cutover but no route reached it, so every surface that wanted one person had
// to fetch the list and search it — which caps at the page size and answers
// "who is profile 412?" with silence once a tenant passes 100 people. A record
// page is addressable by definition (a pasted URL must work), so it needs the
// single-record read rather than a filtered list.
$router->register('POST',   '/api/users/bulk/role',             [$usersBulkHandler, 'changeRole'],     null, null, CorePermissions::USERS_WRITE);
$router->register('POST',   '/api/users/bulk/require-two-step', [$usersBulkHandler, 'requireTwoStep'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('PUT',    '/api/users/{id:\d+}/two-step-requirement', [$usersBulkHandler, 'setRequirement'],   null, null, CorePermissions::SECURITY_MANAGE);
$router->register('DELETE', '/api/users/{id:\d+}/two-step-requirement', [$usersBulkHandler, 'clearRequirement'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('GET',    '/api/users/{id:\d+}',  [$usersHandler, 'get'],    null, null, CorePermissions::USERS_READ);
$router->register('POST',   '/api/users',           [$usersHandler, 'create'], null, null, CorePermissions::USERS_WRITE);
$router->register('PATCH',  '/api/users/{id:\d+}',  [$usersHandler, 'update'], null, null, CorePermissions::USERS_WRITE);
$router->register('DELETE', '/api/users/{id:\d+}',  [$usersHandler, 'delete'], null, null, CorePermissions::USERS_DELETE);

// WC-712 §1: a profile may hold more than one role in a tenant (migration 094).
// The user LIST shows one row per person with their PRIMARY role, so these are
// where an additional role is seen, granted and revoked. Same permission gates
// as the user routes above — granting a role is a user write.
$router->register('GET',    '/api/users/{id:\d+}/memberships',                      [$usersHandler, 'listMemberships'],  null, null, CorePermissions::USERS_READ);
$router->register('POST',   '/api/users/{id:\d+}/memberships',                      [$usersHandler, 'addMembership'],    null, null, CorePermissions::USERS_WRITE);
$router->register('DELETE', '/api/users/{id:\d+}/memberships/{membershipId:\d+}',   [$usersHandler, 'removeMembership'], null, null, CorePermissions::USERS_WRITE);
// A customer (joined through the join link, WHIT-915) made staff with a role:
// kind and role change together. A grant, so the same gate as one.
// One workspace only, and undone the same way (WHIT-2091).
$router->register('POST',   '/api/users/{id:\d+}/suspend',                          [$usersHandler, 'suspend'],          null, null, CorePermissions::USERS_WRITE);
$router->register('POST',   '/api/users/{id:\d+}/give-access-back',                 [$usersHandler, 'giveAccessBack'],   null, null, CorePermissions::USERS_WRITE);
$router->register('POST',   '/api/users/{id:\d+}/make-staff',                       [$usersHandler, 'makeStaff'],        null, null, CorePermissions::USERS_WRITE);

// #910: the role record page gates its REGIONS separately — who may see a
// role's permissions and who may change them are different questions — and the
// server answers both. The resolver is what makes `GET /api/roles/{id}` carry a
// per-region verdict and withhold the data behind a region the caller may not
// see; without it this handler is its pre-#910 self, and the client fails closed
// on the missing map rather than assuming everything is editable.
// A workspace's own plugins (Whity Builder, WHIT-760): published manifests read
// per request by the fixed entry points below (features, navigation), never
// registered into this worker at boot. The repository also lets the permission
// catalogue and role grants hide other workspaces' plugin permissions.
$tenantPluginRepository = new \Whity\Core\Plugin\Tenant\TenantPluginRepository($db->getPdo());
$tenantPluginRepository->setInstallWidePermissions(static function () use ($pluginLoader, $permissionRegistry): array {
    $permissions = [];
    foreach ($pluginLoader->getPlugins() as $plugin) {
        $permissions = [...$permissions, ...array_values($permissionRegistry->getBySource($plugin->getName()))];
    }

    return $permissions;
});
$tenantManifestHost = new \Whity\Core\Plugin\Tenant\TenantManifestHost($tenantPluginRepository, $permissionRegistry, $logger);
// WHIT-1122: installed code plugins, switched on per workspace.
$codePluginActivation = new \Whity\Core\Plugin\Workspace\CodePluginActivation($db->getPdo());
$pluginLoader->setWorkspaceActivation($codePluginActivation);
// WHIT-1338: a plugin a signed revocation list killed is never loaded into a worker.
$pluginLoader->setKillSwitch(static fn (string $name): bool => $codePluginActivation->isKilled($name));

$rolesHandler = new RolesApiHandler(
    $db->getPdo(),
    $hookManager,
    null,
    new \Whity\Core\RBAC\RecordSectionResolver($roleChecker),
    $tenantPluginRepository,
    $roleGrantGuard
);
// Roles are gated on PERMISSION SLUGS, not on the `admin` role name (#977).
//
// A role name couples every deployment to one seeded vocabulary — the argument
// `PermissionResolver` already makes to plugin authors, and it binds core routes
// harder than it binds a plugin: a tenant that renames or restructures `admin`
// loses its own roles screen.
//
// The split mirrors what #975 resolves per REGION on the record page, so the API
// and the page draw the same line rather than the page being the more granular
// of the two: seeing a role is `roles:read`, renaming it is `roles:write`,
// seeing what it grants is `permissions:read`, and changing what it grants is
// `roles:manage`. Deletion keeps its own `roles:delete`, which already existed.
//
// `roles:read` was in the catalogue and held by NOBODY until migration 111,
// which grants it to every role holding `roles:write`. Without that migration
// this block locks the seeded admin out of the roles list.
$router->register('GET', '/api/roles', [$rolesHandler, 'list'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_READ);
$router->register('POST', '/api/roles', [$rolesHandler, 'create'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_WRITE);
$router->register('GET', '/api/roles/{id:\d+}', [$rolesHandler, 'get'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_READ);
$router->register('PATCH', '/api/roles/{id:\d+}', [$rolesHandler, 'update'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_WRITE);
$router->register('DELETE', '/api/roles/{id:\d+}', [$rolesHandler, 'delete'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_DELETE);
$router->register('GET', '/api/roles/{id:\d+}/permissions', [$rolesHandler, 'getPermissions'], null, null, \Whity\Core\RBAC\CorePermissions::PERMISSIONS_READ);
// #712: additive/subtractive grants, so concurrent admins editing one role stop
// clobbering each other through the read-modify-write PATCH forces on them.
$router->register('POST', '/api/roles/{id:\d+}/permissions', [$rolesHandler, 'grantPermissions'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_MANAGE);
$router->register('DELETE', '/api/roles/{id:\d+}/permissions', [$rolesHandler, 'revokePermissions'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_MANAGE);
// WHIT-1778: the permissions an administrator may give without holding them
// (calendar:visit_notes, AP.21). A signed-in person only, who confirms it's them.
// No permission slug on purpose, which keeps them off MCP and API keys; the
// handler asks for roles:manage and settings:write.
$givenPermissionsHandler = new \Whity\Api\GivenPermissionsApiHandler($db->getPdo(), $baseRoleChecker, $roleGrantGuard, $hookManager, $auditLogger, $gatedApproval);
$router->register('GET', '/api/roles/{id:\d+}/given-permissions', [$givenPermissionsHandler, 'show'], null);
$router->register('POST', '/api/roles/{id:\d+}/given-permissions/identity-check', [$givenPermissionsHandler, 'identityCheck'], null);
$router->register('POST', '/api/roles/{id:\d+}/given-permissions', [$givenPermissionsHandler, 'give'], null);
// WHIT-1780: and the people put in such a role, with a code for exactly them.
$router->register('POST', '/api/roles/{id:\d+}/given-permissions/people/identity-check', [$givenPermissionsHandler, 'peopleIdentityCheck'], null);
$router->register('POST', '/api/roles/{id:\d+}/given-permissions/people', [$givenPermissionsHandler, 'addPeople'], null);
// #882: who holds this role, newest grant first — the record page's headcount
// and its recent-assignment list in one request (the count is the pagination
// total). Same 'admin' gate as its siblings: a new permission slug would ship a
// grant migration reaching only the seeded admin role (#834).
$router->register('GET', '/api/roles/{id:\d+}/assignments', [$rolesHandler, 'assignments'], null, null, \Whity\Core\RBAC\CorePermissions::ROLES_READ);

// Workspace @handles (WHIT-1363, design section 36): checked against the
// operator's own reserved list, audited, and announced as tenant.handle_changed.
$workspaceHandles = new \Whity\Core\Tenant\Handles(
    $db->getPdo(),
    static fn (): string => (string) ($settingsService->getGlobal()[\Whity\Core\Settings\SettingsRegistry::HANDLES_RESERVED] ?? ''),
    $auditLogger,
    $hookManager,
);
$tenantsHandler = new TenantsApiHandler($db->getPdo(), $hookManager, $workspaceHandles, $gatedApproval);
// Tenants are gated on PERMISSION SLUGS, not on the `admin` role name (#990),
// for the reason the roles block above states: a role is a row a deployment may
// rename or replace, a slug is a contract. `tenants:read/write/delete` have been
// in the catalogue since migration 002 and describe exactly these four routes,
// so this is the mechanical half of #990 — no vocabulary is invented here.
//
// `tenants:read` was in the catalogue and held by NOBODY until migration 138,
// which grants it to every role already holding `tenants:write` or
// `tenants:delete`. Without that migration this block locks the seeded admin out
// of the tenant list — the second instance of the `roles:read` orphan #977 hit,
// one group over, and the one way this change goes badly.
$router->register('GET', '/api/tenants', [$tenantsHandler, 'list'], null, null, CorePermissions::TENANTS_READ);
$router->register('POST', '/api/tenants', [$tenantsHandler, 'create'], null, null, CorePermissions::TENANTS_WRITE);
$router->register('PATCH', '/api/tenants/{id:\d+}', [$tenantsHandler, 'update'], null, null, CorePermissions::TENANTS_WRITE);
// Deletion keeps its own slug rather than folding into `tenants:write`: the
// vocabulary already exists, `admin` already holds it, and `roles:*`/`users:*`
// draw the same line.
$router->register('DELETE', '/api/tenants/{id:\d+}', [$tenantsHandler, 'delete'], null, null, CorePermissions::TENANTS_DELETE);
$router->register('POST', '/api/tenants/{id:\d+}/deletion/identity-check', [$tenantsHandler, 'deleteIdentityCheck'], null, null, CorePermissions::TENANTS_DELETE);

$permissionsHandler = new PermissionsApiHandler($db->getPdo(), null, $tenantPluginRepository);
// The permission CATALOGUE, gated on `permissions:read` (#990) — the same slug
// `GET /api/roles/{id}/permissions` already uses, because they answer two halves
// of one question: what permissions exist, and which of them a role holds. A
// caller who may see the second and not the first cannot read a role editor.
//
// Held today by every role holding `roles:write` (migration 110), which includes
// the seeded admin, so no grant migration is needed for this one — verified
// against a freshly migrated database rather than assumed.
$router->register('GET', '/api/permissions', [$permissionsHandler, 'list'], null, null, CorePermissions::PERMISSIONS_READ);

// Navigation menu items (WC-175, #191). Registered with NO required
// role/permission — any authenticated caller may ask which menu items they may
// see — but the handler fails closed itself (unresolved tenant or missing user
// => 403) and filters every item per caller against RoleChecker server-side,
// mirroring /api/frontend/features. Pass the delegation-aware $roleChecker so a
// live delegation actually unlocks gated items.
$formsNavConditions = new \Whity\Core\Form\FormsNavConditions($db->getPdo(), $roleChecker);
$navigationHandler = new NavigationApiHandler($hookManager, $roleChecker, [
    'forms-open-to-member' => [$formsNavConditions, 'hasFormsOpenToThem'],
    'forms-own-submissions' => [$formsNavConditions, 'hasOwnSubmissionsToSee'],
    // ADR 0016: a customer's own conversations with the workspace.
    'messages-for-customer' => [new \Whity\Core\Messaging\MessagesNavConditions($db->getPdo()), 'isCustomerWithMessages'],
    // Team chat (CH.1): the people who work here.
    'chat-for-staff' => [new \Whity\Core\Chat\ChatNavConditions(new \Whity\Core\Chat\ChatRepository($db->getPdo())), 'isStaff'],
    // WHIT-1745: a private person's own chats, made further down.
    'private-chats-for-me' => static function (int $profileId, int $tenantId) use (&$privateChatHome): bool {
        return $privateChatHome instanceof \Whity\Core\Chat\PrivateChats\PrivateChatHome && $privateChatHome->inMenu($profileId, $tenantId);
    },
    'not-a-private-person' => static fn (int $profileId, int $tenantId): bool => !\Whity\Core\Privacy\PrivatePeople::includes($db->getPdo(), $profileId, $tenantId),
    // WHIT-2133: whoever looks after what waits for an approval, of a form or of anything else.
    'looks-after-approvals' => static fn (int $profileId, int $tenantId): bool => \Whity\Core\Document\Routing\RouteAdministrators::isOne($db->getPdo(), $roleChecker, $tenantId, $profileId, true)
        || \Whity\Core\Document\Routing\RouteAdministrators::isOne($db->getPdo(), $roleChecker, $tenantId, $profileId, false),
    // WHIT-1519 (MK.2): a workspace that runs a platform.
    'owns-a-platform' => static fn (int $profileId, int $tenantId): bool => \Whity\Core\Platform\OwnedPlatform::of(new \Whity\Core\Inventory\InventoryDb($db->getPdo()), $tenantId) !== null,
], $settingsService);
$router->register('GET', '/api/navigation', [$navigationHandler, 'list']);
// #2386: which menu items and Settings pages the operator hid. Public (see
// EnforceTenantIsolation): the web server's route guard asks before anyone
// signs in.
$router->register('GET', '/api/navigation/hidden', [$navigationHandler, 'hidden'], null);

// Caller capabilities (WC-176, #205). Registered with NO required
// role/permission — any authenticated caller may ask which permissions they
// hold — but the handler fails closed itself (unresolved tenant or missing
// user => 403), mirroring /api/navigation and /api/frontend/features. It is
// NOT a public route (see EnforceTenantIsolation::PUBLIC_ROUTES): unlike
// /api/me (which answers from JWT claims alone), it needs a RESOLVED tenant for
// RoleChecker. Pass the SAME delegation-aware $roleChecker the siblings use so
// the returned set includes live delegated permissions. The exact-path router
// keeps this distinct from /api/me (no prefix collision).
$meCapabilitiesHandler = new MeCapabilitiesApiHandler($roleChecker);
$router->register('GET', '/api/me/capabilities', [$meCapabilitiesHandler, 'list']);

// Batch permitted-action resolution (#868). The server half of the `inbox`
// block type: given the concrete {method, path} requests a screen is about to
// render affordances for, answer which ones this caller may actually make.
//
// Registered with NO required role/permission for the same reason as
// /api/me/capabilities directly above — any authenticated caller may ask about
// their OWN authority — and the handler fails closed itself (unresolved tenant
// or missing user => 403). Profile and tenant come from the resolved request,
// never the body, so it cannot be used to probe another user's authority.
//
// It is handed the SAME $router the kernel dispatches through, deliberately:
// the answer is derived from the live route table's RBAC descriptors and the
// same $roleChecker RbacMiddleware enforces with, so "what the user is shown"
// and "what the middleware admits" are one computation, not two that agree.
$permittedActionsHandler = new PermittedActionsApiHandler($roleChecker, $router);
$router->register('POST', '/api/me/permitted-actions', [$permittedActionsHandler, 'resolve']);

// Plugin frontend feature descriptors (WC-169). Registered with NO required
// role/permission — any authenticated caller may ask which screens they may
// see — but the handler fails closed itself (unresolved tenant or missing
// user => 403) and filters every descriptor per caller against RoleChecker
// server-side. Descriptors are UI metadata only; the underlying plugin API
// routes keep their own route-level RBAC.
// WC-175 (#199): the handler also reads $router to compute each feature's
// per-caller write capabilities (canCreate/canEdit/canDelete) server-side from
// the resource's registered routes' RBAC, so the renderer can hide controls the
// caller may not use.
// WC-226: pass $logger so a plugin's `screen:'blocks'` feature whose block tree
// fails host validation is dropped fail-closed with a structured, secret-free
// reason (feature id + validator errors) — never leaked to the client.

// #convening: CORE-declared `screen:'blocks'` features. The loader's validator
// refuses any PLUGIN descriptor gated on a core permission ("core names are not
// plugin-ownable"), which is right for a plugin and left core with nowhere to
// declare a schema-driven screen of its own. These are appended to the plugin
// list and go through the SAME per-caller permission filter, the SAME
// fail-closed block validation and the SAME capability resolution — see the
// handler's docblock. Their API paths are emitted through
// Router::versionedPath(), because a block `source` is a URL a browser fetches
// rather than a route registration.
$languageRepository = new \Whity\Core\i18n\LanguageRepository($db->getPdo());
$translationRepository = new \Whity\Core\i18n\TranslationRepository($db->getPdo());
$languageRegistry = new \Whity\Core\i18n\LanguageRegistry(
    $languageRepository,
    $translationRepository,
    new \Whity\Core\Tenant\StaticTenantContextAdapter()
);
// A missing/unseeded languages table must not take the whole API down: the
// registry falls back to returning the key itself, so boot failure degrades
// translation only.
try {
    $languageRegistry->boot();
} catch (\Throwable $e) {
    error_log("[whity] LanguageRegistry boot failed (continuing untranslated): {$e->getMessage()}");
}

// #1044: the serving-time translator for strings the SERVER declares — rule-kind
// labels, schema-driven screen text — which reach the client already worded and so
// are never touched by a screen's own `t()`.
//
// Built HERE, above its first consumer. It was first written further down, beside
// the language middleware, where it read better and was undefined at this line:
// the handler took null and served English while every check stayed green.
$serverLabels = new \Whity\Core\i18n\ServerLabels($languageRegistry);

$unpaidPluginNotice = new \Whity\Core\Plugin\Workspace\UnpaidPluginNotice($pluginLoader, $codePluginActivation, $roleChecker, $db->getPdo());
$frontendFeaturesHandler = new FrontendFeaturesApiHandler(
    $pluginLoader,
    $roleChecker,
    $router,
    // #1044: core's own declarations answer in the caller's language.
    $serverLabels,
    $logger,
    array_merge(
        \Whity\Core\Convening\ConveningFeatures::all($router),
        // WHIT-1334: the front desk's Walk-ins screen (design section 35).
        \Whity\Core\Calendar\FrontDeskFeatures::all($router),
        // WHIT-1334: the Commission screen (design section 35 §4).
        \Whity\Core\Calendar\CommissionFeatures::all($router),
    ),
    $tenantManifestHost,
    $unpaidPluginNotice->worksHere(...)
);
$router->register('GET', '/api/frontend/features', [$frontendFeaturesHandler, 'list'], null);
// WHIT-1960: why a direct link to a screen opens nothing, when it belongs to a
// paid plugin this workspace could have. For the people who work here; null otherwise.
$router->register('GET', '/api/frontend/features/{id}/unpaid', [new \Whity\Api\UnpaidFeatureApiHandler($unpaidPluginNotice, $serverLabels), 'show'], null, null, null, ['mcp' => ['expose' => false]]);
// WHIT-1608: the business modules the phone and desktop apps show the caller,
// assembled from the screens the frontend-features gate serves them plus each
// plugin's jobs and public events. Any signed-in person or device; the handler
// fails closed without a workspace and a caller, as that one does.
$router->register('GET', '/api/app-modules', [
    new \Whity\Api\AppModulesApiHandler($frontendFeaturesHandler, $pluginLoader, $roleChecker, $router),
    'list',
], null, null, null, ['mcp' => ['expose' => false]]);
// WHIT-1600: the public events the apps' modules react to, kept a week for
// them to pull (desktop gets no webhooks; a phone is woken only by push). Kept
// from the outbox like webhooks and channel posts; served per caller, each
// event only to whoever may see its record's screen.
$deviceEvents = new \Whity\Core\Events\DeviceEvents($db->getPdo());
foreach (\Whity\Core\Events\PublicEvents::ALL as $publicEventName => $publicEvent) {
    $hookManager->listen($publicEvent['hook'], static function (array $data, array $context) use ($deviceEvents, $publicEventName): array {
        $deviceEvents->happened($publicEventName, $data, (string) ($context['event_id'] ?? ''));

        return $data;
    });
}
$router->register('GET', '/api/me/events', [
    new \Whity\Api\MeEventsApiHandler(
        $deviceEvents,
        $roleChecker,
        static function (int $tenantId) use ($pluginLoader): array {
            $names = [];
            foreach ($pluginLoader->getPluginsOnForWorkspace($tenantId) as $plugin) {
                try {
                    $names = [...$names, ...\Whity\Core\Events\PublicEvents::listenedBy($plugin->getHooks())];
                } catch (\Throwable) {
                    // A plugin whose hooks can't be read listens to nothing here.
                }
            }

            return array_values(array_unique($names));
        },
    ),
    'list',
], null, null, null, ['mcp' => ['expose' => false]]);

// #1688: a five-minute token, bound to one plugin's routes, that the web app's
// embed screen makes the framed page's API calls with (never the cookies).
$pluginFrameTokenHandler = new \Whity\Api\PluginFrameTokenApiHandler($pluginLoader, $roleChecker, $router, $jwtParser);
$router->register('POST', '/api/plugin-frames/{feature}/token', [$pluginFrameTokenHandler, 'issue'], null);

// Record routes of workspace plugins (Whity Builder, WHIT-761): one fixed
// family, registered once. The plugin, its record type and the permission that
// gates each action are read from the workspace's live manifest per request, so
// the routes carry no route-level permission; the handler checks the declared
// one through RoleChecker and answers 404 for anything not this workspace's.
//
// Every write goes through the RecordWriter, which also starts the plugin's
// automations (WHIT-763): it records a queued run and enqueues the job in the
// write's transaction; the steps run in the queue worker, never here.
$tenantRecordRepository = new \Whity\Core\Plugin\Tenant\TenantRecordRepository($db->getPdo());
$automationRunRepository = new \Whity\Core\Plugin\Tenant\Automation\AutomationRunRepository($db->getPdo());
$tenantRecordsHandler = new \Whity\Api\TenantRecordsApiHandler(
    $tenantManifestHost,
    $tenantRecordRepository,
    $roleChecker,
    new \Whity\Core\Plugin\Tenant\RecordWriter(
        $db->getPdo(),
        $tenantRecordRepository,
        $roleChecker,
        $auditLogger,
        new \Whity\Core\Plugin\Tenant\Automation\AutomationTriggers($automationRunRepository, $tenantPluginRepository, $queueService)
    )
);
$router->register('GET', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}', [$tenantRecordsHandler, 'list'], null);
$router->register('POST', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}', [$tenantRecordsHandler, 'create'], null);
$router->register('GET', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}/{id:\d+}', [$tenantRecordsHandler, 'get'], null);
$router->register('PATCH', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}/{id:\d+}', [$tenantRecordsHandler, 'update'], null);
$router->register('DELETE', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}/{id:\d+}', [$tenantRecordsHandler, 'delete'], null);
$router->register('POST', '/api/x/{plugin:[a-z][a-z0-9_]*}/{type:[a-z][a-z0-9_]*}/{id:\d+}/moves/{move:[a-z][a-z0-9_]*}', [$tenantRecordsHandler, 'move'], null);

// A workspace plugin's automation run traces and its automations switch
// (WHIT-763). Reading traces is plugins:read; the switch checks plugins:enable
// or plugins:disable in the handler, by direction.
$tenantAutomationsHandler = new \Whity\Api\TenantAutomationsApiHandler(
    $tenantManifestHost,
    $tenantPluginRepository,
    $automationRunRepository,
    $roleChecker,
    $auditLogger
);
$router->register('GET', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/automation-runs', [$tenantAutomationsHandler, 'runs'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('GET', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/automation-runs/{id:\d+}', [$tenantAutomationsHandler, 'run'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('PUT', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/automations', [$tenantAutomationsHandler, 'switch'], null);

// A workspace's own plugins and their versions (WHIT-764): validate a draft,
// see what publishing it would change, publish, list history, and activate a
// version (rollback). Drafting is plugins:build; putting a version live is
// plugins:publish. Install-wide plugin names are reserved.
$tenantManifestPublisher = new \Whity\Core\Plugin\Tenant\TenantManifestPublisher(
    $db->getPdo(),
    $tenantPluginRepository,
    new PluginRoleSeeder($db->getPdo(), $logger),
    array_values(array_map(static fn ($plugin): string => $plugin->getName(), $pluginLoader->getPlugins())),
    $auditLogger
);
// WHIT-995 (SDK 1.76): a workspace plugin's starter templates are seeded when
// it goes live in a workspace, and never overwrite the workspace's edits.
$tenantManifestPublisher->useStarterTemplates(new \Whity\Core\Document\PluginStarterTemplates(
    $db->getPdo(),
    new \Whity\Core\Document\DocumentSourceRepository($db->getPdo()),
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    $settingsService,
    $logger
));
$manifestImpact = new \Whity\Core\Plugin\Tenant\ManifestImpact($tenantRecordRepository);
// The publish check: a version's own tests, through a writer with no audit
// and no automations, in a transaction that is always rolled back.
$manifestTestRunner = new \Whity\Core\Plugin\Tenant\ManifestTestRunner(
    $db->getPdo(),
    $tenantRecordRepository,
    new \Whity\Core\Plugin\Tenant\RecordWriter($db->getPdo(), $tenantRecordRepository, $roleChecker)
);
// Verified marks: public keys pinned in code, nothing here can sign.
$pluginTrust = new \Whity\Core\Plugin\Trust\PluginTrust($db->getPdo(), \Whity\Core\Plugin\Trust\TrustedKeys::pinned(), $auditLogger);
$tenantPluginVersionsHandler = new \Whity\Api\TenantPluginVersionsApiHandler(
    $tenantPluginRepository,
    $tenantManifestPublisher,
    $manifestImpact,
    $manifestTestRunner,
    $auditLogger,
    $pluginTrust
);
$router->register('GET', '/api/workspace-plugins', [$tenantPluginVersionsHandler, 'list'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/workspace-plugins', [$tenantPluginVersionsHandler, 'publish'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_PUBLISH);
$router->register('POST', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/enable', [$tenantPluginVersionsHandler, 'enable'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE);
$router->register('POST', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/disable', [$tenantPluginVersionsHandler, 'disable'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_DISABLE);
$router->register('POST', '/api/workspace-plugins/validate', [$tenantPluginVersionsHandler, 'validate'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_BUILD);
$router->register('POST', '/api/workspace-plugins/impact', [$tenantPluginVersionsHandler, 'impact'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_BUILD);
$router->register('POST', '/api/workspace-plugins/test', [$tenantPluginVersionsHandler, 'test'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_BUILD);
$router->register('GET', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/versions', [$tenantPluginVersionsHandler, 'versions'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('GET', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/versions/{id:\d+}', [$tenantPluginVersionsHandler, 'version'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/workspace-plugins/{plugin:[a-z][a-z0-9_]*}/versions/{id:\d+}/activate', [$tenantPluginVersionsHandler, 'activate'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_PUBLISH);

// Installed code plugins, switched on per workspace (WHIT-1122).
$workspaceCodePluginsHandler = new \Whity\Api\WorkspaceCodePluginsApiHandler($pluginLoader, $codePluginActivation, $db->getPdo(), $auditLogger, $roleChecker, static fn (): string => $serverLabels->languageCode());
$router->register('GET', '/api/workspace/code-plugins', [$workspaceCodePluginsHandler, 'list'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/workspace/code-plugins/{plugin:[A-Za-z][A-Za-z0-9_]*}/enable', [$workspaceCodePluginsHandler, 'enable'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE);
$router->register('POST', '/api/workspace/code-plugins/{plugin:[A-Za-z][A-Za-z0-9_]*}/disable', [$workspaceCodePluginsHandler, 'disable'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_DISABLE);
$router->register('GET', '/api/workspace/code-plugins/{plugin:[A-Za-z][A-Za-z0-9_]*}/history', [$workspaceCodePluginsHandler, 'history'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/workspace/code-plugins/{plugin:[A-Za-z][A-Za-z0-9_]*}/trial', [$workspaceCodePluginsHandler, 'trial'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE);
$router->register('GET', '/api/workspace/onboarding', [$workspaceCodePluginsHandler, 'onboarding'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('GET', '/api/plugins/workspace-access', [$workspaceCodePluginsHandler, 'accessList'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_READ);
$router->register('PUT', '/api/plugins/{plugin:[A-Za-z][A-Za-z0-9_]*}/workspace-access', [$workspaceCodePluginsHandler, 'setAccess'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE);

// Health monitoring endpoint (WC-4). Registered UNVERSIONED so load-balancer
// probes that target GET /api/health never break regardless of the API version.
// No required role/permission (fail-open); listed as a PUBLIC route in
// EnforceTenantIsolation so it bypasses tenant resolution too — the probe must
// answer without a JWT or tenant context. The handler is kept dependency-light
// (only the DB wrapper) so health stays meaningful when other subsystems are down.
// $bootTimestamp drives the reported worker uptime.
// Whether the app can print (WHIT-1720) is read from the last answer and asked
// again after the response, so the renderer can never slow this endpoint. The
// file is named after what the answer depends on: another renderer, secret or
// release starts afresh.
$healthRenderUrl = (string) ($_ENV['RENDER_SERVICE_URL'] ?? 'http://render:8130');
$healthRenderSecret = (string) ($_ENV['RENDER_SHARED_SECRET'] ?? '');
$healthHandler = new HealthApiHandler($db, $bootTimestamp, new \Whity\Core\Document\Render\PrintingStatus(
    new \Whity\Core\Document\Render\RenderServiceClient($healthRenderUrl, $healthRenderSecret),
    static fn (): bool => ($settingsService->effective(\Whity\Core\Settings\SettingsService::SYSTEM_TENANT_ID)[\Whity\Core\Settings\SettingsRegistry::DOCUMENTS_RENDER_ENABLED] ?? 'true') === 'true',
    sys_get_temp_dir() . '/whity-printing-' . substr(hash('sha256', $healthRenderUrl . "\0" . $healthRenderSecret . "\0" . \Whity\Core\CoreVersion::VERSION), 0, 16) . '.json',
), $db->getPdo());
$router->registerUnversioned('GET', '/api/health', [$healthHandler, 'handle']);

// Build identity (#1049). The backend's equivalent of the web tier's
// /web-build: WHICH CHECKOUT this worker is running, when it booted, and how
// far the schema is behind it. /api/health cannot answer that — it reports
// CoreVersion::VERSION, a constant in the source, which is identical across
// every commit between releases and so moves with the code whether or not the
// code was deployed. A backend four days behind and a database 15 migrations
// behind its checkout were both found by hand, under a green health probe.
//
// A SIBLING ROUTE, not more keys on /api/health: the schema fields cost a table
// scan plus a directory listing, and the liveness probe an orchestrator restarts
// containers over must stay dependency-light. Same reason /web-build is its own
// route rather than a field on something already being polled.
//
// UNVERSIONED beside /api/health and /api/version, and unauthenticated for the
// reason spelled out on BuildApiHandler's docblock: the operator diagnosing
// drift is often the one who CANNOT sign in (the concrete incident had the
// login path's own column unmigrated), and the check is a two-probe comparison
// against /web-build, which is served unauthenticated by another tier.
//
// $bootTimestamp is shared with the health handler on purpose — one worker, one
// boot, one answer. The identity itself is resolved ONCE inside the constructor,
// here at boot: re-reading it per request would report the checkout on DISK,
// which is the thing that moves, and would be confidently wrong exactly when it
// mattered.
$buildHandler = new BuildApiHandler(
    $db,
    dirname(__DIR__),
    __DIR__ . '/../database/migrations',
    $bootTimestamp
);
$router->registerUnversioned('GET', '/api/build', [$buildHandler, 'handle']);

// WC-status-page: the public service-status surface behind /status. Registered
// versioned (bare path — the router prepends /v1) and, like /api/health,
// deliberately unauthenticated: the people who most need to know whether the
// service is up are the ones who cannot sign in. It only READS the
// health_samples time series written by `health:watch`, so it stays cheap and
// cannot add load during an incident.
// The probe catalogue is passed so a PLUGIN-contributed component appears on the
// page as its own card rather than being collected into health_samples and then
// never rendered — the registry instance is shared and already populated by the
// plugin loader above.
$statusHandler = new \Whity\Api\StatusApiHandler(
    new \Whity\Core\Health\StatusReport(
        new \Whity\Core\Health\HealthSampleRepository($db->getPdo()),
        $healthProbeRegistry
    ),
    $settingsService
);
$router->register('GET', '/api/status', [$statusHandler, 'get'], null);

// WC-206: unversioned version-discovery endpoint. Returns the current API
// version, the full supported set, and the default. No auth required — it is a
// public metadata probe analogous to /api/health.
$router->registerUnversioned('GET', '/api/version', static function () use ($router): \Whity\Core\Response {
    $prefix = ltrim($router->getVersionPrefix(), '/'); // 'v1'
    $version = ltrim($prefix, 'v');                    // '1'
    return new \Whity\Core\Response(
        200,
        (string) json_encode([
            'version'   => $version,
            'supported' => [$version],
            'default'   => $version,
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json']
    );
});

// WHIT-587: platform version state for operators without a shell. The running
// core + plugin-SDK versions, and the latest-release comparison that until now
// only `update:check` could answer. Both routes are settings:manage AND system
// tenant (the second half enforced in the handler) — this describes the whole
// deployment, which on a shared install is none of a tenant admin's business.
// Read-only on purpose: applying an update stays the manual runbook
// (docs/wiki/Core-Update.md), because "apply" cannot mean the same thing for a
// source checkout as for an immutable container image.
$platformVersionHandler = new \Whity\Api\PlatformVersionApiHandler(
    $roleChecker,
    new \Whity\Core\Update\LatestReleaseCheck(),
    // The same env the document renderer is built from further down; the
    // readiness cache is per process, so both see one answer.
    new \Whity\Core\Document\Render\RenderServiceClient(
        (string) ($_ENV['RENDER_SERVICE_URL'] ?? 'http://render:8130'),
        (string) ($_ENV['RENDER_SHARED_SECRET'] ?? ''),
        (int) ($_ENV['RENDER_TIMEOUT_SECONDS'] ?? 30)
    ),
    $settingsService,
    // The update pre-flight replays the plugin loader's core-version and
    // dependency gates against the target version. Read at request time:
    // plugins load further down this file.
    static fn (): array => $pluginLoader->getDeclaredRequirements(),
    // Image or source checkout decides what the update steps are. Resolved
    // once at boot, the same way /api/build resolves it.
    \Whity\Core\BuildIdentity::resolve(dirname(__DIR__))->source,
    new \Whity\Core\Setup\SetupChecks($db->getPdo()),
);
$router->register('GET', '/api/platform/version',        [$platformVersionHandler, 'version'], null, null, CorePermissions::SETTINGS_MANAGE);
// Separate route because it reaches out to the release stream: the local
// snapshot above must stay instant and offline-safe.
$router->register('GET', '/api/platform/version/latest', [$platformVersionHandler, 'latest'],  null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-587: before any update, which plugins the target would quarantine and
// what kind of update this deployment needs. Read-only, like the two above.
$router->register('GET', '/api/platform/version/preflight', [$platformVersionHandler, 'preflight'], null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-1001: is the document renderer connected, the same release, and
// accepting the shared secret — and if not, the exact fix.
$router->register('GET', '/api/platform/renderer',       [$platformVersionHandler, 'renderer'], null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-1760: what to change on this installation, each with its fix.
$router->register('GET', '/api/platform/checks',         [$platformVersionHandler, 'checks'], null, null, CorePermissions::SETTINGS_MANAGE);

// WC-209: dynamic OpenAPI document. Regenerates the spec from the LIVE router
// at request time, so a plugin installed/uninstalled/reloaded after the last
// manual `generate:openapi` is immediately reflected — the schema-driven plugin
// CRUD UI fetches this instead of the (core-only) committed static file. The
// handler reads $router/$pluginLoader at dispatch time, so plugins loaded below
// (and any runtime reload) are always included. Registered UNVERSIONED and
// PUBLIC (no auth; listed in EnforceTenantIsolation::PUBLIC_ROUTES), matching
// how the static /openapi.json is already served unauthenticated by Caddy — it
// exposes only route shapes (method/path/schema), never any tenant data.
$openApiHandler = new OpenApiHandler($router, $pluginLoader);
$router->registerUnversioned('GET', '/api/openapi.json', [$openApiHandler, 'handle']);

// Plugins admin API (WC-9/PR #88, WC-10/PR #104). Pass the live $pluginLoader so
// list/enable/disable use the WC-9 lifecycle at runtime. WC-218: each route is
// gated by its OWN per-action plugin permission (6th positional arg to
// Router::register; 4th arg requiredRole stays null so RbacMiddleware enforces
// the permission). enable and re-enable share PLUGINS_ENABLE; the rest are 1:1.
// WC-208: pass the PDO so the orchestrated uninstall (disable → migration
// rollback → directory removal) has a DB connection for tracking-row cleanup.
// WC-220: pass $auditLogger so staged uploads (plugin.upload) and enable
// (plugin.enable / plugin.enable.migrate_failed) emit secret-free audit rows.
$pluginsHandler = new PluginsApiHandler(__DIR__ . '/../plugins', $pluginLoader, $db->getPdo(), $auditLogger);
// WHIT-1014: Verified marks the Whity store signs for code plugins it reviewed. Read from the
// cache on every request; fetched by the plugins list (operators) and the scheduler.
$storeMarks = new \Whity\Core\Plugin\Store\StoreMarks(
    $globalSettingsRepository,
    new \Whity\Core\Plugin\PluginRecords($db->getPdo()),
    static fn (string $url): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url),
);
$pluginsHandler->setStoreMarks($storeMarks);
$router->register('GET', '/api/plugins', [$pluginsHandler, 'list'], null, null, CorePermissions::PLUGINS_READ);
// WC-220: staged plugin upload/install. Multipart field name "package"; the
// installer lands the artifact DISABLED and migration-on-enable applies its
// migrations on the subsequent enable.
$router->register('POST', '/api/plugins/upload', [$pluginsHandler, 'upload'], null, null, CorePermissions::PLUGINS_UPLOAD);
$router->register('POST', '/api/plugins/{name}/enable', [$pluginsHandler, 'enable'], null, null, CorePermissions::PLUGINS_ENABLE);
$router->register('POST', '/api/plugins/{name}/disable', [$pluginsHandler, 'disable'], null, null, CorePermissions::PLUGINS_DISABLE);
$router->register('POST', '/api/plugins/{id}/re-enable', [$pluginsHandler, 'reEnable'], null, null, CorePermissions::PLUGINS_ENABLE);
$router->register('POST', '/api/plugins/{id}/uninstall', [$pluginsHandler, 'uninstall'], null, null, CorePermissions::PLUGINS_UNINSTALL);
$router->register('POST', '/api/plugins/reload', [$pluginsHandler, 'reload'], null, null, CorePermissions::PLUGINS_RELOAD);
// S.7: kept for 30 days after uninstalling.
$router->register('GET', '/api/plugins/removed', [$pluginsHandler, 'removed'], null, null, CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/plugins/{name}/reinstall', [$pluginsHandler, 'reinstall'], null, null, CorePermissions::PLUGINS_INSTALL);
// #1907: approve an existing role for a plugin's own grants (migration 221).
// It widens what the plugin can do, so it takes the install permission.
$router->register('POST', '/api/plugins/{name}/roles/{role}/approve', [$pluginsHandler, 'approveRole'], null, null, CorePermissions::PLUGINS_INSTALL);
// #2256: core permissions a plugin asks for its roles, approved by the operator
// per role and per workspace. Granting is widening, so the install permission.
$pluginCoreGrantsHandler = new \Whity\Api\PluginCoreGrantsApiHandler($db->getPdo(), $pluginLoader, $roleChecker, $auditLogger);
$router->register('GET', '/api/plugins/{name}/core-grants', [$pluginCoreGrantsHandler, 'list'], null, null, CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/plugins/{name}/core-grants/{role}/approve', [$pluginCoreGrantsHandler, 'approve'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('POST', '/api/plugins/{name}/core-grants/{role}/revoke', [$pluginCoreGrantsHandler, 'revoke'], null, null, CorePermissions::PLUGINS_INSTALL);
\Whity\register_service(\Whity\Sdk\Contribute\CorePermissionGrants::class, new \Whity\Core\Plugin\HostCorePermissionGrants(new \Whity\Core\Plugin\PluginCoreGrants($db->getPdo()), $pluginLoader));
// WHIT-1592 (SDK 1.215): a plugin's job writes as the plugin itself, with its
// own role's permissions (its own and the core ones the operator approved).
\Whity\register_service(\Whity\Sdk\Jobs\PluginActor::class, new \Whity\Core\Plugin\HostPluginActor( // @phpstan-ignore-line
    $db->getPdo(),
    static fn (string $pluginName): string => $pluginLoader->getDisplayNames()[$pluginName]['en'] ?? $pluginName,
));
// WC-install-from-store: fetch a package from a TRUSTED plugin store (host must
// be on the operator `plugins.store_allowed_hosts` allowlist; empty ⇒ disabled)
// and stage it through the SAME hardened installer as an upload (lands DISABLED).
// S.9: its own permission, plugins:install; upload stays for unreviewed code.
// WHIT-1003: connected to a store through Whity ID, a fresh token rides every store call.
$whityStoreConnector = new \Whity\Core\Plugin\Store\WhityStoreConnector(
    $globalSettingsRepository,
    $secretStore,
    \Whity\Core\Plugin\Store\WhityStoreConnector::issuersFromEnv(),
    $frontendUrls->link(\Whity\Core\Http\FrontendUrls::STORE_CONNECT),
    'Whity (' . ((string) parse_url($frontendUrls->base(), PHP_URL_HOST) ?: 'installation') . ')',
    static fn (string $url, array $headers = []): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url, $headers),
    static fn (string $url, array $params): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postForm($url, $params),
    static fn (string $url, array $payload): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postJson($url, $payload),
);
// Store licensing (PR-4, SDK 1.85): plugins ask the host whether they are licensed here.
$hostStoreLicence = new \Whity\Core\Plugin\Store\HostStoreLicence(
    $globalSettingsRepository,
    $whityStoreConnector,
    static fn (string $url, array $headers = []): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url, $headers),
    \Whity\Core\Plugin\Store\HostStoreLicence::PINNED_KEYS,
    7,
    \Whity\Core\Plugin\Store\HostStoreLicence::selfLicensedFromEnv(),
);
\Whity\register_service(\Whity\Sdk\Licensing\StoreLicence::class, $hostStoreLicence); // @phpstan-ignore-line
$installFromStoreHandler = new \Whity\Api\InstallFromStoreApiHandler(
    __DIR__ . '/../plugins',
    $settingsService,
    $pluginLoader,
    $auditLogger,
    null,
    null,
    new \Whity\Core\Plugin\PluginRecords($db->getPdo()),
    $tenantManifestPublisher,
    $tenantPluginRepository,
    $pluginTrust,
    $whityStoreConnector,
    $hostStoreLicence,
    null,
    $frontendUrls->base() !== '' ? $frontendUrls->base() . '/admin/plugins/store' : '',
    new \Whity\Core\Plugin\PluginTopologyEpoch($db->getPdo()),
);
$router->register('POST', '/api/plugins/install-from-store', [$installFromStoreHandler, 'install'], null, null, CorePermissions::PLUGINS_INSTALL);
// Decision 2: a workspace installs declarative plugins into itself. Data, not code.
$router->register('POST', '/api/workspace-plugins/install-from-store', [$installFromStoreHandler, 'installDeclarative'], null, null, CorePermissions::PLUGINS_INSTALL);
// Verified: how fresh the signed revocation list is, and importing one.
$router->register('GET', '/api/plugins/trust-status', [$installFromStoreHandler, 'trustStatus'], null, null, CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/plugins/revocations', [$installFromStoreHandler, 'importRevocations'], null, null, CorePermissions::PLUGINS_INSTALL);
// S.6: updates, always asked for by a person; new access waits for approval.
$router->register('GET', '/api/plugins/updates', [$installFromStoreHandler, 'availableUpdates'], null, null, CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/plugins/{name}/update', [$installFromStoreHandler, 'update'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('POST', '/api/plugins/{name}/update/approve', [$installFromStoreHandler, 'approveUpdate'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('POST', '/api/plugins/{name}/update/reject', [$installFromStoreHandler, 'rejectUpdate'], null, null, CorePermissions::PLUGINS_INSTALL);
// Store BROWSE surface for the admin UI (read-only, allowlist-gated proxy to a
// trusted store's public catalogue). Gated on PLUGINS_READ — browsing needs no
// more than the plugins list itself; installing needs PLUGINS_INSTALL.
$router->register('GET', '/api/plugins/store/allowed', [$installFromStoreHandler, 'allowedStores'], null, null, CorePermissions::PLUGINS_READ);
$router->register('GET', '/api/plugins/store/catalog', [$installFromStoreHandler, 'browseCatalog'], null, null, CorePermissions::PLUGINS_READ);
// WHIT-1003: connect this installation to a store through Whity ID (operator only).
$router->register('GET', '/api/plugins/store/connection', [$installFromStoreHandler, 'connection'], null, null, CorePermissions::PLUGINS_READ);
$router->register('POST', '/api/plugins/store/connect', [$installFromStoreHandler, 'connect'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('POST', '/api/plugins/store/connect/complete', [$installFromStoreHandler, 'completeConnect'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('DELETE', '/api/plugins/store/connection', [$installFromStoreHandler, 'disconnect'], null, null, CorePermissions::PLUGINS_INSTALL);
// PR-4: buy a paid store plugin or start its trial; read this installation's licence.
$router->register('POST', '/api/plugins/store/checkout', [$installFromStoreHandler, 'checkout'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('GET', '/api/plugins/store/licences/{slug}', [$installFromStoreHandler, 'licenceStatus'], null, null, CorePermissions::PLUGINS_READ);

// Desktop plugin release catalog/download (WC-desktop-plugins). Consumed by an
// already-enrolled desktop device using the SAME bearer access token it uses
// for every other authenticated call (issued by POST /api/v1/devices/token) —
// no new auth mechanism, just the standard RBAC route pipeline gated on the
// distinct DESKTOP_PLUGINS_READ permission (a different trust boundary than
// PLUGINS_READ, which is the server's own installed-plugin list). Global
// catalog in v1 (no tenant scoping); per-tenant entitlement is a deferred
// follow-up.
$desktopModuleDefaults = new \Whity\Core\DesktopPlugins\DesktopModuleDefaults($settingsService);
$desktopPluginsHandler = new \Whity\Api\DesktopPluginsApiHandler(__DIR__ . '/../storage/desktop-plugins', $db->getPdo(), $desktopModuleDefaults);
$router->register('GET', '/api/desktop-plugins', [$desktopPluginsHandler, 'catalog'], null, null, CorePermissions::DESKTOP_PLUGINS_READ);
// WHIT-1420: the signed revocation list this instance accepted, for devices.
$router->register('GET', '/api/desktop-plugins/revocations', [$desktopPluginsHandler, 'revocations'], null, null, CorePermissions::DESKTOP_PLUGINS_READ);
$router->register('GET', '/api/desktop-plugins/{name}/versions/{version}/download', [$desktopPluginsHandler, 'download'], null, null, CorePermissions::DESKTOP_PLUGINS_READ);
// Settings › Desktop app (WHIT-1699): where each module starts on people's computers.
$desktopModuleSettingsHandler = new \Whity\Api\DesktopModuleSettingsApiHandler(
    $db->getPdo(),
    $desktopModuleDefaults,
    static fn (string $name): bool => $codePluginActivation->stateFor($name)['state'] !== \Whity\Core\Plugin\Workspace\CodePluginActivation::STATE_OFF,
    static fn (): array => $pluginLoader->getDisplayNames(),
);
$router->register('GET', '/api/settings/desktop-modules', [$desktopModuleSettingsHandler, 'show'], null, null, CorePermissions::SETTINGS_READ);
$router->register('PUT', '/api/settings/desktop-modules', [$desktopModuleSettingsHandler, 'update'], null, null, CorePermissions::SETTINGS_WRITE);

// Desktop app self-update manifest (WC-app-self-update). Same authenticated-
// endpoint posture as the desktop-plugins routes above (device bearer token,
// a dedicated permission) rather than a public unauthenticated manifest —
// consistent with this instance's existing trust model for this exact
// client. Checked BEFORE plugin sync on the desktop side, since a plugin
// package assumes a compatible app runtime.
$desktopAppUpdateHandler = new \Whity\Api\DesktopAppUpdateApiHandler($db->getPdo());
$router->register('GET', '/api/desktop-app-updates/latest', [$desktopAppUpdateHandler, 'latest'], null, null, CorePermissions::DESKTOP_APP_UPDATES_READ);
// WHIT-1606: the newest and minimum version of each app build, per platform.
// The check is public (EnforceTenantIsolation::PUBLIC_ROUTES); the operator
// sets the versions from the system workspace.
$appVersionsHandler = new \Whity\Api\AppVersionsApiHandler($db->getPdo(), $auditLogger);
$router->register('GET', '/api/app-versions', [$appVersionsHandler, 'check'], null, null, null);
$router->register('GET', '/api/app-versions/catalog', [$appVersionsHandler, 'catalog'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT', '/api/app-versions/{appId}/{platform}', [$appVersionsHandler, 'put'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('DELETE', '/api/app-versions/{appId}/{platform}', [$appVersionsHandler, 'delete'], null, null, CorePermissions::SETTINGS_MANAGE);

// The Whity Apps licence (whity-desktop ADR 0005, WHIT-1602): fetched from Whity ID (through the
// store connection, or per workspace on Whity Cloud), cached, and served to every signed-in
// person's desktop or phone, which verify it against the key they pin. An air-gapped install
// uploads a licence file instead (operator, like the store connection).
$appsLicenceFacts = new \Whity\Core\Apps\AppsLicenceFacts($db->getPdo(), array_values(array_filter([
    $frontendUrls->base(),
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    ...explode(',', (string) ($_ENV['WHITY_APPS_LICENCE_HOSTS'] ?? getenv('WHITY_APPS_LICENCE_HOSTS') ?: '')),
], static fn (string $url): bool => trim($url) !== '')));
$appsLicence = new \Whity\Core\Apps\AppsLicence(
    $globalSettingsRepository,
    $whityStoreConnector,
    static fn (string $url, array $payload, array $headers): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postJson($url, $payload, $headers),
    static fn (?int $tenantId): int => $appsLicenceFacts->staff($tenantId),
    static fn (?int $tenantId): array => $appsLicenceFacts->hosts($tenantId),
    \Whity\Core\Apps\AppsLicence::cloudTokenFromEnv(),
    \Whity\Core\Apps\AppsLicence::cloudIssuerFromEnv(),
);
$appsLicenceHandler = new \Whity\Api\AppsLicenceApiHandler($tokenValidator, $appsLicence);
$router->register('GET', '/api/apps/licence', [$appsLicenceHandler, 'show'], null);
$router->register('POST', '/api/apps/licence-file', [$appsLicenceHandler, 'uploadFile'], null, null, CorePermissions::PLUGINS_INSTALL);
$router->register('DELETE', '/api/apps/licence-file', [$appsLicenceHandler, 'removeFile'], null, null, CorePermissions::PLUGINS_INSTALL);

$migrationsHandler = new MigrationsApiHandler($db, __DIR__ . '/../database/migrations');
// Only allow read-only access to migration status via API
// Mutations (run/rollback) are performed via CLI only for security
// #990: gated on `migrations:read` (migration 220), mirrored in BaseCommand.
$router->register('GET', '/api/migrations', [$migrationsHandler, 'list'], null, null, CorePermissions::MIGRATIONS_READ);

$adminHandler = new AdminApiHandler($db, __DIR__ . '/../database/migrations');
// #990: gated on `stats:read` (6th positional arg; requiredRole stays null so
// RbacMiddleware enforces the permission). WHIT-872 (H.3): the handler also refuses
// every tenant but the system tenant, because the seeded `admin` is one global role
// held by operators and workspace owners alike, so no grant can tell them apart.
$router->register('GET', '/api/admin/stats', [$adminHandler, 'stats'], null, null, \Whity\Core\RBAC\CorePermissions::STATS_READ);

// 12. Register OUs API handler. Gated on the seeded ous:* PERMISSIONS (6th
// positional arg; requiredRole stays null so RbacMiddleware enforces the
// permission alone). The bare `admin` role gate these routes used to carry left
// a downstream plugin that aliases OU management with no slug to reuse: it had
// to mirror the role or invent its own, and an invented slug would let a caller
// holding only that plugin's permissions mutate platform-wide OUs while holding
// no OU permission at all. The permission is deliberately the WHOLE gate —
// keeping the role alongside it would make core stricter than any plugin
// aliasing the same slug, which is that same hazard in mirror image.
//
// ous:create/ous:update are seeded by migration 005 but are absent from
// CorePermissions, so the registry does not know them and RoleChecker refuses
// them outright; ous:write is the create/update slug the admin UI's capability
// check already uses. ous:assign gates the two routes that ASSIGN roles to an
// OU — verbatim what migration 005 seeded it for.
$ousHandler = new OusApiHandler($db->getPdo(), $hookManager, $roleGrantGuard);
$router->register('GET', '/api/ous', [$ousHandler, 'list'], null, null, CorePermissions::OUS_READ);
$router->register('POST', '/api/ous', [$ousHandler, 'create'], null, null, CorePermissions::OUS_WRITE);
$router->register('GET', '/api/ous/{id:\d+}', [$ousHandler, 'get'], null, null, CorePermissions::OUS_READ);
$router->register('PATCH', '/api/ous/{id:\d+}', [$ousHandler, 'update'], null, null, CorePermissions::OUS_WRITE);
$router->register('DELETE', '/api/ous/{id:\d+}', [$ousHandler, 'delete'], null, null, CorePermissions::OUS_DELETE);
$router->register('GET', '/api/ous/{id:\d+}/roles', [$ousHandler, 'roles'], null, null, CorePermissions::OUS_READ);
$router->register('GET', '/api/ous/{id:\d+}/members', [$ousHandler, 'members'], null, null, CorePermissions::OUS_READ);
$router->register('POST', '/api/ous/{id:\d+}/roles', [$ousHandler, 'assignRole'], null, null, CorePermissions::OUS_ASSIGN);
$router->register('DELETE', '/api/ous/{ouId:\d+}/roles/{roleId:\d+}', [$ousHandler, 'removeRole'], null, null, CorePermissions::OUS_ASSIGN);

// 12a. Register the OU TYPE vocabulary API (#822) — the campus/faculty/department
// levels a tenant's tree is built from, so a consumer can ask for "every faculty"
// instead of "every unit at depth 1" (which returns a different kind of thing on
// every installation, and changes the moment somebody inserts a parent above an
// existing unit).
//
// Gated on the SAME ous:* permissions as the routes above, deliberately, and not
// on a new `ou_types:*` pair. A new permission ships with a grant migration that
// can only reach the seeded `admin` role, so every operator running a custom
// administrative role would silently lose the capability on upgrade and discover
// it as a 403 — #834 is that exact failure, here, already having happened once.
// DELETE takes ous:write rather than ous:delete because it destroys no unit: its
// forced path is an UPDATE that sets ou_type_id = NULL.
$ouTypesHandler = new OuTypesApiHandler(
    new \Whity\Core\Ou\OuTypeRepository($db->getPdo()),
    $ouTypeRegistry
);
$router->register('GET', '/api/ou-types', [$ouTypesHandler, 'list'], null, null, CorePermissions::OUS_READ);
$router->register('GET', '/api/ou-types/catalog', [$ouTypesHandler, 'catalog'], null, null, CorePermissions::OUS_READ);
$router->register('POST', '/api/ou-types', [$ouTypesHandler, 'create'], null, null, CorePermissions::OUS_WRITE);
$router->register('GET', '/api/ou-types/{id:\d+}', [$ouTypesHandler, 'get'], null, null, CorePermissions::OUS_READ);
$router->register('PATCH', '/api/ou-types/{id:\d+}', [$ouTypesHandler, 'update'], null, null, CorePermissions::OUS_WRITE);
$router->register('DELETE', '/api/ou-types/{id:\d+}', [$ouTypesHandler, 'delete'], null, null, CorePermissions::OUS_WRITE);

// 12a-bis. TIME WINDOWS (#1070) — named, non-overlapping periods a tenant's data
// can be scoped to and rolled up by, and which can be closed like a set of
// books.
//
// FOUR gates, not the usual read/write pair, because these are four
// authorities. `:close` is a control an operator exercises routinely and other
// people then rely on; `:reopen` undoes a seal they relied on, and an
// institution will want it held by fewer people. Migration 126 grants all four
// by CAPABILITY — to whoever already holds the corresponding settings
// capability — rather than to the role literally named `admin`, which is the
// #834 hazard (a deployment on a custom administrative role silently losing a
// capability on upgrade).
//
// The close REPORT is gated on read rather than close: seeing what a period
// still holds is the information somebody needs in order to ask for the close,
// and looking changes nothing.
//
// There is deliberately no DELETE. A period is what records were scoped to;
// removing one makes every roll-up that named it unreproducible.
$timeWindowTypesHandler = new \Whity\Api\TimeWindowTypesApiHandler(
    new \Whity\Core\TimeWindow\WindowTypeRepository($db->getPdo()),
    $windowTypeRegistry
);
$router->register('GET', '/api/time-window-types', [$timeWindowTypesHandler, 'list'], null, null, CorePermissions::TIME_WINDOWS_READ);
$router->register('GET', '/api/time-window-types/catalog', [$timeWindowTypesHandler, 'catalog'], null, null, CorePermissions::TIME_WINDOWS_READ);
$router->register('POST', '/api/time-window-types', [$timeWindowTypesHandler, 'create'], null, null, CorePermissions::TIME_WINDOWS_WRITE);
$router->register('PATCH', '/api/time-window-types/{id:\d+}', [$timeWindowTypesHandler, 'update'], null, null, CorePermissions::TIME_WINDOWS_WRITE);
$router->register('DELETE', '/api/time-window-types/{id:\d+}', [$timeWindowTypesHandler, 'delete'], null, null, CorePermissions::TIME_WINDOWS_WRITE);

$timeWindowTypeRepository = new \Whity\Core\TimeWindow\WindowTypeRepository($db->getPdo());
$timeWindowRepository = new \Whity\Core\TimeWindow\TimeWindowRepository($db->getPdo(), $timeWindowTypeRepository);
$timeWindowsHandler = new \Whity\Api\TimeWindowsApiHandler(
    $timeWindowRepository,
    $timeWindowTypeRepository,
    new \Whity\Core\TimeWindow\WindowCloseReporter($timeWindowRepository, $hookManager)
);
$router->register('GET', '/api/time-windows', [$timeWindowsHandler, 'list'], null, null, CorePermissions::TIME_WINDOWS_READ);
$router->register('POST', '/api/time-windows', [$timeWindowsHandler, 'create'], null, null, CorePermissions::TIME_WINDOWS_WRITE);
$router->register('GET', '/api/time-windows/{id:\d+}', [$timeWindowsHandler, 'show'], null, null, CorePermissions::TIME_WINDOWS_READ);
$router->register('PATCH', '/api/time-windows/{id:\d+}', [$timeWindowsHandler, 'update'], null, null, CorePermissions::TIME_WINDOWS_WRITE);
$router->register('GET', '/api/time-windows/{id:\d+}/close-report', [$timeWindowsHandler, 'closeReport'], null, null, CorePermissions::TIME_WINDOWS_READ);
$router->register('POST', '/api/time-windows/{id:\d+}/close', [$timeWindowsHandler, 'close'], null, null, CorePermissions::TIME_WINDOWS_CLOSE);
$router->register('POST', '/api/time-windows/{id:\d+}/reopen', [$timeWindowsHandler, 'reopen'], null, null, CorePermissions::TIME_WINDOWS_REOPEN);


// 12b. Register permission delegations API handler (WC-34). Gated on the
// delegation:manage permission (6th positional arg; requiredRole stays null so
// RbacMiddleware enforces the permission). The runtime subset-of-own-permissions
// invariant is enforced independently inside DelegationService.
$delegationsHandler = new DelegationsApiHandler($db->getPdo(), $delegationService, $logger);
$router->register('GET', '/api/delegations', [$delegationsHandler, 'list'], null, null, CorePermissions::DELEGATION_MANAGE);
// OR.1: "I'm away". A person sets their own, from their own account (session,
// self-scoped); the Delegations list shows everyone's.
$awayHandler = new \Whity\Api\AwayApiHandler(new \Whity\Core\Delegation\AwayService($db->getPdo()), $auditLogger);
$router->register('GET', '/api/me/away', [$awayHandler, 'show'], null);
$router->register('PUT', '/api/me/away', [$awayHandler, 'set'], null);
$router->register('DELETE', '/api/me/away', [$awayHandler, 'end'], null);
$quietHoursHandler = new \Whity\Api\QuietHoursApiHandler(new \Whity\Core\Notification\QuietHours($db->getPdo()));
$router->register('GET', '/api/me/quiet-hours', [$quietHoursHandler, 'show'], null);
$router->register('PUT', '/api/me/quiet-hours', [$quietHoursHandler, 'save'], null);
$router->register('GET', '/api/away-periods', [$awayHandler, 'list'], null, null, CorePermissions::DELEGATION_MANAGE);
$router->register('POST', '/api/delegations', [$delegationsHandler, 'create'], null, null, CorePermissions::DELEGATION_MANAGE);
$router->register('DELETE', '/api/delegations/{id:\d+}', [$delegationsHandler, 'revoke'], null, null, CorePermissions::DELEGATION_MANAGE);
$router->register('POST', '/api/delegations/{id:\d+}/restore', [$delegationsHandler, 'restore'], null, null, CorePermissions::DELEGATION_MANAGE);

// 13. Register the audit-log read API (WC-34). Gated on the audit:read permission
// (6th positional arg; requiredRole stays null so RbacMiddleware enforces the
// permission). Tenant-scoped in the handler: the SYSTEM tenant (id 0) sees all
// tenants, every other tenant sees only its own entries.
$auditLogHandler = new AuditLogApiHandler($db->getPdo(), $roleChecker, $serverLabels, $auditLogger);
$router->register('GET', '/api/audit-logs', [$auditLogHandler, 'list'], null, null, CorePermissions::AUDIT_READ);
$router->register('GET', '/api/audit-logs/facets', [$auditLogHandler, 'facets'], null, null, CorePermissions::AUDIT_READ);
$router->register('GET', '/api/audit-logs/export', [$auditLogHandler, 'export'], null, null, CorePermissions::AUDIT_READ);

// 13a. Self-service analogue (no permission gate — every authenticated user
// may see their OWN activity; requiredPermission stays null and listOwn()
// pins actor_user_id to the caller itself, never a caller-supplied value).
$router->register('GET', '/api/me/audit-logs', [$auditLogHandler, 'listOwn'], null);

// 13b. Register the Website Settings API (global defaults + per-tenant
// overrides). Reads are gated on settings:read, current-tenant override writes
// on settings:write, and global-default reads/writes on settings:manage (6th
// positional arg; requiredRole stays null so RbacMiddleware enforces the
// permission). The handler issues NO SQL — all access goes through
// SettingsService and its repositories; the tenant always comes from
// TenantContext, so a caller can only edit its own tenant's overrides.
// ($settingsService is constructed once, earlier, near the register handler.)
// WHIT-2114: a plugin answers before its own setting changes. Filled as the
// plugins load, further down.
$settingsGuards = new \Whity\Core\Settings\SettingsGuards($logger);
$settingsHandler = new \Whity\Api\SettingsApiHandler(
    $settingsService,
    $roleChecker,
    // #1044: the settings tab names answer in the caller's language.
    $serverLabels,
    // WHIT-1168: turning password sign-in off must leave a way in.
    $db->getPdo(),
    // WHIT-1308: turning unsigned store packages on or off is audited.
    $auditLogger,
    // WHIT-1745: made further down.
    ['private-chats-possible' => static function (int $tenantId) use (&$privateGroups): bool {
        return $privateGroups instanceof \Whity\Core\Chat\PrivateChats\PrivateGroups && $privateGroups->possible($tenantId);
    }, 'two-looks' => static function () use (&$skinLibrary): bool {
        return $skinLibrary instanceof \Whity\Core\Skin\SkinLibrary && count($skinLibrary->available()) >= 2;
    }],
    $settingsGuards,
);
$router->register('GET',   '/api/settings',        [$settingsHandler, 'get'],         null, null, CorePermissions::SETTINGS_READ);
$router->register('PATCH', '/api/settings',        [$settingsHandler, 'patch'],       null, null, CorePermissions::SETTINGS_WRITE);
$router->register('GET',   '/api/settings/global', [$settingsHandler, 'getGlobal'],   null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PATCH', '/api/settings/global', [$settingsHandler, 'patchGlobal'], null, null, CorePermissions::SETTINGS_MANAGE);
// WC-tabs-nav-be: the settings console's tab bar, RBAC-filtered server-side
// per tab — no single required permission gates the route itself (a caller
// holding only auth_providers:manage must still see the SSO tab), mirroring
// /api/navigation's permission-free registration.
$router->register('GET', '/api/settings/tabs', [$settingsHandler, 'tabs']);

// WC-error-tracking: the built-in error inbox and its write-only DSN. Every
// route is operator-only (settings:manage + system tenant, enforced in the
// handler) because error tracking is deployment-wide — it captures errors from
// every tenant, and errors that belong to no tenant at all.
$errorsHandler = new \Whity\Api\ErrorsApiHandler(
    new \Whity\Core\Observability\ErrorGroupRepository($db->getPdo()),
    $globalSettingsRepository,
    $secretStore,
    $roleChecker,
    new \Whity\Core\Observability\ErrorReferenceRepository($db->getPdo())
);
// Errors in people's browsers, on the same list (WHIT-1765). No reference: nobody was shown one.
$browserErrorsHandler = new \Whity\Api\BrowserErrorsApiHandler(
    new DatabaseSharedStore($db->getPdo()),
    static fn (\Whity\Core\Observability\BrowserError $error) => $errorTracker->captureException($error, ['page' => $error->page, 'calls' => $error->calls]),
);
$router->register('POST',  '/api/public/browser-errors',       [$browserErrorsHandler, 'report'], null);
$router->register('GET',   '/api/errors',                      [$errorsHandler, 'list'],   null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',   '/api/errors/{id:\d+}',             [$errorsHandler, 'get'],    null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PATCH', '/api/errors/{id:\d+}',             [$errorsHandler, 'update'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',   '/api/settings/error-tracking',     [$errorsHandler, 'status'], null, null, CorePermissions::SETTINGS_MANAGE);
// Write-only, like the SMTP password: the DSN is a credential and is never read back.
$router->register('PUT',   '/api/settings/error-tracking/dsn', [$errorsHandler, 'setDsn'], null, null, CorePermissions::SETTINGS_MANAGE);

// WHIT-1631: Settings › AI models. The Anthropic and Google keys, write-only
// like the DSN above: the operator's (system workspace) and a workspace's own,
// each with a Test connection that costs nothing (a token count). The handler
// checks settings:manage, and the system workspace for the operator's routes.
$aiServices = \Whity\Core\Ai\AiServices::build($db->getPdo(), $secretStore, $auditLogger, \Whity\Core\Ai\AiServices::environment());
$aiSettingsHandler = new \Whity\Api\AiSettingsApiHandler(
    $aiServices->keys,
    $aiServices->providers,
    $aiServices->ledger,
    new \Whity\Core\Settings\TenantSettingsRepository($db->getPdo()),
    $roleChecker
);
$router->register('GET',    '/api/settings/ai',                             [$aiSettingsHandler, 'instanceStatus'],     null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT',    '/api/settings/ai/keys/{provider:[a-z]+}',      [$aiSettingsHandler, 'setInstanceKey'],     null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('DELETE', '/api/settings/ai/keys/{provider:[a-z]+}',      [$aiSettingsHandler, 'removeInstanceKey'],  null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('POST',   '/api/settings/ai/keys/{provider:[a-z]+}/test', [$aiSettingsHandler, 'testInstanceKey'],    null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT',    '/api/settings/ai/sharing',                     [$aiSettingsHandler, 'setSharing'],         null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',    '/api/workspace/ai',                            [$aiSettingsHandler, 'workspaceStatus'],    null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT',    '/api/workspace/ai/keys/{provider:[a-z]+}',     [$aiSettingsHandler, 'setWorkspaceKey'],    null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('DELETE', '/api/workspace/ai/keys/{provider:[a-z]+}',     [$aiSettingsHandler, 'removeWorkspaceKey'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('POST',   '/api/workspace/ai/keys/{provider:[a-z]+}/test',[$aiSettingsHandler, 'testWorkspaceKey'],   null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT',    '/api/workspace/ai/default-provider',           [$aiSettingsHandler, 'setDefaultProvider'], null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-1642: what the workspace's AI calls used, by provider, model, purpose
// and day. Read only, settings:read (the handler checks it too).
$aiUsageHandler = new \Whity\Api\AiUsageApiHandler($aiServices->ledger, $roleChecker);
$router->register('GET',    '/api/ai/usage',                                [$aiUsageHandler, 'usage'],                 null, null, CorePermissions::SETTINGS_READ);

// 12. Languages API (WC-i18n). i18n language management and user language preference.
// GET /api/v1/languages — public endpoint, returns list of available languages (no auth required).
// GET /api/v1/settings/language — authenticated, returns user's language preference.
// PATCH /api/v1/settings/language — authenticated, updates user's language preference.
// Language preference is stored per-profile (language_code column) and follows the user across
// all tenant memberships. NULL = use tenant default, explicit code = user's choice.
// The registry, its repositories and the boot above now live beside the
// frontend-features handler, which needs the translator built from them and is
// constructed earlier in this file. Moved rather than duplicated: two registries
// would mean two caches and two answers about the current language.

// #1044: TELL THE SERVER WHICH LANGUAGE TO ANSWER IN.
//
// `LanguageRegistry` has carried a current language since it was written and
// nothing ever set it — only tests — so `getTranslator()` returned English to
// every caller in every tenant. Any server-side translation built on it would
// have looked right in review and changed nothing a user sees.
//
// Registered HERE rather than beside the other middlewares because the registry
// does not exist until this point. `$kernel->use()` order is execution order, so
// this still runs after tenant isolation has resolved the caller — which it must,
// since the preference is read from that caller's own profile. The payment wall
// above is registered late for the same reason and documents the same property.
$requestLanguage = new \Whity\Core\i18n\RequestLanguageResolver($db->getPdo(), $languageRegistry, $settingsService);
$kernel->use(new \Whity\Http\Middleware\ResolveLanguage(
    $requestLanguage,
    $languageRegistry,
));
// WHIT-1015: right after the language, because it reports what isolation and
// the language step decided to the SDK Request a plugin's route handler reads.
$kernel->use(new \Whity\Http\Middleware\StampRequestContext($languageRegistry));

// Registered versioned (bare paths) so the router prepends /v1 itself —
// writing '/api/v1/...' here would double-prefix to '/api/v1/v1/...'.
// $settingsService (constructed earlier, near the register handler) supplies the
// `i18n.enabled` feature flag: with it off the handler reports the default
// language for everyone and refuses preference writes. See its class docblock.
$languagesHandler = new \Whity\Api\LanguagesApiHandler($db->getPdo(), $languageRegistry, $languageRepository, $roleChecker, $settingsService);
$router->register('GET',   '/api/languages',         [$languagesHandler, 'list'],          null);
$router->register('GET',   '/api/settings/language', [$languagesHandler, 'getLanguage'],   null);
$router->register('PATCH', '/api/settings/language', [$languagesHandler, 'patchLanguage'], null);
// WC-583: admin language management. languages:manage is necessary but not
// sufficient — the handler additionally requires the SYSTEM tenant (id 0),
// since languages carry no tenant_id column at all (see LanguagesApiHandler
// class docblock).
$router->register('POST',  '/api/languages',        [$languagesHandler, 'create'], null, null, CorePermissions::LANGUAGES_MANAGE);
$router->register('PATCH', '/api/languages/{id:\d+}', [$languagesHandler, 'update'], null, null, CorePermissions::LANGUAGES_MANAGE);
// Admin listing (id + disabled languages included) for the languages
// management page — the public list above deliberately omits both.
$router->register('GET', '/api/admin/languages', [$languagesHandler, 'adminList'], null, null, CorePermissions::LANGUAGES_MANAGE);

// Translations API handler — GET /api/translations/{language_code}/{domain} is
// a public endpoint for fetching translated strings before a session exists
// (the login screen needs its own language). WC-583 adds admin CRUD over
// individual translation rows, gated on translations:manage: GET /api/translations
// (raw rows for a language+domain, admin listing), POST (create), PATCH/DELETE
// /api/translations/{id} (update/delete) — tenant-scoped per the System-Tenant
// Context convention (see TranslationsApiHandler class docblock).
$translationsHandler = new \Whity\Api\TranslationsApiHandler(
    $languageRepository,
    $translationRepository,
    new \Whity\Core\Tenant\StaticTenantContextAdapter(),
    $roleChecker,
    $languageRegistry,
    static fn (?int $tenantId): array => \Whity\Core\RBAC\CoreRoleNames::ALL + $pluginLoader->getPluginRoleNames($tenantId)
);
// Registered BEFORE the two-segment public bundle route so a literal path can
// never be read as a {language_code} — the segment counts differ, but the
// ordering makes that independent of how the matcher is implemented.
$router->register('GET',    '/api/translations/coverage',   [$translationsHandler, 'coverage'],  null, null, CorePermissions::TRANSLATIONS_MANAGE);
$router->register('GET',    '/api/translations/{language_code}/{domain}', [$translationsHandler, 'getTranslations'], null);
$router->register('GET',    '/api/translations',            [$translationsHandler, 'adminList'], null, null, CorePermissions::TRANSLATIONS_MANAGE);
$router->register('POST',   '/api/translations',            [$translationsHandler, 'create'],    null, null, CorePermissions::TRANSLATIONS_MANAGE);
$router->register('PATCH',  '/api/translations/{id:\d+}',   [$translationsHandler, 'update'],    null, null, CorePermissions::TRANSLATIONS_MANAGE);
$router->register('DELETE', '/api/translations/{id:\d+}',   [$translationsHandler, 'delete'],    null, null, CorePermissions::TRANSLATIONS_MANAGE);

// First-run instance lifecycle (WC-instance-first-run). InstanceService reuses
// the already-constructed $globalSettingsRepository (the flag lives in a reserved
// app_settings key, NOT a registry setting). GET /instance/status is authenticated
// but unpermissioned (any signed-in caller reads it to drive onboarding routing);
// POST /instance/complete-setup is settings:manage AND system-tenant-only (enforced
// in the handler), mirroring the global-settings write surface.
$instanceHandler = new \Whity\Api\InstanceApiHandler(
    new \Whity\Core\Instance\InstanceService($globalSettingsRepository)
);
$router->register('GET',  '/api/instance/status',         [$instanceHandler, 'status'],        null, null, null);
$router->register('POST', '/api/instance/complete-setup', [$instanceHandler, 'completeSetup'], null, null, CorePermissions::SETTINGS_MANAGE);

// 13a-bis. Operator per-tenant entitlements API (WC-ent): the platform owner
// grants/limits a TARGET tenant's capabilities per subscription tier. Gated on
// entitlements:manage (RbacMiddleware) AND — enforced in the handler — the system
// tenant (id 0), so a regular tenant admin can never reach another tenant's
// entitlements. The target tenant comes from the path, never the body.
$entitlementService = new \Whity\Core\Entitlement\EntitlementService(
    new \Whity\Core\Entitlement\TenantEntitlementRepository($db->getPdo())
);
// WHIT-1125: paid plugins. A workspace may use one its plan or add-on grants,
// during its trial or grace, or when the operator made it free for everyone.
// One installed from the store also needs this installation's store licence.
$codePluginActivation->usePaidAccess(static fn (): array => $pluginLoader->getPaidAccess());
// WHIT-1433: a template plugin turns on where its template was applied (owner, 26 Nov 2026).
$codePluginActivation->useTemplateKeys(static fn (): array => $pluginLoader->getWorkspaceTemplateKeysByPlugin());
$codePluginActivation->useEntitlements(static function (int $tenantId, string $key) use ($entitlementService): bool {
    try {
        return $entitlementService->isGranted($tenantId, $key);
    } catch (\Throwable) {
        return false; // an undeclared entitlement grants nothing
    }
});
$codePluginRecords = new \Whity\Core\Plugin\PluginRecords($db->getPdo());
$codePluginActivation->useInstallLicence(static function (string $plugin) use ($codePluginRecords, $hostStoreLicence): ?string {
    $install = $codePluginRecords->install($plugin);
    $slug = $install['store_slug'] ?? null;
    if (($install['source'] ?? null) !== 'store' || !is_string($slug) || $slug === '') {
        return null;
    }

    return $hostStoreLicence->status($slug)->state;
});
\Whity\register_service(\Whity\Sdk\Billing\WorkspaceAddons::class, new \Whity\Core\Plan\HostWorkspaceAddons($db->getPdo(), $codePluginActivation, $auditLogger)); // @phpstan-ignore-line
// WHIT-1156: while a paid plugin is on in a workspace (trial, cash, grace),
// its add-on plan's number limits apply as if the add-on were held: Salons
// lifts the staff limit for as long as the salon has it.
$pluginLimitPacks = new \Whity\Core\Plugin\Workspace\PluginLimitPacks(
    $db->getPdo(),
    $codePluginActivation,
    static fn (): array => $pluginLoader->getPaidAccess(),
);
$entitlementService->usePluginPacks(static fn (int $tenantId): array => $pluginLimitPacks->packsFor($tenantId));
// WHIT-1156 / #2663: invitations, invitation acceptance, direct user adds, and
// verified-domain auto-join all enforce the plan's staff limit (`members.max`).
$seatService = new \Whity\Core\Seat\SeatService($db->getPdo(), $entitlementService, $settingsService);
$invitationsHandler->useSeats($seatService);
$invitationService->useSeats($seatService);
$invitationService->useRoles($roleChecker);
$usersHandler->useSeats($seatService);
$usersHandler->useAudit($auditLogger);
// WHIT-1780: the same two handlers with the guard for one confirmed act. They
// are on no route; GivenPermissionsApiHandler calls them after the code.
$confirmedGuard = $roleGrantGuard->afterConfirming();
$confirmedUsers = new UsersApiHandler($db->getPdo(), $hookManager, null, $confirmedGuard);
$confirmedUsers->useSeats($seatService);
$confirmedInvitations = new \Whity\Api\InvitationsApiHandler($db->getPdo(), $invitationService, $roleChecker, $auditLogger, new DatabaseSharedStore($db->getPdo()), $settingsService, $invitationMailer);
$confirmedInvitations->useSeats($seatService);
$confirmedInvitations->useGrantGuard($confirmedGuard);
$givenPermissionsHandler->usePeople($confirmedUsers, $confirmedInvitations);
$emailDomainPolicy->useSeats($seatService);
// WHIT-1129 (SDK 1.108): packs set a workspace up through core's own routes,
// as the person acting there, limited to WorkspaceSetup::ROUTES.
$hostWorkspaceSetup = new \Whity\Core\Plugin\Workspace\HostWorkspaceSetup($router, $roleChecker);
\Whity\register_service(\Whity\Sdk\Setup\WorkspaceSetup::class, $hostWorkspaceSetup); // @phpstan-ignore-line
// WHIT-1194 (SDK 1.116): workspace templates, applied as the person choosing
// one, through the same gates plus the template-only routes (roles,
// documents, removing examples).
$templateRuns = new \Whity\Core\Workspace\Templates\TemplateRuns($db->getPdo());
$workspaceTemplatesHandler = new \Whity\Api\WorkspaceTemplatesApiHandler(
    new \Whity\Core\Workspace\Templates\TemplateCatalogue($pluginLoader),
    $templateRuns,
    // WHIT-1409 (SDK 1.169): the preview asks the same gates for each write it only records.
    static function () use ($hostWorkspaceSetup, $templateRuns, $roleChecker): \Whity\Core\Workspace\Templates\TemplateApplier {
        $templateSetup = $hostWorkspaceSetup->forTemplates();

        return new \Whity\Core\Workspace\Templates\TemplateApplier(
            $templateSetup,
            $templateRuns,
            static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
                && \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, str_ends_with($permission, ':read')),
            null,
            static fn (string $method, string $path): bool => $templateSetup->permits($method, $path),
        );
    },
    $codePluginActivation,
    $auditLogger,
    static fn (): string => $serverLabels->languageCode(),
    static fn (): \Whity\Core\Workspace\Templates\TemplateSetup => new \Whity\Core\Workspace\Templates\TemplateSetup(
        $hostWorkspaceSetup,
        // WHIT-1198: the business step opens with the workspace's own name.
        static function () use ($db): ?string {
            $tenantId = \Whity\Core\Tenant\TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return null;
            }
            $stmt = $db->getPdo()->prepare('SELECT name FROM tenants WHERE id = ?');
            $stmt->execute([$tenantId]);
            $name = $stmt->fetchColumn();

            return is_string($name) ? $name : null;
        },
    ),
    // WHIT-1433 / #2656: choosing a template whose plugin is off here turns it on,
    // subject to both RBAC and the active MCP caller scope.
    static fn (int $profileId, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE, $tenantId)
        && \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE, false),
);
$workspaceCodePluginsHandler->useTemplateOnboardings(static fn (int $tenantId): array => $workspaceTemplatesHandler->onboardings($tenantId));
$workspaceTemplatesHandler->useDisplayNames(static fn (): array => $pluginLoader->getDisplayNames());
// WHIT-1535: the guide's booking steps say when no bot check keeps the booking page shut.
$workspaceTemplatesHandler->useBookingPageReady(static fn (): bool => $publicFormBotCheck->isReady());
// SDK 1.131 (WHIT-1225): a template's theme is offered only when the workspace has it.
$workspaceTemplatesHandler->useThemes(static fn (int $tenantId, string $id): ?array => (new \Whity\Core\Theme\ThemeLibrary(
    new \Whity\Core\Theme\ThemeRepository($db->getPdo()),
    static fn (): array => $pluginLoader->getPluginThemes(),
))->find($tenantId, $id));
$workspaceTemplatesHandler->useTrialStarter(static fn (int $tenantId, ?int $profileId, string $plugin, ?int $days): \Whity\Core\Response => $workspaceCodePluginsHandler->startTrialFor($tenantId, $profileId, $plugin, $days));
$router->register('GET', '/api/workspace/templates', [$workspaceTemplatesHandler, 'list'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/apply', [$workspaceTemplatesHandler, 'apply'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
// WHIT-1409 (SDK 1.169): what applying would do, changing nothing.
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/preview', [$workspaceTemplatesHandler, 'preview'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
// WHIT-1413 (SDK 1.170): "Use the template's version" of one item (WT.2, WT.3).
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/items/{part:services|roles|forms|documents|pipelines}/{item:[a-z][a-z0-9-]*}/adopt', [$workspaceTemplatesHandler, 'adoptItem'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('DELETE', '/api/workspace/templates/examples', [$workspaceTemplatesHandler, 'removeExamples'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
// WHIT-1195: a chosen template's guided setup, as the caller.
$router->register('GET', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/status', [$workspaceTemplatesHandler, 'setupStatus'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('GET', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/current/{kind:business|hours|booking}', [$workspaceTemplatesHandler, 'setupCurrent'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('GET', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/services', [$workspaceTemplatesHandler, 'setupServices'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/offer/close', [$workspaceTemplatesHandler, 'closeOffer'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/offer/trial', [$workspaceTemplatesHandler, 'startOfferTrial'], null, null, \Whity\Core\RBAC\CorePermissions::PLUGINS_ENABLE);
$router->register('POST', '/api/workspace/templates/{key:[a-z][a-z0-9-]*}/setup/{kind:business|hours|services|team|booking}', [$workspaceTemplatesHandler, 'setupSave'], null, null, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE);
// EM.1: workspace emails carry the workspace's brand, and white-label by plan.
$brandedEmailSender->useBranding(new \Whity\Core\Branding\BrandingService($settingsService, entitlements: $entitlementService));
// WHIT-1536: emails of a workspace with no site name of its own carry its name, not "Whity".
$brandedEmailSender->useWorkspaceNames(new \Whity\Core\Document\Print\WorkspaceName($db->getPdo()));
$tenantEntitlementsHandler = new \Whity\Api\TenantEntitlementsApiHandler(
    $db->getPdo(),
    $entitlementService,
    $roleChecker
);
// 13a-quater. The FEATURE catalogue (#feature-flags): which major subsystems
// this build has, and whether each is available to the CALLER'S tenant.
//
// Keeps no state. Every answer is composed from the settings switch the
// subsystem itself reads and, where one is declared, the tenant's entitlement —
// so a flag can never disagree with the thing it describes. Built after
// $entitlementService above because it needs it, and PHP does not hoist.
$featureService = new \Whity\Core\Feature\FeatureService($settingsService, $entitlementService);
$featuresHandler = new \Whity\Api\FeaturesApiHandler($featureService);
$router->register('GET', '/api/features', [$featuresHandler, 'list'], null, null, CorePermissions::SETTINGS_READ);

$router->register('GET',   '/api/tenants/{id:\d+}/entitlements', [$tenantEntitlementsHandler, 'get'],   null, null, CorePermissions::ENTITLEMENTS_MANAGE);
$router->register('PATCH', '/api/tenants/{id:\d+}/entitlements', [$tenantEntitlementsHandler, 'patch'], null, null, CorePermissions::ENTITLEMENTS_MANAGE);

// 13a-ter. Per-tenant storage backend self-service (WC-storage): a tenant admin
// configures its OWN object-storage backend. Tenant-scoped via TenantContext and
// gated on storage:manage (RbacMiddleware); a WRITE additionally requires the
// storage.custom_backend entitlement (enforced in the handler), so the plan gate
// applies. The secret is encrypted at rest and never returned.
$tenantStorageConfigHandler = new \Whity\Api\TenantStorageConfigApiHandler(
    $db->getPdo(),
    $secretStore,
    $entitlementService
);
$router->register('GET',    '/api/storage-config', [$tenantStorageConfigHandler, 'get'],    null, null, CorePermissions::STORAGE_MANAGE);
$router->register('PUT',    '/api/storage-config', [$tenantStorageConfigHandler, 'put'],    null, null, CorePermissions::STORAGE_MANAGE);
$router->register('DELETE', '/api/storage-config', [$tenantStorageConfigHandler, 'delete'], null, null, CorePermissions::STORAGE_MANAGE);
$router->register('DELETE', '/api/storage-config/earlier/{id:\d+}', [$tenantStorageConfigHandler, 'forgetEarlier'], null, null, CorePermissions::STORAGE_MANAGE);

// 13a-quinquies. Admin-enforced 2FA policy CRUD + status (WC-525 PR-3).
// Tenant-scoped via TenantContext and gated on security:manage. Reuses the
// SAME $twoFactorPolicyResolver instance AuthHandler's login-time enforcement
// consults (built above), so status() reports the exact deadlines login
// would actually apply.
$twoFactorPoliciesHandler = new \Whity\Api\TwoFactorPoliciesApiHandler(
    $db->getPdo(),
    $twoFactorPolicyResolver,
    $auditLogger,
    $hookManager
);
$router->register('GET',    '/api/2fa-policies',        [$twoFactorPoliciesHandler, 'list'],   null, null, CorePermissions::SECURITY_MANAGE);
$router->register('POST',   '/api/2fa-policies',        [$twoFactorPoliciesHandler, 'create'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('GET',    '/api/2fa-policies/status', [$twoFactorPoliciesHandler, 'status'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('POST',   '/api/2fa-policies/remind', [$twoFactorPoliciesHandler, 'remind'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('PATCH',  '/api/2fa-policies/{id:\d+}', [$twoFactorPoliciesHandler, 'update'], null, null, CorePermissions::SECURITY_MANAGE);
$router->register('DELETE', '/api/2fa-policies/{id:\d+}', [$twoFactorPoliciesHandler, 'delete'], null, null, CorePermissions::SECURITY_MANAGE);

// 13a-quater. Operator subscription-plan admin API (WC-plans, ADR 0010): catalog
// CRUD of plans + their entitlement bundles, and applying a plan to a target
// tenant (which materialises the bundle into that tenant's entitlements). Gated
// on plans:manage (RbacMiddleware) AND — enforced in the handler — the system
// tenant (id 0), so a regular tenant admin can never touch the catalog or another
// tenant's plan.
$planService = new \Whity\Core\Plan\PlanService(
    new \Whity\Core\Plan\PlanRepository($db->getPdo()),
    $entitlementService,
    $db->getPdo(),
    // Where a tier MOVE is recorded. `tenant_plan` holds only current state, so
    // moving a workspace overwrites which tier it was on — and moving people
    // rather than deleting a tier exists precisely so that is not lost. Without
    // this the move is refused rather than performed unrecorded.
    $auditLogger
);
$plansHandler = new \Whity\Api\PlansApiHandler($planService, $roleChecker, $db->getPdo());
$router->register('GET',    '/api/plans',                       [$plansHandler, 'list'],            null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/plans',                       [$plansHandler, 'create'],          null, null, CorePermissions::PLANS_MANAGE);
// BEFORE the {id} route, because a word is not a digit but the catalogue is the
// more specific path and reading it that way costs nothing. Registered here so
// whoever prices a tier can discover WHAT can be priced without first naming a
// tenant.
$router->register('GET',    '/api/plans/entitlement-catalogue',  [$plansHandler, 'entitlementCatalogue'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('GET',    '/api/plans/{id:\d+}',              [$plansHandler, 'show'],            null, null, CorePermissions::PLANS_MANAGE);
$router->register('PATCH',  '/api/plans/{id:\d+}',              [$plansHandler, 'update'],          null, null, CorePermissions::PLANS_MANAGE);
$router->register('DELETE', '/api/plans/{id:\d+}',              [$plansHandler, 'destroy'],         null, null, CorePermissions::PLANS_MANAGE);
// What still points at a tier, and the remedy when it cannot be deleted. A
// tier with live subscribers or paid invoices is RETIRED, never removed:
// `tenant_plan.plan_id` and `invoices.plan_id` are both ON DELETE SET NULL, so
// deleting one silently detaches its customers and blanks it out of invoices
// that have already been paid.
$router->register('GET',    '/api/plans/{id:\d+}/usage',        [$plansHandler, 'usage'],           null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/plans/{id:\d+}/move-subscribers', [$plansHandler, 'moveSubscribers'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('PUT',    '/api/plans/{id:\d+}/entitlements', [$plansHandler, 'setEntitlements'], null, null, CorePermissions::PLANS_MANAGE);

// What each plan COSTS. Same gate as the catalogue above — `plans:manage` AND
// the system tenant — because a price is a platform-wide commercial fact, and a
// tenant admin holding the permission through the global admin role would
// otherwise be able to reprice the product for everybody.
//
// DELETE retires rather than destroys: the row is what a past charge was made
// against, and the partial unique index frees its slot the moment it stops being
// active.
$planPricesHandler = new \Whity\Api\PlanPricesApiHandler(
    new \Whity\Core\Plan\PlanPriceRepository($db->getPdo()),
    new \Whity\Core\Plan\PlanRepository($db->getPdo()),
    $roleChecker
);
$router->register('GET',    '/api/plans/{id:\d+}/prices',                  [$planPricesHandler, 'list'],   null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/plans/{id:\d+}/prices',                  [$planPricesHandler, 'create'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('DELETE', '/api/plans/{id:\d+}/prices/{priceId:\d+}',    [$planPricesHandler, 'retire'], null, null, CorePermissions::PLANS_MANAGE);

// #billing — the payment rails this instance offers.
//
// WHITY NO LONGER PROCESSES PAYMENTS ITSELF. The CliQ rail that used to be
// registered here was removed: taking money against a bank moved to a separate
// payment service, and a second implementation inside the application would be
// a second place for money to go wrong.
//
// WHAT REMAINS IS THE SEAM, and it is the point of the exercise. Whity records
// what it is owed and what has been paid; a "rail" is simply whatever tells it
// money arrived. The payment service will register here as one more adapter,
// and nothing downstream of this line — the ledger, reconciliation, dunning,
// the invoice lifecycle — needs to know which rail it was.
//
// A RAIL THAT IS OFF IS NOT REGISTERED AT ALL. The registry's `available()`
// already filters unconfigured ones, but not registering a rail an operator
// has switched off means its webhook route answers 404 rather than accepting
// callbacks for a rail nobody is using.
$paymentProviders = new \Whity\Core\Payment\PaymentProviderRegistry();
$globalPaymentSettings = $settingsService->getGlobal();

// The fake rail, for a deployment exercising the lifecycle without any real
// one. OFF by default and global-only: a tenant able to switch on a rail that
// settles its own invoices for free is the sharpest possible privilege
// escalation. It is also the only rail left until the payment service adapter
// lands, so an instance with this off currently offers none — which is correct
// rather than broken.
if (($globalPaymentSettings[\Whity\Core\Settings\SettingsRegistry::PAYMENTS_MOCK_ENABLED] ?? 'false') === 'true') {
    $paymentProviders->register(new \Whity\Core\Payment\MockPaymentProvider(
        \Whity\Core\Payment\PaymentSecrets::read(
            $globalSettingsRepository,
            $secretStore,
            \Whity\Core\Payment\PaymentSecrets::MOCK_SECRET_KEY,
            $logger
        )
    ));
}

// The card rail is ALWAYS registered and never configured — see
// CardPaymentProviderAdapter. Registering it keeps the extension point visible
// (and its refusal testable) without ever offering it to a customer, because
// `available()` filters on isConfigured(). It outlived the CliQ removal on
// purpose: it is a seam, not an implementation.
$paymentProviders->register(new \Whity\Core\Payment\CardPaymentProviderAdapter());

$invoiceRepository = new \Whity\Core\Billing\InvoiceRepository($db->getPdo());

$paymentLedger = new \Whity\Core\Payment\PaymentLedger($db->getPdo());
$paymentReconciler = new \Whity\Core\Billing\PaymentReconciler(
    $invoiceRepository,
    $paymentLedger,
    $db->getPdo()
);
$dunningService = new \Whity\Core\Billing\DunningService(
    $invoiceRepository,
    $paymentLedger,
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    )
);

// The tenant's own billing. Not the operator's: these are ordinary
// tenant-scoped permissions, and a tenant sees only its own invoices.
$billingHandler = new \Whity\Api\BillingApiHandler(
    $invoiceRepository,
    $paymentLedger,
    $paymentReconciler,
    $paymentProviders,
    $roleChecker
);
$router->register('GET',  '/api/billing/invoices',              [$billingHandler, 'invoices'], null, null, CorePermissions::BILLING_VIEW);
$router->register('GET',  '/api/billing/invoices/{id:\d+}',     [$billingHandler, 'invoice'],  null, null, CorePermissions::BILLING_VIEW);
$router->register('GET',  '/api/billing/methods',               [$billingHandler, 'methods'],  null, null, CorePermissions::BILLING_VIEW);
$router->register('POST', '/api/billing/invoices/{id:\d+}/pay', [$billingHandler, 'pay'],      null, null, CorePermissions::BILLING_PAY);

// ── per-device licensing ────────────────────────────────────────────────────
//
// Three capabilities, because they are three jobs: reading what is billable,
// SELLING (minting a code), and provisioning or destroying stock. See
// migration 147 for why they anchor on the capabilities they do.
// THE TIER'S DEVICE CAP, shared by both paths that put a unit into service.
// Passed to the activation service AND the handler because they are reached by
// different callers — an operator importing serials, and a customer redeeming a
// code with no session at all — and a cap enforced in one and not the other is
// not a cap.
$deviceAllowance = new \Whity\Core\Licensing\DeviceAllowance(
    $entitlementService,
    new \Whity\Core\Billing\LicensedDeviceCount($db->getPdo(), $settingsService)
);

$licensingHandler = new \Whity\Api\LicensingApiHandler(
    $db->getPdo(),
    new \Whity\Core\Licensing\ActivationService($db->getPdo(), null, $deviceAllowance),
    $roleChecker,
    null,
    $deviceAllowance,
    new DatabaseSharedStore($db->getPdo())
);
$router->register('GET',  '/api/licensing/devices',                 [$licensingHandler, 'devices'],    null, null, CorePermissions::LICENSING_VIEW);
$router->register('POST', '/api/licensing/devices',                 [$licensingHandler, 'provision'],  null, null, CorePermissions::LICENSING_MANAGE);
$router->register('POST', '/api/licensing/codes',                   [$licensingHandler, 'issueCode'],  null, null, CorePermissions::LICENSING_ISSUE);
$router->register('POST', '/api/licensing/codes/{id:\d+}/revoke',   [$licensingHandler, 'revokeCode'], null, null, CorePermissions::LICENSING_MANAGE);

// PUBLIC AND UNAUTHENTICATED, necessarily: the person redeeming may be an end
// user or a student with no account at all. They are authorised by POSSESSION
// of the code, which carries 50 bits of entropy and check characters, and every
// fact used to resolve the activation comes from the code rather than from the
// caller.
//
// REGISTERING THIS IS TWO EDITS. The line below is one; the other is the
// pattern in EnforceTenantIsolation::PUBLIC_ROUTE_PATTERNS. Without the second,
// the middleware refuses the request before routing happens and the endpoint
// 401s while looking correctly registered — which this project has shipped once
// already (#1214).
$router->register('POST', '/api/public/licensing/redeem', [$licensingHandler, 'redeem'], null);

// UNAUTHENTICATED, NECESSARILY: a bank cannot hold a session. What makes it
// safe is that verification happens inside translateWebhook() before anything
// is parsed, and there is no way to obtain events from a payload without it.
$paymentWebhookHandler = new \Whity\Api\PaymentWebhookApiHandler(
    $paymentProviders,
    $paymentReconciler,
    $dunningService,
    $logger
);
$router->register('POST', '/api/payments/webhook/{provider}', [$paymentWebhookHandler, 'receive'], null);

// ── The external billing service ────────────────────────────────────────────
//
// whity-core does not take money. A separate service does, and knows nothing
// about tenants, features or permissions — only an opaque id we hand it. The
// relationship is two questions: where to send a tenant to pay, and whether a
// tenant may use paid features.
//
// CREDENTIALS COME FROM THE ENVIRONMENT, never from settings: settings live in
// the database, are readable through an API by anyone holding the right
// permission, and are dumped into every backup. A signing secret that can be
// read is a signing secret that can be used.
//
// An unconfigured deployment gets NullBillingPortal rather than a broken one —
// self-hosted installations bill nobody, and that is a supported state, not a
// misconfiguration. See NullBillingPortal for why that walls nobody.
$payWebhookSecret = (string) ($_ENV['PAY_WEBHOOK_SECRET'] ?? getenv('PAY_WEBHOOK_SECRET') ?: '');

// A payment-provider PLUGIN (SDK 1.75, WHIT-1010) can sell subscriptions too.
// Plugins load long after this point, so the slot is created empty here,
// handed to the PluginLoader below, and read at call time. The hosted service in
// the environment still wins when it is configured.
$pluginBillingPortals = new \Whity\Core\Billing\External\PluginBillingPortals();
\Whity\register_service(\Whity\Core\Billing\External\PluginBillingPortals::class, $pluginBillingPortals);
$billingPortal = new \Whity\Core\Billing\External\ResolvingBillingPortal(
    \Whity\Core\Billing\External\BillingPortalFactory::fromEnvironment(),
    $pluginBillingPortals,
);

$billingAccessRecorder = new \Whity\Core\Billing\External\AccessRecorder(
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    ),
    new \Whity\Core\Plan\PlanRepository($db->getPdo()),
    $logger
);

// Any plugin may ask the host to re-read one workspace's access through the
// active portal (SDK 1.86, WHIT-1013): only a subject goes in, never a state,
// throttled per subject and audited, the same path as a verified notification.
$billingAccessRefresh = new \Whity\Core\Billing\External\HostAccessRefresh(
    $billingPortal,
    $billingAccessRecorder,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $logger,
);
\Whity\register_service(\Whity\Sdk\Billing\AccessRefresh::class, $billingAccessRefresh);

$externalBillingHandler = new \Whity\Api\ExternalBillingApiHandler(
    $billingPortal,
    $billingAccessRecorder,
    new \Whity\Core\Billing\External\EventLedger(new DatabaseSharedStore($db->getPdo())),
    new \Whity\Core\Billing\External\WebhookVerifier(
        $payWebhookSecret,
        max(1, (int) ($_ENV['PAY_WEBHOOK_TOLERANCE_SECONDS']
            ?? getenv('PAY_WEBHOOK_TOLERANCE_SECONDS')
            ?: \Whity\Core\Billing\External\WebhookVerifier::DEFAULT_TOLERANCE_SECONDS)),
    ),
    $settingsService,
    $roleChecker,
    $db->getPdo(),
    // The payer returns to a frontend page (/billing, /billing/return).
    $frontendUrls->base(),
    $logger,
    $auditLogger
);
// WHIT-1152 (SDK 1.110): plugins sold per seat. Checkout buys the count the
// workspace set; when the count changes, the subscription's quantity follows.
$pluginSeats = new \Whity\Core\Plugin\Workspace\PluginSeats(
    static fn (int $tenantId): array => $settingsService->effective($tenantId),
    static fn (): array => $pluginLoader->getPaidAccess(),
    $db->getPdo(),
    $billingPortal,
    $logger,
);
$externalBillingHandler->usePluginSeats($pluginSeats);
// WHIT-1153: cash payments the operator records cover a workspace's paid plugin
// like a subscription, and show in its billing history.
$cashPayments = new \Whity\Core\Billing\Cash\CashPayments($db->getPdo());
$codePluginActivation->useCashCover(static fn (int $tenantId, string $product): ?array => $cashPayments->coverOf($tenantId, $product));
$externalBillingHandler->useCashPayments($cashPayments);
// WHIT-1207: a further workspace's trial, for the payment step after creating
// it, the banner across the app and checkouts that keep the trial free.
$workspaceTrial = new \Whity\Core\Billing\WorkspaceTrial(
    $db->getPdo(),
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    ),
    $settingsService,
);
$externalBillingHandler->useWorkspaceTrial($workspaceTrial);
// 2026-11-22: an expired or canceled workspace is paused; members who can't pay
// are told so and who its owners are, instead of meeting a 402.
$workspacePause = new \Whity\Core\Billing\WorkspacePause(
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    ),
    new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo()),
);
$externalBillingHandler->useWorkspacePause($workspacePause);
$cashPaymentsHandler = new \Whity\Api\CashPaymentsApiHandler($cashPayments, $auditLogger);
$router->register('GET', '/api/billing/cash-payments', [$cashPaymentsHandler, 'list'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST', '/api/billing/cash-payments', [$cashPaymentsHandler, 'record'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST', '/api/billing/cash-payments/{id:\d+}/void', [$cashPaymentsHandler, 'void'], null, null, CorePermissions::PLANS_MANAGE);
$workspaceCodePluginsHandler->useSeats($pluginSeats);
$hookManager->listen(\Whity\Sdk\Hooks\Events::PLUGIN_SETTINGS_CHANGED, static function (array $data) use ($pluginSeats): array {
    $pluginSeats->onSettingChanged($data);

    return $data;
});

$router->register('POST', '/api/billing/checkout', [$externalBillingHandler, 'checkout'], null, null, CorePermissions::BILLING_PAY);
$router->register('GET',  '/api/billing/return',   [$externalBillingHandler, 'returnFrom'], null, null, CorePermissions::BILLING_VIEW);
// What this tenant can buy. Separate from the operator's plan catalogue above,
// which is gated on plans:manage — a permission a paying customer never holds,
// which left checkout naming a plan_key the tenant had no way to discover.
$router->register('GET',  '/api/billing/plans',    [$externalBillingHandler, 'plans'],      null, null, CorePermissions::BILLING_VIEW);
// What this tenant has PAID. A tenant billed externally has no local invoice —
// the local run stands down so nobody is charged twice — so without this the
// billing screen showed an empty table to somebody who had just paid.
$router->register('GET',  '/api/billing/receipts', [$externalBillingHandler, 'receipts'], null, null, CorePermissions::BILLING_VIEW);
// WHIT-1207: the plan's trial and how to pay, for every member (the banner tells
// those who can't pay to ask an owner).
$router->register('GET',  '/api/billing/trial',    [$externalBillingHandler, 'trial']);
// 2026-11-22: whether the workspace is paused (expired or canceled) and who its
// owners are, for every member: those who can't pay see a plain paused page.
$router->register('GET',  '/api/billing/pause',    [$externalBillingHandler, 'pause']);

// WHIT-1040: the plan limits the business model sells, and where a workspace
// stands against them. Every one of them warns and none refuses: customers are
// counted from the events that serve them, agent work is metered as usage past
// its allowance, and the workspace's admins read the result on Billing.
$customerUsage = new \Whity\Core\Usage\CustomerUsage($db->getPdo(), $entitlementService, $settingsService);
$customerUsage->subscribe($hookManager);
// Section 33 §5 (BM.17): the durable usage ledger every meter writes to, per
// workspace and month, that a bill is made from.
$planLimitMeters = new \Whity\Core\Entitlement\MeterService(
    new DatabaseSharedStore($db->getPdo()),
    $entitlementService,
    $settingsService
);
// EM.1 `plan-limit`: the people who can choose a plan hear when the workspace
// comes close to a limit, or passes it on an instance that warns.
$planLimitMailer = new \Whity\Core\Mail\PlanLimitMailer(
    $brandedEmailSender,
    new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker),
    $settingsService,
    $frontendUrls->base() . '/billing',
    static function (int $tenantId) use ($db): string {
        $stmt = $db->getPdo()->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && $name !== '' ? $name : 'your workspace';
    },
);
$planLimitThreshold = \Closure::fromCallable([$planLimitMailer, 'crossed']);
$planLimitMeters->onThreshold(static function (int $t, string $k, int $u, int $l, string $st, string $r) use ($planLimitThreshold): void {
    $planLimitThreshold($t, $k, $u, $l, $st, $r);
});
$planLimitsHandler = new \Whity\Api\PlanLimitsApiHandler(
    new \Whity\Core\Usage\PlanLimitsReport(
        $db->getPdo(),
        $entitlementService,
        new \Whity\Core\Seat\SeatService($db->getPdo(), $entitlementService, $settingsService),
        $customerUsage,
        $planLimitMeters,
        $usageLedger,
    ),
    $roleChecker
);
$router->register('GET',  '/api/billing/limits',   [$planLimitsHandler, 'show'],      null, null, CorePermissions::BILLING_VIEW);
// Section 33 §5: every usage meter, its base and whether it is near or past it.
$usageReport = new \Whity\Core\Usage\UsageReport(
    $usageLedger,
    new \Whity\Core\Usage\UsageSnapshots(
        $db->getPdo(),
        $usageLedger,
        new \Whity\Core\Seat\SeatService($db->getPdo(), $entitlementService, $settingsService),
        $customerUsage,
    ),
    $entitlementService,
);
$router->register('GET',  '/api/usage',            [new \Whity\Api\UsageApiHandler($usageReport, $roleChecker), 'show'], null, null, CorePermissions::BILLING_VIEW);
// SDK 1.133: a plugin reads its workspace's meters, read-only.
\Whity\register_service(\Whity\Sdk\Usage\Usage::class, new \Whity\Core\Usage\HostUsage($usageReport));
// More seats, or fewer. The only change the billing service supports in place:
// a PLAN swap would mean cancelling and buying again, which either double-charges
// or leaves a gap, so it is refused rather than faked.
$router->register('POST', '/api/billing/quantity', [$externalBillingHandler, 'changeQuantity'], null, null, CorePermissions::BILLING_PAY);
// A tier change moves the subscription we hold; a second checkout would open another.
$router->register('POST', '/api/billing/change-plan', [$externalBillingHandler, 'changePlan'], null, null, CorePermissions::BILLING_PAY);

// UNAUTHENTICATED, NECESSARILY: the sender is a server and holds no session.
// Registering it here is only half the job — EnforceTenantIsolation must also
// list the path, or this 401s before it is ever routed. See the entry there.
$router->register('POST', '/api/billing/webhook', [$externalBillingHandler, 'webhook'], null);
// The same, from a payment provider through the billing plugin (WHIT-1010). Also
// unauthenticated and also listed in EnforceTenantIsolation; the plugin verifies
// the provider's signature over the raw bytes, and the payload is never a write path.
$router->register('POST', '/api/billing/provider-webhook', [$externalBillingHandler, 'providerWebhook'], null);
// The provider's self-service page (card, invoices, cancelling), for this tenant only.
// A provider whose checkout runs on the seller's own page (Paddle) opens it here.
// Public like the provider webhook, and listed in EnforceTenantIsolation too.
$router->register('GET', '/api/billing/checkout-page', [$externalBillingHandler, 'checkoutPage'], null);
$router->register('POST', '/api/billing/portal', [$externalBillingHandler, 'customerPortal'], null, null, CorePermissions::BILLING_PAY);
// Refunds are the operator's: plans:manage in the system workspace, re-checked in the handler.
$router->register('POST', '/api/billing/refunds', [$externalBillingHandler, 'refund'], null, null, CorePermissions::PLANS_MANAGE);

// Early birds, offers and promo codes — one object, three ways of being found.
// A promotion carrying a `code` is typed by the customer; one without applies
// automatically to whoever qualifies, which is the only structural difference
// between them. Same gate as the catalogue: a tenant admin holding
// `plans:manage` through the global admin role could otherwise mint themselves
// a hundred-per-cent discount.
$promotionsHandler = new \Whity\Api\PromotionsApiHandler(
    new \Whity\Core\Promotion\PromotionRepository($db->getPdo()),
    $roleChecker
);
$router->register('GET',    '/api/promotions',            [$promotionsHandler, 'list'],   null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/promotions',            [$promotionsHandler, 'create'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('DELETE', '/api/promotions/{id:\d+}',   [$promotionsHandler, 'retire'], null, null, CorePermissions::PLANS_MANAGE);

// 13a-ter-bis. AFFILIATES (#affiliate). Who sends us customers, at what rate,
// for how long — and what they are owed.
//
// WITHOUT THIS THE WHOLE PROGRAMME IS UNREACHABLE. The codes, the attribution
// on signup, the commission ledger and the nightly accrual all exist and all
// depend on a row in `affiliates` that nothing else could create. A feature
// that looks complete and produces nothing.
//
// Same gate as the catalogue and promotions, and for a sharper reason: a rate
// here is an instruction to pay somebody real money out of the platform's own
// revenue, so a tenant admin holding `plans:manage` through the global admin
// role must not reach it — they could mint themselves a code and refer their
// own workspaces.
//
// There is no DELETE. Deactivating stops future earning; the row is kept
// because the commissions owed to somebody point at it.
$affiliatesHandler = new \Whity\Api\AffiliatesApiHandler(
    new \Whity\Core\Affiliate\AffiliateRepository($db->getPdo()),
    $roleChecker,
    // `$logger` rather than `$logger ?? null`: the parameter is a
    // LoggerInterface with a NullLogger default, so an explicit null is a
    // TypeError at BOOT — which 500s every request while lint and unit tests
    // stay green.
    new \Whity\Core\Affiliate\PayoutAssembler($db->getPdo(), $logger),
    $settingsService
);
$router->register('GET',   '/api/affiliates',          [$affiliatesHandler, 'list'],   null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',  '/api/affiliates',          [$affiliatesHandler, 'create'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('PATCH', '/api/affiliates/{id:\d+}', [$affiliatesHandler, 'update'], null, null, CorePermissions::PLANS_MANAGE);

// PAYOUTS — the other half, and the one that moves money.
//
// Assembling CLAIMS the commissions it covers, so what is "owed" and what is
// "being paid" can never overlap and a balance cannot be paid twice. Nothing
// here transfers anything: it produces a net figure for a person to pay, and
// they come back and record the bank reference afterwards.
//
// The settle/discard routes are keyed on the PAYOUT id rather than nested under
// the affiliate, because a payout id is already unique and nesting would invite
// a caller to pass a mismatched pair — which the handler would then have to
// refuse for reasons nobody would find obvious.
$router->register('GET',    '/api/affiliates/{id:\d+}/payouts', [$affiliatesHandler, 'payouts'],        null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/affiliates/{id:\d+}/payouts', [$affiliatesHandler, 'assemblePayout'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('PATCH',  '/api/affiliate-payouts/{id:\d+}',  [$affiliatesHandler, 'settlePayout'],   null, null, CorePermissions::PLANS_MANAGE);
$router->register('DELETE', '/api/affiliate-payouts/{id:\d+}',  [$affiliatesHandler, 'discardPayout'],  null, null, CorePermissions::PLANS_MANAGE);
$router->register('POST',   '/api/tenants/{id:\d+}/plan',       [$plansHandler, 'applyToTenant'],   null, null, CorePermissions::PLANS_MANAGE);
$router->register('GET',    '/api/tenants/{id:\d+}/plan',       [$plansHandler, 'getTenantPlan'],   null, null, CorePermissions::PLANS_MANAGE);
// Add-on packs beside the tier (WHIT-1040): they stack onto its limits.
$router->register('GET',    '/api/tenants/{id:\d+}/addons',     [$plansHandler, 'listTenantAddons'], null, null, CorePermissions::PLANS_MANAGE);
$router->register('PUT',    '/api/tenants/{id:\d+}/addons',     [$plansHandler, 'setTenantAddon'],   null, null, CorePermissions::PLANS_MANAGE);

// 13a-quinquies. Subscription (billing-state) API (WC-billing). Operator routes
// (system-tenant gated) reflect an out-of-band payment into a tenant's state and
// apply a plan (materialising the tier's entitlements); the tenant-self GET is a
// read-only view, gated on settings:read and EXEMPT from the payment wall so a
// lapsed tenant can still see why it is blocked and reach billing.
$subscriptionHandler = new \Whity\Api\SubscriptionApiHandler(
    new \Whity\Core\Subscription\SubscriptionService(
        new \Whity\Core\Subscription\SubscriptionRepository($db->getPdo()),
        $settingsService
    ),
    $planService,
    $roleChecker,
    $db->getPdo()
);
$router->register('GET', '/api/tenants/{id:\d+}/subscription', [$subscriptionHandler, 'getForTenant'], null, null, CorePermissions::SUBSCRIPTIONS_MANAGE);
$router->register('PUT', '/api/tenants/{id:\d+}/subscription', [$subscriptionHandler, 'setForTenant'], null, null, CorePermissions::SUBSCRIPTIONS_MANAGE);
$router->register('POST', '/api/tenants/{id:\d+}/subscription/ended', [$subscriptionHandler, 'endedElsewhere'], null, null, CorePermissions::SUBSCRIPTIONS_MANAGE);
$router->register('GET', '/api/subscription',                  [$subscriptionHandler, 'getSelf'],      null, null, CorePermissions::SETTINGS_READ);

// 13a-storage. The platform STORAGE DRIVER, built once and shared.
//
// Selected from global instance settings (local by default; S3 when the operator
// sets storage.driver='s3' + the storage.s3.* config, secret from the
// STORAGE_S3_SECRET_KEY env). Wrapped in the per-tenant routing driver
// (WC-storage): a tenant that BOTH holds the storage.custom_backend entitlement
// AND has a tenant_storage_config row uses its own object-storage backend; every
// other tenant transparently uses the platform default. Routing keys off the
// tenant segment in the storage key (tenants/{id}/...), so it also works on the
// PUBLIC, context-less branding asset path.
//
// This USED to be constructed further down, immediately above the branding
// handler that was its only consumer. It moved up here (#947 item 1) because
// persisted documents are a second consumer and are registered above branding —
// PHP has no hoisting for these, so leaving it in place would have meant either
// a null driver at document-wiring time (a boot-time fatal on every request, not
// a test failure) or a SECOND driver built from the same settings, which is the
// split-backend hazard StorageDriverFactory's own docblock warns about. One
// driver, built before anything that needs it.
$storageRoot = getenv('STORAGE_ROOT') ?: (__DIR__ . '/../storage');
// #1622: a storage configuration that cannot be built (an endpoint with no
// scheme, s3 selected before the secret is in the environment) is logged at
// CRITICAL and falls back to local disk instead of killing every worker — so
// the settings API stays up to correct it.
$defaultStorageDriver = \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal($settingsService, $_ENV, $storageRoot, $logger);
$storageResolver = new \Whity\Storage\TenantStorageResolver(
    $defaultStorageDriver,
    new \Whity\Storage\TenantStorageConfigRepository($db->getPdo()),
    $entitlementService,
    $secretStore
);
$storageDriver = new \Whity\Storage\TenantRoutingStorageDriver($defaultStorageDriver, $storageResolver);

// The single access path for `resource_role_assignments` (migration 088).
// Built HERE, above its first consumer, because PHP does not hoist and three
// separate features downstream now read the same table: the designer's
// OU-reach resolver (below), the issued-document visibility policy, and the
// grants API. ONE instance, so the tenant-predicate guard has one query
// surface to police rather than one per consumer.
$resourceRoleAssignmentRepository = new \Whity\Core\RBAC\ResourceRoleAssignmentRepository(
    $db->getPdo(),
    $resourceTypeRegistry,
    $logger
);

// #1074: the narrowing half of record-level access for plugin resource types.
// \Whity\Sdk\Rbac\PermissionResolver only ever widens at a record, so "these
// records and not those" needs a second check ANDed with it. Built over the
// same $permissionResolver, so a reach can never contain a record that
// hasPermission() would refuse.
$resourceScope = new \Whity\Core\RBAC\GrantResourceScope(
    $permissionResolver,
    $resourceRoleAssignmentRepository,
    $resourceTypeRegistry,
    $permissionRegistry
);
\Whity\register_service(\Whity\Sdk\Rbac\ResourceScope::class, $resourceScope); // @phpstan-ignore-line

// 13a-sexies. Who may see a document template (DocumentAccessPolicy: scope +
// required_permission) and where it is filed. Tenant-scoped, RBAC-gated; the
// handlers ADDITIONALLY row-filter by scope + required_permission (server-side,
// so a caller only receives documents it may see) and gate sharing on
// documents:publish.
$documentAccessPolicy = new \Whity\Core\Document\DocumentAccessPolicy();
// The WHERE half of visibility (migration 117): which units a caller has
// standing at, so a dean's secretary and a department head's secretary holding
// the SAME documents:write see different template sets. REQUIRED rather than
// nullable — an unwired reach predicate answers 'yes' everywhere and
// republishes every placed row to the whole tenant, silently.
$ouReachResolver = new \Whity\Core\Ou\OuReachResolver($db->getPdo(), $resourceRoleAssignmentRepository);

// 13a-septies-bis. The block editor's documents (editor M2): templates, letters,
// reports, notes and wiki pages written in the new editor, their blocks stored
// as the WhityDocument contract's JSON. Same visibility as the designer rows
// above (DocumentAccessPolicy). Saving the draft is optimistic: PUT .../draft
// needs If-Match with the version it edited, and a stale one gets 409.
// The workspace's document themes (editor M4d, E.44, migration 170) and the
// resolver the editor and printing share, so the page view and the PDF agree.
$documentThemeRepository = new \Whity\Core\Document\Theme\DocumentThemeRepository($db->getPdo());
$documentThemeResolver = new \Whity\Core\Document\Theme\DocumentThemeResolver(
    $settingsService,
    $documentThemeRepository,
    // TH.11: a document starts from the app's theme. Built further down.
    static function () use (&$brandingService): \Whity\Core\Branding\BrandingService {
        return $brandingService;
    },
);
// Comments and suggestions on those documents (editor M5, migrations 183-185):
// served with GET /{id}, counted by the publish check (E.37), and routed below
// beside the notifications they send.
$documentSourceRepository = new \Whity\Core\Document\DocumentSourceRepository($db->getPdo());
$documentCollab = new \Whity\Core\Document\Collab\DocumentCollab(
    $db->getPdo(),
    $documentSourceRepository,
    new \Whity\Core\Document\Suggestion\DocumentSuggestionRepository($db->getPdo()),
    new \Whity\Core\Document\Comment\DocumentCommentRepository($db->getPdo()),
);
$documentSourcesHandler = new \Whity\Api\DocumentSourcesApiHandler(
    $documentSourceRepository,
    $documentAccessPolicy,
    $roleChecker,
    $ouReachResolver,
    // Images and files placed in the documents (editor M3, migration 161),
    // in the tenant's own storage.
    new \Whity\Core\Document\DocumentSourceFileStore($storageDriver, $db->getPdo()),
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    $documentThemeResolver,
    $documentCollab,
    new \Whity\Core\Document\DocumentPeople($db->getPdo()),
    // Editor M7: records which saved blocks each document uses on every save.
    new \Whity\Core\Document\SavedBlock\SavedBlockRepository($db->getPdo()),
);
$router->register('GET',    '/api/document-sources',                [$documentSourcesHandler, 'list'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-sources',                [$documentSourcesHandler, 'create'],    null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('GET',    '/api/document-sources/{id:\d+}',       [$documentSourcesHandler, 'show'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PUT',    '/api/document-sources/{id:\d+}/draft', [$documentSourcesHandler, 'saveDraft'], null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('DELETE', '/api/document-sources/{id:\d+}',       [$documentSourcesHandler, 'delete'],    null, null, CorePermissions::DOCUMENTS_WRITE);

// Document themes (editor M4d, E.44, DOCUMENT-THEMES.md 5): reads with
// documents:read, the workspace's own themes managed with documents:themes.
// A theme is addressed by its ref: whity.standard or tenant.<key>.
$documentThemesHandler = new \Whity\Api\DocumentThemesApiHandler($documentThemeRepository, $documentThemeResolver, $settingsService, $entitlementService);
// Each path is written out, not built from a variable: the OpenAPI catalogue
// tests read these registrations as literals and match them against
// CoreApiSchemas::documentThemeRoutes().
$router->register('GET',    '/api/document-themes',                      [$documentThemesHandler, 'list'],    null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',    '/api/document-themes/schema',               [$documentThemesHandler, 'schema'],  null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-themes/resolve',              [$documentThemesHandler, 'resolve'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-themes',                      [$documentThemesHandler, 'create'],  null, null, CorePermissions::DOCUMENTS_THEMES);
$router->register('GET',    '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}',         [$documentThemesHandler, 'show'],    null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PATCH',  '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}',         [$documentThemesHandler, 'update'],  null, null, CorePermissions::DOCUMENTS_THEMES);
$router->register('DELETE', '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}',         [$documentThemesHandler, 'delete'],  null, null, CorePermissions::DOCUMENTS_THEMES);
$router->register('GET',    '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}/usage',   [$documentThemesHandler, 'usage'],   null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}/archive', [$documentThemesHandler, 'archive'], null, null, CorePermissions::DOCUMENTS_THEMES);
$router->register('POST',   '/api/document-themes/{ref:[a-z0-9_]{1,40}\.[a-z0-9_]{1,40}}/restore', [$documentThemesHandler, 'restore'], null, null, CorePermissions::DOCUMENTS_THEMES);
// Template slots (WHIT-742): the named places plugins need a template, from
// each workspace's switched-on plugins (`documents.slots` in plugin.json).
// A workspace binds its published templates to them, and a plugin issues by
// slot (POST /api/documents with `slot`).
$templateSlotRegistry = new \Whity\Core\Document\Slots\TemplateSlotRegistry(
    static fn (int $tenantId): array => $tenantManifestHost->manifestsFor($tenantId)
);
\Whity\register_service(\Whity\Core\Document\Slots\TemplateSlotRegistry::class, $templateSlotRegistry);
// Blocks plugins add to the document editor (editor M7, E.17-E.20; SDK 1.103).
// Code plugins register theirs at load; a workspace's own plugins are read per
// request from their manifests. Verified comes from Whity's marks only.
$codePluginVerification = new \Whity\Core\Plugin\Trust\CodePluginVerification($db->getPdo(), $storeMarks);
$documentBlockRegistry = new \Whity\Core\Document\Blocks\DocumentBlockRegistry(
    static function (int $tenantId) use ($tenantManifestHost, $tenantPluginRepository, $pluginTrust): array {
        $versions = [];
        foreach ($tenantPluginRepository->plugins($tenantId) as $row) {
            $versions[$row['plugin']] = $row;
        }
        $out = [];
        foreach ($tenantManifestHost->manifestsFor($tenantId) as $manifest) {
            $blocks = $manifest->documentBlocks();
            if ($blocks === []) {
                continue;
            }
            $row = $versions[$manifest->name()] ?? null;
            $out[] = [
                'plugin' => $manifest->name(),
                'label' => $manifest->label(),
                'verified' => $row !== null && $pluginTrust->isVerified($row['plugin'], $row['version'], $row['hash']),
                'blocks' => $blocks,
            ];
        }

        return $out;
    },
    static function (int $tenantId) use ($tenantPluginRepository): array {
        $off = [];
        foreach ($tenantPluginRepository->plugins($tenantId) as $row) {
            if (!$row['enabled']) {
                $off[] = ['plugin' => $row['plugin'], 'label' => ['en' => $row['plugin'], 'ar' => $row['plugin']]];
            }
        }

        return $off;
    },
    static fn (string $plugin): bool => $codePluginVerification->isVerified($plugin),
);
\Whity\register_service(\Whity\Core\Document\Blocks\DocumentBlockRegistry::class, $documentBlockRegistry);
$documentBlocksHandler = new \Whity\Api\DocumentBlocksApiHandler($documentBlockRegistry, $roleChecker);
$router->register('GET',    '/api/document-blocks',                     [$documentBlocksHandler, 'list'], null, null, CorePermissions::DOCUMENTS_READ);
// A workspace's own plugins' agent presets are read per call, like its slots (WHIT-818).
$agentPresetRegistry->useManifests(static fn (int $tenantId): array => $tenantManifestHost->manifestsFor($tenantId));
// Template slots and the workspace's bindings (WHIT-742, DOCUMENT-AUTOMATION
// 3.2): listed with documents:read, bound with documents:publish.
$documentTemplateSlotsHandler = new \Whity\Api\DocumentTemplateSlotsApiHandler($templateSlotRegistry, $settingsService, $documentSourcesHandler);
$router->register('GET',    '/api/document-template-slots',             [$documentTemplateSlotsHandler, 'list'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PUT',    '/api/document-template-slots/{key:[A-Za-z][A-Za-z0-9_]{0,63}\.[a-z][a-z0-9_]{0,39}}', [$documentTemplateSlotsHandler, 'bind'], null, null, CorePermissions::DOCUMENTS_PUBLISH);
// The background-issuing allow-list (WHIT-742 slice 3): which plugins may issue
// documents from their jobs with no person.
$router->register('GET',    '/api/document-background-issuing',         [$documentTemplateSlotsHandler, 'backgroundList'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PUT',    '/api/document-background-issuing/{plugin:[A-Za-z][A-Za-z0-9_]{0,63}}', [$documentTemplateSlotsHandler, 'backgroundSet'], null, null, CorePermissions::DOCUMENTS_PUBLISH);
// Editor M4c (A31): who can see it, and "Use a copy". Sharing is checked again
// in the handler (documents:publish), as on create.
$router->register('PATCH',  '/api/document-sources/{id:\d+}',       [$documentSourcesHandler, 'updateAudience'], null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('POST',   '/api/document-sources/{id:\d+}/copy',  [$documentSourcesHandler, 'copy'],      null, null, CorePermissions::DOCUMENTS_WRITE);
// "Start from a template" (Edit before issuing): a personal letter from the published version.
$router->register('POST',   '/api/document-sources/{id:\d+}/drafts', [$documentSourcesHandler, 'drafts'],    null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('POST',   '/api/document-sources/{id:\d+}/files',  [$documentSourcesHandler, 'uploadFile'], null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('GET',    '/api/document-sources/{id:\d+}/files/{fileId:\d+}/content', [$documentSourcesHandler, 'fileContent'], null, null, CorePermissions::DOCUMENTS_READ);

// 13a-nonies. Server-side document/label render (ADR 0012 / WC-docdesigner
// Track 2): POST /api/document-templates/{id}/render calls out to the separate
// `whity_render` Docker service (headless Chromium + Puppeteer, opt-in `render`
// compose profile) over internal HTTP, streaming back a PDF. The handler checks
// the documents.render_enabled GLOBAL setting FIRST (default off — a heavyweight
// optional add-on) before ever attempting the call; batch limits are tenant-
// overridable settings, not hardcoded. RENDER_SERVICE_URL/RENDER_SHARED_SECRET
// are deployment config (like JWT_SECRET), not settings — an unset/short secret
// makes the client report itself unusable and every render 503s cleanly rather
// than calling out with no auth.
//
// The FLOWING render mode (#1072) and the SDK seam in front of it.
//
// The old fixed-canvas renderer printed one PDF page per designed template
// page (it went with the old designer, editor M4c). This one takes a content
// TREE with no positions and lets the renderer decide how many pages it becomes — which is the only way to produce the
// document class #1072 is about: a submission of well over a hundred pages
// carrying a contents list, a list of tables and a list of figures, each entry
// page-numbered. Those page numbers are a property of the laid-out result, so
// nothing that assembles a tree can know them.
//
// EXPOSED TO PLUGINS, for the reason recorded above the artifact store: the SDK
// had no rendering surface of any kind, so a plugin holding structured content
// either shipped JSON and asked someone to print a web page or built its own
// renderer. Registered under the SDK INTERFACE, so a plugin type-hints the
// contract and never a core class — which is also what lets the host swap what
// is behind it.
//
// The seam takes no tenant argument by design: SdkDocumentRenderer reads the
// tenant and actor from the host's own request-scoped context, so a plugin
// cannot render for a tenant other than the one whose request it is inside.
// The renderer is built HERE, beside the other document services it belongs
// with; the SEAM that exposes it to plugins is registered further down, after
// $documentQrService exists — a plugin-issued document carries the same
// verification code a person-issued one does, and PHP does not hoist.
$documentRenderClient = new \Whity\Core\Document\Render\RenderServiceClient(
    (string) ($_ENV['RENDER_SERVICE_URL'] ?? 'http://render:8130'),
    (string) ($_ENV['RENDER_SHARED_SECRET'] ?? ''),
    (int) ($_ENV['RENDER_TIMEOUT_SECONDS'] ?? 30)
);
$flowDocumentRenderer = new \Whity\Core\Document\Render\FlowDocumentRenderer(
    $settingsService,
    $documentRenderClient,
    // Whether the plan removes Whity's name from papers. Stateless; the shared one is made below.
    new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($db->getPdo()))
);

$documentRepository = new \Whity\Core\Document\DocumentRepository($db->getPdo());
$documentArtifactRepository = new \Whity\Core\Document\DocumentArtifactRepository($db->getPdo());
// The SAME per-tenant routing driver branding uses (built in 13a-storage above):
// an entitled tenant's documents land in its own bucket, everyone else's on the
// platform default, and there is exactly one storage story to keep correct.
$documentArtifactStore = new \Whity\Core\Document\DocumentArtifactStore($storageDriver);
// EXPOSED TO PLUGINS, and the reason is a defect visible in this repository
// own consumers. Storing a file is a platform concern: it has to honour the
// per-tenant routing above, the immutability rule the store enforces, and the
// content-type-at-write-time constraint that no read-time lookup can repair.
// None of that was reachable from a plugin, so a plugin needing to keep an
// uploaded file did the only thing left to it and shipped its OWN storage
// client, reading its own environment variables and bypassing per-tenant
// storage configuration entirely. That is not a plugin author mistake; it is
// what a missing seam produces. Registering these under their class names
// makes the platform's storage the path of least resistance again.
\Whity\register_service(\Whity\Core\Document\DocumentArtifactStore::class, $documentArtifactStore); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Document\DocumentArtifactRepository::class, $documentArtifactRepository); // @phpstan-ignore-line
\Whity\register_service(\Whity\Storage\StorageDriverInterface::class, $storageDriver); // @phpstan-ignore-line
$documentIssuer = new \Whity\Core\Document\DocumentIssuer(
    $db->getPdo(),
    $documentRepository,
    $documentArtifactRepository,
    $documentArtifactStore
);
// The meters the render endpoint spends. Built beside the handler rather than
// early with the other services because this is its only consumer, and a
// service with one caller reads better next to it.
$documentRenderMeters = new \Whity\Core\Entitlement\MeterService(
    new DatabaseSharedStore($db->getPdo()),
    $entitlementService,
    $settingsService
);
$documentRenderMeters->onThreshold(static function (int $t, string $k, int $u, int $l, string $st, string $r) use ($planLimitThreshold): void {
    $planLimitThreshold($t, $k, $u, $l, $st, $r);
});

// 13a-nonies-bis. ISSUED DOCUMENTS (#947 item 1) — the records a persisted
// render creates, and their immutable artifacts. Reads are gated on
// documents:read at the route and row-filtered by DocumentVisibilityPolicy on
// top (you raised it, or you hold documents:read:all); the re-render is gated on
// documents:render and APPENDS an artifact rather than replacing one, so an
// artifact URL handed out today still resolves to those bytes after a
// correction. Item 3 (routing) keys off documents.id; item 5 (the organizer,
// wired further down this step) derives its folders from these rows by QUERY
// rather than from a stored tree, which is why no folder table exists.
// Routing's four repositories, built before the handlers that read them. The
// recipient repository is shared by three consumers — the routing handler, the
// visibility policy and the inbox source — so it is built ONCE: three instances
// would be three query surfaces the tenant-predicate guard has to police
// separately, for no gain.
$routeRepository = new \Whity\Core\Document\Routing\RouteRepository($db->getPdo());
$routeStepRepository = new \Whity\Core\Document\Routing\RouteStepRepository($db->getPdo());
$routeEventRepository = new \Whity\Core\Document\Routing\RouteEventRepository($db->getPdo());
$routeRecipientRepository = new \Whity\Core\Document\Routing\RouteRecipientRepository($db->getPdo(), $routeSubjectRegistry);
// #1014 — the verdict edges. Shared by the engine (which reads one edge per
// decided act) and the handler (which lists a route's whole graph back to an
// editor), for the same reason the recipient repository is shared above.
$routeEdgeRepository = new \Whity\Core\Document\Routing\RouteEdgeRepository($db->getPdo());

// Resource-scoped role grants. Built HERE rather than inline at the grants
// handler further down (and now above the DESIGNER handlers too, because the
// OU-reach resolver they need is built from it), because #947 item 3's
// visibility disjunct needs it and
// PHP does not hoist: leaving it where it was would mean either a null at
// document-wiring time — a boot-time fatal on every request, not a test failure
// — or a second instance built from the same PDO, which is two query surfaces
// the tenant-predicate guard has to police separately for no gain. The same move
// migration 108's PR made with the storage driver, for the same reason.
// #947 item 3 widens document visibility with two disjuncts item 1 left a home
// for: a route reached you, or a role was granted to you on the document. Both
// collaborators are REQUIRED rather than nullable — an unwired policy would
// silently fall back to the interim rule and hide documents from exactly the
// people a route was built to reach, with nothing in any log to say why.
$documentVisibilityPolicy = new \Whity\Core\Document\DocumentVisibilityPolicy(
    $routeRecipientRepository,
    $resourceRoleAssignmentRepository
);

// The editor's live Record and Chart blocks (editor M3, E.16). Each answer is
// for the reader, checked by the provider: issued documents use the same
// visibility as the document library. Plugins register their own record types
// and chart sources on $documentEmbedRegistry.
$documentEmbedRegistry = new \Whity\Core\Document\Embed\DocumentEmbedRegistry();
$documentEmbedLabels = new \Whity\Core\Document\Embed\EmbedLabels($serverLabels, new \Whity\Core\i18n\WorkspaceCountry($settingsService));
$documentEmbedRegistry->addRecordProvider(new \Whity\Core\Document\Embed\IssuedDocumentRecordProvider($documentRepository, $documentVisibilityPolicy, $documentEmbedLabels));
$documentEmbedRegistry->addChartSource(new \Whity\Core\Document\Embed\IssuedDocumentsByMonthChartSource($documentRepository, $documentVisibilityPolicy, null, $documentEmbedLabels));
\Whity\register_service(\Whity\Core\Document\Embed\DocumentEmbedRegistry::class, $documentEmbedRegistry);
$documentEmbedsHandler = new \Whity\Api\DocumentEmbedsApiHandler($documentEmbedRegistry, $roleChecker);
$router->register('GET', '/api/document-embeds',                                        [$documentEmbedsHandler, 'catalogue'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET', '/api/document-embeds/records/{type:[a-z0-9._-]+}/{id:[A-Za-z0-9._-]+}', [$documentEmbedsHandler, 'record'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET', '/api/document-embeds/charts/{key:[a-z0-9._-]+}',               [$documentEmbedsHandler, 'chart'],     null, null, CorePermissions::DOCUMENTS_READ);

// Templates from the editor, from draft to paper (editor M4, E.9 to E.37).
// Merge fields come from one provider per record type: core's Company and
// Today for every template and issued documents as a record type; plugins
// register theirs on $documentFieldRegistry. Publishing copies the draft into
// document_source_versions; rendering fills the published version for one
// record, for the person asking, and prints it through Whity Render.
$documentFieldRegistry = new \Whity\Core\Document\Fields\DocumentFieldRegistry();
$documentFieldLabels = new \Whity\Core\Document\Fields\FieldLabels($serverLabels, new \Whity\Core\i18n\WorkspaceCountry($settingsService));
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\IssuedDocumentFieldProvider($documentRepository, $documentVisibilityPolicy, $documentFieldLabels));
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\CompanyFieldProvider($settingsService, $documentFieldLabels));
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\TodayFieldProvider($documentFieldLabels));
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\IssuedDocumentNumberFieldProvider($documentFieldLabels));
// WHIT-1016: values entered at route steps (`route.value.<key>`), filled by the final document stage.
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\RouteValueFieldProvider($db->getPdo(), $documentFieldLabels));
// WHIT-1018: who approved (`route.approvals.*.name`), a table row each, filled by the final document stage.
$documentFieldRegistry->add(new \Whity\Core\Document\Fields\RouteApprovalFieldProvider($db->getPdo(), $documentFieldLabels));
// WHIT-954: contacts as a record type, with the workspace's own fields (`{{contact.<key>}}`).
$documentFieldRegistry->add(new \Whity\Core\Contacts\ContactFieldProvider($db->getPdo(), $documentFieldLabels));
// IV.20: purchase orders, goods received notes and item labels print through the document themes.
foreach (\Whity\Core\Inventory\Print\InventoryPrintFields::all($db->getPdo(), $settingsService, $documentFieldLabels) as $inventoryFieldProvider) {
    $documentFieldRegistry->add($inventoryFieldProvider);
}
// WHIT-1341: quotes print through the document themes.
$documentFieldRegistry->add(new \Whity\Core\Sales\Print\QuoteFieldProvider($db->getPdo(), $settingsService, $documentFieldLabels));
$documentFieldRegistry->add(new \Whity\Core\Accounting\Print\InvoiceFieldProvider($db->getPdo(), $settingsService, $documentFieldLabels));
// WHIT-1480: so do proposals.
$documentFieldRegistry->add(new \Whity\Core\Proposals\Print\ProposalFieldProvider($db->getPdo(), static fn (): \Whity\Core\Proposals\Proposals => \Whity\app(\Whity\Core\Proposals\Proposals::class), $settingsService, $documentFieldLabels));
// WHIT-742: each workspace plugin's record types, in the workspaces where
// the plugin is published and on (`CakeOrders.order`), so a template can be
// written for them and a slot can be issued from them.
$documentFieldRegistry->addTenantSource(
    static fn (int $tenantId): array => \Whity\Core\Document\Fields\TenantRecordFieldProvider::forManifests(
        $tenantManifestHost->manifestsFor($tenantId),
        $tenantRecordRepository,
        $documentFieldLabels,
        static fn (): string => $languageRegistry->getCurrentLanguageCode(),
        static fn (int $tenant, int $profileId): ?string => $tenantRecordRepository->memberName($tenant, $profileId),
    )
);
// WHIT-921: each form's submissions as a record type (`form.<key>`), so a
// template can print a submission's answers: what a route's final document is.
$documentFieldRegistry->addTenantSource(
    static fn (int $tenantId): array => \Whity\Core\Form\FormSubmissionFieldProvider::forTenant($db->getPdo(), $tenantId, $documentFieldLabels)
);
\Whity\register_service(\Whity\Core\Document\Fields\DocumentFieldRegistry::class, $documentFieldRegistry);
// 13a-nonies-quinquies. QR VERIFICATION ON DOCUMENTS (#1036). A code printed on
// a document that anybody can scan to confirm it is genuine, and that a
// signed-in reader with reach can follow through to the record.
//
// THE CONSTRAINT THIS WIRING EXISTS UNDER: the token IDENTIFIES a document and
// must never AUTHORISE access to one. Note what is NOT passed to
// DocumentQrService — no RoleChecker, no DocumentVisibilityPolicy, no permission
// resolver of any kind. It has no collaborator that could answer an
// authorization question, which is the structural half of the guarantee; the
// other half is that the one route which turns a token into a record id
// (`/api/documents/by-verification/{token}`) runs the UNCHANGED visibility
// policy and answers 404 exactly as the id route does.
//
// The public base URL is the frontend's address ($frontendUrls: FRONTEND_URL,
// else APP_URL; DOCUMENT_VERIFY_URL overrides the page). An instance that has never been told its address
// cannot mint at all — DocumentQrService::isConfigured() is false, minting
// returns null, and the record panel reports `configured: false` — rather than
// encoding a relative path into a QR that nothing can follow.
$documentQrTokenRepository = new \Whity\Core\Document\Qr\DocumentQrTokenRepository($db->getPdo());
$documentQrScanRepository = new \Whity\Core\Document\Qr\DocumentQrScanRepository($db->getPdo());
$documentQrService = new \Whity\Core\Document\Qr\DocumentQrService(
    $db->getPdo(),
    $documentQrTokenRepository,
    $documentQrScanRepository,
    $frontendUrls->base(),
    $frontendUrls->link(\Whity\Core\Http\FrontendUrls::DOCUMENT_VERIFY)
);

// Editor M4c: documents are issued from editor templates. One printer and one
// issuer serve the editor's own render route, POST /api/documents and a
// correction, so a template prints the same way from all three, with the
// verification code (above) minted against the document's id.
// The tenant's logo for the printed letterhead (6.2, WHIT-734).
$letterheadLogo = new \Whity\Core\Document\Print\LetterheadLogo($settingsService, $storageDriver);
$sourceDocumentPrinter = new \Whity\Core\Document\Print\SourceDocumentPrinter(
    $documentFieldRegistry,
    $documentEmbedRegistry,
    $settingsService,
    new \Whity\Core\Document\DocumentSourceFileStore($storageDriver, $db->getPdo()),
    new \Whity\Core\Document\Print\PrintLabels($serverLabels),
    $letterheadLogo,
    $documentThemeResolver,
    // WHIT-1536: issued papers (proposals, quotes, invoices) print the
    // workspace's own name when it set no company or site name, never "Whity".
    new \Whity\Core\Document\Print\WorkspaceName($db->getPdo()),
    $entitlementService,
);
$documentIssuing = new \Whity\Core\Document\Issuing\DocumentIssuing(
    $sourceDocumentPrinter,
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    $documentIssuer,
    $settingsService,
    $flowDocumentRenderer,
    $documentQrService,
    $documentRenderMeters,
    // DOCUMENT-AUTOMATION.md phase A: the document.* events, and replays by origin key.
    $hookManager,
    $documentRepository,
    $documentArtifactRepository,
    // Editor M7 (E.38): a one-off document freezes its synced blocks when issued.
    new \Whity\Core\Document\SavedBlock\SavedBlockExpander(
        new \Whity\Core\Document\SavedBlock\SavedBlockRepository($db->getPdo()),
        // E.17-E.18: and its plugin blocks as printed from their print views.
        new \Whity\Core\Document\Blocks\PluginBlockPrinter($documentBlockRegistry),
        new \Whity\Core\Document\DocumentContentFiles($db->getPdo()),
    ),
);
$documentPublishingHandler = new \Whity\Api\DocumentPublishingApiHandler(
    $documentSourcesHandler,
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    $documentFieldRegistry,
    $documentEmbedRegistry,
    $roleChecker,
    $settingsService,
    $flowDocumentRenderer,
    $documentIssuer,
    new \Whity\Core\Document\DocumentSourceFileStore($storageDriver, $db->getPdo()),
    new \Whity\Core\Document\Print\PrintLabels($serverLabels),
    $documentRenderMeters,
    $letterheadLogo,
    $documentQrService,
    $documentIssuing,
    $documentThemeResolver,
    $documentCollab,
    new \Whity\Core\Document\Print\WorkspaceName($db->getPdo()),
    // Editor M7 (E.38): drafts print synced blocks as the library has them; publishing freezes them.
    new \Whity\Core\Document\SavedBlock\SavedBlockRepository($db->getPdo()),
    // Editor M7 (E.17-E.19): plugin blocks print from their print views; an off plugin blocks publishing.
    $documentBlockRegistry,
    $entitlementService,
);
$router->register('GET',  '/api/document-fields',                         [$documentPublishingHandler, 'fields'],       null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/document-fields/records',                 [$documentPublishingHandler, 'records'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/document-sources/{id:\d+}/publish-check', [$documentPublishingHandler, 'publishCheck'], null, null, CorePermissions::DOCUMENTS_PUBLISH);
$router->register('POST', '/api/document-sources/{id:\d+}/publish',       [$documentPublishingHandler, 'publish'],      null, null, CorePermissions::DOCUMENTS_PUBLISH);
$router->register('GET',  '/api/document-sources/{id:\d+}/versions',      [$documentPublishingHandler, 'history'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/document-sources/{id:\d+}/versions/{version:\d+}', [$documentPublishingHandler, 'version'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/document-sources/{id:\d+}/preview',       [$documentPublishingHandler, 'preview'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-sources/{id:\d+}/render',        [$documentPublishingHandler, 'render'],       null, null, CorePermissions::DOCUMENTS_RENDER);
$router->register('POST', '/api/document-sources/{id:\d+}/print-labels',  [$documentPublishingHandler, 'printLabels'],  null, null, CorePermissions::DOCUMENTS_RENDER);

// Still 13a-nonies-bis: THE DOCUMENT ORGANIZER's registries (#978, implementing
// #947 item 5). They are built here rather than at a step of their own because
// the documents handler below reads them and PHP does not hoist.
//
// Folders are DERIVED — no folder tree is stored, because a document raised
// centrally and needed by fifteen units has no single home and a stored answer
// has to be maintained as the organisation changes. What IS stored is a
// person's own filing (migration 114), which claims nothing about the document.
//
// The registries are built PER REQUEST, deliberately. Availability is measured
// against the live schema (PdoSchemaPresence), and a process-level cache would
// be per FrankenPHP worker — eight of them, each frozen at whatever the schema
// looked like when it first answered. #701 already cost this codebase that bug
// once, in the permission cache.
//
// A view is absent unless the facts it reads exist. All six of #947 item 5's
// folders are registered now, the three ROUTING ones included, and nothing here
// mentions them: they appear because migration 112's tables make
// `routing.recipients` and `routing.trail` resolve, and they vanish on an
// installation that has not run it. That is the whole reason this is a registry
// measured against the live schema rather than an `if` in a handler — the three
// arrived a release after this block was written, and this block did not change.
//
// Note what did NOT make them appear. Item 3 landing made their substrates
// resolvable, and for a whole release that produced no folders, because a
// resolvable substrate is a fact source and not a view. Each needed a predicate
// on DocumentCriteria and a registration of its own. Registering them here
// ahead of those predicates would have been a stub with a label, live the day
// the substrate resolved.
$documentSubstrates = new \Whity\Core\Document\Organizer\DocumentSubstrateRegistry(
    new \Whity\Core\Document\Organizer\PdoSchemaPresence($db->getPdo())
);
\Whity\Core\Document\Organizer\CoreDocumentSubstrates::registerInto($documentSubstrates);

$documentViews = new \Whity\Core\Document\Organizer\DocumentViewRegistry($documentSubstrates);
\Whity\Core\Document\Organizer\CoreDocumentViews::registerInto($documentViews);

// Both are HostWiredService, so \Whity\app() refuses to improvise one — and
// these two are the worst case for improvising, because an empty registry
// renders as "this tenant has no folders", which is what a correctly-wired
// installation with no substrates would also render. Registered in BOTH entry
// points; a registry wired in only one is the divergence this repo has paid
// for in #717 and #724, and BaseCommand::setupKernel() carries the twin.
\Whity\register_service(\Whity\Core\Document\Organizer\DocumentSubstrateRegistry::class, $documentSubstrates); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Document\Organizer\DocumentViewRegistry::class, $documentViews); // @phpstan-ignore-line

$documentCollectionRepository = new \Whity\Core\Document\DocumentCollectionRepository($db->getPdo());


// THE SDK RENDERING SEAM (#1072), registered here rather than beside
// $flowDocumentRenderer above because it needs $documentQrService and PHP does
// not hoist — a use-before-definition here is a boot-time fatal on every
// request, not a test failure.
//
// Registered under the SDK INTERFACE so a plugin type-hints the contract and
// never a core class, which is also what the SDK's own contract test requires:
// SDK sources may not reference a core namespace at all.
//
// It takes NO tenant argument by design. SdkDocumentRenderer reads the tenant
// and the actor from the host's request-scoped context, so a plugin cannot
// render for a tenant other than the one whose request it is inside — the
// failure where a document is built from one tenant's content and filed in
// another's storage has no expression in the API.
//
// The QR service is passed for the same reason the artifact store is shared: a
// document a plugin issues must be verifiable exactly as one a person issues,
// and the code is minted BY THE PLATFORM against a real document id. The SDK's
// FlowDocument offers no way to author one, so a plugin cannot print a document
// that looks verified and resolves to nothing.
$sdkDocumentRenderer = new \Whity\Core\Document\Render\SdkDocumentRenderer(
    $flowDocumentRenderer,
    $documentIssuer,
    $settingsService,
    $documentQrService,
    // The one issuing service: a plugin's document gets the same veto and events.
    $documentIssuing,
    $documentArtifactRepository
);
\Whity\register_service(
    \Whity\Sdk\Render\DocumentRenderer::class, // @phpstan-ignore-line
    $sdkDocumentRenderer
);

// 13a-nonies-ter. TABULAR REPORTS (#947 item 6) — the last piece of that epic,
// and the first production caller of the flowing renderer above.
//
// A source returns ROWS, never SQL. That is the same refusal DocumentCriteria
// makes and for the same reason: `ci-tenant-predicate-guard.php` proves tenant
// isolation by reading LITERAL SQL out of the source, so a statement core
// assembled from a declaration is exactly the one CI cannot police. Each source
// therefore runs its own query, in its own file, with its own visible tenant
// predicate — and core's first source writes no new SQL at all, going through
// DocumentCriteria and DocumentRepository so a report shows precisely the rows
// the caller's own document list would.
//
// There is no `reports:run` permission. Each source names the EXISTING
// permission that already governs reading its data, and the route adds
// documents:render on top — because producing a report spends a
// headless-browser page and writes to the tenant's storage, which is the same
// capability the render endpoint requires.
$reportSourceRegistry = new \Whity\Core\Report\ReportSourceRegistry();
$reportSourceRegistry->registerCoreSource(
    \Whity\Core\Report\ReportSourceRegistry::CORE_DOCUMENTS,
    new \Whity\Core\Report\DocumentsReportSource(
        $documentRepository,
        $documentVisibilityPolicy,
        $serverLabels
    )
);
\Whity\register_service(\Whity\Core\Report\ReportSourceRegistry::class, $reportSourceRegistry); // @phpstan-ignore-line
$reportsHandler = new \Whity\Api\ReportsApiHandler(
    $reportSourceRegistry,
    new \Whity\Core\Report\ReportAssembler($sdkDocumentRenderer, $serverLabels),
    $roleChecker,
    $settingsService,
    $ouReachResolver,
    $languageRegistry
);
$router->register('GET',  '/api/reports',                            [$reportsHandler, 'index'],    null, null, CorePermissions::DOCUMENTS_RENDER);
$router->register('POST', '/api/reports/{source:[a-z][a-z0-9_]*}/document', [$reportsHandler, 'document'], null, null, CorePermissions::DOCUMENTS_RENDER);
// WHIT-1461. A report as an Excel workbook. Registered without a route
// permission because it depends on the source (accounting:read for the money
// reports, documents:read for documents), and the handler checks it: a
// workbook spends no render, so documents:render does not apply.
$router->register('GET',  '/api/reports/{source:[a-z][a-z0-9_]*}/spreadsheet', [$reportsHandler, 'spreadsheet'], null);
// WHIT-1524. The same table for a screen, checked the same way.
$router->register('GET',  '/api/reports/{source:[a-z][a-z0-9_]*}/rows', [$reportsHandler, 'table'], null);

// WHIT-1469, WHIT-1470 (design section 43, DF.1–DF.16): the data feed, OData
// v4 for Power BI, Excel and other BI tools. Unversioned: `/v1` is the feed's
// own version. Its routes carry no route permission and no session: a feed
// key (Basic, user `key`, or Bearer) names the workspace and the person, and
// FeedGate checks it, the person's `feed:use`, the workspace's `feed.enabled`,
// HTTPS, the lock-out and the limits. Each dataset names its own permission
// (invoices:read, payments:read, contacts:read, accounting:read), and one the
// person cannot read answers 404. EnforceTenantIsolation lists /odata/v1 as
// public for that reason. FEED_ENABLED=false turns the feed off.
$feedDatasets = \Whity\Core\Report\Feed\FeedDatasetRegistry::core($db->getPdo(), $branchAccess);
\Whity\register_service(\Whity\Core\Report\Feed\FeedDatasetRegistry::class, $feedDatasets); // @phpstan-ignore-line
$feedEnabled = \Whity\Api\ODataFeedHandler::enabledFromEnv($_ENV);
// WHIT-1511: KPIs (design section 48): what is watched, its targets and its
// numbers. A number follows the permission of the data behind it, checked in
// the handler for a person, an agent and an API key alike.
$metricRegistry = \Whity\Core\Goals\GoalsServices::metrics($db->getPdo(), $settingsService);
\Whity\register_service(\Whity\Core\Goals\MetricRegistry::class, $metricRegistry); // @phpstan-ignore-line
$kpis = \Whity\Core\Goals\GoalsServices::kpis($db->getPdo(), $settingsService, $metricRegistry, $auditLogger);
$kpisHandler = new \Whity\Api\KpisApiHandler(
    $kpis,
    \Whity\Core\Goals\GoalsServices::counter($db->getPdo(), $kpis, $metricRegistry, $logger),
    $roleChecker,
    static fn (int $tenantId, int $profileId): \Closure => $ouReachResolver->reachFor($tenantId, $profileId),
    $branchAccess,
);
$router->register('GET',    '/api/kpis',                  [$kpisHandler, 'list'],       null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/kpis',                  [$kpisHandler, 'create'],     null, null, CorePermissions::GOALS_MANAGE);
$router->register('GET',    '/api/kpis/choices',          [$kpisHandler, 'choices'],    null, null, CorePermissions::GOALS_MANAGE);
$router->register('GET',    '/api/kpis/{id:\d+}',         [$kpisHandler, 'show'],       null, null, CorePermissions::GOALS_READ);
$router->register('PATCH',  '/api/kpis/{id:\d+}',         [$kpisHandler, 'update'],     null, null, CorePermissions::GOALS_MANAGE);
$router->register('PUT',    '/api/kpis/{id:\d+}/targets', [$kpisHandler, 'setTargets'], null, null, CorePermissions::GOALS_MANAGE);
$router->register('GET',    '/api/kpis/{id:\d+}/values',  [$kpisHandler, 'history'],    null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/kpis/{id:\d+}/values',  [$kpisHandler, 'enter'],      null, null, CorePermissions::KPIS_ENTER);
$router->register('POST',   '/api/kpis/{id:\d+}/count',   [$kpisHandler, 'count'],      null, null, CorePermissions::GOALS_READ);
// WHIT-1512: goals (design section 48 §3). The router asks for `goals:read`;
// who may make or change one depends on its level and branch, and is the
// service's. An agent only reads here.
$goalsService = \Whity\Core\Goals\GoalsServices::goals($db->getPdo(), $settingsService, $auditLogger);
$goalsHandler = new \Whity\Api\GoalsApiHandler(
    $goalsService,
    static fn (\Whity\Core\Request $request, int $tenantId, int $profileId): \Whity\Core\Goals\KpiViewer => $kpisHandler->viewer($request, $tenantId, $profileId),
);
$router->register('GET',    '/api/goals',                    [$goalsHandler, 'list'],    null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/goals',                    [$goalsHandler, 'create'],  null, null, CorePermissions::GOALS_READ);
$router->register('GET',    '/api/goals/choices',            [$goalsHandler, 'choices'], null, null, CorePermissions::GOALS_READ);
$router->register('GET',    '/api/goals/{id:\d+}',           [$goalsHandler, 'show'],    null, null, CorePermissions::GOALS_READ);
$router->register('PATCH',  '/api/goals/{id:\d+}',           [$goalsHandler, 'update'],  null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/goals/{id:\d+}/check-ins', [$goalsHandler, 'checkIn'], null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/goals/{id:\d+}/close',     [$goalsHandler, 'close'],   null, null, CorePermissions::GOALS_READ);
// #2863: the workspace's own period calendars (terms, fiscal years).
$router->register('GET',    '/api/kpis/calendars',          [$kpisHandler, 'calendars'],      null, null, CorePermissions::GOALS_READ);
$router->register('POST',   '/api/kpis/calendars',          [$kpisHandler, 'createCalendar'], null, null, CorePermissions::GOALS_MANAGE);
$router->register('PUT',    '/api/kpis/calendars/{id:\d+}', [$kpisHandler, 'updateCalendar'], null, null, CorePermissions::GOALS_MANAGE);
$router->register('DELETE', '/api/kpis/calendars/{id:\d+}', [$kpisHandler, 'deleteCalendar'], null, null, CorePermissions::GOALS_MANAGE);
$feedKeys = new \Whity\Core\Report\Feed\Keys\FeedKeys($db->getPdo());
$feedPermissionsFor = static fn (int $profileId, int $tenantId): callable
    => \Whity\Core\RBAC\ScopedPermissionSet::forProfile($roleChecker, $profileId, $tenantId);
$feedWorkspaceOn = static fn (int $tenantId): bool
    => ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::FEED_ENABLED] ?? 'true') !== 'false';
$feedGate = new \Whity\Core\Report\Feed\Keys\FeedGate(
    $db->getPdo(),
    $feedKeys,
    new \Whity\Core\Report\Feed\Keys\FeedAccess(
        new DatabaseSharedStore($db->getPdo()),
        hash('sha256', 'whity.feed.ip|' . $jwtSecret),
    ),
    $feedPermissionsFor,
    $feedWorkspaceOn,
    $workspaceTodayFor,
    static function (int $tenantId) use ($planLimitMeters): ?array {
        $key = \Whity\Core\Entitlement\EntitlementRegistry::FEED_ROWS_PER_DAY;
        $meter = $planLimitMeters->peek($tenantId, [$key])[$key] ?? null;

        return $meter === null || $meter['limit'] < 0
            ? null
            : ['used' => $meter['used'], 'limit' => $meter['limit'], 'resets_at' => $meter['resets_at']];
    },
    static function (int $tenantId, int $rows) use ($planLimitMeters): void {
        $planLimitMeters->record($tenantId, [\Whity\Core\Entitlement\EntitlementRegistry::FEED_ROWS_PER_DAY], $rows);
    },
    $auditLogger,
    $feedEnabled,
    in_array(strtolower((string) ($_ENV['APP_ENV'] ?? 'production')), ['local', 'development', 'dev', 'testing'], true),
);
$odataFeedHandler = new \Whity\Api\ODataFeedHandler(
    $feedDatasets,
    \Whity\Core\Report\Feed\FeedCursor::fromDeploymentSecret($jwtSecret),
    $feedGate,
    static fn (int $tenantId, int $profileId): callable => $ouReachResolver->reachFor($tenantId, $profileId),
);
$router->registerUnversioned('GET', '/odata/v1', [$odataFeedHandler, 'service']);
$router->registerUnversioned('GET', '/odata/v1/', [$odataFeedHandler, 'service']);
$router->registerUnversioned('GET', '/odata/v1/$metadata', [$odataFeedHandler, 'metadata']);
// WHIT-1581: every name the feed issues (FeedDatasetRegistry::NAME, written
// out so the route catalogue can read it), plugins' `rentals_Leases` included.
$router->registerUnversioned('GET', '/odata/v1/{set:[A-Z][A-Za-z0-9]*|[a-z][a-z0-9_]*_[A-Z][A-Za-z0-9]*}', [$odataFeedHandler, 'entitySet']);
$router->registerUnversioned('GET', '/odata/v1/{set:[A-Z][A-Za-z0-9]*|[a-z][a-z0-9_]*_[A-Z][A-Za-z0-9]*}/$count', [$odataFeedHandler, 'count']);

// WHIT-1470: Settings › Connect a tool. Every route needs feed:use; the handler
// adds settings:write for turning the feed off and for keys that never expire,
// and lets a person see their own keys and an owner every key.
$feedKeysHandler = new \Whity\Api\FeedKeysApiHandler(
    $feedKeys,
    $feedDatasets,
    $feedWorkspaceOn,
    static fn (int $tenantId, bool $on) => $settingsService->setTenant($tenantId, \Whity\Core\Settings\SettingsRegistry::FEED_ENABLED, $on ? 'true' : 'false'),
    $feedPermissionsFor,
    static fn (int $tenantId, int $profileId): bool => (new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo()))->isOwner($tenantId, $profileId),
    $workspaceTodayFor,
    $auditLogger,
    $feedEnabled,
);
$router->register('GET',   '/api/feed',                          [$feedKeysHandler, 'overview'],       null, null, CorePermissions::FEED_USE);
$router->register('PUT',   '/api/feed/settings',                 [$feedKeysHandler, 'updateSettings'], null, null, CorePermissions::FEED_USE);
$router->register('GET',   '/api/feed/keys',                     [$feedKeysHandler, 'list'],           null, null, CorePermissions::FEED_USE);
$router->register('POST',  '/api/feed/keys',                     [$feedKeysHandler, 'create'],         null, null, CorePermissions::FEED_USE);
$router->register('GET',   '/api/feed/keys/{id:\d+}',            [$feedKeysHandler, 'show'],           null, null, CorePermissions::FEED_USE);
$router->register('PATCH', '/api/feed/keys/{id:\d+}',            [$feedKeysHandler, 'rename'],         null, null, CorePermissions::FEED_USE);
$router->register('POST',  '/api/feed/keys/{id:\d+}/revoke',     [$feedKeysHandler, 'revoke'],         null, null, CorePermissions::FEED_USE);

// WHIT-1497: Settings › Connections. Every route needs api_keys:use; the handler
// adds api_keys:manage for service accounts, keys that never expire and other
// people's keys. `this-key` has no route permission: it answers only a call made
// WITH an API key, about that key.
$apiKeysHandler = new \Whity\Api\ApiKeysApiHandler(
    $db->getPdo(),
    $apiKeys,
    new \Whity\Core\ApiKeys\ServiceAccounts($db->getPdo()),
    $roleChecker,
    $roleGrantGuard,
    $workspaceTodayFor,
    $auditLogger,
);
$router->register('GET',   '/api/connections',                       [$apiKeysHandler, 'overview'], null, null, CorePermissions::API_KEYS_USE);
$router->register('GET',   '/api/connections/this-key',              [$apiKeysHandler, 'thisKey'],  null);
$router->register('GET',   '/api/connections/keys',                  [$apiKeysHandler, 'list'],     null, null, CorePermissions::API_KEYS_USE);
$router->register('POST',  '/api/connections/keys',                  [$apiKeysHandler, 'create'],   null, null, CorePermissions::API_KEYS_USE);
$router->register('GET',   '/api/connections/keys/{id:\d+}',         [$apiKeysHandler, 'show'],     null, null, CorePermissions::API_KEYS_USE);
$router->register('PATCH', '/api/connections/keys/{id:\d+}',         [$apiKeysHandler, 'update'],   null, null, CorePermissions::API_KEYS_USE);
$router->register('POST',  '/api/connections/keys/{id:\d+}/revoke',  [$apiKeysHandler, 'revoke'],   null, null, CorePermissions::API_KEYS_USE);

// WHIT-1505: outgoing webhooks (section 46 §4). The sender is a service so that
// `queue:work`, which boots this wiring too, sends with the same one.
$webhookStore = new \Whity\Core\Webhooks\WebhookStore($db->getPdo(), static fn (): \Whity\Core\Security\EncryptedSecretStore => $secretStore);
$webhookMessages = new \Whity\Core\Webhooks\WebhookMessages(\Whity\Core\Http\FrontendUrls::fromEnv()->base());
$webhookAddresses = \Whity\Core\Webhooks\WebhookAddresses::fromEnv($_ENV);
$webhookSender = new \Whity\Core\Webhooks\WebhookSender(
    $db->getPdo(),
    $webhookStore,
    new \Whity\Core\Webhooks\CurlWebhookTransport($webhookAddresses),
    new \Whity\Core\Webhooks\WebhookRecords($router, $roleChecker),
    $webhookMessages,
    $roleChecker,
    $auditLogger,
);
\Whity\register_service(\Whity\Core\Webhooks\WebhookSender::class, $webhookSender); // @phpstan-ignore-line
$webhooksHandler = new \Whity\Api\WebhooksApiHandler(
    $webhookStore,
    $webhookSender,
    $webhookMessages,
    $webhookAddresses,
    $roleChecker,
    new \Whity\Core\Store\DatabaseSharedStore($db->getPdo()),
    $auditLogger,
);
$router->register('GET',    '/api/connections/webhooks',                     [$webhooksHandler, 'list'],          null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('GET',    '/api/connections/webhooks/events',              [$webhooksHandler, 'events'],        null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks',                     [$webhooksHandler, 'create'],        null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('GET',    '/api/connections/webhooks/{id:\d+}',            [$webhooksHandler, 'show'],          null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('GET',    '/api/connections/webhooks/{id:\d+}/deliveries', [$webhooksHandler, 'deliveries'],    null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('PATCH',  '/api/connections/webhooks/{id:\d+}',            [$webhooksHandler, 'update'],        null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('DELETE', '/api/connections/webhooks/{id:\d+}',            [$webhooksHandler, 'delete'],        null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks/{id:\d+}/secret',     [$webhooksHandler, 'replaceSecret'], null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks/{id:\d+}/pause',      [$webhooksHandler, 'pause'],         null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks/{id:\d+}/resume',     [$webhooksHandler, 'resume'],        null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks/{id:\d+}/test',       [$webhooksHandler, 'test'],          null, null, CorePermissions::WEBHOOKS_MANAGE);
$router->register('POST',   '/api/connections/webhooks/{id:\d+}/deliveries/{delivery:\d+}/send', [$webhooksHandler, 'sendAgain'], null, null, CorePermissions::WEBHOOKS_MANAGE);
foreach (\Whity\Core\Events\PublicEvents::ALL as $publicEventName => $publicEvent) {
    $hookManager->listen($publicEvent['hook'], static function (array $data, array $context) use ($webhookSender, $publicEventName): array {
        $webhookSender->happened($publicEventName, $data, (string) ($context['event_id'] ?? ''));

        return $data;
    });
}

// #1019. The names of a few units and roles, for a screen that holds their ids.
// Registered without a route permission because the permission depends on the
// `surface` in the body (documents:read for `documents`, documents:route for
// `documents.route`), and the handler checks it. Never ous:read or roles:read.
$labelsHandler = new \Whity\Api\LabelsApiHandler(
    new \Whity\Core\Labels\LabelResolver($db->getPdo()),
    $roleChecker,
    $settingsService,
);
$router->register('POST', '/api/labels/resolve', [$labelsHandler, 'resolve'], null);

$documentPeople = new \Whity\Core\Document\DocumentPeople($db->getPdo());
$documentsHandler = new \Whity\Api\DocumentsApiHandler(
    $documentRepository,
    $documentArtifactRepository,
    $documentArtifactStore,
    $documentVisibilityPolicy,
    // Editor M4c: issued from editor templates, visible as the editor's own
    // list shows them, printed by the shared issuer.
    $documentSourcesHandler,
    $documentFieldRegistry,
    $documentIssuing,
    $roleChecker,
    $settingsService,
    $documentViews,
    $documentSubstrates,
    $documentCollectionRepository,
    // The connection, for the two questions the organizer asks about the OU
    // tree: PrimaryMembershipOu (which unit is the caller in) and OuSubtree
    // (what is beneath a unit). Both are #947 item 3's shared statics, adopted
    // rather than duplicated — an earlier draft of this branch carried its own
    // instance-cached copies of both, which is precisely the drift those two
    // classes exist to prevent.
    $db->getPdo(),
    // #993: the document RECORD PAGE gates its regions separately — who may
    // re-issue the document, who may add to its trail, and whether it is
    // currently awaiting this caller are three different questions — and the
    // server answers all three. Without this resolver `GET /api/documents/{id}`
    // carries no `sections` key and the client fails closed on the missing map,
    // which is the same shape #910 gave the roles record page.
    new \Whity\Core\RBAC\RecordSectionResolver($roleChecker),
    // The two routing reads the record-scoped predicates need. The SAME
    // instances the routing handler below is given, not fresh ones: a second
    // repository over the same table is a second place the "open recipient"
    // rule could be spelled, and migration 112's partial unique index is the
    // only definition of open there should ever be.
    $routeEventRepository,
    $routeRecipientRepository,
    // #1036: minting the verification code at CREATE time, before the render, so
    // the first artifact can carry it — which is only possible because create()
    // commits the record first. Also the `qr` record-page region's predicate.
    $documentQrService,
    // WHIT-742: `slot` in the body names the template through the workspace's bindings.
    $templateSlotRegistry,
    $documentPeople,
    $documentFieldLabels,
    // WHIT-922: `signatures` on GET /api/documents/{id}.
    new \Whity\Core\Document\Signing\SignatureRepository($db->getPdo()),
    $auditLogger,
);
// The one issuing path (WHIT-742), registered for plugin code and automations
// running in a request. BaseCommand registers the same for CLI commands, and
// queue:work through WorkerDocumentServices. POST /api/documents uses it too.
\Whity\register_service(\Whity\Core\Document\Issuing\TemplateIssuing::class, new \Whity\Core\Document\Issuing\TemplateIssuing(
    $documentIssuing,
    $documentFieldRegistry,
    $settingsService,
    static fn (int $id, int $tenantId, int $profileId): ?array => $documentSourcesHandler->visibleRow($id, $tenantId, $profileId),
    $templateSlotRegistry,
    labels: $documentFieldLabels,
));
// The SDK's Documents (1.56): plugins issue through the same service, as the
// person whose request it is.
\Whity\register_service(\Whity\Sdk\Documents\Documents::class, new \Whity\Core\Document\Issuing\SdkDocuments(
    \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
    $roleChecker,
    // SDK 1.83 (WHIT-997): Documents::issueMany() records the batch and queues
    // it; queue:work issues it.
    bulk: new \Whity\Core\Document\Issuing\BulkIssuing(
        $db->getPdo(),
        $roleChecker,
        static fn (): \Whity\Core\Document\Issuing\TemplateIssuing => \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
        new \Whity\Core\Queue\JobRepository($db->getPdo()),
        $logger,
        \Whity\Core\Document\Issuing\BulkIssuing::rendersPerMinuteFrom($_ENV),
    ),
));
// SDK 1.82 (WHIT-996): plugins read the published templates the person can see.
\Whity\register_service(\Whity\Sdk\Documents\Templates::class, \Whity\Core\Document\Issuing\SdkTemplates::build(
    $db->getPdo(),
    $roleChecker,
    $resourceTypeRegistry,
    $settingsService,
));
$documentWithdrawal = new \Whity\Core\Document\DocumentWithdrawal(
    $db->getPdo(),
    $documentRepository,
    $documentQrTokenRepository,
    $routeRecipientRepository,
    $routeEventRepository,
    $auditLogger
);
// SDK 1.63 (WHIT-886): plugin files, through the storage resolver built above
// for the tenant storage routes, and plugin documents, which wrap Documents and
// use the QR service built earlier.
\Whity\register_service(\Whity\Sdk\Storage\PluginFiles::class, new \Whity\Core\Plugin\HostPluginFiles(
    static fn (): \Whity\Storage\TenantStorageResolver => $storageResolver,
));
\Whity\register_service(\Whity\Sdk\Documents\PluginDocuments::class, new \Whity\Core\Plugin\HostPluginDocuments(
    $db->getPdo(),
    static fn (): \Whity\Sdk\Documents\Documents => \Whity\app(\Whity\Sdk\Documents\Documents::class),
    $documentQrService,
    $documentQrScanRepository,
    $settingsService,
));
$documentWithdrawalHandler = new \Whity\Api\DocumentWithdrawalApiHandler(
    $documentRepository,
    $documentVisibilityPolicy,
    $roleChecker,
    $documentWithdrawal
);
$router->register('POST', '/api/documents/{id:\d+}/withdraw', [$documentWithdrawalHandler, 'withdraw'], null, null, CorePermissions::DOCUMENTS_WITHDRAW);
$documentQrHandler = new \Whity\Api\DocumentQrApiHandler(
    $documentRepository,
    $documentVisibilityPolicy,
    $documentQrService,
    $documentQrScanRepository,
    $roleChecker,
    $settingsService
);
// Built here rather than with the branding API below: the verification page
// wears the issuer's brand (WHIT-1044). Its inputs are all built above.
// WHIT-1722: the skins plugins ship. Public files too, so it knows them all.
$skinLibrary = new \Whity\Core\Skin\SkinLibrary(
    static fn (?int $tenantId): array => $pluginLoader->getPluginSkins($tenantId),
    static fn (): array => $pluginLoader->getSkinProblems(),
);
$brandingService = new \Whity\Core\Branding\BrandingService(
    $settingsService,
    $storageDriver,
    new \Whity\Core\Branding\BrandingAssetValidator(new \Whity\Core\Branding\SvgSanitizer()),
    $entitlementService,
    // WHIT-1225: themes a workspace imported, beside Whity's own.
    new \Whity\Core\Theme\ThemeRepository($db->getPdo()),
    // SDK 1.125: and the themes plugins ship.
    static fn (): array => $pluginLoader->getPluginThemes(),
    $skinLibrary,
);
// WHIT-1808: the web's emails carry the same name and colour, a skin's included.
$brandedEmailSender->useBranding($brandingService);
// WHIT-1801: the workspace switcher shows each workspace's own logo.
$authHandler->useWorkspaceLogo($brandingService->squareLogo(...));
$documentVerificationHandler = new \Whity\Api\DocumentVerificationApiHandler(
    $documentQrService,
    $documentRepository,
    $routeEventRepository,
    $settingsService,
    new DatabaseSharedStore($db->getPdo()),
    $documentSourceRepository,
    $documentArtifactRepository,
    $brandingService,
    $db->getPdo(),
);

// `/api/documents/views` is registered BEFORE the `{id:\d+}` routes and cannot
// collide with them: the id constraint is digits-only, so `views` was never a
// candidate match. Spelling that out because the reverse order would look
// equally fine and would be a bug the day the constraint is loosened.
$router->register('GET',  '/api/documents/views',                                      [$documentsHandler, 'views'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/documents',                                            [$documentsHandler, 'list'],            null, null, CorePermissions::DOCUMENTS_READ);
// ISSUING a document — creating it, correcting it, and changing its QR code —
// is gated on DOCUMENTS_ISSUE (editor M4c, the owner's call on 31 Oct), apart
// from DOCUMENTS_RENDER, which now only previews and stores nothing. Migration
// 166 grants it to every role that held render, so on every existing install
// the people who could issue yesterday still can: a gate rather than a lockout.
//
// Note this route does NOT require the render TIER to be running — the
// permission and the `documents.render_enabled` setting answer different
// questions, and the handler renders opportunistically. See
// DocumentsApiHandler::create().
$router->register('POST', '/api/documents',                                            [$documentsHandler, 'create'],          null, null, CorePermissions::DOCUMENTS_ISSUE);
$router->register('POST', '/api/documents/{id:\d+}/revisions',                         [$documentsHandler, 'revise'],          null, null, CorePermissions::DOCUMENTS_ISSUE);
$router->register('POST', '/api/documents/preflight',                                  [$documentsHandler, 'preflight'],       null, null, CorePermissions::DOCUMENTS_ISSUE);
$router->register('GET',  '/api/documents/{id:\d+}',                                   [$documentsHandler, 'show'],            null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/documents/{id:\d+}/content',                           [$documentsHandler, 'content'],         null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/documents/{id:\d+}/artifacts/{artifactId:\d+}/content', [$documentsHandler, 'artifactContent'], null, null, CorePermissions::DOCUMENTS_READ);
// WHIT-902: a person a route reached can open that document with no documents:read.
\Whity\Core\Document\RecipientDocumentAccess::allowOn($router, $routeRecipientRepository);
$router->register('POST', '/api/documents/{id:\d+}/render',                            [$documentsHandler, 'rerender'],        null, null, CorePermissions::DOCUMENTS_ISSUE);
// WHIT-1610: a PDF made outside Whity, as the document's newest version.
$router->register('POST', '/api/documents/{id:\d+}/files',                             [$documentsHandler, 'addFile'],         null, null, CorePermissions::DOCUMENTS_ISSUE);

// #1036: the document's verification code.
//
// `by-verification` cannot collide with the `{id:\d+}` routes above: the id
// constraint is digits-only, so this literal segment was never a candidate
// match — the same reasoning `/api/documents/views` carries, spelled out
// because the order below would look wrong without it. It is the SCAN-THROUGH: a signed-in person scans a printed
// document and this turns the code into the record id their browser navigates
// to. Gated on DOCUMENTS_READ like every other document read, and the handler
// then runs the UNCHANGED DocumentVisibilityPolicy, so a caller without reach
// gets the same 404 the id route gives them. Holding the paper is not reach.
$router->register('GET',    '/api/documents/by-verification/{token}',                  [$documentQrHandler, 'resolveToken'], null, null, CorePermissions::DOCUMENTS_READ);
// The record page's panel: the live code, its URL (so the client draws the
// symbol with the barcode renderer already in @whity/ui) and the scan
// trail. Read gate matches the region's declaration in
// DocumentsApiHandler::recordSections() — #975's rule that a region's dedicated
// route carries the same gate as the region.
$router->register('GET',    '/api/documents/{id:\d+}/qr',                              [$documentQrHandler, 'show'],   null, null, CorePermissions::DOCUMENTS_READ);
// Rotating and withdrawing are gated on DOCUMENTS_ISSUE — the slug that means
// "may change what this document's paper says", like issuing a corrected
// version (see POST /api/documents above).
$router->register('POST',   '/api/documents/{id:\d+}/qr',                              [$documentQrHandler, 'mint'],   null, null, CorePermissions::DOCUMENTS_ISSUE);
$router->register('DELETE', '/api/documents/{id:\d+}/qr',                              [$documentQrHandler, 'revoke'], null, null, CorePermissions::DOCUMENTS_ISSUE);

// THE PUBLIC END. Unauthenticated by construction — a courier holding a printed
// decision has no session, and the whole point is that they do not need one. It
// is GET-only (so CsrfGuard, which exempts reads, needs no accommodation and is
// not weakened), it is throttled per IP inside the handler BEFORE the token is
// examined, and it sits on EnforceTenantIsolation's public-path list as an
// ANCHORED PATTERN rather than an open prefix.
//
// It cannot return a document id, a title, any content, or any person's or
// unit's name — see DocumentVerificationApiHandler and VerificationPresenter for
// what it discloses and why each field earns its place.
$router->register('GET', '/api/document-verifications/{token}', [$documentVerificationHandler, 'verify'], null);
// #1730: "Check a file". The browser sends only the SHA-256 of the PDF.
$router->register('GET', '/api/document-verifications/{token}/files/{sha256:[0-9a-fA-F]{64}}', [$documentVerificationHandler, 'checkFile'], null);

// 13a-nonies-ter. DOCUMENT ROUTING (#947 item 3) — routes, ordered steps, the
// append-only trail, and recipients as the inbox.
//
// Three semantics, each enforced somewhere specific rather than by convention:
// a step names a RULE (there is no column for a person), distribution FANS OUT
// (each recipient resolves the next step relative to themselves, and no row can
// hold a step-level barrier), and the trail is APPEND-ONLY (RouteEventRepository
// has no update and no delete path, so a correction is a new `noted` event).
//
// The engine also emits every appended event onto the durable spine through
// HookManager::dispatchAsync, AFTER its own commit — #947 notes documents emit
// nothing into `domain_events` today. One trail, one broadcast derived from it;
// the broadcast is never read as authoritative.
// WHIT-921: makes a route's final document when it reaches its finalise step,
// and retries through the queue while the render service is down.
$routeFinaliser = new \Whity\Core\Document\Routing\RouteFinaliser(
    $db->getPdo(),
    $routeRepository,
    $routeRecipientRepository,
    $routeEventRepository,
    new \Whity\Core\Document\Routing\RouteFinalisationRepository($db->getPdo()),
    $routeSubjectRegistry,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
    $documentSourceRepository,
    $documentRepository,
    $documentIssuing,
    \Whity\Core\Document\Routing\RouteFinaliser::pdfsCanBeMade($flowDocumentRenderer, $settingsService),
    $documentFieldRegistry,
    $queueService,
    $hookManager,
    new \Whity\Core\Document\Print\PrintLabels($serverLabels),
);
$documentRouter = new \Whity\Core\Document\Routing\DocumentRouter(
    $db->getPdo(),
    $routeRepository,
    $routeStepRepository,
    $routeEventRepository,
    $routeRecipientRepository,
    $routeEdgeRepository,
    $routingRuleRegistry,
    $settingsService,
    $hookManager,
    // WHIT-919: send back to the author and resubmit need to know who the
    // author is and record each version of what was reviewed.
    $routeSubjectRegistry,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
    $routeFinaliser,
);
// WHIT-684: a number handed out at final approval goes on the PDF, printed for the
// approver, when the template prints it. Listening after the commit, so a failed
// render costs the PDF, never the approval or the number.
$hookManager->listen(\Whity\Sdk\Hooks\Events::DOCUMENT_NUMBERED, static function (array $event) use ($documentRepository, $documentSourceRepository, $documentIssuing, $roleChecker): void {
    // WHIT-921: a route with a finalise step prints the number on its final
    // document, so it is not reprinted here as well.
    if (($event['finalising'] ?? false) === true || ($event['finalised'] ?? false) === true) {
        return;
    }
    $tenantId = (int) $event['tenant_id'];
    $actorId = (int) $event['actor_profile_id'];
    $document = $documentRepository->findById((int) $event['id'], $tenantId);
    $source = isset($document['document_source_id']) ? $documentSourceRepository->findById((int) $document['document_source_id'], $tenantId) : null;
    if ($document !== null && $source !== null) {
        $documentIssuing->reprintNumbered(
            new \Whity\Core\Document\Issuing\ActingAs($tenantId, $actorId, \Whity\Core\RBAC\ScopedPermissionSet::forProfile($roleChecker, $actorId, $tenantId)),
            $source,
            $document,
        );
    }
});
// #1031. The route-TEMPLATE store, constructed here rather than beside the
// templates handler below because BOTH need it: designing a flow and applying one
// read the same three tables, and a second instance would be a second connection
// to the same rows for no benefit. The templates handler further down reuses this
// object.
$routeTemplateRepository = new \Whity\Core\Document\RouteTemplate\RouteTemplateRepository($db->getPdo());
$documentRoutingHandler = new \Whity\Api\DocumentRoutingApiHandler(
    $documentRepository,
    $routeRepository,
    $routeStepRepository,
    $routeEventRepository,
    $routeRecipientRepository,
    $routeEdgeRepository,
    $documentRouter,
    $routingRuleRegistry,
    $documentVisibilityPolicy,
    $roleChecker,
    $routeTemplateRepository,
    $serverLabels,
    $documentPeople,
    $documentSourcesHandler
);
$router->register('GET',  '/api/routing-rules',                                        [$documentRoutingHandler, 'rules'],      null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/documents/{id:\d+}/routes',                            [$documentRoutingHandler, 'create'],     null, null, CorePermissions::DOCUMENTS_ROUTE);
// #1031. Applying a DESIGN. Registered before the `{routeId:\d+}` action route
// below purely for readability - `from-template` is not a number and could never
// match it - and gated on `documents:route` because issuing a circulation is the
// act. The handler additionally requires `route_templates:read`, since the reply
// contains every stage of somebody's design and the router carries one permission
// per route; migration 120 grants that slug to this same audience.
$router->register('POST', '/api/documents/{id:\d+}/routes/from-template',              [$documentRoutingHandler, 'createFromTemplate'], null, null, CorePermissions::DOCUMENTS_ROUTE);
// The three READ routes of a circulation, deliberately UNPERMISSIONED for the
// same reason the action POST below is (#1001).
//
// They were gated on `documents:read` while acting was gated on nothing, so the
// recipient the unpermissioned POST exists to serve could act on a document and
// could not SEE that anything awaited them — no list of routes, no recipient
// rows, no trail to confirm their action landed. They could act blindly given an
// id from somewhere else, which is not a workflow. Reachability and authority
// had been decided independently: the write path was reasoned about and the
// read paths inherited a default.
//
// This does NOT widen who can read a circulation. Every one of these handlers
// already resolves the document through
// `DocumentRoutingApiHandler::resolveVisibleDocument()`, which applies
// `DocumentVisibilityPolicy::canView()` — you raised it, OR you hold
// `documents:read:all`, OR a route reached you, OR a role was granted to you on
// it — and 404s otherwise. That predicate is STRICTLY STRONGER than the gate
// being removed: `documents:read` alone never satisfied it (see migration 109 —
// it means "may use the designer" and is held broadly). So a caller who could
// reach these before still can, and a recipient who could not now can.
$router->register('GET',  '/api/documents/{id:\d+}/routes',                            [$documentRoutingHandler, 'list'],       null);
$router->register('GET',  '/api/documents/{id:\d+}/trail',                             [$documentRoutingHandler, 'trail'],      null);
$router->register('GET',  '/api/documents/{id:\d+}/recipients',                        [$documentRoutingHandler, 'recipients'], null);
$router->register('GET',  '/api/documents/{id:\d+}/people',                            [$documentRoutingHandler, 'people'],     null);
// Deliberately UNPERMISSIONED (null, null): being a recipient IS the
// authorization — the route named a rule, the rule resolved to you, and the
// engine wrote the row. Requiring a permission on top would let a route resolve
// to somebody who then cannot answer it, leaving the item open forever with no
// way for them to discover why. Same posture as /api/me/notifications.
$router->register('POST', '/api/documents/{id:\d+}/routes/{routeId:\d+}/actions',      [$documentRoutingHandler, 'act'],        null);

// 13a-nonies-ter-bis. ELECTRONIC SIGNATURES (WHIT-922, #1726). A `sign` step is
// answered by signing: consent, a drawn signature and a fresh second check,
// then the act and a sealed signature record in one transaction. Session-gated
// with no permission, like acting: being the person the step reached is the
// authorization. The audit page reads every act and signature and checks the
// trail's hash chain and each seal. The public keys are published, unauthenticated.
$signingChallengeRepository = new \Whity\Core\Document\Signing\SigningChallengeRepository($db->getPdo());
$instanceSealKeys = new \Whity\Core\Document\Signing\InstanceSealKeys($db->getPdo(), $secretStore);
$savedSignatureRepository = new \Whity\Core\Document\Signing\SavedSignatureRepository($db->getPdo());
$signingService = new \Whity\Core\Document\Signing\SigningService(
    $db->getPdo(),
    $documentRouter,
    $routeRecipientRepository,
    $routeStepRepository,
    $routeSubjectRegistry,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
    new \Whity\Core\Document\Signing\SignatureRepository($db->getPdo()),
    $savedSignatureRepository,
    new \Whity\Core\Document\Signing\SigningSecondFactor(
        $db->getPdo(),
        $signingChallengeRepository,
        $totpService,
        // Signing checks count on their own: a try takes a slot before it is
        // checked, and a check that passes gives it back.
        new \Whity\Core\Document\Signing\SigningAttemptLimiter(new DatabaseSharedStore($db->getPdo())),
    ),
    $signingChallengeRepository,
    $instanceSealKeys,
    new \Whity\Core\Document\Signing\SigningCodeMailer($brandedEmailSender),
    $companyStampRepository = new \Whity\Core\Document\Signing\CompanyStampRepository($db->getPdo()),
);
$documentSigningHandler = new \Whity\Api\DocumentSigningApiHandler(
    $documentRepository,
    $routeRepository,
    $routeEventRepository,
    $documentVisibilityPolicy,
    $roleChecker,
    $signingService,
    $savedSignatureRepository,
    $instanceSealKeys,
);
$router->register('GET',    '/api/documents/{id:\d+}/routes/{routeId:\d+}/signing',      [$documentSigningHandler, 'context'],         null);
$router->register('POST',   '/api/documents/{id:\d+}/routes/{routeId:\d+}/signing/code', [$documentSigningHandler, 'sendCode'],        null);
$router->register('POST',   '/api/documents/{id:\d+}/routes/{routeId:\d+}/sign',         [$documentSigningHandler, 'sign'],            null);
$router->register('GET',    '/api/documents/{id:\d+}/routes/{routeId:\d+}/stamping',     [$documentSigningHandler, 'stampContext'],    null);
$router->register('POST',   '/api/documents/{id:\d+}/routes/{routeId:\d+}/stamp',        [$documentSigningHandler, 'stamp'],           null);
$router->register('GET',    '/api/documents/{id:\d+}/audit',                              [$documentSigningHandler, 'audit'],           null);
$router->register('GET',    '/api/me/signature',                                          [$documentSigningHandler, 'savedSignature'],  null);
$router->register('PUT',    '/api/me/signature',                                          [$documentSigningHandler, 'saveSignature'],   null);
$router->register('DELETE', '/api/me/signature',                                          [$documentSigningHandler, 'deleteSignature'], null);
// Company stamps (#1729): anyone who reads documents can list them, so a
// route's author can choose one; documents:stamps changes them.
$companyStampsHandler = new \Whity\Api\CompanyStampsApiHandler($companyStampRepository);
$router->register('GET',    '/api/document-stamps',                    [$companyStampsHandler, 'list'],       null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-stamps',                    [$companyStampsHandler, 'create'],     null, null, CorePermissions::DOCUMENTS_STAMPS);
$router->register('GET',    '/api/document-stamps/{id:\d+}',           [$companyStampsHandler, 'show'],       null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PATCH',  '/api/document-stamps/{id:\d+}',           [$companyStampsHandler, 'update'],     null, null, CorePermissions::DOCUMENTS_STAMPS);
$router->register('PUT',    '/api/document-stamps/{id:\d+}/holders',   [$companyStampsHandler, 'setHolders'], null, null, CorePermissions::DOCUMENTS_STAMPS);
$router->register('POST',   '/api/document-stamps/{id:\d+}/archive',   [$companyStampsHandler, 'archive'],    null, null, CorePermissions::DOCUMENTS_STAMPS);
$router->register('POST',   '/api/document-stamps/{id:\d+}/restore',   [$companyStampsHandler, 'restore'],    null, null, CorePermissions::DOCUMENTS_STAMPS);
$router->register('GET',    '/api/signing-keys',                                          [$documentSigningHandler, 'publishedKeys'],   null);

// 13a-nonies-quater. NAMED USER GROUPS (#999). A group is a named, reusable RULE
// over the tenant's people, stored once and referenced from many places —
// starting with routing's `group` kind above.
//
// Two things about this surface are deliberate absences rather than gaps:
//
//  - THERE IS NO MEMBER LIST ROUTE. `/preview` answers with a count and a
//    bounded sample and has no page parameter. A screen that renders 1,043
//    people has rebuilt the thousand-nodes problem the design exists to avoid;
//    somebody who wants a person-by-person list is asking `/api/users` a
//    question about roles, which it already answers with its own permission.
//  - THE LIST CARRIES NO MEMBER COUNTS. Resolution is live and uncached
//    (GroupResolver argues why a cache is the rejected stored list with a
//    timestamp on it), so a count per row would resolve every rule on every
//    render. It is one explicit request, for one group, where somebody asked.
//
// `/api/group-rules` is a SUBSET of `/api/routing-rules`: the kinds that can
// answer without a document. Two endpoints over one registry rather than one
// endpoint with a flag, so each picker reads the list it should draw.
//
// The preview of an UNSAVED rule is gated on `groups:write`, tighter than the
// rest of the reads: it resolves an arbitrary rule the caller composed, so a
// reader who may only see existing definitions cannot probe the organisation by
// inventing new ones. Registered BEFORE `/{id}` so the literal path wins — the
// router matches in registration order — though `preview` could not match
// `{id:\d+}` in any case.
$userGroupsHandler = new \Whity\Api\UserGroupsApiHandler(
    $db->getPdo(),
    $userGroupRepository,
    $groupResolver,
    $routingRuleRegistry,
    $settingsService,
    $roleChecker,
    $serverLabels,
    // Only the DELETE is audited, and only because its consequence surfaces
    // later and elsewhere — see the handler's `destroy()`.
    $auditLogger
);
$router->register('GET',    '/api/group-rules',                    [$userGroupsHandler, 'rules'],         null, null, CorePermissions::GROUPS_READ);
$router->register('GET',    '/api/user-groups',                    [$userGroupsHandler, 'index'],         null, null, CorePermissions::GROUPS_READ);
$router->register('GET',    '/api/user-groups/usage',              [$userGroupsHandler, 'usage'],         null, null, CorePermissions::GROUPS_READ);
$router->register('POST',   '/api/user-groups/preview',            [$userGroupsHandler, 'previewDraft'],  null, null, CorePermissions::GROUPS_WRITE);
$router->register('POST',   '/api/user-groups',                    [$userGroupsHandler, 'create'],        null, null, CorePermissions::GROUPS_WRITE);
$router->register('GET',    '/api/user-groups/{id:\d+}/preview',   [$userGroupsHandler, 'preview'],       null, null, CorePermissions::GROUPS_READ);
$router->register('GET',    '/api/user-groups/{id:\d+}',           [$userGroupsHandler, 'show'],          null, null, CorePermissions::GROUPS_READ);
$router->register('PATCH',  '/api/user-groups/{id:\d+}',           [$userGroupsHandler, 'update'],        null, null, CorePermissions::GROUPS_WRITE);
$router->register('DELETE', '/api/user-groups/{id:\d+}',           [$userGroupsHandler, 'destroy'],       null, null, CorePermissions::GROUPS_WRITE);

// 13a-nonies-quinquies. DOCUMENT ROUTE TEMPLATES (#1027) — the reusable,
// BRANCHING flow designs the node-based editor edits. Migration 112 named this
// seam ("a `document_route_templates` / `document_route_template_steps` pair")
// and migration 120 takes it.
//
// A template is to a route what `document_templates` is to `documents`: the
// thing DESIGNED, with a different lifetime from the thing that HAPPENED. The
// append-only trail hangs off the second and cannot be reached from here at all.
//
// Three things about this surface are deliberate:
//
//  - THE GRAPH HAS ITS OWN VERB. `PATCH /{id}` renames; `PUT /{id}/graph`
//    replaces the canvas. They are different acts by different people at
//    different moments, and folding them would make every rename send the whole
//    graph back — with an omitted `steps` indistinguishable from an author who
//    meant to clear it.
//
//  - THERE IS NO PREVIEW ROUTE. "How many people does this node reach?" is
//    already answered exactly by `POST /api/user-groups/preview` (#1003), which
//    the editor calls per node. A second one here would be a second
//    implementation of the resolver's semantics, free to drift.
//
//  - NOTHING INSTANTIATES A TEMPLATE ONTO A DOCUMENT. That needs the engine to
//    follow verdict edges (#1014), and a route that "applied" a branching design
//    today would flatten it into a linear one — silently doing less than the
//    canvas draws, which is the failure this whole subsystem is written against.
//    Filed, with migration 112's own seam (`template_id` + a `template_name`
//    snapshot on `document_routes`), rather than half-built.
//
// Reading a design and DESIGNING one are separate permissions on purpose: a
// clerk who may send a form onward should not thereby be able to rewrite where
// every form goes. `/graph` is registered before `/{id}` for the same reason
// `/preview` is above — the router matches in registration order.
// $routeTemplateRepository is constructed above, beside the routing handler that
// also needs it (#1031).
$routeTemplateGraph = new \Whity\Core\Document\RouteTemplate\RouteTemplateGraph(
    $routingRuleRegistry,
    // WHIT-921: a design may end with a final document only where PDFs can be made.
    static fn (int $tenantId): bool => $routeFinaliser->isAvailable($tenantId),
);
$routeTemplatesHandler = new \Whity\Api\DocumentRouteTemplatesApiHandler(
    $routeTemplateRepository,
    $routeTemplateGraph,
    $settingsService,
    static fn (int $tenantId): bool => $routeFinaliser->isAvailable($tenantId),
    $documentSourcesHandler,
);
$router->register('GET',    '/api/document-route-templates',                  [$routeTemplatesHandler, 'index'],         null, null, CorePermissions::ROUTE_TEMPLATES_READ);
$router->register('POST',   '/api/document-route-templates',                  [$routeTemplatesHandler, 'create'],        null, null, CorePermissions::ROUTE_TEMPLATES_WRITE);
$router->register('PUT',    '/api/document-route-templates/{id:\d+}/graph',   [$routeTemplatesHandler, 'replaceGraph'],  null, null, CorePermissions::ROUTE_TEMPLATES_WRITE);
$router->register('GET',    '/api/document-route-templates/{id:\d+}',         [$routeTemplatesHandler, 'show'],          null, null, CorePermissions::ROUTE_TEMPLATES_READ);
$router->register('PATCH',  '/api/document-route-templates/{id:\d+}',         [$routeTemplatesHandler, 'update'],        null, null, CorePermissions::ROUTE_TEMPLATES_WRITE);
$router->register('DELETE', '/api/document-route-templates/{id:\d+}',         [$routeTemplatesHandler, 'destroy'],       null, null, CorePermissions::ROUTE_TEMPLATES_WRITE);

// 13a-nonies-sexies. FORMS (migrations 127/128) — tenant-authored forms, the
// fields that compose them, and the submissions people make against them.
//
// WIRED HERE, AFTER ROUTING AND ROUTE TEMPLATES, AND THE PLACEMENT IS LOAD-
// BEARING: SubmissionIssuer takes $documentIssuer, $routeTemplateRepository and
// $documentRouter, all of which are constructed above. Registering this block
// with the other tenant-configuration subsystems higher up would reference three
// undefined variables — which passes lint, passes PHPStan, and 500s every
// request at worker boot.
//
// THE POINT OF THE SUBSYSTEM IS THE HANDOFF, NOT THE TABLES. On submit, a
// submission becomes a core DOCUMENT (DocumentIssuer::raise) and, when the form
// names a route template, that document is circulated through the EXISTING
// routing engine — so a submission inherits approvals, the inbox, QR
// verification, artifacts and row-level visibility without one line of new
// routing logic. SubmissionIssuer is where the two subsystems meet, and it uses
// the same RouteTemplateInstantiation converter DocumentRoutingApiHandler uses
// rather than a second one.
//
// THREE gates, not the usual read/write pair, because there are three audiences
// and two of them barely overlap: AUTHORING a form is organisational policy
// (`forms:manage`), FILLING ONE IN is the everyday act of the largest audience
// in the tenant (`forms:submit`), and READING what came back is a third job done
// by approvers (`forms:read`). Migration 128 grants all three by CAPABILITY —
// to whoever already holds `roles:write` or `documents:read` — rather than to
// the role literally named `admin`, which is the #834 hazard.
//
// RENDER is gated on `forms:submit`, not `forms:read`: its response carries the
// CALLER'S OWN prefilled details, so the catalogue-reading audience has no
// business receiving it and the far larger fill-it-in audience must not be
// denied it.
//
// GET /api/form-fields is the one FLAT route, and it is a read. A master-detail
// `selector` publishes into a data-bound block's `params`, which append QUERY
// params to a fixed source and cannot fill a PATH segment — so the builder's
// field table needs `?form_id=`. Every WRITE stays nested under the form, which
// is what makes `DELETE /api/forms/7/fields/42` refuse when field 42 belongs to
// form 9. See FormFieldsApiHandler for why the asymmetry is not a hole.
//
// There is deliberately no DELETE for a form and none for a submission. A form
// is what somebody's submission was an answer TO, and a submission is what
// somebody declared under their own name while other people acted on it.
// Archiving replaces the first; submitting again replaces the second.
$formRepository = new \Whity\Core\Form\FormRepository($db->getPdo());
$formFieldRepository = new \Whity\Core\Form\FormFieldRepository($db->getPdo());
$formSubmissionRepository = new \Whity\Core\Form\FormSubmissionRepository($db->getPdo());
$guidedRuns = new \Whity\Core\Form\GuidedRuns($db->getPdo());
$formRenderer = new \Whity\Core\Form\FormRenderer(
    $formFieldRepository,
    new \Whity\Core\Form\PrefillResolver($db->getPdo()),
    // WHIT-1688: whether the workspace offers the guided way.
    $settingsService,
    new \Whity\Core\Form\SuggestionResolver($db->getPdo(), new \Whity\Core\Form\PrefillResolver($db->getPdo()))
);

// The link service (migration 132). $frontendUrls->base() is the public origin,
// trimmed further up — the same value DocumentQrService is given, so a public
// form link and a QR verification link cannot disagree about where this
// deployment lives. An instance that has never been told its address still MINTS
// (the slug is what makes the endpoint reachable); it simply returns a null
// `public_url` until somebody sets APP_URL, rather than emitting a relative path
// nobody can put on a poster.
$publicFormLink = new \Whity\Core\Form\PublicFormLink(
    $frontendUrls->base(),
    $frontendUrls->link(\Whity\Core\Http\FrontendUrls::PUBLIC_FORM)
);

// FILE ATTACHMENTS (migration 134). The staging record for a file uploaded
// against a `file` field, plus the store that writes the bytes.
//
// $storageDriver is the SAME per-tenant routing driver branding and document
// artifacts use — built once in 13a-storage above and handed here rather than
// rebuilt, because two drivers built from the same settings is the split-backend
// hazard StorageDriverFactory's own docblock warns about. There is deliberately
// no storage client anywhere in the forms subsystem.
//
// $formUploadRepository is shared by the STORE (which records an upload) and by
// SubmissionIssuer (which spends one). It has to be the same table and the same
// statements: the claim is what makes a storage key not a capability, and a
// second access path is a second place for that check to be got wrong.
$formUploadRepository = new \Whity\Core\Form\FormUploadRepository($db->getPdo());
$formUploadStore = new \Whity\Core\Form\FormUploadStore($storageDriver, $formUploadRepository);

$formsHandler = new \Whity\Api\FormsApiHandler(
    $formRepository,
    $formFieldRepository,
    $formRenderer,
    $formSubmissionRepository,
    $publicFormLink,
    $storageDriver,
    $db->getPdo(),
    $documentSourcesHandler
);
$router->register('GET', '/api/forms', [$formsHandler, 'list'], null, null, CorePermissions::FORMS_READ);
$router->register('POST', '/api/forms', [$formsHandler, 'create'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('GET', '/api/forms/{id:\d+}', [$formsHandler, 'show'], null, null, CorePermissions::FORMS_READ);
$router->register('PATCH', '/api/forms/{id:\d+}', [$formsHandler, 'update'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('POST', '/api/forms/{id:\d+}/publish', [$formsHandler, 'publish'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('POST', '/api/forms/{id:\d+}/archive', [$formsHandler, 'archive'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('GET', '/api/forms/{id:\d+}/render', [$formsHandler, 'render'], null, null, CorePermissions::FORMS_SUBMIT);
// The author's own look at it, whatever its state, so `forms:manage` and not `forms:submit`.
$router->register('GET', '/api/forms/{id:\d+}/preview', [$formsHandler, 'preview'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('DELETE', '/api/forms/{id:\d+}', [$formsHandler, 'delete'], null, null, CorePermissions::FORMS_MANAGE);
// Opening and closing the PUBLIC LINK (migration 132). Ordinary tenant-scoped
// routes gated on `forms:manage` — the authoring permission, because opening a
// form to the entire internet is an act of organisational policy and the single
// most consequential thing that permission does. They are POST/DELETE on a
// sub-resource rather than a `public_enabled` key on PATCH, for the same reason
// publish and archive are endpoints: it must not be one stray key away from a
// body that meant to fix a typo, and the audit must read it as an act.
$router->register('POST', '/api/forms/{id:\d+}/public-link', [$formsHandler, 'enablePublicLink'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('PUT', '/api/forms/{id:\d+}/short-link', [$formsHandler, 'setShortLink'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('DELETE', '/api/forms/{id:\d+}/public-link', [$formsHandler, 'disablePublicLink'], null, null, CorePermissions::FORMS_MANAGE);
// Opening a form to the workspace's members is authoring, for the same reason.
$router->register('POST', '/api/forms/{id:\d+}/member-access', [$formsHandler, 'openToMembers'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('DELETE', '/api/forms/{id:\d+}/member-access', [$formsHandler, 'closeToMembers'], null, null, CorePermissions::FORMS_MANAGE);
// The picture at the top of a form (WHIT-944): an upload is authoring, so
// `forms:manage`. A drawn pattern or no banner is a PATCH of the form instead.
$formBannerHandler = new \Whity\Api\FormBannerApiHandler($formRepository, $storageDriver);
$router->register('POST', '/api/forms/{id:\d+}/banner', [$formBannerHandler, 'upload'], null, null, CorePermissions::FORMS_MANAGE);

// A form against its final document template. Writing a template also checks
// the document permissions, inside the handler.
$formDocumentFitHandler = new \Whity\Api\FormDocumentFitApiHandler(
    $formRepository,
    $formFieldRepository,
    new \Whity\Core\Document\DocumentSourceRepository($db->getPdo()),
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    $documentSourcesHandler,
    $documentPublishingHandler,
    $documentFieldRegistry,
    $roleChecker,
    $routeTemplateRepository,
);
$router->register('GET', '/api/forms/{id:\d+}/document-fit', [$formDocumentFitHandler, 'show'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('POST', '/api/forms/{id:\d+}/document-fit/template-fields', [$formDocumentFitHandler, 'addToTemplate'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('POST', '/api/forms/{id:\d+}/document-template', [$formDocumentFitHandler, 'createTemplate'], null, null, CorePermissions::FORMS_MANAGE);

$formFieldsHandler = new \Whity\Api\FormFieldsApiHandler($formRepository, $formFieldRepository);
$router->register('GET', '/api/form-fields', [$formFieldsHandler, 'listByQuery'], null, null, CorePermissions::FORMS_READ);
$router->register('GET', '/api/forms/{id:\d+}/fields', [$formFieldsHandler, 'list'], null, null, CorePermissions::FORMS_READ);
$router->register('POST', '/api/forms/{id:\d+}/fields', [$formFieldsHandler, 'create'], null, null, CorePermissions::FORMS_MANAGE);
// The whole set at once, for an editor that composes a form as one act
// rather than as a sequence of single-field calls it must sequence itself.
$router->register('PUT', '/api/forms/{id:\d+}/fields', [$formFieldsHandler, 'replace'], null, null, CorePermissions::FORMS_MANAGE);
// WHIT-1710: suggested answers of a whole form, beside its questions.
$router->register('GET', '/api/forms/{id:\d+}/suggestions', [$formFieldsHandler, 'suggestions'], null, null, CorePermissions::FORMS_READ);
$router->register('PUT', '/api/forms/{id:\d+}/suggestions', [$formFieldsHandler, 'replaceSuggestions'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('PATCH', '/api/forms/{id:\d+}/fields/{fieldId:\d+}', [$formFieldsHandler, 'update'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('DELETE', '/api/forms/{id:\d+}/fields/{fieldId:\d+}', [$formFieldsHandler, 'delete'], null, null, CorePermissions::FORMS_MANAGE);

// ATTACHING A FILE (migration 134). Gated `forms:submit` — the SAME permission
// as the submit itself, because uploading is half of answering: a grant of one
// without the other produces a person who can submit a form they cannot
// complete. MULTIPART rather than base64 JSON; FormUploadsApiHandler's docblock
// argues the trade (a 9 MB paper is a 12 MB base64 body held as two live strings
// against a 128 MB memory_limit, times eight workers).
//
// Registered ABOVE the submit route it feeds, in the order a client uses them.
$formUploadsHandler = new \Whity\Api\FormUploadsApiHandler(
    $formRepository,
    $formFieldRepository,
    $formUploadStore,
    new DatabaseSharedStore($db->getPdo()),
    $uploadRetries = new \Whity\Core\Form\UploadRetries(new DatabaseSharedStore($db->getPdo()), $formUploadRepository)
);
$router->register('POST', '/api/forms/{id:\d+}/uploads', [$formUploadsHandler, 'upload'], null, null, CorePermissions::FORMS_SUBMIT);

// WHIT-920: a submission raises no document; its route travels on the
// submission. The upload repository CLAIMS each staged upload for it (the check
// that stops a key from another tenant being attached here), and the route and
// recipient repositories find a sent-back submission the author may resubmit.
$submissionIssuer = new \Whity\Core\Form\SubmissionIssuer(
    $db->getPdo(),
    $formSubmissionRepository,
    $routeTemplateRepository,
    $documentRouter,
    $formUploadRepository,
    $routeRepository,
    $routeRecipientRepository,
    $hookManager
);
// WHIT-921: what each route's finalise step did, and the PDF it made.
$routeFinalisationRepository = new \Whity\Core\Document\Routing\RouteFinalisationRepository($db->getPdo());
$routeFinalDocumentFile = new \Whity\Core\Document\Routing\RouteFinalDocumentFile(
    $routeFinalisationRepository,
    new \Whity\Core\Document\DocumentArtifactRepository($db->getPdo()),
    $documentArtifactStore,
);
$formSubmissionsHandler = new \Whity\Api\FormSubmissionsApiHandler(
    $formRepository,
    $formFieldRepository,
    $formSubmissionRepository,
    $submissionIssuer,
    $formUploadRepository,
    $storageDriver,
    // WHIT-920: stages, outcomes and notes for the person who sent it.
    new \Whity\Core\Form\SubmissionProgress(
        $db->getPdo(),
        $routeRepository,
        $routeStepRepository,
        $routeEventRepository,
        $routeRecipientRepository,
        $settingsService,
        $routeFinalisationRepository,
    ),
    $routeFinalisationRepository,
    $routeFinalDocumentFile,
    new \Whity\Core\Form\UsualAnswerTime($db->getPdo(), $settingsService),
    new \Whity\Core\Dashboard\ListOrders($db->getPdo(), $settingsService),
);
$router->register('POST', '/api/forms/{id:\d+}/submissions', [$formSubmissionsHandler, 'submit'], null, null, CorePermissions::FORMS_SUBMIT);
// WHIT-1714: forms already sent, moved to another route: shown first, then moved.
$formRouteMovesHandler = new \Whity\Api\FormRouteMovesApiHandler(
    $formRepository,
    new \Whity\Core\Form\SubmissionRouteMoves(
        $db->getPdo(),
        new \Whity\Core\Form\FormSubmissionRepository($db->getPdo()),
        new \Whity\Core\Document\RouteTemplate\RouteTemplateRepository($db->getPdo()),
        $documentRouter,
        $routeRepository,
        $routeStepRepository,
        $routeEventRepository,
        $routeRecipientRepository,
        $settingsService,
        $auditLogger,
        // WHIT-1957: by reference, because notifications are set up further down.
        static function (int $tenantId, int $profileId, array $ids) use (&$routingNotifications): void {
            $routingNotifications?->movedTo($tenantId, $profileId, $ids);
        },
    ),
    $roleChecker,
);
$router->register('POST', '/api/forms/{id:\d+}/route-moves', [$formRouteMovesHandler, 'move'], null, null, CorePermissions::FORMS_MANAGE);
$router->register('GET', '/api/form-submissions', [$formSubmissionsHandler, 'list'], null, null, CorePermissions::FORMS_READ);
$router->register('GET', '/api/form-submissions/{id:\d+}', [$formSubmissionsHandler, 'show'], null, null, CorePermissions::FORMS_READ);
$router->register('GET', '/api/form-submissions/{id:\d+}/files/{fileId:\d+}', [$formSubmissionsHandler, 'fileContent'], null, null, CorePermissions::FORMS_READ);
// Design 3.4 (P1): a response in the automatic printout layout, and the
// Form printouts tab's live preview of unsaved theme options.
$formPrintoutService = new \Whity\Core\Form\Print\FormPrintoutService($db->getPdo(), $sourceDocumentPrinter, $entitlementService, $settingsService, $frontendUrls->link(\Whity\Core\Http\FrontendUrls::FORM_RESPONSE));
$formPrintoutsHandler = new \Whity\Api\FormPrintoutsApiHandler(
    $db->getPdo(),
    $formPrintoutService,
    $flowDocumentRenderer,
    $documentRenderMeters,
    // #2243: the theme preview prints a real response, so it needs forms:read too.
    static function (\Whity\Core\Request $request, int $tenantId) use ($roleChecker): bool {
        $profileId = is_object($request->user) && isset($request->user->profile_id) && is_int($request->user->profile_id)
            ? $request->user->profile_id
            : null;

        return $profileId !== null && $roleChecker->hasPermissionForProfile($profileId, CorePermissions::FORMS_READ, $tenantId);
    },
    // WHIT-1712: somebody only asked for an opinion doesn't read what the office recorded.
    static function (\Whity\Core\Request $request, int $tenantId, int $submissionId) use (&$routeOpinions): bool {
        $profileId = is_object($request->user) && isset($request->user->profile_id) && is_int($request->user->profile_id)
            ? $request->user->profile_id
            : null;

        return $profileId === null
            || ($routeOpinions?->isOnlyReviewer($tenantId, \Whity\Core\Form\FormSubmissionRouteSubject::TYPE, $submissionId, $profileId) ?? true);
    },
);
$router->register('GET', '/api/form-submissions/{id:\d+}/printout', [$formPrintoutsHandler, 'submission'], null, null, CorePermissions::FORMS_READ);
$router->register('POST', '/api/document-themes/form-printout-preview', [$formPrintoutsHandler, 'themePreview'], null, null, CorePermissions::DOCUMENTS_THEMES);
// #2864: a blocks screen as a dated PDF snapshot. Any signed-in person; the
// screen is the gate: the handler prints only a blocks screen the
// frontend-features gate serves this caller, and only what the person's own
// session showed on it.
$screenPrintHandler = new \Whity\Api\ScreenPrintApiHandler(
    static function (\Whity\Core\Request $request) use ($frontendFeaturesHandler): array {
        $served = $frontendFeaturesHandler->list($request);
        if ($served->getStatusCode() !== 200) {
            return [];
        }
        $decoded = json_decode($served->getBody(), true);

        return is_array($decoded) && is_array($decoded['data'] ?? null) ? array_values(array_filter($decoded['data'], 'is_array')) : [];
    },
    new \Whity\Core\Document\Print\ScreenSnapshotPrinter(new \Whity\Core\Document\Print\ScreenPrintLabels($serverLabels)),
    $flowDocumentRenderer,
    static function (int $profileId, int $tenantId) use ($db): string {
        $stmt = $db->getPdo()->prepare(
            'SELECT p.display_name FROM profiles p JOIN memberships m ON m.profile_id = p.id AND m.tenant_id = :tenant_id WHERE p.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $profileId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && trim($name) !== '' ? trim($name) : '—';
    },
    static fn (int $tenantId): string => (new \Whity\Core\Document\Print\WorkspaceName($db->getPdo()))->of($tenantId) ?? '',
    static function (int $tenantId) use ($settingsService): \DateTimeZone {
        $zone = (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC');
        try {
            return new \DateTimeZone($zone !== '' ? $zone : 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    },
    $documentRenderMeters,
    // WHIT-1708: a workspace whose theme has an official page frame prints its screens in it.
    frame: $documentIssuing->framed(...),
);
$router->register('POST', '/api/screens/{featureId:[a-z0-9-]+}/print', [$screenPrintHandler, 'print'], null);
// What the responses add up to, and the export. `forms:read`, which reads these rows anyway.
$formResponsesHandler = new \Whity\Api\FormResponsesApiHandler(
    $formRepository,
    $formFieldRepository,
    $formSubmissionRepository,
    $auditLogger,
    new \Whity\Core\Form\UnfinishedForms($db->getPdo(), $formFieldRepository)
);
$router->register('GET', '/api/forms/{id:\d+}/responses/summary', [$formResponsesHandler, 'summary'], null, null, CorePermissions::FORMS_READ);
// WHIT-1762: who started and has not sent it, as numbers; and the reminder email's stop link.
$router->register('GET', '/api/forms/{id:\d+}/unfinished', [$formResponsesHandler, 'unfinished'], null, null, CorePermissions::FORMS_READ);
$router->register('POST', '/api/public/form-reminders/{token:[a-f0-9]{64}}/stop', [new \Whity\Api\FormRemindersApiHandler($db->getPdo(), new DatabaseSharedStore($db->getPdo())), 'stop'], null);
$router->register('GET', '/api/forms/{id:\d+}/responses/export', [$formResponsesHandler, 'export'], null, null, CorePermissions::FORMS_READ);
// Only ever the caller's own rows — the ROUTE decides whose, not a query param,
// so no client can widen it. No permission: the rows already name exactly one
// person, so a tenant-wide permission has nothing left to decide (migration 113's
// "being a recipient IS the authorization"), and a member who filled in a form
// opened to them holds none.
$router->register('GET', '/api/me/form-submissions', [$formSubmissionsHandler, 'listMine'], null);
$router->register('GET', '/api/me/form-submissions/{id:\d+}', [$formSubmissionsHandler, 'showMine'], null);
$router->register('GET', '/api/me/form-submissions/{id:\d+}/files/{fileId:\d+}', [$formSubmissionsHandler, 'myFileContent'], null);
// WHIT-921: the final document a submission's route made, when the form lets the applicant have it.
$router->register('GET', '/api/me/form-submissions/{id:\d+}/final-document', [$formSubmissionsHandler, 'myFinalDocument'], null);
// WHIT-920: the author changes a submission the route sent back to them, and
// sends it again. No permission, like the reads above: the route decides whose,
// and the handler refuses unless the route is waiting for this person's changes.
$router->register('PUT', '/api/me/form-submissions/{id:\d+}', [$formSubmissionsHandler, 'resubmitMine'], null);
// WHIT-2110: what they have changed in it and not sent yet. Only theirs, never an app's.
$formSubmissionChangesHandler = new \Whity\Api\FormSubmissionChangesApiHandler(
    $db->getPdo(),
    $formSubmissionRepository,
    $formFieldRepository,
    new \Whity\Core\Form\SubmissionChanges($db->getPdo()),
    $submissionIssuer,
    new \Whity\Core\Form\UnsentFiles($formUploadRepository),
    $formUploadRepository
);
$router->register('GET', '/api/me/form-submissions/{id:\d+}/changes', [$formSubmissionChangesHandler, 'show'], null);
$router->register('PUT', '/api/me/form-submissions/{id:\d+}/changes', [$formSubmissionChangesHandler, 'save'], null);
$router->register('DELETE', '/api/me/form-submissions/{id:\d+}/changes', [$formSubmissionChangesHandler, 'delete'], null);

// WHIT-1858: what waits for the caller on the easy review pages; empty until a template has them on.
$guidedReviewEmail = new \Whity\Core\Document\RouteTemplate\GuidedReviewEmail(
    $db->getPdo(),
    new \Whity\Core\Document\RouteTemplate\GuidedReview($routeTemplateRepository),
    $routeRepository,
    $routeStepRepository,
    $routeEdgeRepository,
    $formFieldRepository,
    $profileEmailRepository,
    $brandedEmailSender,
    $frontendUrls->base(),
    new \Whity\Core\Notification\NotificationRepository($db->getPdo()),
);
// WHIT-1866: certificates signed by hand, and the email that tells the applicant theirs is ready.
$routeCertificates = new \Whity\Core\Document\RouteTemplate\RouteCertificates(
    $db->getPdo(),
    new \Whity\Core\Document\RouteTemplate\RouteCertificateRepository($db->getPdo()),
    $routeRepository,
    $routeEventRepository,
    $routeRecipientRepository,
    $routeFinalisationRepository,
    $formSubmissionRepository,
    $roleChecker,
    new \Whity\Core\Form\CertificateReadyEmail($db->getPdo(), $guidedReviewEmail, $profileEmailRepository, $brandedEmailSender, $frontendUrls->base()),
    $auditLogger,
);
// WHIT-920 (#1724). ROUTES BY SUBJECT. A route on a form submission has no
// document, so the document routes cannot reach it; these read and act on a
// route whatever it travels on. Session-gated with no permission, like the
// document routes: being reached by the route is the authorization, and the
// handler 404s everybody else. The document routes are unchanged.
// WHIT-1712: opinions a coordinator asks for while a form submission is on their step.
$routeOpinionRepository = new \Whity\Core\Document\Opinion\RouteOpinionRepository($db->getPdo());
$routeOpinions = new \Whity\Core\Document\Opinion\RouteOpinions(
    $db->getPdo(),
    $routeOpinionRepository,
    $routeRepository,
    $routeStepRepository,
    $routeRecipientRepository,
    $routeSubjectRegistry,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
    null,
    $auditLogger,
);
$routesHandler = new \Whity\Api\RoutesApiHandler(
    $db->getPdo(),
    $routeRepository,
    $routeStepRepository,
    $routeEventRepository,
    $routeRecipientRepository,
    $routeEdgeRepository,
    $documentRouter,
    $routeSubjectRegistry,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
    $documentRepository,
    $documentVisibilityPolicy,
    $roleChecker,
    $formSubmissionsHandler,
    $routeFinalisationRepository,
    $routeFinalDocumentFile,
    $routeFinaliser,
    $routeOpinions,
    new \Whity\Core\Document\RouteTemplate\GuidedReview($routeTemplateRepository),
    $routeCertificates,
    $serverLabels,
    $auditLogger,
    $hookManager,
);
$router->register('GET',  '/api/routes',                                        [$routesHandler, 'bySubject'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/actions',                  [$routesHandler, 'act'],       null);
// WHIT-1856: who gets it next, who has it now, and whether the caller can take it back.
$router->register('GET',  '/api/routes/{routeId:\d+}/where',                    [$routesHandler, 'where'],     null);
// WHIT-2118: an administrator gives a step nobody can answer to somebody. The handler checks who may.
$router->register('GET',  '/api/routes/{routeId:\d+}/move-to',                  [$routesHandler, 'moveChoices'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/move-to',                  [$routesHandler, 'moveTo'],    null);
// WHIT-2132: or ends what was sent back to somebody who is gone.
$router->register('POST', '/api/routes/{routeId:\d+}/end',                      [$routesHandler, 'end'],       null);
$guidedReviewEmail->subscribe($hookManager);
// Subscribed further down, beside the other emails of a form.
$formSentBackEmail = new \Whity\Core\Form\FormSentBackEmail($db->getPdo(), $profileEmailRepository, $brandedEmailSender, $frontendUrls->base(), $guidedReviewEmail);
$formDecisionEmail = new \Whity\Core\Form\FormDecisionEmail($db->getPdo(), $profileEmailRepository, $brandedEmailSender, $settingsService, $frontendUrls->base(), $documentArtifactStore, new DatabaseSharedStore($db->getPdo()), $guidedReviewEmail);
$guidedDecision = new \Whity\Core\Document\RouteTemplate\GuidedDecision(
    $guidedReviewEmail,
    new \Whity\Core\Document\RouteTemplate\RouteCertificateRepository($db->getPdo()),
    $routeStepRepository,
    $routeEventRepository,
    $routeRecipientRepository,
    $formDecisionEmail,
);
$guidedReviewList = new \Whity\Core\Document\RouteTemplate\GuidedReviewList(
    $db->getPdo(),
    $routeStepRepository,
    $routeEdgeRepository,
    $routeRecipientRepository,
    $formFieldRepository,
);
$guidedReviewsHandler = new \Whity\Api\GuidedReviewsApiHandler($guidedReviewList, $guidedReviewEmail, $documentRouter, new \Whity\Core\Document\RouteTemplate\GuidedSendBack(
    $guidedReviewEmail,
    $routeStepRepository,
    $routeRecipientRepository,
    $formSentBackEmail,
), $guidedDecision, $routeCertificates, new \Whity\Core\Document\RouteTemplate\ReviewSettled(
    $db->getPdo(),
    $routeOpinionRepository,
    $routeEventRepository,
    new \Whity\Core\Document\Routing\RouteSubjectVersionRepository($db->getPdo()),
), $routeRecipientRepository, new \Whity\Core\Document\RouteTemplate\ReviewPapers(
    $db->getPdo(),
    $guidedReviewEmail,
    $routeStepRepository,
    $routeRecipientRepository,
    $routeOpinionRepository,
    $routeSubjectRegistry,
    $formSubmissionRepository,
    $formFieldRepository,
    $formPrintoutService,
), new \Whity\Api\PdfResponse($flowDocumentRenderer, $documentRenderMeters, $documentRenderClient));
$router->register('GET',  '/api/me/reviews',                                    [$guidedReviewsHandler, 'mine'], null);
$router->register('GET',  '/api/me/reviews/all',                                [$guidedReviewsHandler, 'all'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/settled',                  [$guidedReviewsHandler, 'settled'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/pass-on',                  [$guidedReviewsHandler, 'passOn'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/send-back',                [$guidedReviewsHandler, 'sendBack'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/decide',                   [$guidedReviewsHandler, 'decide'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/certificate',              [$guidedReviewsHandler, 'certificate'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/certificate',              [$guidedReviewsHandler, 'certificateReady'], null);
// WHIT-2156: whether it is printed and signed, the certificate before it is issued, and a review on paper.
$router->register('POST', '/api/routes/{routeId:\d+}/certificate/paper',        [$guidedReviewsHandler, 'certificatePaper'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/certificate/preview',      [$guidedReviewsHandler, 'certificatePreview'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/paper',                    [$guidedReviewsHandler, 'onPaper'], null);
// WHIT-1863: whom to ask for an opinion, the email they get, and an invited person's reminder.
$guidedAskingHandler = new \Whity\Api\GuidedAskingApiHandler(new \Whity\Core\Document\RouteTemplate\GuidedAsking(
    $db->getPdo(),
    new \Whity\Core\Document\RouteTemplate\GuidedReview($routeTemplateRepository),
    $routeOpinions,
    $routeRepository,
    $routeStepRepository,
    $routeEdgeRepository,
), $invitationsHandler, $roleChecker, $guidedReviewList, $routeOpinions);
$router->register('GET',  '/api/routes/{routeId:\d+}/ask',                      [$guidedAskingHandler, 'page'], null);
// WHIT-2173: the same about several applications at once.
$router->register('GET',  '/api/me/reviews/ask',                                [$guidedAskingHandler, 'several'], null);
$router->register('GET',  '/api/me/reviews/ask/people',                         [$guidedAskingHandler, 'severalPeople'], null);
$router->register('POST', '/api/me/reviews/ask',                                [$guidedAskingHandler, 'askSeveral'], null);
$router->register('POST', '/api/me/reviews/ask/take-back',                      [$guidedAskingHandler, 'takeBack'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/ask/invitations/{id:\d+}/remind', [$guidedAskingHandler, 'remind'], null);
// WHIT-1862: their own notes beside the answers, which nobody else can read.
$reviewNotes = new \Whity\Core\Document\RouteTemplate\ReviewNotes(
    $db->getPdo(),
    new \Whity\Core\Document\RouteTemplate\GuidedReview($routeTemplateRepository),
    $routeRepository,
    $routeStepRepository,
    $routeEdgeRepository,
    $routeRecipientRepository,
);
$reviewNotes->subscribe($hookManager);
$routeOpinions->whenAnswered($reviewNotes->markUsed(...));
$reviewNotesHandler = new \Whity\Api\ReviewNotesApiHandler($reviewNotes);
$router->register('GET',  '/api/routes/{routeId:\d+}/notes',                    [$reviewNotesHandler, 'mine'], null);
$router->register('PUT',  '/api/routes/{routeId:\d+}/notes',                    [$reviewNotesHandler, 'write'], null);
// WHIT-2156: a question to the applicant about one answer, without sending the application back.
$routeQuestions = new \Whity\Core\Document\Question\RouteQuestions(
    $db->getPdo(),
    new \Whity\Core\Document\RouteTemplate\GuidedReview($routeTemplateRepository),
    $routeRepository,
    $routeStepRepository,
    $routeEdgeRepository,
    $routeRecipientRepository,
);
$routeQuestionsHandler = new \Whity\Api\RouteQuestionsApiHandler($routeQuestions);
$router->register('GET',  '/api/routes/{routeId:\d+}/questions',                [$routeQuestionsHandler, 'list'],  null);
$router->register('POST', '/api/routes/{routeId:\d+}/questions',                [$routeQuestionsHandler, 'ask'],   null);
$router->register('POST', '/api/route-questions/{id:\d+}/messages',             [$routeQuestionsHandler, 'write'], null);
$router->register('POST', '/api/route-questions/{id:\d+}/close',                [$routeQuestionsHandler, 'close'], null);
// WHIT-1712: session-gated the same way: holding the step lets a person ask,
// being asked lets a person answer, and everybody else gets a 404.
$routeOpinionsHandler = new \Whity\Api\RouteOpinionsApiHandler($routeOpinions, $roleChecker);
$router->register('GET',  '/api/routes/{routeId:\d+}/opinions',                [$routeOpinionsHandler, 'list'],   null);
$router->register('POST', '/api/routes/{routeId:\d+}/opinions',                [$routeOpinionsHandler, 'ask'],    null);
$router->register('POST', '/api/route-opinions/{id:\d+}/cancel',               [$routeOpinionsHandler, 'cancel'], null);
$router->register('POST', '/api/route-opinions/{id:\d+}/note',                 [$routeOpinionsHandler, 'note'],   null);
$router->register('POST', '/api/route-opinions/{id:\d+}/answer',               [$routeOpinionsHandler, 'answer'], null);
$router->register('GET',  '/api/routes/{routeId:\d+}/files/{fileId:\d+}',      [$routesHandler, 'file'],      null);
// WHIT-921: the PDF a route's finalise step made, for somebody who may read the route.
$router->register('GET',  '/api/routes/{routeId:\d+}/final-document',           [$routesHandler, 'finalDocument'], null);
// WHIT-921: another try at a final document, for somebody who may manage the route (checked in the handler).
$router->register('POST', '/api/routes/{routeId:\d+}/final-document/retry',     [$routesHandler, 'retryFinalDocument'], null);
$formSubmissionWithdrawalHandler = new \Whity\Api\FormSubmissionWithdrawalApiHandler(
    $db->getPdo(),
    $formSubmissionRepository,
    $documentRepository,
    $documentWithdrawal,
    $auditLogger,
    // WHIT-920: a submission routed on itself closes its own routes' items.
    $routeRepository,
    $routeRecipientRepository,
    $routeEventRepository,
    $hookManager
);
$router->register('POST', '/api/me/form-submissions/{id:\d+}/withdraw', [$formSubmissionWithdrawalHandler, 'withdraw'], null);

// A FORM OPENED TO THE WORKSPACE'S MEMBERS (migration 198). No permission, like the
// inbox: being an active member, on a form somebody with `forms:manage` opened, is the
// authorization, and the handler checks both. Nothing is open until somebody opens it.
$memberFormsHandler = new \Whity\Api\MemberFormsApiHandler(
    $db->getPdo(),
    $formRepository,
    $formFieldRepository,
    $formRenderer,
    $submissionIssuer,
    $formUploadsHandler
);
// WHIT-1707: a form testing the guided way, who got which version and how long it took.
$formGuidedTestHandler = new \Whity\Api\FormGuidedTestApiHandler(
    $db->getPdo(),
    $formRepository,
    $formFieldRepository,
    $guidedRuns,
    $roleChecker,
    $settingsService
);
$router->register('POST', '/api/me/forms/{id:\d+}/guided-test', [$formGuidedTestHandler, 'report'], null);
$router->register('GET', '/api/forms/{id:\d+}/guided-test', [$formGuidedTestHandler, 'results'], null, null, CorePermissions::FORMS_READ);
$formDraftsHandler = new \Whity\Api\FormDraftsApiHandler(
    $db->getPdo(),
    $formRepository,
    $formFieldRepository,
    new \Whity\Core\Form\FormDraftRepository($db->getPdo()),
    $roleChecker,
    $formUploadRepository
);
$router->register('GET', '/api/me/form-drafts', [$formDraftsHandler, 'list'], null);
$router->register('GET', '/api/me/forms/{id:\d+}/draft', [$formDraftsHandler, 'show'], null);
$router->register('PUT', '/api/me/forms/{id:\d+}/draft', [$formDraftsHandler, 'save'], null);
$router->register('DELETE', '/api/me/forms/{id:\d+}/draft', [$formDraftsHandler, 'delete'], null);
$router->register('GET', '/api/me/forms', [$memberFormsHandler, 'list'], null);
$router->register('GET', '/api/me/forms/{id:\d+}/render', [$memberFormsHandler, 'render'], null);
$router->register('POST', '/api/me/forms/{id:\d+}/uploads', [$memberFormsHandler, 'upload'], null);
$router->register('POST', '/api/me/forms/{id:\d+}/submissions', [$memberFormsHandler, 'submit'], null);

// THE PUBLIC END (migration 132). Unauthenticated by construction — the person
// filling in an external application has no account and the whole point is that
// they do not need one.
//
// Registered with NO permission and NO role, which in this router means
// "unprotected" (RbacMiddleware fails open on a route with neither). That is
// only half the story and the other half is NOT here: a route the router leaves
// unprotected is still refused with a 401 by EnforceTenantIsolation unless the
// path is on its public list, so these two paths are added there as ANCHORED
// PATTERNS — never an open `/api/v1/public/` prefix, which would make the next
// route anybody adds beneath it public by default. That is the lesson
// `/api/v1/translations/` records in that file, and this is the surface where
// the mistake would be worst.
//
// A separate handler from FormsApiHandler on purpose: this one is constructed
// with no RoleChecker, no visibility policy and no permission resolver of any
// kind, and it holds NOTHING that can change a form's state. The structural half
// of "an anonymous caller cannot open, close, edit or publish a form" is that
// the class reachable without a session has no collaborator that could.
//
// The SAME SubmissionIssuer the authenticated path uses, not a reduced copy: a
// public submission circulates through the existing routing engine exactly as
// an internal one does (WHIT-920: on the submission, with no document yet). The caller cannot choose the
// route template — it lives on the FORM, set only by `forms:manage` — so there
// is no arbitrary flow for an unauthenticated caller to inject work into. See
// PublicFormsApiHandler's docblock, point 6.
$publicFormsHandler = new \Whity\Api\PublicFormsApiHandler(
    $formRepository,
    $formFieldRepository,
    $submissionIssuer,
    new DatabaseSharedStore($db->getPdo()),
    // The SAME store the authenticated path uses. An anonymous upload differs
    // only in its ceiling, its throttle and its null uploader — none of which is
    // a reason for a second storage path.
    $formUploadStore,
    // WHIT-1040: whether the workspace's plan removes "Built on Whity".
    new \Whity\Core\Branding\BrandingService($settingsService, entitlements: $entitlementService),
    // READINESS TM-20: the same bot check booking and chat use.
    $publicFormBotCheck,
    // WHIT-1443 (AP.20): a booking's intake link records the booking.
    new \Whity\Core\Calendar\IntakeForms($db->getPdo(), ''),
    // WHIT-1546: which addresses the workspace accepts, for a sign-in form.
    new \Whity\Core\Signup\WorkspaceSignupSettings($db->getPdo()),
    // WHIT-1617: whether a sign-in form asks for an email and a code.
    $settingsService,
    // WHIT-1707: which version a visitor is given while a form tests the guided way.
    $guidedRuns,
    // WHIT-2180: who reads a problem reported on the form's page.
    new \Whity\Core\Branding\TenantHostRepository($db->getPdo()),
    $uploadRetries,
);
$publicFormKeysHandler = new \Whity\Api\PublicFormKeysApiHandler(
    $publicFormKeyRepository,
    $publicFormBotCheck,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger ?? null,
);
$router->register('GET', '/api/public-form-keys', [$publicFormKeysHandler, 'index'], null, null, CorePermissions::PUBLIC_FORM_KEYS_MANAGE);
$router->register('POST', '/api/public-form-keys', [$publicFormKeysHandler, 'issue'], null, null, CorePermissions::PUBLIC_FORM_KEYS_MANAGE);
$router->register('PATCH', '/api/public-form-keys/{id:\d+}', [$publicFormKeysHandler, 'update'], null, null, CorePermissions::PUBLIC_FORM_KEYS_MANAGE);
$router->register('POST', '/api/public-form-keys/{id:\d+}/revoke', [$publicFormKeysHandler, 'revoke'], null, null, CorePermissions::PUBLIC_FORM_KEYS_MANAGE);
$router->register('GET', '/api/public/plugin-forms/{key}', [$publicFormKeysHandler, 'config'], null);

$router->register('GET', '/api/public/forms/{slug}', [$publicFormsHandler, 'render'], null);
// AN ANONYMOUS UPLOAD (migration 134). `file` fields used to be stripped from
// the public surface on the grounds that every upload route was gated, so a
// stranger could not produce a reference — true about the platform, not about
// the field. A file input asks the tenant's data NOTHING, so unlike the person
// and unit pickers beside it, it is not an oracle. This route is what removed
// the premise; PublicFormView::isPubliclyAnswerable() carries the argument and
// PublicFormsApiHandler point 7 carries the bounds (a tighter per-IP ceiling
// than the submit, a per-form ceiling, HALF the authenticated size limit, a
// sniffed content-type allow-list, and the retention sweep).
//
// Added to EnforceTenantIsolation's public list as its own anchored pattern —
// never as an open `/api/v1/public/` prefix, which is the lesson recorded beside
// the other two.
$router->register('POST', '/api/public/forms/{slug}/uploads', [$publicFormsHandler, 'upload'], null);
$router->register('POST', '/api/public/forms/{slug}/submissions', [$publicFormsHandler, 'submit'], null);
$router->register('POST', '/api/public/forms/{slug}/guided-test', [$publicFormsHandler, 'guidedTest'], null);

// 13a-nonies-quater. Routing's recipients registered as an #881 INBOX SOURCE —
// not a surface of their own. The `document_route_recipients` table IS an inbox,
// and a second inbox endpoint beside the notification one would leave a person
// receiving work from several systems with several correct lists whose union
// exists nowhere.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Inbox\InboxSourceRegistry::CORE_DOCUMENT_ROUTING,
    // WHIT-920: the settings say whether a form's sender sees who reviewed it.
    new \Whity\Core\Document\Routing\DocumentRoutingInboxSource($routeRecipientRepository, $settingsService, new \Whity\Core\Form\SubmissionNames($db->getPdo()))
);
// WHIT-1712: opinions the person was asked for.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Document\Opinion\OpinionsInboxSource::KEY,
    new \Whity\Core\Document\Opinion\OpinionsInboxSource($routeOpinionRepository, new \Whity\Core\Form\SubmissionNames($db->getPdo()))
);
$meInboxHandler = new \Whity\Api\MeInboxApiHandler(
    $tokenValidator,
    $inboxSourceRegistry,
    static fn (): array => \Whity\Core\Navigation\HiddenNavIds::all($settingsService),
);
// Session-gated, unpermissioned, like the other /api/me surfaces: an inbox row
// already names exactly one person.
$router->register('GET', '/api/me/inbox/sources', [$meInboxHandler, 'sources'], null);
$router->register('GET', '/api/me/inbox',         [$meInboxHandler, 'list'],    null);
// #881, ADR 0016: every source as one list, urgent first then newest, keyset-paged.
$router->register('GET', '/api/me/inbox/merged',  [$meInboxHandler, 'merged'],  null);

// WHIT-783: one search across documents, forms, people, units and plugin
// records that opted in, for the "search records" MCP tool and ⌘K. Session-
// gated and unpermissioned at the route: each record type is searched only when
// the caller holds that type's list permission. Plugin types are read from the
// registry on each search, so types registered at plugin load are included.
$searchPdo = $db->getPdo();
$searchHandler = new \Whity\Api\SearchApiHandler(
    new \Whity\Core\Search\SearchService(
        static fn (): array => array_merge(
            \Whity\Core\Search\CoreSearchSources::all(
                $searchPdo,
                $branchAccess,
                static fn (int $tenantId): \DateTimeZone => \Whity\Core\Calendar\CalendarSettings::fromSettings($settingsService->effective($tenantId))->zone,
            ),
            \Whity\Core\Search\DataTypeSearchSource::fromRegistry(
                $searchPdo,
                $dataTypeRegistry,
                static fn (string $plugin): bool => $codePluginActivation->isVisible($plugin),
            ),
        ),
    ),
    $roleChecker,
    $searchPdo,
    new DatabaseSharedStore($searchPdo, relaxedCounterCommits: true),
);
$router->register('GET', '/api/search',       [$searchHandler, 'search'], null);
$router->register('GET', '/api/search/types', [$searchHandler, 'types'],  null);

// 13a-nonies-quinquies. Per-user collections (#978), and the star that is one
// of them under a well-known key. Gated on documents:read rather than a
// permission of their own: a collection is invisible to everyone but its owner
// and confers nothing, so a `documents:organize` nobody would ever revoke
// separately would be a second name for the permission beside it. See
// DocumentCollectionsApiHandler.
$documentCollectionsHandler = new \Whity\Api\DocumentCollectionsApiHandler(
    $documentCollectionRepository,
    $documentRepository,
    $documentVisibilityPolicy,
    $roleChecker
);
$router->register('GET',    '/api/document-collections',                                       [$documentCollectionsHandler, 'list'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/document-collections',                                       [$documentCollectionsHandler, 'create'],         null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PATCH',  '/api/document-collections/{id:\d+}',                              [$documentCollectionsHandler, 'update'],         null, null, CorePermissions::DOCUMENTS_READ);
$router->register('DELETE', '/api/document-collections/{id:\d+}',                              [$documentCollectionsHandler, 'delete'],         null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PUT',    '/api/document-collections/{id:\d+}/documents/{documentId:\d+}',   [$documentCollectionsHandler, 'addDocument'],    null, null, CorePermissions::DOCUMENTS_READ);
$router->register('DELETE', '/api/document-collections/{id:\d+}/documents/{documentId:\d+}',   [$documentCollectionsHandler, 'removeDocument'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PUT',    '/api/documents/{id:\d+}/star',                                    [$documentCollectionsHandler, 'star'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('DELETE', '/api/documents/{id:\d+}/star',                                    [$documentCollectionsHandler, 'unstar'],         null, null, CorePermissions::DOCUMENTS_READ);

// 13a-octies. Per-tenant starter document/label seeding (WC-515 REMAINING #3)
// is NOT registered here any more, and the move is the fix for #1012.
//
// It was a `tenant.created` listener registered at this entry point, which meant
// it fired for tenants created by an HTTP request and for no others. The Default
// Tenant is created by the CLI seeder, which exits this file at the command
// dispatch hundreds of lines above and never reaches this line — so the one
// tenant every fresh install actually opens the designer in was the only one
// that opened it empty.
//
// Starters are now a {@see \Whity\Core\Tenant\TenantProvisioningStep} run by
// {@see \Whity\Core\Tenant\TenantProvisioner}, which every creation path goes
// through, seeder included. `tenant.created` keeps announcing the fact to audit
// and to plugins; it is no longer what core provisioning secretly hangs off.

// 13b-ter. Native taxonomy/tagging API (WC-621): a domain-neutral tagging
// primitive. Tenant-scoped, RBAC-gated CRUD for tag groups + tags, plus a
// polymorphic tag<->entity association surface (entity_type is an opaque
// plugin-supplied string, so ANY resource is taggable). Reads require tags:read,
// writes require tags:manage; every query binds tenant_id.
$tagGroupRepository = new \Whity\Core\Taxonomy\TagGroupRepository($db->getPdo());
$tagRepository = new \Whity\Core\Taxonomy\TagRepository($db->getPdo());
$entityTagRepository = new \Whity\Core\Taxonomy\EntityTagRepository($db->getPdo());

$tagGroupsHandler = new \Whity\Api\TagGroupsApiHandler($tagGroupRepository, $roleChecker, $auditLogger);
$router->register('GET',    '/api/tag-groups',          [$tagGroupsHandler, 'list'],   null, null, CorePermissions::TAGS_READ);
$router->register('POST',   '/api/tag-groups',          [$tagGroupsHandler, 'create'], null, null, CorePermissions::TAGS_MANAGE);
$router->register('GET',    '/api/tag-groups/{id:\d+}', [$tagGroupsHandler, 'show'],   null, null, CorePermissions::TAGS_READ);
$router->register('PATCH',  '/api/tag-groups/{id:\d+}', [$tagGroupsHandler, 'update'], null, null, CorePermissions::TAGS_MANAGE);
$router->register('DELETE', '/api/tag-groups/{id:\d+}', [$tagGroupsHandler, 'delete'], null, null, CorePermissions::TAGS_MANAGE);

$tagsHandler = new \Whity\Api\TagsApiHandler($tagRepository, $tagGroupRepository, $roleChecker, $auditLogger);
$router->register('GET',    '/api/tags',          [$tagsHandler, 'list'],   null, null, CorePermissions::TAGS_READ);
$router->register('POST',   '/api/tags',          [$tagsHandler, 'create'], null, null, CorePermissions::TAGS_MANAGE);
$router->register('GET',    '/api/tags/{id:\d+}', [$tagsHandler, 'show'],   null, null, CorePermissions::TAGS_READ);
$router->register('PATCH',  '/api/tags/{id:\d+}', [$tagsHandler, 'update'], null, null, CorePermissions::TAGS_MANAGE);
$router->register('DELETE', '/api/tags/{id:\d+}', [$tagsHandler, 'delete'], null, null, CorePermissions::TAGS_MANAGE);

$entityTagsHandler = new \Whity\Api\EntityTagsApiHandler($entityTagRepository, $tagRepository, $roleChecker);
$router->register('GET',    '/api/entity-tags', [$entityTagsHandler, 'list'],   null, null, CorePermissions::TAGS_READ);
$router->register('POST',   '/api/entity-tags', [$entityTagsHandler, 'attach'], null, null, CorePermissions::TAGS_MANAGE);
$router->register('DELETE', '/api/entity-tags', [$entityTagsHandler, 'detach'], null, null, CorePermissions::TAGS_MANAGE);
// WC-714 §6: a plugin's record-delete cleanup hook. Distinct path so a
// malformed single-detach body can never degrade into "remove everything".
$router->register('DELETE', '/api/entity-tags/all', [$entityTagsHandler, 'detachAll'], null, null, CorePermissions::TAGS_MANAGE);

// 13b-quater. Resource-scoped role grants (WC-712 §3) — the WRITE path for
// `resource_role_assignments`.
//
// §2 shipped resolution but no way to create what it resolves, so a consumer
// could ask the platform "does this profile hold this role at this record?"
// while still having to store that authority in its own table — two sources of
// truth for one question, which is what resource-scoped grants exist to remove.
//
// Gated on the EXISTING roles:read / roles:manage rather than a new permission.
// A new one needs a grant migration, and such a migration reaches the `admin`
// role only: every operator running a custom administrative role would silently
// not have the feature.
$resourceRoleGrantsHandler = new \Whity\Api\ResourceRoleGrantsApiHandler(
    $db->getPdo(),
    // Built at the routing-repositories block above, where the document
    // visibility policy also needs it.
    $resourceRoleAssignmentRepository,
    $resourceTypeRegistry,
    $roleChecker,
    $hookManager
);
// No route-level permission on the list: a caller may read their OWN grants
// (?profile_id=<self>, #1074) without roles:read. The handler requires
// roles:read for every other read, in the caller's tenant.
$router->register('GET',    '/api/resource-role-grants',          [$resourceRoleGrantsHandler, 'list'],   null);
$router->register('POST',   '/api/resource-role-grants',          [$resourceRoleGrantsHandler, 'create'], null, null, CorePermissions::ROLES_MANAGE);
$router->register('DELETE', '/api/resource-role-grants/{id:\d+}', [$resourceRoleGrantsHandler, 'revoke'], null, null, CorePermissions::ROLES_MANAGE);
// WC-712 §4: the record-delete cleanup an owner runs when it deletes the record
// itself, mirroring DELETE /api/entity-tags/all. A distinct `/all` path (never
// `\d+`, so it cannot collide with the by-id revoke above) rather than an
// argument-shape variant, so a malformed single-revoke can never degrade into
// "remove everything".
$router->register('DELETE', '/api/resource-role-grants/all', [$resourceRoleGrantsHandler, 'revokeAll'], null, null, CorePermissions::ROLES_MANAGE);

// 13b-ter. Generated lifecycle surface for plugin-declared data types
// (WC-723 Door 2). One handler serves EVERY registered type: the shape of a
// trash view, a restore, a retire and a delete-that-refuses is identical across
// plugins, so it is generated once here and the differences arrive as
// declarations.
//
// The lifecycle service is also registered under the SDK's read-only
// DataTypeGuard contract. That is not a convenience: a plugin keeping its own
// delete route — the escape hatch that must stay open — resolves the SAME
// evaluator core enforces with, so the two paths cannot drift into two
// different answers to "what still references this?".
//
// Registered with NO route-level requiredPermission because permissions vary
// PER TYPE; the handler gates itself against the same RoleChecker the
// middleware uses, and fails closed on an unresolved tenant, an action the type
// does not offer, or an action whose declared permission the caller lacks.
$dataTypeLifecycle = new \Whity\Core\DataType\DataTypeLifecycleService(
    $db->getPdo(),
    $dataTypeRegistry,
    $hookManager,
    $auditLogger
);
\Whity\register_service(\Whity\Core\DataType\DataTypeLifecycleService::class, $dataTypeLifecycle); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\DataType\DataTypeGuard::class, $dataTypeLifecycle); // @phpstan-ignore-line

// The restore-state memory, registered so a plugin that hard-deletes a record
// OUTSIDE core can clear its row. It is the service's OWN instance, not a second
// one over the same connection. Without this registration the class existed and
// was simply unreachable — the container refuses to build it (it takes a PDO) —
// so an adopter's only remaining option was a hand-written DELETE against a
// core-owned table. The row it leaves behind carries no foreign key and no
// cascade, so for a client-supplied key a later record re-using that key
// inherits a dead record's state and can be restored into a state it never held.
\Whity\register_service(\Whity\Core\DataType\LifecycleStateMemory::class, $dataTypeLifecycle->stateMemory()); // @phpstan-ignore-line

// The WRITE half of the plugin-facing lifecycle surface. `DataTypeGuard` above
// is read-only by design and stays that way — it answers questions and changes
// nothing — but core told adopters to route their writes through core and then
// published only a read contract, so they duck-typed DataTypeLifecycleService, a
// core internal. This registers the supported path.
//
// It is the SAME object the generated endpoints gate themselves with (passed to
// the handler below), which is what makes "an in-process call cannot skip a check
// the endpoint enforces" true by construction rather than by two implementations
// written to agree.
$gatedDataTypeLifecycle = new \Whity\Core\DataType\GatedDataTypeLifecycle(
    $dataTypeRegistry,
    $dataTypeLifecycle,
    $roleChecker
);
$gatedDataTypeLifecycle->followPluginState(
    static fn (string $plugin, int $tenantId): string => $codePluginActivation->stateFor($plugin, $tenantId)['state']
);
\Whity\register_service(\Whity\Sdk\DataType\DataTypeLifecycle::class, $gatedDataTypeLifecycle); // @phpstan-ignore-line

$dataTypesHandler = new \Whity\Api\DataTypesApiHandler(
    $dataTypeRegistry,
    $dataTypeLifecycle,
    $gatedDataTypeLifecycle,
    $settingsService
);

// The host-owned sequence allocator (migration 092). Registered under the SDK
// INTERFACE, which is the name a plugin can reference without depending on
// core; the concrete class is registered too so host code can ask for it by its
// own type. Both entry points register it — a service wired in only one of them
// is the divergence bug class #717 and #724 already paid for.
$sequenceCounters = new \Whity\Database\SequenceCounters($db->getPdo());
\Whity\register_service(\Whity\Sdk\Sql\SequenceAllocator::class, $sequenceCounters); // @phpstan-ignore-line
\Whity\register_service(\Whity\Database\SequenceCounters::class, $sequenceCounters); // @phpstan-ignore-line

$router->register('GET',    '/api/data-types',                       [$dataTypesHandler, 'list']);
$router->register('GET',    '/api/data-types/{type}/{id}',           [$dataTypesHandler, 'show']);
$router->register('POST',   '/api/data-types/{type}/{id}/trash',     [$dataTypesHandler, 'trash']);
$router->register('POST',   '/api/data-types/{type}/{id}/restore',   [$dataTypesHandler, 'restore']);
$router->register('POST',   '/api/data-types/{type}/{id}/retire',    [$dataTypesHandler, 'retire']);
$router->register('DELETE', '/api/data-types/{type}/{id}',           [$dataTypesHandler, 'delete']);
// The batch surface (WC-746). THREE segments and a POST, which is what keeps it
// unambiguous: the single-record transitions are four-segment POSTs, and the
// three-segment `{type}/{id}` routes are GET and DELETE. Router::match() returns
// the FIRST pattern that matches, so a bulk path that could also parse as
// `{type}/{id}/<action>` would make the surface depend on registration order and
// quietly reserve `bulk` as an id nobody could address. The action rides in the
// body instead, beside the ids it applies to.
$router->register('POST',   '/api/data-types/{type}/bulk',           [$dataTypesHandler, 'bulk']);

// 13b-quater. Generic async-job submission + status API (WC-jobs-api). Wraps the
// durable queue: POST enqueues an ALLOW-LISTED job for the caller's tenant (with
// result retention so it can be polled), GET reads status/progress/result. The
// JobRegistry (seeded with the core submittable jobs) fail-closes submission to
// handlers that explicitly opted in — the same registry the queue:work worker
// runs. Submit requires jobs:submit; reads require jobs:read; every query binds
// tenant_id and a foreign-tenant id is 404.
// 13b-quinquies. Notification subsystem wiring (WC-notifications). A shared
// TransportRegistry (built-in log transports by default; real transports override
// per channel in their own slices) + the dispatcher that persists a notification,
// records a per-channel delivery, and enqueues the durable send job. Also
// subscribed on the HookManager, so firing the `notification.dispatch` hook (from
// core or a plugin) dispatches a notification (hook-subscriber mode).
// E2: the `email` channel is delivered through core mail, not only logged.
$transportRegistry = \Whity\Core\Notification\CoreTransports::make($logger, $brandedEmailSender, $profileEmailRepository);
// WHIT-1074: web push. Registered here so the dispatcher adds `push` for a
// person with a device on; the worker sends it.
$pushTransport = \Whity\Core\Notification\Push\PushTransport::fromEnv($db->getPdo(), $logger, $_ENV, $brandingService);
$transportRegistry->register($pushTransport);
$notificationRepository = new \Whity\Core\Notification\NotificationRepository($db->getPdo());
// Per-user preference resolver — the dispatcher consults it to filter a
// recipient's channels (transactional types always bypass; #c56a6455).
$notificationPreferenceRepository = new \Whity\Core\Notification\NotificationPreferenceRepository($db->getPdo());
$notificationPreferenceResolver = new \Whity\Core\Notification\NotificationPreferenceResolver($notificationPreferenceRepository);
$notificationDispatcher = new \Whity\Core\Notification\NotificationDispatcher(
    $notificationRepository,
    $transportRegistry,
    new \Whity\Core\Queue\QueueService(new \Whity\Core\Queue\JobRepository($db->getPdo())),
    new \Whity\Core\Notification\DatabaseNotificationRenderer(
        new \Whity\Core\Notification\NotificationTemplateRepository($db->getPdo())
    ),
    $logger,
    $notificationPreferenceResolver,
    $auditLogger,
    $brandedEmailSender->gate()
);
$notificationDispatcher->subscribe($hookManager);
\Whity\Core\Plugin\HostPluginServices::register($db->getPdo(), $auditLogger, $logger, static fn (): array => $pluginLoader->getPluginThemes(), $skinLibrary);
// SDK 1.152 (#1686): a plugin's $ctx->errors() reaches the tracker, scrubbed.
// Entry points without one (the worker, the CLI) write reports to the log.
\Whity\register_service(\Whity\Core\Observability\ErrorTracker::class, $errorTracker);

// Comments and suggestions on editor documents (editor M5; E.4, E.6, E.10,
// E.29, E.37). Registered here, after the notification dispatcher, because a
// comment tells the people it @mentions in-app. Each route finds the document
// through DocumentSourcesApiHandler::visibleRow, so a hidden one answers 404.
// Suggesting needs documents:suggest, commenting documents:comment, and
// accepting or rejecting documents:write; agents never decide (the decision
// routes are agentPolicy refuse, and refused for agents in the handler).
$documentCollabHandler = new \Whity\Api\DocumentCollabApiHandler(
    $documentSourcesHandler,
    $documentCollab,
    $roleChecker,
    $auditLogger,
    $notificationDispatcher,
);
$router->register('GET',  '/api/document-sources/{id:\d+}/suggestions',                     [$documentCollabHandler, 'listSuggestions'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-sources/{id:\d+}/suggestions',                     [$documentCollabHandler, 'createSuggestion'], null, null, CorePermissions::DOCUMENTS_SUGGEST);
$router->register('POST', '/api/document-sources/{id:\d+}/suggestions/{sid:\d+}/decision',  [$documentCollabHandler, 'decide'],           null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('POST', '/api/document-sources/{id:\d+}/suggestions/decisions',           [$documentCollabHandler, 'decideMany'],       null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('GET',  '/api/document-sources/{id:\d+}/comments',                        [$documentCollabHandler, 'listComments'],     null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-sources/{id:\d+}/comments',                        [$documentCollabHandler, 'createThread'],     null, null, CorePermissions::DOCUMENTS_COMMENT);
$router->register('POST', '/api/document-sources/{id:\d+}/comments/{tid:\d+}/messages',     [$documentCollabHandler, 'addMessage'],       null, null, CorePermissions::DOCUMENTS_COMMENT);
$router->register('POST', '/api/document-sources/{id:\d+}/comments/{tid:\d+}/resolve',      [$documentCollabHandler, 'resolve'],          null, null, CorePermissions::DOCUMENTS_COMMENT);
$router->register('POST', '/api/document-sources/{id:\d+}/comments/{tid:\d+}/reopen',       [$documentCollabHandler, 'reopen'],           null, null, CorePermissions::DOCUMENTS_COMMENT);
$router->register('GET',  '/api/document-sources/{id:\d+}/changes',                         [$documentCollabHandler, 'changes'],          null, null, CorePermissions::DOCUMENTS_READ);
// The people a comment may @mention: members who can read the document.
$router->register('GET',  '/api/document-sources/{id:\d+}/mentionable',                     [$documentCollabHandler, 'mentionable'],      null, null, CorePermissions::DOCUMENTS_COMMENT);

// Saved blocks (editor M7; E.21-E.24, E.38). Reading needs documents:read and
// changing documents:write; managing the workspace library uses
// documents:publish until the register's documents:library:manage is minted.
// The usage list shows only documents the caller can see (visibleRow).
// Deleting is agentPolicy refuse.
$savedBlocksHandler = new \Whity\Api\SavedBlocksApiHandler(
    new \Whity\Core\Document\SavedBlock\SavedBlockRepository($db->getPdo()),
    $documentSourcesHandler,
    $roleChecker,
    $auditLogger,
);
$router->register('GET',    '/api/saved-blocks',                                    [$savedBlocksHandler, 'list'],    null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST',   '/api/saved-blocks',                                    [$savedBlocksHandler, 'create'],  null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('GET',    '/api/saved-blocks/{id:\d+}',                           [$savedBlocksHandler, 'show'],    null, null, CorePermissions::DOCUMENTS_READ);
$router->register('PATCH',  '/api/saved-blocks/{id:\d+}',                           [$savedBlocksHandler, 'update'],  null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('DELETE', '/api/saved-blocks/{id:\d+}',                           [$savedBlocksHandler, 'delete'],  null, null, CorePermissions::DOCUMENTS_WRITE);
$router->register('GET',    '/api/saved-blocks/{id:\d+}/versions/{version:\d+}',    [$savedBlocksHandler, 'version'], null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',    '/api/saved-blocks/{id:\d+}/usage',                     [$savedBlocksHandler, 'usage'],   null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',    '/api/saved-blocks/{id:\d+}/files/{fileId:\d+}/content', [$savedBlocksHandler, 'fileContent'], null, null, CorePermissions::DOCUMENTS_READ);

// Agents in the editor (editor M6; E.30, E.31; owner's answers Q3, Q4, Q9).
// Whity hosts no model: a person's request waits until their own agent picks
// it up over MCP (document_agent_requests_next). The agent's tools are named by
// their operationId and only ever write suggestions and comments, through the
// collab handler above, with the agent and the person it acts for.
$documentAgentHandler = new \Whity\Api\DocumentAgentApiHandler(
    $documentSourcesHandler,
    $documentCollabHandler,
    $documentCollab,
    new \Whity\Core\Document\Agent\DocumentAgentRequestRepository($db->getPdo()),
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    new \Whity\Core\Agent\AgentAssignmentRepository($db->getPdo()),
    $roleChecker,
    $auditLogger,
);
$router->register('POST', '/api/document-sources/{id:\d+}/agent-requests',               [$documentAgentHandler, 'ask'],            null, null, CorePermissions::DOCUMENTS_SUGGEST);
$router->register('GET',  '/api/document-sources/{id:\d+}/agent-requests',               [$documentAgentHandler, 'listRequests'],   null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-agent-requests/{rid:\d+}/stop',                 [$documentAgentHandler, 'stop'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-agent-requests/next',                           [$documentAgentHandler, 'next'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-agent-requests/{rid:\d+}/progress',             [$documentAgentHandler, 'progress'],       null, null, CorePermissions::DOCUMENTS_READ);
$router->register('GET',  '/api/document-sources/{id:\d+}/agent-view',                   [$documentAgentHandler, 'read'],           null, null, CorePermissions::DOCUMENTS_READ);
$router->register('POST', '/api/document-sources/{id:\d+}/agent-suggestions/blocks',     [$documentAgentHandler, 'suggestBlocks'],  null, null, CorePermissions::DOCUMENTS_SUGGEST);
$router->register('POST', '/api/document-sources/{id:\d+}/agent-suggestions/rewrite',    [$documentAgentHandler, 'suggestRewrite'], null, null, CorePermissions::DOCUMENTS_SUGGEST);
$router->register('POST', '/api/document-sources/{id:\d+}/comments/{tid:\d+}/reply',     [$documentAgentHandler, 'reply'],          null, null, CorePermissions::DOCUMENTS_COMMENT);

// 13b-quinquies-bis. ROUTING NOTIFICATIONS (#1054) — the subscriber that turns a
// routing broadcast into notifications.
//
// Registered HERE rather than beside the router at 13a-nonies-ter, because it
// needs the dispatcher, and the dispatcher is built in this block. The order does
// not matter to the router: it emits through the hook manager, and a listener
// bound at any point before the first request is bound in time.
//
// WHY THE ENGINE DOES NOT CALL THIS DIRECTLY. A notification is a CONSEQUENCE of
// a routing act, it may fail without the act being wrong, and the next consumer
// somebody wants must not mean editing the engine. So routing broadcasts and this
// subscribes — which is also what lets a plugin add its own consumer beside this
// one without core knowing about it.
//
// The channels are the TENANT's (`documents.routing_notification_channels`,
// per-tenant then global then the registry default), never the route step's: a
// step declares that its people are told rather than asked, and how they are
// reached is operator configuration.
$routingNotifications = new \Whity\Core\Document\Routing\RoutingNotifications(
    $notificationDispatcher,
    $settingsService,
    // E2: people at a sign step get the sign-request email instead of an emailed notice.
    $db->getPdo(),
    new \Whity\Core\Form\SubmissionNames($db->getPdo()),
    // WHIT-1859: and so does whoever gets an application on the easy review pages.
    $guidedReviewEmail,
    // WHIT-2104: and whoever stands in for somebody away hears of it too.
    $routeRecipientRepository,
);
$routingNotifications->subscribe($hookManager);
$routeOpinions->notifyWith(new \Whity\Core\Document\Opinion\OpinionNotifier(
    $notificationDispatcher,
    $settingsService,
    $brandedEmailSender,
    $profileEmailRepository,
    $frontendUrls->base(),
    $notificationRepository,
));
$routeQuestions->notifyWith(new \Whity\Core\Document\Question\RouteQuestionNotifier(
    $notificationDispatcher,
    $settingsService,
    $guidedReviewEmail,
    $profileEmailRepository,
    $brandedEmailSender,
    $frontendUrls->base(),
));
// E2 `EmailForms`: "Please sign this" to people a route asks to sign, and
// "We received it" to a signed-in person who sends a form.
(new \Whity\Core\Document\Routing\SignRequestEmail($db->getPdo(), $profileEmailRepository, $brandedEmailSender, $frontendUrls->base()))->subscribe($hookManager);
(new \Whity\Core\Form\FormReceivedEmail($db->getPdo(), $profileEmailRepository, $brandedEmailSender, $settingsService, $frontendUrls->base()))->subscribe($hookManager);
// WHIT-1713: the note and a link to change it, for a form that turned this on.
$formSentBackEmail->subscribe($hookManager);
// E2 `form-decision` (WHIT-1034): the decision, with the final document's PDF (P1) when there is one.
// The worker subscribes it too, for a final document its retry makes; the shared store keeps it to one email.
$formDecisionEmail->subscribe($hookManager);
// WHIT-1866: and whoever passed it on hears what was decided, on the easy review pages.
$guidedDecision->subscribe($hookManager, $notificationDispatcher, $settingsService, new \Whity\Core\Form\SubmissionNames($db->getPdo()));
// WHIT-1625: staff hear when a route's final document fails for good (the worker subscribes it too).
(new \Whity\Core\Document\Routing\FinalDocumentFailedNotice($db->getPdo(), $notificationDispatcher, new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker)))->subscribe($hookManager);
// WHIT-1373: administrators hear when a form was sent and nobody can do its first step.
(new \Whity\Core\Document\Routing\NobodyAtStepNotice($db->getPdo(), $notificationDispatcher, new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker)))->subscribe($hookManager);
// WHIT-2133: who had an approval, who sent it and, when an administrator took it themselves, the others, hear that it moved.
(new \Whity\Core\Document\Routing\HandedOverNotice($db->getPdo(), $notificationDispatcher, $settingsService, new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker)))->subscribe($hookManager);
// WHIT-2133: everything that waits for an approval, for whoever looks after it. The handler checks who may.
$waitingApprovalsHandler = new \Whity\Api\WaitingApprovalsApiHandler(
    $db->getPdo(),
    $roleChecker,
    $routesHandler,
    $documentRouter,
    $settingsService,
    new \Whity\Core\Document\Routing\RouteReminder($db->getPdo(), $notificationDispatcher, $settingsService),
    new DatabaseSharedStore($db->getPdo()),
);
$router->register('GET',  '/api/routes/waiting',                                [$waitingApprovalsHandler, 'list'], null);
$router->register('POST', '/api/routes/{routeId:\d+}/remind',                   [$waitingApprovalsHandler, 'remind'], null);
// WHIT-2134: whoever is chosen to stand in for somebody hears of it.
$awayHandler->notifyWith(new \Whity\Core\Delegation\StandInNotice($db->getPdo(), $notificationDispatcher, new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker)));

// THE EFFECT ENGINE (#1032), beside the notifier and for the same reasons.
//
// Migration 112 refused to ship an effect DECLARATION without this, because "an
// effect declaration with no engine to run it is a stored intention that
// silently does nothing" — so the two land together or not at all.
//
// A SUBSCRIBER, not a call from inside DocumentRouter. The router broadcasts
// after its transaction commits, deliberately: an effect invoked inside that
// transaction would hold the routing write open for as long as a notification
// write takes, and a failure to notify would roll back an approval somebody had
// already been told was recorded.
//
// It is fail-soft per effect and every path ends in a recorded attempt —
// including the paths where nothing happened, which is the whole point. A
// swallowed exception is silence, and silence is what this feature exists to
// eliminate.
//
// SAME GAP AS THE NOTIFIER ABOVE: neither is wired into BaseCommand, so a
// routing act driven from a CLI command notifies nobody and fires no effects.
// That is pre-existing and consistent rather than newly introduced here —
// wiring only ONE of the two into the CLI kernel would be worse, because a
// stage would then take its side effects without telling its own recipients.
$routeEffectRunner = new \Whity\Core\Document\Routing\RouteEffectRunner(
    $routeEffectRegistry,
    new \Whity\Core\Document\Routing\RouteStepEffectRepository($db->getPdo()),
    new \Whity\Core\Document\Routing\RouteEffectAttemptRepository($db->getPdo()),
    $notificationDispatcher
);
$routeEffectRunner->subscribe($hookManager);

// 13b-quinquies-ter. CONVENING (migrations 130/131) — deliberative BODIES that
// meet, minute numbered decisions, and drive a document's existing approval
// route with what they decided.
//
// Registered HERE, after the notification dispatcher and after the routing
// engine, because it needs both: invitations go out through the dispatcher (no
// new mail code — see MeetingNotifications), and a decision reaches a route
// through DocumentRouter::act() and nothing else.
//
// WHAT THIS SUBSYSTEM DOES NOT CONTAIN is the point worth recording at the
// wiring: there is NO second routing engine. DecisionRouteBridge holds the three
// routing repositories only to READ — which routes a document has, whether
// anybody on the body holds an open recipient row, and whether the step they
// hold is a gate. The single write is the engine's own `act()`, made as a person
// the route actually reached, so every invariant the engine enforces for a human
// approval is enforced identically for a body's.
$conveningBodyRepository = new \Whity\Core\Convening\ConveningBodyRepository($db->getPdo());
$meetingRepository = new \Whity\Core\Convening\MeetingRepository($db->getPdo(), $sequenceCounters);
$agendaRepository = new \Whity\Core\Convening\AgendaRepository($db->getPdo());
$meetingDecisionRepository = new \Whity\Core\Convening\DecisionRepository($db->getPdo());
$meetingInvitationRepository = new \Whity\Core\Convening\InvitationRepository($db->getPdo());
// Attendance is its OWN table, not a column on an invitation: somebody attends
// who was never invited, and an attendance expressed as an invitation's column
// has nowhere to record them. Migration 134 carries the argument.
$meetingAttendanceRepository = new \Whity\Core\Convening\AttendanceRepository($db->getPdo());

// ADR 0018: one invite path for every event with people, meetings included.
$calendarInvites = \Whity\Core\Calendar\CalendarServices::invites(
    $db->getPdo(),
    $notificationDispatcher,
    $brandedEmailSender,
    $settingsService,
    $frontendUrls,
    $logger,
);
// ADR 0018: a push 15 minutes before events and meetings (owner, 16 Nov 2026).
$eventReminders = new \Whity\Core\Calendar\EventReminders(
    $db->getPdo(),
    new \Whity\Core\Calendar\CalendarRepository($db->getPdo()),
    $queueService,
    $notificationDispatcher,
    $logger,
);

$meetingService = new \Whity\Core\Convening\MeetingService(
    $conveningBodyRepository,
    $meetingRepository,
    $meetingInvitationRepository,
    new \Whity\Core\Convening\MeetingNotifications($notificationDispatcher),
    $meetingAttendanceRepository,
    // ADR 0018: a meeting's time, place and guests live on a calendar event.
    new \Whity\Core\Convening\MeetingCalendar($db->getPdo()),
    $calendarInvites,
    $eventReminders
);

$decisionRecorder = new \Whity\Core\Convening\DecisionRecorder(
    $db->getPdo(),
    $conveningBodyRepository,
    $meetingRepository,
    $agendaRepository,
    $meetingDecisionRepository,
    // Decision numbers come from `sequence_counters` — core's one implementation
    // of "hand out the next number" — never from MAX(seq) + 1, which hands the
    // same number to two of eight workers on a busy Tuesday.
    new \Whity\Core\Convening\DecisionNumbers($sequenceCounters),
    new \Whity\Core\Convening\DecisionRouteBridge(
        $documentRouter,
        $routeRepository,
        $routeStepRepository,
        $routeRecipientRepository
    ),
    $hookManager
);

$conveningBodiesHandler = new \Whity\Api\ConveningBodiesApiHandler($conveningBodyRepository);
$router->register('GET',    '/api/convening-bodies',                        [$conveningBodiesHandler, 'list'],         null, null, CorePermissions::CONVENING_READ);
$router->register('POST',   '/api/convening-bodies',                        [$conveningBodiesHandler, 'create'],       null, null, CorePermissions::CONVENING_MANAGE);
$router->register('GET',    '/api/convening-bodies/{id:\d+}',               [$conveningBodiesHandler, 'show'],         null, null, CorePermissions::CONVENING_READ);
$router->register('PATCH',  '/api/convening-bodies/{id:\d+}',               [$conveningBodiesHandler, 'update'],       null, null, CorePermissions::CONVENING_MANAGE);
$router->register('DELETE', '/api/convening-bodies/{id:\d+}',               [$conveningBodiesHandler, 'delete'],       null, null, CorePermissions::CONVENING_MANAGE);
$router->register('GET',    '/api/convening-bodies/{id:\d+}/members',       [$conveningBodiesHandler, 'listMembers'],  null, null, CorePermissions::CONVENING_READ);
$router->register('POST',   '/api/convening-bodies/{id:\d+}/members',       [$conveningBodiesHandler, 'addMember'],    null, null, CorePermissions::CONVENING_MANAGE);
$router->register('DELETE', '/api/convening-bodies/{id:\d+}/members/{profileId:\d+}', [$conveningBodiesHandler, 'removeMember'], null, null, CorePermissions::CONVENING_MANAGE);

// ── Calendar and bookings (WHIT-941, ADR 0017) ─────────────────────────────
// Staff calendars, services, availability and bookings. Every write that can
// take time on a person's calendar runs under that person's lock row, so two
// requests can never book the same time (BookingService). Reading on
// calendar:read; booking and one's own events, hours and time off on
// calendar:write (the handler checks calendar:manage when the person is not
// the caller); services, settings and the staff list on calendar:manage.
$calendarRepository = new \Whity\Core\Calendar\CalendarRepository($db->getPdo());
$calendarServiceRepository = new \Whity\Core\Calendar\ServiceRepository($db->getPdo());
$calendarBookingRepository = new \Whity\Core\Calendar\BookingRepository($db->getPdo());
// Customer emails (with the manage link) and reminders are wired here and in
// CoreJobs the same way, through CalendarServices (WHIT-942).
$calendarPlugins = new \Whity\Core\Calendar\CalendarPlugins($logger);
$calendarBookingService = \Whity\Core\Calendar\CalendarServices::bookingService(
    $db->getPdo(),
    $settingsService,
    $hookManager,
    $brandedEmailSender,
    $frontendUrls,
    $queueService,
    $logger,
    $calendarPlugins,
    $calendarInvites,
);
$calendarBookingService->setReminders($eventReminders);
// WHIT-1427 (AP.3): every attendance mark is audited.
$calendarBookingService->setAudit($auditLogger);
// WHIT-1443 (AP.21): visit files in the tenant's own storage.
$calendarBookingService->setStorage($storageDriver);
// SDK 1.98: a payment step settles held bookings, a sync plugin keeps outside
// events, through these host services.
\Whity\register_service(\Whity\Sdk\Calendar\Bookings::class, new \Whity\Core\Calendar\HostBookings($calendarBookingService));

// ── Customers' payments (WHIT-1518, design section 45 §7) ──────────────────
// A workspace takes its customers' money through the gateways it turned on:
// cash, which is core's, and those plugins add. Services, because the worker
// boots this wiring too and its sweep needs the same gateways. Not the
// installation's own billing, which is /api/payments/webhook/{provider}.
$paymentStore = new \Whity\Core\Payments\PaymentStore(new \Whity\Core\Accounting\AccountingDb($db->getPdo()));
$paymentGateways = new \Whity\Core\Payments\Gateways($paymentStore->db);
$paymentIntents = new \Whity\Core\Payments\PaymentIntents($paymentStore, $paymentGateways, $hookManager, $auditLogger);
$bookingDeposits = new \Whity\Core\Payments\BookingDeposits($paymentIntents, $paymentGateways, $calendarBookingRepository, static fn (): \Whity\Core\Calendar\BookingService => $calendarBookingService);
$paymentIntents->setSubject(\Whity\Core\Payments\BookingDeposits::SUBJECT, $bookingDeposits);
$calendarPlugins->setDeposits($bookingDeposits);
\Whity\register_service(\Whity\Core\Payments\PaymentIntents::class, $paymentIntents); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Payments\GatewayNotifications::class, new \Whity\Core\Payments\HostGatewayNotifications($paymentIntents));
\Whity\register_service(\Whity\Sdk\Calendar\CalendarEvents::class, new \Whity\Core\Calendar\HostCalendarEvents($calendarBookingService, $calendarRepository));
$outsideSyncs = new \Whity\Core\Calendar\OutsideSyncs($db->getPdo(), $auditLogger);
// A plugin turned off in a workspace takes its outside events off the calendar there, until it is on again.
$pluginLoader->onWorkspaceSwitch(static function (string $plugin, int $tenantId) use ($outsideSyncs, $pluginLoader): void {
    $outsideSyncs->settle($pluginLoader->pluginIsOn(...), $tenantId);
});
// SDK 1.285: a sync plugin keeps one person's calendar in step with an outside one ($ctx->calendar()).
\Whity\register_service(\Whity\Core\Calendar\PersonCalendars::class, new \Whity\Core\Calendar\PersonCalendars($db->getPdo(), $calendarBookingService, $calendarBookingRepository, $calendarRepository, $roleChecker, $outsideSyncs)); // @phpstan-ignore-line
// SDK 1.285: a plugin reads the documents a person may see ($ctx->documentFiles()).
\Whity\register_service(\Whity\Core\Document\PersonDocuments::class, new \Whity\Core\Document\PersonDocuments($documentRepository, $documentArtifactRepository, $documentArtifactStore, $documentVisibilityPolicy, $roleChecker, new \Whity\Core\Document\DocumentReaders($db->getPdo(), $auditLogger), $auditLogger, static fn (string $pluginName): string => $pluginLoader->getDisplayNames()[$pluginName]['en'] ?? $pluginName)); // @phpstan-ignore-line
// SDK 1.120 (WHIT-1210): a leave plugin puts time off on core's calendar and
// reads who is away and who stands in for them.
\Whity\register_service(\Whity\Sdk\Calendar\TimeOff::class, new \Whity\Core\Calendar\HostTimeOff($calendarBookingService, $calendarRepository, $roleChecker));
\Whity\register_service(\Whity\Sdk\Delegation\Away::class, new \Whity\Core\Delegation\HostAway(new \Whity\Core\Delegation\AwayService($db->getPdo()), $calendarRepository));
$calendarFeed = new \Whity\Core\Calendar\CalendarFeed(
    $db->getPdo(),
    $calendarRepository,
    $calendarBookingRepository,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
);
$calendarHandler = new \Whity\Api\CalendarApiHandler(
    $calendarRepository,
    $calendarServiceRepository,
    $calendarBookingRepository,
    $calendarBookingService,
    $settingsService,
    $roleChecker,
    $calendarFeed,
    $frontendUrls->base(),
    null,
    $publicFormBotCheck,
);
$router->register('GET',    '/api/calendar/settings',                       [$calendarHandler, 'getSettings'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/settings',                       [$calendarHandler, 'putSettings'],     null, null, CorePermissions::CALENDAR_MANAGE);
// Design 3.5: each person's own calendar choices (view, Colour by, ticks).
$router->register('GET',    '/api/calendar/my-view',                        [$calendarHandler, 'getMyView'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/my-view',                        [$calendarHandler, 'putMyView'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/staff',                          [$calendarHandler, 'listStaff'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/staff/{profileId:\d+}',          [$calendarHandler, 'putStaff'],        null, null, CorePermissions::CALENDAR_MANAGE);
// A person's ICS feed URL: shown once when turned on; turning it on again
// replaces it. Each person makes their own; calendar:manage may turn anyone's off.
$router->register('POST',   '/api/calendar/staff/{profileId:\d+}/feed',     [$calendarHandler, 'enableFeed'],      null, null, CorePermissions::CALENDAR_WRITE);
$router->register('DELETE', '/api/calendar/staff/{profileId:\d+}/feed',     [$calendarHandler, 'disableFeed'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/staff/{profileId:\d+}/hours',    [$calendarHandler, 'getHours'],        null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/staff/{profileId:\d+}/hours',    [$calendarHandler, 'putHours'],        null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/time-off',                       [$calendarHandler, 'listExceptions'],  null, null, CorePermissions::CALENDAR_READ);
// #2256: every member of staff keeps their own time off with no grant, so these
// two check in the handler (CalendarApiHandler::assertMayChangeTimeOff()):
// anybody else's still needs calendar:write and calendar:manage.
$router->register('POST',   '/api/calendar/time-off',                       [$calendarHandler, 'createException'], null);
$router->register('DELETE', '/api/calendar/time-off/{id:\d+}',              [$calendarHandler, 'deleteException'], null);
$router->register('GET',    '/api/calendar/services',                       [$calendarHandler, 'listServices'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/services',                       [$calendarHandler, 'createService'],   null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('GET',    '/api/calendar/services/{id:\d+}',              [$calendarHandler, 'showService'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('PATCH',  '/api/calendar/services/{id:\d+}',              [$calendarHandler, 'updateService'],   null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('GET',    '/api/calendar/availability',                   [$calendarHandler, 'availability'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/bookings',                       [$calendarHandler, 'listBookings'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/bookings',                       [$calendarHandler, 'createBooking'],   null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/bookings/{id:\d+}',              [$calendarHandler, 'showBooking'],     null, null, CorePermissions::CALENDAR_READ);
// Design 3.5 Year view: live bookings a day, up to a year at a time.
$router->register('GET',    '/api/calendar/day-counts',                     [$calendarHandler, 'dayCounts'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/move',         [$calendarHandler, 'moveBooking'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/cancel',       [$calendarHandler, 'cancelBooking'],   null, null, CorePermissions::CALENDAR_WRITE);
// Design 3.3: rooms, requests (Accept, Suggest another time), check-in, Today.
$router->register('GET',    '/api/calendar/rooms',                          [$calendarHandler, 'listRooms'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/rooms',                          [$calendarHandler, 'createRoom'],      null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('PATCH',  '/api/calendar/rooms/{id:\d+}',                 [$calendarHandler, 'updateRoom'],      null, null, CorePermissions::CALENDAR_MANAGE);
// WHIT-1440 (AP.16, AP.17): each branch's time zone, and external calendars that could not be read.
$router->register('GET',    '/api/calendar/branches',                       [$calendarHandler, 'listBranches'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('PATCH',  '/api/calendar/branches/{id:\d+}',              [$calendarHandler, 'updateBranch'],    null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('GET',    '/api/calendar/busy-checks',                    [$calendarHandler, 'busyChecks'],      null, null, CorePermissions::CALENDAR_READ);
// WHIT-1441 (AP.27-AP.29): the front desk: its day, the visit's steps, and running late.
$router->register('GET',    '/api/calendar/desk',                           [$calendarHandler, 'desk'],            null, null, CorePermissions::CALENDAR_FRONT_DESK);
// WHIT-1443 (AP.20, AP.21): intake forms, and the visit record (which checks calendar:visit_notes or the treating person itself).
$router->register('GET',    '/api/calendar/services/{id:\d+}/forms',        [$calendarHandler, 'serviceForms'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/services/{id:\d+}/forms',        [$calendarHandler, 'putServiceForms'], null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/intake/{formId:\d+}', [$calendarHandler, 'intakeLink'], null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/bookings/{id:\d+}/visit',        [$calendarHandler, 'visit'],           null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/bookings/{id:\d+}/visit',        [$calendarHandler, 'putVisit'],        null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/visit/finish', [$calendarHandler, 'finishVisit'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/visit/corrections', [$calendarHandler, 'correctVisit'], null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/visit/files',  [$calendarHandler, 'addVisitFile'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/visit-files/{id:\d+}',           [$calendarHandler, 'visitFile'],       null, null, CorePermissions::CALENDAR_READ);
// WHIT-1445 (AP.26): Refund the deposit, a person's click with calendar:manage.
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/deposit/refund', [$calendarHandler, 'refundDeposit'], null, null, CorePermissions::CALENDAR_MANAGE);
// WHIT-1449 (AP.26, MO.1): Make invoice from a booking, its applied deposit as a payment.
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/invoice',     [$calendarHandler, 'makeInvoice'],     null, null, CorePermissions::INVOICES_WRITE);
// WHIT-1444 (AP.22): treatment plans, and a service's plan templates.
$router->register('GET',    '/api/calendar/plans',                          [$calendarHandler, 'listPlans'],       null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/plans',                          [$calendarHandler, 'createPlan'],      null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/plans/{id:\d+}',                 [$calendarHandler, 'getPlan'],         null, null, CorePermissions::CALENDAR_READ);
$router->register('PATCH',  '/api/calendar/plans/{id:\d+}',                 [$calendarHandler, 'patchPlan'],       null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/plans/{id:\d+}/next',            [$calendarHandler, 'planNext'],        null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/plans/{id:\d+}/book-next',       [$calendarHandler, 'planBookNext'],    null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/plans/{id:\d+}/book-all',        [$calendarHandler, 'planBookAll'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/bookings/{id:\d+}/plan',         [$calendarHandler, 'bookingPlan'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/services/{id:\d+}/plan-templates', [$calendarHandler, 'planTemplates'], null, null, CorePermissions::CALENDAR_READ);
$router->register('PUT',    '/api/calendar/services/{id:\d+}/plan-templates', [$calendarHandler, 'putPlanTemplates'], null, null, CorePermissions::CALENDAR_MANAGE);
// WHIT-1442 (AP.23): the waitlist.
$router->register('GET',    '/api/calendar/waitlist',                       [$calendarHandler, 'listWaitlist'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/waitlist',                       [$calendarHandler, 'addWaitlist'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/waitlist/{id:\d+}/remove',       [$calendarHandler, 'removeWaitlist'],  null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/waitlist/{id:\d+}/offer',        [$calendarHandler, 'offerWaitlist'],   null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/desk-status',  [$calendarHandler, 'deskStatus'],      null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/late',         [$calendarHandler, 'bookingLate'],     null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('GET',    '/api/calendar/staff/{profileId:\d+}/late',     [$calendarHandler, 'staffLatePlan'],   null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/staff/{profileId:\d+}/late',     [$calendarHandler, 'staffLateApply'],  null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/accept',       [$calendarHandler, 'acceptBooking'],   null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/suggest',      [$calendarHandler, 'suggestBooking'],  null, null, CorePermissions::CALENDAR_WRITE);
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/check-in',     [$calendarHandler, 'checkIn'],         null, null, CorePermissions::CALENDAR_WRITE);
$router->register('DELETE', '/api/calendar/bookings/{id:\d+}/check-in',     [$calendarHandler, 'checkIn'],         null, null, CorePermissions::CALENDAR_WRITE);

// WHIT-1334 (design section 35 §3, SL.2-SL.4): the walk-in queue at the front
// desk, moved from the Salons plugin. Every route needs calendar:front_desk;
// the handler also refuses while the workspace's calendar.walkins_enabled is off.
$walkinsHandler = new \Whity\Api\WalkinsApiHandler(
    new \Whity\Core\Calendar\WalkinQueue($db->getPdo(), $calendarBookingService, $calendarRepository, $calendarServiceRepository, $calendarBookingRepository),
    $calendarBookingService,
    $languageRegistry,
);
$router->register('GET',    '/api/calendar/price-list',                     [$walkinsHandler, 'priceList'],        null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/walkins',                        [$walkinsHandler, 'list'],             null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/walkins',                        [$walkinsHandler, 'add'],              null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('GET',    '/api/calendar/walkins/services',               [$walkinsHandler, 'services'],         null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('GET',    '/api/calendar/walkins/staff',                  [$walkinsHandler, 'staff'],            null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/walkins/assign',                 [$walkinsHandler, 'assignChosen'],     null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/walkins/{id:\d+}/assign',        [$walkinsHandler, 'assignNext'],       null, null, CorePermissions::CALENDAR_FRONT_DESK);
$router->register('POST',   '/api/calendar/walkins/{id:\d+}/left',          [$walkinsHandler, 'left'],             null, null, CorePermissions::CALENDAR_FRONT_DESK);

// WHIT-1334 (design section 35 §4, SL.5-SL.7): staff commission rates and the
// report from done bookings, moved from the Salons plugin.
$calendarCommission = new \Whity\Core\Calendar\Commission($db->getPdo(), $calendarBookingService, $calendarRepository, $calendarServiceRepository);
$commissionHandler = new \Whity\Api\CommissionApiHandler(
    $calendarCommission,
    $languageRegistry,
    // SL.6: closing a period by hand; the books bind WorkspaceCommissionExpenses.
    new \Whity\Core\Calendar\CommissionCloses($db->getPdo(), $calendarCommission, $calendarRepository, $hookManager),
);
$router->register('GET',    '/api/calendar/commission/rates',               [$commissionHandler, 'rates'],         null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('POST',   '/api/calendar/commission/rates',               [$commissionHandler, 'setRate'],       null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('DELETE', '/api/calendar/commission/rates/{id:\d+}',      [$commissionHandler, 'removeRate'],    null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/periods',             [$commissionHandler, 'periods'],       null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/report',              [$commissionHandler, 'report'],        null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/staff',               [$commissionHandler, 'staff'],         null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/services',            [$commissionHandler, 'services'],      null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/closes',              [$commissionHandler, 'closes'],        null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('GET',    '/api/calendar/commission/closes/periods',      [$commissionHandler, 'closablePeriods'], null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('POST',   '/api/calendar/commission/closes',              [$commissionHandler, 'close'],         null, null, CorePermissions::CALENDAR_COMMISSION);
$router->register('POST',   '/api/calendar/commission/closes/{id:\d+}/book', [$commissionHandler, 'book'],          null, null, CorePermissions::CALENDAR_COMMISSION);
$hookManager->listen('navigation.register', function ($data, $context) use ($languageRegistry) {
    $items = $data['items'] ?? [];
    $items[] = \Whity\Core\Calendar\CommissionFeatures::navigationItem($languageRegistry->getCurrentLanguageCode());

    return ['items' => $items];
});
$hookManager->listen('navigation.register', function ($data, $context) use ($calendarBookingService, $languageRegistry) {
    $tenantId = \Whity\Core\Tenant\TenantContext::getTenantId();
    if ($tenantId === null || !$calendarBookingService->settingsFor($tenantId)->walkinsEnabled) {
        return $data;
    }
    $items = $data['items'] ?? [];
    $items[] = \Whity\Core\Calendar\FrontDeskFeatures::navigationItem($languageRegistry->getCurrentLanguageCode());
    $items[] = \Whity\Core\Calendar\FrontDeskFeatures::printablesNavigationItem($languageRegistry->getCurrentLanguageCode());

    return ['items' => $items];
});
$router->register('GET',    '/api/calendar/today',                          [$calendarHandler, 'today'],           null, null, CorePermissions::CALENDAR_READ);
// WHIT-1427 (design section 39 §4): did they come.
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/attendance',   [$calendarHandler, 'markAttendance'],  null, null, CorePermissions::CALENDAR_WRITE);
// WHIT-1439 (AP.18): the desk changes the room or equipment a booking holds.
$router->register('POST',   '/api/calendar/bookings/{id:\d+}/resources',    [$calendarHandler, 'changeBookingResources'], null, null, CorePermissions::CALENDAR_WRITE);
$router->register('GET',    '/api/calendar/attendance/unmarked',            [$calendarHandler, 'unmarkedAttendance'], null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/attendance',                     [$calendarHandler, 'attendanceRates'], null, null, CorePermissions::CALENDAR_READ);
// WHIT-1437 (AP.7, AP.8): Reports › Appointments, JSON or CSV.
$router->register('GET',    '/api/calendar/attendance/report',              [$calendarHandler, 'attendanceReport'], null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/customers/attendance',           [$calendarHandler, 'customerAttendance'], null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/customers/attendance/reset',     [$calendarHandler, 'resetCustomerAttendance'], null, null, CorePermissions::CALENDAR_MANAGE);
$router->register('GET',    '/api/calendar/items',                          [$calendarHandler, 'items'],           null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/events',                         [$calendarHandler, 'listEvents'],      null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/events/{id:\d+}/answer',        [$calendarHandler, 'answerEvent'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/events',                         [$calendarHandler, 'createEvent'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('PATCH',  '/api/calendar/events/{id:\d+}',                [$calendarHandler, 'updateEvent'],     null, null, CorePermissions::CALENDAR_WRITE);
$router->register('DELETE', '/api/calendar/events/{id:\d+}',                [$calendarHandler, 'deleteEvent'],     null, null, CorePermissions::CALENDAR_WRITE);

// ── Contacts and import (WHIT-953, design 3.3 A8) ──────────────────────────
// Customers and suppliers as one record, with tags on core's taxonomy and a
// spreadsheet import that shows what it will do before anything changes and
// can be undone for 24 hours.
$contactRepository = new \Whity\Core\Contacts\ContactRepository($db->getPdo());
$contactTags = new \Whity\Core\Contacts\ContactTags($db->getPdo());
// WHIT-954: the workspace's own fields on core's records. Core registers
// `contact`; a plugin registers its own type on $customFieldRecordTypes with
// registerOwned() (its key starts with its name and a dot).
$customFieldRecordTypes = new \Whity\Core\CustomFields\CustomFieldRecordTypes();
$customFieldRecordTypes->register(new \Whity\Core\CustomFields\CustomFieldRecordType(
    'contact',
    'Contacts',
    'جهات الاتصال',
    CorePermissions::CONTACTS_READ,
    CorePermissions::CONTACTS_WRITE,
    static fn (int $tenantId, int $id): bool => $contactRepository->find($tenantId, $id) !== null,
    \Whity\Core\Contacts\ContactFieldProvider::reservedKeys(),
));
\Whity\register_service(\Whity\Core\CustomFields\CustomFieldRecordTypes::class, $customFieldRecordTypes);
$customFieldRepository = new \Whity\Core\CustomFields\CustomFieldRepository($db->getPdo());
$customFieldService = new \Whity\Core\CustomFields\CustomFieldService($db->getPdo(), $customFieldRepository, $customFieldRecordTypes);
$contactEvents = new \Whity\Core\Contacts\ContactEvents($hookManager);
$contactService = new \Whity\Core\Contacts\ContactService($contactRepository, $contactTags, $customFieldService, $contactEvents, $auditLogger);
// What the shared import screen lists; each kind joins below, once what it needs is built.
$importKinds = new \Whity\Core\Import\ImportKinds();
// #3480: the file of skipped rows says why in the reader's language.
$skippedRowWords = new \Whity\Core\Import\SkippedRowWords($serverLabels, $importKinds, $brandingService->productName(...));
$contactImportService = new \Whity\Core\Contacts\Import\ContactImportService(
    $db->getPdo(),
    $contactRepository,
    $contactTags,
    new \Whity\Core\Contacts\Import\ContactImportRepository($db->getPdo()),
    $contactEvents,
);
$contactImportService->addTargets(new \Whity\Core\CustomFields\CustomFieldImportTargets($customFieldService, $customFieldRepository, 'contact'));
// SDK 1.119 (WHIT-1209, #2131): plugins' own fields on contacts, kept in step
// with the plugins each workspace has on (made, or archived with their values
// kept), and core's contacts as a plugin service.
$pluginContactFields = new \Whity\Core\Contacts\PluginContactFields(
    $customFieldService,
    static fn (int $tenantId): ?array => $pluginLoader->contactFieldsFor($tenantId),
);
$customFieldService->useOwnedFieldSync($pluginContactFields->syncer());
$pluginLoader->onWorkspaceSwitch(static function (string $plugin, int $tenantId) use ($pluginContactFields): void {
    $pluginContactFields->reconcile($tenantId);
});
\Whity\register_service(\Whity\Sdk\Contacts\Contacts::class, new \Whity\Core\Contacts\HostContacts( // @phpstan-ignore-line
    $contactService,
    $contactRepository,
    $contactTags,
    $customFieldService,
    static fn (int $profileId, string $permission, int $tenantId): bool => \Whity\Core\Contacts\ContactLinks::everyBranch(
        static fn (string $p): bool => $roleChecker->hasPermissionForProfile($profileId, $p, $tenantId),
        $branchAccess,
        $tenantId,
        $profileId,
    )($permission),
));
$contactsHandler = new \Whity\Api\ContactsApiHandler($contactService, $contactTags, $contactImportService, $roleChecker, new \Whity\Core\Contacts\CustomerActivity($db->getPdo()), $branchAccess, $skippedRowWords);
$customFieldsHandler = new \Whity\Api\CustomFieldsApiHandler($customFieldService, $roleChecker);
// Listing a type's fields checks that type's read permission in the handler.
$router->register('GET',    '/api/custom-fields/record-types',             [$customFieldsHandler, 'recordTypes'], null);
$router->register('GET',    '/api/custom-fields',                          [$customFieldsHandler, 'list'],        null);
$router->register('POST',   '/api/custom-fields',                          [$customFieldsHandler, 'create'],      null, null, CorePermissions::FIELDS_MANAGE);
$router->register('PATCH',  '/api/custom-fields/{id:\d+}',                 [$customFieldsHandler, 'update'],      null, null, CorePermissions::FIELDS_MANAGE);
$router->register('POST',   '/api/custom-fields/{id:\d+}/archive',         [$customFieldsHandler, 'archive'],     null, null, CorePermissions::FIELDS_MANAGE);
$router->register('POST',   '/api/custom-fields/{id:\d+}/restore',         [$customFieldsHandler, 'restore'],     null, null, CorePermissions::FIELDS_MANAGE);
$router->register('GET',    '/api/contacts',                               [$contactsHandler, 'list'],        null, null, CorePermissions::CONTACTS_READ);
$router->register('POST',   '/api/contacts',                               [$contactsHandler, 'create'],      null, null, CorePermissions::CONTACTS_WRITE);
$router->register('GET',    '/api/contacts/tags',                          [$contactsHandler, 'listTags'],    null, null, CorePermissions::CONTACTS_READ);
$router->register('GET',    '/api/contacts/{id:\d+}',                      [$contactsHandler, 'show'],        null, null, CorePermissions::CONTACTS_READ);
$router->register('GET',    '/api/contacts/{id:\d+}/activity',             [$contactsHandler, 'activity'],    null, null, CorePermissions::CONTACTS_READ);
$router->register('PATCH',  '/api/contacts/{id:\d+}',                      [$contactsHandler, 'update'],      null, null, CorePermissions::CONTACTS_WRITE);
$router->register('POST',   '/api/contacts/{id:\d+}/archive',              [$contactsHandler, 'archive'],     null, null, CorePermissions::CONTACTS_WRITE);
$router->register('POST',   '/api/contacts/{id:\d+}/restore',              [$contactsHandler, 'restore'],     null, null, CorePermissions::CONTACTS_WRITE);
$router->register('GET',    '/api/contacts/imports',                       [$contactsHandler, 'listImports'], null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('POST',   '/api/contacts/imports',                       [$contactsHandler, 'upload'],      null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('GET',    '/api/contacts/imports/{id:\d+}',              [$contactsHandler, 'showImport'],  null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('POST',   '/api/contacts/imports/{id:\d+}/check',        [$contactsHandler, 'checkImport'], null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('POST',   '/api/contacts/imports/{id:\d+}/run',          [$contactsHandler, 'runImport'],   null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('POST',   '/api/contacts/imports/{id:\d+}/undo',         [$contactsHandler, 'undoImport'],  null, null, CorePermissions::CONTACTS_IMPORT);
$router->register('GET',    '/api/contacts/imports/{id:\d+}/skipped.csv',  [$contactsHandler, 'skippedCsv'],  null, null, CorePermissions::CONTACTS_IMPORT);

// Inventory in core (WHIT-1232, design section 31, register IV.1-IV.24): items,
// units, places and the append-only stock ledger, with the same services for
// plugins (SDK 1.127). Items carry the workspace's own fields (record type
// `inventory.item`); the plan's `inventory.items.max` counts live variants and
// only warns, on Billing and the plan banner (IV.24).
$inventoryDb = new \Whity\Core\Inventory\InventoryDb($db->getPdo());
// WHIT-1520: one state machine service for every kind of record that goes
// through states (design section 45 §6.4, MK.10), with what plugins add.
// Each module registers its own subject before the plugins load.
$stateMachines = new \Whity\Core\States\StateMachines(
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    $hookManager,
    $pluginLoader->getStateMachineExtensions(...),
);
$pluginLoader->useStateMachines($stateMachines->coreMachine(...));
\Whity\register_service(\Whity\Core\States\StateMachines::class, $stateMachines); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\States\StateMachines::class, new \Whity\Core\States\HostStateMachines($stateMachines)); // @phpstan-ignore-line
$inventoryWorkspace = new \Whity\Core\Inventory\InventoryWorkspace($inventoryDb);
$inventoryUnits = new \Whity\Core\Inventory\UnitCatalog($inventoryDb, $inventoryWorkspace);
$inventoryItems = new \Whity\Core\Inventory\ItemService(
    $inventoryDb,
    $inventoryWorkspace,
    $inventoryUnits,
    static function (int $tenantId) use ($settingsService): string {
        $currency = $settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? null;
        return is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'USD';
    },
    $customFieldService,
    $hookManager,
);

// WHIT-1334 (SL.8): an item changed in inventory is copied onto its calendar
// service, and a service saved in the calendar writes its item.
$calendarServiceItems = new \Whity\Core\Calendar\ServiceItems($db->getPdo(), $calendarServiceRepository, $inventoryItems);
$calendarHandler->setServiceItems($calendarServiceItems);
$walkinsHandler->setPriceList(new \Whity\Core\Calendar\PriceList($calendarServiceRepository, $inventoryItems, $settingsService, $brandingService));
foreach ([\Whity\Sdk\Hooks\Events::INVENTORY_ITEM_UPDATED, \Whity\Sdk\Hooks\Events::INVENTORY_ITEM_ARCHIVED] as $itemEvent) {
    $hookManager->listen($itemEvent, function ($data) use ($calendarServiceItems) {
        if (is_array($data) && is_int($data['tenant_id'] ?? null) && is_int($data['item_id'] ?? null)) {
            try {
                $calendarServiceItems->fromItem($data['tenant_id'], $data['item_id']);
            } catch (\Throwable $e) {
                error_log('[calendar] item ' . $data['item_id'] . ' not copied to its service: ' . $e->getMessage());
            }
        }

        return $data;
    });
}
$customFieldRecordTypes->register(new \Whity\Core\CustomFields\CustomFieldRecordType(
    \Whity\Core\Inventory\ItemService::RECORD_TYPE,
    'Items',
    'الأصناف',
    CorePermissions::INVENTORY_READ,
    CorePermissions::INVENTORY_WRITE,
    static fn (int $tenantId, int $id): bool => $inventoryItems->row($tenantId, $id) !== null,
    \Whity\Core\Inventory\ItemService::RESERVED_KEYS,
));
$inventoryLocations = new \Whity\Core\Inventory\LocationService($inventoryDb, $inventoryWorkspace);
// WHIT-1897: whose stock a person works with, by their branches.
$branchedPlaces = new \Whity\Core\Inventory\BranchedPlaces($inventoryDb, $branchAccess);
$inventoryGuard = new \Whity\Core\Inventory\Host\HostInventoryGuard(
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    places: $branchedPlaces,
);
$inventoryReasons = new \Whity\Core\Inventory\ReasonCatalog($inventoryDb, $inventoryWorkspace);
// WHIT-1235: lots, serial numbers and expiry; FEFO and the warning window are workspace settings.
$inventoryLots = new \Whity\Core\Inventory\LotService($inventoryDb, static fn (int $tenantId): array => $settingsService->effective($tenantId));
// WHIT-1318 A4a: the moving average cost (IV.18), kept with each stock batch;
// the batch then goes to the bound accounting export (IV.22), core's books by default.
$inventoryCosts = new \Whity\Core\Inventory\InventoryCosts($inventoryDb, $inventoryItems->currencyFor(...));
$inventoryLedger = new \Whity\Core\Inventory\StockLedger($inventoryDb, $inventoryWorkspace, $inventoryItems, $inventoryUnits, $hookManager, $inventoryReasons, $inventoryLots, $inventoryCosts);
$inventoryItems->useOpeningLots($inventoryLedger->moveIntoOpeningLots(...));
// WHIT-1233: adjustments, counts and transfers as records. Above the
// workspace's value an adjustment or a count's differences travel a route
// (inventory.adjustment, inventory.count); reorder levels watch every posting.
$inventorySettings = static fn (int $tenantId): array => $settingsService->effective($tenantId);
$inventoryOperations = new \Whity\Core\Inventory\StockOperations(
    $inventoryDb,
    $inventoryWorkspace,
    $inventoryItems,
    $inventoryUnits,
    $inventoryLedger,
    $inventoryReasons,
    $inventorySettings,
    $hookManager,
);
$routeSubjectRegistry->register(new \Whity\Core\Inventory\OperationRouteSubject(\Whity\Core\Inventory\OperationRouteSubject::ADJUSTMENT, $inventoryDb, $inventoryOperations));
$routeSubjectRegistry->register(new \Whity\Core\Inventory\OperationRouteSubject(\Whity\Core\Inventory\OperationRouteSubject::COUNT, $inventoryDb, $inventoryOperations));
// WHIT-1301: a change nobody can approve keeps waiting, and the people who
// can fix that are told.
$inventoryOperations->useApprovals(new \Whity\Core\Inventory\OperationRoutes($inventoryDb, $documentRouter, $routeTemplateRepository, $roleChecker, $inventorySettings, $notificationDispatcher));
$inventoryReorder = new \Whity\Core\Inventory\ReorderRules($inventoryDb, $inventoryItems, $inventoryLedger, $hookManager);
$inventoryReorder->subscribe($hookManager);
// WHIT-1234: purchase orders, what suppliers sell, and receiving against an
// order. A purchase order travels the workspace's purchase route when one is
// chosen (inventory.purchase_order); with none it is approved on sending.
$inventorySuppliers = new \Whity\Core\Inventory\SupplierItems($inventoryDb, $inventoryItems, $inventoryUnits);
$inventoryPurchases = new \Whity\Core\Inventory\PurchaseOrders(
    $inventoryDb,
    $inventoryWorkspace,
    $inventoryItems,
    $inventoryUnits,
    $inventoryOperations,
    $inventorySuppliers,
    new \Whity\Database\SequenceCounters($db->getPdo()),
    $inventorySettings,
    $inventoryItems->currencyFor(...),
    $hookManager,
);
$routeSubjectRegistry->register(new \Whity\Core\Inventory\OrderRouteSubject($inventoryDb, $inventoryPurchases));
$inventoryPurchases->useApprovals(new \Whity\Core\Inventory\OperationRoutes($inventoryDb, $documentRouter, $routeTemplateRepository, $roleChecker, $inventorySettings));
// WHIT-1321: quotes to customers (design section 34, QT.1-QT.12). A quote
// travels the workspace's quote route when one is chosen (sales.quote); the
// customer answers on a public page reached by a 256-bit link. What a quote
// turns into is a registry the inventory and accounting lanes fill.
$salesQuoteConversions = new \Whity\Core\Sales\QuoteConversions();
\Whity\register_service(\Whity\Core\Sales\QuoteConversions::class, $salesQuoteConversions); // @phpstan-ignore-line
// "Today" on quotes, orders, invoices and payments is the workspace's day (#3466).
$workspaceClock = (new \Whity\Core\i18n\WorkspaceTimeZone($settingsService))->now(...);
$salesQuotes = new \Whity\Core\Sales\Quotes(
    $inventoryDb,
    $inventoryWorkspace,
    $inventoryItems,
    $inventoryUnits,
    new \Whity\Database\SequenceCounters($db->getPdo()),
    $salesQuoteConversions,
    $inventorySettings,
    $inventoryItems->currencyFor(...),
    $hookManager,
    clock: $workspaceClock,
);
$routeSubjectRegistry->register(new \Whity\Core\Sales\QuoteRouteSubject($inventoryDb, $salesQuotes));
$salesQuotes->useApprovals(new \Whity\Core\Sales\QuoteRoutes($documentRouter, $routeTemplateRepository, $inventorySettings));
$salesQuotesHandler = new \Whity\Api\SalesQuotesApiHandler(
    $salesQuotes,
    $settingsService,
    new DatabaseSharedStore($db->getPdo()),
    \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
    $brandingService,
    static fn (int $tenantId): string => (new \Whity\Core\Branding\TenantHostRepository($db->getPdo()))->findNameById($tenantId) ?? '',
    // WHIT-1323: sending a quote emails it to the customer (EM.1 "Money").
    (static function () use ($brandedEmailSender, $settingsService, $db, $frontendUrls): \Whity\Core\Sales\TradingEmails {
        $emails = new \Whity\Core\Sales\TradingEmails($brandedEmailSender, $settingsService);
        // WHIT-1428: "See it in your account" for customers who have one.
        $emails->setAccountLinks(new \Whity\Core\CustomerArea\CustomerAreaLinks($db->getPdo(), $settingsService, new \Whity\Core\Branding\TenantHostRepository($db->getPdo()), $frontendUrls->base()));

        return $emails;
    })(),
    // WHIT-1341: a quote prints through the document themes, its QR opening the public page.
    new \Whity\Core\Sales\Print\QuoteDocuments(
        $db->getPdo(),
        $documentSourceRepository,
        new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
        static fn (): \Whity\Core\Document\Issuing\TemplateIssuing => \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
        static function (int $tenantId, int $documentId) use ($documentArtifactRepository, $documentArtifactStore): ?array {
            $artifact = $documentArtifactRepository->findLatestForDocument($documentId, $tenantId);

            return $artifact !== null
                ? ['bytes' => $documentArtifactStore->get((string) $artifact['storage_key']), 'content_type' => (string) $artifact['content_type']]
                : null;
        },
    ),
    $roleChecker,
);
$router->register('GET',    '/api/sales/quotes',                     [$salesQuotesHandler, 'list'],     null, null, CorePermissions::QUOTES_READ);
$router->register('POST',   '/api/sales/quotes',                     [$salesQuotesHandler, 'create'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('GET',    '/api/sales/quotes/{id:\d+}',            [$salesQuotesHandler, 'show'],     null, null, CorePermissions::QUOTES_READ);
$router->register('PATCH',  '/api/sales/quotes/{id:\d+}',            [$salesQuotesHandler, 'update'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/submit',     [$salesQuotesHandler, 'submit'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/send',       [$salesQuotesHandler, 'send'],     null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/link',       [$salesQuotesHandler, 'newLink'],  null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/decision',   [$salesQuotesHandler, 'decide'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/revise',     [$salesQuotesHandler, 'revise'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/cancel',     [$salesQuotesHandler, 'cancel'],   null, null, CorePermissions::QUOTES_WRITE);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/print',      [$salesQuotesHandler, 'print'],    null, null, CorePermissions::QUOTES_READ);
$router->register('GET',    '/api/sales/quotes/{id:\d+}/targets',    [$salesQuotesHandler, 'targets'],  null, null, CorePermissions::QUOTES_READ);
$router->register('POST',   '/api/sales/quotes/{id:\d+}/convert',    [$salesQuotesHandler, 'convert'],  null, null, CorePermissions::QUOTES_WRITE);
$router->register('GET',    '/api/sales/settings',                   [$salesQuotesHandler, 'showSettings'],   null, null, CorePermissions::QUOTES_READ);
// Which deals a person sees, for sales orders and proposals on a deal (design section 42 §10.1).
$dealViewer = static function (int $tenantId, ?int $actor) use ($settingsService, $roleChecker): \Whity\Core\Crm\DealViewer {
    return $actor === null ? \Whity\Core\Crm\DealViewer::everyone() : \Whity\Core\Crm\DealViewer::person(
        $actor,
        (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::CRM_OWN_DEALS_ONLY] ?? 'false') === 'true',
        $roleChecker->hasPermissionForProfile($actor, CorePermissions::DEALS_MANAGE, $tenantId)
    );
};
// WHIT-1584: sales orders between the quote and the invoice (design section
// 31 §3.8). An accepted quote turns into one (QT.6, target sales_order); with
// a place the goods are reserved at once, delivered in parts (DN-0001) and
// invoiced in parts through core accounting, wired below once it is built.
$salesOrders = new \Whity\Core\Sales\SalesOrders(
    $inventoryDb,
    $inventoryWorkspace,
    $inventoryItems,
    $inventoryUnits,
    $inventoryLedger,
    new \Whity\Core\Inventory\Reservations($inventoryDb),
    new \Whity\Database\SequenceCounters($db->getPdo()),
    $inventoryItems->currencyFor(...),
    $hookManager,
    $workspaceClock,
);
\Whity\register_service(\Whity\Core\Sales\SalesOrders::class, $salesOrders); // @phpstan-ignore-line
// SDK 1.218: plugins read the workspace's orders and take new ones.
\Whity\register_service(\Whity\Sdk\Sales\SalesOrders::class, new \Whity\Core\Sales\HostSalesOrders( // @phpstan-ignore-line
    $salesOrders,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    viewer: $dealViewer,
    guard: $inventoryGuard,
));
$salesQuoteConversions->register(new \Whity\Core\Sales\SalesOrderQuoteConversion($salesOrders, null, $roleChecker));
$salesOrdersHandler = new \Whity\Api\SalesOrdersApiHandler($salesOrders, $roleChecker, $dealViewer, $branchedInvoices, $branchedPlaces);
$router->register('GET',    '/api/sales/orders',                                         [$salesOrdersHandler, 'list'],     null, null, CorePermissions::SALES_ORDERS_READ);
$router->register('POST',   '/api/sales/orders',                                         [$salesOrdersHandler, 'create'],   null, null, CorePermissions::SALES_ORDERS_WRITE);
$router->register('GET',    '/api/sales/orders/{id:\d+}',                                [$salesOrdersHandler, 'show'],     null, null, CorePermissions::SALES_ORDERS_READ);
$router->register('PATCH',  '/api/sales/orders/{id:\d+}',                                [$salesOrdersHandler, 'update'],   null, null, CorePermissions::SALES_ORDERS_WRITE);
$router->register('POST',   '/api/sales/orders/{id:\d+}/deliveries',                     [$salesOrdersHandler, 'deliver'],  null, null, CorePermissions::SALES_ORDERS_WRITE);
$router->register('GET',    '/api/sales/orders/{id:\d+}/deliveries/{deliveryId:\d+}',    [$salesOrdersHandler, 'delivery'], null, null, CorePermissions::SALES_ORDERS_READ);
$router->register('POST',   '/api/sales/orders/{id:\d+}/invoices',                       [$salesOrdersHandler, 'invoice'],  null, null, CorePermissions::SALES_ORDERS_WRITE);
$router->register('POST',   '/api/sales/orders/{id:\d+}/cancel',                         [$salesOrdersHandler, 'cancel'],   null, null, CorePermissions::SALES_ORDERS_WRITE);
$router->register('PATCH',  '/api/sales/settings',                   [$salesQuotesHandler, 'updateSettings'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('GET',    '/api/public/quotes/{token:[a-f0-9]{64}}',         [$salesQuotesHandler, 'publicShow'],    null);
$router->register('POST',   '/api/public/quotes/{token:[a-f0-9]{64}}/accept',  [$salesQuotesHandler, 'publicAccept'],  null);
$router->register('POST',   '/api/public/quotes/{token:[a-f0-9]{64}}/decline', [$salesQuotesHandler, 'publicDecline'], null);
// WHIT-1451: the sales pipeline (design section 42, CR.7-CR.17). Pipelines
// and their stages, lost reasons and deals; with crm.own_deals_only on, a
// person without deals:manage sees only their own deals.
$crmPipelines = new \Whity\Core\Crm\Pipelines($inventoryDb);
$crmDeals = new \Whity\Core\Crm\Deals(
    $inventoryDb,
    $crmPipelines,
    new \Whity\Database\SequenceCounters($db->getPdo()),
    $inventoryItems->currencyFor(...),
    $hookManager,
);
\Whity\register_service(\Whity\Core\Crm\Pipelines::class, $crmPipelines); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Crm\Deals::class, $crmDeals); // @phpstan-ignore-line
$customFieldRecordTypes->register(new \Whity\Core\CustomFields\CustomFieldRecordType(
    \Whity\Core\Crm\Deals::RECORD_TYPE,
    'Deals',
    'الصفقات',
    CorePermissions::DEALS_READ,
    CorePermissions::DEALS_WRITE,
    static fn (int $tenantId, int $id): bool => $inventoryDb->one('SELECT id FROM crm_deals WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null,
    \Whity\Core\Crm\Deals::RESERVED_KEYS,
));
$crmOwnDealsOnly = static fn (int $tenantId): bool => (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::CRM_OWN_DEALS_ONLY] ?? 'false') === 'true';
$crmGuard = new \Whity\Core\Crm\Host\HostCrmGuard(
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    $crmOwnDealsOnly,
);
\Whity\register_service(\Whity\Sdk\Crm\Pipelines::class, new \Whity\Core\Crm\Host\HostPipelines($crmPipelines, $crmGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Crm\Deals::class, new \Whity\Core\Crm\Host\HostDeals($crmDeals, $crmGuard)); // @phpstan-ignore-line
// WHIT-1455: activities and the timeline, and a deal's quotes and invoices.
// Mentions and assignments reach the person in-app.
$crmActivities = new \Whity\Core\Crm\Activities(
    $inventoryDb,
    $crmDeals,
    $hookManager,
    static function (int $tenantId, int $profileId, string $type, array $message) use ($notificationDispatcher): void {
        $notificationDispatcher->dispatch($tenantId, $profileId, $type, [
            'channels' => ['in_app'],
            'subject' => $message['subject'],
            'body' => $message['body'],
            'data' => ['subjectAr' => $message['subjectAr'], 'bodyAr' => $message['body'], 'url' => $message['url']],
        ]);
    },
);
$crmLinks = new \Whity\Core\Crm\DealLinks($inventoryDb, $crmDeals);
\Whity\register_service(\Whity\Core\Crm\Activities::class, $crmActivities); // @phpstan-ignore-line
// WHIT-1457: leads, converted into a contact, a company and a deal.
$crmLeads = new \Whity\Core\Crm\Leads($inventoryDb, $crmDeals, $inventoryItems->currencyFor(...), $hookManager);
\Whity\register_service(\Whity\Core\Crm\Leads::class, $crmLeads); // @phpstan-ignore-line
// WHIT-1459: wins above what the workspace's route asks for wait for a manager (crm.deal_won, off unless a route is chosen).
$routeSubjectRegistry->register(new \Whity\Core\Crm\DealWonRouteSubject($inventoryDb, $crmDeals));
$crmDeals->useWinRoutes(\Whity\Core\Crm\DealWonRouteSubject::routes(
    $documentRouter,
    $routeTemplateRepository,
    static fn (int $tenantId): array => $settingsService->effective($tenantId),
));
// WHIT-1459: Sales › Reports and the dashboard card, in the workspace's time zone.
$crmReports = new \Whity\Core\Crm\PipelineReports(
    $inventoryDb,
    $crmPipelines,
    static function (int $tenantId) use ($settingsService): \DateTimeZone {
        try {
            return new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    },
);
\Whity\register_service(\Whity\Core\Crm\PipelineReports::class, $crmReports); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Crm\PipelineReports::class, new \Whity\Core\Crm\Host\HostPipelineReports($crmReports, $crmGuard)); // @phpstan-ignore-line
$crmHandler = new \Whity\Api\CrmApiHandler($crmPipelines, $crmDeals, $settingsService, $roleChecker, $crmActivities, $crmLinks, $crmLeads, $crmReports, $branchedInvoices);
\Whity\register_service(\Whity\Sdk\Crm\Activities::class, new \Whity\Core\Crm\Host\HostActivities($crmActivities, $crmGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Crm\Leads::class, new \Whity\Core\Crm\Host\HostLeads($crmLeads, $crmGuard)); // @phpstan-ignore-line
// WHIT-1519 (design section 45): platforms, for the workspace that owns one and
// for its vendors. What plugins add comes from the loader, which loads later.
$platformParts = static fn (int $tenantId): array => $pluginLoader->getPlatformParts($tenantId);
$platformRules = new \Whity\Core\Platform\PlatformRules($inventoryDb, new \Whity\Core\Platform\PlatformRuleRegistry($pluginLoader->getPlatformParts(...)));
$platforms = new \Whity\Core\Platform\Platforms(
    $inventoryDb,
    static fn (int $tenantId): string => (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? 'USD'),
    static function (int $tenantId, int $formId) use ($formRepository): bool {
        $form = $formRepository->find($tenantId, $formId);

        return $form !== null && \Whity\Core\Form\FormStatus::acceptsSubmissions((string) $form['status']);
    },
);
$platformPlans = new \Whity\Core\Platform\PlatformPlans($inventoryDb, $platformRules);
$platformCategories = new \Whity\Core\Platform\PlatformCategories($inventoryDb);
$platformVendors = new \Whity\Core\Platform\PlatformVendors($inventoryDb, $platformPlans, $platformCategories, $platformRules);
$platformMembership = new \Whity\Core\Platform\PlatformMembership($inventoryDb, $platformRules);
$platformEvents = new \Whity\Core\Platform\VendorEvents($hookManager);
// What a vendor pays its platform for a plan, through the payment plugin in use.
$vendorBilling = new \Whity\Core\Platform\VendorBilling(
    $inventoryDb,
    static fn (): ?\Whity\Core\Billing\External\SdkBillingPortalBridge => $billingPortal->pluginBridge(),
    $frontendUrls->base() . \Whity\Core\Platform\VendorNotifier::PAGE,
    $logger,
);
$externalBillingHandler->useVendorBilling($vendorBilling);
$billingAccessRefresh->useVendorBilling($vendorBilling);
$vendorBilling->subscribe($hookManager);
$vendorLifecycle = new \Whity\Core\Platform\VendorLifecycle(
    $platformVendors,
    $platformMembership,
    $platformEvents,
    new \Whity\Core\Platform\VendorNotifier($inventoryDb, $frontendUrls, $notificationDispatcher, $brandedEmailSender, $profileEmailRepository),
    $auditLogger,
    $vendorBilling,
);
$platformHandler = new \Whity\Api\PlatformApiHandler(
    $platforms,
    $platformVendors,
    $vendorLifecycle,
    $platformRules,
    $platformPlans,
    $platformCategories,
    new \Whity\Core\Platform\PlatformReports($inventoryDb, $platformParts),
    $platformEvents,
    $platformParts,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $vendorBilling,
);
$platformMembershipHandler = new \Whity\Api\PlatformMembershipApiHandler(
    $platformMembership,
    $vendorLifecycle,
    new \Whity\Core\Platform\PlatformSignup($platforms, $platformMembership, $vendorLifecycle, $formRepository, $formFieldRepository, $submissionIssuer, $formUploadStore, $platformParts),
    new \Whity\Core\Branding\TenantHostRepository($db->getPdo()),
    new DatabaseSharedStore($db->getPdo()),
    $vendorBilling,
);
\Whity\register_service(\Whity\Sdk\Platform\Platforms::class, new \Whity\Core\Platform\Host\HostPlatforms( // @phpstan-ignore-line
    $inventoryDb,
    $platformRules,
    $platformMembership,
    new \Whity\Core\Platform\PlatformEntitlements($inventoryDb),
));
// Applications and invitations wait in Waiting for you.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Platform\PlatformInboxSource::KEY,
    new \Whity\Core\Platform\PlatformInboxSource(
        $platforms,
        $platformVendors,
        $platformMembership,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
$router->register('GET',    '/api/platform',                                     [$platformHandler, 'show'],           null, null, CorePermissions::PLATFORM_READ);
$router->register('POST',   '/api/platform',                                     [$platformHandler, 'create'],         null, null, CorePermissions::PLATFORM_RULES);
$router->register('PATCH',  '/api/platform',                                     [$platformHandler, 'update'],         null, null, CorePermissions::PLATFORM_RULES);
$router->register('GET',    '/api/platform/vendors',                             [$platformHandler, 'vendors'],        null, null, CorePermissions::PLATFORM_READ);
$router->register('POST',   '/api/platform/vendors',                             [$platformHandler, 'invite'],         null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('GET',    '/api/platform/vendors/{id:\d+}',                    [$platformHandler, 'vendor'],         null, null, CorePermissions::PLATFORM_READ);
$router->register('PATCH',  '/api/platform/vendors/{id:\d+}',                    [$platformHandler, 'updateVendor'],   null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/approve',            [$platformHandler, 'approve'],        null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/refuse',             [$platformHandler, 'refuse'],         null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/suspend',            [$platformHandler, 'suspend'],        null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/resume',             [$platformHandler, 'resume'],         null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/remove',             [$platformHandler, 'remove'],         null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('POST',   '/api/platform/vendors/{id:\d+}/withdraw',           [$platformHandler, 'withdraw'],       null, null, CorePermissions::PLATFORM_VENDORS);
$router->register('GET',    '/api/platform/rules',                               [$platformHandler, 'rules'],          null, null, CorePermissions::PLATFORM_READ);
$router->register('PUT',    '/api/platform/rules/{key:[a-z0-9_.]+}',             [$platformHandler, 'setRule'],        null, null, CorePermissions::PLATFORM_RULES);
$router->register('GET',    '/api/platform/rules/{key:[a-z0-9_.]+}/history',     [$platformHandler, 'ruleHistory'],    null, null, CorePermissions::PLATFORM_READ);
$router->register('GET',    '/api/platform/plans',                               [$platformHandler, 'plans'],          null, null, CorePermissions::PLATFORM_READ);
$router->register('POST',   '/api/platform/plans',                               [$platformHandler, 'createPlan'],     null, null, CorePermissions::PLATFORM_RULES);
$router->register('PATCH',  '/api/platform/plans/{id:\d+}',                      [$platformHandler, 'updatePlan'],     null, null, CorePermissions::PLATFORM_RULES);
$router->register('GET',    '/api/platform/categories',                          [$platformHandler, 'categories'],     null, null, CorePermissions::PLATFORM_READ);
$router->register('POST',   '/api/platform/categories',                          [$platformHandler, 'createCategory'], null, null, CorePermissions::PLATFORM_RULES);
$router->register('PATCH',  '/api/platform/categories/{id:\d+}',                 [$platformHandler, 'updateCategory'], null, null, CorePermissions::PLATFORM_RULES);
$router->register('DELETE', '/api/platform/categories/{id:\d+}',                 [$platformHandler, 'deleteCategory'], null, null, CorePermissions::PLATFORM_RULES);
$router->register('GET',    '/api/platform/reports',                             [$platformHandler, 'reports'],        null, null, CorePermissions::PLATFORM_READ);
$router->register('GET',    '/api/platform/reports/{key:[a-z0-9_.]+}',           [$platformHandler, 'report'],         null, null, CorePermissions::PLATFORM_READ);
$router->register('GET',    '/api/platform/membership',                          [$platformMembershipHandler, 'show'],    null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/membership/{id:\d+}/accept',          [$platformMembershipHandler, 'accept'],  null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/membership/{id:\d+}/decline',         [$platformMembershipHandler, 'decline'], null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/leave',                               [$platformMembershipHandler, 'leave'],   null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/membership/payment',                  [$platformMembershipHandler, 'pay'],     null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/membership/payment/refresh',          [$platformMembershipHandler, 'refreshPayment'], null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('GET',    '/api/platform/signup/{handle:[a-z0-9-]+}',          [$platformMembershipHandler, 'signup'],  null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/signup/{handle:[a-z0-9-]+}',          [$platformMembershipHandler, 'apply'],   null, null, CorePermissions::PLATFORM_MEMBERSHIP);
$router->register('POST',   '/api/platform/signup/{handle:[a-z0-9-]+}/uploads',  [$platformMembershipHandler, 'upload'],  null, null, CorePermissions::PLATFORM_MEMBERSHIP);
// WHIT-1505: webhooks Whity had to pause wait in Waiting for you.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Webhooks\WebhooksInboxSource::KEY,
    new \Whity\Core\Webhooks\WebhooksInboxSource(
        $webhookStore,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
// WHIT-1583: connected products (design section 46 §6.1). Plugins offer the
// connectors (SDK 1.214); core keeps the connections, signs in, and runs the
// sync on the queue. The engine is a service so that `queue:work`, which boots
// this wiring too, runs the same one.
$connectorRegistry = new \Whity\Core\Connectors\Connectors();
$connectorRegistry->addRecordType(new \Whity\Core\Connectors\ContactRecords($db->getPdo(), $contactService));
$connectionStore = new \Whity\Core\Connectors\ConnectionStore($db->getPdo(), static fn (): \Whity\Core\Security\EncryptedSecretStore => $secretStore);
$connectionLinks = new \Whity\Core\Connectors\ExternalLinks($db->getPdo());
// Addresses a person typed (an Odoo server) must never reach this server's own network.
$connectorHttp = new \Whity\Sdk\Http\Outbound\StreamHttpClient(timeoutSeconds: 20, addressPolicy: \Whity\Sdk\Http\Outbound\AddressPolicy::publicOnly());
$connectorOAuth = new \Whity\Core\Connectors\OAuth($connectorHttp);
$connectorSync = new \Whity\Core\Connectors\ConnectorSync($connectionStore, $connectionLinks, $connectorRegistry, $connectorOAuth, $connectorHttp, $rateLimitStore, $logger);
\Whity\register_service(\Whity\Core\Connectors\ConnectorSync::class, $connectorSync); // @phpstan-ignore-line
$connectionService = new \Whity\Core\Connectors\ConnectionService(
    $connectionStore,
    $connectorRegistry,
    $connectorSync,
    $connectorOAuth,
    rtrim($frontendUrls->base(), '/') . '/admin/settings/connections/oauth',
    static function (int $tenantId, int $connectionId, string $job) use ($queueService): void {
        \Whity\Core\Connectors\ConnectorsDueJob::queue($queueService, $tenantId, $connectionId, $job);
    },
    $auditLogger,
);
$connectionsHandler = new \Whity\Api\ConnectionsApiHandler($connectionService, $connectionStore, $connectorRegistry, $connectionLinks, $roleChecker);
$router->register('GET',    '/api/connections/products',                     [$connectionsHandler, 'list'],        null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products',                     [$connectionsHandler, 'create'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/oauth',               [$connectionsHandler, 'finishOAuth'], null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('GET',    '/api/connections/products/{id:\d+}',            [$connectionsHandler, 'show'],        null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('GET',    '/api/connections/products/{id:\d+}/log',        [$connectionsHandler, 'log'],         null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('PATCH',  '/api/connections/products/{id:\d+}',            [$connectionsHandler, 'update'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('DELETE', '/api/connections/products/{id:\d+}',            [$connectionsHandler, 'delete'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/sign-in',    [$connectionsHandler, 'signIn'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/accept',     [$connectionsHandler, 'accept'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/sync',       [$connectionsHandler, 'sync'],        null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/unsure/{record:\d+}/send', [$connectionsHandler, 'sendAgain'], null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/unsure/{record:\d+}/link', [$connectionsHandler, 'linkFound'], null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/unsure/{record:\d+}/leave', [$connectionsHandler, 'leaveRecord'], null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/pause',      [$connectionsHandler, 'pause'],       null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/resume',     [$connectionsHandler, 'resume'],      null, null, CorePermissions::CONNECTIONS_MANAGE);
$router->register('POST',   '/api/connections/products/{id:\d+}/disconnect', [$connectionsHandler, 'disconnect'],  null, null, CorePermissions::CONNECTIONS_MANAGE);
// Connections that need a new sign-in or keep failing wait in Waiting for you.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Connectors\ConnectionsInboxSource::KEY,
    new \Whity\Core\Connectors\ConnectionsInboxSource(
        $connectionStore,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
// WHIT-1518: payments a person has to look at.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Payments\PaymentsInboxSource::KEY,
    new \Whity\Core\Payments\PaymentsInboxSource(
        $paymentStore,
        // An online payment has no branch, so it waits for whoever sees the whole company's.
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
            && $branchAccess->seesAll($tenantId, $profileId, $permission),
    )
);
// Due next steps and accepted quotes wait in Waiting for you.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Crm\CrmInboxSource::KEY,
    new \Whity\Core\Crm\CrmInboxSource(
        $crmActivities,
        $crmLinks,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
$router->register('GET',    '/api/crm/pipelines',                        [$crmHandler, 'pipelines'],        null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/pipelines',                        [$crmHandler, 'createPipeline'],   null, null, CorePermissions::DEALS_MANAGE);
$router->register('PATCH',  '/api/crm/pipelines/{id:\d+}',               [$crmHandler, 'updatePipeline'],   null, null, CorePermissions::DEALS_MANAGE);
$router->register('POST',   '/api/crm/pipelines/{id:\d+}/archive',       [$crmHandler, 'archivePipeline'],  null, null, CorePermissions::DEALS_MANAGE);
$router->register('POST',   '/api/crm/pipelines/{id:\d+}/restore',       [$crmHandler, 'restorePipeline'],  null, null, CorePermissions::DEALS_MANAGE);
$router->register('GET',    '/api/crm/pipelines/{id:\d+}/summary',       [$crmHandler, 'summary'],          null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/pipelines/{id:\d+}/stages',        [$crmHandler, 'addStage'],         null, null, CorePermissions::DEALS_MANAGE);
$router->register('POST',   '/api/crm/pipelines/{id:\d+}/stages/order',  [$crmHandler, 'orderStages'],      null, null, CorePermissions::DEALS_MANAGE);
$router->register('PATCH',  '/api/crm/stages/{id:\d+}',                  [$crmHandler, 'updateStage'],      null, null, CorePermissions::DEALS_MANAGE);
$router->register('POST',   '/api/crm/stages/{id:\d+}/archive',          [$crmHandler, 'archiveStage'],     null, null, CorePermissions::DEALS_MANAGE);
$router->register('GET',    '/api/crm/lost-reasons',                     [$crmHandler, 'lostReasons'],      null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/lost-reasons',                     [$crmHandler, 'addLostReason'],    null, null, CorePermissions::DEALS_MANAGE);
$router->register('PATCH',  '/api/crm/lost-reasons/{id:\d+}',            [$crmHandler, 'updateLostReason'], null, null, CorePermissions::DEALS_MANAGE);
$router->register('GET',    '/api/crm/deals',                            [$crmHandler, 'deals'],            null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/deals',                            [$crmHandler, 'createDeal'],       null, null, CorePermissions::DEALS_WRITE);
$router->register('GET',    '/api/crm/deals/{id:\d+}',                   [$crmHandler, 'deal'],             null, null, CorePermissions::DEALS_READ);
$router->register('PATCH',  '/api/crm/deals/{id:\d+}',                   [$crmHandler, 'updateDeal'],       null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/move',              [$crmHandler, 'moveDeal'],         null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/win',               [$crmHandler, 'winDeal'],          null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/lose',              [$crmHandler, 'loseDeal'],         null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/reopen',            [$crmHandler, 'reopenDeal'],       null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/archive',           [$crmHandler, 'archiveDeal'],      null, null, CorePermissions::DEALS_WRITE);
$router->register('GET',    '/api/crm/deals/{id:\d+}/timeline',          [$crmHandler, 'dealTimeline'],     null, null, CorePermissions::DEALS_READ);
$router->register('GET',    '/api/crm/contacts/{id:\d+}/timeline',       [$crmHandler, 'contactTimeline'],  null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/activities',                       [$crmHandler, 'createActivity'],   null, null, CorePermissions::DEALS_WRITE);
$router->register('PATCH',  '/api/crm/activities/{id:\d+}',              [$crmHandler, 'updateActivity'],   null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/activities/{id:\d+}/done',         [$crmHandler, 'completeActivity'], null, null, CorePermissions::DEALS_WRITE);
$router->register('DELETE', '/api/crm/activities/{id:\d+}',              [$crmHandler, 'deleteActivity'],   null, null, CorePermissions::DEALS_WRITE);
$router->register('GET',    '/api/crm/deals/{id:\d+}/links',             [$crmHandler, 'dealLinks'],        null, null, CorePermissions::DEALS_READ);
$router->register('POST',   '/api/crm/deals/{id:\d+}/quotes',            [$crmHandler, 'linkQuote'],        null, null, CorePermissions::DEALS_WRITE);
$router->register('DELETE', '/api/crm/deals/{id:\d+}/quotes/{quote_id:\d+}', [$crmHandler, 'unlinkQuote'], null, null, CorePermissions::DEALS_WRITE);
$router->register('POST',   '/api/crm/deals/{id:\d+}/invoices',          [$crmHandler, 'linkInvoice'],      null, null, CorePermissions::DEALS_WRITE);
$router->register('DELETE', '/api/crm/deals/{id:\d+}/invoices/{invoice_id:\d+}', [$crmHandler, 'unlinkInvoice'], null, null, CorePermissions::DEALS_WRITE);
$router->register('GET',    '/api/crm/leads',                              [$crmHandler, 'leadsList'],        null, null, CorePermissions::LEADS_READ);
$router->register('POST',   '/api/crm/leads',                              [$crmHandler, 'createLead'],       null, null, CorePermissions::LEADS_WRITE);
$router->register('GET',    '/api/crm/leads/{id:\d+}',                     [$crmHandler, 'lead'],             null, null, CorePermissions::LEADS_READ);
$router->register('PATCH',  '/api/crm/leads/{id:\d+}',                     [$crmHandler, 'updateLead'],       null, null, CorePermissions::LEADS_WRITE);
$router->register('POST',   '/api/crm/leads/{id:\d+}/convert',             [$crmHandler, 'convertLead'],      null, null, CorePermissions::LEADS_WRITE);
$router->register('POST',   '/api/crm/leads/{id:\d+}/disqualify',          [$crmHandler, 'disqualifyLead'],   null, null, CorePermissions::LEADS_WRITE);
$router->register('GET',    '/api/crm/leads/{id:\d+}/timeline',            [$crmHandler, 'leadTimeline'],     null, null, CorePermissions::LEADS_READ);
$router->register('POST',   '/api/crm/leads/{id:\d+}/activities',          [$crmHandler, 'createLeadActivity'], null, null, CorePermissions::LEADS_WRITE);
$router->register('GET',    '/api/crm/reports/{key:[a-z_]+}',              [$crmHandler, 'report'],           null, null, CorePermissions::DEALS_READ);
$router->register('GET',    '/api/crm/dashboard-card',                     [$crmHandler, 'dashboardCard'],    null, null, CorePermissions::DEALS_READ);
$router->register('GET',    '/api/crm/people',                           [$crmHandler, 'people'],           null, null, CorePermissions::DEALS_READ);
$router->register('GET',    '/api/crm/settings',                         [$crmHandler, 'showSettings'],     null, null, CorePermissions::DEALS_READ);
$router->register('PATCH',  '/api/crm/settings',                         [$crmHandler, 'updateSettings'],   null, null, CorePermissions::SETTINGS_WRITE);
// WHIT-1520: what a workspace sells and when it is open (design section 45
// §6.1). A listing makes an inventory item sellable; its states are the first
// subject of the state machines, and a plugin may add a way to price.
$workspaceZone = static function (int $tenantId) use ($settingsService): \DateTimeZone {
    try {
        return new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
    } catch (\Throwable) {
        return new \DateTimeZone('UTC');
    }
};
$openingHours = new \Whity\Core\Hours\OpeningHours($inventoryDb, $workspaceZone, [
    \Whity\Sdk\Hours\OpeningHours::WORKSPACE => static fn (int $tenantId, int $id): bool => $id === 0,
    \Whity\Sdk\Hours\OpeningHours::BRANCH => static fn (int $tenantId, int $id): bool => $inventoryDb->one('SELECT id FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null,
    \Whity\Sdk\Hours\OpeningHours::LISTING => static fn (int $tenantId, int $id): bool => $inventoryDb->one('SELECT id FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL', [':tenant_id' => $tenantId, ':id' => $id]) !== null,
], new \Whity\Core\Calendar\Shared\Closures($inventoryDb)); // WHIT-1565: closures close the hours in force (SH.10)
$catalogueCategories = new \Whity\Core\Catalogue\Categories($inventoryDb);
$catalogueAddOns = new \Whity\Core\Catalogue\AddOns($inventoryDb, $inventoryItems);
$catalogueMedia = new \Whity\Core\Catalogue\ListingMedia($inventoryDb, $storageDriver);
$catalogueListings = new \Whity\Core\Catalogue\Listings(
    $inventoryDb,
    $inventoryItems,
    $catalogueCategories,
    $catalogueAddOns,
    $catalogueMedia,
    $openingHours,
    $pluginLoader->getListingPricing(...),
    $customFieldService,
    $hookManager,
);
$stateMachines->register(new \Whity\Core\Catalogue\ListingSubject($inventoryDb));
$hookManager->listen(\Whity\Sdk\Hooks\Events::CATALOGUE_LISTING_TRANSITIONED, static function ($data) use ($catalogueListings) {
    if (is_array($data)) {
        $catalogueListings->onTransitioned($data);
    }

    return $data;
});
$customFieldRecordTypes->register(new \Whity\Core\CustomFields\CustomFieldRecordType(
    \Whity\Core\Catalogue\Listings::RECORD_TYPE,
    'Menu',
    'القائمة',
    CorePermissions::CATALOGUE_READ,
    CorePermissions::CATALOGUE_WRITE,
    $catalogueListings->exists(...),
    \Whity\Core\Catalogue\Listings::RESERVED_KEYS,
));
\Whity\register_service(\Whity\Core\Catalogue\Listings::class, $catalogueListings); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Hours\OpeningHours::class, $openingHours); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Hours\OpeningHours::class, new \Whity\Core\Hours\HostOpeningHours($openingHours)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Catalogue\Listings::class, new \Whity\Core\Catalogue\HostListings( // @phpstan-ignore-line
    $catalogueListings,
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
));
// WHIT-1578 (SDK 1.208): a plugin makes the menu's sections and add-on groups.
$catalogueHostCalls = new \Whity\Core\Catalogue\HostCatalogueCalls(
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
);
\Whity\register_service(\Whity\Sdk\Catalogue\Sections::class, new \Whity\Core\Catalogue\HostSections($catalogueCategories, $catalogueHostCalls)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Catalogue\AddOnGroups::class, new \Whity\Core\Catalogue\HostAddOnGroups($catalogueAddOns, $catalogueHostCalls)); // @phpstan-ignore-line
$cataloguePromotions =new \Whity\Core\Catalogue\Promotions($inventoryDb, $catalogueListings, $catalogueCategories, $inventoryItems->currencyFor(...), $pluginLoader->getPromotionConditions(...));
\Whity\register_service(\Whity\Core\Catalogue\Promotions::class, $cataloguePromotions); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Promotions\Promotions::class, new \Whity\Core\Catalogue\HostPromotions($cataloguePromotions)); // @phpstan-ignore-line
$cataloguePromotionsHandler = new \Whity\Api\CataloguePromotionsApiHandler($cataloguePromotions);
$router->register('GET',    '/api/catalogue/promotions',                                  [$cataloguePromotionsHandler, 'list'],   null, null, CorePermissions::PROMOTIONS_READ);
$router->register('POST',   '/api/catalogue/promotions',                                  [$cataloguePromotionsHandler, 'create'], null, null, CorePermissions::PROMOTIONS_WRITE);
$router->register('GET',    '/api/catalogue/promotions/{id:\d+}',                         [$cataloguePromotionsHandler, 'show'],   null, null, CorePermissions::PROMOTIONS_READ);
$router->register('PATCH',  '/api/catalogue/promotions/{id:\d+}',                         [$cataloguePromotionsHandler, 'update'], null, null, CorePermissions::PROMOTIONS_WRITE);
$router->register('DELETE', '/api/catalogue/promotions/{id:\d+}',                         [$cataloguePromotionsHandler, 'delete'], null, null, CorePermissions::PROMOTIONS_WRITE);
// WHIT-1552 (SDK 1.204): coupons a plugin or a core feature gives one customer.
$issuedCoupons = new \Whity\Core\Catalogue\IssuedCoupons($inventoryDb, $inventoryItems->currencyFor(...));
\Whity\register_service(\Whity\Core\Catalogue\IssuedCoupons::class, $issuedCoupons); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Promotions\CouponIssuer::class, new \Whity\Core\Catalogue\HostCouponIssuer($issuedCoupons)); // @phpstan-ignore-line
$issuedCouponsHandler = new \Whity\Api\IssuedCouponsApiHandler($issuedCoupons);
$router->register('GET',    '/api/catalogue/promotions/issued',                           [$issuedCouponsHandler, 'list'],         null, null, CorePermissions::PROMOTIONS_ISSUED_READ);
$router->register('GET',    '/api/catalogue/promotions/issued/{id:\d+}',                  [$issuedCouponsHandler, 'show'],         null, null, CorePermissions::PROMOTIONS_ISSUED_READ);
$catalogueHandler = new \Whity\Api\CatalogueApiHandler(
    $catalogueListings,
    $catalogueCategories,
    $catalogueAddOns,
    $catalogueMedia,
    $openingHours,
    $stateMachines,
    $settingsService,
    $roleChecker,
    $inventoryItems->currencyFor(...),
    new \Whity\Core\Branding\TenantHostRepository($db->getPdo()),
    $frontendUrls->base(),
);
$router->register('GET',    '/api/catalogue/listings',                                    [$catalogueHandler, 'listings'],         null, null, CorePermissions::CATALOGUE_READ);
$router->register('POST',   '/api/catalogue/listings',                                    [$catalogueHandler, 'createListing'],    null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('GET',    '/api/catalogue/listings/{id:\d+}',                           [$catalogueHandler, 'listing'],          null, null, CorePermissions::CATALOGUE_READ);
$router->register('PATCH',  '/api/catalogue/listings/{id:\d+}',                           [$catalogueHandler, 'updateListing'],    null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('DELETE', '/api/catalogue/listings/{id:\d+}',                           [$catalogueHandler, 'deleteListing'],    null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('POST',   '/api/catalogue/listings/{id:\d+}/status',                    [$catalogueHandler, 'stepListing'],      null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('GET',    '/api/catalogue/listings/{id:\d+}/history',                   [$catalogueHandler, 'listingHistory'],   null, null, CorePermissions::CATALOGUE_READ);
$router->register('POST',   '/api/catalogue/listings/{id:\d+}/photos',                    [$catalogueHandler, 'addPhoto'],         null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('PATCH',  '/api/catalogue/listings/{id:\d+}/photos/{photo_id:\d+}',     [$catalogueHandler, 'updatePhoto'],      null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('DELETE', '/api/catalogue/listings/{id:\d+}/photos/{photo_id:\d+}',     [$catalogueHandler, 'deletePhoto'],      null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('GET',    '/api/catalogue/photos/{id:\d+}',                             [$catalogueHandler, 'photo'],            null, null, CorePermissions::CATALOGUE_READ);
$router->register('GET',    '/api/catalogue/categories',                                  [$catalogueHandler, 'categories'],       null, null, CorePermissions::CATALOGUE_READ);
$router->register('POST',   '/api/catalogue/categories',                                  [$catalogueHandler, 'createCategory'],   null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('PATCH',  '/api/catalogue/categories/{id:\d+}',                         [$catalogueHandler, 'updateCategory'],   null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('DELETE', '/api/catalogue/categories/{id:\d+}',                         [$catalogueHandler, 'deleteCategory'],   null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('GET',    '/api/catalogue/addon-groups',                                [$catalogueHandler, 'addOnGroups'],      null, null, CorePermissions::CATALOGUE_READ);
$router->register('POST',   '/api/catalogue/addon-groups',                                [$catalogueHandler, 'createAddOnGroup'], null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('PATCH',  '/api/catalogue/addon-groups/{id:\d+}',                       [$catalogueHandler, 'updateAddOnGroup'], null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('DELETE', '/api/catalogue/addon-groups/{id:\d+}',                       [$catalogueHandler, 'deleteAddOnGroup'], null, null, CorePermissions::CATALOGUE_WRITE);
$router->register('GET',    '/api/catalogue/settings',                                    [$catalogueHandler, 'showSettings'],     null, null, CorePermissions::CATALOGUE_READ);
$router->register('PATCH',  '/api/catalogue/settings',                                    [$catalogueHandler, 'updateSettings'],   null, null, CorePermissions::SETTINGS_WRITE);
$router->register('GET',    '/api/opening-hours/{type:[a-z_]+}/{id:\d+}',                 [$catalogueHandler, 'openingHours'],     null, null, CorePermissions::CATALOGUE_READ);
$router->register('PUT',    '/api/opening-hours/{type:[a-z_]+}/{id:\d+}',                 [$catalogueHandler, 'replaceOpeningHours'], null, null, CorePermissions::CATALOGUE_WRITE);
// WHIT-1565: the shared calendars (design section 49, SH.1–SH.11): the
// workspace's calendar and each unit's, categories, closures and working days.
$sharedClosures = new \Whity\Core\Calendar\Shared\Closures($inventoryDb);
$sharedCategories = new \Whity\Core\Calendar\Shared\SharedCategories($inventoryDb);
$sharedEvents = new \Whity\Core\Calendar\Shared\SharedEvents($inventoryDb, $sharedCategories, $workspaceZone);
$workingDays = new \Whity\Core\Calendar\Shared\WorkingDays(
    $sharedClosures,
    static fn (int $tenantId): array => \Whity\Core\Calendar\CalendarSettings::fromSettings($settingsService->effective($tenantId))->weekendDays,
);
\Whity\register_service(\Whity\Core\Calendar\Shared\Closures::class, $sharedClosures); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Calendar\Shared\WorkingDays::class, $workingDays); // @phpstan-ignore-line
$sharedCalendarHandler = new \Whity\Api\SharedCalendarApiHandler($inventoryDb, $sharedCategories, $sharedEvents, $sharedClosures, $workingDays, $ouReachResolver, $roleChecker, $auditLogger);
$router->register('GET',    '/api/calendar/shared/calendars',             [$sharedCalendarHandler, 'calendars'],      null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/shared/events',                [$sharedCalendarHandler, 'events'],         null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/shared/events',                [$sharedCalendarHandler, 'createEvent'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/shared/events/{id:\d+}',       [$sharedCalendarHandler, 'event'],          null, null, CorePermissions::CALENDAR_READ);
$router->register('PATCH',  '/api/calendar/shared/events/{id:\d+}',       [$sharedCalendarHandler, 'updateEvent'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('DELETE', '/api/calendar/shared/events/{id:\d+}',       [$sharedCalendarHandler, 'deleteEvent'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/shared/categories',            [$sharedCalendarHandler, 'categories'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('POST',   '/api/calendar/shared/categories',            [$sharedCalendarHandler, 'createCategory'], null, null, CorePermissions::CALENDAR_SHARED_MANAGE);
$router->register('PATCH',  '/api/calendar/shared/categories/{id:\d+}',   [$sharedCalendarHandler, 'updateCategory'], null, null, CorePermissions::CALENDAR_SHARED_MANAGE);
$router->register('GET',    '/api/calendar/shared/closed-days',           [$sharedCalendarHandler, 'closedDays'],     null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/working-days',                 [$sharedCalendarHandler, 'workingDays'],    null, null, CorePermissions::CALENDAR_READ);
$router->register('GET',    '/api/calendar/working-days/add',             [$sharedCalendarHandler, 'addWorkingDays'], null, null, CorePermissions::CALENDAR_READ);
// WHIT-1522: loyalty (design section 45 §11, MK.29): stamps, points and tiers,
// and rewards handed over at the counter, with no order.
$loyaltyZone = static fn (int $tenantId): string => (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC');
// WHIT-1525: the plugins that put a customer's card in their phone's wallet.
$walletIssuers = new \Whity\Core\Loyalty\WalletIssuers();
\Whity\register_service(\Whity\Core\Loyalty\WalletIssuers::class, $walletIssuers);
// WHIT-1988: staff ask a customer their name before a reward, unless the workspace turned it off.
$loyaltyCheck = new \Whity\Core\Loyalty\RedeemCheck($settingsService);
$loyalty = \Whity\Core\Loyalty\Loyalty::of($inventoryDb, $loyaltyZone, $walletIssuers, new \Whity\Core\Queue\QueueService(new \Whity\Core\Queue\JobRepository($db->getPdo())), null, $hookManager, $loyaltyCheck->asksName(...));
[$loyaltyPrograms, $loyaltyAccounts] = [$loyalty->programs, $loyalty->accounts];
// WHIT-1576 (SDK 1.212): plugins read and add to what customers collect; WHIT-1577: every entry is told as loyalty.* events.
\Whity\register_service(\Whity\Sdk\Loyalty\Accounts::class, new \Whity\Core\Loyalty\HostLoyaltyAccounts( // @phpstan-ignore-line
    $loyaltyAccounts,
    $loyaltyPrograms,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    null,
    $auditLogger,
));
$walletCardsHandler = new \Whity\Api\WalletCardsApiHandler($walletIssuers, new DatabaseSharedStore($db->getPdo()));
$router->register('GET',    '/api/public/wallet-cards/{workspace:\d+}/{issuer:[a-z][a-z0-9-]{1,39}}/{path:.+}', [$walletCardsHandler, 'answer'], null);
$router->register('POST',   '/api/public/wallet-cards/{workspace:\d+}/{issuer:[a-z][a-z0-9-]{1,39}}/{path:.+}', [$walletCardsHandler, 'answer'], null);
$router->register('DELETE', '/api/public/wallet-cards/{workspace:\d+}/{issuer:[a-z][a-z0-9-]{1,39}}/{path:.+}', [$walletCardsHandler, 'answer'], null);
// WHIT-1524: how loyalty is doing, in Reports.
foreach (\Whity\Core\Loyalty\LoyaltyReportSource::ALL as $loyaltyReport) {
    $reportSourceRegistry->registerCoreSource($loyaltyReport, new \Whity\Core\Loyalty\LoyaltyReportSource($loyaltyReport, $inventoryDb, $serverLabels, $loyaltyZone));
}
// WHIT-1988: the customer is told in the app when a reward was used on their card.
$rewardUsed = new \Whity\Core\Loyalty\RewardUsedNotice(
    $inventoryDb,
    (new \Whity\Core\Document\Print\WorkspaceName($db->getPdo()))->of(...),
    static fn (int $tenantId): ?string => (new \Whity\Core\Branding\TenantHostRepository($db->getPdo()))->findSlugById($tenantId),
    $notificationDispatcher->dispatch(...),
);
$hookManager->listen(\Whity\Sdk\Hooks\Events::LOYALTY_REDEEMED, static function (array $data) use ($rewardUsed): void {
    $rewardUsed->tell($data);
});
$loyaltyHandler = new \Whity\Api\LoyaltyApiHandler($loyaltyPrograms, $loyaltyAccounts, $roleChecker, $auditLogger, $loyaltyCheck);
$router->register('GET',   '/api/loyalty/settings',                             [$loyaltyHandler, 'settings'],       null, null, CorePermissions::LOYALTY_READ);
$router->register('PATCH', '/api/loyalty/settings',                             [$loyaltyHandler, 'updateSettings'], null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('GET',   '/api/loyalty/programs',                             [$loyaltyHandler, 'programs'],       null, null, CorePermissions::LOYALTY_READ);
$router->register('POST',  '/api/loyalty/programs',                             [$loyaltyHandler, 'createProgram'],  null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('GET',   '/api/loyalty/programs/{id:\d+}',                    [$loyaltyHandler, 'program'],        null, null, CorePermissions::LOYALTY_READ);
$router->register('PATCH', '/api/loyalty/programs/{id:\d+}',                    [$loyaltyHandler, 'updateProgram'],  null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('POST',  '/api/loyalty/programs/{id:\d+}/rewards',            [$loyaltyHandler, 'addReward'],      null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('PATCH', '/api/loyalty/rewards/{id:\d+}',                     [$loyaltyHandler, 'updateReward'],   null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('GET',   '/api/loyalty/members',                              [$loyaltyHandler, 'accounts'],       null, null, CorePermissions::LOYALTY_READ);
$router->register('GET',   '/api/loyalty/members/{id:\d+}',                     [$loyaltyHandler, 'account'],        null, null, CorePermissions::LOYALTY_READ);
$router->register('GET',   '/api/loyalty/members/{id:\d+}/entries',             [$loyaltyHandler, 'entries'],        null, null, CorePermissions::LOYALTY_READ);
$router->register('POST',  '/api/loyalty/members/{id:\d+}/adjust',              [$loyaltyHandler, 'adjust'],         null, null, CorePermissions::LOYALTY_MANAGE);
$router->register('GET',   '/api/loyalty/contacts/{id:\d+}',                    [$loyaltyHandler, 'contact'],        null, null, CorePermissions::LOYALTY_READ);
$router->register('POST',  '/api/loyalty/earn',                                 [$loyaltyHandler, 'earn'],           null, null, CorePermissions::LOYALTY_WRITE);
$router->register('POST',  '/api/loyalty/redeem',                               [$loyaltyHandler, 'redeem'],         null, null, CorePermissions::LOYALTY_WRITE);
$router->register('POST',  '/api/loyalty/entries/{id:\d+}/reverse',             [$loyaltyHandler, 'reverse'],        null, null, CorePermissions::LOYALTY_WRITE);
// WHIT-1551: customer referrals. A friend qualifies on their first paid invoice;
// a credit or a bounced payment takes the perks back. A listener never stops
// the payment: whatever goes wrong here is only logged.
$referrals = new \Whity\Core\Loyalty\Referrals\Referrals(
    $inventoryDb,
    new \Whity\Core\Loyalty\Referrals\ReferralSettings($inventoryDb, $loyaltyPrograms, $inventoryItems->currencyFor(...)),
    $loyaltyAccounts,
    $issuedCoupons,
    $loyaltyZone,
    static function (int $tenantId, array $payload) use ($hookManager): void {
        $hookManager->dispatch(\Whity\Sdk\Hooks\Events::REFERRAL_QUALIFIED, $payload);
        try {
            $hookManager->dispatchAsync(\Whity\Sdk\Hooks\Events::REFERRAL_QUALIFIED_ASYNC, $payload);
        } catch (\Throwable $e) {
            error_log('[referrals] referral.qualified.async could not be queued: ' . $e->getMessage());
        }
    },
);
\Whity\register_service(\Whity\Core\Loyalty\Referrals\Referrals::class, $referrals); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Loyalty\Referrals::class, new \Whity\Core\Loyalty\Referrals\HostReferrals($referrals)); // @phpstan-ignore-line
$referralListener = static fn (string $what, \Closure $work): \Closure => static function (array $data) use ($what, $work): void {
    try {
        if (is_int($data['tenant_id'] ?? null)) {
            $work((int) $data['tenant_id'], $data);
        }
    } catch (\Throwable $e) {
        error_log('[referrals] ' . $what . ' could not be handled: ' . $e->getMessage());
    }
};
$hookManager->listen(\Whity\Sdk\Hooks\Events::ACCOUNTING_INVOICE_PAID, $referralListener('a paid invoice', static function (int $tenantId, array $data) use ($referrals): void {
    $referrals->invoicePaid($tenantId, $data);
}));
$hookManager->listen(\Whity\Sdk\Hooks\Events::ACCOUNTING_INVOICE_CREDITED, $referralListener('a credited invoice', static function (int $tenantId, array $data) use ($referrals): void {
    if (is_int($data['invoice_id'] ?? null)) {
        $referrals->invoiceCredited($tenantId, $data['invoice_id']);
    }
}));
$hookManager->listen(\Whity\Sdk\Hooks\Events::ACCOUNTING_CHEQUE_BOUNCED, $referralListener('a bounced cheque', static function (int $tenantId, array $data) use ($referrals): void {
    foreach (is_array($data['reopened_invoice_ids'] ?? null) ? $data['reopened_invoice_ids'] : [] as $invoiceId) {
        if (is_int($invoiceId)) {
            $referrals->invoiceUnpaid($tenantId, $invoiceId);
        }
    }
}));
$reportSourceRegistry->registerCoreSource(\Whity\Core\Loyalty\Referrals\ReferralsReportSource::KEY, new \Whity\Core\Loyalty\Referrals\ReferralsReportSource($referrals, $serverLabels, $loyaltyZone));
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Loyalty\Referrals\ReferralsInboxSource::KEY,
    new \Whity\Core\Loyalty\Referrals\ReferralsInboxSource(
        $referrals,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
$referralsHandler = new \Whity\Api\ReferralsApiHandler(
    $referrals,
    new DatabaseSharedStore($db->getPdo()),
    $loyaltyZone,
    static fn (int $tenantId): ?string => (new \Whity\Core\Branding\TenantHostRepository($db->getPdo()))->findSlugById($tenantId),
    $auditLogger,
);
$router->register('GET',   '/api/loyalty/referrals/settings',                   [$referralsHandler, 'settings'],       null, null, CorePermissions::LOYALTY_REFERRALS_VIEW);
$router->register('PATCH', '/api/loyalty/referrals/settings',                   [$referralsHandler, 'updateSettings'], null, null, CorePermissions::LOYALTY_REFERRALS_MANAGE);
$router->register('GET',   '/api/loyalty/referrals',                            [$referralsHandler, 'list'],           null, null, CorePermissions::LOYALTY_REFERRALS_VIEW);
$router->register('GET',   '/api/loyalty/referrals/summary',                    [$referralsHandler, 'summary'],        null, null, CorePermissions::LOYALTY_REFERRALS_VIEW);
$router->register('GET',   '/api/loyalty/referrals/{id:\d+}',                   [$referralsHandler, 'show'],           null, null, CorePermissions::LOYALTY_REFERRALS_VIEW);
$router->register('POST',  '/api/loyalty/referrals/{id:\d+}/approve',           [$referralsHandler, 'approve'],        null, null, CorePermissions::LOYALTY_REFERRALS_MANAGE);
$router->register('POST',  '/api/loyalty/referrals/{id:\d+}/reject',            [$referralsHandler, 'reject'],         null, null, CorePermissions::LOYALTY_REFERRALS_MANAGE);
$router->register('GET',   '/api/loyalty/referrals/contacts/{id:\d+}/code',     [$referralsHandler, 'code'],           null, null, CorePermissions::LOYALTY_REFERRALS_VIEW);
$router->register('POST',  '/api/loyalty/referrals/attach',                     [$referralsHandler, 'attach'],         null, null, CorePermissions::LOYALTY_WRITE);
// WHIT-1466: the time log (design section 44 §6): codes, entries, the timer.
$timeLog = new \Whity\Core\TimeLog\TimeLog($inventoryDb, $hookManager, null, static function (int $tenantId) use ($settingsService): \DateTimeZone {
    try {
        return new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
    } catch (\Throwable) {
        return new \DateTimeZone('UTC');
    }
});
\Whity\register_service(\Whity\Core\TimeLog\TimeLog::class, $timeLog); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Time\TimeEntries::class, new \Whity\Core\TimeLog\Host\HostTimeEntries( // @phpstan-ignore-line
    $timeLog,
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
));
$timeLogHandler = new \Whity\Api\TimeLogApiHandler($timeLog, $roleChecker);
$router->register('GET',    '/api/time/codes',                  [$timeLogHandler, 'codes'],       null, null, CorePermissions::TIME_LOG);
$router->register('POST',   '/api/time/codes',                  [$timeLogHandler, 'createCode'],  null, null, CorePermissions::SETTINGS_WRITE);
$router->register('PATCH',  '/api/time/codes/{id:\d+}',         [$timeLogHandler, 'updateCode'],  null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/time/task-code',              [$timeLogHandler, 'taskCode'],    null, null, CorePermissions::TIME_LOG);
$router->register('GET',    '/api/time/entries',                [$timeLogHandler, 'entries'],     null, null, CorePermissions::TIME_LOG);
$router->register('POST',   '/api/time/entries',                [$timeLogHandler, 'createEntry'], null, null, CorePermissions::TIME_LOG);
$router->register('GET',    '/api/time/entries/{id:\d+}',       [$timeLogHandler, 'entry'],       null, null, CorePermissions::TIME_LOG);
$router->register('PATCH',  '/api/time/entries/{id:\d+}',       [$timeLogHandler, 'updateEntry'], null, null, CorePermissions::TIME_LOG);
$router->register('DELETE', '/api/time/entries/{id:\d+}',       [$timeLogHandler, 'deleteEntry'], null, null, CorePermissions::TIME_LOG);
$router->register('GET',    '/api/time/timer',                  [$timeLogHandler, 'timer'],       null, null, CorePermissions::TIME_LOG);
$router->register('POST',   '/api/time/timer/start',            [$timeLogHandler, 'startTimer'],  null, null, CorePermissions::TIME_LOG);
$router->register('POST',   '/api/time/timer/stop',             [$timeLogHandler, 'stopTimer'],   null, null, CorePermissions::TIME_LOG);
$router->register('GET',    '/api/time/summary',                [$timeLogHandler, 'summary'],     null, null, CorePermissions::TIME_LOG);
// WHIT-1472: the proposal option catalog and the provider price book (design section 44 §4, §9).
$proposalCatalog = new \Whity\Core\Proposals\Catalog($inventoryDb, $inventoryItems->currencyFor(...), $hookManager);
$proposalPriceBook = new \Whity\Core\Proposals\PriceBook($inventoryDb, $hookManager);
\Whity\register_service(\Whity\Core\Proposals\Catalog::class, $proposalCatalog); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Proposals\PriceBook::class, $proposalPriceBook); // @phpstan-ignore-line
$proposalsCatalogHost = new \Whity\Core\Proposals\Host\HostProposalsCatalog($proposalCatalog, $proposalPriceBook);
\Whity\register_service(\Whity\Sdk\Proposals\Catalog::class, $proposalsCatalogHost); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Proposals\PriceBook::class, $proposalsCatalogHost); // @phpstan-ignore-line
$proposalsCatalogHandler = new \Whity\Api\ProposalsCatalogApiHandler($proposalCatalog, $proposalPriceBook);
$router->register('GET',    '/api/proposals/catalogs',                         [$proposalsCatalogHandler, 'catalogs'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/catalogs',                         [$proposalsCatalogHandler, 'createCatalog'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/catalogs/{id:\d+}',                [$proposalsCatalogHandler, 'catalogShow'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('PATCH',  '/api/proposals/catalogs/{id:\d+}',                [$proposalsCatalogHandler, 'updateCatalog'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/groups',         [$proposalsCatalogHandler, 'createGroup'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('PATCH',  '/api/proposals/groups/{id:\d+}',                  [$proposalsCatalogHandler, 'updateGroup'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/options',        [$proposalsCatalogHandler, 'createOption'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/options/{id:\d+}',                 [$proposalsCatalogHandler, 'option'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('PATCH',  '/api/proposals/options/{id:\d+}',                 [$proposalsCatalogHandler, 'updateOption'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('PATCH',  '/api/proposals/options/{id:\d+}/draft',           [$proposalsCatalogHandler, 'saveDraft'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('DELETE', '/api/proposals/options/{id:\d+}/draft',           [$proposalsCatalogHandler, 'discardDraft'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/options/{id:\d+}/publish',         [$proposalsCatalogHandler, 'publish'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/versions/{id:\d+}',                [$proposalsCatalogHandler, 'version'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/templates',      [$proposalsCatalogHandler, 'createTemplate'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('PATCH',  '/api/proposals/templates/{id:\d+}',               [$proposalsCatalogHandler, 'updateTemplate'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/price-book',                       [$proposalsCatalogHandler, 'priceBook'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/price-book',                       [$proposalsCatalogHandler, 'createPrice'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/price-book/{id:\d+}',              [$proposalsCatalogHandler, 'price'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('PATCH',  '/api/proposals/price-book/{id:\d+}',              [$proposalsCatalogHandler, 'updatePrice'], null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/price-book/{id:\d+}/checks',       [$proposalsCatalogHandler, 'priceChecks'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/publish',            [$proposalsCatalogHandler, 'publishReady'], null, null, CorePermissions::PROPOSALS_CATALOG);
// WHIT-1475: options from a spreadsheet, on the import engine (design section 44 §4.2).
$proposalImportHandler = new \Whity\Api\ProposalImportApiHandler(new \Whity\Core\Proposals\OptionImports($inventoryDb, $proposalCatalog), $skippedRowWords);
$router->register('GET',    '/api/proposals/imports/options',                        [$proposalImportHandler, 'list'],       null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/imports/options',                        [$proposalImportHandler, 'upload'],     null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/imports/options/{id:\d+}',               [$proposalImportHandler, 'show'],       null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/imports/options/{id:\d+}/check',         [$proposalImportHandler, 'check'],      null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/imports/options/{id:\d+}/run',           [$proposalImportHandler, 'runImport'],  null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('POST',   '/api/proposals/imports/options/{id:\d+}/undo',          [$proposalImportHandler, 'undo'],       null, null, CorePermissions::PROPOSALS_CATALOG);
$router->register('GET',    '/api/proposals/imports/options/{id:\d+}/skipped.csv',   [$proposalImportHandler, 'skippedCsv'], null, null, CorePermissions::PROPOSALS_CATALOG);
\Whity\register_service(\Whity\Sdk\Inventory\Items::class, new \Whity\Core\Inventory\Host\HostItems($inventoryItems, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Locations::class, new \Whity\Core\Inventory\Host\HostLocations($inventoryLocations, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Stock::class, new \Whity\Core\Inventory\Host\HostStock($inventoryLedger, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Units::class, new \Whity\Core\Inventory\Host\HostUnits($inventoryUnits, $inventoryItems, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Operations::class, new \Whity\Core\Inventory\Host\HostOperations($inventoryOperations, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Orders::class, new \Whity\Core\Inventory\Host\HostOrders($inventoryPurchases, $inventoryGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Inventory\Lots::class, new \Whity\Core\Inventory\Host\HostLots($inventoryLots, $inventoryGuard)); // @phpstan-ignore-line
$inventoryHandler = new \Whity\Api\InventoryApiHandler(
    $inventoryUnits,
    $inventoryItems,
    $inventoryLocations,
    $inventoryLedger,
    $roleChecker,
    $inventoryOperations,
    $inventoryReasons,
    $inventoryReorder,
    $settingsService,
    $inventoryPurchases,
    $inventorySuppliers,
    $branchedPlaces,
);
// WHIT-1322: items and opening stock from a spreadsheet, on the import engine
// contacts use (import_jobs; design section 34 §6). Opening stock also needs
// stock:adjust, checked in the handler.
$inventoryImportHandler = new \Whity\Api\InventoryImportApiHandler(
    new \Whity\Core\Inventory\Import\InventoryImports($inventoryDb, $inventoryWorkspace, $inventoryItems, $inventoryLedger, $inventoryItems->currencyFor(...), $inventorySuppliers, $inventoryOperations, $workspaceClock),
    $roleChecker,
    $branchAccess,
    $skippedRowWords,
);
$router->register('GET',    '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}',                         [$inventoryImportHandler, 'list'],       null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}',                         [$inventoryImportHandler, 'upload'],     null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}/{id:\d+}',                [$inventoryImportHandler, 'show'],       null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}/{id:\d+}/check',          [$inventoryImportHandler, 'check'],      null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}/{id:\d+}/run',            [$inventoryImportHandler, 'runImport'],  null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}/{id:\d+}/undo',           [$inventoryImportHandler, 'undo'],       null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/imports/{kind:items|opening_stock|supplier_prices}/{id:\d+}/skipped.csv',    [$inventoryImportHandler, 'skippedCsv'], null, null, CorePermissions::INVENTORY_WRITE);
// WHIT-1326: every kind the shared import screen offers (design section 34 §6.5).
\Whity\Core\Import\CoreImportKinds::register($importKinds, $inventoryLocations, $contactRepository, $proposalCatalog);
$router->register('GET',    '/api/imports/kinds',                                [new \Whity\Api\ImportKindsApiHandler($importKinds, $roleChecker), 'list']);
$router->register('GET',    '/api/inventory/units',                            [$inventoryHandler, 'listUnits'],      null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/units',                              [$inventoryHandler, 'createUnit'],     null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/categories',                         [$inventoryHandler, 'listCategories'], null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/categories',                         [$inventoryHandler, 'createCategory'], null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/tax-rates',                          [$inventoryHandler, 'taxRates'],       null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/items',                              [$inventoryHandler, 'listItems'],      null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/items',                              [$inventoryHandler, 'createItem'],     null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/items/lookup',                       [$inventoryHandler, 'lookupItem'],     null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/items/{id:\d+}',                     [$inventoryHandler, 'showItem'],       null, null, CorePermissions::INVENTORY_READ);
$router->register('PATCH',  '/api/inventory/items/{id:\d+}',                     [$inventoryHandler, 'updateItem'],     null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/items/{id:\d+}/archive',             [$inventoryHandler, 'archiveItem'],    null, null, CorePermissions::INVENTORY_WRITE);
$router->register('POST',   '/api/inventory/items/{id:\d+}/restore',             [$inventoryHandler, 'restoreItem'],    null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/locations',                          [$inventoryHandler, 'listLocations'],  null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/branches',                           [$inventoryHandler, 'branches'],       null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/locations',                          [$inventoryHandler, 'createLocation'], null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/locations/{id:\d+}',                 [$inventoryHandler, 'showLocation'],   null, null, CorePermissions::INVENTORY_READ);
$router->register('PATCH',  '/api/inventory/locations/{id:\d+}',                 [$inventoryHandler, 'updateLocation'], null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/stock',                              [$inventoryHandler, 'levels'],         null, null, CorePermissions::INVENTORY_READ);
// WHIT-1235: batches and serial numbers, and what is expiring.
$inventoryLotHandler = new \Whity\Api\InventoryLotApiHandler($inventoryLots, $branchedPlaces);
$router->register('GET',    '/api/inventory/lots',                               [$inventoryLotHandler, 'list'],     null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/lots/expiring',                      [$inventoryLotHandler, 'expiring'], null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/lots/{id:\d+}',                      [$inventoryLotHandler, 'show'],     null, null, CorePermissions::INVENTORY_READ);
$router->register('PATCH',  '/api/inventory/lots/{id:\d+}',                      [$inventoryLotHandler, 'update'],   null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/stock/moves',                        [$inventoryHandler, 'moves'],          null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/stock/adjustments',                  [$inventoryHandler, 'adjust'],         null, null, CorePermissions::STOCK_ADJUST);
$router->register('POST',   '/api/inventory/stock/batches/{key:[a-f0-9]+}/undo', [$inventoryHandler, 'undo'],         null, null, CorePermissions::STOCK_ADJUST);
$router->register('GET',    '/api/inventory/operations',                         [$inventoryHandler, 'listOperations'],   null, null, CorePermissions::INVENTORY_READ);
$router->register('GET',    '/api/inventory/operations/{id:\d+}',                [$inventoryHandler, 'showOperation'],    null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/adjustments',                        [$inventoryHandler, 'createAdjustment'], null, null, CorePermissions::STOCK_ADJUST);
$router->register('POST',   '/api/inventory/adjustments/{id:\d+}/submit',        [$inventoryHandler, 'submitAdjustment'], null, null, CorePermissions::STOCK_ADJUST);
$router->register('POST',   '/api/inventory/adjustments/{id:\d+}/cancel',        [$inventoryHandler, 'cancelAdjustment'], null, null, CorePermissions::STOCK_ADJUST);
$router->register('POST',   '/api/inventory/counts',                             [$inventoryHandler, 'startCount'],       null, null, CorePermissions::STOCK_COUNT);
$router->register('PUT',    '/api/inventory/counts/{id:\d+}/lines',              [$inventoryHandler, 'recordCount'],      null, null, CorePermissions::STOCK_COUNT);
$router->register('POST',   '/api/inventory/counts/{id:\d+}/finish',             [$inventoryHandler, 'finishCount'],      null, null, CorePermissions::STOCK_COUNT);
$router->register('POST',   '/api/inventory/counts/{id:\d+}/cancel',             [$inventoryHandler, 'cancelCount'],      null, null, CorePermissions::STOCK_COUNT);
$router->register('POST',   '/api/inventory/transfers',                          [$inventoryHandler, 'createTransfer'],   null, null, CorePermissions::STOCK_TRANSFER);
$router->register('POST',   '/api/inventory/transfers/{id:\d+}/send',            [$inventoryHandler, 'sendTransfer'],     null, null, CorePermissions::STOCK_TRANSFER);
$router->register('POST',   '/api/inventory/transfers/{id:\d+}/receive',         [$inventoryHandler, 'receiveTransfer'],  null, null, CorePermissions::STOCK_TRANSFER);
$router->register('POST',   '/api/inventory/transfers/{id:\d+}/cancel',          [$inventoryHandler, 'cancelTransfer'],   null, null, CorePermissions::STOCK_TRANSFER);
$router->register('GET',    '/api/inventory/reasons',                            [$inventoryHandler, 'listReasons'],      null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/reasons',                            [$inventoryHandler, 'createReason'],     null, null, CorePermissions::INVENTORY_SETTINGS);
$router->register('PATCH',  '/api/inventory/reasons/{id:\d+}',                   [$inventoryHandler, 'updateReason'],     null, null, CorePermissions::INVENTORY_SETTINGS);
$router->register('GET',    '/api/inventory/reorder-rules',                      [$inventoryHandler, 'listReorderRules'], null, null, CorePermissions::INVENTORY_READ);
$router->register('PUT',    '/api/inventory/reorder-rules',                      [$inventoryHandler, 'setReorderRule'],   null, null, CorePermissions::INVENTORY_WRITE);
$router->register('DELETE', '/api/inventory/reorder-rules/{id:\d+}',             [$inventoryHandler, 'deleteReorderRule'], null, null, CorePermissions::INVENTORY_WRITE);
$router->register('GET',    '/api/inventory/settings',                           [$inventoryHandler, 'showSettings'],     null, null, CorePermissions::INVENTORY_READ);
$router->register('PATCH',  '/api/inventory/settings',                           [$inventoryHandler, 'updateSettings'],   null, null, CorePermissions::INVENTORY_SETTINGS);
// IV.20 (WHIT-1234): purchase orders, goods received notes and label sheets print through the document themes.
$inventoryPrintHandler = new \Whity\Api\InventoryPrintApiHandler(
    new \Whity\Core\Inventory\Print\InventoryDocuments(
        $db->getPdo(),
        $documentSourceRepository,
        new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
        static fn (): \Whity\Core\Document\Issuing\TemplateIssuing => \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
        static function (int $tenantId, int $documentId) use ($documentArtifactRepository, $documentArtifactStore): ?array {
            $artifact = $documentArtifactRepository->findLatestForDocument($documentId, $tenantId);

            return $artifact !== null
                ? ['bytes' => $documentArtifactStore->get((string) $artifact['storage_key']), 'content_type' => (string) $artifact['content_type']]
                : null;
        },
    ),
    $roleChecker,
    $branchedPlaces,
);
$router->register('GET',    '/api/inventory/print-templates',                    [$inventoryPrintHandler, 'templates'],          null, null, CorePermissions::INVENTORY_READ);
$router->register('POST',   '/api/inventory/purchase-orders/{id:\d+}/print',     [$inventoryPrintHandler, 'printPurchaseOrder'], null, null, CorePermissions::PURCHASES_READ);
$router->register('POST',   '/api/inventory/receipts/{id:\d+}/print',            [$inventoryPrintHandler, 'printReceipt'],       null, null, CorePermissions::PURCHASES_READ);
$router->register('GET',    '/api/inventory/purchase-orders',                    [$inventoryHandler, 'listPurchaseOrders'],     null, null, CorePermissions::PURCHASES_READ);
$router->register('POST',   '/api/inventory/purchase-orders',                    [$inventoryHandler, 'createPurchaseOrder'],    null, null, CorePermissions::PURCHASES_WRITE);
$router->register('GET',    '/api/inventory/purchase-orders/{id:\d+}',           [$inventoryHandler, 'showPurchaseOrder'],      null, null, CorePermissions::PURCHASES_READ);
$router->register('PATCH',  '/api/inventory/purchase-orders/{id:\d+}',           [$inventoryHandler, 'updatePurchaseOrder'],    null, null, CorePermissions::PURCHASES_WRITE);
$router->register('POST',   '/api/inventory/purchase-orders/{id:\d+}/submit',    [$inventoryHandler, 'submitPurchaseOrder'],    null, null, CorePermissions::PURCHASES_WRITE);
$router->register('POST',   '/api/inventory/purchase-orders/{id:\d+}/cancel',    [$inventoryHandler, 'cancelPurchaseOrder'],    null, null, CorePermissions::PURCHASES_WRITE);
$router->register('POST',   '/api/inventory/purchase-orders/{id:\d+}/receive',   [$inventoryHandler, 'receivePurchaseOrder'],   null, null, CorePermissions::PURCHASES_WRITE);
$router->register('POST',   '/api/inventory/purchase-orders/{id:\d+}/lines/{line:\d+}/close', [$inventoryHandler, 'closePurchaseOrderLine'], null, null, CorePermissions::PURCHASES_WRITE);
$router->register('GET',    '/api/inventory/supplier-items',                     [$inventoryHandler, 'listSupplierItems'],      null, null, CorePermissions::PURCHASES_READ);
$router->register('PUT',    '/api/inventory/supplier-items',                     [$inventoryHandler, 'setSupplierItem'],        null, null, CorePermissions::INVENTORY_WRITE);
$router->register('DELETE', '/api/inventory/supplier-items/{id:\d+}',            [$inventoryHandler, 'deleteSupplierItem'],     null, null, CorePermissions::INVENTORY_WRITE);

// WHIT-1318: accounting, phase A1. The books, the chart of accounts, the
// append-only double-entry ledger with its hash chain, months, manual entries
// and the trial balance (design section 32). The books are set up on first use.
$accountingDb = new \Whity\Core\Accounting\AccountingDb($db->getPdo());
$accountingWorkspace = new \Whity\Core\Accounting\AccountingWorkspace(
    $accountingDb,
    static fn (int $tenantId): string => (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? 'USD'),
);
$accountingPeriods = new \Whity\Core\Accounting\Periods($accountingDb, $accountingWorkspace, $hookManager);
$accountingLedger = new \Whity\Core\Accounting\Ledger($accountingDb, $accountingWorkspace, $accountingPeriods, new \Whity\Database\SequenceCounters($db->getPdo()), $hookManager);
$accountingChart = new \Whity\Core\Accounting\ChartOfAccounts($accountingDb, $accountingWorkspace);
$accountingManual = new \Whity\Core\Accounting\ManualEntries($accountingDb, $accountingWorkspace, $accountingLedger);
$accountingReports = new \Whity\Core\Accounting\AccountingReports($accountingDb, $accountingWorkspace, $accountingPeriods);
$accountingGuard = new \Whity\Core\Accounting\Host\HostAccountingGuard(
    $accountingDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    branches: $branchAccess,
);
\Whity\register_service(\Whity\Sdk\Accounting\Accounts::class, new \Whity\Core\Accounting\Host\HostAccounts($accountingChart, $accountingGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Accounting\Ledger::class, new \Whity\Core\Accounting\Host\HostLedger($accountingLedger, $accountingGuard)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Accounting\Periods::class, new \Whity\Core\Accounting\Host\HostPeriods($accountingPeriods, $accountingWorkspace, $accountingGuard)); // @phpstan-ignore-line
// WHIT-1318 A5: profit and loss, the balance sheet, cash flow and the Overview.
$accountingFinancial = new \Whity\Core\Accounting\FinancialReports(
    $accountingDb,
    $accountingWorkspace,
    $accountingPeriods,
    new \Whity\Core\Accounting\Receivables($accountingDb, $accountingWorkspace),
);
\Whity\register_service(\Whity\Sdk\Accounting\Reports::class, new \Whity\Core\Accounting\Host\HostReports($accountingReports, $accountingGuard, $accountingFinancial)); // @phpstan-ignore-line
$accountingHandler = new \Whity\Api\AccountingApiHandler($accountingWorkspace, $accountingChart, $accountingLedger, $accountingManual, $accountingPeriods, $accountingReports, $branchAccess);
$router->register('GET',    '/api/accounting/books',                              [$accountingHandler, 'showBooks'],         null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/accounts',                           [$accountingHandler, 'listAccounts'],      null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/accounts',                           [$accountingHandler, 'createAccount'],     null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('GET',    '/api/accounting/accounts/{id:\d+}',                  [$accountingHandler, 'showAccount'],       null, null, CorePermissions::ACCOUNTING_READ);
$router->register('PATCH',  '/api/accounting/accounts/{id:\d+}',                  [$accountingHandler, 'updateAccount'],     null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('POST',   '/api/accounting/accounts/{id:\d+}/archive',          [$accountingHandler, 'archiveAccount'],    null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('POST',   '/api/accounting/accounts/{id:\d+}/restore',          [$accountingHandler, 'restoreAccount'],    null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('GET',    '/api/accounting/accounts/{id:\d+}/statement',        [$accountingHandler, 'accountStatement'],  null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/journals',                           [$accountingHandler, 'listJournals'],      null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/entries',                            [$accountingHandler, 'listEntries'],       null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/entries/{id:\d+}',                   [$accountingHandler, 'showEntry'],         null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/entries/{id:\d+}/reverse',           [$accountingHandler, 'reverseEntry'],      null, null, CorePermissions::ACCOUNTING_POST);
$router->register('GET',    '/api/accounting/manual-entries',                     [$accountingHandler, 'listManualEntries'], null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/manual-entries',                     [$accountingHandler, 'createManualEntry'], null, null, CorePermissions::ACCOUNTING_POST);
$router->register('GET',    '/api/accounting/manual-entries/{id:\d+}',            [$accountingHandler, 'showManualEntry'],   null, null, CorePermissions::ACCOUNTING_READ);
$router->register('PATCH',  '/api/accounting/manual-entries/{id:\d+}',            [$accountingHandler, 'updateManualEntry'], null, null, CorePermissions::ACCOUNTING_POST);
$router->register('POST',   '/api/accounting/manual-entries/{id:\d+}/post',       [$accountingHandler, 'postManualEntry'],   null, null, CorePermissions::ACCOUNTING_POST);
$router->register('POST',   '/api/accounting/manual-entries/{id:\d+}/cancel',     [$accountingHandler, 'cancelManualEntry'], null, null, CorePermissions::ACCOUNTING_POST);
$router->register('GET',    '/api/accounting/periods',                            [$accountingHandler, 'listPeriods'],       null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/periods/{id:\d+}/reopen',            [$accountingHandler, 'reopenPeriod'],      null, null, CorePermissions::ACCOUNTING_CLOSE);
$router->register('GET',    '/api/accounting/reports/trial-balance',              [$accountingHandler, 'trialBalance'],      null, null, CorePermissions::ACCOUNTING_READ);
// WHIT-1318 A2a: tax codes, sales invoices and credit notes. Issuing posts to
// the books; the workspace's invoice route (accounting.invoice) approves first
// when one is chosen. A WorkspaceEInvoicing connector bound to the container
// (JoFotara, a paid integration plugin) reports issued invoices after commit.
$accountingTaxes = new \Whity\Core\Accounting\Taxes($accountingDb, $accountingWorkspace);
// WHIT-1479: proposals to customers, priced from the catalog and sent as one quote per phase (design section 44 §5, §10).
// Here because the sales tax comes from the workspace's tax pack.
$proposalRates = new \Whity\Core\Proposals\Rates($inventoryDb, $hookManager);
$proposals = new \Whity\Core\Proposals\Proposals(
    $inventoryDb,
    $proposalCatalog,
    $proposalPriceBook,
    $proposalRates,
    $salesQuotes,
    $crmDeals,
    new \Whity\Database\SequenceCounters($db->getPdo()),
    static fn (int $tenantId, string $category, string $date): int => (int) ($accountingTaxes->codeFor($tenantId, $category, 'output', $date)['rate_bp'] ?? 0),
    $hookManager,
    taxChoices: $accountingTaxes->saleChoices(...),
);
\Whity\register_service(\Whity\Core\Proposals\Rates::class, $proposalRates); // @phpstan-ignore-line
\Whity\register_service(\Whity\Core\Proposals\Proposals::class, $proposals); // @phpstan-ignore-line
foreach ([\Whity\Sdk\Hooks\Events::SALES_QUOTE_ACCEPTED, \Whity\Sdk\Hooks\Events::SALES_QUOTE_DECLINED, \Whity\Sdk\Hooks\Events::SALES_QUOTE_CANCELLED, \Whity\Sdk\Hooks\Events::SALES_QUOTE_EXPIRED] as $quoteEvent) {
    $hookManager->listen($quoteEvent, static function (array $data) use ($proposals): array {
        $proposals->quoteChanged((int) $data['tenant_id'], (int) $data['quote_id']);

        return $data;
    });
}
// WHIT-1480: the paper, the email and the customer's answers (design section 44 §10).
$proposalActingAs = static fn (int $tenantId, int $profileId): \Whity\Core\Document\Issuing\ActingAs => new \Whity\Core\Document\Issuing\ActingAs(
    $tenantId, $profileId, static fn (string $permission): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
);
$proposalDocuments = new \Whity\Core\Proposals\Print\ProposalDocuments(
    $proposals,
    new \Whity\Core\Document\Issuing\StarterTemplates($db->getPdo(), $documentSourceRepository, new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo())),
    static fn (): \Whity\Core\Document\Issuing\TemplateIssuing => \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
    static function (int $tenantId, int $documentId) use ($documentArtifactRepository): ?array {
        $artifact = $documentArtifactRepository->findLatestForDocument($documentId, $tenantId);

        return $artifact === null ? null : ['storage_key' => (string) $artifact['storage_key'], 'content_type' => (string) $artifact['content_type'], 'sha256' => (string) $artifact['checksum_sha256']];
    },
    static fn (string $key): string => $documentArtifactStore->get($key),
);
$proposalDelivery = new \Whity\Core\Proposals\ProposalDelivery($proposals, $frontendUrls->base(), $proposalDocuments, new \Whity\Core\Sales\TradingEmails($brandedEmailSender, $settingsService), $proposalActingAs);
$proposalAnswers = new \Whity\Core\Proposals\ProposalAnswers($proposals, $inventoryDb, hash('sha256', 'whity.proposal.ip|' . $jwtSecret), $instanceSealKeys, $proposalDocuments, $storageDriver, country: new \Whity\Core\i18n\WorkspaceCountry($settingsService));
\Whity\register_service(\Whity\Sdk\Proposals\Proposals::class, new \Whity\Core\Proposals\Host\HostProposals( // @phpstan-ignore-line
    $proposals,
    $inventoryDb,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    $dealViewer,
    $proposalDelivery,
));
// WHIT-1488: a template's questions, sent to a customer by link (design section 44 §12 P6).
$proposalSetups = new \Whity\Core\Proposals\SetupLinks($inventoryDb, $proposalCatalog, $proposals, $hookManager);
$proposalSetupsHandler = new \Whity\Api\ProposalSetupsApiHandler($proposalSetups, $proposalDelivery, $dealViewer);
$router->register('GET',    '/api/proposals/setups',                                      [$proposalSetupsHandler, 'list'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/setups',                                      [$proposalSetupsHandler, 'create'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/setups/{id:\d+}/link',                        [$proposalSetupsHandler, 'link'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/setups/{id:\d+}/withdraw',                    [$proposalSetupsHandler, 'withdraw'], null, null, CorePermissions::PROPOSALS_WRITE);
$proposalsHandler = new \Whity\Api\ProposalsApiHandler($proposals, $proposalRates, $dealViewer, $proposalDelivery, $proposalAnswers, $proposalDocuments, $proposalActingAs);
// WHIT-1484: the rate worked out from the books and the time log, and estimates that learn from finished work (design section 44 §7, §8).
// The rate is made from the whole company's costs, so reading its working takes the whole company's books.
$proposalMay = static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
    && ($permission !== CorePermissions::ACCOUNTING_READ || $branchAccess->seesAll($tenantId, $profileId, $permission));
$proposalCalibration = new \Whity\Core\Proposals\Calibration($inventoryDb, $proposalCatalog, $timeLog);
\Whity\register_service(\Whity\Sdk\Proposals\Calibration::class, new \Whity\Core\Proposals\Host\HostCalibration($proposalCalibration)); // @phpstan-ignore-line
$proposalRatesHandler = new \Whity\Api\ProposalRatesApiHandler($proposalRates, new \Whity\Core\Proposals\RateWorking($inventoryDb, static fn (int $tenantId, string $from, string $to): array => $accountingFinancial->profitAndLoss($tenantId, $from, $to, \Whity\Core\Branch\BranchScope::whole())), $proposalCalibration, $proposalMay);
$inboxSourceRegistry->registerCoreSource(\Whity\Core\Proposals\ProposalsInboxSource::KEY, new \Whity\Core\Proposals\ProposalsInboxSource($inventoryDb, $proposalCalibration, $proposalMay));
foreach ([new \Whity\Core\TimeLog\TimeEntriesReportSource($inventoryDb, $serverLabels), new \Whity\Core\Proposals\ProposalsReportSource($inventoryDb, $serverLabels), new \Whity\Core\Proposals\ProposalHoursReportSource($inventoryDb, $serverLabels)] as $proposalReport) {
    $reportSourceRegistry->registerCoreSource($proposalReport->key(), $proposalReport);
}
$router->register('GET',    '/api/proposals/catalogs/{id:\d+}/rate/working',              [$proposalRatesHandler, 'working'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/rate/working',              [$proposalRatesHandler, 'approveWorking'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('PATCH',  '/api/proposals/catalogs/{id:\d+}/rate/setup',                [$proposalRatesHandler, 'saveSetup'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('GET',    '/api/proposals/rates/{id:\d+}/working',                      [$proposalRatesHandler, 'rateWorking'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('POST',   '/api/proposals/rates/{id:\d+}/approve',                      [$proposalRatesHandler, 'approveProposed'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('POST',   '/api/proposals/rates/{id:\d+}/dismiss',                      [$proposalRatesHandler, 'dismissProposed'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('GET',    '/api/proposals/calibration',                                 [$proposalRatesHandler, 'calibration'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/calibration/{id:\d+}/accept',                 [$proposalRatesHandler, 'acceptHours'], null, null, CorePermissions::PROPOSALS_RATES);
$router->register('POST',   '/api/proposals/calibration/{id:\d+}/dismiss',                [$proposalRatesHandler, 'dismissHours'], null, null, CorePermissions::PROPOSALS_RATES);
$publicProposalsHandler = new \Whity\Api\PublicProposalsApiHandler(
    $proposalAnswers,
    new DatabaseSharedStore($db->getPdo()),
    $brandingService,
    static fn (int $tenantId): string => (new \Whity\Core\Branding\TenantHostRepository($db->getPdo()))->findNameById($tenantId) ?? '',
    $proposalSetups,
);
$router->register('GET',    '/api/public/proposal-questions/{token:[a-f0-9]{64}}',                    [$publicProposalsHandler, 'questions'], null);
$router->register('POST',   '/api/public/proposal-questions/{token:[a-f0-9]{64}}',                    [$publicProposalsHandler, 'answerQuestions'], null);
$router->register('GET',    '/api/public/proposals/{token:[a-f0-9]{64}}',                             [$publicProposalsHandler, 'show'],    null);
$router->register('GET',    '/api/public/proposals/{token:[a-f0-9]{64}}/pdf',                         [$publicProposalsHandler, 'pdf'],     null);
$router->register('POST',   '/api/public/proposals/{token:[a-f0-9]{64}}/phases/{phaseId:\d+}/accept',  [$publicProposalsHandler, 'accept'],  null);
$router->register('POST',   '/api/public/proposals/{token:[a-f0-9]{64}}/phases/{phaseId:\d+}/decline', [$publicProposalsHandler, 'decline'], null);
$router->register('GET',    '/api/public/proposal-scopes/{token:[a-f0-9]{64}}',                       [$publicProposalsHandler, 'scope'],   null);
$router->register('POST',   '/api/proposals/{id:\d+}/print',                              [$proposalsHandler, 'print'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/paper',         [$proposalsHandler, 'acceptOnPaper'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('GET',    '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/evidence',      [$proposalsHandler, 'evidence'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('GET',    '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/scan',          [$proposalsHandler, 'scan'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('GET',    '/api/proposals',                                            [$proposalsHandler, 'list'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals',                                            [$proposalsHandler, 'create'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('GET',    '/api/proposals/{id:\d+}',                                   [$proposalsHandler, 'show'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('PATCH',  '/api/proposals/{id:\d+}',                                   [$proposalsHandler, 'update'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/items',                             [$proposalsHandler, 'addItem'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('PATCH',  '/api/proposals/{id:\d+}/items/{optionId:\d+}',              [$proposalsHandler, 'changeItem'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('DELETE', '/api/proposals/{id:\d+}/items/{optionId:\d+}',              [$proposalsHandler, 'removeItem'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/refresh',                           [$proposalsHandler, 'refresh'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/send',                              [$proposalsHandler, 'send'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/reopen',                            [$proposalsHandler, 'reopen'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/cancel',                            [$proposalsHandler, 'cancel'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/link',                              [$proposalsHandler, 'newLink'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/decision',     [$proposalsHandler, 'decide'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('GET',    '/api/proposals/catalogs/{id:\d+}/rate',                     [$proposalsHandler, 'rate'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('POST',   '/api/proposals/catalogs/{id:\d+}/rate',                     [$proposalsHandler, 'approveRate'], null, null, CorePermissions::PROPOSALS_RATES);
$accountingInvoices = new \Whity\Core\Accounting\Invoices(
    $accountingDb,
    $accountingWorkspace,
    $accountingLedger,
    $accountingTaxes,
    $inventoryItems,
    $inventoryUnits,
    new \Whity\Database\SequenceCounters($db->getPdo()),
    static fn (int $tenantId): array => $settingsService->effective($tenantId),
    $hookManager,
    clock: $workspaceClock,
);
$routeSubjectRegistry->register(new \Whity\Core\Accounting\InvoiceRouteSubject($accountingDb, $accountingInvoices));
$accountingInvoices->useApprovals(new \Whity\Core\Accounting\InvoiceRoutes(
    $documentRouter,
    $routeTemplateRepository,
    static fn (int $tenantId): array => $settingsService->effective($tenantId),
));
// An accepted quote turns into a draft invoice (QT.6).
$salesQuoteConversions->register(new \Whity\Core\Accounting\InvoiceQuoteConversion(
    $accountingInvoices,
    $inventoryUnits,
    null,
    $roleChecker,
    static fn (int $tenantId, int $quoteId): ?array => \Whity\Core\Proposals\ProposalWork::parts($inventoryDb, $tenantId, $quoteId),
));
// WHIT-1584: a sales order makes its draft invoices here.
$salesOrders->useInvoices($accountingInvoices);
// The invoices meter (invoices.per_month, BM.3) counts issued sales invoices.
\Whity\register_service(\Whity\Core\Usage\InvoiceUsageCounter::class, new \Whity\Core\Accounting\InvoiceCounter($accountingInvoices)); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Accounting\Invoices::class, new \Whity\Core\Accounting\Host\HostInvoices($accountingInvoices, $accountingGuard, routeGone: new \Whity\Core\Accounting\Host\InvoiceRouteGoneNotice($db->getPdo(), $notificationDispatcher))); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Accounting\Taxes::class, new \Whity\Core\Accounting\Host\HostTaxes($accountingTaxes, $accountingGuard)); // @phpstan-ignore-line
$accountingInvoices->useBranches($branchAccess);
$accountingInvoicesHandler = new \Whity\Api\AccountingInvoicesApiHandler(
    $accountingInvoices,
    $accountingTaxes,
    $settingsService,
    $branchAccess,
    new \Whity\Core\Accounting\TaxArchiving($accountingDb, $accountingTaxes, $inventoryItems, $workspaceClock, $auditLogger),
    $roleChecker->hasPermissionForProfile(...),
);
$router->register('GET',    '/api/accounting/tax-codes',                          [$accountingInvoicesHandler, 'listTaxCodes'],   null, null, CorePermissions::INVOICES_READ);
$router->register('POST',   '/api/accounting/tax-codes',                          [$accountingInvoicesHandler, 'createTaxCode'],  null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('PATCH',  '/api/accounting/tax-codes/{id:\d+}',                 [$accountingInvoicesHandler, 'updateTaxCode'],  null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('GET',    '/api/accounting/tax-codes/{id:\d+}/items',           [$accountingInvoicesHandler, 'taxCodeItems'],   null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('POST',   '/api/accounting/tax-codes/{id:\d+}/archive',         [$accountingInvoicesHandler, 'archiveTaxCode'], null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('POST',   '/api/accounting/tax-codes/{id:\d+}/restore',         [$accountingInvoicesHandler, 'restoreTaxCode'], null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('GET',    '/api/accounting/invoices',                           [$accountingInvoicesHandler, 'list'],           null, null, CorePermissions::INVOICES_READ);
$router->register('POST',   '/api/accounting/invoices',                           [$accountingInvoicesHandler, 'create'],         null, null, CorePermissions::INVOICES_WRITE);
$router->register('GET',    '/api/accounting/invoices/{id:\d+}',                  [$accountingInvoicesHandler, 'show'],           null, null, CorePermissions::INVOICES_READ);
$router->register('PATCH',  '/api/accounting/invoices/{id:\d+}',                  [$accountingInvoicesHandler, 'update'],         null, null, CorePermissions::INVOICES_WRITE);
$router->register('POST',   '/api/accounting/invoices/{id:\d+}/issue',            [$accountingInvoicesHandler, 'issue'],          null, null, CorePermissions::INVOICES_WRITE);
$router->register('POST',   '/api/accounting/invoices/{id:\d+}/cancel',           [$accountingInvoicesHandler, 'cancel'],         null, null, CorePermissions::INVOICES_WRITE);
$router->register('POST',   '/api/accounting/invoices/{id:\d+}/credit-notes',     [$accountingInvoicesHandler, 'credit'],         null, null, CorePermissions::INVOICES_WRITE);
// WHIT-1542: an invoice's paper. Printing it or a credit note through the
// document themes, sending an issued invoice by email with its PDF and a
// button to the customer area, and when it was sent.
$accountingInvoiceDocuments = new \Whity\Core\Accounting\Print\InvoiceDocuments(
    $db->getPdo(),
    $documentSourceRepository,
    new \Whity\Core\Document\DocumentSourceVersionRepository($db->getPdo()),
    static fn (): \Whity\Core\Document\Issuing\TemplateIssuing => \Whity\app(\Whity\Core\Document\Issuing\TemplateIssuing::class),
    static function (int $tenantId, int $documentId) use ($documentArtifactRepository, $documentArtifactStore): ?array {
        $artifact = $documentArtifactRepository->findLatestForDocument($documentId, $tenantId);

        return $artifact !== null
            ? ['bytes' => $documentArtifactStore->get((string) $artifact['storage_key']), 'content_type' => (string) $artifact['content_type']]
            : null;
    },
);
$accountingInvoiceSending = new \Whity\Core\Accounting\InvoiceSending(
    $db->getPdo(),
    $accountingInvoiceDocuments,
    new \Whity\Core\Sales\TradingEmails($brandedEmailSender, $settingsService),
    static function (int $tenantId, int $invoiceId) use ($db, $settingsService, $frontendUrls): ?string {
        if (($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::CUSTOMER_AREA_ENABLED] ?? 'true') !== 'true') {
            return null;
        }
        $handle = (new \Whity\Core\Branding\TenantHostRepository($db->getPdo()))->findSlugById($tenantId);

        return $handle === null || $handle === '' || trim($frontendUrls->base()) === ''
            ? null
            : rtrim($frontendUrls->base(), '/') . '/@' . rawurlencode($handle) . '/bills/invoices/' . $invoiceId;
    },
);
$accountingInvoicePapersHandler = new \Whity\Api\AccountingInvoicePapersApiHandler($accountingInvoiceDocuments, $accountingInvoiceSending, $settingsService, $accountingInvoices, $branchAccess, $roleChecker);
$router->register('POST',   '/api/accounting/invoices/{id:\d+}/print',            [$accountingInvoicePapersHandler, 'print'],     null, null, CorePermissions::INVOICES_READ);
$router->register('GET',    '/api/accounting/invoices/{id:\d+}/sends',            [$accountingInvoicePapersHandler, 'sends'],     null, null, CorePermissions::INVOICES_READ);
$router->register('POST',   '/api/accounting/invoices/{id:\d+}/send',             [$accountingInvoicePapersHandler, 'send'],      null, null, CorePermissions::INVOICES_WRITE);
// WHIT-1585: Bring in from… HubSpot, Odoo and QuickBooks exports, on the
// import engine (import_jobs). Each export's permission is checked in the
// handler; the shared import screen finds them in the areas from.{source}.
\Whity\Core\Import\Sources\SourceFiles::register($importKinds);
$sourceImportHandler = new \Whity\Api\SourceImportApiHandler(
    new \Whity\Core\Import\Sources\SourceImports(
        $db->getPdo(),
        new \Whity\Core\Import\Sources\SourceLinks($db->getPdo()),
        [
            'contact' => new \Whity\Core\Import\Sources\Writers\ContactWriter($db->getPdo(), $contactRepository),
            'deal' => new \Whity\Core\Import\Sources\Writers\DealWriter($db->getPdo(), $crmDeals, $crmPipelines, $inventoryItems->currencyFor(...)),
            'item' => new \Whity\Core\Import\Sources\Writers\ItemWriter($db->getPdo(), $inventoryItems),
            'account' => new \Whity\Core\Import\Sources\Writers\AccountWriter($accountingDb, $accountingChart),
            'invoice' => new \Whity\Core\Import\Sources\Writers\InvoiceWriter($accountingDb, $accountingInvoices),
        ],
    ),
    $roleChecker,
    $skippedRowWords,
);
$router->register('GET',    '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}',                          [$sourceImportHandler, 'list']);
$router->register('POST',   '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}',                          [$sourceImportHandler, 'upload']);
$router->register('GET',    '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}/{id:\d+}',                [$sourceImportHandler, 'show']);
$router->register('POST',   '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}/{id:\d+}/check',          [$sourceImportHandler, 'check']);
$router->register('POST',   '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}/{id:\d+}/run',            [$sourceImportHandler, 'runImport']);
$router->register('POST',   '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}/{id:\d+}/undo',           [$sourceImportHandler, 'undo']);
$router->register('GET',    '/api/imports/from/{source:hubspot|odoo|quickbooks}/{file:contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices}/{id:\d+}/skipped.csv',    [$sourceImportHandler, 'skippedCsv']);
$router->register('GET',    '/api/accounting/invoice-settings',                   [$accountingInvoicesHandler, 'showSettings'],   null, null, CorePermissions::INVOICES_READ);
$router->register('PATCH',  '/api/accounting/invoice-settings',                   [$accountingInvoicesHandler, 'updateSettings'], null, null, CorePermissions::ACCOUNTING_SETTINGS);
// WHIT-1318 A2b: payments received, allocations, cheques, transfers, aged
// receivables and the customer statement. Whity Pay records its payments and
// payouts through the SDK's Payments (recordReceived, recordTransfer).
$accountingPayments = new \Whity\Core\Accounting\Payments($accountingDb, $accountingWorkspace, $accountingLedger, $accountingInvoices, new \Whity\Database\SequenceCounters($db->getPdo()), $hookManager, $workspaceClock);
// WHIT-1449 (AP.26, MO.1): a booking's invoice and its deposit; an issued
// invoice made from a booking takes the booking's applied deposit.
$calendarBookingInvoices = new \Whity\Core\Calendar\BookingInvoices(
    $db->getPdo(),
    $calendarBookingRepository,
    $calendarServiceRepository,
    $accountingWorkspace,
    $accountingInvoices,
    $accountingPayments,
    static fn (int $tenantId): \DateTimeZone => $calendarBookingService->settingsFor($tenantId)->zone,
);
$calendarBookingInvoices->subscribe($hookManager);
$calendarHandler->setBookingInvoices($calendarBookingInvoices);
$accountingReceivables = new \Whity\Core\Accounting\Receivables($accountingDb, $accountingWorkspace);
\Whity\register_service(\Whity\Sdk\Accounting\Payments::class, new \Whity\Core\Accounting\Host\HostPayments($accountingPayments, $accountingGuard)); // @phpstan-ignore-line
$paymentIntentsHandler = new \Whity\Api\PaymentIntentsApiHandler($paymentIntents, $paymentStore, $paymentGateways, $contactRepository, $roleChecker, rtrim($frontendUrls->base(), '/'), $auditLogger, $branchAccess);
$router->register('GET',    '/api/payments/intents',                                         [$paymentIntentsHandler, 'list'],          null, null, CorePermissions::PAYMENTS_READ);
$router->register('POST',   '/api/payments/intents',                                         [$paymentIntentsHandler, 'create'],        null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('GET',    '/api/payments/intents/{id:\d+}',                                [$paymentIntentsHandler, 'show'],          null, null, CorePermissions::PAYMENTS_READ);
$router->register('POST',   '/api/payments/intents/{id:\d+}/capture',                        [$paymentIntentsHandler, 'capture'],       null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/payments/intents/{id:\d+}/void',                           [$paymentIntentsHandler, 'void'],          null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/payments/intents/{id:\d+}/check',                          [$paymentIntentsHandler, 'check'],         null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/payments/intents/{id:\d+}/dealt-with',                     [$paymentIntentsHandler, 'dealtWith'],     null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/payments/intents/{id:\d+}/refunds',                        [$paymentIntentsHandler, 'refund'],        null, null, CorePermissions::PAYMENTS_REFUND);
$router->register('POST',   '/api/payments/intents/{id:\d+}/refunds/{refund:\d+}/settle',    [$paymentIntentsHandler, 'settleRefund'],  null, null, CorePermissions::PAYMENTS_REFUND);
$router->register('GET',    '/api/payments/gateways',                                        [$paymentIntentsHandler, 'gateways'],      null, null, CorePermissions::PAYMENTS_READ);
$router->register('PATCH',  '/api/payments/gateways/{gateway}',                              [$paymentIntentsHandler, 'updateGateway'], null, null, CorePermissions::PAYMENTS_SETTINGS);
$router->register('POST',   '/api/webhooks/payments/{gateway}',                              [new \Whity\Api\PaymentNotificationsApiHandler($paymentIntents, $paymentGateways), 'receive'], null);
$accountingPaymentsHandler = new \Whity\Api\AccountingPaymentsApiHandler($accountingPayments, $accountingReceivables, $branchAccess);
$router->register('GET',    '/api/accounting/payments',                           [$accountingPaymentsHandler, 'list'],      null, null, CorePermissions::PAYMENTS_READ);
$router->register('POST',   '/api/accounting/payments',                           [$accountingPaymentsHandler, 'receive'],   null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('GET',    '/api/accounting/payments/{id:\d+}',                  [$accountingPaymentsHandler, 'show'],      null, null, CorePermissions::PAYMENTS_READ);
$router->register('POST',   '/api/accounting/payments/{id:\d+}/allocations',      [$accountingPaymentsHandler, 'allocate'],  null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/accounting/payments/{id:\d+}/deposit',          [$accountingPaymentsHandler, 'deposit'],   null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/accounting/payments/{id:\d+}/bounce',           [$accountingPaymentsHandler, 'bounce'],    null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('POST',   '/api/accounting/transfers',                          [$accountingPaymentsHandler, 'transfer'],  null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('GET',    '/api/accounting/reports/aged-receivables',           [$accountingPaymentsHandler, 'aged'],      null, null, CorePermissions::INVOICES_READ);
$router->register('GET',    '/api/accounting/customers/{id:\d+}/statement',       [$accountingPaymentsHandler, 'statement'], null, null, CorePermissions::INVOICES_READ);
// WHIT-1318 A3a: supplier bills and credits (the invoice engine's purchase
// side), payments made, aged payables and the supplier statement. A bill
// travels the workspace's bill route (accounting.bill) when one is chosen.
$routeSubjectRegistry->register(new \Whity\Core\Accounting\InvoiceRouteSubject($accountingDb, $accountingInvoices, \Whity\Core\Accounting\InvoiceRouteSubject::BILL));
$accountingInvoices->useApprovals(new \Whity\Core\Accounting\InvoiceRoutes(
    $documentRouter,
    $routeTemplateRepository,
    static fn (int $tenantId): array => $settingsService->effective($tenantId),
    \Whity\Core\Settings\SettingsRegistry::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID,
    \Whity\Core\Accounting\InvoiceRouteSubject::BILL,
), 'purchase');
// Salon commission (SL.6): closing a period by hand books Staff commission
// against Commission to pay.
\Whity\register_service(\Whity\Sdk\Contribute\WorkspaceCommissionExpenses::class, new \Whity\Core\Accounting\CommissionBooks($accountingDb, $accountingWorkspace, $accountingLedger)); // @phpstan-ignore-line
$accountingBillsHandler = new \Whity\Api\AccountingBillsApiHandler($accountingInvoices, $accountingPayments, $accountingReceivables, $settingsService, $branchAccess);
$router->register('GET',    '/api/accounting/bills',                              [$accountingBillsHandler, 'list'],           null, null, CorePermissions::BILLS_READ);
$router->register('POST',   '/api/accounting/bills',                              [$accountingBillsHandler, 'create'],         null, null, CorePermissions::BILLS_WRITE);
$router->register('GET',    '/api/accounting/bills/{id:\d+}',                     [$accountingBillsHandler, 'show'],           null, null, CorePermissions::BILLS_READ);
$router->register('PATCH',  '/api/accounting/bills/{id:\d+}',                     [$accountingBillsHandler, 'update'],         null, null, CorePermissions::BILLS_WRITE);
$router->register('POST',   '/api/accounting/bills/{id:\d+}/post',                [$accountingBillsHandler, 'post'],           null, null, CorePermissions::BILLS_WRITE);
$router->register('POST',   '/api/accounting/bills/{id:\d+}/cancel',              [$accountingBillsHandler, 'cancel'],         null, null, CorePermissions::BILLS_WRITE);
$router->register('POST',   '/api/accounting/bills/{id:\d+}/credits',             [$accountingBillsHandler, 'credit'],         null, null, CorePermissions::BILLS_WRITE);
$router->register('POST',   '/api/accounting/payments-made',                      [$accountingBillsHandler, 'pay'],            null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('GET',    '/api/accounting/reports/aged-payables',              [$accountingBillsHandler, 'aged'],           null, null, CorePermissions::BILLS_READ);
$router->register('GET',    '/api/accounting/suppliers/{id:\d+}/statement',       [$accountingBillsHandler, 'statement'],      null, null, CorePermissions::BILLS_READ);
$router->register('GET',    '/api/accounting/bill-settings',                      [$accountingBillsHandler, 'showSettings'],   null, null, CorePermissions::BILLS_READ);
$router->register('PATCH',  '/api/accounting/bill-settings',                      [$accountingBillsHandler, 'updateSettings'], null, null, CorePermissions::ACCOUNTING_SETTINGS);
// WHIT-1318 A3b: expense claims (bills from the member of staff who paid,
// on the bill route) and petty cash (bills paid at once from Petty cash).
$accountingExpenses = new \Whity\Core\Accounting\Expenses($accountingDb, $accountingWorkspace, $accountingInvoices, $accountingPayments);
$accountingExpensesHandler = new \Whity\Api\AccountingExpensesApiHandler(
    $accountingExpenses,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    $branchAccess,
);
$router->register('GET',    '/api/accounting/expense-claims',                     [$accountingExpensesHandler, 'listClaims'], null, null, CorePermissions::EXPENSES_SUBMIT);
$router->register('POST',   '/api/accounting/expense-claims',                     [$accountingExpensesHandler, 'claim'],      null, null, CorePermissions::EXPENSES_SUBMIT);
$router->register('GET',    '/api/accounting/expense-claims/{id:\d+}',            [$accountingExpensesHandler, 'showClaim'],  null, null, CorePermissions::EXPENSES_SUBMIT);
$router->register('POST',   '/api/accounting/expense-claims/{id:\d+}/reimburse',  [$accountingExpensesHandler, 'reimburse'],  null, null, CorePermissions::PAYMENTS_WRITE);
$router->register('GET',    '/api/accounting/petty-cash',                         [$accountingExpensesHandler, 'pettyCash'],  null, null, CorePermissions::PAYMENTS_READ);
$router->register('POST',   '/api/accounting/petty-cash/spends',                  [$accountingExpensesHandler, 'spend'],      null, null, CorePermissions::PAYMENTS_WRITE);
// WHIT-1318 A4a: stock in the books (Q3, on by default). Core accounting is
// the default WorkspaceAccountingExport; an outside export binds over it.
$accountingStock = new \Whity\Core\Accounting\StockBooks($accountingDb, $accountingWorkspace, $accountingLedger, $inventoryCosts);
\Whity\register_service(\Whity\Sdk\Contribute\WorkspaceAccountingExport::class, $accountingStock); // @phpstan-ignore-line
$accountingStockHandler = new \Whity\Api\AccountingStockApiHandler($accountingStock, $branchAccess);
$router->register('GET',    '/api/accounting/stock',                              [$accountingStockHandler, 'show'],    null, null, CorePermissions::ACCOUNTING_READ);
$router->register('PATCH',  '/api/accounting/stock',                              [$accountingStockHandler, 'update'],  null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('POST',   '/api/accounting/stock/opening',                      [$accountingStockHandler, 'open'],    null, null, CorePermissions::ACCOUNTING_SETTINGS);
$router->register('GET',    '/api/accounting/stock/waiting',                      [$accountingStockHandler, 'waiting'], null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/stock/costs',                        [$accountingStockHandler, 'cost'],    null, null, CorePermissions::ACCOUNTING_SETTINGS);
// WHIT-1318 A5: reports and closing. Closing a month reads its checklist
// first (drafts waiting, the books balance); closing a year posts one
// closing entry and locks its months.
$accountingClosing = new \Whity\Core\Accounting\BooksClosing($accountingDb, $accountingWorkspace, $accountingPeriods, $accountingLedger, $accountingReports, $accountingStock, $hookManager, $auditLogger);
// WHIT-1462: reopening a closed year is for the workspace's owners only.
$accountingYearOwners = new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo());
$accountingReportsHandler = new \Whity\Api\AccountingReportsApiHandler(
    $accountingFinancial,
    $accountingClosing,
    $accountingReports,
    $accountingDb,
    $accountingWorkspace,
    $branchAccess,
    static fn (int $tenantId, int $profileId): bool => $accountingYearOwners->isOwner($tenantId, $profileId),
    static fn (int $tenantId, int $profileId, string $permission): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
);
$router->register('GET',    '/api/accounting/overview',                           [$accountingReportsHandler, 'overview'],           null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/branches',                           [$accountingReportsHandler, 'branches'],           null, null, CorePermissions::ACCOUNTING_READ);
// WHIT-1461: the money reports are workspace reports, through the same
// WorkspaceReports point a plugin uses (core's are the default, a plugin's
// are added beside them after the plugins load). Listed by GET /api/reports,
// printed to PDF by the report document and written to Excel.
$moneyReports = new \Whity\Core\Accounting\MoneyReports($accountingFinancial, $accountingReceivables, $accountingReports, $serverLabels);
$moneyBranchExists = static fn (int $tenantId, int $ouId): bool => $accountingFinancial->isBranch($tenantId, $ouId);
// WHIT-1554 (design section 43 §4.3): the money reports in the data feed too,
// flattened, as MoneyProfitAndLoss and so on.
foreach ($feedDatasets->registerReports($moneyReports, 'Money', $branchedReports, $moneyBranchExists) as $feedReportRefused) {
    error_log('[ODataFeed] money report left out: ' . $feedReportRefused);
}
foreach ($moneyReports->keys() as $moneyReportKey) {
    $reportSourceRegistry->registerCoreSource(
        'money_' . $moneyReportKey,
        new \Whity\Core\Report\WorkspaceReportSource($moneyReports, $moneyReportKey, 'money_' . $moneyReportKey, $branchedReports, $moneyBranchExists)
    );
}
$router->register('GET',    '/api/accounting/reports/profit-and-loss',            [$accountingReportsHandler, 'profitAndLoss'],      null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/reports/balance-sheet',              [$accountingReportsHandler, 'balanceSheet'],       null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/reports/cash-flow',                  [$accountingReportsHandler, 'cashFlow'],           null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/periods/{id:\d+}/checklist',         [$accountingReportsHandler, 'monthChecklist'],     null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/periods/{id:\d+}/close',             [$accountingReportsHandler, 'closeMonth'],         null, null, CorePermissions::ACCOUNTING_CLOSE);
$router->register('GET',    '/api/accounting/years',                              [$accountingReportsHandler, 'years'],              null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/years/{id:\d+}/checklist',           [$accountingReportsHandler, 'yearChecklist'],      null, null, CorePermissions::ACCOUNTING_READ);
$router->register('POST',   '/api/accounting/years/{id:\d+}/close',               [$accountingReportsHandler, 'closeYear'],          null, null, CorePermissions::ACCOUNTING_CLOSE);
$router->register('POST',   '/api/accounting/years/{id:\d+}/reopen',              [$accountingReportsHandler, 'reopenYear'],         null, null, CorePermissions::ACCOUNTING_CLOSE);
$router->register('GET',    '/api/accounting/export/entries',                     [$accountingReportsHandler, 'exportEntries'],      null, null, CorePermissions::ACCOUNTING_READ);
$router->register('GET',    '/api/accounting/export/trial-balance',               [$accountingReportsHandler, 'exportTrialBalance'], null, null, CorePermissions::ACCOUNTING_READ);
// Stock with no cost waits in the Inbox for the people who set accounting up.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Accounting\StockCostInboxSource::KEY,
    new \Whity\Core\Accounting\StockCostInboxSource(
        $accountingDb,
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);

$meetingsHandler = new \Whity\Api\MeetingsApiHandler(
    $conveningBodyRepository,
    $meetingRepository,
    $agendaRepository,
    $meetingDecisionRepository,
    $meetingInvitationRepository,
    $meetingAttendanceRepository,
    $meetingService,
    $decisionRecorder,
    // #2247: the document library's visibility rule, for agenda documents and
    // a document's convening history.
    static function (\Whity\Core\Request $request, int $tenantId, int $documentId) use ($documentRepository, $documentVisibilityPolicy, $roleChecker): bool {
        $callerId = is_object($request->user) && isset($request->user->profile_id) && is_int($request->user->profile_id)
            ? $request->user->profile_id
            : null;
        $document = $callerId === null ? null : $documentRepository->findById($documentId, $tenantId);

        return $document !== null && $documentVisibilityPolicy->canView(
            $document,
            $callerId,
            \Whity\Core\RBAC\ScopedPermissionSet::forProfile($roleChecker, $callerId, $tenantId)
        );
    }
);
$router->register('GET',    '/api/meetings',                                [$meetingsHandler, 'list'],     null, null, CorePermissions::CONVENING_READ);
$router->register('POST',   '/api/meetings',                                [$meetingsHandler, 'create'],   null, null, CorePermissions::CONVENING_MANAGE);
$router->register('GET',    '/api/meetings/{id:\d+}',                       [$meetingsHandler, 'show'],     null, null, CorePermissions::CONVENING_READ);
$router->register('POST',   '/api/meetings/{id:\d+}/schedule',              [$meetingsHandler, 'schedule'], null, null, CorePermissions::CONVENING_MANAGE);
$router->register('POST',   '/api/meetings/{id:\d+}/hold',                  [$meetingsHandler, 'hold'],     null, null, CorePermissions::CONVENING_MANAGE);
$router->register('POST',   '/api/meetings/{id:\d+}/cancel',                [$meetingsHandler, 'cancel'],   null, null, CorePermissions::CONVENING_MANAGE);
$router->register('POST',   '/api/meetings/{id:\d+}/invitations',           [$meetingsHandler, 'invite'],   null, null, CorePermissions::CONVENING_MANAGE);
// WHO ACTUALLY TURNED UP. PUT, because the act REPLACES the whole list — a
// secretary reads a sign-in sheet and asserts the entire set, not a stream of
// arrivals — and a POST would invite a client to double the list on every retry.
// Refused before the meeting is held: attendance taken beforehand is a guess,
// and the platform already holds guesses under a name that says so (an
// invitation somebody accepted). `convening:manage`, the secretarial gate that
// already covers agendas, dates and invitations.
$router->register('PUT',    '/api/meetings/{id:\d+}/attendance',            [$meetingsHandler, 'recordAttendance'], null, null, CorePermissions::CONVENING_MANAGE);
// Deliberately UNPERMISSIONED (null, null): BEING INVITED IS THE AUTHORIZATION —
// the same posture migration 113 takes on acting on a route that reached you, and
// the same one /api/me/notifications and /api/me/sessions take. Gating it would
// let a body invite somebody who then cannot answer, leaving the chair counting
// them as silent for ever. The handler resolves the answering profile from the
// SESSION and never from the request body, which is the check a tenant-wide
// permission could not have made.
$router->register('POST',   '/api/meetings/{id:\d+}/invitations/respond',   [$meetingsHandler, 'respond'],  null);
// Agenda WRITES are nested under the meeting, because every one of them is an act
// ON a sitting whose state (draft / scheduled / held / cancelled) decides whether
// it is allowed.
$router->register('POST',   '/api/meetings/{id:\d+}/agenda',                [$meetingsHandler, 'addAgendaItem'],    null, null, CorePermissions::CONVENING_MANAGE);
$router->register('PUT',    '/api/meetings/{id:\d+}/agenda/order',          [$meetingsHandler, 'reorderAgenda'],    null, null, CorePermissions::CONVENING_MANAGE);
$router->register('DELETE', '/api/meetings/{id:\d+}/agenda/{itemId:\d+}',   [$meetingsHandler, 'removeAgendaItem'], null, null, CorePermissions::CONVENING_MANAGE);
// THE ONE ROUTE THAT CAN MOVE SOMEBODY ELSE'S DOCUMENT, and the only one gated on
// `convening:decide`. Recording a decision allocates its number, asks
// DocumentRouter::act() to apply the verdict, and writes the decision row —
// all three in one transaction, in that order, so a decision can never claim an
// approval the engine refused.
$router->register('POST',   '/api/meetings/{id:\d+}/agenda/{itemId:\d+}/decision', [$meetingsHandler, 'recordDecision'], null, null, CorePermissions::CONVENING_DECIDE);
// FLAT, FILTERED COLLECTION READS. A tabular client — including the server-driven
// block screens this subsystem ships — addresses a collection with query
// parameters and cannot build `/meetings/7/agenda` out of a selection. Each
// REQUIRES `meeting_id`: an unfiltered tenant-wide list is not a question anybody
// asks, and answering one would make a forgotten filter look like a working call.
$router->register('GET',    '/api/agenda-items',                            [$meetingsHandler, 'agendaItems'], null, null, CorePermissions::CONVENING_READ);
$router->register('GET',    '/api/meeting-decisions',                       [$meetingsHandler, 'decisions'],   null, null, CorePermissions::CONVENING_READ);
$router->register('GET',    '/api/meeting-invitations',                     [$meetingsHandler, 'invitations'], null, null, CorePermissions::CONVENING_READ);
// `convening:read` and NOT `convening:manage`, deliberately. Migration 131 grants
// the read gate to `settings:read` AND `documents:route` and the manage gate only
// to `settings:write`; gating this one on manage would 403 somebody who can
// already see this meeting's invitations and decisions — strictly more sensitive
// — and leave the meeting-record screen showing one empty table among five.
$router->register('GET',    '/api/meeting-attendees',                       [$meetingsHandler, 'attendance'],  null, null, CorePermissions::CONVENING_READ);
// THE REVERSE READ. Without it this subsystem is invisible from the document
// side: somebody looking at a document that is sitting still has no way to
// discover it is waiting for a body that meets on the 14th.
$router->register('GET',    '/api/documents/{id:\d+}/convening',            [$meetingsHandler, 'forDocument'], null, null, CorePermissions::CONVENING_READ);

// The three convening screens in the sidebar. A SECOND `navigation.register`
// listener rather than more entries in the core one above, for the reason
// PluginNavigationBridge is a listener too: the items are DERIVED from the same
// descriptors the features endpoint serves, so a renamed screen cannot end up
// with one label in the menu and another on the page.
$hookManager->listen('navigation.register', function ($data, $context) use ($router) {
    $items = $data['items'] ?? [];
    foreach (\Whity\Core\Convening\ConveningFeatures::navigationItems($router) as $item) {
        $items[] = $item;
    }

    return ['items' => $items];
});

// In-app notification INBOX (WC-notifications, 6e10d9ea). Self-scoped to the
// caller's (tenant, profile) — session-gated, no RBAC permission (like
// /api/me/sessions). Reads the notifications the dispatcher persisted.
// #1934: the person's notices (Inbox › Mentions and Updates), not the waiting list.
$inboxHandler = new \Whity\Api\NotificationsApiHandler($tokenValidator, $notificationRepository);
$router->register('GET',  '/api/me/notifications',                [$inboxHandler, 'list'],         null);
$router->register('GET',  '/api/me/notifications/unread-count',   [$inboxHandler, 'unreadCount'],  null);
$router->register('POST', '/api/me/notifications/read-all',       [$inboxHandler, 'markAllRead'],  null);
$router->register('POST', '/api/me/notifications/{id:\d+}/read',  [$inboxHandler, 'markRead'],     null);

// Per-user notification PREFERENCES (WC-notifications, c56a6455). Self-scoped,
// session-gated, no RBAC permission. Transactional types cannot be disabled.
$notificationPreferencesHandler = new \Whity\Api\NotificationPreferencesApiHandler(
    $tokenValidator,
    $notificationPreferenceRepository,
    $notificationPreferenceResolver,
    fn (): array => $pluginLoader->declaredNotificationTypes()
);
$router->register('GET', '/api/me/notification-preferences', [$notificationPreferencesHandler, 'list'],   null);
$router->register('PUT', '/api/me/notification-preferences', [$notificationPreferencesHandler, 'update'], null);

// Your notifications in each of your workspaces, read-only (WHIT-1081): push
// devices and whether email and push are on, so a person in several
// workspaces can see where they will hear from. Self-scoped, no permission.
$notificationSummaryHandler = new \Whity\Api\NotificationSummaryApiHandler(
    $tokenValidator,
    $db->getPdo(),
    $notificationPreferenceRepository,
    new \Whity\Core\Notification\Push\PushSubscriptionRepository($db->getPdo()),
);
$router->register('GET', '/api/me/notification-summary', [$notificationSummaryHandler, 'summary'], null);

// Web push: a person's devices and the instance's public key (WHIT-1073).
// Self-scoped, session-gated, no RBAC permission. The key pair is made on
// first use and kept encrypted with the shared key ring.
$pushSubscriptionsHandler = new \Whity\Api\PushSubscriptionsApiHandler(
    $tokenValidator,
    new \Whity\Core\Notification\Push\PushSubscriptionRepository($db->getPdo()),
    static fn (): \Whity\Core\Notification\Push\VapidKeys => new \Whity\Core\Notification\Push\VapidKeys(
        $globalSettingsRepository,
        \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
    ),
    \Whity\Core\Notification\Push\PushEndpoint::extraHostsFrom($_ENV),
);
$router->register('GET',    '/api/me/push-subscriptions',             [$pushSubscriptionsHandler, 'list'],      null);
$router->register('POST',   '/api/me/push-subscriptions',             [$pushSubscriptionsHandler, 'subscribe'], null);
$router->register('DELETE', '/api/me/push-subscriptions/{id:\d+}',    [$pushSubscriptionsHandler, 'remove'],    null);

// The phone app's push tokens (FCM, Apple; MK10, WHIT-1594). Self-scoped and
// session-gated like web push. A token is the person's, not a workspace's,
// and goes when the session that registered it ends.
$pushDevicesHandler = new \Whity\Api\PushDevicesApiHandler(
    $tokenValidator,
    new \Whity\Core\Notification\Push\Native\PushDeviceRepository($db->getPdo()),
);
$router->register('GET',    '/api/me/push-devices',          [$pushDevicesHandler, 'list'],     null);
$router->register('PUT',    '/api/me/push-devices',          [$pushDevicesHandler, 'register'], null);
$router->register('DELETE', '/api/me/push-devices',          [$pushDevicesHandler, 'remove'],   null);
$router->register('DELETE', '/api/me/push-devices/{id:\d+}', [$pushDevicesHandler, 'remove'],   null);

// A person's text size and Show technical details (design decisions W.3, A.3).
// Self-scoped, session-gated, no RBAC permission.
// WHIT-1812: what each workspace's people start with, and whether they are asked.
$easyModeStart = new \Whity\Core\EasyMode\EasyModeStart($db->getPdo(), $settingsService, static fn (int $tenantId): array => $pluginLoader->getEasyModes($tenantId));
\Whity\register_service(\Whity\Sdk\Easy\EasyMode::class, new \Whity\Core\EasyMode\HostEasyMode($db->getPdo(), $easyModeStart));
$displayPreferencesHandler = new \Whity\Api\DisplayPreferencesApiHandler($tokenValidator, $db->getPdo(), $easyModeStart, new \Whity\Core\Dashboard\ListOrders($db->getPdo(), $settingsService));
$router->register('GET', '/api/me/display-preferences', [$displayPreferencesHandler, 'get'], null);
$router->register('PUT', '/api/me/display-preferences', [$displayPreferencesHandler, 'update'], null);

// WHIT-1181: a person's own phone number, E.164 on their profile. Self-scoped,
// session-gated, no RBAC permission, no current password.
$myPhoneHandler = new \Whity\Api\MyPhoneApiHandler($tokenValidator, new \Whity\Core\Identity\PersonalPhone($db->getPdo()));
$router->register('GET', '/api/me/phone', [$myPhoneHandler, 'get'], null);
$router->register('PUT', '/api/me/phone', [$myPhoneHandler, 'update'], null);
$router->register('PUT', '/api/me/name', [new \Whity\Api\MyNameApiHandler($tokenValidator, new \Whity\Core\Identity\ChosenName($db->getPdo())), 'update'], null);
// WHIT-2301: the pattern or photo a person chose, and who of the people on a screen chose one.
$peoplePicturesHandler = new \Whity\Api\PeoplePicturesApiHandler($tokenValidator, new \Whity\Core\Identity\PersonPicture($db->getPdo()));
$router->register('GET', '/api/me/picture', [$peoplePicturesHandler, 'mine'], null);
$router->register('PUT', '/api/me/picture', [$peoplePicturesHandler, 'update'], null);
$router->register('GET', '/api/people/pictures', [$peoplePicturesHandler, 'people'], null);
$router->register('GET', '/api/people/{id:\d+}/picture', [$peoplePicturesHandler, 'photo'], null);

// Per-tenant notification SENDER configuration (WC-notifications, d70c6083). A
// tenant admin manages their OWN tenant's per-channel sender (from/reply-to,
// transport, encrypted creds). settings:manage gated; creds are write-only.
$tenantNotificationSettingsHandler = new \Whity\Api\TenantNotificationSettingsApiHandler(
    $roleChecker,
    new \Whity\Core\Notification\TenantNotificationSettingsRepository($db->getPdo()),
    $secretStore,
    $logger
);
$router->register('GET',    '/api/notification-settings',                       [$tenantNotificationSettingsHandler, 'list'],          null, null, CorePermissions::NOTIFICATION_SETTINGS_MANAGE);
$router->register('PUT',    '/api/notification-settings/{channel}',             [$tenantNotificationSettingsHandler, 'updateChannel'], null, null, CorePermissions::NOTIFICATION_SETTINGS_MANAGE);
$router->register('PUT',    '/api/notification-settings/{channel}/credentials', [$tenantNotificationSettingsHandler, 'setCredentials'], null, null, CorePermissions::NOTIFICATION_SETTINGS_MANAGE);
$router->register('DELETE', '/api/notification-settings/{channel}',             [$tenantNotificationSettingsHandler, 'deleteChannel'], null, null, CorePermissions::NOTIFICATION_SETTINGS_MANAGE);

// Notification delivery METRICS (WC-notifications, 4d40cc1c). Read-only admin
// observability — per-status counts, failure rate, queue depth, avg latency —
// aggregated from notification_deliveries, tenant-scoped, notifications:manage.
$notificationMetricsHandler = new \Whity\Api\NotificationMetricsApiHandler(
    $roleChecker,
    new \Whity\Core\Notification\NotificationMetricsRepository($db->getPdo())
);
$router->register('GET', '/api/notification-metrics', [$notificationMetricsHandler, 'show'], null, null, CorePermissions::NOTIFICATIONS_MANAGE);

$jobsRegistry = new \Whity\Core\Queue\JobRegistry();
// Share the transport registry so the (internal, non-submittable) delivery job is
// registered here too — the same handler the queue:work worker runs.
\Whity\Core\Queue\CoreJobs::register($jobsRegistry, $db->getPdo(), $transportRegistry, $logger, branding: $brandingService);
$jobsHandler = new \Whity\Api\JobsApiHandler(
    new \Whity\Core\Queue\JobRepository($db->getPdo()),
    $jobsRegistry,
    $roleChecker
);
$router->register('POST', '/api/jobs',          [$jobsHandler, 'create'], null, null, CorePermissions::JOBS_SUBMIT);
$router->register('GET',  '/api/jobs',          [$jobsHandler, 'list'],   null, null, CorePermissions::JOBS_READ);
$router->register('GET',  '/api/jobs/{id:\d+}', [$jobsHandler, 'show'],   null, null, CorePermissions::JOBS_READ);
// WHIT-2033: jobs that were cut off, for the operator (the system workspace, checked in the handler).
// A plugin's job is known by its name's prefix: whether the plugin is still there, the loader says.
$stoppedJobs = new \Whity\Core\Queue\StoppedJobs(
    $db->getPdo(),
    static function (string $name) use ($jobsRegistry, $pluginLoader): bool {
        $plugin = strstr($name, \Whity\Core\Queue\JobRegistry::NAMESPACE_SEPARATOR, true);
        if ($plugin === false) {
            return $jobsRegistry->get($name) !== null;
        }
        foreach ($pluginLoader->getPlugins() as $loaded) {
            if (\Whity\Core\Support\SourceSlug::from($loaded->getName()) === $plugin) {
                return true;
            }
        }

        return false;
    },
    $auditLogger,
    new \Whity\Core\Events\FailedEvents($db->getPdo()),
);
$stoppedJobsHandler = new \Whity\Api\StoppedJobsApiHandler(
    $stoppedJobs,
    $roleChecker,
    // Only counts what is gone and what is left; the worker is the one that deletes.
    static fn (): \Whity\Core\Tenant\Deletion\WorkspacePurge => \Whity\Core\Tenant\Deletion\WorkspacePurge::forInstallation($db->getPdo(), $hookManager, static fn (): array => []),
);
$router->register('GET',  '/api/platform/stopped-jobs',                [$stoppedJobsHandler, 'list'],  null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('POST', '/api/platform/stopped-jobs/{id:[0-9A-Za-z]+}/run',   [$stoppedJobsHandler, 'run'],   null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('POST', '/api/platform/stopped-jobs/{id:[0-9A-Za-z]+}/leave', [$stoppedJobsHandler, 'leave'], null, null, CorePermissions::SETTINGS_MANAGE);
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Document\Issuing\FailedBatchesInboxSource::KEY,
    new \Whity\Core\Document\Issuing\FailedBatchesInboxSource($db->getPdo()),
);
$inboxSourceRegistry->registerCoreSource(\Whity\Core\Queue\StoppedJobsInboxSource::KEY, new \Whity\Core\Queue\StoppedJobsInboxSource(
    $stoppedJobs,
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
));

// 13b-bis. Email settings API (WC-email): the operator-only mail surface. The
// plaintext mail.* config is edited via /api/settings/global above; these add the
// write-only SMTP password (encrypted at rest, never returned) and a live "send
// test" against the current transport. All three require settings:manage AND —
// enforced in the handler — the system tenant (global mail config is instance-wide).
$mailSettingsHandler = new \Whity\Api\MailSettingsApiHandler(
    $settingsService,
    $globalSettingsRepository,
    $secretStore,
    $roleChecker,
    $logger,
    $auditLogger
);
$router->register('GET', '/api/settings/mail/status',        [$mailSettingsHandler, 'status'],      null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT', '/api/settings/mail/smtp-password', [$mailSettingsHandler, 'setPassword'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT', '/api/settings/mail/oauth-credentials', [$mailSettingsHandler, 'setOAuthCredentials'], null, null, CorePermissions::SETTINGS_MANAGE);
$publicFormBotSettingsHandler = new \Whity\Api\PublicFormBotSettingsApiHandler(
    $publicFormGlobals,
    $publicFormBotCheck,
    $roleChecker,
    $auditLogger ?? null,
);
$router->register('GET', '/api/settings/public-forms/bot-check', [$publicFormBotSettingsHandler, 'show'], null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('PUT', '/api/settings/public-forms/bot-check', [$publicFormBotSettingsHandler, 'update'], null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-1016: the host-drawn secret field. Permission comes from the plugin's own
// declaration, checked in the handler. Never an MCP tool: agents don't handle secrets.
$pluginSecretFields = new \Whity\Api\PluginSecretFieldsApiHandler(
    $roleChecker,
    new \Whity\Core\Plugin\HostPluginSecrets(
        $db->getPdo(),
        static fn (): \Whity\Core\Security\EncryptedSecretStore => $secretStore,
        $auditLogger,
    ),
    static fn (): array => $pluginLoader->getPlugins(),
);
$router->register('GET', '/api/plugin-secrets/{plugin}/{key}', [$pluginSecretFields, 'status'], null, null, null, ['mcp' => ['expose' => false]]);
$router->register('PUT', '/api/plugin-secrets/{plugin}/{key}', [$pluginSecretFields, 'save'], null, null, null, ['mcp' => ['expose' => false]]);
$router->register('DELETE', '/api/plugin-secrets/{plugin}/{key}', [$pluginSecretFields, 'clear'], null, null, null, ['mcp' => ['expose' => false]]);
$router->register('POST', '/api/settings/mail/test',         [$mailSettingsHandler, 'test'],        null, null, CorePermissions::SETTINGS_MANAGE);

// 13c. Register the Tenant Branding API (WC-233). Public GET /api/v1/branding
// resolves the caller's tenant by JWT context → custom branding_host → slug
// subdomain of BRANDING_BASE_DOMAIN; falls back to the global default. Asset
// serving is also public. Upload/clear/host-management endpoints are protected
// by settings:write or settings:manage. The handler issues NO SQL — all access
// goes through BrandingService and its repositories; the tenant always comes
// from TenantContext (for write paths) or host resolution (for public read).
// $storageDriver is built EARLIER, in section 13a-storage: branding was its only
// consumer until persisted documents became a second one, and those are wired
// above this point. It is the same per-tenant routing driver described there —
// shared, never rebuilt, so reads and writes can never split across backends.
// $brandingService is built earlier, before the document verification handler
// (WHIT-1044), which also sends the issuer's brand.
$brandingHostRepo = new \Whity\Core\Branding\TenantHostRepository($db->getPdo());
$hostResolver = new \Whity\Core\Branding\HostResolver(
    $brandingHostRepo,
    getenv('BRANDING_BASE_DOMAIN') ?: ''
);

// ── Public booking page, manage links, staff feed (WHIT-942, ADR 0017) ─────
// UNAUTHENTICATED (null, null). The workspace comes from the path slug,
// checked against the host, or from a 256-bit token naming its own row; each
// path is an anchored pattern in EnforceTenantIsolation. The handler throttles
// per IP before it looks anything up.
$publicBookingHandler = new \Whity\Api\PublicBookingApiHandler(
    $calendarBookingService,
    $calendarRepository,
    $calendarServiceRepository,
    $calendarBookingRepository,
    new \Whity\Core\Calendar\ManageLinks($db->getPdo()),
    $calendarFeed,
    $brandingHostRepo,
    $hostResolver,
    $publicFormBotCheck,
    new DatabaseSharedStore($db->getPdo()),
    $brandingService,
    // WHIT-1179: the signed-in visitor's own name and email, from their
    // session and profile only.
    new \Whity\Core\Calendar\BookingVisitor(
        $requestSession->claims(...),
        $db->getPdo(),
    ),
    // WHIT-1535: prices as each workspace shows them to its customers.
    new \Whity\Core\Calendar\CustomerPrices($db->getPdo()),
);
// WHIT-1520: the menu page (design section 45 §6.5), public as the booking page is.
$publicMenuHandler = new \Whity\Api\PublicMenuApiHandler(
    new \Whity\Core\Catalogue\Menu($catalogueListings, $catalogueCategories, $openingHours),
    $catalogueMedia,
    $settingsService,
    $brandingHostRepo,
    $hostResolver,
    new DatabaseSharedStore($db->getPdo()),
    $brandingService,
);
$router->register('GET',  '/api/public/menu/{workspace}',                          [$publicMenuHandler, 'menu'],           null);
$router->register('GET',  '/api/public/menu/{workspace}/photos/{id:\d+}',          [$publicMenuHandler, 'photo'],          null);
$router->register('GET',  '/api/public/booking/{workspace}',                       [$publicBookingHandler, 'page'],        null);
$router->register('GET',  '/api/public/booking/{workspace}/slots',                 [$publicBookingHandler, 'slots'],       null);
$router->register('GET',  '/api/public/booking/{workspace}/me',                    [$publicBookingHandler, 'visitor'],     null);
// WHIT-1445 (AP.24): the sites that may frame the booking page.
$router->register('GET',  '/api/public/booking/{workspace}/embed',                 [$publicBookingHandler, 'embedPolicy'], null);
$router->register('POST', '/api/public/booking/{workspace}/bookings',              [$publicBookingHandler, 'book'],        null);
// WHIT-1442 (AP.23): join the waitlist, and an offered time's page.
$router->register('POST', '/api/public/booking/{workspace}/waitlist',              [$publicBookingHandler, 'joinWaitlist'], null);
$router->register('GET',  '/api/public/waitlist-offers/{token:[a-f0-9]{64}}',      [$publicBookingHandler, 'showOffer'],   null);
$router->register('POST', '/api/public/waitlist-offers/{token:[a-f0-9]{64}}/accept', [$publicBookingHandler, 'acceptOffer'], null);
$router->register('GET',  '/api/public/bookings/{token:[a-f0-9]{64}}',             [$publicBookingHandler, 'showBooking'], null);
$router->register('GET',  '/api/public/bookings/{token:[a-f0-9]{64}}/slots',       [$publicBookingHandler, 'manageSlots'], null);
$router->register('POST', '/api/public/bookings/{token:[a-f0-9]{64}}/move',        [$publicBookingHandler, 'move'],        null);
$router->register('POST', '/api/public/bookings/{token:[a-f0-9]{64}}/cancel',      [$publicBookingHandler, 'cancel'],      null);
$router->register('POST', '/api/public/bookings/{token:[a-f0-9]{64}}/accept',      [$publicBookingHandler, 'acceptSuggestion'], null);
$router->register('POST', '/api/public/bookings/{token:[a-f0-9]{64}}/coming',      [$publicBookingHandler, 'coming'],      null);
$router->register('GET',  '/api/public/bookings/{token:[a-f0-9]{64}}/ics',         [$publicBookingHandler, 'ics'],         null);
$router->register('GET',  '/api/public/calendar/feeds/{token:[a-f0-9]{64}\.ics}', [$publicBookingHandler, 'feed'],        null);
// WHIT-1519: a platform's own page, where a workspace applies to sell.
$router->register('GET',  '/api/public/platforms/{handle}', [
    new \Whity\Api\PublicPlatformApiHandler($platforms, $platformCategories, $brandingHostRepo, $hostResolver, new DatabaseSharedStore($db->getPdo()), $brandingService),
    'show',
], null);
// WHIT-1819 (design section 55): the operator compares two looks. Off until one is started.
$lookToday = static fn (): string => (new \DateTimeImmutable('now', new \DateTimeZone((string) ($settingsService->getGlobal()[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'))))->format('Y-m-d');
$lookAudience = new \Whity\Core\Look\LookAudience($db->getPdo(), $settingsService, $brandingService);
$lookForPerson = new \Whity\Core\Look\LookForPerson($db->getPdo(), $lookAudience, $lookToday);
$looksHandler = new \Whity\Api\LooksApiHandler(
    $lookForPerson,
    new \Whity\Core\Look\LookComparisons($db->getPdo(), $skinLibrary, $settingsService, $lookAudience, $lookToday),
    new \Whity\Core\Look\LookMeasures($db->getPdo(), $lookForPerson, $jwtSecret, $lookToday, time(...)),
    new \Whity\Core\Look\LookResults($db->getPdo()),
    $auditLogger,
);
$lookOnly = ['mcp' => ['expose' => false]];
$router->register('POST', '/api/me/look',                           [$looksHandler, 'change'], null, null, null, $lookOnly);
$router->register('POST', '/api/me/look/events',                    [$looksHandler, 'event'],  null, null, null, $lookOnly);
$router->register('POST', '/api/me/look/answer',                    [$looksHandler, 'answer'], null, null, null, $lookOnly);
$router->register('GET',  '/api/look-comparisons/{id:\d+}/result',  [$looksHandler, 'result'], null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$router->register('GET',  '/api/look-comparisons',                  [$looksHandler, 'list'],   null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$router->register('POST', '/api/look-comparisons',                  [$looksHandler, 'start'],  null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$router->register('POST', '/api/look-comparisons/preview',          [$looksHandler, 'preview'], null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$router->register('POST', '/api/look-comparisons/{id:\d+}/stop',    [$looksHandler, 'stop'],   null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$router->register('POST', '/api/look-comparisons/{id:\d+}/choose',  [$looksHandler, 'choose'], null, null, CorePermissions::SETTINGS_MANAGE, $lookOnly);
$brandingHandler = new \Whity\Api\BrandingApiHandler(
    $brandingService,
    $hostResolver,
    $roleChecker,
    $brandingHostRepo,
    $storageDriver,
    $jwtParser,
    $entitlementService,
    // WHIT-1597: names per language, the icon and the handle for the phone and desktop apps.
    new \Whity\Core\Branding\AppBrandingFields($db->getPdo(), $brandingService),
    $skinLibrary,
    $lookForPerson,
);
$router->register('GET',    '/api/skins/{skin}/{file}', [$brandingHandler, 'serveSkinAsset'], null, null, null, ['mcp' => ['expose' => false]]);
$router->register('GET',    '/api/branding',                        [$brandingHandler, 'get'],          null, null, null);
// WHIT-1802 (design section 52): splash screens after sign-in. Everyone reads
// and answers their own; nothing shows until somebody with splash:manage
// publishes one. The system workspace makes the operator's, for all.
$splashToday = static fn (int $tenantId): string => (new \DateTimeImmutable('now', new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'))))->format('Y-m-d');
$operatorKinds = new \Whity\Core\Splash\OperatorKinds($db->getPdo(), $entitlementService, $settingsService);
$splashesHandler = new \Whity\Api\SplashesApiHandler(
    new \Whity\Core\Splash\Splashes($db->getPdo(), $splashToday),
    new \Whity\Core\Splash\SplashForPerson(
        $db->getPdo(),
        $splashToday,
        static fn (int $tenantId, int $profileId): bool => $roleChecker->hasPermissionForProfile($profileId, CorePermissions::SETTINGS_WRITE, $tenantId),
        $operatorKinds,
    ),
    $operatorKinds,
    $storageDriver,
    $auditLogger,
    static fn (int $tenantId): array => $pluginLoader->getPluginSplashes($tenantId),
);
$splashOnly = ['mcp' => ['expose' => false]];
$router->register('GET',    '/api/me/splash',                  [$splashesHandler, 'waiting'],        null, null, null, $splashOnly);
$router->register('POST',   '/api/me/splash/{id:\d+}',         [$splashesHandler, 'answer'],         null, null, null, $splashOnly);
$router->register('GET',    '/api/splashes',                   [$splashesHandler, 'list'],           null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('POST',   '/api/splashes',                   [$splashesHandler, 'create'],         null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('GET',    '/api/splashes/settings',          [$splashesHandler, 'settings'],       null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('PUT',    '/api/splashes/settings',          [$splashesHandler, 'changeSettings'], null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('GET',    '/api/splashes/{id:\d+}',          [$splashesHandler, 'get'],            null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('PATCH',  '/api/splashes/{id:\d+}',          [$splashesHandler, 'change'],         null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('DELETE', '/api/splashes/{id:\d+}',          [$splashesHandler, 'delete'],         null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('POST',   '/api/splashes/{id:\d+}/picture',  [$splashesHandler, 'picture'],        null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('POST',   '/api/splashes/{id:\d+}/publish',  [$splashesHandler, 'publish'],        null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('POST',   '/api/splashes/{id:\d+}/end',      [$splashesHandler, 'end'],            null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
$router->register('POST',   '/api/splashes/{id:\d+}/copy',     [$splashesHandler, 'copy'],           null, null, CorePermissions::SPLASH_MANAGE, $splashOnly);
// WHIT-1605: in-app messages for the phone and desktop apps. Reading and
// counting are public (EnforceTenantIsolation), for the workspace a handle,
// the session or token, or the host names, as branding resolves it; each
// workspace manages its own, the system workspace the operator's.
$appMessagesHandler = new \Whity\Api\AppMessagesApiHandler(
    $db->getPdo(),
    static function (\Whity\Core\Request $request) use ($brandingHostRepo, $hostResolver, $jwtParser): ?int {
        $raw = $_GET['workspace'] ?? null;
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
            $raw = $params['workspace'] ?? $raw;
        }
        $handle = is_string($raw) ? strtolower(ltrim(trim($raw), '@')) : '';
        if ($handle !== '') {
            return $brandingHostRepo->findIdBySlug($handle);
        }

        return (new \Whity\Core\Branding\DisplayTenantResolver($hostResolver, $jwtParser))->resolve($request);
    },
    $auditLogger,
    store: new DatabaseSharedStore($db->getPdo()),
);
$router->register('GET',    '/api/app-messages',                   [$appMessagesHandler, 'check'],      null, null, null, ['mcp' => ['expose' => false]]);
$router->register('POST',   '/api/app-messages/{id:\d+}/shown',    [$appMessagesHandler, 'shown'],      null, null, null, ['mcp' => ['expose' => false]]);
$router->register('POST',   '/api/app-messages/{id:\d+}/tapped',   [$appMessagesHandler, 'tapped'],     null, null, null, ['mcp' => ['expose' => false]]);
$router->register('GET',    '/api/app-messages/manage',            [$appMessagesHandler, 'manageList'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/app-messages/manage',            [$appMessagesHandler, 'create'],     null, null, CorePermissions::SETTINGS_WRITE);
$router->register('PATCH',  '/api/app-messages/manage/{id:\d+}',   [$appMessagesHandler, 'update'],     null, null, CorePermissions::SETTINGS_WRITE);
$router->register('DELETE', '/api/app-messages/manage/{id:\d+}',   [$appMessagesHandler, 'delete'],     null, null, CorePermissions::SETTINGS_WRITE);
$router->register('GET',    '/api/branding/asset/{tenantId}/{name}', [$brandingHandler, 'serveAsset'],   null, null, null);
$router->register('POST',   '/api/branding/assets/{key}',           [$brandingHandler, 'uploadTenant'],  null, null, CorePermissions::SETTINGS_WRITE);
$router->register('DELETE', '/api/branding/assets/{key}',           [$brandingHandler, 'clearTenant'],   null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/branding/global/assets/{key}',    [$brandingHandler, 'uploadGlobal'],  null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('DELETE', '/api/branding/global/assets/{key}',    [$brandingHandler, 'clearGlobal'],   null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',    '/api/branding/host',                   [$brandingHandler, 'getBrandingHost'], null, null, CorePermissions::SETTINGS_READ);
$router->register('PUT',    '/api/tenants/{id}/branding-host',      [$brandingHandler, 'setBrandingHost'], null, null, CorePermissions::SETTINGS_MANAGE);

// WHIT-915: workspace-controlled customer sign-up. Platform sign-up
// (/api/register) creates a workspace and is the operator's; this joins ONE
// existing workspace as a customer and is that workspace's admins'. The public
// four are unauthenticated and on EnforceTenantIsolation's public list: the
// workspace comes from the slug in the path (checked against the host, the
// resolution branding uses) and, after the request, from the stored row only.
// The admin five need signup:manage in the caller's own workspace.
$signupSettings = new \Whity\Core\Signup\WorkspaceSignupSettings($db->getPdo());
$customerSafeRoles = \Whity\Core\Identity\CustomerSafeRole::make($db->getPdo());
$customerSignupService = new \Whity\Core\Signup\CustomerSignupService(
    $db->getPdo(),
    $signupSettings,
    $customerSafeRoles,
    $hookManager
);
// Merge map A4: a join request is decided on a route: the workspace's chosen
// template, or one step for everyone who can manage sign-ups.
$routeSubjectRegistry->register(new \Whity\Core\Signup\CustomerSignupRouteSubject($db->getPdo(), $customerSignupService));
$customerSignupRoutes = new \Whity\Core\Signup\CustomerSignupRoutes(
    $db->getPdo(),
    $documentRouter,
    $routeRepository,
    $routeTemplateRepository,
    $signupSettings,
    $roleChecker,
);
$customerSignupService->whenPending(static function (int $tenantId, int $signupId) use ($customerSignupRoutes): void {
    $customerSignupRoutes->issue($tenantId, $signupId);
});
// WHIT-1551: a sign-up that came with a friend's code links the two.
$customerSignupService->whenReferred(static function (int $tenantId, int $contactId, ?int $profileId, string $code, string $source) use ($referrals): void {
    $referrals->attribute($tenantId, $code, $contactId, $profileId, $source === 'signup' ? 'signup' : 'link');
});
$joinProviders = new \Whity\Core\Signup\JoinProviders(
    new \Whity\Core\Identity\IdentityProviderRepository($db->getPdo()),
    $settingsService
);
$publicSignupHandler = new \Whity\Api\PublicSignupApiHandler(
    $customerSignupService,
    $signupSettings,
    $brandingHostRepo,
    $hostResolver,
    $publicFormBotCheck,
    new \Whity\Core\Signup\CustomerSignupMailer(
        $brandedEmailSender,
        $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::SIGNUP_CONFIRM),
        $db->getPdo(),
    ),
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    // WHIT-917: the sign-in providers a visitor may join with, listed up front.
    $joinProviders,
    // WHIT-1044: the workspace's logo and colour on the join pages.
    $brandingService,
    // WHIT-1168: off, people join only through the identity provider.
    $settingsService,
);
// WHIT-2260: the page waiting for a code hears that its email came back.
$returnedCodeEmails = new \Whity\Auth\ReturnedCodeEmails(
    new DatabaseSharedStore($db->getPdo()),
    new \Whity\Core\Messaging\MessagingSettings($db->getPdo(), $secretStore),
    $jwtSecret,
    \Whity\Core\Messaging\CoreMessaging::messageIdHost((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')),
);
// WHIT-1617: signing in with an emailed code, from a form or the sign-in page.
$emailCodeHandler = new \Whity\Api\EmailCodeSignInHandler(
    $db->getPdo(),
    new \Whity\Auth\EmailSignInCodes($db->getPdo()),
    new \Whity\Core\Signup\EmailSignInCodeMailer($brandedEmailSender),
    $authHandler,
    $customerSignupService,
    $signupSettings,
    $formRepository,
    $hostResolver,
    $brandingHostRepo,
    $publicFormBotCheck,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $settingsService,
    new \Whity\Core\Signup\SignInSignUpHint($db->getPdo(), $settingsService),
    $returnedCodeEmails,
);
$router->register('POST', '/api/auth/email-code', [$emailCodeHandler, 'request'], null);
$router->register('POST', '/api/auth/email-code/verify', [$emailCodeHandler, 'verify'], null);
$router->register('POST', '/api/auth/email-code/returned', [$emailCodeHandler, 'returned'], null);
// The confirm pair first, so it can never be read as a workspace slug.
$router->register('GET',  '/api/public/signup/confirm',               [$publicSignupHandler, 'preview'], null);
$router->register('POST', '/api/public/signup/confirm',               $passwordRoute([$publicSignupHandler, 'confirm']), null);
$router->register('GET',  '/api/public/signup/workspaces/{workspace}', [$publicSignupHandler, 'info'],    null);
$router->register('POST', '/api/public/signup/workspaces/{workspace}', $passwordRoute([$publicSignupHandler, 'request']), null);

// MESSAGES (ADR 0016, WHIT-938): conversations with customers by email and web
// chat, one send API for every core module, channels a store plugin can add,
// and outbound messages metered in warn mode. (The calendar's booking emails
// keep their own templates through EmailBookingMessenger; booking reminders
// by text go through here, on every channel a plugin adds: C4,
// BookingTextReminders.)
// Plugin channels join this registry when plugins load below.
$messageChannelRegistry = new \Whity\Core\Messaging\MessageChannelRegistry();
\Whity\register_service(\Whity\Core\Messaging\MessageChannelRegistry::class, $messageChannelRegistry);
$messagingService = \Whity\Core\Messaging\CoreMessaging::build(
    $db->getPdo(),
    $messageChannelRegistry,
    $mailer,
    $secretStore,
    static fn (string $name, array $payload, array $opts): ?int => $queueService->dispatch($name, $payload, $opts),
    $planLimitMeters,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    $brandedEmailSender,
    $usageLedger,
    $trackedEmails,
    $returnedCodeEmails,
);
\Whity\register_service(\Whity\Core\Messaging\MessagingService::class, $messagingService);
// WHIT-967 (SDK 1.99): a plugin messages a workspace's customer through Messages.
\Whity\register_service(\Whity\Sdk\Messaging\CustomerMessages::class, new \Whity\Core\Messaging\HostCustomerMessages(static fn (): \Whity\Core\Messaging\MessagingService => $messagingService));
$jobsRegistry->register(
    \Whity\Core\Messaging\Jobs\DeliverMessageJob::NAME,
    new \Whity\Core\Messaging\Jobs\DeliverMessageJob(static fn (): \Whity\Core\Messaging\MessagingService => $messagingService),
    false
);
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Messaging\MessagesInboxSource::KEY,
    new \Whity\Core\Messaging\MessagesInboxSource(
        $messagingService->conversations(),
        static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    )
);
// Merge map C3: an agent's chat lines held for the person ("Ask first") wait
// in Waiting for me too, and open their chat, where they are decided.
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Chat\HeldLinesInboxSource::KEY,
    new \Whity\Core\Chat\HeldLinesInboxSource($db->getPdo())
);
$messagingSettings = new \Whity\Core\Messaging\MessagingSettings($db->getPdo(), $secretStore);
$messagesHandler = new \Whity\Api\MessagesApiHandler($messagingService, $messagingSettings);
$router->register('GET',   '/api/messages/conversations',                 [$messagesHandler, 'list'],   null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_READ);
$router->register('POST',  '/api/messages/conversations',                 [$messagesHandler, 'start'],  null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_REPLY);
$router->register('GET',   '/api/messages/conversations/{id:\d+}',        [$messagesHandler, 'show'],   null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_READ);
$router->register('PATCH', '/api/messages/conversations/{id:\d+}',        [$messagesHandler, 'update'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_MANAGE);
$router->register('POST',  '/api/messages/conversations/{id:\d+}/replies', [$messagesHandler, 'reply'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_REPLY);
$router->register('POST',  '/api/messages/conversations/{id:\d+}/notes',  [$messagesHandler, 'note'],   null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_REPLY);
$router->register('POST',  '/api/messages/{id:\d+}/cancel',               [$messagesHandler, 'cancel'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_REPLY);
$router->register('POST',  '/api/messages/{id:\d+}/send-again',           [$messagesHandler, 'sendAgain'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_REPLY);
$router->register('GET',   '/api/messages/channels',                      [$messagesHandler, 'channels'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_READ);
$router->register('GET',   '/api/messages/settings',                      [$messagesHandler, 'getSettings'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_MANAGE);
$router->register('PUT',   '/api/messages/settings',                      [$messagesHandler, 'putSettings'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_MANAGE);
$router->register('POST',  '/api/messages/settings/inbound-secret',       [$messagesHandler, 'rotateInboundSecret'], null, null, \Whity\Core\RBAC\CorePermissions::MESSAGES_MANAGE);
// A signed-in customer's own conversations: ownership is the check, like /api/me/forms.
// Team chat (CH.1, CH.2; migration 253): the team's own chats on the Messages
// tables. DELIBERATELY UNGATED at the router, like the Inbox: the handler lets
// in only staff of the workspace, and only members see a chat, so a chat the
// caller (or the calling agent) is not in answers 404. What an agent may do in
// a chat is set per chat, by the person who added it.
$chatRepository = new \Whity\Core\Chat\ChatRepository($db->getPdo());
// WHIT-1077: each chat line is pushed to the chat's other people who have a
// device on and aren't looking at that chat.
$chatStore = new \Whity\Core\Store\DatabaseSharedStore($db->getPdo());
// WHIT-1266 (#2231, #2232): a record a chat talks about is shown, found or
// joined only by people its own screen would show it to.
$chatRecordAccess = new \Whity\Core\Chat\ChatRecordAccess(
    $db->getPdo(),
    $permissionResolver,
    $documentRepository,
    $documentVisibilityPolicy,
    $routeRecipientRepository,
);
// WC.1 (WHIT-1495): tells open browsers a chat changed, through the hub in the
// web server. Where there is none, they poll.
$realtimeHub = new \Whity\Core\Realtime\RealtimeHub((string) $jwtSecret);
// #2862 (SDK 1.223): plugins' live topics, filled as plugins load below; the
// hub and the topics are what PluginScope::liveUpdates() publishes through.
$pluginLiveTopics = new \Whity\Core\Realtime\PluginLiveTopics();
\Whity\register_service(\Whity\Core\Realtime\RealtimeHub::class, $realtimeHub);
(new \Whity\Core\Realtime\AccessEnded($realtimeHub, static fn (): PDO => $db->getPdo()))->subscribe($hookManager);
\Whity\register_service(\Whity\Core\Realtime\PluginLiveTopics::class, $pluginLiveTopics);
$messagingService->useChangeNotice(static function (int $tenantId, int $conversationId) use ($realtimeHub): void {
    $realtimeHub->toCustomerReaders($tenantId, ['chat' => $conversationId, 'kind' => 'message']);
});

// Printing from the browser (WHIT-2155, whity-desktop ADR 0011): computers an
// admin connects, their printers, and the jobs that wait for them. A computer
// signs in with its own credential, on /api/runner only.
$printComputers = new \Whity\Core\Printing\PrintComputers($db->getPdo());
$workspacePrinters = new \Whity\Core\Printing\Printers($db->getPdo());
$printAccess = new \Whity\Core\Printing\PrintAccess(
    $roleChecker,
    static fn (int $tenantId): bool => ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::PRINTING_ENABLED] ?? 'false') === 'true',
);
$printJobs = new \Whity\Core\Printing\PrintJobs($db->getPdo(), $workspacePrinters, $printAccess, $auditLogger, $realtimeHub->toRunner(...));
\Whity\register_service(\Whity\Core\Printing\PrintJobs::class, $printJobs);
$printRenderer = new \Whity\Core\Document\Render\RenderServiceClient(
    (string) ($_ENV['RENDER_SERVICE_URL'] ?? 'http://render:8130'),
    (string) ($_ENV['RENDER_SHARED_SECRET'] ?? ''),
    (int) ($_ENV['RENDER_TIMEOUT_SECONDS'] ?? 30)
);
$pagesForPrinter = new \Whity\Core\Printing\PagesForPrinter($printRenderer);
// What plugins print (SDK 1.291).
\Whity\register_service(\Whity\Core\Printing\PluginPrints::class, new \Whity\Core\Printing\PluginPrints(
    $printJobs,
    $workspacePrinters,
    $printAccess,
    $printComputers,
    $roleChecker,
    $pagesForPrinter,
    $printRenderer->renderFlow(...),
    new DatabaseSharedStore($db->getPdo()),
));
$printingHandler = new \Whity\Api\PrintingApiHandler(
    $printComputers,
    $workspacePrinters,
    $printJobs,
    $printAccess,
    $roleChecker,
    new \Whity\Core\Identity\AssignableRole($db->getPdo()),
    $settingsService,
    static fn (): string => rtrim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/'),
    $workspaceHandles->handleOf(...),
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $realtimeHub->toRunner(...),
    $pagesForPrinter,
    $documentsHandler->currentPdf(...),
    static fn (int $tenantId): array => \Whity\Core\Plugin\PrintingPlugins::on($pluginLoader, $tenantId),
);
$router->register('GET',    '/api/printing',                             [$printingHandler, 'overview'],    null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('PATCH',  '/api/printing',                             [$printingHandler, 'change'],      null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('POST',   '/api/printing/codes',                       [$printingHandler, 'makeCode'],    null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('POST',   '/api/printing/computers/{id:\d+}/approve',  [$printingHandler, 'approve'],     null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('DELETE', '/api/printing/computers/{id:\d+}',          [$printingHandler, 'remove'],      null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('PATCH',  '/api/printing/printers/{id:\d+}',           [$printingHandler, 'savePrinter'], null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('POST',   '/api/printing/printers/{id:\d+}/test',      [$printingHandler, 'test'],        null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_MANAGE);
$router->register('GET',    '/api/printing/printers',                    [$printingHandler, 'mine'],        null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_PRINT);
$router->register('POST',   '/api/printing/labels',                       [$printingHandler, 'labels'],      null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_PRINT);
$router->register('POST',   '/api/documents/{id:\d+}/print',               [$printingHandler, 'document'],    null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_PRINT);
$router->register('GET',    '/api/printing/jobs/{id:\d+}',               [$printingHandler, 'show'],        null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_PRINT);
$router->register('DELETE', '/api/printing/jobs/{id:\d+}',               [$printingHandler, 'cancel'],      null, null, \Whity\Core\RBAC\CorePermissions::PRINTERS_PRINT);
// Whoever only manages printers follows the test page they sent.
\Whity\Core\Printing\PrintJobAccess::allowOn($router, $printJobs, $roleChecker);
$runnerHandler = new \Whity\Api\RunnerApiHandler(
    $printComputers,
    $workspacePrinters,
    $printJobs,
    $printAccess,
    new DatabaseSharedStore($db->getPdo()),
    $workspaceHandles->resolve(...),
    static function (int $tenantId) use ($db): string {
        $name = $db->getPdo()->prepare('SELECT name FROM tenants WHERE id = :id');
        $name->execute([':id' => $tenantId]);

        return (string) $name->fetchColumn();
    },
    $paymentWall->refusalFor(...),
    $realtimeHub,
    rtrim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/') . '/.well-known/mercure',
    $auditLogger,
    in_array(strtolower((string) ($_ENV['APP_ENV'] ?? 'production')), ['local', 'development', 'dev', 'testing'], true),
);
$router->register('POST', '/api/runner/pair',                       [$runnerHandler, 'pair'],     null);
$router->register('GET',  '/api/runner/me',                         [$runnerHandler, 'me'],       null);
$router->register('PUT',  '/api/runner/printers',                   [$runnerHandler, 'report'],   null);
$router->register('POST', '/api/runner/jobs/next',                  [$runnerHandler, 'next'],     null);
$router->register('GET',  '/api/runner/jobs/{id:\d+}/document',     [$runnerHandler, 'document'], null);
$router->register('POST', '/api/runner/jobs/{id:\d+}/result',       [$runnerHandler, 'result'],   null);
$router->register('GET',  '/api/runner/live',                       [$runnerHandler, 'live'],     null);

// Phones reach the Whity desktop app through this core (whity-desktop ADR 0006,
// WHIT-1672): pairing by a one-time code, end-to-end encrypted frames relayed
// for five minutes, and a content-free wake-up push. Self-scoped like the
// push-device routes: the handler tells a desktop (device token) from a phone
// (a person's sign-in session) and binds every row to them.
$remoteHandler = new \Whity\Api\RemoteApiHandler(
    $tokenValidator,
    new \Whity\Core\Remote\RemoteRelay($db->getPdo()),
    $db->getPdo(),
    \Whity\Core\Notification\Push\Native\NativePush::fromEnv($db->getPdo(), $_ENV, $logger),
    $realtimeHub,
    rtrim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/') . '/.well-known/mercure',
    null,
    $logger,
    \Whity\Core\Remote\WaitingPlaces::fromEnv($db->getPdo(), $_ENV)->take(...),
    new DatabaseSharedStore($db->getPdo(), relaxedCounterCommits: true),
);
$router->register('POST',   '/api/remote/desktop/codes',                 [$remoteHandler, 'storeCode'],       null);
$router->register('GET',    '/api/remote/desktop/pairings',              [$remoteHandler, 'desktopPairings'], null);
$router->register('POST',   '/api/remote/desktop/pairings/{id}/confirm', [$remoteHandler, 'confirm'],         null);
$router->register('DELETE', '/api/remote/desktop/pairings/{id}',         [$remoteHandler, 'desktopRemove'],   null);
$router->register('POST',   '/api/remote/desktop/push',                  [$remoteHandler, 'wake'],            null);
$router->register('POST',   '/api/remote/phone/pairings',                [$remoteHandler, 'pair'],            null);
$router->register('GET',    '/api/remote/phone/pairings',                [$remoteHandler, 'phonePairings'],   null);
$router->register('DELETE', '/api/remote/phone/pairings/{id}',           [$remoteHandler, 'phoneRemove'],     null);
$router->register('POST',   '/api/remote/frames',                        [$remoteHandler, 'postFrame'],       null);
$router->register('GET',    '/api/remote/frames',                        [$remoteHandler, 'frames'],          null);
$router->register('GET',    '/api/remote/subscribe',                     [$remoteHandler, 'subscribe'],       null);
// Each person's status and keywords (WHIT-1499).
$chatPersonal = new \Whity\Core\Chat\ChatPersonal($db->getPdo(), new \Whity\Core\Delegation\AwayService($db->getPdo()));
$chatService = new \Whity\Core\Chat\ChatService($chatRepository, new \Whity\Core\Chat\ChatPushNotifier(
    $notificationDispatcher,
    $chatRepository,
    new \Whity\Core\Notification\Push\PushSubscriptionRepository($db->getPdo()),
    $chatStore,
    $logger,
    null,
    $chatPersonal,
    new \Whity\Core\Chat\ChatGuestPush($db->getPdo(), \Whity\Core\Notification\Push\Native\NativePush::fromEnv($db->getPdo(), $_ENV, $logger), $logger),
), $chatStore, new \Whity\Core\Chat\ChatAttachments($db->getPdo(), $storageDriver), new \Whity\Core\Chat\ChatBlocks($db->getPdo(), $chatRecordAccess), $chatRecordAccess, $realtimeHub,
    // Whoever may change the workspace's settings looks after its channels (WC.3).
    static fn (int $tenantId, int $profileId): bool => $permissionResolver->hasPermission($profileId, $tenantId, CorePermissions::SETTINGS_WRITE),
    // What a link is about: the page's title and picture, or a Whity record's card (WHIT-1502).
    new \Whity\Core\Chat\ChatLinks(
        $db->getPdo(),
        new \Whity\Core\Settings\TenantSettingsRepository($db->getPdo()),
        new \Whity\Core\Chat\ChatRecordLinks($db->getPdo(), $chatRecordAccess, $frontendUrls->base(), $branchedInvoices, $branchedPlaces),
        $queueService,
        $chatStore,
        $storageDriver,
    ));
// Search in every chat, and the threads a person follows (WHIT-1498).
$chatSearch = new \Whity\Core\Chat\ChatSearch($db->getPdo(), $chatService);
$chatThreads = new \Whity\Core\Chat\ChatThreads($db->getPdo(), $chatService, $chatRepository);
// One chat (UC.1, WHIT-1093): team chats and, for people with messages.read,
// the customer conversations, in one list with each person's pins.
$chatHandler = new \Whity\Api\ChatApiHandler(
    $chatService,
    new \Whity\Core\Chat\ChatInbox($db->getPdo(), $chatService),
    $permissionResolver,
    new \Whity\Core\Chat\ChatBots($db->getPdo()),
    new \Whity\Core\Chat\ChatBlocking($db->getPdo()),
    // UC.5 (WHIT-1106): booking times, forms and payment links in customer chats.
    new \Whity\Core\Chat\CustomerBlocks(
        $db->getPdo(),
        $publicFormLink,
        $frontendUrls->base(),
        static fn (int $tenantId): array => $settingsService->effective($tenantId),
    ),
    $messagingService,
    $realtimeHub,
    new \Whity\Core\Chat\ChatChannels(
        $chatService,
        new \Whity\Core\Chat\ChannelRepository($db->getPdo(), $chatRepository),
        new \Whity\Core\Settings\TenantSettingsRepository($db->getPdo()),
        static fn (int $tenantId): string => (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::LOCALE] ?? 'en'),
    ),
    $chatSearch,
    $chatThreads,
    $chatPersonal,
    // Saved messages, reminders, send later and drafts (WHIT-1500).
    new \Whity\Core\Chat\ChatLater($db->getPdo(), $chatService, $notificationDispatcher, $logger),
    // Commands that plugins add (WHIT-1503).
    new \Whity\Core\Chat\ChatCommands($pluginLoader, $roleChecker),
    // The plugin topics a person's live-updates token opens (#2862).
    $pluginLiveTopics,
);
// Whity's own events in the channels that asked for them (WHIT-1504), from the outbox.
$chatEventPosts = new \Whity\Core\Chat\ChatEventPosts($db->getPdo(), $chatService, $chatRecordAccess, $chatStore, $auditLogger);
foreach (\Whity\Core\Events\PublicEvents::ALL as $publicEventName => $publicEvent) {
    $hookManager->listen($publicEvent['hook'], static function (array $data, array $context) use ($chatEventPosts, $publicEventName): array {
        $chatEventPosts->happened($publicEventName, $data, (string) ($context['event_id'] ?? ''));

        return $data;
    });
}
// Incoming webhooks: other programs post to a channel (WHIT-1501).
$chatWebhooksHandler = new \Whity\Api\ChatWebhooksApiHandler(
    new \Whity\Core\Chat\ChatWebhooks($db->getPdo(), $chatService, $auditLogger),
    $chatRepository,
    $chatStore,
    $chatEventPosts,
);
$router->register('GET',    '/api/chat/chats/{id:\d+}/events',                  [$chatWebhooksHandler, 'events'],  null);
$router->register('PUT',    '/api/chat/chats/{id:\d+}/events',                  [$chatWebhooksHandler, 'events'],  null);
$router->register('GET',    '/api/chat/chats/{id:\d+}/webhooks',                [$chatWebhooksHandler, 'list'],    null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/webhooks',                [$chatWebhooksHandler, 'create'],  null);
$router->register('DELETE', '/api/chat/chats/{id:\d+}/webhooks/{webhook:\d+}',  [$chatWebhooksHandler, 'delete'],  null);
$router->register('POST',   '/api/public/chat-webhooks/{secret}',               [$chatWebhooksHandler, 'receive'], null);
$router->register('GET',    '/api/chat/search',                                 [$chatHandler, 'searchEverywhere'], null);
$router->register('GET',    '/api/chat/threads',                                [$chatHandler, 'threads'],       null);
$router->register('GET',    '/api/chat/later',                                  [$chatHandler, 'later'],         null);
$router->register('POST',   '/api/chat/reminders',                              [$chatHandler, 'reminders'],     null);
$router->register('PATCH',  '/api/chat/reminders/{id:\d+}',                     [$chatHandler, 'reminders'],     null);
$router->register('DELETE', '/api/chat/reminders/{id:\d+}',                     [$chatHandler, 'reminders'],     null);
$router->register('GET',    '/api/chat/commands',                               [$chatHandler, 'commands'],      null);
$router->register('PUT',    '/api/chat/messages/{id:\d+}/saved',                [$chatHandler, 'saveMessage'],   null);
$router->register('DELETE', '/api/chat/messages/{id:\d+}/saved',                [$chatHandler, 'saveMessage'],   null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/scheduled',               [$chatHandler, 'schedule'],      null);
$router->register('PATCH',  '/api/chat/scheduled/{id:\d+}',                     [$chatHandler, 'scheduled'],     null);
$router->register('DELETE', '/api/chat/scheduled/{id:\d+}',                     [$chatHandler, 'scheduled'],     null);
$router->register('POST',   '/api/chat/scheduled/{id:\d+}/send',                [$chatHandler, 'sendScheduled'], null);
$router->register('PUT',    '/api/chat/chats/{id:\d+}/draft',                   [$chatHandler, 'draft'],         null);
$router->register('PUT',    '/api/chat/messages/{id:\d+}/follow',               [$chatHandler, 'followThread'],  null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/thread-read',          [$chatHandler, 'readThread'],    null);
$router->register('DELETE', '/api/chat/messages/{id:\d+}/preview',              [$chatHandler, 'removePreview'], null);
$router->register('GET',    '/api/chat/link-pictures/{hash:[0-9a-f]{64}}',      [$chatHandler, 'linkPicture'],   null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/unread',               [$chatHandler, 'markUnread'],    null);
$router->register('GET',    '/api/chat/inbox',                                  [$chatHandler, 'inbox'],         null);
$router->register('POST',   '/api/chat/inbox/{id:\d+}/pin',                     [$chatHandler, 'pin'],           null);
$router->register('POST',   '/api/chat/inbox/{id:\d+}/read',                    [$chatHandler, 'readCustomer'],  null);
// Mute, blocking and bots (UC.4, UC.8, UC.12; WHIT-1097). Blocking and bots
// need messages.manage, checked in the handler like the rest of Chat.
$router->register('GET',    '/api/chat/inbox/{id:\d+}/block-options',           [$chatHandler, 'customerBlockOptions'], null);
$router->register('POST',   '/api/chat/inbox/{id:\d+}/send-block',              [$chatHandler, 'sendCustomerBlock'],    null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/forward',              [$chatHandler, 'forward'],       null);
$router->register('POST',   '/api/chat/inbox/{id:\d+}/mute',                    [$chatHandler, 'mute'],          null);
$router->register('PUT',    '/api/chat/inbox/{id:\d+}/notify',                  [$chatHandler, 'notify'],        null);
$router->register('PUT',    '/api/chat/status',                                 [$chatHandler, 'status'],        null);
$router->register('DELETE', '/api/chat/status',                                 [$chatHandler, 'status'],        null);
$router->register('GET',    '/api/chat/keywords',                               [$chatHandler, 'keywords'],      null);
$router->register('PUT',    '/api/chat/keywords',                               [$chatHandler, 'keywords'],      null);
$router->register('GET',    '/api/chat/inbox/{id:\d+}/block',                   [$chatHandler, 'blockStatus'],   null);
$router->register('POST',   '/api/chat/inbox/{id:\d+}/block',                   [$chatHandler, 'block'],         null);
$router->register('GET',    '/api/chat/blocked',                                [$chatHandler, 'blocked'],       null);
$router->register('DELETE', '/api/chat/blocked/{id:\d+}',                       [$chatHandler, 'unblock'],       null);
$router->register('GET',    '/api/chat/bots',                                   [$chatHandler, 'bots'],          null);
$router->register('PUT',    '/api/chat/bots/{kind:[a-z]+}',                     [$chatHandler, 'bots'],          null);
$router->register('GET',    '/api/chat/chats',                                  [$chatHandler, 'list'],          null);
$router->register('POST',   '/api/chat/chats',                                  [$chatHandler, 'create'],        null);
// Channels (design section 47 §5, WHIT-1496): staff find, read and join public
// ones; looking after one is checked in ChatChannels.
$router->register('GET',    '/api/chat/channels',                               [$chatHandler, 'browseChannels'], null);
$router->register('PUT',    '/api/chat/channels/settings',                      [$chatHandler, 'channelSettings'], null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/join',                    [$chatHandler, 'joinChannel'],   null);
// Merge map C2: "Discuss in chat" opens the record's one chat, or starts it.
$router->register('POST',   '/api/chat/chats/discuss',                          [$chatHandler, 'discuss'],       null);
$router->register('GET',    '/api/chat/chats/{id:\d+}',                         [$chatHandler, 'show'],          null);
$router->register('PATCH',  '/api/chat/chats/{id:\d+}',                         [$chatHandler, 'update'],        null);
$router->register('GET',    '/api/chat/chats/{id:\d+}/messages',                [$chatHandler, 'messages'],      null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/messages',                [$chatHandler, 'post'],          null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/proposals',               [$chatHandler, 'shareProposal'], null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/read',                    [$chatHandler, 'markRead'],      null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/focus',                   [$chatHandler, 'focus'],         null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/members',                 [$chatHandler, 'addMember'],     null);
$router->register('DELETE', '/api/chat/chats/{id:\d+}/members/{member:\d+}',    [$chatHandler, 'removeMember'],  null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/approve',              [$chatHandler, 'approve'],       null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/decline',              [$chatHandler, 'decline'],       null);
// The parts of a message (UC.6-UC.12, WHIT-1094): replies, threads, reactions,
// pins, edit and delete your own, search, seen and typing. Ungated like the
// rest of Chat: membership is the check, in ChatService.
$router->register('PATCH',  '/api/chat/messages/{id:\d+}',                      [$chatHandler, 'edit'],          null);
$router->register('DELETE', '/api/chat/messages/{id:\d+}',                      [$chatHandler, 'deleteMessage'], null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/reactions',            [$chatHandler, 'react'],         null);
$router->register('POST',   '/api/chat/messages/{id:\d+}/pin',                  [$chatHandler, 'pinMessage'],    null);
$router->register('GET',    '/api/chat/messages/{id:\d+}/thread',               [$chatHandler, 'thread'],        null);
$router->register('GET',    '/api/chat/chats/{id:\d+}/search',                  [$chatHandler, 'search'],        null);
$router->register('GET',    '/api/chat/chats/{id:\d+}/state',                   [$chatHandler, 'state'],         null);
$router->register('POST',   '/api/chat/chats/{id:\d+}/typing',                  [$chatHandler, 'typing'],        null);
// Blocks inside messages (UC.5, WHIT-1096): polls and Whity records.
$router->register('POST',   '/api/chat/messages/{id:\d+}/vote',                 [$chatHandler, 'vote'],          null);
$router->register('GET',    '/api/chat/records',                                [$chatHandler, 'records'],       null);
// Files, photos and voice (UC.10, WHIT-1095): upload to a chat, then send.
$router->register('POST',   '/api/chat/chats/{id:\d+}/attachments',             [$chatHandler, 'upload'],        null);
$router->register('GET',    '/api/chat/chats/{id:\d+}/media',                   [$chatHandler, 'media'],         null);
$router->register('GET',    '/api/chat/attachments/{id:\d+}',                   [$chatHandler, 'file'],          null);
$router->register('PATCH',  '/api/chat/attachments/{id:\d+}',                   [$chatHandler, 'transcribe'],    null);
$router->register('GET',    '/api/chat/preferences',                            [$chatHandler, 'preferences'],   null);
$router->register('PUT',    '/api/chat/preferences',                            [$chatHandler, 'preferences'],   null);
// Live chat (section 47 §4, WHIT-1495): who is active, and the listener's token.
$router->register('POST',   '/api/chat/active',                                 [$chatHandler, 'here'],          null);
$router->register('GET',    '/api/chat/live',                                   [$chatHandler, 'liveToken'],     null);
$router->register('GET',    '/api/chat/directory',                              [$chatHandler, 'directory'],     null);

// Conversations on anything, across workspaces (design 45 §9.1, MK10,
// WHIT-1594): a plugin opens one on an order and brings in the customer and
// the courier; they read and write it at /api/me/conversations, whichever
// workspace they are signed in to. Their own guest row is the whole check.
$chatGuests = new \Whity\Core\Chat\ChatGuests($db->getPdo(), $chatRepository, $chatService);
\Whity\register_service(\Whity\Sdk\Chat\ObjectConversations::class, new \Whity\Core\Chat\HostObjectConversations( // @phpstan-ignore-line
    $chatGuests,
    static fn (string $type): bool => $resourceTypeRegistry->exists($type),
));
$meConversationsHandler = new \Whity\Api\MeConversationsApiHandler($chatGuests);
$router->register('GET',  '/api/me/conversations',                   [$meConversationsHandler, 'list'],     null);
$router->register('GET',  '/api/me/conversations/{id:\d+}',          [$meConversationsHandler, 'show'],     null);
$router->register('GET',  '/api/me/conversations/{id:\d+}/messages', [$meConversationsHandler, 'messages'], null);
$router->register('POST', '/api/me/conversations/{id:\d+}/messages', [$meConversationsHandler, 'post'],     null);
$router->register('POST', '/api/me/conversations/{id:\d+}/read',     [$meConversationsHandler, 'read'],     null);

$meMessagesHandler = new \Whity\Api\MeMessagesApiHandler($messagingService);
$router->register('GET',  '/api/me/messages',            [$meMessagesHandler, 'list'],  null);
$router->register('POST', '/api/me/messages',            [$meMessagesHandler, 'start'], null);
$router->register('GET',  '/api/me/messages/{id:\d+}',   [$meMessagesHandler, 'show'],  null);
$router->register('POST', '/api/me/messages/{id:\d+}',   [$meMessagesHandler, 'send'],  null);

// ── The customer area (WHIT-1416, design section 41) ─────────────────────
// A workspace's customers, signed in, see their own bookings, bills, messages
// and forms at /@handle. The workspace comes from the HANDLE, not the
// session's active workspace, so these paths bypass EnforceTenantIsolation
// (anchored shapes there) and the handler checks the session, an active
// membership in that workspace and confinement itself. Unpermissioned:
// every query is bound to the caller's own contacts (CustomerRecords).
$customerAreaHandler = new \Whity\Api\CustomerAreaApiHandler(
    $requestSession->claims(...),
    $db->getPdo(),
    new \Whity\Core\CustomerArea\CustomerRecords($db->getPdo()),
    $brandingHostRepo,
    $hostResolver,
    $brandingService,
    $settingsService,
    new MembershipRepository($db->getPdo(), $hookManager),
    $signupSettings,
    $customerSignupService,
    $calendarBookingService,
    $salesQuotes,
    $messagingService,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    // SDK 1.174 (WHIT-1424): the plugins' screens for customers, who may see
    // one, and the customer token that opens only customer routes.
    static fn (): array => $pluginLoader->getCustomerScreens(),
    static fn (int $profileId, string $permission, int $tenantId): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
    $jwtParser,
    $proposalAnswers,
    $loyaltyAccounts,
    static fn (int $profileId): string => $requestLanguage->resolve($profileId),
    // WHIT-1542: a customer downloads their own invoice's PDF. A copy that no
    // longer shows it as it stands is made again as the person who issued it.
    static fn (int $tenantId, int $invoiceId, string $lang): ?array => $accountingInvoiceDocuments->forCustomer(
        $tenantId,
        $invoiceId,
        $lang,
        static fn (int $t, int $profileId): ?\Whity\Core\Document\Issuing\ActingAs => $roleChecker->hasPermissionForProfile($profileId, CorePermissions::INVOICES_READ, $t)
            ? new \Whity\Core\Document\Issuing\ActingAs($t, $profileId, static fn (string $permission): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $t))
            : null,
    ),
    $loyalty->wallets,
    $issuedCoupons,
    $referrals,
    $salesOrders,
    // WHIT-1745: private chats are made further down, once the plugins' lists are known.
    static function () use (&$customerPrivateChats): \Whity\Api\CustomerPrivateChats {
        return $customerPrivateChats;
    },
);
$router->register('GET', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/private-chats/{rest:[a-z0-9/-]{1,120}}', [$customerAreaHandler, 'privateChat'], null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/private-chats/{rest:[a-z0-9/-]{1,120}}', [$customerAreaHandler, 'privateChat'], null);
$router->register('PATCH', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/private-chats/{rest:[a-z0-9/-]{1,120}}', [$customerAreaHandler, 'privateChat'], null);
$router->register('DELETE', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/private-chats/{rest:[a-z0-9/-]{1,120}}', [$customerAreaHandler, 'privateChat'], null);
$router->register('GET', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/private-chats', [$customerAreaHandler, 'privateChat'], null);
// Who a customer is on a plugin's customer route (SDK 1.174, CA.18).
\Whity\Core\Plugin\PluginCustomerRoutes::useResolver(
    static fn (int $profileId, int $tenantId): bool => $roleChecker->isCustomerOnly($profileId, $tenantId),
    static fn (int $tenantId, int $profileId): array => (new \Whity\Core\CustomerArea\CustomerRecords($db->getPdo()))->contactIds($tenantId, $profileId),
);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/x/{screen:[a-z][a-z0-9-]{0,63}}',       [$customerAreaHandler, 'screen'],            null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/x/{screen:[a-z][a-z0-9-]{0,63}}/token', [$customerAreaHandler, 'screenToken'],       null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}',                                        [$customerAreaHandler, 'area'],              null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/join',                               [$customerAreaHandler, 'join'],              null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/home',                               [$customerAreaHandler, 'home'],              null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bookings',                           [$customerAreaHandler, 'bookings'],          null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bookings/{id:\d+}',                  [$customerAreaHandler, 'booking'],           null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bookings/{id:\d+}/slots',            [$customerAreaHandler, 'bookingSlots'],      null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bookings/{id:\d+}/move',             [$customerAreaHandler, 'moveBooking'],       null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bookings/{id:\d+}/cancel',           [$customerAreaHandler, 'cancelBooking'],     null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills',                              [$customerAreaHandler, 'bills'],             null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/quotes/{id:\d+}',              [$customerAreaHandler, 'quote'],             null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/orders/{id:\d+}',              [$customerAreaHandler, 'order'],             null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/quotes/{id:\d+}/accept',       [$customerAreaHandler, 'acceptQuote'],       null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/quotes/{id:\d+}/decline',      [$customerAreaHandler, 'declineQuote'],      null);
$router->register('GET', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/proposals/{id:\d+}', [$customerAreaHandler, 'proposal'], null);
$router->register('GET', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/proposals/{id:\d+}/pdf', [$customerAreaHandler, 'proposalPdf'], null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/proposals/{id:\d+}/phases/{phaseId:\d+}/accept', [$customerAreaHandler, 'acceptPhase'], null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/proposals/{id:\d+}/phases/{phaseId:\d+}/decline', [$customerAreaHandler, 'declinePhase'], null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/invoices/{id:\d+}',            [$customerAreaHandler, 'invoice'],           null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/invoices/{id:\d+}/pdf',        [$customerAreaHandler, 'invoicePdf'],        null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/receipts/{id:\d+}',            [$customerAreaHandler, 'receipt'],           null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/messages',                           [$customerAreaHandler, 'conversations'],     null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/messages',                           [$customerAreaHandler, 'startConversation'], null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/messages/{id:\d+}',                  [$customerAreaHandler, 'conversation'],      null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/messages/{id:\d+}',                  [$customerAreaHandler, 'sendMessage'],       null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/loyalty',                            [$customerAreaHandler, 'loyalty'],           null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/loyalty/{id:\d+}/join',             [$customerAreaHandler, 'joinLoyalty'],       null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/loyalty/wallet',                     [$customerAreaHandler, 'loyaltyWallet'],     null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/loyalty/code',                       [$customerAreaHandler, 'newLoyaltyCode'],    null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/coupons',                            [$customerAreaHandler, 'coupons'],           null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/referral',                           [$customerAreaHandler, 'referral'],          null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/referral/open',                      [$customerAreaHandler, 'openReferral'],      null);
$router->register('GET',  '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/account',                            [$customerAreaHandler, 'account'],           null);
$router->register('POST', '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/leave',                              [$customerAreaHandler, 'leave'],             null);
// ── One customer across workspaces (WHIT-1593, design section 45 §5) ─────
// A person's platforms, My orders across vendors, consents and export. The
// /api/me routes are unpermissioned: every read is bound to the caller's own
// profile and the workspaces they are a member of (CustomerReach). A customer
// of a workspace on a platform becomes the platform's customer too.
$platformCustomers = new \Whity\Core\Customers\PlatformCustomers($inventoryDb);
$customerRecords = new \Whity\Core\CustomerArea\CustomerRecords($db->getPdo());
$customerReach = new \Whity\Core\Customers\CustomerReach($db->getPdo(), $platformCustomers, $settingsService);
$customerConsents = new \Whity\Core\Customers\CustomerConsents(
    $inventoryDb,
    $platformCustomers,
    new \Whity\Core\Customers\ConsentPurposes(static fn (int $tenantId): array => $pluginLoader->getConsentPurposes($tenantId)),
    $customerRecords,
    $hookManager,
);
(new \Whity\Core\Customers\PlatformCustomerJoiner($platformCustomers, $hookManager))->register();
\Whity\register_service(\Whity\Sdk\Customers\Consents::class, new \Whity\Core\Customers\Host\HostConsents($customerConsents, $platformCustomers)); // @phpstan-ignore-line
$meCustomerHandler = new \Whity\Api\MeCustomerApiHandler(
    $requestSession->claims(...),
    $customerReach,
    new \Whity\Core\Customers\MyOrders($customerReach, $customerRecords),
    $customerConsents,
    new \Whity\Core\Customers\CustomerExport($inventoryDb, $customerReach, $customerRecords, $customerConsents, new \Whity\Core\Chat\PrivateChats\PrivateChatOwnWords($db->getPdo())),
    new DatabaseSharedStore($db->getPdo()),
);
$router->register('GET',  '/api/me/platforms', [$meCustomerHandler, 'platforms'], null);
$router->register('GET',  '/api/me/orders',    [$meCustomerHandler, 'orders'],    null);
$router->register('GET',  '/api/me/consents',  [$meCustomerHandler, 'consents'],  null);
$router->register('POST', '/api/me/consents',  [$meCustomerHandler, 'answer'],    null);
$router->register('GET',  '/api/me/export',    [$meCustomerHandler, 'export'],    null);
$platformCustomersHandler = new \Whity\Api\PlatformCustomersApiHandler($platforms, $platformCustomers);
$router->register('GET',  '/api/platform/customers', [$platformCustomersHandler, 'list'], null, null, CorePermissions::PLATFORM_READ);
// Invite to their account (WHIT-1428, design section 41 Q4): staff invite a
// contact to the customer area, whatever the public sign-up mode.
$contactInviteHandler = new \Whity\Api\ContactInviteApiHandler(
    $contactRepository,
    $invitationService,
    new \Whity\Core\CustomerArea\CustomerAccountInviteMailer($brandedEmailSender, $invitationUrlBase),
    $signupSettings,
    $customerSafeRoles,
    $settingsService,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    static fn (int $tenantId): ?string => $brandingHostRepo->findNameById($tenantId),
    new \Whity\Core\Signup\DefaultCustomerRole($db->getPdo()),
);
$router->register('POST', '/api/contacts/{id:\d+}/invite', [$contactInviteHandler, 'invite'], null, null, CorePermissions::CONTACTS_WRITE);
// Settings › Customer area (CA.22), in the session's own workspace.
$customerAreaSettingsHandler = new \Whity\Api\CustomerAreaSettingsApiHandler(
    $settingsService,
    static fn (int $tenantId): ?string => $brandingHostRepo->findSlugById($tenantId),
    // WHIT-1438 (Q8): plugin screens' switches, and giving customers a screen.
    static fn (): array => $pluginLoader->getCustomerScreens(),
    new \Whity\Core\CustomerArea\CustomerScreenAccess($db->getPdo(), $roleChecker, $signupSettings, $hookManager),
    $roleGrantGuard,
);
$router->register('GET', '/api/settings/customer-area', [$customerAreaSettingsHandler, 'show'],   null, null, CorePermissions::SETTINGS_READ);
$router->register('PUT', '/api/settings/customer-area', [$customerAreaSettingsHandler, 'update'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST', '/api/settings/customer-area/screens/{screen:[a-z][a-z0-9-]{0,63}}/grant', [$customerAreaSettingsHandler, 'grant'], null, null, CorePermissions::ROLES_WRITE);

// Public: web chat for visitors, and the providers' inbound webhook. Both find the
// workspace from its slug; each path is listed in EnforceTenantIsolation one by one.
$publicChatHandler = new \Whity\Api\PublicChatApiHandler(
    $db->getPdo(),
    $messagingService,
    $messagingSettings,
    $brandingHostRepo,
    $hostResolver,
    $publicFormBotCheck,
    new DatabaseSharedStore($db->getPdo()),
    hash('sha256', 'whity.webchat.ip|' . $jwtSecret),
    $brandingService,
);
$router->register('GET',  '/api/public/chat/{workspace}',               [$publicChatHandler, 'info'],  null);
$router->register('POST', '/api/public/chat/{workspace}/conversations', [$publicChatHandler, 'start'], null);
$router->register('POST', '/api/public/chat/{workspace}/messages',      [$publicChatHandler, 'send'],  null);
$router->register('GET',  '/api/public/chat/{workspace}/messages',      [$publicChatHandler, 'poll'],  null);
$inboundMessagesHandler = new \Whity\Api\InboundMessagesApiHandler(
    $messagingService,
    $brandingHostRepo,
    new DatabaseSharedStore($db->getPdo()),
);
$router->register('POST', '/api/public/messages/inbound/{channel}/{workspace}', [$inboundMessagesHandler, 'receive'], null);
// The website (WS.5, section 29): the plans whity.dev shows and its contact form.
// CORS for both is WebsiteCors's, set where the request starts below.
$publicPlansHandler = new \Whity\Api\PublicPlansApiHandler(
    new \Whity\Core\Plan\WebsitePlans($db->getPdo()),
    $globalSettingsRepository,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
);
$router->register('GET', '/api/public/plans', [$publicPlansHandler, 'index'], null);
$publicContactHandler = new \Whity\Api\PublicContactApiHandler(
    $messagingService,
    $brandingHostRepo,
    $globalSettingsRepository,
    new DatabaseSharedStore($db->getPdo()),
    static fn (string $name, array $payload, array $opts): ?int => $queueService->dispatch($name, $payload, $opts),
);
$router->register('POST', '/api/public/contact', [$publicContactHandler, 'send'], null);

// ── Report a problem (WHIT-2180) ───────────────────────────────────────────
// For people only: no route is a tool, and the handler refuses agents, AI apps
// and API keys. The person's own routes carry no permission: each finds only
// reports they sent themselves.
$problemReports = new \Whity\Core\ProblemReports\ProblemReports(
    $db->getPdo(),
    $storageDriver,
    static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
);
// Read when a report comes in, not at start: it is every text of the screens.
$problemReportFacts = new \Whity\Core\ProblemReports\ReportFacts(static function (string $domain, string $key): bool {
    static $texts = null;
    $texts ??= (new \Whity\Core\i18n\TranslationCatalog(dirname(__DIR__)))->read();

    return isset($texts[$domain][$key]);
});
$problemReportNotices = new \Whity\Core\ProblemReports\ProblemReportNotices(
    $db->getPdo(),
    $notificationDispatcher,
    new \Whity\Core\Mail\WorkspaceRecipients($db->getPdo(), $roleChecker),
    $brandedEmailSender,
);
$problemReportsHandler = new \Whity\Api\ProblemReportsApiHandler(
    $db->getPdo(),
    $problemReports,
    $problemReportFacts,
    $problemReportNotices,
    $roleChecker,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
);
$router->register('POST',   '/api/me/problem-reports',                        [$problemReportsHandler, 'send'],      null);
$router->register('GET',    '/api/me/problem-reports/{number:\d+}',           [$problemReportsHandler, 'mine'],      null);
$router->register('DELETE', '/api/me/problem-reports/{number:\d+}',           [$problemReportsHandler, 'delete'],    null);
$router->register('GET',    '/api/me/problem-reports/{number:\d+}/picture',   [$problemReportsHandler, 'myPicture'], null);
$router->register('POST',   '/api/me/problem-reports/{number:\d+}/answers',   [$problemReportsHandler, 'writeBack'], null);
$router->register('POST',   '/api/me/problem-reports/{number:\d+}/close',     [$problemReportsHandler, 'worksNow'],  null);
$router->register('GET',    '/api/problem-reports',                           [$problemReportsHandler, 'list'],             null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('GET',    '/api/problem-reports/count',                     [$problemReportsHandler, 'count'],            null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('GET',    '/api/problem-reports/{number:\d+}',              [$problemReportsHandler, 'show'],             null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('PATCH',  '/api/problem-reports/{number:\d+}',              [$problemReportsHandler, 'change'],           null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('GET',    '/api/problem-reports/{number:\d+}/picture',      [$problemReportsHandler, 'showPicture'],      null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('POST',   '/api/problem-reports/{number:\d+}/answers',      [$problemReportsHandler, 'answer'],           null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('GET',    '/api/problem-reports/{number:\d+}/passing-on',   [$problemReportsHandler, 'previewPassingOn'], null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
$router->register('POST',   '/api/problem-reports/{number:\d+}/passing-on',   [$problemReportsHandler, 'passOn'],           null, null, CorePermissions::PROBLEM_REPORTS_MANAGE);
// The platform administrators: only what an admin passed on. The handler also asks for the system workspace.
$router->register('GET',    '/api/passed-on-problem-reports',                  [$problemReportsHandler, 'listPassedOn'],        null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',    '/api/passed-on-problem-reports/{id:\d+}',         [$problemReportsHandler, 'showPassedOn'],        null, null, CorePermissions::SETTINGS_MANAGE);
$router->register('GET',    '/api/passed-on-problem-reports/{id:\d+}/picture', [$problemReportsHandler, 'showPassedOnPicture'], null, null, CorePermissions::SETTINGS_MANAGE);
// UNAUTHENTICATED: the workspace comes from the page, looked up as that page
// looks it up, or from the site's own address; never from the body.
$publicProblemReportsHandler = new \Whity\Api\PublicProblemReportsApiHandler(
    new \Whity\Core\ProblemReports\PublicPageWorkspace(
        [
            'form' => static function (string $key) use ($formRepository): ?int {
                $form = $formRepository->findByPublicSlug($key);

                return $form !== null && \Whity\Core\Form\PublicFormLink::servesPublicly($form) ? (int) $form['tenant_id'] : null;
            },
            'verify' => static fn (string $key): ?int => $documentQrTokenRepository->findByToken($key)['tenant_id'] ?? null,
            'manage-booking' => static fn (string $key): ?int => (new \Whity\Core\Calendar\ManageLinks($db->getPdo()))->find($key, $calendarBookingService->now())[0] ?? null,
            'waitlist-offer' => static fn (string $key): ?int => $calendarBookingService->waitlist()->workspaceOf($key),
            'quote' => static fn (string $key): ?int => $salesQuotes->byToken($key)['tenant_id'] ?? null,
            'proposal' => static fn (string $key): ?int => $proposalAnswers->byToken($key)['tenant_id'] ?? null,
            'proposal-scope' => static fn (string $key): ?int => $proposalAnswers->byToken($key, true)['tenant_id'] ?? null,
            'proposal-questions' => static fn (string $key): ?int => $proposalSetups->byToken($key)['tenant_id'] ?? null,
        ],
        [
            'booking' => static fn (int $tenantId): bool => $calendarBookingService->settingsFor($tenantId)->bookingPageEnabled,
            'menu' => static fn (int $tenantId): bool => ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::CATALOGUE_MENU_PAGE_ENABLED] ?? 'false') === 'true',
            'chat' => static fn (int $tenantId): bool => (bool) $messagingSettings->get($tenantId)['webchat_enabled'],
            'join' => static fn (int $tenantId): bool => $signupSettings->get($tenantId)['mode'] !== \Whity\Core\Signup\WorkspaceSignupSettings::MODE_OFF,
            'customer-area' => static fn (int $tenantId): bool => ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::CUSTOMER_AREA_ENABLED] ?? 'true') === 'true',
        ],
        $brandingHostRepo->findIdBySlug(...),
        $hostResolver->resolveTenantIdByHost(...),
    ),
    $problemReports,
    $problemReportFacts,
    $problemReportNotices,
    $publicFormBotCheck,
    new DatabaseSharedStore($db->getPdo()),
);
$router->register('POST', '/api/public/problem-reports', [$publicProblemReportsHandler, 'send'], null);
$router->register('POST', '/api/public/problem-reports/{page:[a-z-]{1,30}}/{key:[A-Za-z0-9_-]{1,255}}', [$publicProblemReportsHandler, 'send'], null);

$workspaceSignupHandler =new \Whity\Api\WorkspaceSignupApiHandler(
    $db->getPdo(),
    $roleChecker,
    $signupSettings,
    $customerSafeRoles,
    $customerSignupService,
    $auditLogger,
    $publicFormBotCheck,
    $joinProviders,
    new \Whity\Core\Signup\JoinDecisionMailer($brandedEmailSender, $frontendUrls->linkOrPath(\Whity\Core\Http\FrontendUrls::SSO_LOGIN)),
    $customerSignupRoutes,
    $documentRouter,
);
$router->register('GET',  '/api/signup/settings',                   [$workspaceSignupHandler, 'getSettings'],    null, null, CorePermissions::SIGNUP_MANAGE);
$router->register('PUT',  '/api/signup/settings',                   [$workspaceSignupHandler, 'updateSettings'], null, null, CorePermissions::SIGNUP_MANAGE);
$router->register('GET',  '/api/signup/requests',                   [$workspaceSignupHandler, 'listRequests'],   null, null, CorePermissions::SIGNUP_MANAGE);
$router->register('POST', '/api/signup/requests/{id:\d+}/approve',  [$workspaceSignupHandler, 'approve'],        null, null, CorePermissions::SIGNUP_MANAGE);
$router->register('POST', '/api/signup/requests/{id:\d+}/reject',   [$workspaceSignupHandler, 'reject'],         null, null, CorePermissions::SIGNUP_MANAGE);
// #1872 (WHIT-996): customers invite their own team, when Settings > Sign-up
// allows it. No permission: the handler admits only a person who is ONLY a
// customer here, invites into their own role as a customer, and is
// rate-limited. Plugins may refuse or annotate (membership.customer_inviting).
$teamInvitationsHandler = new \Whity\Api\TeamInvitationsApiHandler(
    $db->getPdo(),
    $invitationService,
    $roleChecker,
    $signupSettings,
    $customerSafeRoles,
    $auditLogger,
    new DatabaseSharedStore($db->getPdo()),
    $settingsService,
    $hookManager,
    $invitationMailer
);
$router->register('GET',    '/api/team-invitations',          [$teamInvitationsHandler, 'list'],   null);
$router->register('POST',   '/api/team-invitations',          [$teamInvitationsHandler, 'create'], null);
$router->register('DELETE', '/api/team-invitations/{id:\d+}', [$teamInvitationsHandler, 'revoke'], null);

// 13c-ter. UI display preferences (#1068) — public GET /api/v1/ui/preferences.
// Registered here rather than beside the settings routes because it resolves
// its tenant exactly as branding does (JWT context, else request host, else the
// global layer) and so needs the $hostResolver built just above.
//
// UNGATED, and that is the point of it existing separately from
// /api/v1/settings: `settings:read` is an administrative right, and a
// preference about how every screen renders has to reach every reader,
// including the ones who will never open the settings console. The payload is
// one boolean about presentation and carries no tenant data.
$uiPreferencesHandler = new \Whity\Api\UiPreferencesApiHandler($settingsService, $hostResolver, $jwtParser);
$router->register('GET', '/api/ui/preferences', [$uiPreferencesHandler, 'get'], null, null, null);

// 12b. Theme Override API (WC-242) — public GET, unauthenticated by design
// (like branding, called on every page load before login is even possible).
// The handler enforces whatever permission the contributing plugin's OWN
// route declares internally and always degrades to {"data": {}} rather than
// erroring, so this route itself is unprotected at the router level.
$themeHandler = new \Whity\Api\ThemeApiHandler($pluginLoader, $roleChecker);
$router->register('GET', '/api/theme', [$themeHandler, 'get'], null, null, null);
// WHIT-1225: the themes a workspace can choose, and importing a theme file.
// Choosing one is the branding_theme setting (PATCH /api/settings).
$themesHandler = new \Whity\Api\ThemesApiHandler(
    new \Whity\Core\Theme\ThemeRepository($db->getPdo()),
    $settingsService,
    static fn (): array => $pluginLoader->getPluginThemes(),
    $skinLibrary,
);
$router->register('GET',    '/api/themes',            [$themesHandler, 'list'],   null, null, CorePermissions::SETTINGS_READ);
$router->register('GET',    '/api/themes/export',     [$themesHandler, 'export'], null, null, CorePermissions::SETTINGS_READ);
$router->register('GET',    '/api/themes/export/tokens', [$themesHandler, 'exportTokens'], null, null, CorePermissions::SETTINGS_READ);
$router->register('POST',   '/api/themes/tokens',     [$themesHandler, 'tokens'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/themes',            [$themesHandler, 'import'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/themes/convert',    [$themesHandler, 'convert'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/themes/preview',    [$themesHandler, 'preview'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('POST',   '/api/themes/compare',    [$themesHandler, 'compare'], null, null, CorePermissions::SETTINGS_READ);
$router->register('POST',   '/api/themes/package',    [$themesHandler, 'package'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('GET',    '/api/themes/{themeId}',  [$themesHandler, 'show'],   null, null, CorePermissions::SETTINGS_READ);
$router->register('GET',    '/api/themes/{themeId}/versions', [$themesHandler, 'versions'], null, null, CorePermissions::SETTINGS_READ);
$router->register('GET',    '/api/themes/{themeId}/versions/{version}', [$themesHandler, 'version'], null, null, CorePermissions::SETTINGS_READ);
$router->register('POST',   '/api/themes/{themeId}/versions/{version}/restore', [$themesHandler, 'restore'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('DELETE', '/api/themes/{themeId}',  [$themesHandler, 'delete'], null, null, CorePermissions::SETTINGS_WRITE);

// 13c-bis. Register the pending-registration review API (WC-235). Gated on
// registrations:approve (6th positional arg) AND — inside the handler — on the
// SYSTEM tenant (id 0): approving a registration activates another tenant's
// owner, a platform operation a regular tenant admin must never perform. Active
// only matters when ADMIN_APPROVAL_ENFORCED is on; the routes are always wired.
$registrationsHandler = new \Whity\Api\RegistrationsApiHandler($db->getPdo(), $roleChecker, $hookManager);
$router->register('GET',  '/api/registrations/pending',      [$registrationsHandler, 'listPending'], null, null, CorePermissions::REGISTRATIONS_APPROVE);
$router->register('POST', '/api/registrations/{id}/approve', [$registrationsHandler, 'approve'],     null, null, CorePermissions::REGISTRATIONS_APPROVE);
$router->register('POST', '/api/registrations/{id}/reject',  [$registrationsHandler, 'reject'],      null, null, CorePermissions::REGISTRATIONS_APPROVE);

// 13d. Register the Tenant Email-Domain API (WC-9b87). Admin-gated; tenant-scoped
// in the handler via TenantContext so a caller can only manage its own domains.
$emailDomainHandler = new TenantEmailDomainApiHandler(
    $db->getPdo(),
    new \Whity\Core\Identity\DomainOwnershipVerifier(new \Whity\Core\Identity\SystemDnsTxtResolver()),
    $roleGrantGuard
);
// #990: gated on `email_domains:manage` (6th positional arg; the role stays
// null so RbacMiddleware enforces the permission). Migration 156 grants it to
// every role already holding `auth_providers:manage` — by capability, never by
// role name, so a deployment with a renamed administrative role keeps working.
$router->register('GET',    '/api/email-domains',              [$emailDomainHandler, 'list'],   null, null, \Whity\Core\RBAC\CorePermissions::EMAIL_DOMAINS_MANAGE);
$router->register('POST',   '/api/email-domains',              [$emailDomainHandler, 'create'], null, null, \Whity\Core\RBAC\CorePermissions::EMAIL_DOMAINS_MANAGE);
$router->register('PATCH',  '/api/email-domains/{id:\d+}',     [$emailDomainHandler, 'update'], null, null, \Whity\Core\RBAC\CorePermissions::EMAIL_DOMAINS_MANAGE);
$router->register('POST',   '/api/email-domains/{id:\d+}/verify', [$emailDomainHandler, 'verify'], null, null, \Whity\Core\RBAC\CorePermissions::EMAIL_DOMAINS_MANAGE);
$router->register('DELETE', '/api/email-domains/{id:\d+}',     [$emailDomainHandler, 'delete'], null, null, \Whity\Core\RBAC\CorePermissions::EMAIL_DOMAINS_MANAGE);

// 13e. Register the per-tenant identity-provider (SSO/OIDC) admin API (WC-e6287).
// Gated on auth_providers:manage (6th positional arg; role stays null so
// RbacMiddleware enforces the permission) and tenant-scoped in the handler. The
// client secret is encrypted at rest via the shared EncryptedSecretStore and is
// never returned in a response.
$identityProvidersHandler = new IdentityProvidersApiHandler(
    $db->getPdo(),
    \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
    $auditLogger,
);
$router->register('GET',    '/api/identity-providers',          [$identityProvidersHandler, 'list'],   null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('POST',   '/api/identity-providers',          [$identityProvidersHandler, 'create'], null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('PATCH',  '/api/identity-providers/{id:\d+}', [$identityProvidersHandler, 'update'], null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('DELETE', '/api/identity-providers/{id:\d+}', [$identityProvidersHandler, 'delete'], null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);

// WHIT-1623: Connect to Whity ID. Operator only (checked in the handler too):
// claims the instance's single sign-on client, saves it as the global-trust
// `whity_id` provider and the issuer as a setting, then checks it.
$whityIdConnectionHandler = new \Whity\Api\WhityIdConnectionApiHandler(
    new \Whity\Core\Identity\WhityIdConnector(
        $globalSettingsRepository,
        $secretStore,
        new \Whity\Core\Identity\IdentityProviderRepository($db->getPdo()),
        $mcpOAuthIssuer,
        \Whity\Core\Plugin\Store\WhityStoreConnector::issuersFromEnv()[0] ?? \Whity\Core\Plugin\Store\WhityStoreConnector::DEFAULT_ISSUER,
        (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
        $frontendUrls->base(),
        ($globalSettingsRepository->get(\Whity\Core\Settings\SettingsRegistry::SITE_NAME) ?? '') !== ''
            ? (string) $globalSettingsRepository->get(\Whity\Core\Settings\SettingsRegistry::SITE_NAME)
            : ((string) parse_url((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), PHP_URL_HOST) ?: 'Whity'),
        static fn (string $url, array $params): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postForm($url, $params),
        static fn (string $url, array $payload, array $headers = []): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postJson($url, $payload, $headers),
    ),
    $auditLogger,
);
$router->register('GET',    '/api/whity-id/connection',       [$whityIdConnectionHandler, 'status'],     null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('POST',   '/api/whity-id/connect',          [$whityIdConnectionHandler, 'connect'],    null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('POST',   '/api/whity-id/connect/complete', [$whityIdConnectionHandler, 'complete'],   null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('POST',   '/api/whity-id/check',            [$whityIdConnectionHandler, 'check'],      null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);
$router->register('DELETE', '/api/whity-id/connection',       [$whityIdConnectionHandler, 'disconnect'], null, null, CorePermissions::AUTH_PROVIDERS_MANAGE);

// 13f. Federated sign-in ("Sign in with Google") over OIDC (WC-ae16). Two PUBLIC
// GET routes (unauthenticated by design; a pre-login user has no session). GET is
// CSRF-exempt; `state` is the CSRF defense. The engine's outbound fetches use the
// SSRF-guarded HttpFetcher; JWKS are cached. The callback resolves the verified
// identity via FederatedIdentityLinker (existing link / link-by-verified-email /
// provision), with anti-takeover refusals (WC-f3b17bd2).
$oidcEngine = new \Whity\Auth\Oidc\OidcEngine(
    new \Whity\Core\Http\HttpFetcher(),
    new \Whity\Auth\Oidc\JwksProvider(
        static fn(string $uri): array => (new \Whity\Core\Http\HttpFetcher())->getJson($uri) ?? []
    ),
    $jwtParser
);
$externalIdentityRepository = new \Whity\Core\Identity\ExternalIdentityRepository($db->getPdo());
// WHIT-2117: a person says yes before an app on their device is signed in.
$appSignInHandler = new \Whity\Api\AppSignInHandler(
    $db->getPdo(),
    $jwtParser,
    new \Whity\Auth\NativeSignInCodes($db->getPdo()),
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    static fn (int $profileId): string => $requestLanguage->resolve($profileId),
    $auditLogger,
    // WHIT-2175: the logo and colour of the site the address stands for.
    brand: $appSignInBrand = static fn (\Whity\Core\Request $request): array => \Whity\Api\AppSignInPage::brand(
        $brandingService,
        $hostResolver->resolveTenantIdByHost(\Whity\Core\Http\RequestHost::fromRequest($request)) ?? 0,
    ),
    settings: $settingsService,
);
$ssoAuthHandler = new \Whity\Api\SsoAuthHandler(
    $oidcEngine,
    new \Whity\Core\Identity\IdentityProviderRepository($db->getPdo()),
    $profileEmailRepository,
    $hostResolver,
    $jwtParser,
    \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
    $authHandler,
    new \Whity\Core\Identity\FederatedIdentityLinker(
        $db->getPdo(),
        $externalIdentityRepository,
        $profileEmailRepository,
        // SSO JIT provisioning grants authority with no administrator in the
        // loop at all, which makes it the path an audit trail can least afford
        // to be silent about (#889).
        new MembershipRepository($db->getPdo(), $hookManager),
        new \Whity\Core\Identity\TenantEmailDomainsRepository($db->getPdo()),
        $seatService,
    ),
    $settingsService,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    // Where a sign-in with no workspace lands (WHIT-994): the create step only
    // when the operator sets auth.sso_self_provision_workspace.
    new \Whity\Core\Tenant\FederatedWorkspaceProvisioner($db->getPdo(), $settingsService, $hookManager),
    // Announces each verified federated sign-in (auth.federated.signed_in).
    $hookManager,
    // Post-login redirects go to the frontend; the callback above stays on APP_URL.
    $frontendUrls,
    // WHIT-917: "Continue with …" on a workspace's sign-up page joins it as a customer.
    $customerSignupService,
    $brandingHostRepo,
    // WHIT-922: signing in again to confirm a signature.
    $tokenValidator,
    $externalIdentityRepository,
    $signingChallengeRepository,
    // WHIT-1168: accept an invitation by signing in with the identity provider.
    $invitationService,
    // WHIT-1181: a verified phone_number fills the person's own phone.
    new \Whity\Core\Identity\PersonalPhone($db->getPdo()),
    // #2355: signing in from a form's public link joins the form's workspace.
    $formRepository,
    // WHIT-1350: linking the operator's provider from Settings › Security is audited.
    $auditLogger,
    // WHIT-1406: a native app's sign-in return (Whity Desktop) and its exchange.
    new \Whity\Auth\NativeSignInCodes($db->getPdo()),
    $loginThrottle,
    // WHIT-1547: the other proved addresses Whity ID sends (`whity_emails`),
    // so one account can join workspaces that accept only some email domains.
    new \Whity\Core\Identity\WhityIdEmails($db->getPdo(), $emailDomainPolicy, $auditLogger),
    $appSignInHandler,
);
// Public list of ENABLED providers for the current tenant, so the login page can
// render "Sign in with …" buttons (display-safe fields only; no secrets).
$ssoAuthHandler->useSignUpHint(new \Whity\Core\Signup\SignInSignUpHint($db->getPdo(), $settingsService));
$ssoAuthHandler->useEmailCodeBotCheck($publicFormBotCheck);
$router->register('GET', '/api/auth/sso/providers',                      [$ssoAuthHandler, 'providers'], null);
// WHIT-1549: on to the operator's Whity ID, where people manage their own addresses.
$router->register('GET', '/api/auth/sso/email-addresses',                [$ssoAuthHandler, 'emailAddresses'], null);
$router->register('GET', '/api/auth/sso/{provider:[a-z0-9_]+}/start',    [$ssoAuthHandler, 'start'],    null);
$router->register('GET', '/api/auth/sso/{provider:[a-z0-9_]+}/callback', [$ssoAuthHandler, 'callback'], null);
// WHIT-1406: a native app exchanges the one-time code from its loopback
// listener for a token-mode session. Public like the rest of /auth/sso/
// (EnforceTenantIsolation::PUBLIC_ROUTE_PREFIXES); the code is the credential.
$router->register('POST', '/api/auth/sso/native/exchange', [$ssoAuthHandler, 'exchange'], null);
$router->register('GET', '/api/auth/sso/native/confirm', [$appSignInHandler, 'show'], null);
$router->register('POST', '/api/auth/sso/native/confirm', [$appSignInHandler, 'answer'], null);
// WHIT-2175: this server's own sign-in for its apps, with no provider. The
// steps go to the same handlers as /login, /login/2fa and /auth/email-code.
$appStartHandler = new \Whity\Api\AppStartHandler(
    $jwtParser,
    $authHandler,
    \Closure::fromCallable($passwordRoute([$authHandler, 'handle'])),
    $emailCodeHandler,
    $ssoAuthHandler,
    $appSignInHandler,
    $settingsService,
    $publicFormBotCheck,
    $frontendUrls,
    $appSignInBrand,
);
$router->register('GET', '/api/auth/app/start', [$appStartHandler, 'start'], null);
$router->register('GET', '/api/auth/app/sign-in', [$appStartHandler, 'show'], null);
$router->register('POST', '/api/auth/app/sign-in', [$appStartHandler, 'answer'], null);
// WHIT-994: after a sign-in that found no workspace. Public like select-tenant:
// the caller holds only the short-lived workspace_setup cookie the callback
// set (no session). The POST creates their workspace only when every gate in
// FederatedWorkspaceProvisioner still holds, then signs them into it.
$ssoWorkspaceSetupHandler = new \Whity\Api\SsoWorkspaceSetupHandler(
    $jwtParser,
    new \Whity\Core\Identity\IdentityProviderRepository($db->getPdo()),
    new \Whity\Core\Tenant\FederatedWorkspaceProvisioner($db->getPdo(), $settingsService, $hookManager),
    $authHandler,
    $settingsService,
    new \Whity\Core\Identity\StartLanguage($db->getPdo()),
);
$router->register('GET', '/api/auth/sso/workspace', [$ssoWorkspaceSetupHandler, 'show'], null);
$router->register('POST', '/api/auth/sso/workspace', [$ssoWorkspaceSetupHandler, 'create'], null);
// WHIT-1169: a signed-in person creates another workspace and owns it.
// Self-authenticating like /api/me/identities; gated in WorkspaceCreator by
// workspaces.self_create_enabled and workspaces.max_owned_per_person.
$workspacesHandler = new \Whity\Api\WorkspacesApiHandler(
    $tokenValidator,
    new \Whity\Core\Tenant\WorkspaceCreator($db->getPdo(), $settingsService, $hookManager),
    $settingsService,
);
$router->register('GET', '/api/workspaces/new', [$workspacesHandler, 'state'], null);
$router->register('POST', '/api/workspaces', [$workspacesHandler, 'create'], null);
// WHIT-1170: owners, and offers to hand a workspace over or co-own it. The
// workspace routes act in the caller's current workspace (owners act, staff
// read); the /me routes are the person offered, from any workspace. Making and
// accepting an offer go through "Confirm it's you" (GatedApproval).
$workspaceOwnership = new \Whity\Core\Tenant\WorkspaceOwnership(
    $db->getPdo(),
    $auditLogger,
    $hookManager,
    new \Whity\Core\Tenant\OwnershipNotifier($notificationDispatcher, $brandedEmailSender, $profileEmailRepository, $frontendUrls, $settingsService),
);
// WHIT-1365: the workspace a /api/me/workspaces/{workspaceId}/… route names,
// with that workspace's own membership, two-step and payment checks.
$workspaceFromPath = new \Whity\Api\WorkspaceFromPath(
    $db->getPdo(),
    $paymentWall->refusalFor(...),
    $authHandler->twoStepBlocks(...),
    $workspaceLifecycle,
);
$workspaceOwnersHandler = new \Whity\Api\WorkspaceOwnersApiHandler(
    $workspaceOwnership,
    $tokenValidator,
    $gatedApproval,
    $workspaceFromPath,
);
$router->register('GET',    '/api/workspace/owners',                         [$workspaceOwnersHandler, 'list'], null);
$router->register('POST',   '/api/workspace/owners/offers/identity-check',   [$workspaceOwnersHandler, 'offerIdentityCheck'], null);
$router->register('POST',   '/api/workspace/owners/offers',                  [$workspaceOwnersHandler, 'offer'], null);
$router->register('DELETE', '/api/workspace/owners/offers/{id:\d+}',         [$workspaceOwnersHandler, 'cancel'], null);
// WHIT-1171: remove an owner, or stop being one; never the last owner.
$router->register('POST',   '/api/workspace/owners/{profileId:\d+}/identity-check', [$workspaceOwnersHandler, 'removeIdentityCheck'], null);
$router->register('DELETE', '/api/workspace/owners/{profileId:\d+}',         [$workspaceOwnersHandler, 'removeOwner'], null);
$router->register('GET',    '/api/me/ownership-offers',                      [$workspaceOwnersHandler, 'mine'], null);
$router->register('GET',    '/api/me/ownership-offers/{id:\d+}',             [$workspaceOwnersHandler, 'showMine'], null);
$router->register('POST',   '/api/me/ownership-offers/{id:\d+}/identity-check', [$workspaceOwnersHandler, 'acceptIdentityCheck'], null);
$router->register('POST',   '/api/me/ownership-offers/{id:\d+}/accept',      [$workspaceOwnersHandler, 'accept'], null);
$router->register('POST',   '/api/me/ownership-offers/{id:\d+}/decline',     [$workspaceOwnersHandler, 'decline'], null);

// WHIT-1365 (design section 36, M1): My workspaces. About the person, from
// whichever workspace they are in: each route checks them in the workspace its
// path names and answers 404 when they are not in it. Owners, offers and
// invitations are the same handlers as above, not copies. No permission slug on
// purpose, which also keeps them off MCP and API keys.
$invitationsHandler->useWorkspaceFromPath($workspaceFromPath);
$meWorkspacesHandler = new \Whity\Api\MeWorkspacesApiHandler(
    $db->getPdo(),
    $workspaceFromPath,
    $authHandler->listActiveMemberships(...),
    $workspaceOwnership,
    $invitationService,
    $invitationsHandler,
    $tenantsHandler,
    $workspaceHandles,
    $roleChecker,
    $workspaceTrial,
    $workspacePause,
    $brandingService,
);
$router->register('GET',    '/api/me/workspaces',                            [$meWorkspacesHandler, 'list'], null);
$router->register('POST',   '/api/me/workspaces/invitations/{id:\d+}/accept',  [$invitationAcceptHandler, 'acceptMine'], null);
$router->register('POST',   '/api/me/workspaces/invitations/{id:\d+}/decline', [$invitationAcceptHandler, 'declineMine'], null);
$router->register('GET',    '/api/me/workspaces/{workspaceId:\d+}',          [$meWorkspacesHandler, 'show'], null);
$router->register('PATCH',  '/api/me/workspaces/{workspaceId:\d+}',          [$meWorkspacesHandler, 'update'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/invitations', [$invitationsHandler, 'create'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/invitations/check', [$invitationsHandler, 'check'], null);
$router->register('GET',    '/api/me/workspaces/{workspaceId:\d+}/owners',   [$workspaceOwnersHandler, 'list'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/owners/offers/identity-check', [$workspaceOwnersHandler, 'offerIdentityCheck'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/owners/offers', [$workspaceOwnersHandler, 'offer'], null);
$router->register('DELETE', '/api/me/workspaces/{workspaceId:\d+}/owners/offers/{id:\d+}', [$workspaceOwnersHandler, 'cancel'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/owners/{profileId:\d+}/identity-check', [$workspaceOwnersHandler, 'removeIdentityCheck'], null);
$router->register('DELETE', '/api/me/workspaces/{workspaceId:\d+}/owners/{profileId:\d+}', [$workspaceOwnersHandler, 'removeOwner'], null);

// 13g. Authenticated "connected accounts" management (WC-f3b17bd2): the caller
// lists / unlinks their own federated identities. Self-authenticating via the
// access token (cookie or Bearer), scoped to the caller's profile.
// WHIT-2340: the operator may let the provider match people by email, for AI
// apps. One rule for the question, the link, whether a made link still counts, and the
// counts on the settings page.
$aiAppMatch = new \Whity\Core\Identity\AiAppMatch($db->getPdo(), $roleChecker, $twoFactorPolicyResolver);
$meIdentitiesHandler = new \Whity\Api\MeIdentitiesApiHandler($tokenValidator, $externalIdentityRepository, $db->getPdo(), $settingsService, $auditLogger, $aiAppMatch);
$router->register('GET',    '/api/me/identities',            [$meIdentitiesHandler, 'list'],   null);
$router->register('DELETE', '/api/me/identities/{id:\d+}',   [$meIdentitiesHandler, 'unlink'], null);

// 13h. Authenticated self-service multi-email management: the caller lists,
// adds, resends verification for, promotes, and removes their own email
// addresses. Self-authenticating (cookie or Bearer), scoped to the caller's
// profile — same wiring pattern as the connected-accounts surface above.
$meEmailsHandler = new \Whity\Api\MeEmailsApiHandler(
    $tokenValidator,
    $profileEmailRepository,
    $emailVerificationProvider,
    new DatabaseSharedStore($db->getPdo()),
    $auditLogger,
    $db->getPdo(),
    $twoFactorProofThrottle,
    $accountSecurityMailer,
);
$router->register('GET',    '/api/me/emails',                              [$meEmailsHandler, 'list'],              null);
$router->register('POST',   '/api/me/emails',                              [$meEmailsHandler, 'add'],               null);
$router->register('POST',   '/api/me/emails/{id:\d+}/resend-verification', [$meEmailsHandler, 'resendVerification'], null);
$router->register('POST',   '/api/me/emails/{id:\d+}/set-primary',         [$meEmailsHandler, 'setPrimary'],         null);
$router->register('DELETE', '/api/me/emails/{id:\d+}',                     [$meEmailsHandler, 'remove'],            null);

// 14. Register the family relations API (WC-65). Reads are gated on
// relations:read, writes on relations:manage (6th positional arg; requiredRole
// stays null so RbacMiddleware enforces the permission). All routes are
// tenant-scoped in the handlers: the SYSTEM tenant (id 0) sees all tenants,
// every other tenant sees only its own. Storage is uniform person→person; the
// resolver is the only unit that knows about profile-vs-person refs and
// auto-provisions a profile's shadow person on demand.
$personRepository = new PersonRepository($db->getPdo());
$relationRepository = new RelationRepository($db->getPdo());
$relationResolver = new RelationResolver($db->getPdo(), $personRepository, $relationRepository);
$personsHandler = new PersonsApiHandler($personRepository, $relationRepository);
$relationsHandler = new RelationsApiHandler($personRepository, $relationRepository, $relationResolver, $logger);

$router->register('GET', '/api/relationship-types', [$relationsHandler, 'listTypes'], null, null, CorePermissions::RELATIONS_READ);
$router->register('GET', '/api/persons', [$personsHandler, 'list'], null, null, CorePermissions::RELATIONS_READ);
$router->register('POST', '/api/persons', [$personsHandler, 'create'], null, null, CorePermissions::RELATIONS_MANAGE);
$router->register('GET', '/api/persons/{id:\d+}', [$personsHandler, 'get'], null, null, CorePermissions::RELATIONS_READ);
$router->register('PATCH', '/api/persons/{id:\d+}', [$personsHandler, 'update'], null, null, CorePermissions::RELATIONS_MANAGE);
$router->register('DELETE', '/api/persons/{id:\d+}', [$personsHandler, 'delete'], null, null, CorePermissions::RELATIONS_MANAGE);
$router->register('GET', '/api/persons/{id:\d+}/relations', [$personsHandler, 'relations'], null, null, CorePermissions::RELATIONS_READ);
$router->register('GET', '/api/relations', [$relationsHandler, 'listEdges'], null, null, CorePermissions::RELATIONS_READ);
$router->register('GET', '/api/profiles/{id:\d+}/relations', [$relationsHandler, 'profileRelations'], null, null, CorePermissions::RELATIONS_READ);
$router->register('POST', '/api/relations', [$relationsHandler, 'create'], null, null, CorePermissions::RELATIONS_MANAGE);
$router->register('DELETE', '/api/relations/{id:\d+}', [$relationsHandler, 'delete'], null, null, CorePermissions::RELATIONS_MANAGE);

// WC-2686308f: MCP token management endpoints (issue / list / revoke).
// #1623: a person manages their own AI connections, so these have no route
// permission: each handler acts only on the caller's own tokens, and a token never
// does more than its owner. mcp:tokens:manage is for the admin routes below, which
// reach everyone's. Undeclared on purpose, which keeps them off the agent surface.
// WHIT-992 (SDK 1.79): connection events, and the connections read for plugins.
$mcpConnectionEvents = new \Whity\Mcp\Auth\McpConnectionEvents($db->getPdo(), $hookManager);
\Whity\register_service(\Whity\Sdk\Mcp\McpConnections::class, new \Whity\Mcp\Auth\SdkMcpConnections($db->getPdo(), $roleChecker));
$mcpTokenService = new McpTokenService($db->getPdo(), $jwtParser, $mcpConnectionEvents);
// WHIT-832: the grant screen needs the operations an agent could be offered,
// with their gates; derived once per worker from the same catalogue as tools/list.
$mcpAgentOperations = null;
// WHIT-1892: whether an AI app in a person's name asks before it changes anything.
$mcpAskFirst = new \Whity\Mcp\Auth\AskFirst($db->getPdo());
$mcpTokenHandler = new McpTokenHandler(
    $tokenValidator,
    $mcpTokenService,
    $permissionRegistry,
    $roleChecker,
    static function () use (&$mcpAgentOperations): array {
        return $mcpAgentOperations !== null ? ($mcpAgentOperations)() : [];
    },
    $auditLogger,
    $mcpAskFirst,
);
$router->register('POST',   '/api/mcp/tokens',       [$mcpTokenHandler, 'create']);
$router->register('GET',    '/api/mcp/tokens',       [$mcpTokenHandler, 'list']);
$router->register('GET',    '/api/mcp/tokens/starting-grant', [$mcpTokenHandler, 'startingGrant']);
$router->register('DELETE', '/api/mcp/tokens/{jti}', [$mcpTokenHandler, 'revoke']);
$router->register('GET',    '/api/mcp/tokens/{jti}/grant', [$mcpTokenHandler, 'grant']);
$router->register('PATCH',  '/api/mcp/tokens/{jti}/grant', [$mcpTokenHandler, 'updateGrant']);
$router->register('PATCH',  '/api/mcp/tokens/{jti}/ask-first', [$mcpTokenHandler, 'updateAsksFirst']);

// WC-0208ce4d: AI-principal admin endpoints (tenant-scoped, admin surface).
// Gated by mcp:tokens:manage so only admins who hold the credential-management
// permission can list or revoke any token in their tenant. Mirrors the per-user
// McpTokenHandler routes but operates across the whole tenant rather than a
// single user's issued tokens.
$aiPrincipalsHandler = new AiPrincipalsApiHandler($db->getPdo(), $roleChecker, $mcpConnectionEvents);
$router->register('GET',    '/api/admin/mcp/tokens',       [$aiPrincipalsHandler, 'list'],   null, null, CorePermissions::MCP_TOKENS_MANAGE);
$router->register('DELETE', '/api/admin/mcp/tokens/{jti}', [$aiPrincipalsHandler, 'revoke'], null, null, CorePermissions::MCP_TOKENS_MANAGE);
// WHIT-1670: the AI apps people connected; see them and remove one. The MCP
// transport records them through its own copy of the same stateless service.
$connectedAppsHandler = new \Whity\Api\ConnectedAppsApiHandler(new \Whity\Mcp\Auth\ConnectedApps($db->getPdo(), $hookManager, $auditLogger), $roleChecker, $mcpAskFirst, $auditLogger);
$router->register('GET',    '/api/mcp/apps',            [$connectedAppsHandler, 'listMine']);
$router->register('DELETE', '/api/mcp/apps/{id}',       [$connectedAppsHandler, 'revokeMine']);
$router->register('PATCH',  '/api/mcp/apps/{id}',       [$connectedAppsHandler, 'updateMine']);
$router->register('GET',    '/api/admin/mcp/apps',      [$connectedAppsHandler, 'listAll'],   null, null, CorePermissions::MCP_TOKENS_MANAGE);
$router->register('DELETE', '/api/admin/mcp/apps/{id}', [$connectedAppsHandler, 'revokeAny'], null, null, CorePermissions::MCP_TOKENS_MANAGE);
$router->register('GET',    '/api/admin/mcp/ask-first', [$connectedAppsHandler, 'requirement'],       null, null, CorePermissions::MCP_TOKENS_MANAGE);
$router->register('PUT',    '/api/admin/mcp/ask-first', [$connectedAppsHandler, 'updateRequirement'], null, null, CorePermissions::MCP_TOKENS_MANAGE);
$router->register('POST',   '/api/mcp/apps/{id}/allow',       [$connectedAppsHandler, 'allowMine']);
$router->register('POST',   '/api/admin/mcp/apps/{id}/allow', [$connectedAppsHandler, 'allowAny'], null, null, CorePermissions::MCP_TOKENS_MANAGE);

// WC-c10b292e / WC-001754c6: build the ToolDeriver here, before both the
// admin tool-catalogue endpoint and the MCP transport, so both share the
// SAME instance (and its static cache). The Router reference enables lazy
// inclusion of plugin routes: they are read at tools/list call time rather
// than at construction, so plugins loaded below are naturally included.
$toolDeriver = new ToolDeriver(
    CoreApiSchemas::routes(),
    CoreApiSchemas::components(),
    $router,
);

// WC-0208ce4d: admin read-only view of available MCP tools + access
// requirements. Uses the same ToolDeriver instance as the MCP transport so
// the admin sees exactly what an MCP client would receive from tools/list,
// without per-caller RBAC filtering (the page is for audit/planning).

// WC-c10b292e: MCP Streamable-HTTP endpoint. Registered UNVERSIONED so the
// path is exactly /mcp (not /api/v1/mcp). No requiredRole/requiredPermission —
// the transport delegates auth to the dispatcher (ADR-0006 per-call contract).
// Bypasses tenant isolation middleware (see EnforceTenantIsolation::PUBLIC_ROUTES).
$resourceDeriver = new ResourceDeriver(
    CoreApiSchemas::routes(),
    $router,
);
$promptRegistry = new PromptRegistry();
// WHIT-1014: with plugins.mcp_prompts_require_mark on, a code plugin's prompts are served only
// while it carries a live Verified mark. Asked at every list and get, so it follows the setting
// and a revoked mark without a reload. Core prompts are never gated.
$promptRegistry->setPluginGate(static fn (string $plugin): bool =>
    $globalSettingsRepository->get(\Whity\Core\Settings\SettingsRegistry::PLUGINS_MCP_PROMPTS_REQUIRE_MARK) !== 'true'
    || $storeMarks->isVerified($plugin));
CorePrompts::register($promptRegistry);
// WHIT-993 (SDK 1.80): plugin prompts and resources reach AI agents only from
// plugins the operator granted agent context (`whity-cli plugin agent-context`).
// Collected from the grants as they stand at boot and on every reload, and asked
// again on every call, so a revoke applies at once.
$agentContextGrants = new \Whity\Core\Plugin\Trust\AgentContextGrants($db->getPdo(), new \Whity\Core\Plugin\Trust\CodePluginVerification($db->getPdo(), $storeMarks), $auditLogger);
// Asked on every call: granted agent context by the operator, and on for the
// caller's workspace (WHIT-1123).
$agentContextGranted = static fn (string $plugin): bool => $agentContextGrants->isGranted($plugin)
    && !$pluginLoader->isPluginOffForWorkspace($plugin);
$agentContextGrantedNow = static function () use ($agentContextGrants): \Closure {
    $names = array_flip($agentContextGrants->granted());

    return static fn (string $plugin): bool => isset($names[$plugin]);
};
$pluginResources = new \Whity\Mcp\Resources\PluginResourceRegistry();
\Whity\register_service(\Whity\Mcp\Resources\PluginResourceRegistry::class, $pluginResources);
// WC-a89ece0d: per-tenant and per-principal call budgets. Limits are tunable
// via env vars so operators can adjust without a code deploy.
$mcpRateLimiter = new McpRateLimiter(
    new DatabaseSharedStore($db->getPdo()),
    tenantLimit:    (int) ($_ENV['MCP_RATE_TENANT_LIMIT']    ?? 300),
    principalLimit: (int) ($_ENV['MCP_RATE_PRINCIPAL_LIMIT'] ?? 60),
);
// WC-149b2fc9: per-tenant MCP opt-in — read mcp.enabled from settings. Default
// off so new tenants must explicitly enable the endpoint.
// ASKS FeatureService, NOT THE SETTING DIRECTLY. Two things decide whether a
// tenant may reach MCP — the operator's instance-wide switch, and whether their
// tier includes it — and FeatureService is where those two are joined. Reading
// the flag alone here would have made the tier's `mcp.access` a number on a
// pricing screen that gated nothing.
$tenantMcpEnabled = static function (int $tenantId) use ($featureService): bool {
    return $featureService->isEnabled(SettingsRegistry::MCP_ENABLED, $tenantId);
};
// #952: MCP clients cache the discovery lists at connection time, so a client
// that connected before a plugin rebuild kept its stale tool definitions
// indefinitely — which is how records were written double-encoded against a
// server that was already serving the corrected schema. The signature is derived
// from the catalogue this worker would actually serve, so each of the eight
// FrankenPHP workers answers for itself and none announces a change it cannot
// then serve; the shared store is what keeps eight workers from each announcing
// the same change to the same client.
$mcpCatalogSignature = new CatalogSignature($toolDeriver, $resourceDeriver, $promptRegistry, static function () use (&$mcpDiscovery): array {
    /** @var \Whity\Mcp\Tools\Discovery\DiscoveryTools $mcpDiscovery built further down, before the first request */
    return $mcpDiscovery->ownTools();
});
$mcpListChangedNotifier = new ListChangedNotifier(
    $mcpCatalogSignature,
    new DatabaseSharedStore($db->getPdo()),
);
// SDK 1.43: the tools plugins write themselves, as opposed to the ones the
// deriver reads off the route table. Built here so the two tool handlers share
// ONE registry — a second instance would answer tools/list from a different set
// than tools/call dispatches from.
$authoredMcpTools = new AuthoredToolRegistry();
// A10 (WHIT-962): tasks and boards live in the workspace's Taskaat (T.3). The
// connection per workspace, the routes that make it, and Taskaat's tools in the
// workspace MCP, registered ahead of the plugins' tools and again on every refresh.
$taskaatConnection = new \Whity\Core\Taskaat\TaskaatConnection(
    new \Whity\Core\Settings\TenantSettingsRepository($db->getPdo()),
    $secretStore,
    \Whity\Core\Taskaat\TaskaatConnection::originFromEnv(),
    $frontendUrls->link(\Whity\Core\Http\FrontendUrls::TASKAAT_CONNECT),
    'Whity (' . ((string) parse_url($frontendUrls->base(), PHP_URL_HOST) ?: 'installation') . ')',
    static fn (string $url, array $headers = []): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url, $headers),
    static fn (string $url, array $params): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postForm($url, $params),
    static fn (string $url, array $payload): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->postJson($url, $payload),
);
$taskaatClient = new \Whity\Core\Taskaat\TaskaatClient(
    $taskaatConnection,
    static fn (string $url, array $payload, array $headers): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: \Whity\Core\Taskaat\TaskaatClient::TIMEOUT_SECONDS, maxBytes: 4194304))->postJson($url, $payload, $headers),
);
$taskRulesSetBy = new \Whity\Core\Taskaat\TaskRulesSetBy($db->getPdo(), $taskaatClient);
$taskaatTools = new \Whity\Core\Taskaat\TaskaatTools($taskaatClient, $taskRulesSetBy);
// WHIT-1486: the work after a customer accepts a proposal's phase (design section 44 §11): its Taskaat
// project and tasks, made by the worker; the phases delivered and what is invoiced for them.
$proposalProjects = new \Whity\Core\Proposals\ProposalProjects($inventoryDb, $taskaatClient, $frontendUrls->base());
$hookManager->listen(\Whity\Sdk\Hooks\Events::PROPOSALS_PHASE_ACCEPTED, static function (array $data) use ($proposalProjects, $queueService): array {
    try {
        if ($proposalProjects->connected((int) $data['tenant_id'])) {
            $queueService->dispatch(\Whity\Core\Proposals\ProposalProjectsJob::NAME, ['tenant_id' => (int) $data['tenant_id'], 'proposal_id' => (int) $data['proposal_id']], ['tenant_id' => (int) $data['tenant_id']]);
        }
    } catch (\Throwable $e) {
        // The hourly look makes them, or a person does.
        \Whity\Core\Log\ScrubbedErrorLog::failure('[proposals] the tasks of an accepted phase could not be queued', $e);
    }

    return $data;
});
$proposalWorkHandler = new \Whity\Api\ProposalWorkApiHandler(
    $inventoryDb,
    $proposalCalibration,
    new \Whity\Core\Proposals\ProposalWork($inventoryDb, $proposals, $accountingInvoices, $hookManager),
    $proposalProjects,
    $proposalMay,
    $branchedInvoices,
);
$router->register('GET',    '/api/proposals/{id:\d+}/hours',                              [$proposalWorkHandler, 'show'], null, null, CorePermissions::PROPOSALS_READ);
$router->register('PATCH',  '/api/proposals/{id:\d+}/hours/{itemId:\d+}',                 [$proposalWorkHandler, 'finishItem'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/tasks',                              [$proposalWorkHandler, 'makeTasks'], null, null, CorePermissions::PROPOSALS_WRITE);
$router->register('POST',   '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/delivered',     [$proposalWorkHandler, 'deliver'], null, null, CorePermissions::PROPOSALS_WRITE);
$taskaatHandler = new \Whity\Api\TaskaatApiHandler($taskaatConnection, $auditLogger);
$router->register('GET',    '/api/taskaat/connection',       [$taskaatHandler, 'status'],     null, null, CorePermissions::TASKS_READ);
$router->register('POST',   '/api/taskaat/connect',          [$taskaatHandler, 'connect'],    null, null, CorePermissions::TASKS_MANAGE);
$router->register('POST',   '/api/taskaat/connect/complete', [$taskaatHandler, 'complete'],   null, null, CorePermissions::TASKS_MANAGE);
$router->register('DELETE', '/api/taskaat/connection',       [$taskaatHandler, 'disconnect'], null, null, CorePermissions::TASKS_MANAGE);
// Tasks and Boards read and written through Taskaat's record tools (TplTasks, TplBoard).
// ADR 0018: tasks due show on the calendar, read from Taskaat when asked for.
$calendarHandler->setTaskDueDates(new \Whity\Core\Taskaat\TaskDueDates($taskaatClient, $logger));
$tasksHandler = new \Whity\Api\TasksApiHandler(
    $taskaatClient,
    new \Whity\Core\Taskaat\TaskPeople($db->getPdo(), new \Whity\Core\Agent\AgentRepository($db->getPdo())),
    $taskRulesSetBy,
);
$router->register('GET',   '/api/tasks/boards',         [$tasksHandler, 'boards'], null, null, CorePermissions::TASKS_READ);
$router->register('POST',  '/api/tasks/boards',         [$tasksHandler, 'createBoard'], null, null, CorePermissions::TASKS_WRITE);
$router->register('GET',   '/api/tasks/boards/{board}', [$tasksHandler, 'board'],  null, null, CorePermissions::TASKS_READ);
$router->register('PATCH', '/api/tasks/boards/{board}', [$tasksHandler, 'updateBoard'], null, null, CorePermissions::TASKS_WRITE);
$router->register('POST',   '/api/tasks/boards/{board}/sections',           [$tasksHandler, 'createSection'], null, null, CorePermissions::TASKS_WRITE);
$router->register('PATCH',  '/api/tasks/boards/{board}/sections/{section}', [$tasksHandler, 'updateSection'], null, null, CorePermissions::TASKS_WRITE);
$router->register('DELETE', '/api/tasks/boards/{board}/sections/{section}', [$tasksHandler, 'deleteSection'], null, null, CorePermissions::TASKS_WRITE);
$router->register('GET',   '/api/tasks',                [$tasksHandler, 'list'],   null, null, CorePermissions::TASKS_READ);
$router->register('POST',  '/api/tasks',                [$tasksHandler, 'create'], null, null, CorePermissions::TASKS_WRITE);
$router->register('GET',   '/api/tasks/{task}',         [$tasksHandler, 'show'],   null, null, CorePermissions::TASKS_READ);
$router->register('PATCH', '/api/tasks/{task}',         [$tasksHandler, 'update'], null, null, CorePermissions::TASKS_WRITE);
$router->register('DELETE', '/api/tasks/{task}',        [$tasksHandler, 'delete'], null, null, CorePermissions::TASKS_WRITE);
$router->register('PUT',   '/api/tasks/{task}/done-means', [$tasksHandler, 'doneMeans'], null, null, CorePermissions::TASKS_WRITE);
$router->register('POST',  '/api/tasks/{task}/review',  [$tasksHandler, 'review'], null, null, CorePermissions::TASKS_WRITE);
$router->register('POST',   '/api/tasks/{task}/checklist',         [$tasksHandler, 'addCheckItem'],    null, null, CorePermissions::TASKS_WRITE);
$router->register('PATCH',  '/api/tasks/{task}/checklist/{index}', [$tasksHandler, 'updateCheckItem'], null, null, CorePermissions::TASKS_WRITE);
$router->register('DELETE', '/api/tasks/{task}/checklist/{index}', [$tasksHandler, 'deleteCheckItem'], null, null, CorePermissions::TASKS_WRITE);
$router->register('GET',    '/api/tasks/{task}/comments',          [$tasksHandler, 'comments'],        null, null, CorePermissions::TASKS_READ);
$router->register('POST',   '/api/tasks/{task}/comments',          [$tasksHandler, 'addComment'],      null, null, CorePermissions::TASKS_WRITE);
$router->register('POST',   '/api/tasks/{task}/move',              [$tasksHandler, 'move'],            null, null, CorePermissions::TASKS_WRITE);
// WHIT-754: the plugin MCP tools a workspace turned on as always-on.
$mcpEnabledPluginAlwaysOn = static function (int $tenantId) use ($settingsService): array {
    $raw = (string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::MCP_ALWAYS_ON_PLUGIN_TOOLS] ?? '');
    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $n): bool => $n !== ''));
};
// WHIT-832: what an agent could be offered, core and plugin, for the grant
// screen (wired into $mcpTokenHandler above). Both sources cache their catalogue.
$mcpAgentOperations = static function () use ($toolDeriver, $authoredMcpTools): array {
    $exposed = array_filter($toolDeriver->deriveTools(), static fn (array $tool): bool => $toolDeriver->isExposed((string) ($tool['name'] ?? '')));
    return [
        ...\Whity\Mcp\Auth\AgentGrantView::operationsFrom($exposed, $toolDeriver->buildAccessMap()),
        ...\Whity\Mcp\Auth\AgentGrantView::operationsFrom($authoredMcpTools->toolObjects(), $authoredMcpTools->accessMap()),
    ];
};
// WHIT-867: every tool in plain words, by name. Read per request: a plugin's tools
// come and go while a worker lives.
$mcpToolCatalogue = static function () use ($toolDeriver, $authoredMcpTools): array {
    $catalogue = [];
    foreach ([[$toolDeriver->deriveTools(), $toolDeriver->buildAccessMap(), false], [$authoredMcpTools->toolObjects(), $authoredMcpTools->accessMap(), true]] as [$tools, $access, $pluginTool]) {
        foreach ($tools as $tool) {
            $name = (string) ($tool['name'] ?? '');
            $permission = $access[$name]['requiredPermission'] ?? null;
            $catalogue[$name] = \Whity\Mcp\Tools\ToolCatalogue::forPeople($tool, is_string($permission) ? $permission : null, $authoredMcpTools->titlesOf($name), $pluginTool);
        }
    }
    return $catalogue;
};
// WC-0208ce4d: admin read-only view of the MCP tools and their access
// requirements, plugin-authored tools included (WHIT-754).
$mcpToolsAdminHandler = new McpToolsAdminHandler($toolDeriver, $roleChecker, $authoredMcpTools, $mcpEnabledPluginAlwaysOn);
$router->register('GET', '/api/admin/mcp/tools', [$mcpToolsAdminHandler, 'list'], null, null, CorePermissions::MCP_TOKENS_MANAGE);
$mcpToolsListHandler = new ToolsListHandler($toolDeriver, $roleChecker, $tokenValidator, $authoredMcpTools, $mcpAskFirst);
$mcpToolsListHandler->setWorkspaceGate($pluginLoader);
$mcpServerEnabled = (bool) filter_var($_ENV['MCP_ENABLED'] ?? 'false', FILTER_VALIDATE_BOOLEAN);
// WHIT-2052: what an operation's own description marks as secret, so a card never shows it.
$secretToolFields = static fn (string $tool): array => \Whity\Core\Audit\SecretFields::markedIn(
    ($toolDeriver->toolFor($tool) ?? $authoredMcpTools->get($tool))['inputSchema'] ?? []
);
// WHIT-784: an agent's Ask-first call is stored for its person to approve.
$agentProposals = new \Whity\Core\Agent\AgentProposalRepository(
    $db->getPdo(),
    // WHIT-991: created, decided and undone, for plugins.
    new \Whity\Core\Agent\AgentProposalEvents($hookManager),
    $secretToolFields,
);
// A12 / EM.1 `needs-approval`: the person an agent acts for hears by email that
// something waits for them (only opens the app; one an hour per agent; the
// agent's page and Preferences turn it off).
(new \Whity\Core\Notification\AgentEmailNotifier(
    $db->getPdo(),
    $agentProposals,
    $profileEmailRepository,
    new DatabaseSharedStore($db->getPdo()),
    $brandedEmailSender,
    $frontendUrls->base() . '/admin/approvals',
    $logger,
    static fn (string $tool): ?string => $mcpToolCatalogue()[$tool]['plainNameAr'] ?? null,
))->subscribe($hookManager);
// And on the phones and browsers they turned notifications on for.
(new \Whity\Core\Notification\AgentPushNotifier(
    $notificationDispatcher,
    $agentProposals,
    $pushTransport,
    $logger,
    static fn (string $tool): ?string => $mcpToolCatalogue()[$tool]['plainNameAr'] ?? null,
))->subscribe($hookManager);
// WHIT-2274: what an assistant asks the person it acts for, and the one
// notification that tells them.
$agentQuestions = new \Whity\Core\Agent\AgentQuestionRepository($db->getPdo());
$agentQuestionNotifier = new \Whity\Core\Notification\AgentQuestionNotifier(
    $notificationDispatcher,
    $agentQuestions,
    $agentProposals,
    $pushTransport,
    new DatabaseSharedStore($db->getPdo()),
    $queueService,
);
\Whity\register_service(\Whity\Core\Notification\AgentQuestionNotifier::class, $agentQuestionNotifier); // @phpstan-ignore-line
// WHIT-833: previews of what a proposed call would change. Register one with
// $proposalDiffs->register('<tool name>', fn (array $arguments, int $tenantId): ?array => ...).
$proposalDiffs = new \Whity\Mcp\Tools\ProposalDiffRegistry();
\Whity\register_service(\Whity\Mcp\Tools\ProposalDiffRegistry::class, $proposalDiffs); // @phpstan-ignore-line
// WHIT-991 (SDK 1.78): a plugin's authored tool may declare a `preview`. The host
// runs it in a transaction it always rolls back, read-only where the engine can.
$proposalDiffs->useAuthoredTools($authoredMcpTools, new \Whity\Mcp\Tools\ReadOnlyRun($db->getPdo()));
// An agent's proposal to publish or roll back a workspace plugin (Whity
// Builder) shows the person its impact plan, and for a publish its tests.
(new \Whity\Core\Plugin\Tenant\WorkspacePluginProposalDiffs(
    $tenantPluginRepository,
    $tenantManifestPublisher,
    $manifestImpact,
    $manifestTestRunner
))->registerOn($proposalDiffs);
// WHIT-2294: a new task by its title, and its project by the name Taskaat has for it.
(new \Whity\Core\Taskaat\TaskProposalPreviews($taskaatClient))->registerOn($proposalDiffs);
// WHIT-812: what an agent did that its person can still undo.
$agentActions = new \Whity\Core\Agent\AgentActionRepository($db->getPdo(), $secretToolFields);
$mcpToolsCallHandler = new ToolsCallHandler($toolDeriver, $router, $roleChecker, $tokenValidator, auditLogger: $auditLogger, authoredTools: $authoredMcpTools, proposals: $agentProposals, proposalDiffs: $proposalDiffs, actions: $agentActions, languages: new \Whity\Core\i18n\RequestLanguageResolver($db->getPdo(), $languageRegistry, $settingsService), agentWork: $planLimitMeters, callKeys: new \Whity\Mcp\Tools\McpCallKeys($db->getPdo()), usage: new \Whity\Core\Usage\McpUsage($usageLedger, new DatabaseSharedStore($db->getPdo())), approvalsUrl: $frontendUrls->base() . '/admin/approvals', readLabels: new \Whity\Mcp\Tools\ReadLabelGuard($db->getPdo()), connectedApps: new \Whity\Mcp\Auth\ConnectedApps($db->getPdo()), askFirst: $mcpAskFirst);
$mcpToolsCallHandler->setWorkspaceGate($pluginLoader);
$mcpToolsCallHandler->setPaymentWall($paymentWall);
$mcpToolsCallHandler->setUnpaidPluginNotice($unpaidPluginNotice);
$mcpToolsCallHandler->setArgumentPermission($dataTypesHandler->permissionForCall(...));
$mcpToolsCallHandler->setRecordPlugin($dataTypesHandler->pluginForCall(...));
// WHIT-2055: an approval to issue or send runs for the draft it was asked for,
// and WHIT-1986: one that changes a record, for the record it was asked for.
$draftVersion = (new \Whity\Core\Agent\DraftVersions($accountingInvoices->get(...), $salesQuotes->get(...)))->for(...);
$recordVersion = $dataTypesHandler->versionForCall(...);
$mcpToolsCallHandler->setRecordVersion(static fn (string $path, array $arguments, int $tenantId): ?string => $draftVersion($path, $arguments, $tenantId) ?? $recordVersion($path, $arguments, $tenantId));
// The approvals inbox: the person an agent acts for approves, edits or
// declines what it asked to do. Session-gated and never on the MCP surface:
// an agent must not be able to approve its own proposal.
// WHIT-816: a workspace agent's proposal runs under the person's assignment as it is now.
$agentAssignments = new \Whity\Core\Agent\AgentAssignmentRepository($db->getPdo(), $mcpConnectionEvents);
// WHIT-1641: what each proposal acts on ("INV-2026-0002 · $522.00 · Example
// Bakery"), worked out on read from the route its tool runs.
$agentProposalRoute = static function (string $tool) use ($toolDeriver): ?string {
    $path = $toolDeriver->findDeclarationByName($tool)['path'] ?? null;

    return is_string($path) ? $path : null;
};
$agentProposalMethod = static function (string $tool) use ($toolDeriver): ?string {
    $method = $toolDeriver->findDeclarationByName($tool)['method'] ?? null;

    return is_string($method) ? $method : null;
};
$agentProposalSubjects = new \Whity\Core\Agent\ProposalSubjects($db->getPdo(), $agentProposalRoute, $branchedInvoices);
// WHIT-2341: "Invite sara@example.com as Reviewer" on the card (what is stored and
// emailed stays the operation's name, WHIT-2052), and nobody is asked to approve an invitation that could not be sent.
$agentProposalSentences = new \Whity\Core\Agent\ProposalSentences($db->getPdo(), $agentProposalRoute, $agentProposalMethod, static fn (string $role, string $language, int $tenantId): string => $languageRegistry->translate($language, 'roles', $role, $tenantId));
$proposalDiffs->register('post_api_invitations', static fn (array $arguments, int $tenantId): ?array => $agentProposalSentences->invitationRows($tenantId, $arguments));
$mcpToolsCallHandler->setChecksFirst([
    'POST /api/invitations'                                => $invitationsHandler->refusal(...),
    'POST /api/me/workspaces/{workspaceId}/invitations'    => $invitationsHandler->refusal(...),
    'POST /api/users/{id}/make-staff'                      => $usersHandler->makeStaffRefusal(...),
]);
// WHIT-2154: what kind of thing each asks for and what is known about its amount,
// and an approved order, letter or message that goes after half an hour, when the
// app asks for that. The worker runs it through this same handler.
$agentProposalChecks = new \Whity\Core\Agent\ProposalChecks($agentProposalRoute, new \Whity\Core\Agent\ProposalAmounts($db->getPdo(), $branchedInvoices, $branchedPlaces), may: static fn (int $tenantId, int $profileId, string $permission): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId), methodOf: $agentProposalMethod);
$agentProposalsHandler = new \Whity\Api\AgentProposalsApiHandler(
    $agentProposals,
    $mcpToolsCallHandler,
    $auditLogger,
    $agentAssignments,
    $agentActions,
    $mcpToolCatalogue,
    $gatedApproval,
    $mcpTokenService,
    $agentProposalSubjects,
    $agentProposalChecks,
    static fn (int $tenantId, int $proposalId, string $until) => \Whity\Core\Agent\HeldProposalJob::schedule($queueService, $tenantId, $proposalId, $until),
    (new \Whity\Core\Agent\NotSentNotice($notificationDispatcher, $agentProposalSubjects, $db->getPdo()))->tell(...),
    (new \Whity\Core\Agent\HeldStanding($db->getPdo()))->of(...),
    new \Whity\Mcp\Auth\ConnectedApps($db->getPdo()),
    new \Whity\Auth\ActiveTenantMembershipGuard($db->getPdo()),
    $taskRulesSetBy,
    $agentProposalSentences,
);
\Whity\register_service(\Whity\Api\AgentProposalsApiHandler::class, $agentProposalsHandler); // @phpstan-ignore-line
$router->register('GET',  '/api/me/agent-proposals',                    [$agentProposalsHandler, 'list'],    null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/identity-check', [$agentProposalsHandler, 'identityCheck'], null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/approve',  [$agentProposalsHandler, 'approve'], null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/decline',  [$agentProposalsHandler, 'decline'], null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/decline/undo', [$agentProposalsHandler, 'takeBack'], null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/take-back', [$agentProposalsHandler, 'takeBackHeld'], null);
$router->register('POST', '/api/me/agent-proposals/{id:\d+}/preview', [$agentProposalsHandler, 'previewAgain'], null);
$router->register('POST', '/api/me/agent-proposals/bulk-approve',        [$agentProposalsHandler, 'bulkApprove'], null);
// WHIT-2274: the person reads and answers what an assistant asked. Never on the
// MCP surface, and refused to anything but a signed-in person.
$agentQuestionsHandler = new \Whity\Api\AgentQuestionsApiHandler($agentQuestions, $agentProposals, $auditLogger);
$router->register('GET',  '/api/me/agent-questions/{id:\d+}',        [$agentQuestionsHandler, 'show'],   null);
$router->register('POST', '/api/me/agent-questions/{id:\d+}/answer', [$agentQuestionsHandler, 'answer'], null);
$router->register('POST', '/api/me/agent-questions/{id:\d+}/later',  [$agentQuestionsHandler, 'later'],  null);
// WHIT-872 (H.2), WHIT-1816: every inbox source and the caller's proposals in one list,
// in the order the person chose (WHIT-2151). Session-gated and self-scoped like the two surfaces it reads.
$meWaitingHandler = new \Whity\Api\MeWaitingApiHandler(
    $inboxSourceRegistry,
    $agentProposals,
    $agentAssignments,
    $agentProposalSubjects,
    static fn (): array => \Whity\Core\Navigation\HiddenNavIds::all($settingsService),
    $mcpToolCatalogue,
    new \Whity\Core\Dashboard\ListOrders($db->getPdo(), $settingsService),
    $agentProposalChecks,
    $agentQuestions,
    $agentProposalSentences,
);
$router->register('GET', '/api/me/waiting', [$meWaitingHandler, 'list'], null);
// WHIT-872 (H.4): the cards apps add to the caller's home. The handler lists only
// what the caller holds the permission for, and each card's data is its own route.
$homeCardsHandler = new \Whity\Api\HomeCardsApiHandler($db->getPdo(), $roleChecker, $pluginLoader, $tenantManifestHost, $tenantRecordRepository, $router);
$router->register('GET', '/api/me/home-cards', [$homeCardsHandler, 'list'], null);
// WHIT-872: Your recent documents (the caller's own rows, so no permission) and
// Finish setting up (for people who can change the workspace).
$meHomeHandler = new \Whity\Api\MeHomeApiHandler($db->getPdo());
$router->register('GET', '/api/me/recent-documents', [$meHomeHandler, 'recentDocuments'], null);
$router->register('GET', '/api/me/setup-steps', [$meHomeHandler, 'setupSteps'], null, null, CorePermissions::SETTINGS_WRITE);
$router->register('PUT', '/api/me/home-cards/{key:[A-Za-z][A-Za-z0-9_]*}/hidden', [$homeCardsHandler, 'setHidden'], null);
// WHIT-1177 (SDK 1.115, H.5): setup points and widgets the caller's apps add to
// the dashboard, and the caller's own order, sizes and hidden items. Session-gated
// and self-scoped; each point and widget is listed only under its own permission.
$dashboardHandler = new \Whity\Api\DashboardApiHandler(
    $roleChecker,
    $pluginLoader,
    new \Whity\Core\Dashboard\DashboardLayoutRepository($db->getPdo()),
    $homeCardsHandler,
    static fn (): string => $serverLabels->languageCode(),
);
// WHIT-1511: each KPI a person sees the number of can be a stat on their Home.
$dashboardHandler->useKpis(static fn (\Whity\Core\Request $request, int $tenantId, int $profileId): array => $kpis->forHome($tenantId, $kpisHandler->viewer($request, $tenantId, $profileId)));
// WHIT-1195: the template's steps join Finish setting up.
// WHIT-1202: locked cards for the paid plugins a workspace's template offers.
$dashboardHandler->useTemplateOffers(static fn (int $tenantId): array => $workspaceTemplatesHandler->lockedOffers($tenantId));
$dashboardHandler->useTemplateSetup(static fn (int $tenantId): array => $workspaceTemplatesHandler->dashboardSetup($tenantId));
$router->register('GET', '/api/me/dashboard', [$dashboardHandler, 'show'], null);
$router->register('PUT', '/api/me/dashboard/layout', [$dashboardHandler, 'saveLayout'], null);
// WHIT-1820 (SDK 1.252): what the caller's apps add to easy mode's Home, each under its own permission.
$easyModeHandler = new \Whity\Api\EasyModeApiHandler($roleChecker, $pluginLoader, static fn (): string => $serverLabels->languageCode());
$router->register('GET', '/api/me/easy-mode', [$easyModeHandler, 'show'], null);
// WHIT-815: workspace agents (persona, toolsets, starting grant) and the
// presets they start from. Gated on agents:manage, which migration 180 grants
// to every role holding mcp:tokens:manage. Writes are agentPolicy refuse.
// WHIT-867: "today" on the agents pages starts at midnight in the workspace's zone.
$agentTodayFrom = static function (int $tenantId) use ($settingsService): string {
    try {
        $zone = new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
    } catch (\Exception) {
        $zone = new \DateTimeZone('UTC');
    }
    return \Whity\Core\Agent\AgentStatsRepository::todayStart($zone);
};
$agentReadableSource = static fn (int $id, int $tenantId, int $profileId): ?array => $documentSourcesHandler->visibleRow($id, $tenantId, $profileId);
$agentStats = new \Whity\Core\Agent\AgentStatsRepository($db->getPdo());
$agentsHandler = new \Whity\Api\AgentsApiHandler(
    new \Whity\Core\Agent\AgentRepository($db->getPdo()),
    $agentPresetRegistry,
    $auditLogger,
    $agentStats,
    $agentTodayFrom,
    $mcpAgentOperations,
    $agentReadableSource,
    $hookManager,
);
// WHIT-990 (SDK 1.75): the workspace's agents and their activity, for plugins,
// read as the person whose request it is.
\Whity\register_service(\Whity\Sdk\Agents\Agents::class, new \Whity\Core\Agent\SdkAgents(
    new \Whity\Core\Agent\AgentRepository($db->getPdo()),
    $agentAssignments,
    new \Whity\Core\Agent\AgentActivityRepository($db->getPdo()),
    $agentProposals,
    $roleChecker,
));
$router->register('GET',   '/api/agents',                      [$agentsHandler, 'list'],    null, null, CorePermissions::AGENTS_MANAGE);
$router->register('POST',  '/api/agents',                      [$agentsHandler, 'create'],  null, null, CorePermissions::AGENTS_MANAGE);
$router->register('GET',   '/api/agents/{id:\d+}',             [$agentsHandler, 'get'],     null, null, CorePermissions::AGENTS_MANAGE);
$router->register('PATCH', '/api/agents/{id:\d+}',             [$agentsHandler, 'update'],  null, null, CorePermissions::AGENTS_MANAGE);
$router->register('POST',  '/api/agents/{id:\d+}/archive',     [$agentsHandler, 'archive'], null, null, CorePermissions::AGENTS_MANAGE);
$router->register('POST',  '/api/agents/{id:\d+}/restore',     [$agentsHandler, 'restore'], null, null, CorePermissions::AGENTS_MANAGE);
$router->register('POST',  '/api/agents/{id:\d+}/pause',       [$agentsHandler, 'pause'],   null, null, CorePermissions::AGENTS_MANAGE);
$router->register('POST',  '/api/agents/{id:\d+}/resume',      [$agentsHandler, 'resume'],  null, null, CorePermissions::AGENTS_MANAGE);
// WHIT-867: everything the workspace's agents did and proposed, for the people
// who manage them. Never on the MCP surface: an agent doesn't read over its
// colleagues' shoulders.
$agentActivityHandler = new \Whity\Api\AgentActivityApiHandler(
    new \Whity\Core\Agent\AgentActivityRepository($db->getPdo()),
    $agentProposals,
    $mcpToolCatalogue,
);
$router->register('GET',   '/api/agent-activity',              [$agentActivityHandler, 'list'], null, null, CorePermissions::AGENTS_MANAGE);
$router->register('GET',   '/api/agent-presets',               [$agentsHandler, 'presets'], null, null, CorePermissions::AGENTS_MANAGE);
// WHIT-816: a person's use of the workspace's agents. Session-only (every
// member may use one; no `agents:use` permission) and never on the MCP
// surface, so an agent can't widen its own grant.
$myAgentsHandler = new \Whity\Api\MyAgentsApiHandler(
    new \Whity\Core\Agent\AgentRepository($db->getPdo()),
    $agentAssignments,
    $mcpTokenService,
    $roleChecker,
    $mcpAgentOperations,
    $auditLogger,
    $agentStats,
    $agentTodayFrom,
    $agentReadableSource,
);
$router->register('GET',    '/api/me/agents',                              [$myAgentsHandler, 'list'],        null);
$router->register('GET',    '/api/me/agent-toolsets',                      [$myAgentsHandler, 'toolsets'],    null);
$router->register('POST',   '/api/me/agents/{id:\d+}/assignment',          [$myAgentsHandler, 'assign'],      null);
$router->register('DELETE', '/api/me/agents/{id:\d+}/assignment',          [$myAgentsHandler, 'unassign'],    null);
$router->register('GET',    '/api/me/agents/{id:\d+}/assignment/grant',    [$myAgentsHandler, 'grant'],       null);
$router->register('PATCH',  '/api/me/agents/{id:\d+}/assignment/grant',    [$myAgentsHandler, 'updateGrant'], null);
$router->register('POST',   '/api/me/agents/{id:\d+}/credentials',         [$myAgentsHandler, 'credential'],  null);
// WHIT-812: what agents did for you, and undoing it inside its window. Same
// rule as the inbox: never on the MCP surface.
$agentActionsHandler = new \Whity\Api\AgentActionsApiHandler($agentActions, $mcpToolsCallHandler, $agentProposals, $auditLogger, $mcpToolCatalogue);
$router->register('GET',  '/api/me/agent-actions',                      [$agentActionsHandler, 'list'], null);
$router->register('POST', '/api/me/agent-actions/{id:\d+}/undo',        [$agentActionsHandler, 'undo'], null);

// WHIT-1633: the Whity app. The morning briefing reads each area from the
// service that owns it, as the person; a hand-off runs as the person's
// assistant agent (preset core.whity-assistant) through the same calls an
// agent makes over MCP, so grants, Approvals, undo and audit are the agents'
// own. Never on the MCP surface.
$assistantMay = static fn (int $tenantId, int $profileId, string $permission): bool
    => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId);
$assistantBriefing = new \Whity\Core\Assistant\Briefing(\Whity\Core\Assistant\BriefingAreas::core(
    $assistantMay,
    static fn (int $tenantId): \DateTimeZone => $calendarBookingService->settingsFor($tenantId)->zone,
    $agentProposals,
    $inboxSourceRegistry,
    $accountingInvoices,
    $calendarBookingRepository,
    $kpis,
    static fn (int $tenantId, int $profileId): \Whity\Core\Goals\KpiViewer => new \Whity\Core\Goals\KpiViewer(
        $profileId,
        static fn (string $permission): bool => $roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
        $ouReachResolver->reachFor($tenantId, $profileId),
    ),
    branches: $branchAccess,
));
$assistantTasks = new \Whity\Core\Assistant\AssistantTasks(
    $db->getPdo(),
    new \Whity\Core\Agent\AgentRepository($db->getPdo()),
    $agentAssignments,
    $agentPresetRegistry,
    $agentProposals,
    $assistantMay,
    static fn (\Whity\Mcp\Auth\McpPrincipal $agent, string $tool, array $arguments): mixed => $mcpToolsCallHandler->callAsAgent($agent, $tool, $arguments),
    static fn (string $method, string $path): ?string => $toolDeriver->toolNameForRoute($method, $path),
    static fn (int $tenantId, int $profileId): array => $accountingInvoices->list($tenantId, ['side' => 'sale', 'status' => 'overdue'], 200, 0, $branchAccess->scope($tenantId, $profileId, CorePermissions::INVOICES_WRITE)),
    static fn (int $tenantId, int $invoiceId): ?string => $accountingInvoiceSending->suggestedAddress($tenantId, $invoiceId),
    static fn (int $tenantId): string => str_starts_with(strtolower(trim((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::LOCALE] ?? 'en'))), 'ar') ? 'ar' : 'en',
);
$assistantHandler = new \Whity\Api\AssistantApiHandler(
    $assistantBriefing,
    $assistantTasks,
    static function (int $tenantId, int $profileId) use ($db): ?string {
        $stmt = $db->getPdo()->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $name = trim((string) $stmt->fetchColumn());

        return $name === '' ? null : (string) preg_split('/\s+/u', $name)[0];
    },
);
$router->register('GET',  '/api/me/briefing',        [$assistantHandler, 'briefing'], null);
$router->register('GET',  '/api/me/assistant/tasks', [$assistantHandler, 'tasks'],    null);
$router->register('POST', '/api/me/assistant/tasks', [$assistantHandler, 'start'],    null);
// WHIT-2353: what an app reads on connecting; a product's own address adds its jobs.
// By reference, like the splits: the tools behind it are built further down.
$mcpConnectionText = static function (?array $params, ?string $bearer, string $general) use (&$mcpDiscovery): string {
    return $mcpDiscovery instanceof DiscoveryTools ? $mcpDiscovery->connectionText($params, $bearer, $general) : $general;
};
$mcpHandlers = [
    // The splits are built further down; by reference so a split's display
    // name is still found when initialize runs.
    'initialize'              => new InitializeHandler(listChanged: true, splitTitle: static function (string $split) use (&$mcpSplits): ?string {
        return $mcpSplits instanceof \Whity\Mcp\Tools\McpSplits ? $mcpSplits->titleOf($split) : null;
    }, connectionText: $mcpConnectionText),
    // WHIT-708: required of every 2026-07-28 server.
    'server/discover'         => new DiscoverHandler(connectionText: $mcpConnectionText),
    'ping'                    => new PingHandler(),
    'notifications/cancelled' => new CancelledNotificationHandler(),
    'tools/list'              => $mcpToolsListHandler,
    'tools/call'              => $mcpToolsCallHandler,
    'resources/list'          => new ResourcesListHandler($resourceDeriver, $roleChecker, $tokenValidator, $pluginResources, $agentContextGranted),
    'resources/read'          => new ResourcesReadHandler($router, $roleChecker, $tokenValidator, auditLogger: $auditLogger, resourceDeriver: $resourceDeriver, pluginResources: $pluginResources, pluginGranted: $agentContextGranted, languages: new \Whity\Core\i18n\RequestLanguageResolver($db->getPdo(), $languageRegistry, $settingsService), connectedApps: new \Whity\Mcp\Auth\ConnectedApps($db->getPdo()), paymentWall: $paymentWall),
    'prompts/list'            => new PromptsListHandler($promptRegistry, $roleChecker, $tokenValidator, $agentContextGranted),
    'prompts/get'             => new PromptsGetHandler($promptRegistry, $roleChecker, $tokenValidator, $agentContextGranted),
];
// WHIT-697: "last used", which the connect wizard waits on.
$mcpRecordTokenUse = static function (\Whity\Mcp\Auth\McpPrincipal $principal) use ($mcpTokenService, $agentAssignments): void {
    $mcpTokenService->recordUse($principal->jti, $principal->tenantId);
    // WHIT-867: when a workspace agent was last active, however it signed in.
    if ($principal->principalKind === \Whity\Mcp\Auth\AgentScopeGrant::AGENT_KIND) {
        $agentAssignments->recordActivity($principal->agentPrincipalId(), $principal->tenantId);
    }
};
// WHIT-1528: an app that signs in has no token row, so its handshake is counted
// for the wizard that is waiting for it.
$mcpSignIns = new \Whity\Mcp\Connect\SignInConnections(new DatabaseSharedStore($db->getPdo()), $db->getPdo());
// WHIT-1670: the AI apps people connected, recorded as they call; an app whose
// access a person removed is refused until it is allowed again.
$mcpConnectedApps = new \Whity\Mcp\Auth\ConnectedApps($db->getPdo(), $hookManager, $auditLogger);
// WHIT-1366 (design section 36, M2): leaving one of my workspaces. Registered
// here, once agents' assignments exist: the ones working for the person there
// are switched off with them. No permission slug, so never on MCP or API keys.
$usersHandler->useDeparture(new \Whity\Core\Tenant\MemberDeparture($db->getPdo(), $agentAssignments));
$leaveWorkspaceHandler = new \Whity\Api\LeaveWorkspaceApiHandler(
    $workspaceFromPath,
    new \Whity\Core\Tenant\WorkspaceLeaving(
        $db->getPdo(),
        $workspaceOwnership,
        $auditLogger,
        $hookManager,
        $agentAssignments,
        new \Whity\Core\Tenant\LeavingNotifier($db->getPdo(), $notificationDispatcher, $frontendUrls, $brandedEmailSender),
    ),
    new \Whity\Auth\SessionService($db->getPdo()),
    $authHandler->sessionWhenLeaving(...),
    $gatedApproval,
    static function (int $profileId) use ($db, $profileEmailRepository, $ssoWorkspaceSetupHandler): bool {
        $linked = (new \Whity\Core\Identity\ExternalIdentityRepository($db->getPdo()))->findByProfileId($profileId);
        $providerIds = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['provider_id'] ?? 0), $linked)));

        return $ssoWorkspaceSetupHandler->begin($profileId, (string) ($profileEmailRepository->findPrimaryForProfile($profileId)['email'] ?? ''), $providerIds);
    },
);
$router->register('GET',  '/api/me/workspaces/{workspaceId:\d+}/leave',                [$leaveWorkspaceHandler, 'preview'], null);
$router->register('POST', '/api/me/workspaces/{workspaceId:\d+}/leave/identity-check', [$leaveWorkspaceHandler, 'identityCheck'], null);
$router->register('POST', '/api/me/workspaces/{workspaceId:\d+}/leave',                [$leaveWorkspaceHandler, 'leave'], null);

// WHIT-1367 (MW.5): "Download everything", for the workspace's owners. The
// worker makes the copy. No permission slug, so never on MCP or API keys.
$workspaceExportsHandler = new \Whity\Api\WorkspaceExportsApiHandler(
    $db->getPdo(),
    $workspaceFromPath,
    new \Whity\Core\Tenant\Export\WorkspaceExports($db->getPdo()),
    $storageDriver,
    $queueService,
    $gatedApproval,
    $auditLogger,
    new \Whity\Core\Tenant\Export\WorkspaceExportNotifier($db->getPdo(), $notificationDispatcher, $frontendUrls, $brandedEmailSender, $profileEmailRepository),
);
$router->register('GET',  '/api/me/workspaces/{workspaceId:\d+}/export',                [$workspaceExportsHandler, 'show'], null);
$router->register('POST', '/api/me/workspaces/{workspaceId:\d+}/export/identity-check', [$workspaceExportsHandler, 'identityCheck'], null);
$router->register('POST', '/api/me/workspaces/{workspaceId:\d+}/export',                [$workspaceExportsHandler, 'request'], null);
$router->register('GET',  '/api/me/workspaces/{workspaceId:\d+}/export/{id:\d+}/file',  [$workspaceExportsHandler, 'file'], null);

// WHIT-1368 (MW.6): delete a workspace, and keep it after all, for its owners.
// The operator's DELETE /api/tenants/{id} goes the same way. No permission slug
// on the owners' routes, so never on MCP or API keys.
$workspaceDeletion = new \Whity\Core\Tenant\Deletion\WorkspaceDeletion(
    $db->getPdo(),
    $settingsService,
    $queueService,
    $hookManager,
    $auditLogger,
    new \Whity\Core\Tenant\Deletion\WorkspaceRenewal($billingPortal),
    // The installation's own storage, never the workspace's.
    new \Whity\Core\Tenant\Deletion\DeletedWorkspaces($defaultStorageDriver),
    static fn (): array => \Whity\Core\Tenant\Deletion\PurgeTables::describedBy($pluginLoader->getPlugins()),
);
$tenantsHandler->useDeletion($workspaceDeletion);
// WHIT-2130: a subscription nobody here can stop, and the operator's word that it was ended.
$subscriptionHandler->useRenewal(new \Whity\Core\Tenant\Deletion\WorkspaceRenewal($billingPortal), $auditLogger);
\Whity\register_service(\Whity\Core\Tenant\Deletion\DeletionNotifier::class, new \Whity\Core\Tenant\Deletion\DeletionNotifier( // @phpstan-ignore-line
    $db->getPdo(),
    $brandedEmailSender,
    $profileEmailRepository,
    $settingsService,
    $frontendUrls,
));
$workspaceDeletionHandler = new \Whity\Api\WorkspaceDeletionApiHandler(
    $db->getPdo(),
    $workspaceFromPath,
    $workspaceDeletion,
    static fn (int $tenantId): array => array_values(array_map(
        static fn (\Whity\Core\Tenant\Export\ExportPlugin $p): string => $p->name,
        array_filter(
            (new \Whity\Core\Tenant\Export\ExportPlugins($db->getPdo()))->of($tenantId, $pluginLoader->getPlugins()),
            static fn (\Whity\Core\Tenant\Export\ExportPlugin $p): bool => $p->part === null
        )
    )),
    $gatedApproval,
);
$router->register('GET',    '/api/me/workspaces/{workspaceId:\d+}/deletion',                [$workspaceDeletionHandler, 'show'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/deletion/identity-check', [$workspaceDeletionHandler, 'identityCheck'], null);
$router->register('POST',   '/api/me/workspaces/{workspaceId:\d+}/deletion',                [$workspaceDeletionHandler, 'start'], null);
$router->register('DELETE', '/api/me/workspaces/{workspaceId:\d+}/deletion',                [$workspaceDeletionHandler, 'keep'], null);

$mcpConnectedApp  = static fn (\Whity\Mcp\Auth\McpPrincipal $principal, ?string $clientName, ?string $split): bool|string => $mcpConnectedApps->admit($principal, $clientName, $split)
    ?: $languageRegistry->translate($requestLanguage->resolve($principal->profileId), 'admin', \Whity\Mcp\Auth\ConnectedApps::REFUSED_KEY, $principal->tenantId);
$mcpRecordSignIn = static function (\Whity\Mcp\Auth\McpPrincipal $principal, ?string $clientName) use ($mcpSignIns): void {
    $mcpSignIns->record($principal, $clientName);
};
// WHIT-707, WHIT-750: /mcp?tools=discover answers tools/list with
// search_operations and call_operation, which search and call the real
// catalogue through the handlers above. Everything else -- auth, the tenant switch, rate limits, resources,
// prompts -- is the same. Its tool list never changes, so it announces no
// list_changed.
// WHIT-709: where an OAuth client signs in (MCP_OAUTH_ISSUER, else the issuer
// saved by Connect to Whity ID, WHIT-1623). Off when neither is set.
$mcpProtectedResource = ProtectedResource::fromEnv(
    McpConnectHandler::endpointFor((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')),
    $mcpOAuthIssuer,
    (new \Whity\Mcp\Auth\OAuth\SsoClient(new \Whity\Core\Identity\IdentityProviderRepository($db->getPdo())))->at(...),
);
// ...and accept the access tokens it issues, mapped to a profile through the
// SSO links (external_identities) and checked against a live membership.
$mcpOAuthJwks = new \Whity\Auth\Oidc\JwksProvider(
    static fn(string $uri): array => (new \Whity\Core\Http\HttpFetcher())->getJson($uri) ?? [],
    minRefreshSeconds: 60,
);
// WHIT-1532: a token naming no workspace covers all the person's workspaces;
// the app lists and chooses them with the workspace tools below.
$mcpWorkspaceChoices = new \Whity\Mcp\Auth\OAuth\WorkspaceChoices($db->getPdo(), $tenantMcpEnabled);
$mcpOAuthVerifier = \Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier::fromEnv(
    $mcpProtectedResource,
    new \Whity\Core\Http\HttpFetcher(),
    $mcpOAuthJwks,
    $db->getPdo(),
    $mcpWorkspaceChoices,
    $mcpOAuthIssuer,
    $aiAppMatch,
);
// WHIT-802: the authorization server asks which workspaces a person belongs to,
// for its consent screen, with an assertion signed by the same key. No RBAC:
// the issuer's key is the authorisation. 404 while OAuth is off.
$mcpOAuthWorkspacesHandler = \Whity\Mcp\Auth\OAuth\OAuthWorkspacesHandler::fromEnv(
    $mcpProtectedResource,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    new \Whity\Core\Http\HttpFetcher(),
    $mcpOAuthJwks,
    $db->getPdo(),
    $mcpOAuthIssuer,
    $aiAppMatch,
);
$router->register('GET', '/api/oauth/workspaces', [$mcpOAuthWorkspacesHandler, 'list']);
$mcpOAuthPeopleHandler = \Whity\Mcp\Auth\OAuth\OAuthPeopleHandler::fromEnv(
    $mcpProtectedResource,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    new \Whity\Core\Http\HttpFetcher(),
    $mcpOAuthJwks,
    $db->getPdo(),
    $aiAppMatch,
    $mcpOAuthIssuer,
    $auditLogger,
);
$router->register('POST', '/api/oauth/link', [$mcpOAuthPeopleHandler, 'link']);
$router->register('GET', '/api/identity/people', [$mcpOAuthPeopleHandler, 'people']);
$aiAppMatchHandler = new \Whity\Api\AiAppMatchApiHandler($aiAppMatch, $roleChecker, $mcpOAuthIssuer);
$router->register('GET', '/api/settings/ai-app-match', [$aiAppMatchHandler, 'counts'], null, null, CorePermissions::SETTINGS_MANAGE);
// WHIT-1635: Whity ID pushes a signed event when a person closes, reopens or
// deletes their account (RFC 8935). Closing ends their sessions here; deleting
// removes the sign-in link. The issuer's key is the authorisation; 404 while
// no issuer is configured.
$identityAccountEventsHandler = \Whity\Core\Identity\AccountEventsHandler::fromEnv(
    $mcpProtectedResource,
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    new \Whity\Core\Http\HttpFetcher(),
    $mcpOAuthJwks,
    $db->getPdo(),
    $mcpOAuthIssuer,
    $auditLogger,
    // WHIT-1635: a deleted Whity ID releases the workspaces it owned.
    $workspaceOwnership,
    $hookManager,
);
$router->register('POST', '/api/identity/account-events', [$identityAccountEventsHandler, 'receive']);
if ($mcpOAuthVerifier !== null) {
    $tokenValidator->acceptOAuthAccessTokens($mcpOAuthVerifier);
}
// WHIT-794: init_session's briefing names the caller and the workspace.
$mcpBriefingPdo = $db->getPdo();
$mcpDiscovery = new DiscoveryTools(
    $mcpToolsListHandler,
    $mcpToolsCallHandler,
    $tokenValidator,
    new \Whity\Mcp\Tools\Discovery\SessionBriefing(
        static function (int $profileId, int $tenantId) use ($mcpBriefingPdo): array {
            $name = $mcpBriefingPdo->prepare('SELECT display_name FROM profiles WHERE id = :id');
            $name->execute([':id' => $profileId]);
            $workspace = $mcpBriefingPdo->prepare('SELECT name FROM tenants WHERE id = :id');
            $workspace->execute([':id' => $tenantId]);
            $display = trim((string) $name->fetchColumn());
            $tenant  = trim((string) $workspace->fetchColumn());
            return ['name' => $display !== '' ? $display : null, 'workspace' => $tenant !== '' ? $tenant : null];
        },
        $mcpRateLimiter->limits(),
        // WHIT-817: a workspace agent is briefed with its persona.
        static fn (string $principalId, int $tenantId): ?array => $agentAssignments->personaFor(
            $principalId,
            $tenantId,
            new \Whity\Core\Agent\AgentRepository($mcpBriefingPdo),
        ),
        // WHIT-824: a person's own connection names the agents they granted.
        // (Not a paused agent: it can't be connected to until it is resumed.)
        static function (int $profileId, int $tenantId) use ($agentAssignments, $mcpBriefingPdo): array {
            $mine = $agentAssignments->activeForPerson($profileId, $tenantId);
            return $mine === [] ? [] : array_values(array_filter(
                (new \Whity\Core\Agent\AgentRepository($mcpBriefingPdo))->list($tenantId),
                static fn (array $agent): bool => isset($mine[$agent['id']]) && $agent['paused_at'] === null,
            ));
        },
        // WHIT-867: what the agent keeps for reference, as far as this person can read it.
        static function (array $ids, int $profileId, int $tenantId) use ($agentReadableSource): array {
            $readable = [];
            foreach ($ids as $id) {
                $row = $agentReadableSource((int) $id, $tenantId, $profileId);
                if (is_array($row)) {
                    $readable[] = ['id' => (int) $id, 'title' => (string) ($row['title'] ?? '')];
                }
            }
            return $readable;
        },
        questions: true,
    ),
    // WHIT-754: a plugin's always-on tool is listed only once this workspace's
    // admin turned it on (the mcp.always_on_plugin_tools setting).
    $mcpEnabledPluginAlwaysOn,
    // WHIT-825: get_proposal reads an agent's own proposals.
    $agentProposals,
    // WHIT-2034: the titles and everyday words plugins declared for their areas.
    pluginToolsets: $authoredMcpTools->toolsets(...),
    // WHIT-2274: ask_person and read_answers.
    questions: new \Whity\Mcp\Tools\Discovery\QuestionTools($agentQuestions, $agentQuestionNotifier->asked(...), $auditLogger, workspaceOf: $mcpWorkspaceChoices->named(...)),
    // WHIT-2353: how products say their jobs are done.
    guidance: new \Whity\Mcp\Tools\Discovery\ProductGuidance(
        $authoredMcpTools->guidance(...),
        static fn (\Whity\Mcp\Auth\McpPrincipal $principal): \Whity\Sdk\Mcp\McpToolContext => $mcpToolsCallHandler->contextFor($principal, $principal->tenantId),
        static fn (callable $choose): mixed => (new \Whity\Mcp\Tools\ReadOnlyRun($db->getPdo()))($choose),
    ),
);
// WHIT-765: /mcp/<split>, one slice of the server at its own URL. Plugins load
// later, so their toolsets are read when asked for.
$mcpSplits = new \Whity\Mcp\Tools\McpSplits(
    static function () use ($toolDeriver, $authoredMcpTools): array {
        $ids = [];
        foreach ($authoredMcpTools->toolsets() as $toolset) {
            if ($toolset['split']) {
                $ids[] = $toolset['id'];
            }
        }
        foreach ($toolDeriver->deriveTools() as $tool) {
            $toolset = $tool['_meta'][\Whity\Mcp\Tools\ToolSurface::META_TOOLSET] ?? null;
            if (is_string($toolset) && $toolset !== '' && !str_starts_with($toolset, 'core.')) {
                $ids[] = explode('.', $toolset)[0];
            }
        }
        return array_values(array_unique($ids));
    },
    is_string($_ENV['MCP_SPLITS'] ?? getenv('MCP_SPLITS')) ? (string) ($_ENV['MCP_SPLITS'] ?? getenv('MCP_SPLITS')) : null,
    // A plugin split's display name: its toolset's declared title ("Example Learning").
    static function () use ($authoredMcpTools): array {
        $titles = [];
        foreach ($authoredMcpTools->toolsets() as $toolset) {
            $titles[$toolset['id']] = $toolset['title'];
        }
        return $titles;
    },
    // A plugin split's default list when its URL names none (`listMode: guided`).
    static function () use ($authoredMcpTools): array {
        $modes = [];
        foreach ($authoredMcpTools->toolsets() as $toolset) {
            if (($toolset['listMode'] ?? null) !== null) {
                $modes[$toolset['id']] = $toolset['listMode'];
            }
        }
        return $modes;
    },
);
$mcpSplitTitle = static fn (string $split): ?string => $mcpSplits->titleOf($split);
$mcpSplitsHandler = new \Whity\Mcp\Connect\McpSplitsHandler(
    $mcpSplits,
    $roleChecker,
    static function () use ($toolDeriver, $authoredMcpTools): array {
        $operations = [];
        foreach ([$toolDeriver->deriveTools(), $authoredMcpTools->toolObjects()] as $tools) {
            foreach ($tools as $tool) {
                $name = (string) ($tool['name'] ?? '');
                if ($toolDeriver->findDeclarationByName($name) !== null && !$toolDeriver->isExposed($name)) {
                    continue;
                }
                $access = $toolDeriver->buildAccessMap()[$name] ?? $authoredMcpTools->accessMap()[$name] ?? [];
                $operations[] = [
                    'toolset'    => (string) ($tool['_meta'][\Whity\Mcp\Tools\ToolSurface::META_TOOLSET] ?? ''),
                    'permission' => is_string($access['requiredPermission'] ?? null) ? $access['requiredPermission'] : null,
                ];
            }
        }
        return $operations;
    },
    McpConnectHandler::endpointFor((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')),
);
$router->register('GET', '/api/mcp/splits', [$mcpSplitsHandler, 'list'], null);
// WHIT-1532: list_workspaces and choose_workspace on every tool surface, for
// an app connected to all of a person's workspaces. Others pass through.
$mcpWorkspaceTools = new \Whity\Mcp\Tools\WorkspaceTools($tokenValidator, $mcpWorkspaceChoices, $auditLogger, $mcpDiscovery->toolNamed(...));
$mcpWithWorkspaceTools = static fn (array $handlers): array => array_merge($handlers, [
    'tools/list'     => $mcpWorkspaceTools->wrapList($handlers['tools/list']),
    'tools/call'     => $mcpWorkspaceTools->wrapCall($handlers['tools/call']),
    'resources/read' => $mcpWorkspaceTools->wrapRead($handlers['resources/read']),
]);
$mcpTransportHandler = new McpTransportHandler(
    new Dispatcher($mcpWithWorkspaceTools($mcpHandlers), $tokenValidator, $mcpRateLimiter, $tenantMcpEnabled, $mcpListChangedNotifier, $mcpRecordTokenUse, $mcpRecordSignIn, $mcpConnectedApp, $mcpWorkspaceTools),
    enabled: $mcpServerEnabled,
    discoveryDispatcher: new Dispatcher(
        $mcpWithWorkspaceTools(array_merge($mcpHandlers, [
            'initialize' => new InitializeHandler(listChanged: false, splitTitle: $mcpSplitTitle, connectionText: $mcpConnectionText),
            'server/discover' => new DiscoverHandler(
                'This server offers its operations through search_operations: search for what you need, search again with its operationId to see its arguments, then call_operation.',
                $mcpConnectionText,
            ),
            'tools/list' => $mcpDiscovery->listHandler(),
            'tools/call' => $mcpDiscovery->callHandler(),
        ])),
        $tokenValidator,
        $mcpRateLimiter,
        $tenantMcpEnabled,
        recordTokenUse: $mcpRecordTokenUse,
        recordSignIn: $mcpRecordSignIn,
        connectedApp: $mcpConnectedApp,
        workspaces: $mcpWorkspaceTools,
    ),
    protectedResource: $mcpProtectedResource,
    splits: $mcpSplits,
    // WHIT-748: /mcp?tools=default lists the always-on tools, then the same
    // discovery tools, which reach everything else. It says when tools changed
    // (WHIT-2274): an update can add one of Whity's own to this list too.
    defaultDispatcher: new Dispatcher(
        $mcpWithWorkspaceTools(array_merge($mcpHandlers, [
            'initialize' => new InitializeHandler(listChanged: true, instructions: \Whity\Mcp\Tools\Discovery\SessionBriefing::instructions(), splitTitle: $mcpSplitTitle, connectionText: $mcpConnectionText),
            'server/discover' => new DiscoverHandler(
                \Whity\Mcp\Tools\Discovery\SessionBriefing::instructions() . ' A few everyday tools are listed directly. Add ?tools=full to the URL for every operation as its own tool.',
                $mcpConnectionText,
            ),
            'tools/list' => $mcpDiscovery->defaultListHandler(),
            'tools/call' => $mcpDiscovery->callHandler(),
        ])),
        $tokenValidator,
        $mcpRateLimiter,
        $tenantMcpEnabled,
        $mcpListChangedNotifier,
        recordTokenUse: $mcpRecordTokenUse,
        recordSignIn: $mcpRecordSignIn,
        connectedApp: $mcpConnectedApp,
        workspaces: $mcpWorkspaceTools,
    ),
    // /mcp?tools=guided (or a plugin split that asks for it): init and search,
    // then each operation the caller may call as its own tool, with its own
    // annotations, and no call_operation. What connector directories require.
    guidedDispatcher: new Dispatcher(
        $mcpWithWorkspaceTools(array_merge($mcpHandlers, [
            'initialize' => new InitializeHandler(listChanged: true, instructions: \Whity\Mcp\Tools\Discovery\SessionBriefing::instructions(), splitTitle: $mcpSplitTitle, connectionText: $mcpConnectionText),
            'server/discover' => new DiscoverHandler(
                'Call init_session first. Find operations with search_operations; each operation is its own tool, named by its operationId.',
                $mcpConnectionText,
            ),
            // WHIT-1670: a plugin's `toolListLimit` caps its split's list.
            'tools/list' => $mcpDiscovery->guidedListHandler(
                $mcpToolsListHandler,
                static function (string $split) use ($mcpSplits, $authoredMcpTools): ?int {
                    $toolset = $mcpSplits->pluginToolsetOf($split);
                    return $toolset === null ? null : ($authoredMcpTools->toolsets()[$toolset]['toolListLimit'] ?? null);
                },
            ),
            'tools/call' => $mcpDiscovery->guidedCallHandler(),
        ])),
        $tokenValidator,
        $mcpRateLimiter,
        $tenantMcpEnabled,
        $mcpListChangedNotifier,
        recordTokenUse: $mcpRecordTokenUse,
        recordSignIn: $mcpRecordSignIn,
        connectedApp: $mcpConnectedApp,
        workspaces: $mcpWorkspaceTools,
    ),
);
$router->registerUnversioned('GET', '/.well-known/oauth-protected-resource', [$mcpProtectedResource, 'metadata']);
$router->registerUnversioned('GET', '/.well-known/oauth-protected-resource/mcp', [$mcpProtectedResource, 'metadata']);
$router->registerUnversioned('POST', '/mcp', [$mcpTransportHandler, 'handlePost']);
$router->registerUnversioned('GET',  '/mcp', [$mcpTransportHandler, 'handleGet']);
// WHIT-765: a split is its own OAuth resource, so its own metadata too.
$router->registerUnversioned('GET', '/.well-known/oauth-protected-resource/mcp/{split:[a-z0-9][a-z0-9_.-]*}', static function (\Whity\Core\Request $request, array $params = []) use ($mcpSplits, $mcpProtectedResource, $toolDeriver, $authoredMcpTools): \Whity\Core\Response {
    $split = (string) ($params['split'] ?? '');
    return $mcpSplits->toolsetsOf($split) === null
        ? \Whity\Core\Response::error('Not found', 404)
        : $mcpProtectedResource->forSplit(
            $split,
            $mcpSplits->titleOf($split),
            // The split's areas and their access levels, for a consent screen's per-area choices.
            static fn (): array => \Whity\Mcp\Auth\OAuth\ScopeCatalogue::build(
                [...$toolDeriver->deriveTools(), ...$authoredMcpTools->toolObjects()],
                $authoredMcpTools->toolsets(),
                $mcpSplits->toolsetsOf($split) ?? [],
            ),
        )->metadata($request, $params);
});
// WHIT-819: a workspace agent as its own OAuth resource. Before the splits only
// by reading order: `agents` is a reserved name, and a split has one segment.
$router->registerUnversioned('GET', '/.well-known/oauth-protected-resource/mcp/agents/{agent:[a-z0-9][a-z0-9-]*}', static function (\Whity\Core\Request $request, array $params = []) use ($mcpProtectedResource): \Whity\Core\Response {
    return $mcpProtectedResource->forAgent((string) ($params['agent'] ?? ''))->metadata($request, $params);
});
$router->registerUnversioned('POST', '/mcp/agents/{agent:[a-z0-9][a-z0-9-]*}', [$mcpTransportHandler, 'handlePost']);
$router->registerUnversioned('GET',  '/mcp/agents/{agent:[a-z0-9][a-z0-9-]*}', [$mcpTransportHandler, 'handleGet']);
$router->registerUnversioned('POST', '/mcp/{split:[a-z0-9][a-z0-9_.-]*}', [$mcpTransportHandler, 'handlePost']);
$router->registerUnversioned('GET',  '/mcp/{split:[a-z0-9][a-z0-9_.-]*}', [$mcpTransportHandler, 'handleGet']);

// WHIT-697: the "Connect an AI app" wizard. No route permission, like token
// issuance, where the wizard ends (#1623). The preview runs the tools/list filter
// itself, so it shows only what the caller could already do.
$mcpConnectHandler = new McpConnectHandler(
    $tokenValidator,
    $mcpToolsListHandler,
    $permissionRegistry,
    $tenantMcpEnabled,
    $mcpServerEnabled,
    McpConnectHandler::endpointFor((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '')),
    $mcpOAuthVerifier !== null ? $mcpSignIns : null,
    static fn (): bool => $mcpProtectedResource->enabled(),
    $mcpAskFirst,
);
$router->register('GET',  '/api/mcp/connect',         [$mcpConnectHandler, 'info']);
$router->register('POST', '/api/mcp/connect/preview', [$mcpConnectHandler, 'preview']);
$router->register('GET',  '/api/mcp/connect/sign-ins/{app:[a-z]+}', [$mcpConnectHandler, 'signIns']);

// Load plugins AFTER every core route (WC-169): the Router refuses duplicate
// method+path registrations (first wins), so core routes can never be
// shadowed by a plugin claiming the same path.
// Code plugins' agent presets (SDK 1.61, WHIT-818).
$pluginLoader->setAgentPresetRegistry($agentPresetRegistry);
// A plugin's billing portal goes into its slot (SDK 1.77, WHIT-1010).
$pluginLoader->setBillingPortals($pluginBillingPortals);
// Plugins' inbox sources and message channels (SDK 1.97, #881, ADR 0016). The
// channel registry is built with Messages above, holding core's email and web chat.
$pluginLoader->setInboxSources($inboxSourceRegistry);
$pluginLoader->setMessageChannels($messageChannelRegistry);
// Plugins' lists for private chats (SDK 1.243, WHIT-1741). Nothing shows, and
// nothing is copied, where no plugin supplies one.
$chatListRegistry = new \Whity\Core\Chat\Lists\ChatListRegistry();
$chatListRegistry->setWorkspaceGate($pluginLoader);
$pluginLoader->setChatLists($chatListRegistry);
\Whity\register_service(\Whity\Core\Chat\Lists\ChatListRegistry::class, $chatListRegistry); // @phpstan-ignore-line
\Whity\register_service(\Whity\Sdk\Chat\ChatLists::class, new \Whity\Core\Chat\Lists\HostChatLists($chatListRegistry, $queueService, $db->getPdo())); // @phpstan-ignore-line
// Groups made from those lists (WHIT-1742, design section 51). The routes name
// no permission: being on the list is the whole check, and connected AI apps
// are never offered a route without one.
$privateChatRule = new \Whity\Core\Chat\Lists\PrivateChatRule($db->getPdo(), $chatListRegistry);
$privateChatModerators = new \Whity\Core\Chat\PrivateChats\PrivateChatModerators(
    $privateChatRule,
    static fn (int $tenantId, int $profileId): bool => $permissionResolver->hasPermission($profileId, $tenantId, CorePermissions::CHAT_MODERATE),
);
$privateChatSettings = new \Whity\Core\Chat\PrivateChats\PrivateChatSettings($db->getPdo(), $privateChatModerators, $settingsService);
$privateChatFiles = new \Whity\Core\Chat\ChatAttachments($db->getPdo(), $storageDriver);
$privateChatNews = new \Whity\Core\Chat\PrivateChats\PrivateChatNews($db->getPdo(), $privateChatRule, $realtimeHub);
// WHIT-1746: only queues what a worker sends, so whether somebody has a device is never asked here.
$privateChatPushes = new \Whity\Core\Chat\PrivateChats\PrivateChatPushes(
    new \Whity\Core\Chat\PrivateChats\PrivateChatNotices(
        $db->getPdo(),
        $privateChatRule,
        new \Whity\Core\Chat\PrivateChats\PrivateChatSwitch($db->getPdo(), $chatListRegistry, $privateChatSettings),
        $privateChatSettings,
        static fn (int $tenantId): ?string => null,
    ),
    $queueService,
    static fn (int $tenantId, int $profileId): bool => false,
);
$privateChatChanged = static function (int $tenantId, int $id) use ($privateChatNews, $privateChatPushes): void {
    $privateChatNews->changed($tenantId, $id);
    $privateChatPushes->changed($tenantId, $id);
};
$privateGroups = new \Whity\Core\Chat\PrivateChats\PrivateGroups(
    $db->getPdo(),
    $chatRepository,
    $privateChatRule,
    $privateChatSettings,
    $chatListRegistry,
    new \Whity\Core\Chat\Lists\ChatListCopy($db->getPdo(), $chatListRegistry),
    $auditLogger,
    $privateChatFiles,
    $privateChatChanged,
);
$chatListInvites = new \Whity\Core\Chat\Invites\ChatListInvites(
    $db->getPdo(),
    $chatListRegistry,
    $privateChatRule,
    new \Whity\Core\Chat\PrivateChats\PrivateChatSwitch($db->getPdo(), $chatListRegistry, $privateChatSettings),
    $privateChatSettings,
    $settingsService,
    new \Whity\Core\Chat\Invites\ChatListInviteLimits($db->getPdo(), $settingsService),
    static fn (int $tenantId, int $profileId): bool => $permissionResolver->hasPermission($profileId, $tenantId, CorePermissions::CHAT_INVITE_LIST),
    $auditLogger,
);
$privateChatsHandler = new \Whity\Api\PrivateChatsApiHandler(
    $privateGroups,
    $privateChatSettings,
    static fn (int $tenantId, int $profileId): bool => $permissionResolver->hasPermission($profileId, $tenantId, CorePermissions::SETTINGS_WRITE),
    $auditLogger,
    $chatListInvites,
    registry: $chatListRegistry,
);
$privateChatInvitesHandler = new \Whity\Api\PrivateChatInvitesApiHandler(
    $privateGroups,
    $chatListInvites,
    static fn (int $tenantId, int $profileId): bool => $permissionResolver->hasPermission($profileId, $tenantId, CorePermissions::SETTINGS_WRITE),
);
// WHIT-1749: inviting the people on a list who have no account.
$router->register('GET',    '/api/me/private-chats/{id:\d+}/invitations', [$privateChatInvitesHandler, 'show'],    null);
$router->register('POST',   '/api/me/private-chats/{id:\d+}/invitations', [$privateChatInvitesHandler, 'ask'],     null);
$router->register('GET',    '/api/private-chats/invitations',             [$privateChatInvitesHandler, 'waiting'], null);
$router->register('DELETE', '/api/private-chats/invitations',             [$privateChatInvitesHandler, 'stop'],    null);
$router->register('GET',   '/api/me/private-chats',                   [$privateChatsHandler, 'list'],           null);
$router->register('POST',  '/api/me/private-chats',                   [$privateChatsHandler, 'make'],           null);
$router->register('GET',   '/api/me/private-chats/{id:\d+}',          [$privateChatsHandler, 'show'],           null);
$router->register('PATCH', '/api/me/private-chats/{id:\d+}',          [$privateChatsHandler, 'change'],         null);
$router->register('GET',   '/api/me/private-chats/{id:\d+}/people',   [$privateChatsHandler, 'people'],         null);
$router->register('GET',   '/api/me/private-chats/{id:\d+}/messages', [$privateChatsHandler, 'messages'],       null);
$router->register('POST',  '/api/me/private-chats/{id:\d+}/messages', [$privateChatsHandler, 'post'],           null);
$router->register('POST',  '/api/me/private-chats/{id:\d+}/read',     [$privateChatsHandler, 'read'],           null);
$router->register('PATCH', '/api/me/private-chats/{id:\d+}/notify',   [$privateChatsHandler, 'notify'],         null);
$router->register('GET',   '/api/private-chats/settings',             [$privateChatsHandler, 'settings'],       null);
$router->register('PATCH', '/api/private-chats/settings',             [$privateChatsHandler, 'changeSettings'], null);
$router->register('GET',   '/api/private-chats/keeping',              [$privateChatsHandler, 'keeping'],        null);
// One to one, for two people who are on a list together (WHIT-1743).
$privateDirects = new \Whity\Core\Chat\PrivateChats\PrivateDirects(
    $db->getPdo(),
    $chatRepository,
    $privateChatRule,
    $privateChatSettings,
    new \Whity\Core\Chat\PrivateChats\PrivateChatStaff(
        $db->getPdo(),
        static fn (int $tenantId): \DateTimeZone => new \DateTimeZone((string) ($settingsService->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC')),
    ),
    $privateGroups,
    $auditLogger,
    $privateChatFiles,
    $privateChatChanged,
);
$privateChatHome = new \Whity\Core\Chat\PrivateChats\PrivateChatHome($privateChatRule, $privateGroups, $privateDirects);
$customerPrivateChats = new \Whity\Api\CustomerPrivateChats($router, $privateChatHome);
$privateDirectsHandler = new \Whity\Api\PrivateDirectsApiHandler($privateDirects);
$router->register('GET',   '/api/me/private-chats/contacts',                 [$privateDirectsHandler, 'contacts'],          null);
$router->register('GET',   '/api/me/private-chats/contacts/{id:\d+}',        [$privateDirectsHandler, 'people'],            null);
$router->register('GET',   '/api/me/private-chats/preferences',              [$privateDirectsHandler, 'preferences'],       null);
$router->register('PATCH', '/api/me/private-chats/preferences',              [$privateDirectsHandler, 'changePreferences'], null);
$router->register('GET',   '/api/me/private-chats/direct',                   [$privateDirectsHandler, 'list'],              null);
$router->register('POST',  '/api/me/private-chats/direct',                   [$privateDirectsHandler, 'open'],              null);
$router->register('GET',   '/api/me/private-chats/direct/{id:\d+}',          [$privateDirectsHandler, 'show'],              null);
$router->register('GET',   '/api/me/private-chats/direct/{id:\d+}/messages', [$privateDirectsHandler, 'messages'],          null);
$router->register('POST',  '/api/me/private-chats/direct/{id:\d+}/messages', [$privateDirectsHandler, 'post'],              null);
$router->register('POST',  '/api/me/private-chats/direct/{id:\d+}/read',     [$privateDirectsHandler, 'read'],              null);
$router->register('PATCH', '/api/me/private-chats/direct/{id:\d+}/notify',   [$privateDirectsHandler, 'notify'],            null);
// Files, taking back, stopping, closing and reports, in both kinds (WHIT-1744).
$privateChatReports = new \Whity\Core\Chat\PrivateChats\PrivateChatReports(
    $db->getPdo(),
    $privateChatRule,
    $privateGroups,
    $privateDirects,
    new \Whity\Core\Chat\PrivateChats\PrivateChatLines($db->getPdo(), $chatRepository, $privateChatFiles, $privateChatChanged),
    $privateChatModerators,
    new \Whity\Core\Tenant\WorkspaceOwners($db->getPdo()),
    $privateChatSettings,
    $auditLogger,
);
// Taking `chat:moderate` away never leaves nobody, while private chats are on.
$lastReportHandler = new \Whity\Core\Chat\PrivateChats\LastReportHandler($db->getPdo(), $privateChatModerators, $privateGroups->on(...), $hookManager);
$rolesHandler->keepAReportHandler($lastReportHandler);
$usersHandler->keepAReportHandler($lastReportHandler);
$usersBulkHandler->keepAReportHandler($lastReportHandler);
$ousHandler->keepAReportHandler($lastReportHandler);
$pluginCoreGrantsHandler->keepAReportHandler($lastReportHandler);
$inboxSourceRegistry->registerCoreSource(
    \Whity\Core\Chat\PrivateChats\PrivateReportsInboxSource::KEY,
    new \Whity\Core\Chat\PrivateChats\PrivateReportsInboxSource(static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatReports => $privateChatReports)
);
$privateChatSafetyHandler = new \Whity\Api\PrivateChatSafetyApiHandler($privateGroups, $privateDirects, $privateChatReports);
$router->register('GET',    '/api/me/private-chats/{id:\d+}/messages/{message:\d+}/report',            [$privateChatSafetyHandler, 'whoHandles'],      null);
$router->register('GET',    '/api/me/private-chats/direct/{id:\d+}/messages/{message:\d+}/report',     [$privateChatSafetyHandler, 'whoHandles'],      null);
$router->register('POST',   '/api/me/private-chats/{id:\d+}/files',                                    [$privateChatSafetyHandler, 'upload'],          null);
$router->register('GET',    '/api/me/private-chats/{id:\d+}/files/{file:\d+}',                         [$privateChatSafetyHandler, 'file'],            null);
$router->register('PATCH',  '/api/me/private-chats/{id:\d+}/messages/{message:\d+}',                   [$privateChatSafetyHandler, 'edit'],            null);
$router->register('DELETE', '/api/me/private-chats/{id:\d+}/messages/{message:\d+}',                   [$privateChatSafetyHandler, 'remove'],          null);
$router->register('POST',   '/api/me/private-chats/{id:\d+}/messages/{message:\d+}/report',            [$privateChatSafetyHandler, 'report'],          null);
$router->register('POST',   '/api/me/private-chats/direct/{id:\d+}/files',                             [$privateChatSafetyHandler, 'upload'],          null);
$router->register('GET',    '/api/me/private-chats/direct/{id:\d+}/files/{file:\d+}',                  [$privateChatSafetyHandler, 'file'],            null);
$router->register('PATCH',  '/api/me/private-chats/direct/{id:\d+}/messages/{message:\d+}',            [$privateChatSafetyHandler, 'edit'],            null);
$router->register('DELETE', '/api/me/private-chats/direct/{id:\d+}/messages/{message:\d+}',            [$privateChatSafetyHandler, 'remove'],          null);
$router->register('POST',   '/api/me/private-chats/direct/{id:\d+}/messages/{message:\d+}/report',     [$privateChatSafetyHandler, 'report'],          null);
$router->register('POST',   '/api/me/private-chats/{id:\d+}/stopped',                                  [$privateChatSafetyHandler, 'stop'],            null);
$router->register('DELETE', '/api/me/private-chats/{id:\d+}/stopped/{person:\d+}',                     [$privateChatSafetyHandler, 'letWrite'],        null);
$router->register('PUT',    '/api/me/private-chats/direct/{id:\d+}/closed',                            [$privateChatSafetyHandler, 'close'],           null);
$router->register('DELETE', '/api/me/private-chats/direct/{id:\d+}/closed',                            [$privateChatSafetyHandler, 'openAgain'],       null);
$router->register('GET',    '/api/me/private-chats/reports',                                           [$privateChatSafetyHandler, 'myReports'],       null);
$router->register('GET',    '/api/me/private-chats/reports/to-decide',                                 [$privateChatSafetyHandler, 'toDecide'],        null);
$router->register('GET',    '/api/me/private-chats/reports/{id:\d+}',                                  [$privateChatSafetyHandler, 'showReport'],      null);
$router->register('GET',    '/api/me/private-chats/reports/{id:\d+}/files/{file:\d+}',                 [$privateChatSafetyHandler, 'reportFile'],      null);
$router->register('POST',   '/api/me/private-chats/reports/{id:\d+}/decide',                           [$privateChatSafetyHandler, 'decide'],          null);
$router->register('POST',   '/api/me/private-chats/reports/{id:\d+}/open-again',                       [$privateChatSafetyHandler, 'openAfterReport'], null);
// A plugin's booking payment step and calendar busy times (SDK 1.98, ADR 0017).
$pluginLoader->setCalendarPlugins($calendarPlugins);
$pluginLoader->setSettingsGuards($settingsGuards);
$settingsGuards->setWorkspaceGate($pluginLoader);
$settingsGuards->setReadOnlyWindow(new \Whity\Core\Settings\GuardReadOnlyWindow($db->getPdo()));
// Plugins' ways for a workspace to take its customers' money (SDK 1.193, WHIT-1518).
$pluginLoader->setPaymentGateways($paymentGateways);
// Plugins' connectors to outside products (SDK 1.214, WHIT-1583).
$pluginLoader->setConnectors($connectorRegistry);
// WHIT-1123: what plugins add to these registries disappears in a workspace
// that has the plugin off.
$agentPresetRegistry->setWorkspaceGate($pluginLoader);
$calendarPlugins->setWorkspaceGate($pluginLoader);
$paymentGateways->setWorkspaceGate($pluginLoader);
$connectorRegistry->setWorkspaceGate($pluginLoader);
$inboxSourceRegistry->setWorkspaceGate($pluginLoader);
$messageChannelRegistry->setWorkspaceGate($pluginLoader);
// A plugin's loyalty card issuers (SDK 1.201, WHIT-1525).
$pluginLoader->setWalletIssuers($walletIssuers);
// WHIT-1554: plugins' row-level datasets in the data feed (SDK 1.202).
$pluginLoader->setFeedDatasets($feedDatasets);
// WHIT-1511: plugins' metrics for KPIs (SDK 1.221).
$pluginLoader->setMetrics($metricRegistry);
// #2862: plugins' live-updates topics (SDK 1.223).
$pluginLoader->setLiveTopics($pluginLiveTopics);
$walletIssuers->setWorkspaceGate($pluginLoader);
// WHIT-1011: plugin SERVICE routes accept a client-credentials token from the
// trusted issuer (SERVICE_TOKEN_ISSUER, else MCP_OAUTH_ISSUER) for a client on
// SERVICE_TOKEN_CLIENTS. Off, so no service route opens, until both are set.
\Whity\Core\Plugin\PluginServiceRoutes::useVerifier(\Whity\Auth\Service\ServiceTokenVerifier::fromEnv(
    (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
    new \Whity\Core\Http\HttpFetcher(),
    new \Whity\Auth\Oidc\JwksProvider(
        static fn(string $uri): array => (new \Whity\Core\Http\HttpFetcher())->getJson($uri) ?? [],
        minRefreshSeconds: 60,
    ),
    $mcpOAuthIssuer,
));
\Whity\register_service(\Whity\Sdk\Billing\PlanCatalogue::class, new \Whity\Core\Plan\HostPlanCatalogue($db->getPdo()));
\Whity\register_service(\Whity\Sdk\Identity\LinkedPeople::class, new \Whity\Core\Identity\HostLinkedPeople($db->getPdo(), $roleChecker, $aiAppMatch));
// The one plugin that sells store licences (SDK 1.86, WHIT-1013). The store resolves
// the host's object, never a plugin's, so no other plugin can answer in its place.
$hostLicenceSales = new \Whity\Core\Billing\HostLicenceSales($logger);
\Whity\register_service(\Whity\Sdk\Billing\LicenceSales::class, $hostLicenceSales);
$pluginLoader->setLicenceSales($hostLicenceSales);
// WHIT-2042: read before the plugins load, so a long-running process notices a change made meanwhile.
$pluginEpochAtLoad = defined('WHITY_HOST_KERNEL_BOOT') ? (new \Whity\Core\Plugin\PluginTopologyEpoch($globalSettingsRepository))->current() : 0;
// Code plugins' template slots and record types as merge fields (SDK 1.56, WHIT-742).
$documentFieldRegistry->followPluginSwitch($codePluginActivation->isVisible(...));
$pluginLoader->setDocumentRegistries($templateSlotRegistry, $documentFieldRegistry, $documentBlockRegistry);
$pluginLoader->load();
// WHIT-1461: a plugin's WorkspaceReports, listed beside core's money reports.
$boundWorkspaceReports = $GLOBALS['whity_services'][\Whity\Sdk\Contribute\WorkspaceReports::class] ?? null;
if ($boundWorkspaceReports instanceof \Whity\Sdk\Contribute\WorkspaceReports) {
    foreach (\Whity\Core\Report\WorkspaceReportsRegistration::register($reportSourceRegistry, $boundWorkspaceReports, $branchedReports, $moneyBranchExists) as $workspaceReportRefused) {
        error_log('[WorkspaceReports] report left out: ' . $workspaceReportRefused);
    }
    // WHIT-1554: and in the data feed, flattened, as Report<Name>.
    foreach ($feedDatasets->registerReports($boundWorkspaceReports, 'Report', $branchedReports, $moneyBranchExists) as $workspaceReportRefused) {
        error_log('[ODataFeed] report left out: ' . $workspaceReportRefused);
    }
}
$pluginLoader->collectMcpPrompts($promptRegistry, $agentContextGrantedNow());
$pluginLoader->collectMcpResources($pluginResources, $agentContextGrantedNow());
// SDK 1.43. Collect FIRST, then hand the deriver the suppressions: a plugin
// that authors its own tools may ask for its routes not to be derived, and the
// deriver has to know that before anything asks it for a tool list.
foreach ($taskaatTools->register($authoredMcpTools) as $taskaatRefused) {
    error_log('[Taskaat] tool refused: ' . $taskaatRefused);
}
$pluginLoader->collectMcpTools($authoredMcpTools);
$toolDeriver->suppressNamespaces($authoredMcpTools->suppressedPlugins());

// #952: everything the MCP layer memoized off the plugin registry is rebuilt
// whenever the registry changes. Announcing a change while continuing to serve
// the pre-change catalogue would be worse than the silence this issue is about:
// the client would refetch, be handed the stale list again, and now believe it
// is current. ToolDeriver's caches and the prompt registry are per-worker, so
// this runs in whichever worker did the reload — the others converge through the
// worker-recycle contract (WC-212), and until they do their catalogue signature
// still reports what they are actually serving, so they stay quiet.
//
// The prompt registry is cleared before re-seeding: the prompts handlers hold
// this exact instance, so it cannot be replaced, and appending to it would leave
// an uninstalled plugin's prompts listed forever.
$refreshMcpCatalog = static function (string $trigger) use (
    $promptRegistry,
    $pluginLoader,
    $mcpCatalogSignature,
    $authoredMcpTools,
    $toolDeriver,
    $pluginResources,
    $agentContextGrantedNow,
    $taskaatTools
): void {
    ToolDeriver::clearCache();
    $promptRegistry->reset();
    CorePrompts::register($promptRegistry);
    $granted = $agentContextGrantedNow();
    $pluginLoader->collectMcpPrompts($promptRegistry, $granted);
    $pluginResources->reset();
    $pluginLoader->collectMcpResources($pluginResources, $granted);
    // #952 applies to TOOLS at least as hard as to prompts: a plugin turned off
    // whose tools stayed listed would leave them CALLABLE, which is an action
    // rather than a listing. Rebuilt from the current plugin set, suppressions
    // included — a suppression from a plugin that is no longer active must stop
    // hiding derived tools.
    $authoredMcpTools->reset();
    $taskaatTools->register($authoredMcpTools);
    $pluginLoader->collectMcpTools($authoredMcpTools);
    $toolDeriver->suppressNamespaces($authoredMcpTools->suppressedPlugins());
    // Last: the signature must be computed from the refreshed catalogue, not the
    // one being replaced.
    $mcpCatalogSignature->invalidate();
};
$pluginLoader->onRegistryChanged($refreshMcpCatalog);
// The producer end of the queue learns the plugin handlers too. $jobsRegistry is
// the SAME object JobsApiHandler already holds, so registering into it now is
// what makes a plugin's submittable job acceptable at POST /api/jobs — and, just
// as importantly, keeps the two ends agreeing: a name the API accepts is a name
// the worker (which discovers the same declarations) can actually run.
$pluginLoader->collectJobs($jobsRegistry);

// Descriptor-derived navigation (WC-169): every validated plugin frontend
// feature gets a menu entry pointing at the dynamic screen route /admin/x/{id}.
// Features are read at dispatch time, so runtime disable drops the entry.
\Whity\Core\PluginNavigationBridge::subscribe($hookManager, $pluginLoader, static fn (): string => $languageRegistry->getCurrentLanguageCode());
\Whity\Core\Plugin\Tenant\TenantPluginNavigation::subscribe($hookManager, $tenantManifestHost, static fn (): string => $languageRegistry->getCurrentLanguageCode());

// WHIT-1247: queue:work, events:relay and the whity-cli kernel boot this same
// wiring through \Whity\Core\Kernel\HostKernel::boot(), so every service a
// plugin's job, async listener or command resolves is the one its routes get.
// They stop here: nothing below serves a request.
if (defined('WHITY_HOST_KERNEL_BOOT')) {
    return [
        'db' => $db,
        'hookManager' => $hookManager,
        'pluginLoader' => $pluginLoader,
        // The one answer to "is this plugin on in this workspace", so a worker
        // that loads plugins itself follows the same switches as a request.
        'workspaceActivation' => $codePluginActivation,
        'pluginEpoch' => $pluginEpochAtLoad,
        // #2205: what a worker resets between jobs, as the request loop does
        // between requests (the job runner resets RoleChecker's caches itself).
        'resetRequest' => static function () use ($tenantManifestHost, $codePluginActivation, $documentFieldRegistry): void {
            $tenantManifestHost->resetRequest();
            $codePluginActivation->resetRequest();
            $documentFieldRegistry->resetRequest();
            \Whity\Mcp\Auth\McpCallerScope::reset();
        },
    ];
}

// Handle requests (persistent worker mode or fallback single-request mode)
$isWorker = function_exists('frankenphp_handle_request');

// Resolve the security hardening headers once (WC-187). They depend only on
// APP_ENV, which is fixed for the worker's lifetime, so this is computed outside
// the request loop and merged into EVERY response below (success, OPTIONS/204
// preflight and the 500 error path) alongside the per-request CORS headers.
$securityHeaders = SecurityHeaders::headers($appEnv);

if ($isWorker) {
    // Dispatch boot hook
    error_log("[FrankenPHP Worker] Booting...");
    // WHIT-2049: a request PHP stops itself still gets a sentence, not an empty page.
    \register_shutdown_function(static fn () => \Whity\Http\FatalAnswer::send(error_get_last()));
    $hookManager->dispatch('worker.boot', []);

    // #2519: track the shared plugin-topology epoch so admin plugin mutations
    // on one FrankenPHP worker converge across the rest of the fleet.
    $pluginTopologyEpoch = new \Whity\Core\Plugin\PluginTopologyEpoch($globalSettingsRepository);
    $workerPluginEpoch = $pluginTopologyEpoch->current();

    // Get max requests from env
    $maxRequests = (int)($_ENV['MAX_REQUESTS'] ?? $_SERVER['MAX_REQUESTS'] ?? 0);

    for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
        // WC-182: the per-request lifecycle log lines are useful when tracing
        // locally but flood the production log (one pair per request), so they
        // are gated behind development/DEBUG. Decision is computed once per
        // iteration and captured by the request closure below.
        $logLifecycle = WorkerRuntime::shouldLogLifecycle($_ENV);
        $keepRunning = \frankenphp_handle_request(static function () use ($kernel, $hookManager, $pluginLoader, $db, $logLifecycle, $securityHeaders, $errorTracker, $tenantManifestHost, $documentFieldRegistry, $publicFormGate, $codePluginActivation, $pluginTopologyEpoch, &$workerPluginEpoch) {
            try {
                // Dispatch request start hook
                if ($logLifecycle) {
                    error_log("[FrankenPHP Worker] Request start");
                }
                $hookManager->dispatch('worker.request.start', []);

                // Plugin hot-reload (WC-8/PR #83): pick up plugins added, modified,
                // or removed on disk since the last request without restarting the
                // worker. This is a cheap no-op when the plugin tree is unchanged,
                // and runs before the kernel handles the request so the new routes
                // are live for this iteration.
                // WC-160: development only. In any other env a file dropped into
                // plugins/ must NOT start executing on the next request (deploy-
                // less code execution); changes take effect via restart/deploy or
                // an explicit, RBAC-protected admin action — which bumps the shared
                // topology epoch (#2519) so sibling workers converge cleanly.
                if (($_ENV['APP_ENV'] ?? 'production') === 'development') {
                    $pluginLoader->reload();
                } else {
                    $pluginTopologyEpoch->syncIfStale($pluginLoader, $workerPluginEpoch);
                }

                // Create request from PHP superglobals
                $request = Request::fromGlobals();
                // #2386 (CE-4): believe X-Whity-Client-Ip only from a trusted proxy.
                \Whity\Core\RateLimit\ClientIp::authenticate($request, $_SERVER);

                // Resolve CORS headers once per request from the allowlist (WC-53).
                // A plugin's public form sets its own (WHIT-906): they never allow credentials.
                $corsHeaders = \Whity\Http\WebsiteCors::owns($request)
                    ? \Whity\Http\WebsiteCors::headers($request->getHeader('Origin'))
                    : ($publicFormGate->ownsCors($request) ? [] : Cors::headers($request->getHeader('Origin')));
                \Whity\Http\FatalAnswer::begin($request, array_merge($corsHeaders, $securityHeaders));

                $websitePreflight = \Whity\Http\WebsiteCors::preflight($request);
                if ($websitePreflight !== null) {
                    $websitePreflight->withHeaders($securityHeaders)->send();
                    return;
                }

                $publicFormPreflight = $publicFormGate->preflight($request);
                if ($publicFormPreflight !== null) {
                    $publicFormPreflight->withHeaders($securityHeaders)->send();
                    return;
                }

                // Handle OPTIONS preflight requests for CORS
                if ($request->getMethod() === 'OPTIONS') {
                    // Even the empty 204 preflight carries the hardening headers (WC-187).
                    $response = new Response(204, '', array_merge($corsHeaders, $securityHeaders));
                    $response->send();
                    return;
                }

                // Handle request through kernel
                $response = $kernel->handle($request);

                // Merge CORS + security hardening headers into the response (WC-53, WC-187).
                // respectingHandlerCsp() lets a handler-set Content-Security-Policy survive
                // (WC-531) — e.g. a plugin serving a self-contained HTML screen — instead of
                // being silently clobbered by the strict JSON-API default. withHeaders()
                // preserves the concrete response type (StreamedResponse etc.) so the
                // streamer is not lost when merging headers.
                $response = $response->withHeaders(array_merge(
                    $corsHeaders,
                    SecurityHeaders::respectingHandlerCsp($securityHeaders, $response->getHeaders(), $request->getPath())
                ));

                // Send response to client
                $response->send();
                // The answer is out: an email that breaks after it must not replace it.
                \Whity\Http\FatalAnswer::end();
                // #1872: work deferred until the client has its answer (a customer
                // team invitation's email). A no-op when nothing was deferred.
                \Whity\Core\Http\AfterResponse::run();
            } catch (\Throwable $e) {
                // Handle any uncaught exceptions
                try {
                    $requestId = \Whity\Core\Observability\ErrorReference::mint();
                    $errorResponse = Response::json(['error' => 'Internal server error', 'reference' => $requestId], 500);
                    // The 500 path is a response a client can receive, so it gets the
                    // hardening headers too (WC-187).
                    $errorHeaders = array_merge(
                        $errorResponse->getHeaders(),
                        Cors::headers($_SERVER['HTTP_ORIGIN'] ?? null),
                        $securityHeaders,
                        [\Whity\Core\Observability\ErrorReference::HEADER => $requestId]
                    );
                    $errorResponse = new Response(500, $errorResponse->getBody(), $errorHeaders);
                    $errorResponse->send();
                } catch (\Throwable $sendError) {
                    // If send also fails, just log it
                    error_log('Failed to send error response: ' . $sendError->getMessage());
                }
                try {
                    if ($db->getPdo()->inTransaction()) {
                        $db->getPdo()->rollBack();
                    }
                    $errorTracker->captureException(
                        $e,
                        \Whity\Core\Observability\ErrorContext::gather($pluginLoader->getPluginMetadata(), $requestId, $kernel->failedInWorkspace())
                    );
                } catch (\Throwable) {
                    // Telemetry must never mask the original error.
                }
                error_log('[' . $requestId . '] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            } finally {
                \Whity\Http\FatalAnswer::end();
                // Dispatch request end hook
                if ($logLifecycle) {
                    error_log("[FrankenPHP Worker] Request end");
                }
                $hookManager->dispatch('worker.request.end', []);
                // Reset tenant context to prevent cross-request leakage
                \Whity\Core\Tenant\TenantContext::reset();
                // Reset the audit actor/IP context for the same reason (WC-34).
                AuditContext::reset();
                // RoleChecker's effective-permission cache is PROCESS-level, so
                // it outlives the request that filled it. Every mutating write
                // calls RoleChecker::clearCache(), but that only clears the ONE
                // worker that served the write — the other workers keep serving
                // the stale set until they recycle. That means a granted
                // permission can stay invisible and, worse, a REVOKED one can
                // stay live. Scope the cache to the request instead; it still
                // de-duplicates the repeated resolutions within a single one.
                RoleChecker::clearCache();
                // WHIT-1994: what broke in a plugin's hooks, brand or menu.
                // The rollback loses nothing a request wants to keep: the answer is
                // sent, AfterResponse and the end-of-request hooks above have run,
                // and resetSessionState() below rolls back whatever is still open.
                foreach ($pluginLoader->takeFaults() as $fault) {
                    try {
                        if ($db->getPdo()->inTransaction()) {
                            $db->getPdo()->rollBack();
                        }
                        $errorTracker->captureException($fault['error'], \Whity\Core\Observability\ErrorContext::gather($pluginLoader->getPluginMetadata(), \Whity\Core\Observability\ErrorContext::newRequestId(), $fault['workspace']));
                    } catch (\Throwable) {
                        // Telemetry must never break the next request. The log has it too.
                    }
                }
                // Nothing deferred by a request that failed may leak into the next.
                \Whity\Core\Http\AfterResponse::reset();
                // WHIT-760: the workspace-plugin reads are per request too.
                $tenantManifestHost->resetRequest();
                $codePluginActivation->resetRequest();
                // WHIT-742: and the workspace record types the field registry read from them.
                $documentFieldRegistry->resetRequest();
                // DB session hygiene (WC-21/PR #84): after the response is sent,
                // roll back any dangling transaction and DISCARD ALL session-local
                // state on the shared worker connection so nothing request-specific
                // (temp tables, SET LOCAL, prepared plans) leaks into the next
                // request the worker serves. No-op when no connection is open.
                $db->resetSessionState();
            }
        });

        // WC-182: a forced full cycle collection on EVERY request adds avoidable
        // CPU work to the hot path. It is now opportunistic: every request in
        // development/DEBUG (so leaks surface eagerly while iterating), and only
        // every WorkerRuntime::GC_CADENCE iterations in production. PHP's
        // automatic cycle collector handles the gaps, and the memory-recycle
        // backstop below remains the hard safety net regardless.
        if (WorkerRuntime::shouldCollectCycles($nbRequests, $_ENV)) {
            gc_collect_cycles();
        }

        // WC-212: a development reload() that detected a MODIFIED already-loaded
        // plugin cannot redefine the class in-process, so it requested a worker
        // recycle. The response for THIS request has already been sent above, so
        // recycling now is safe: FrankenPHP respawns a fresh worker that
        // re-bootstraps and recompiles the (opcache-invalidated) plugin source,
        // serving the new code. Gated to development, mirroring the reload() call.
        if (
            ($_ENV['APP_ENV'] ?? 'production') === 'development'
            && $pluginLoader->consumePendingWorkerRecycle()
        ) {
            error_log("[FrankenPHP Worker] Recycling worker to load modified plugin code.");
            $db->disconnect();
            break;
        }

        // WHIT-1338: a kill imported while this worker runs cannot unload code
        // already in it. Recycle, so the fresh worker's discovery leaves the
        // killed plugin out. Checked at most every 30 seconds per worker.
        if ($pluginLoader->holdsKilledPlugin()) {
            error_log("[FrankenPHP Worker] A loaded plugin was killed by the revocation list. Recycling worker.");
            $db->disconnect();
            break;
        }

        // WHIT-2123: a plugin was updated while this worker had it loaded. Only a
        // fresh worker can run the new version.
        if ($pluginLoader->holdsReplacedCode()) {
            error_log("[FrankenPHP Worker] A loaded plugin was updated. Recycling worker.");
            $db->disconnect();
            break;
        }

        // WHIT-2122: the database was restarted, or the connection reached its age. What was
        // built at the start holds the old connection's handle, so this worker would go on
        // failing. One after the other, so that they don't all start again at once.
        if ($keepRunning && $db->firstConnectionIsGone()) {
            $db->disconnect();
            WorkerRuntime::waitForTurn(sys_get_temp_dir() . '/whity-worker-turn.lock');
            error_log("[FrankenPHP Worker] The database connection was replaced. Recycling worker.");
            break;
        }

        if ($kernel->hasExceededMemoryLimit()) {
            error_log("[FrankenPHP Worker] Memory limit exceeded. Recycling worker gracefully.");
            // Release the worker's database connection eagerly on the memory-recycle
            // break path (WC-21/PR #84) so the dropped worker does not leave its
            // backend lingering until process teardown.
            $db->disconnect();
            break;
        }

        if (!$keepRunning) {
            // Worker shutdown (FrankenPHP asked us to stop). Release the database
            // connection eagerly, rolling back anything left open (WC-21/PR #84).
            $db->disconnect();
            break;
        }
    }
} else {
    // Fallback mode: Handle single request
    try {
        // Create request from PHP superglobals
        $request = Request::fromGlobals();
        // #2386 (CE-4): believe X-Whity-Client-Ip only from a trusted proxy.
        \Whity\Core\RateLimit\ClientIp::authenticate($request, $_SERVER);

        // Resolve CORS headers once per request from the allowlist (WC-53).
        // A plugin's public form sets its own (WHIT-906): they never allow credentials.
        $corsHeaders = \Whity\Http\WebsiteCors::owns($request)
            ? \Whity\Http\WebsiteCors::headers($request->getHeader('Origin'))
            : ($publicFormGate->ownsCors($request) ? [] : Cors::headers($request->getHeader('Origin')));

        $websitePreflight = \Whity\Http\WebsiteCors::preflight($request);
        if ($websitePreflight !== null) {
            $websitePreflight->withHeaders($securityHeaders)->send();
            exit;
        }

        $publicFormPreflight = $publicFormGate->preflight($request);
        if ($publicFormPreflight !== null) {
            $publicFormPreflight->withHeaders($securityHeaders)->send();
            exit;
        }

        // Handle OPTIONS preflight requests for CORS
        if ($request->getMethod() === 'OPTIONS') {
            // Even the empty 204 preflight carries the hardening headers (WC-187).
            $response = new Response(204, '', array_merge($corsHeaders, $securityHeaders));
            $response->send();
            exit;
        }

        // Handle request through kernel
        $response = $kernel->handle($request);

        // Merge CORS + security hardening headers into the response (WC-53, WC-187).
        // respectingHandlerCsp() lets a handler-set Content-Security-Policy survive
        // (WC-531) — e.g. a plugin serving a self-contained HTML screen — instead of
        // being silently clobbered by the strict JSON-API default. withHeaders()
        // preserves the concrete response type (StreamedResponse etc.) so the
        // streamer is not lost when merging headers.
        $response = $response->withHeaders(array_merge(
            $corsHeaders,
            SecurityHeaders::respectingHandlerCsp($securityHeaders, $response->getHeaders(), $request->getPath())
        ));

        // Send response to client
        $response->send();
        \Whity\Core\Http\AfterResponse::run();
    } catch (\Throwable $e) {
        // Handle any uncaught exceptions
        try {
            $requestId = \Whity\Core\Observability\ErrorReference::mint();
            $errorResponse = Response::json(['error' => 'Internal server error', 'reference' => $requestId], 500);
            // The 500 path is a response a client can receive, so it gets the
            // hardening headers too (WC-187).
            $errorHeaders = array_merge(
                $errorResponse->getHeaders(),
                Cors::headers($_SERVER['HTTP_ORIGIN'] ?? null),
                $securityHeaders,
                [\Whity\Core\Observability\ErrorReference::HEADER => $requestId]
            );
            $errorResponse = new Response(500, $errorResponse->getBody(), $errorHeaders);
            $errorResponse->send();
        } catch (\Throwable $sendError) {
            // If send also fails, just log it
            error_log('Failed to send error response: ' . $sendError->getMessage());
        }
        try {
            if ($db->getPdo()->inTransaction()) {
                $db->getPdo()->rollBack();
            }
            $errorTracker->captureException(
                $e,
                \Whity\Core\Observability\ErrorContext::gather($pluginLoader->getPluginMetadata(), $requestId, $kernel->failedInWorkspace())
            );
        } catch (\Throwable) {
            // Telemetry must never mask the original error.
        }
        error_log('[' . $requestId . '] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    } finally {
        \Whity\Core\Tenant\TenantContext::reset();
        AuditContext::reset();
        // Same reasoning as the worker loop above: the effective-permission
        // cache must not outlive the request that filled it.
        RoleChecker::clearCache();
        \Whity\Core\Http\AfterResponse::reset();
        $tenantManifestHost->resetRequest();
        $codePluginActivation->resetRequest();
        $documentFieldRegistry->resetRequest();
    }
}

