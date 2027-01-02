<?php

declare(strict_types=1);

namespace Whity\Core;

use ReflectionClass;
use Throwable;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\InvalidPluginAuditEventException;
use Whity\Sdk\PluginEventsInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\InvalidPermissionException;
use Whity\Core\RBAC\InvalidResourceTypeException;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Health\HealthProbeRegistry;
use Whity\Core\Health\InvalidHealthProbeException;
use Whity\Core\Ou\InvalidOuTypeException;
use Whity\Core\Document\Routing\InvalidRoutingRuleException;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Ou\OuTypeRegistry;
use Whity\Core\TimeWindow\InvalidWindowTypeException;
use Whity\Core\TimeWindow\WindowTypeRegistry;
use Whity\Sdk\Health\PluginHealthProbesInterface;
use Whity\Core\DataType\DataTypeRegistry;
use Whity\Core\DataType\InvalidDataTypeException;
use Whity\Core\Tenant\TableOwnershipException;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Queue\InvalidPluginJobException;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Settings\InvalidSettingDeclarationException;
use Whity\Core\Settings\PluginSettingsRegistry;
use Whity\Sdk\Secrets\PluginSecretFieldsInterface;
use Whity\Sdk\Settings\PluginSettingsInterface;
use Whity\Sdk\DataType\PluginDataTypesInterface;
use Whity\Sdk\Ou\PluginOuTypesInterface;
use Whity\Sdk\Routing\PluginRoutingRulesInterface;
use Whity\Sdk\TimeWindow\PluginWindowTypesInterface;
use Whity\Sdk\Rbac\PluginResourceTypesInterface;
use Whity\Sdk\Tenant\PluginTablesInterface;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Tenant\TenantContext;
use Psr\Log\LoggerInterface;
use Composer\Semver\Semver;
use Whity\Core\Update\ZeroMajorCaret;
use Whity\Sdk\Frontend\Blocks\BlockText;
use Whity\Sdk\Frontend\Blocks\BlockValidator;
use Whity\Sdk\I18n\LocalizedText;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Manifest\ManifestPlugin;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Mcp\Prompts\Prompt;
use Whity\Mcp\Prompts\PromptArgument;
use Whity\Mcp\Prompts\PromptMessage;
use Whity\Mcp\Prompts\PromptRegistry;
use Whity\Mcp\Resources\PluginResourceRegistry;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\CoreToolsets;
use Whity\Sdk\PluginAgentPresetsInterface;
use Whity\Sdk\PluginAgentsInterface;
use Whity\Sdk\PluginHomeCardInterface;
use Whity\Sdk\Manifest\HomeCardValidator;
use Whity\Sdk\PluginDocumentsInterface;
use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginJobsInterface;
use Whity\Sdk\PluginMcpInterface;
use Whity\Sdk\PluginMcpResourcesInterface;
use Whity\Sdk\PluginMcpToolsInterface;
use Whity\Sdk\PluginMcpToolsetsInterface;
use Whity\Sdk\Contribute\PluginMcpGuidanceInterface;
use Whity\Sdk\PluginRequirementsInterface;
use Whity\Core\Entitlement\PluginEntitlements;
use Whity\Sdk\PluginEntitlementsInterface;
use Whity\Sdk\PluginRolesInterface;
use Whity\Sdk\PluginThemeInterface;
use Whity\Sdk\PluginBillingPortalInterface;
use Whity\Sdk\PluginBookingPaymentInterface;
use Whity\Sdk\PluginCalendarBusyInterface;
use Whity\Core\Calendar\CalendarPlugins;
use Whity\Sdk\PluginInboxSourcesInterface;
use Whity\Sdk\PluginMessageChannelsInterface;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Billing\External\PluginBillingPortals;
use Whity\Core\Billing\HostLicenceSales;
use Whity\Sdk\PluginLicenceSalesInterface;
use Whity\Sdk\Sdk;

/**
 * Plugin loader for dynamic discovery and registration
 *
 * Scans a directory for PHP files, uses reflection to check if they implement
 * the SDK plugin contract ({@see \Whity\Sdk\PluginInterface}, WC-162), and
 * registers their routes, permissions, and hooks.
 */
class PluginLoader implements \Whity\Core\Plugin\Workspace\PluginWorkspaceGate
{
    /** Arguments and messages kept per plugin prompt, and the length of each message (SDK 1.80). */
    private const MAX_PROMPT_ITEMS = 20;
    private const MAX_PROMPT_TEXT  = 8000;

    /**
     * The mandated `resource:action` permission pattern (WC-13/WC-169).
     *
     * Mirrors {@see \Whity\Core\RBAC\PermissionRegistry}'s validation so a
     * route-level `requiredPermission` and a frontend descriptor's
     * `requiredPermission` are held to the same contract.
     */
    private const PERMISSION_PATTERN = '/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/';

    /** A route may also stand on one of core's own slugs, and some have a hyphen (`desktop-plugins:read`). */
    private const ROUTE_PERMISSION_PATTERN = '/^[a-z][a-z0-9_-]*:[a-z][a-z0-9_-]*$/';

    /**
     * The kebab-case slug pattern for frontend feature descriptor ids (WC-169).
     */
    private const FEATURE_ID_PATTERN = '/^[a-z][a-z0-9-]*$/';

    /**
     * Sentinel marker file written inside a directory plugin to persist an
     * administrative disable across workers (WC-210).
     *
     * Single-file plugins persist a disable by renaming `Foo.php` to
     * `Foo.php.disabled` (which discovery already skips), but renaming a
     * directory plugin's entry file would break its PSR-4 autoload path, so a
     * directory plugin is instead disabled by writing an empty `.disabled`
     * marker into its folder. Discovery honours both signals so any FRESH
     * loader (i.e. another FrankenPHP worker) converges on the same state.
     */
    public const DIR_DISABLED_SENTINEL = '.disabled';

    /**
     * @var string Directory containing plugin files
     */
    private string $pluginDir;

    /**
     * @var Router Router instance for registering plugins
     */
    private Router $router;

    /**
     * @var PermissionRegistry|null Permission registry instance
     */
    private ?PermissionRegistry $permissionRegistry;

    /**
     * Optional catalogue of plugin-declared resource types (WC-712 §2).
     *
     * Null in hosts that have not wired one; declarations are then skipped
     * rather than failing, matching how a null permission registry behaves.
     */
    private ?ResourceTypeRegistry $resourceTypeRegistry = null;

    /**
     * Optional catalogue of plugin-contributed OU types (#822).
     *
     * Null in hosts that have not wired one; declarations are then skipped
     * rather than failing, matching how a null permission registry behaves.
     */
    private ?OuTypeRegistry $ouTypeRegistry = null;

    private ?RoutingRuleRegistry $routingRuleRegistry = null;

    /**
     * Catalogue of plugin-contributed TIME-WINDOW types (#1070).
     *
     * Null when the host wires none, in which case declarations are skipped
     * rather than failing — the same optionality every other contribution point
     * here has.
     */
    private ?WindowTypeRegistry $windowTypeRegistry = null;

    /** Where a plugin-provided billing portal goes (SDK 1.77); null means plugins cannot sell. */
    private ?PluginBillingPortals $billingPortals = null;
    private ?InboxSourceRegistry $inboxSources = null;
    private ?CalendarPlugins $calendarPlugins = null;
    private ?\Whity\Core\Settings\SettingsGuards $settingsGuards = null;

    private ?\Whity\Core\Payments\Gateways $paymentGateways = null;
    private ?\Whity\Core\Connectors\Connectors $connectors = null;
    private ?MessageChannelRegistry $messageChannels = null;
    private ?\Whity\Core\Chat\Lists\ChatListRegistry $chatLists = null;

    private ?\Whity\Core\Loyalty\WalletIssuers $walletIssuers = null;

    private ?\Whity\Core\Report\Feed\FeedDatasetRegistry $feedDatasets = null;

    /** What KPIs can be counted from (SDK 1.221, WHIT-1511). */
    private ?\Whity\Core\Goals\MetricRegistry $metrics = null;
    private ?\Whity\Core\Realtime\PluginLiveTopics $liveTopics = null;

    /** Where a plugin's licence seller goes (SDK 1.86); null means plugins cannot sell licences. */
    private ?HostLicenceSales $licenceSales = null;

    /**
     * Optional catalogue of plugin-contributed status-page probes.
     *
     * Null in hosts that have not wired one (and in the many tests that build a
     * bare loader); declarations are then skipped rather than failing, matching
     * how a null permission or resource-type registry behaves.
     */
    private ?HealthProbeRegistry $healthProbeRegistry = null;

    /**
     * Optional map of which source owns which database table (WC-723 Piece 1).
     *
     * Null in hosts that have not wired one; declarations are then skipped
     * rather than failing, matching how a null permission registry behaves.
     */
    private ?TableOwnershipRegistry $tableOwnershipRegistry = null;

    /**
     * Optional catalogue of plugin-declared data types (WC-723 Piece 2).
     *
     * Null in hosts that have not wired one. A data type is only registerable
     * when the ownership registry above is also present, since every table it
     * names must be one this plugin owns.
     */
    private ?DataTypeRegistry $dataTypeRegistry = null;

    // Where code plugins' template slots and merge-field record types go
    // (SDK 1.56, WHIT-742). Set by both entry points before load().
    private ?\Whity\Core\Document\Slots\TemplateSlotRegistry $templateSlotRegistry = null;

    /** Blocks plugins add to the document editor (SDK 1.103, editor M7). */
    private ?\Whity\Core\Document\Blocks\DocumentBlockRegistry $documentBlockRegistry = null;
    private ?\Whity\Core\Agent\AgentPresetRegistry $agentPresetRegistry = null;
    private ?\Whity\Core\Document\Fields\DocumentFieldRegistry $documentFieldRegistry = null;

    /**
     * Optional catalogue of plugin-declared SETTINGS (#713 item 1).
     *
     * Null in hosts that have not wired one; declarations are then skipped
     * rather than failing, matching how a null permission registry behaves.
     */
    private ?PluginSettingsRegistry $pluginSettingsRegistry = null;

    /**
     * Optional audit writer that plugin-declared events are subscribed to
     * ({@see \Whity\Sdk\PluginEventsInterface}, SDK 1.29).
     *
     * Null in hosts that have not wired one (the plugin smoke test), where
     * declarations are skipped rather than failing — the same behaviour a null
     * permission registry has. Wired together with the hook manager or not at
     * all: a logger with no hook manager has nothing to subscribe to.
     *
     * The CLI wired one in #931 and the `queue:work` worker in #935, so the two
     * unattended paths now record what they do. This list is worth keeping
     * accurate: while it named the CLI, it read as a deliberate exemption rather
     * than a gap, which is part of why the worker's went unnoticed.
     */
    private ?AuditLogger $auditLogger = null;

    /**
     * Which workspaces have each code plugin on (WHIT-1122). Null means every
     * plugin is on everywhere, as before.
     */
    private ?\Whity\Core\Plugin\Workspace\CodePluginActivation $workspaceActivation = null;

    /**
     * @var HookManager|null Hook manager instance
     */
    private ?HookManager $hookManager;

    /**
     * @var LoggerInterface|null Logger instance
     */
    private ?LoggerInterface $logger;

    /**
     * Optional seeder for plugin-declared roles and permission grants.
     *
     * When wired, it is invoked after a plugin registers successfully so that
     * custom roles and grants are persisted to the database. On reload/unregister
     * it removes the grants (but retains the role rows — conservative approach).
     */
    private ?PluginRoleSeeder $roleSeeder;

    /**
     * Optional host callback fired after the set of registered plugin
     * capabilities changes (#952).
     *
     * The host wires this to whatever it memoized off the registry — the MCP
     * catalogue is the reason it exists. A worker that reloads plugins but keeps
     * serving a tool list derived before the reload is not merely slow to catch
     * up: it is a server that announces a change and then answers with the old
     * answer, which is worse than never announcing at all.
     *
     * Null in hosts that memoize nothing (the CLI, the plugin smoke test), which
     * is why it is a nullable seam rather than a constructor requirement.
     *
     * @var (\Closure(string): void)|null
     */
    private ?\Closure $registryChangeListener = null;

    /**
     * @var array<PluginInterface> Registered plugins
     */
    private array $plugins = [];

    /**
     * Registration bookkeeping per plugin, keyed by the plugin's original FQCN.
     *
     * Tracks what each plugin registered so it can be cleanly unregistered when
     * its file is modified or removed during a hot reload, or administratively
     * disabled via the admin API. The plugin instance is retained so a disabled
     * plugin can be re-registered (re-enabled) without re-reading it from disk.
     *
     * `droppedFrontendFeatures` records the descriptors this plugin declared
     * and did NOT get (#953). It is kept beside the ones that survived for the
     * same reason the survivors are kept at all: an administrator asking "why
     * is that screen not in my navigation?" has no other place to look, and
     * until now the answer existed only in a container log.
     *
     * @var array<string, array{plugin: PluginInterface, namespacePrefix: string, hooks: array<array{event: string, callback: callable}>, frontendFeatures: list<array<string, mixed>>, droppedFrontendFeatures: list<array{plugin: string, featureId: string|null, reason: string}>, themeOverrideRoute: array{plugin: string, path: string, requiredPermission: ?string, handler: callable}|null, homeCard: array<string, mixed>|null}>
     */
    private array $registeredPlugins = [];

    /**
     * Frontend feature descriptor ids claimed so far, id => plugin key (WC-169).
     *
     * Descriptor ids are unique across ALL plugins: the first claimant
     * (discovery order) wins; a later duplicate is dropped with a warning. A
     * plugin re-claiming its own id (re-enable after an administrative
     * disable) is idempotent.
     *
     * @var array<string, string>
     */
    private array $claimedFeatureIds = [];

    /**
     * Permission name => owning plugin key (original FQCN), first declarant
     * (discovery order) wins. Frontend descriptors may only be gated on a
     * permission the declaring plugin actually OWNS — a later plugin
     * re-declaring the same name cannot gate screens on it, and core
     * permission names are never plugin-ownable (see
     * {@see validateFrontendFeature()}).
     *
     * @var array<string, string>
     */
    private array $claimedPermissions = [];

    /**
     * Plugin keys (original FQCNs) whose routes/hooks were torn down by an
     * administrative {@see disablePlugin()} call.
     *
     * Distinguishes an administratively disabled plugin (capabilities removed and
     * needing re-registration on re-enable) from an auto-failed plugin (whose
     * capabilities remain registered, short-circuited by the error boundary).
     *
     * @var array<string, true>
     */
    private array $administrativelyDisabled = [];

    /**
     * FQCNs discovered inside a directory carrying a {@see DIR_DISABLED_SENTINEL}
     * marker, captured by {@see discover()} so {@see loadDiscovered()} can
     * register them into the Disabled lifecycle state (routes NOT registered)
     * rather than Active. This is how a fresh worker converges on a persisted
     * administrative disable for a directory plugin (WC-210).
     *
     * @var array<string, true>
     */
    private array $discoveredDisabledByDisk = [];

    /**
     * Disabled DIRECTORY plugins discovered on disk but DELIBERATELY NOT loaded
     * into this process: FQCN (resolved lexically/by tokenizer, never by
     * executing the file) => the plugin's entry file path (WC-220 M4).
     *
     * A disabled plugin contributes no routes or hooks, so there is no reason to
     * `require`/instantiate its (untrusted) code in the host worker — doing so
     * would run its top-level + constructor code and transiently register its
     * routes before tearing them down. Instead such a plugin is LISTED (a
     * Disabled lifecycle is registered for it and {@see getPluginMetadata()}
     * surfaces it) but UNLOADED; its code is `require`d + instantiated only when
     * it is explicitly enabled (see {@see loadDisabledDirectoryPlugin()}). The
     * entry file is retained so enable can load it without a full disk rescan.
     *
     * @var array<string, string>
     */
    private array $disabledDirectoryPlugins = [];

    /**
     * Each discovered plugin's declared requirements, as the gates last saw
     * them (WHIT-587). The update pre-flight replays the core-version and
     * dependency gates against a TARGET core version from these, so it must
     * read the same snapshot the loader decided on, not ask the plugins again.
     * Keyed by declared plugin name; only plugins whose declaration could be
     * read are here.
     *
     * @var array<string, array{name: string, version: string, core_constraint: string, dependencies: array<string, string>}>
     */
    private array $declaredRequirements = [];

    /**
     * Per-plugin lifecycle state machines, keyed by the plugin's original FQCN.
     *
     * Extends (does not duplicate) the registeredPlugins bookkeeping: while
     * registeredPlugins tracks what each plugin registered so it can be cleanly
     * unregistered, this tracks each plugin's runtime health (state + error
     * counters) so the error boundary can fail a misbehaving plugin and the
     * admin API can report and re-enable it. Worker-level state by design.
     *
     * @var array<string, PluginLifecycle>
     */
    private array $lifecycles = [];

    /**
     * Content hash of the source most recently loaded for each plugin FQCN.
     *
     * Survives unregister cycles because it reflects what is actually compiled
     * into this PHP process. Used to detect when an already-loaded plugin
     * class's source changed between reloads: such a class cannot be redefined
     * in-process, so instead of re-evaluating it the loader requests a worker
     * recycle (see {@see materializeClass()} and
     * {@see consumePendingWorkerRecycle()}).
     *
     * @var array<string, string>
     */
    private array $loadedContentHashes = [];

    /** @var array<string, true> Plugins whose files were replaced after this worker loaded them. */
    private array $replacedCode = [];

    /**
     * Set when {@see materializeClass()} sees an already-loaded plugin class
     * whose source changed on disk (WC-212).
     *
     * A PHP class cannot be redefined once it is `require`d into a long-lived
     * FrankenPHP worker, so the only honest way to serve the new code is to
     * recycle the worker (FrankenPHP respawns a fresh one that recompiles the
     * opcache-invalidated source). The worker loop reads-and-clears this flag
     * once per request via {@see consumePendingWorkerRecycle()} and breaks the
     * loop after the response has been sent. Per-loader-instance state by
     * design: the loader is a long-lived worker singleton, and the flag is
     * reset each request when the loop consumes it.
     *
     * Only a CONTENT CHANGE of a previously-loaded class sets this flag.
     * Additions create brand-new classes that load cleanly in-process, and
     * removals merely unregister — neither requires a recycle.
     */
    private bool $pendingWorkerRecycle = false;

    /**
     * Whether a signed revocation list killed a plugin, by its name (WHIT-1338).
     * Null until a host wires it; then discovery never `require`s a killed
     * plugin's code. See {@see setKillSwitch()}.
     *
     * @var (\Closure(string): bool)|null
     */
    private ?\Closure $killSwitch = null;

    /**
     * Killed plugins found by the last discovery, by FQCN. They are listed like
     * disabled ones but never materialised, so no enable path runs their code.
     *
     * @var array<string, true>
     */
    private array $killedPlugins = [];

    /** When {@see holdsKilledPlugin()} last asked the kill switch (unix seconds). */
    private int $killCheckedAt = 0;

    /**
     * Snapshot of the plugin-tree fingerprint captured at the last load/reload.
     *
     * Maps each plugin PHP file path to a "mtime:size" signature. Comparing this
     * against a freshly computed fingerprint tells us whether anything on disk
     * changed since the worker last loaded plugins.
     *
     * @var array<string, string>
     */
    private array $fingerprint = [];

    /**
     * @var bool Whether plugins have been loaded at least once in this process
     */
    private bool $loaded = false;

    /**
     * @var string|null Cache file path for the manifest
     */
    private ?string $cacheFile = null;

    /**
     * @var array<string, string> PSR-4 namespace mappings (prefix => path)
     */
    private static array $psr4Mappings = [];

    /**
     * @var bool Whether the autoloader has been registered
     */
    private static bool $autoloaderRegistered = false;

    /**
     * Constructor
     *
     * @param string               $pluginDir          Directory path containing plugin files
     * @param Router               $router             Router instance to register plugins with
     * @param PermissionRegistry|null $permissionRegistry Optional permission registry
     * @param HookManager|null     $hookManager        Optional hook manager
     * @param LoggerInterface|null $logger             Optional logger instance
     * @param PluginRoleSeeder|null $roleSeeder         Optional seeder for plugin-declared roles
     * @param ResourceTypeRegistry|null $resourceTypeRegistry Optional resource-type catalogue
     * @param HealthProbeRegistry|null $healthProbeRegistry Optional status-page probe catalogue
     * @param ResourceTypeRegistry|null $resourceTypeRegistry Optional catalogue of plugin resource types
     * @param TableOwnershipRegistry|null $tableOwnershipRegistry Optional loader-stamped table-ownership map
     * @param DataTypeRegistry|null $dataTypeRegistry   Optional catalogue of plugin-declared data types
     * @param PluginSettingsRegistry|null $pluginSettingsRegistry Optional catalogue of plugin-declared settings
     * @param AuditLogger|null $auditLogger Optional audit writer for plugin-declared events
     * @param OuTypeRegistry|null $ouTypeRegistry Optional catalogue of plugin-contributed OU types
     * @param RoutingRuleRegistry|null $routingRuleRegistry Optional catalogue of plugin-contributed document routing rules
     * @param WindowTypeRegistry|null $windowTypeRegistry Optional catalogue of plugin-contributed time-window types
     */
    public function __construct(
        string $pluginDir,
        Router $router,
        ?PermissionRegistry $permissionRegistry = null,
        ?HookManager $hookManager = null,
        ?LoggerInterface $logger = null,
        ?PluginRoleSeeder $roleSeeder = null,
        ?ResourceTypeRegistry $resourceTypeRegistry = null,
        ?HealthProbeRegistry $healthProbeRegistry = null,
        ?TableOwnershipRegistry $tableOwnershipRegistry = null,
        ?DataTypeRegistry $dataTypeRegistry = null,
        ?PluginSettingsRegistry $pluginSettingsRegistry = null,
        ?AuditLogger $auditLogger = null,
        ?OuTypeRegistry $ouTypeRegistry = null,
        ?RoutingRuleRegistry $routingRuleRegistry = null,
        ?WindowTypeRegistry $windowTypeRegistry = null
    ) {
        $this->pluginDir = $pluginDir;
        $this->router = $router;
        $this->permissionRegistry = $permissionRegistry;
        $this->resourceTypeRegistry = $resourceTypeRegistry;
        $this->ouTypeRegistry = $ouTypeRegistry;
        $this->routingRuleRegistry = $routingRuleRegistry;
        $this->windowTypeRegistry = $windowTypeRegistry;
        $this->healthProbeRegistry = $healthProbeRegistry;
        $this->tableOwnershipRegistry = $tableOwnershipRegistry;
        $this->dataTypeRegistry = $dataTypeRegistry;
        $this->pluginSettingsRegistry = $pluginSettingsRegistry;
        $this->auditLogger = $auditLogger;
        $this->hookManager = $hookManager;
        $this->logger = $logger;
        $this->roleSeeder = $roleSeeder;

        $this->registerAutoloader();
    }

    /**
     * Accept a plugin's billing portal (SDK 1.77, WHIT-1010).
     *
     * A setter rather than another constructor argument: the portal slot is
     * built beside the billing handler, and the constructor's positional list
     * is already long enough that one more is a merge hazard for every lane.
     */
    public function setBillingPortals(PluginBillingPortals $billingPortals): void
    {
        $this->billingPortals = $billingPortals;
    }

    /** WHIT-2114: the plugins that answer before their own settings change. */
    public function setSettingsGuards(\Whity\Core\Settings\SettingsGuards $settingsGuards): void
    {
        $this->settingsGuards = $settingsGuards;
    }

    /** Accept a booking payment step and calendar busy times (SDK 1.98, ADR 0017). */
    public function setCalendarPlugins(CalendarPlugins $calendarPlugins): void
    {
        $this->calendarPlugins = $calendarPlugins;
    }

    /** Accept ways for a workspace to take its customers' money (SDK 1.193, WHIT-1518). */
    public function setPaymentGateways(\Whity\Core\Payments\Gateways $gateways): void
    {
        $this->paymentGateways = $gateways;
    }

    /** Accept connectors to outside products (SDK 1.214, WHIT-1583). */
    public function setConnectors(\Whity\Core\Connectors\Connectors $connectors): void
    {
        $this->connectors = $connectors;
    }

    /** Accept plugins' inbox sources (SDK 1.97, #881), stored as `<plugin>:<key>`. */
    public function setInboxSources(InboxSourceRegistry $inboxSources): void
    {
        $this->inboxSources = $inboxSources;
    }

    /** Accept plugins' lists for private chats (SDK 1.243, WHIT-1741). */
    public function setChatLists(\Whity\Core\Chat\Lists\ChatListRegistry $chatLists): void
    {
        $this->chatLists = $chatLists;
    }

    /** Accept plugins' message channels (SDK 1.97, ADR 0016), stored as `<plugin>:<key>`. */
    public function setMessageChannels(MessageChannelRegistry $messageChannels): void
    {
        $this->messageChannels = $messageChannels;
    }

    /** Accept plugins' row-level data feed datasets (SDK 1.202, WHIT-1554). */
    public function setFeedDatasets(\Whity\Core\Report\Feed\FeedDatasetRegistry $feedDatasets): void
    {
        $this->feedDatasets = $feedDatasets;
    }

    /** Accept plugins' metrics for KPIs (SDK 1.221, WHIT-1511). */
    public function setMetrics(\Whity\Core\Goals\MetricRegistry $metrics): void
    {
        $this->metrics = $metrics;
    }

    /** Accept plugins' live-updates topics (SDK 1.223, #2862). */
    public function setLiveTopics(\Whity\Core\Realtime\PluginLiveTopics $liveTopics): void
    {
        $this->liveTopics = $liveTopics;
    }

    /** Accept plugins' loyalty card issuers (SDK 1.201, WHIT-1525). */
    public function setWalletIssuers(\Whity\Core\Loyalty\WalletIssuers $walletIssuers): void
    {
        $this->walletIssuers = $walletIssuers;
    }

    /** Accept a plugin's store-licence seller (SDK 1.86, WHIT-1013). One per deployment. */
    public function setLicenceSales(HostLicenceSales $licenceSales): void
    {
        $this->licenceSales = $licenceSales;
    }

    /**
     * Tell discovery which plugins a signed revocation list killed (WHIT-1338).
     *
     * Killing a plugin already turns it off at every request surface
     * (CodePluginActivation, WHIT-1277). That is not enough on its own: a
     * worker that `require`s the plugin still runs its file-level code, its
     * constructor and anything it attaches outside the gated surfaces. With
     * this set, discovery lists a killed directory plugin the way it lists a
     * disabled one, without ever loading its code, so every worker, CLI run
     * and queue worker that starts after the kill leaves it out.
     *
     * A kill switch that fails (no database yet, a broken query) answers "not
     * killed": the request-time gate still applies, and refusing to load every
     * plugin because the list could not be read would take the host down.
     *
     * @param \Closure(string): bool $isKilled Plugin name to killed or not.
     */
    public function setKillSwitch(\Closure $isKilled): void
    {
        $this->killSwitch = $isKilled;
    }

    /**
     * Whether this worker has a killed plugin's code loaded (WHIT-1338).
     *
     * A kill imported while a worker runs cannot unload code already in it, so
     * the worker loop asks this after each response and recycles the worker
     * when it answers true; the fresh worker's discovery then skips the plugin.
     * Asks the kill switch at most once per $everySeconds, so the read costs
     * one query per worker per interval, not per request.
     */
    public function holdsKilledPlugin(int $everySeconds = 30, ?int $now = null): bool
    {
        if ($this->killSwitch === null) {
            return false;
        }
        $now ??= time();
        if ($now - $this->killCheckedAt < $everySeconds) {
            return false;
        }
        $this->killCheckedAt = $now;

        return $this->killedPluginsHeld() !== [];
    }

    /**
     * The killed plugins whose code this process has loaded.
     *
     * @return list<string>
     */
    public function killedPluginsHeld(): array
    {
        $held = [];
        foreach ($this->registeredPlugins as $entry) {
            $name = $entry['plugin']->getName();
            if ($this->isKilledName($name)) {
                $held[] = $name;
            }
        }

        return $held;
    }

    /**
     * Whether this worker loaded code of a plugin whose files were replaced since,
     * as a store update does (WHIT-2123).
     *
     * PHP can't load a class twice, so this worker would go on with the old version,
     * and turning the plugin on here would run the old version's migrations under the
     * new version's name. The worker loop asks this after each response and starts a
     * fresh worker, which loads what is on disk.
     *
     * @param ?string $pluginKey One plugin, or null for any.
     */
    public function holdsReplacedCode(?string $pluginKey = null): bool
    {
        return $pluginKey === null ? $this->replacedCode !== [] : isset($this->replacedCode[$pluginKey]);
    }

    /**
     * Only `.php` files count, and a single file keeps its name when it is turned
     * off, so switching a plugin on or off is not a replacement. In development the
     * loader already asks for a fresh worker itself (WC-212).
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    private function noteReplacedCode(array $before, array $after): void
    {
        if (($_ENV['APP_ENV'] ?? 'production') === 'development') {
            return;
        }
        $sources = static function (array $files): array {
            $out = [];
            foreach ($files as $path => $signature) {
                $path = preg_replace('/\\.php\\.disabled$/', '.php', (string) $path) ?? (string) $path;
                if (str_ends_with($path, '.php')) {
                    $out[$path] = $signature;
                }
            }

            return $out;
        };
        $before = $sources($before);
        $after = $sources($after);
        $changed = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
        foreach ($changed === [] ? [] : array_keys($this->loadedContentHashes) as $pluginKey) {
            $path = $this->resolvePluginDirectory($pluginKey, self::installedName($pluginKey));
            $real = $path === null ? false : realpath($path);
            if ($real === false) {
                continue; // removed: nothing here can turn it on again
            }
            $root = preg_replace('/\\.php\\.disabled$/', '.php', str_replace('\\', '/', $real));
            foreach ($changed as $file) {
                if ($file === $root || str_starts_with($file, $root . '/')) {
                    $this->replacedCode[$pluginKey] = true;
                    break;
                }
            }
        }
    }

    /** The kill switch's answer for a plugin name; false when none is set or it fails. */
    private function isKilledName(string $pluginName): bool
    {
        if ($this->killSwitch === null || $pluginName === '') {
            return false;
        }
        try {
            return ($this->killSwitch)($pluginName) === true;
        } catch (\Throwable $e) {
            error_log('[PluginLoader] kill switch unreadable, loading plugins as usual: ' . $e::class);

            return false;
        }
    }

    /**
     * The plugin name a directory plugin's FQCN stands for, without running it:
     * the namespace root is the directory name, which the installer requires to
     * equal getName() (the same convention as registerDisabledPlaceholder()).
     */
    private static function pluginNameFromFqcn(string $fqcn): string
    {
        return explode('\\', ltrim($fqcn, '\\'))[0];
    }

    /**
     * The name on disk a plugin's class came from, which is the name its install
     * record has: the folder, or the file for a plugin of one file. Unlike
     * getName(), the plugin can't answer something else at run time.
     */
    private static function installedName(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');

        return str_starts_with($fqcn, 'Whity\\Plugins\\') ? substr($fqcn, strlen('Whity\\Plugins\\')) : self::pluginNameFromFqcn($fqcn);
    }

    /** Switch plugins on and off per workspace (WHIT-1122). */
    public function setWorkspaceActivation(\Whity\Core\Plugin\Workspace\CodePluginActivation $activation): void
    {
        $this->workspaceActivation = $activation;
    }

    /**
     * Is this plugin off for the current request's workspace (WHIT-1122)?
     * The system workspace and work with no workspace see every plugin on.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     */
    public function isOffForWorkspace(string $pluginKey, ?int $tenantId = null): bool
    {
        if ($this->workspaceActivation === null) {
            return false;
        }
        $plugin = $this->registeredPlugins[$pluginKey]['plugin'] ?? null;
        if ($plugin === null) {
            return false;
        }

        // Read-only still shows: its pages and reads keep working (WHIT-1125).
        return !$this->workspaceActivation->isVisible($plugin->getName(), $tenantId);
    }

    /**
     * What a paid plugin's screens should say about its access in the current
     * workspace, or null when there is nothing to say.
     *
     * @return array{state: string, reason: ?string, graceUntil: ?string}|null
     */
    private function screenAccessNote(string $pluginName): ?array
    {
        if ($this->workspaceActivation === null || $this->workspaceActivation->paidAccessOf($pluginName) === null) {
            return null;
        }
        $state = $this->workspaceActivation->stateFor($pluginName);
        if (!in_array($state['reason'], ['grace', 'lapsed', 'installation_unlicensed', 'installation_grace'], true)) {
            return null;
        }

        return ['state' => $state['state'], 'reason' => $state['reason'], 'graceUntil' => $state['graceUntil']];
    }

    /**
     * Is this plugin paused for the workspace: off, or read-only because its
     * paid access ended (WHIT-1125)? Its hooks, jobs and notifications stop.
     */
    public function isPausedForWorkspace(string $pluginKey, ?int $tenantId = null): bool
    {
        if ($this->workspaceActivation === null) {
            return false;
        }
        $plugin = $this->registeredPlugins[$pluginKey]['plugin'] ?? null;
        if ($plugin === null) {
            return false;
        }

        return !$this->workspaceActivation->isOn($plugin->getName(), $tenantId);
    }

    /** @var array<string, array{entitlement: string, product: string, trialDays: int}>|null */
    private ?array $paidAccess = null;

    /**
     * Each plugin's validated guided setup (SDK 1.109), by plugin key.
     *
     * @var array<string, array<string, mixed>|null>
     */
    private array $onboardings = [];

    /**
     * The names of loaded plugins that offer a guided setup (SDK 1.109).
     *
     * @return list<string>
     */
    public function pluginsWithOnboarding(): array
    {
        $names = [];
        foreach ($this->onboardings as $pluginKey => $onboarding) {
            if ($onboarding !== null && isset($this->registeredPlugins[$pluginKey])) {
                $names[] = (string) $onboarding['plugin'];
            }
        }

        return $names;
    }

    /**
     * Guided setups of the plugins visible in the current workspace (SDK 1.109).
     *
     * @return list<array<string, mixed>>
     */
    public function getOnboardings(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $onboarding = $this->onboardings[$pluginKey] ?? null;
            if ($onboarding === null || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            $out[] = $onboarding;
        }

        return $out;
    }

    /**
     * Validate a plugin's guided setup: a GET status route of its own, and
     * each step's blocks checked as a blocks screen (endpoint ownership and
     * versioning included). Invalid steps are dropped; with none left there
     * is no setup.
     *
     * @param array<string, string|null> $registeredGetRoutes
     * @param array<string, string|null> $registeredWriteRoutes
     * @return array<string, mixed>|null
     */
    private function collectOnboarding(PluginInterface $plugin, string $pluginKey, array $registeredGetRoutes, array $registeredWriteRoutes): ?array
    {
        if (!$plugin instanceof \Whity\Sdk\PluginOnboardingInterface) {
            return null;
        }
        try {
            // Read untyped: a plugin's array is runtime data whatever its
            // declared shape, so every field is checked here.
            /** @var array<string, mixed> $declared */
            $declared = $plugin->getOnboarding();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getOnboarding');

            return null;
        }
        if ($declared === []) {
            // Nothing declared: a manifest plugin without `onboarding` (SDK 1.163).
            return null;
        }

        $name = $plugin->getName();
        $permission = $declared['permission'] ?? null;
        $status = $declared['status'] ?? null;
        $ownPermissions = $plugin->getPermissions();
        if (!is_string($permission) || !in_array($permission, $ownPermissions, true) || !is_string($status) || !array_key_exists($status, $registeredGetRoutes)) {
            $this->logWarning("[Plugin:{$pluginKey}] getOnboarding(): needs one of its own permissions and one of its own GET routes as status; no setup offered.");

            return null;
        }

        $slug = \Whity\Sdk\PluginNamespace::slug($name) ?? 'plugin';
        $steps = [];
        $dropped = [];
        $declaredSteps = is_array($declared['steps'] ?? null) ? $declared['steps'] : [];
        foreach ($declaredSteps as $step) {
            if (!is_array($step)) {
                continue;
            }
            $stepId = is_string($step['id'] ?? null) ? $step['id'] : '';
            if (preg_match('/^[a-z][a-z0-9-]{0,40}$/', $stepId) !== 1) {
                $this->logWarning("[Plugin:{$pluginKey}] getOnboarding(): a step has no valid id; dropped.");
                continue;
            }
            // Checked as a pseudo screen, never registered as one.
            $normalized = $this->validateFrontendFeature(
                ['id' => $slug . '-setup-' . $stepId, 'label' => $step['title'] ?? $stepId, 'screen' => 'blocks', 'requiredPermission' => $permission, 'blocks' => $step['blocks'] ?? null],
                $name,
                $pluginKey,
                $ownPermissions,
                $registeredGetRoutes,
                $registeredWriteRoutes,
                $dropped,
            );
            if ($normalized === null) {
                continue;
            }
            $steps[] = [
                'id' => $stepId,
                'title' => $step['title'] ?? $stepId,
                'description' => $step['description'] ?? null,
                'blocks' => $normalized['blocks'] ?? [],
            ];
        }
        if ($steps === []) {
            return null;
        }

        return [
            'plugin' => $name,
            'title' => $declared['title'] ?? $name,
            'description' => $declared['description'] ?? null,
            'permission' => $permission,
            'status' => $this->router->versionedPath($status),
            'steps' => $steps,
        ];
    }

    /**
     * The names people see for the loaded plugins (SDK 1.117), by plugin
     * name: `{en, ar}`, or the id in both when a plugin declares none or a
     * bad one.
     *
     * @return array<string, array{en: string, ar: string}>
     */
    public function getDisplayNames(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            $name = $plugin->getName();
            $out[$name] = ['en' => $name, 'ar' => $name];
            if (!$plugin instanceof \Whity\Sdk\PluginDisplayNameInterface) {
                continue;
            }
            try {
                // Read untyped: a plugin's array is runtime data whatever its
                // declared shape, so both languages are checked below.
                /** @var array<string, mixed> $declared */
                $declared = $plugin->getDisplayName();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getDisplayName', false);
                continue;
            }
            $en = $declared['en'] ?? null;
            $ar = $declared['ar'] ?? null;
            if (!is_string($en) || trim($en) === '' || mb_strlen($en) > 60 || !is_string($ar) || trim($ar) === '' || mb_strlen($ar) > 60) {
                $this->logWarning("[Plugin:{$pluginKey}] getDisplayName(): needs en and ar, each up to 60 characters; its id is shown.");
                continue;
            }
            $out[$name] = ['en' => trim($en), 'ar' => trim($ar)];
        }

        return $out;
    }

    /**
     * Each plugin's validated workspace templates (SDK 1.116), by plugin key.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $workspaceTemplates = [];

    /**
     * Each plugin's validated workspace template extensions (SDK 1.170), by
     * plugin key.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $workspaceTemplateExtensions = [];

    /**
     * The template extensions of the plugins on in the current workspace
     * (SDK 1.170, WHIT-1413), each with the plugin that contributed it, in
     * load order. {@see \Whity\Sdk\Templates\TemplateComposer} applies them.
     *
     * @return list<array<string, mixed>>
     */
    public function getWorkspaceTemplateExtensions(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $extensions = $this->workspaceTemplateExtensions[$pluginKey] ?? [];
            if ($extensions === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            foreach ($extensions as $extension) {
                $out[] = $extension + ['plugin' => $info['plugin']->getName()];
            }
        }

        return $out;
    }

    /**
     * The workspace templates of the plugins on in the current workspace
     * (SDK 1.116, WHIT-1194), each with the plugin that contributed it. A key
     * offered by two plugins is kept from the first loaded.
     *
     * @return list<array<string, mixed>>
     */
    public function getWorkspaceTemplates(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $templates = $this->workspaceTemplates[$pluginKey] ?? [];
            if ($templates === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            foreach ($templates as $template) {
                $key = (string) $template['key'];
                if (isset($seen[$key])) {
                    $this->logWarning("[Plugin:{$pluginKey}] workspace template {$key} ignored: another plugin offers that key");
                    continue;
                }
                $seen[$key] = true;
                $out[] = $template + ['plugin' => $info['plugin']->getName()];
            }
        }

        return $out;
    }

    /**
     * The workspace templates a workspace may choose (WHIT-1433): those of
     * the plugins on in it, as {@see self::getWorkspaceTemplates()}, and those
     * of installed plugins that are off in it but that the workspace may turn
     * on (left for each workspace to choose, and free or paid for there).
     * Owner, 26 Nov 2026: "a plugin(template) should be turned on only for
     * workspaces that need it"; choosing its template turns it on. Each
     * template carries `pluginOn`. A key is kept from the first plugin that
     * offers it, on or not.
     *
     * @return list<array<string, mixed>>
     */
    public function getOfferableWorkspaceTemplates(): array
    {
        $tenantId = TenantContext::getTenantId();
        $out = [];
        $seen = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $templates = $this->workspaceTemplates[$pluginKey] ?? [];
            if ($templates === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }
            $name = $info['plugin']->getName();
            $on = !$this->isOffForWorkspace($pluginKey);
            if (!$on) {
                $activation = $this->workspaceActivation;
                if ($activation === null || $tenantId === null
                    || $activation->accessOf($name) !== \Whity\Core\Plugin\Workspace\CodePluginActivation::CHOOSE
                    || $activation->isKilled($name) || !$activation->mayTurnOn($name, $tenantId)) {
                    continue;
                }
            }
            foreach ($templates as $template) {
                $key = (string) $template['key'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $template + ['plugin' => $name, 'pluginOn' => $on];
            }
        }

        return $out;
    }

    /**
     * The template keys each loaded plugin offers, by plugin name (WHIT-1433),
     * so {@see \Whity\Core\Plugin\Workspace\CodePluginActivation} can turn a
     * template plugin on where its template was applied.
     *
     * @return array<string, list<string>>
     */
    public function getWorkspaceTemplateKeysByPlugin(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $keys = array_map(static fn (array $t): string => (string) $t['key'], $this->workspaceTemplates[$pluginKey] ?? []);
            if ($keys !== []) {
                $out[$info['plugin']->getName()] = $keys;
            }
        }

        return $out;
    }

    /**
     * Each plugin's checked themes (SDK 1.125, WHIT-1225), by plugin key.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $themes = [];

    /**
     * The themes of the plugins on in the current workspace (SDK 1.125,
     * TH.13), each with the plugin that shipped it. An id offered by two
     * plugins is kept from the first loaded.
     *
     * @return list<array{plugin: string, theme: array<string, mixed>}>
     */
    public function getPluginThemes(): array
    {
        $out = [];
        $seen = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $themes = $this->themes[$pluginKey] ?? [];
            if ($themes === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            foreach ($themes as $theme) {
                $id = (string) $theme['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $out[] = ['plugin' => $info['plugin']->getName(), 'theme' => $theme];
            }
        }

        return $out;
    }

    /**
     * Check a plugin's themes (SDK 1.125) against the theme format, each on
     * its own, so a bad one is dropped with its reasons and the rest kept.
     *
     * @return list<array<string, mixed>>
     */
    private function collectThemes(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginThemesInterface) {
            return [];
        }
        try {
            $declared = $plugin->getThemes();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getThemes');

            return [];
        }
        $out = [];
        foreach ($declared as $i => $theme) {
            $errors = \Whity\Core\Theme\ThemeValidator::validate($theme);
            if ($errors === [] && str_starts_with((string) $theme['id'], 'whity.')) {
                $errors[] = 'ids starting with "whity." are Whity\'s own';
            }
            if ($errors !== []) {
                $this->logWarning("[Plugin:{$pluginKey}] getThemes(): theme {$i} dropped: " . implode('; ', array_slice($errors, 0, 5)));
                continue;
            }
            $out[] = $theme;
        }

        return $out;
    }

    /**
     * Each plugin's checked skin folders (SDK 1.238, WHIT-1722), by plugin key.
     *
     * @var array<string, list<string>>
     */
    private array $skins = [];

    /**
     * The skin folders of the active plugins; with a workspace, only of those
     * that are on there. The caller names the workspace: the one a page shows
     * isn't always the one the request is signed in to.
     *
     * @return list<string>
     */
    public function getPluginSkins(?int $tenantId = null): array
    {
        $out = [];
        foreach ($this->skins as $pluginKey => $folders) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (!isset($this->administrativelyDisabled[$pluginKey]) && $lifecycle !== null && $lifecycle->isActive() && ($tenantId === null || !$this->isOffForWorkspace($pluginKey, $tenantId))) {
                array_push($out, ...$folders);
            }
        }

        return $out;
    }

    /**
     * The skins that were left out when their plugin loaded, each with its first problem.
     *
     * @return list<array{plugin: string, skin: string, problem: string}>
     */
    public function getSkinProblems(): array
    {
        return $this->skinProblems;
    }

    /** @var list<array{plugin: string, skin: string, problem: string}> */
    private array $skinProblems = [];

    /** @return list<string> */
    private function collectSkins(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginSkinsInterface) {
            return [];
        }
        try {
            $declared = $plugin->getSkins();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getSkins');

            return [];
        }
        $out = [];
        foreach ($declared as $i => $folder) {
            $problems = is_string($folder) ? \Whity\Sdk\Skin\SkinValidator::folder($folder) : [['message' => 'It is not a path.', 'fix' => 'Answer the folder that holds skin.json.']]; // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
            $id = $problems === [] ? json_decode((string) file_get_contents($folder . '/skin.json'), true)['id'] : '';
            if (str_starts_with($id, 'whity.')) {
                $problems[] = ['message' => 'Ids starting with "whity." are Whity\'s own.', 'fix' => 'Start the id with your own name.'];
            }
            if ($problems !== []) {
                $this->skinProblems[] = ['plugin' => $pluginKey, 'skin' => is_string($folder) ? basename($folder) : (string) $i, 'problem' => $problems[0]['message'] . ' ' . $problems[0]['fix']]; // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value)
                $this->logWarning("[Plugin:{$pluginKey}] getSkins(): skin {$i} dropped: " . implode(' ', array_map(static fn (array $p): string => $p['message'] . ' ' . $p['fix'], array_slice($problems, 0, 5))));
                continue;
            }
            $out[] = $folder;
        }

        return $out;
    }

    /**
     * What each plugin calls its roles (SDK 1.258), by plugin key and role.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private array $roleNames = [];

    /**
     * The names active plugins give their roles, per language; with a
     * workspace, only of the plugins that are on there.
     *
     * @return array<string, array<string, string>>
     */
    public function getPluginRoleNames(?int $tenantId = null): array
    {
        $out = [];
        foreach ($this->roleNames as $pluginKey => $names) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (!isset($this->administrativelyDisabled[$pluginKey]) && $lifecycle !== null && $lifecycle->isActive() && ($tenantId === null || !$this->isOffForWorkspace($pluginKey, $tenantId))) {
                $out += $names;
            }
        }

        return $out;
    }

    /**
     * A name without English, or with nothing in it, is left out: the role
     * then shows as it does without one.
     *
     * @return array<string, array<string, string>>
     */
    private function collectRoleNames(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\PluginRolesInterface) {
            return [];
        }
        try {
            $roles = $plugin->getRoles();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getRoles');

            return [];
        }
        $out = [];
        foreach ($roles as $role => $descriptor) {
            if (!is_array($descriptor) || !isset($descriptor['label'])) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                continue;
            }
            $label = $descriptor['label'];
            $names = [];
            foreach (is_array($label) ? $label : [] as $language => $name) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                if (is_string($name) && trim($name) !== '' && mb_strlen(trim($name)) <= self::ROLE_NAME_MAX) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                    $names[(string) $language] = trim($name);
                }
            }
            if (!isset($names['en'])) {
                $this->logWarning("[Plugin:{$pluginKey}] getRoles(): the label of role '{$role}' needs an English name of 1 to " . self::ROLE_NAME_MAX . " letters; left out.");
                continue;
            }
            $out[(string) $role] = $names;
        }

        return $out;
    }

    /** The longest name a plugin may give a role. */
    private const ROLE_NAME_MAX = 60;

    /**
     * Each plugin's checked ready-made splash screens (SDK 1.254, WHIT-1805), by plugin key.
     *
     * @var array<string, list<\Whity\Sdk\Splash\Splash>>
     */
    private array $splashes = [];

    /**
     * The ready-made splash screens of the plugins that are on in a workspace.
     *
     * @return list<array{plugin: string, splash: \Whity\Sdk\Splash\Splash}>
     */
    public function getPluginSplashes(int $tenantId): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (isset($this->administrativelyDisabled[$pluginKey]) || $lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey, $tenantId)) {
                continue;
            }
            foreach ($this->splashes[$pluginKey] ?? [] as $splash) {
                $out[] = ['plugin' => $info['plugin']->getName(), 'splash' => $splash];
            }
        }

        return $out;
    }

    /** @return list<\Whity\Sdk\Splash\Splash> */
    private function collectSplashes(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginSplashesInterface) {
            return [];
        }
        try {
            $declared = $plugin->getSplashes();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getSplashes');

            return [];
        }
        $out = [];
        foreach ($declared as $i => $splash) {
            $problems = $splash instanceof \Whity\Sdk\Splash\Splash ? \Whity\Core\Splash\ReadySplash::problems($splash) : ['it is not a Splash']; // @phpstan-ignore instanceof.alwaysTrue (plugin-supplied value; the SDK type is PHPDoc only)
            if ($problems === [] && isset($out[$splash->id])) {
                $problems = ["another one has the id {$splash->id}"];
            }
            if ($problems !== []) {
                $this->logWarning("[Plugin:{$pluginKey}] getSplashes(): splash {$i} dropped: " . implode('; ', array_slice($problems, 0, 5)));
                continue;
            }
            $out[$splash->id] = $splash;
        }

        return array_values($out);
    }

    /**
     * Each plugin's checked contact fields (SDK 1.119), by plugin key.
     *
     * @var array<string, list<array{key: string, label: array{en: string, ar: string}, kind: string, options: list<string>, required: bool, in_list: bool, edit_permission: ?string}>>
     */
    private array $contactFields = [];

    /**
     * Told when a workspace turns a plugin on or off, before the plugin is
     * (WHIT-1209): core keeps what belongs to the plugin in step with it.
     *
     * @var list<\Closure(string, int, bool): void>
     */
    private array $workspaceSwitchListeners = [];

    /** @param \Closure(string, int, bool): void $listener plugin name, tenant id, on */
    public function onWorkspaceSwitch(\Closure $listener): void
    {
        $this->workspaceSwitchListeners[] = $listener;
    }

    /**
     * The contact fields of the plugins a workspace can see (on or read-only),
     * by plugin name (SDK 1.119, WHIT-1209); null before the plugins are
     * loaded, so a caller never mistakes "not known yet" for "none".
     *
     * @return array<string, list<array{key: string, label: array{en: string, ar: string}, kind: string, options: list<string>, required: bool, in_list: bool, edit_permission: ?string}>>|null
     */
    public function contactFieldsFor(int $tenantId): ?array
    {
        if (!$this->loaded) {
            return null;
        }
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $fields = $this->contactFields[$pluginKey] ?? [];
            if ($fields === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey, $tenantId)) {
                continue;
            }
            $out[$info['plugin']->getName()] = $fields;
        }

        return $out;
    }

    /**
     * A plugin's contact fields (SDK 1.119): each checked alone, so a bad one
     * is dropped with its reasons and the rest are kept.
     *
     * @return list<array{key: string, label: array{en: string, ar: string}, kind: string, options: list<string>, required: bool, in_list: bool, edit_permission: ?string}>
     */
    private function collectContactFields(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\PluginContactFieldsInterface) {
            return [];
        }
        try {
            // A plugin's array is runtime data whatever its declared shape.
            $declared = $plugin->getContactFields();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getContactFields');

            return [];
        }

        return \Whity\Core\Contacts\PluginContactFields::normalize(
            $plugin->getName(),
            $declared,
            fn (string $why) => $this->logWarning("[Plugin:{$pluginKey}] getContactFields(): {$why}"),
        );
    }

    /**
     * Validate a plugin's workspace templates (SDK 1.116): each one alone, so a
     * bad template is dropped with its reasons and the rest are kept.
     *
     * @return list<array<string, mixed>>
     */
    private function collectWorkspaceTemplateExtensions(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginWorkspaceTemplateExtensionsInterface) {
            return [];
        }
        try {
            $declared = $plugin->getWorkspaceTemplateExtensions();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getWorkspaceTemplateExtensions');

            return [];
        }
        $out = [];
        foreach ($declared as $i => $extension) {
            $errors = \Whity\Sdk\Manifest\WorkspaceTemplateValidator::extensionErrors($extension);
            if ($errors !== []) {
                $this->logWarning("[Plugin:{$pluginKey}] getWorkspaceTemplateExtensions(): extension {$i} dropped: " . implode('; ', array_slice($errors, 0, 5)));
                continue;
            }
            $out[] = $extension;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectWorkspaceTemplates(PluginInterface $plugin, string $pluginKey): array
    {
        if (!$plugin instanceof \Whity\Sdk\PluginWorkspaceTemplatesInterface) {
            return [];
        }
        try {
            // A plugin's array is runtime data whatever its declared shape:
            // each template is checked on its own below.
            $declared = $plugin->getWorkspaceTemplates();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getWorkspaceTemplates');

            return [];
        }
        $out = [];
        foreach ($declared as $i => $template) {
            $errors = \Whity\Sdk\Manifest\WorkspaceTemplateValidator::errors($template);
            if ($errors !== []) {
                $this->logWarning("[Plugin:{$pluginKey}] getWorkspaceTemplates(): template {$i} dropped: " . implode('; ', array_slice($errors, 0, 5)));
                continue;
            }
            $out[] = $template;
        }

        return $out;
    }

    /**
     * Each plugin's validated dashboard part (SDK 1.115), by plugin key.
     *
     * @var array<string, array{setup: array<string, mixed>|null, widgets: list<array<string, mixed>>}|null>
     */
    private array $dashboards = [];

    /**
     * Each plugin's validated chat commands (SDK 1.191), by plugin key.
     *
     * @var array<string, list<array{plugin: string, name: string, description: array{en: string, ar: string}, hint: array{en: string, ar: string}|null, permission: string, route: string}>>
     */
    private array $chatCommands = [];

    /**
     * What each plugin adds to easy mode (SDK 1.252), checked.
     *
     * @var array<string, array{actions: list<array{id: string, label: array{en: string, ar: string}, line: array{en: string, ar: string}|null, icon: string|null, permission: string, href: string}>, next: array{source: string, permission: string}|null, startsEasy: list<string>, own: bool}|null>
     */
    private array $easyModes = [];

    /**
     * States and steps each plugin adds to core's records (SDK 1.195,
     * WHIT-1520), checked, by plugin key.
     *
     * @var array<string, array{plugin: string, permissions: list<string>, subjects: array<string, array<string, mixed>>}>
     */
    private array $stateExtensions = [];

    /**
     * Pricing rules each plugin adds to what workspaces sell (SDK 1.196,
     * WHIT-1520), checked, by plugin key.
     *
     * @var array<string, list<\Whity\Sdk\Catalogue\ListingPricing>>
     */
    private array $listingPricing = [];

    /**
     * What each plugin asks customers to agree to (SDK 1.220, WHIT-1593),
     * checked, by plugin key.
     *
     * @var array<string, list<\Whity\Sdk\Customers\ConsentPurpose>>
     */
    private array $consentPurposes = [];

    /**
     * The same for conditions a plugin adds to promotions (SDK 1.197).
     *
     * @var array<string, list<\Whity\Sdk\Promotions\PromotionCondition>>
     */
    private array $promotionConditions = [];

    /** @var (\Closure(string): ?\Whity\Sdk\States\Machine)|null core's machine for a subject */
    private ?\Closure $coreMachine = null;

    /**
     * Events a broken listener refuses instead of letting through: what it checks
     * is whether someone outside the workspace may come in (WHIT-1519).
     */
    private const REFUSES_WHEN_BROKEN = [\Whity\Sdk\Hooks\Events::PLATFORM_VENDOR_APPROVING];

    /**
     * Deletes a broken listener takes back (#3446): its own rows have no foreign
     * key, so if its cleanup failed the unit or role has to stay too.
     */
    private const UNDONE_WHEN_BROKEN = ['ou.deleting', 'ou.deleted', 'role.deleting', 'role.deleted'];

    /** @var (\Closure(): ?\PDO)|null the connection plugins' listeners write to */
    private ?\Closure $listenerConnection = null;

    private int $savepoints = 0;

    /** @var array<string, \Whity\Core\Platform\PlatformPart|null> what each plugin adds to platforms (SDK 1.198) */
    private array $platformParts = [];

    /**
     * Each plugin's screens for the workspace's customers (SDK 1.174,
     * WHIT-1424), validated: id, label, placement, screen, permission, icon,
     * order, and blocks, embed or count.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $customerScreens = [];

    /**
     * The customer screens of every plugin that is running and on for the
     * current workspace (SDK 1.174, WHIT-1424), each with its plugin's name
     * and route namespace. Who may see one is the caller's to check.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerScreens(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $screens = $this->customerScreens[$pluginKey] ?? [];
            if ($screens === [] || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            foreach ($screens as $screen) {
                $out[] = $screen + ['plugin' => $info['plugin']->getName(), 'namespace' => (string) $info['namespacePrefix']];
            }
        }

        return $out;
    }

    /**
     * Validate a plugin's customer screens (SDK 1.174). Each is first checked
     * exactly like a staff screen of kind blocks or embed (id, label,
     * permission, blocks and their routes), then:
     *  - `placement` is tab, home or page (home: blocks only);
     *  - the permission is customer-grade and the plugin's own;
     *  - every route it touches (any `/api/` path in its blocks, the embed
     *    page, `count.apiPath`) is one of the plugin's customer routes.
     * A screen breaking a rule is dropped alone, with a logged reason.
     *
     * @param array<string, ?string> $registeredGetRoutes
     * @param array<string, ?string> $registeredWriteRoutes
     * @param array<string, true> $customerRoutePaths
     * @return list<array<string, mixed>>
     */
    private function collectCustomerScreens(
        PluginInterface $plugin,
        string $pluginKey,
        array $registeredGetRoutes,
        array $registeredWriteRoutes,
        array $customerRoutePaths
    ): array {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginCustomerScreensInterface) {
            return [];
        }
        try {
            $declared = $plugin->getCustomerScreens();
            $ownPermissions = $plugin->getPermissions();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'customer screen declaration');

            return [];
        }

        $drop = function (mixed $id, string $why) use ($pluginKey): void {
            $this->logWarning("Plugin {$pluginKey} customer screen " . (is_string($id) ? "'{$id}'" : '(no id)') . ": {$why}; it was dropped.");
        };
        $bare = static fn (string $path): string => rtrim((string) preg_replace('#^/api/v[0-9]+/#', '/api/', $path), '/');
        $customerPaths = [];
        foreach (array_keys($customerRoutePaths) as $declaredPath) {
            $customerPaths[$bare((string) $declaredPath)] = true;
        }
        $isCustomerPath = static fn (string $path): bool => isset($customerPaths[$bare($path)]);

        $out = [];
        foreach ($declared as $descriptor) {
            if (!is_array($descriptor)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                $drop(null, 'a screen must be an array');
                continue;
            }
            $id = $descriptor['id'] ?? null;
            $placement = $descriptor['placement'] ?? 'tab';
            if (!in_array($placement, ['tab', 'home', 'page'], true)) {
                $drop($id, 'placement must be tab, home or page');
                continue;
            }
            $kind = $descriptor['screen'] ?? null;
            if (!in_array($kind, ['blocks', 'embed'], true)) {
                $drop($id, 'screen must be blocks or embed (crud, action and custom are staff screens)');
                continue;
            }
            if ($placement === 'home' && $kind !== 'blocks') {
                $drop($id, 'a Home card is blocks only');
                continue;
            }
            $permission = $descriptor['requiredPermission'] ?? null;
            if (!is_string($permission) || !\Whity\Core\Identity\CustomerGradePermissions::isCustomerGrade($permission)) {
                $drop($id, "requiredPermission must be one of the plugin's customer permissions (PluginCustomerPermissionsInterface)");
                continue;
            }
            $count = $descriptor['count'] ?? null;
            if ($count !== null && (!is_array($count) || !is_string($count['apiPath'] ?? null)
                || !$isCustomerPath($count['apiPath']) || !array_key_exists($count['apiPath'], $registeredGetRoutes))) {
                $drop($id, "count.apiPath must be one of the plugin's GET customer routes");
                continue;
            }

            // The staff rules, through the same validator (ids are shared with staff screens).
            $feature = array_intersect_key($descriptor, array_flip(['id', 'label', 'screen', 'requiredPermission', 'blocks', 'embed', 'icon']));
            $dropped = [];
            $normalized = $this->validateFrontendFeature($feature, $plugin->getName(), $pluginKey, $ownPermissions, $registeredGetRoutes, $registeredWriteRoutes, $dropped);
            if ($normalized === null) {
                continue;
            }
            $paths = [];
            array_walk_recursive($normalized, static function (mixed $value) use (&$paths): void {
                if (is_string($value) && str_starts_with($value, '/api/')) {
                    $paths[] = $value;
                }
            });
            $foreign = array_values(array_unique(array_filter($paths, static fn (string $p): bool => !$isCustomerPath($p))));
            if ($foreign !== []) {
                $drop($id, 'it uses routes not declared for customers: ' . implode(', ', $foreign));
                continue;
            }

            $screen = [
                'id' => $normalized['id'],
                'label' => $normalized['label'],
                'placement' => $placement,
                'screen' => $kind,
                'requiredPermission' => $permission,
                'icon' => is_string($descriptor['icon'] ?? null) ? $descriptor['icon'] : null,
                'order' => is_int($descriptor['order'] ?? null) ? $descriptor['order'] : 100,
            ];
            if ($kind === 'blocks') {
                $screen['blocks'] = $normalized['blocks'] ?? [];
            } else {
                $embed = is_array($normalized['embed'] ?? null) ? $normalized['embed'] : [];
                $screen['embed'] = $embed + ['fullScreen' => is_array($descriptor['embed'] ?? null) && ($descriptor['embed']['fullScreen'] ?? false) === true];
            }
            if (is_array($count)) {
                $screen['count'] = ['apiPath' => $this->router->versionedPath((string) $count['apiPath'])];
            }
            $out[] = $screen;
        }

        return $out;
    }

    /**
     * Setup points and widgets of the plugins on in the current workspace
     * (SDK 1.115), in load order. Who may see each is the caller's business:
     * {@see \Whity\Api\DashboardApiHandler} checks the permissions.
     *
     * @return list<array{plugin: string, setup: array<string, mixed>|null, widgets: list<array<string, mixed>>}>
     */
    public function getDashboards(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $dashboard = $this->dashboards[$pluginKey] ?? null;
            if ($dashboard === null || isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            $out[] = ['plugin' => $info['plugin']->getName(), 'setup' => $dashboard['setup'], 'widgets' => $dashboard['widgets']];
        }

        return $out;
    }

    /**
     * What the plugins that are on in a workspace add to easy mode (SDK 1.252,
     * WHIT-1820), in load order. Who may see an action is the caller's business:
     * {@see \Whity\Api\EasyModeApiHandler} checks the permissions.
     *
     * @param int|null $tenantId null for the workspace the call runs in
     * @return list<array{plugin: string, actions: list<array{id: string, label: array{en: string, ar: string}, line: array{en: string, ar: string}|null, icon: string|null, permission: string, href: string}>, next: array{source: string, permission: string}|null, startsEasy: list<string>, own: bool}>
     */
    public function getEasyModes(?int $tenantId = null): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $part = $this->easyModes[$pluginKey] ?? null;
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($part === null || isset($this->administrativelyDisabled[$pluginKey]) || $lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey, $tenantId)) {
                continue;
            }
            $out[] = ['plugin' => $info['plugin']->getName()] + $part;
        }

        return $out;
    }

    /**
     * The chat commands of every plugin that is on here (SDK 1.191, WHIT-1503),
     * in load order. {@see \Whity\Core\Chat\ChatCommands} checks the permissions.
     *
     * @return list<array{plugin: string, name: string, description: array{en: string, ar: string}, hint: array{en: string, ar: string}|null, permission: string, route: string}>
     */
    public function getChatCommands(): array
    {
        $out = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (isset($this->administrativelyDisabled[$pluginKey]) || $lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey)) {
                continue;
            }
            array_push($out, ...($this->chatCommands[$pluginKey] ?? []));
        }

        return $out;
    }

    /**
     * Core's state machines, to check what plugins add to them against. Set
     * before {@see load()}; without it no plugin adds any.
     *
     * @param \Closure(string): ?\Whity\Sdk\States\Machine $coreMachine
     */
    public function useStateMachines(\Closure $coreMachine): void
    {
        $this->coreMachine = $coreMachine;
    }

    /**
     * What the plugins that are on in a workspace add to core's records (SDK
     * 1.195, WHIT-1520), in load order.
     *
     * @return list<array{plugin: string, permissions: list<string>, subjects: array<string, array<string, mixed>>}>
     */
    public function getStateMachineExtensions(int $tenantId): array
    {
        $out = [];
        foreach ($this->stateExtensions as $pluginKey => $extension) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (isset($this->administrativelyDisabled[$pluginKey]) || $lifecycle === null || !$lifecycle->isActive() || $this->isOffForWorkspace($pluginKey, $tenantId)) {
                continue;
            }
            $out[] = $extension;
        }

        return $out;
    }

    /**
     * What plugins add to platforms (SDK 1.198, WHIT-1519). With a workspace,
     * only those on there; without one, of every running plugin, so a rule set
     * while a plugin was on keeps its meaning.
     *
     * @return list<\Whity\Core\Platform\PlatformPart>
     */
    public function getPlatformParts(?int $ownerTenantId = null): array
    {
        $out = [];
        foreach ($this->platformParts as $pluginKey => $part) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($part === null || isset($this->administrativelyDisabled[$pluginKey]) || $lifecycle === null || !$lifecycle->isActive()
                || ($ownerTenantId !== null && $this->isOffForWorkspace($pluginKey, $ownerTenantId))) {
                continue;
            }
            $out[] = $part;
        }

        return $out;
    }

    /**
     * The pricing rules of the plugins that are on in a workspace (SDK 1.196,
     * WHIT-1520), in load order.
     *
     * @return list<\Whity\Sdk\Catalogue\ListingPricing>
     */
    public function getListingPricing(int $tenantId): array
    {
        return $this->ofPluginsOnIn($tenantId, $this->listingPricing);
    }

    /**
     * What the plugins on in a workspace ask its customers to agree to (SDK
     * 1.220, WHIT-1593), in load order.
     *
     * @return list<\Whity\Sdk\Customers\ConsentPurpose>
     */
    public function getConsentPurposes(int $tenantId): array
    {
        return $this->ofPluginsOnIn($tenantId, $this->consentPurposes);
    }

    /**
     * What plugins on in this workspace add that a promotion may ask for (SDK
     * 1.197, WHIT-1520).
     *
     * @return list<\Whity\Sdk\Promotions\PromotionCondition>
     */
    public function getPromotionConditions(int $tenantId): array
    {
        return $this->ofPluginsOnIn($tenantId, $this->promotionConditions);
    }

    /**
     * @template T
     * @param array<string, list<T>> $byPlugin
     * @return list<T>
     */
    private function ofPluginsOnIn(int $tenantId, array $byPlugin): array
    {
        $out = [];
        foreach ($byPlugin as $pluginKey => $theirs) {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (!isset($this->administrativelyDisabled[$pluginKey]) && $lifecycle !== null && $lifecycle->isActive() && !$this->isOffForWorkspace($pluginKey, $tenantId)) {
                $out = [...$out, ...$theirs];
            }
        }

        return $out;
    }

    /**
     * A plugin's small objects with a key and a label: pricing rules (SDK
     * 1.196) and promotion conditions (1.197). One with a mistake is dropped
     * alone, with a logged reason.
     *
     * @template T of \Whity\Sdk\Catalogue\ListingPricing|\Whity\Sdk\Promotions\PromotionCondition|\Whity\Sdk\Customers\ConsentPurpose
     * @param class-string<T> $type
     * @param \Closure(): array<mixed> $declare read untyped: a plugin's array is runtime data whatever its declared shape
     * @return list<T>
     */
    private function collectLabelled(PluginInterface $plugin, string $pluginKey, string $type, string $method, \Closure $declare): array
    {
        $slug = \Whity\Sdk\PluginNamespace::slug($plugin->getName());
        if ($slug === null) {
            return [];
        }
        $out = [];
        try {
            foreach ($declare() as $i => $one) {
                $key = $one instanceof $type ? $one->key() : '';
                /** @var array<mixed> $label */
                $label = $one instanceof $type ? $one->label() : [];
                if (!$one instanceof $type || preg_match('/^' . preg_quote($slug, '/') . '\.[a-z0-9_]{1,30}$/D', $key) !== 1
                    || isset($out[$key]) || !self::isBilingual($label)) {
                    $this->logWarning("[Plugin:{$pluginKey}] {$method}(): number {$i} dropped: its key is {$slug}.<name>, used once, and its label is in English and Arabic");
                    continue;
                }
                $out[$key] = $one;
            }
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, $method);

            return [];
        }

        return array_values($out);
    }

    /**
     * A plugin's consent purposes: keyed and labelled like the others, with its
     * words in English and Arabic, a version, and a scope core knows. Core's
     * own keys can't be taken.
     *
     * @return list<\Whity\Sdk\Customers\ConsentPurpose>
     */
    private function collectConsentPurposes(PluginInterface&\Whity\Sdk\Contribute\ConsentPurposesInterface $plugin, string $pluginKey): array
    {
        $out = [];
        foreach ($this->collectLabelled($plugin, $pluginKey, \Whity\Sdk\Customers\ConsentPurpose::class, 'getConsentPurposes', $plugin->getConsentPurposes(...)) as $purpose) {
            $version = trim($purpose->version);
            if (!self::isBilingual($purpose->text()) || $version === '' || strlen($version) > 40
                // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                || !in_array($purpose->scope, [\Whity\Sdk\Customers\ConsentPurpose::WORKSPACE, \Whity\Sdk\Customers\ConsentPurpose::PLATFORM], true)) {
                $this->logWarning("[Plugin:{$pluginKey}] getConsentPurposes(): {$purpose->key()} dropped: its text is in English and Arabic, its version is 1 to 40 characters, and its scope is workspace or platform");
                continue;
            }
            $out[] = $purpose;
        }

        return $out;
    }

    /** @param array<mixed> $label */
    private static function isBilingual(array $label): bool
    {
        return is_string($label['en'] ?? null) && trim($label['en']) !== '' && is_string($label['ar'] ?? null) && trim($label['ar']) !== '';
    }

    /**
     * The states and steps a plugin adds (SDK 1.195). One with a mistake, or
     * for a kind of record core doesn't have, is dropped whole with a logged
     * reason; the others and the plugin stay.
     *
     * @return array{plugin: string, permissions: list<string>, subjects: array<string, array<string, mixed>>}|null
     */
    private function collectStateExtensions(PluginInterface $plugin, string $pluginKey): ?array
    {
        $slug = \Whity\Sdk\PluginNamespace::slug($plugin->getName());
        $coreMachine = $this->coreMachine;
        if (!$plugin instanceof \Whity\Sdk\Contribute\StateMachineExtensions || $coreMachine === null || $slug === null) {
            return null;
        }
        try {
            // Read untyped: a plugin's array is runtime data whatever its declared shape.
            /** @var array<mixed> $declared */
            $declared = $plugin->getStateMachineExtensions();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getStateMachineExtensions');

            return null;
        }
        $permissions = array_values($plugin->getPermissions());
        $subjects = [];
        foreach ($declared as $subject => $extension) {
            $machine = $coreMachine((string) $subject);
            $problems = $machine === null ? ['core has no states for it here'] : $machine->problemsWith($extension, $slug, $permissions);
            if ($problems !== [] || !is_array($extension)) {
                $this->logWarning("[Plugin:{$pluginKey}] getStateMachineExtensions(): {$subject} dropped: " . implode('; ', $problems));
                continue;
            }
            $subjects[(string) $subject] = $extension;
        }

        return $subjects === [] ? null : ['plugin' => $slug, 'permissions' => $permissions, 'subjects' => $subjects];
    }

    /**
     * A plugin's chat commands (SDK 1.191): each needs one of the plugin's own
     * permissions and a POST route of its own under it. A bad one is dropped
     * alone, with a logged reason.
     *
     * @param array<string, string|null> $registeredWriteRoutes
     * @return list<array{plugin: string, name: string, description: array{en: string, ar: string}, hint: array{en: string, ar: string}|null, permission: string, route: string}>
     */
    private function collectChatCommands(PluginInterface $plugin, string $pluginKey, array $registeredWriteRoutes): array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginChatCommandsInterface) {
            return [];
        }
        try {
            // Read untyped: a plugin's array is runtime data whatever its
            // declared shape, so every field is checked here.
            /** @var array<mixed> $declared */
            $declared = $plugin->getChatCommands();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getChatCommands');

            return [];
        }
        $own = $plugin->getPermissions();
        $out = [];
        foreach ($declared as $i => $command) {
            $errors = \Whity\Core\Chat\ChatCommands::errors($command);
            if ($errors === [] && is_array($command)) {
                $permission = $command['permission'] ?? null;
                $route = $command['route'] ?? null;
                if (!is_string($permission) || !in_array($permission, $own, true)) {
                    $errors[] = "permission: one of the plugin's own";
                } elseif (!is_string($route) || str_contains($route, '{') || ($registeredWriteRoutes[self::normalizeRouteKey('POST', $route)] ?? null) !== $permission) {
                    $errors[] = 'route: a POST route of this plugin under the same permission, with no parameters';
                } elseif (in_array($command['name'], array_column($out, 'name'), true)) {
                    $errors[] = 'name: used twice';
                } elseif (count($out) >= \Whity\Sdk\Contribute\PluginChatCommandsInterface::MAX_COMMANDS) {
                    $errors[] = 'at most ' . \Whity\Sdk\Contribute\PluginChatCommandsInterface::MAX_COMMANDS . ' commands';
                }
            }
            if ($errors !== [] || !is_array($command)) {
                $this->logWarning("[Plugin:{$pluginKey}] getChatCommands(): command {$i} dropped: " . implode('; ', $errors));
                continue;
            }
            $words = static fn (array $label): array => ['en' => trim((string) $label['en']), 'ar' => trim((string) $label['ar'])];
            $out[] = [
                'plugin' => $plugin->getName(),
                'name' => (string) $command['name'],
                'description' => $words($command['description']),
                'hint' => isset($command['hint']) ? $words($command['hint']) : null,
                'permission' => (string) $command['permission'],
                'route' => $this->router->versionedPath((string) $command['route']),
            ];
        }

        return $out;
    }

    /**
     * Read what a plugin adds to easy mode (SDK 1.252, WHIT-1820). A bad part is
     * left out alone, with a logged reason.
     *
     * @param array<string, string|null> $registeredGetRoutes
     * @param list<string> $screenIds
     * @return array{actions: list<array{id: string, label: array{en: string, ar: string}, line: array{en: string, ar: string}|null, icon: string|null, permission: string, href: string}>, next: array{source: string, permission: string}|null, startsEasy: list<string>, own: bool}|null
     */
    private function collectEasyMode(PluginInterface $plugin, string $pluginKey, array $registeredGetRoutes, array $screenIds): ?array
    {
        if (!$plugin instanceof \Whity\Sdk\Contribute\PluginEasyModeInterface) {
            return null;
        }
        try {
            [$part, $problems] = \Whity\Core\EasyMode\PluginEasyMode::read(
                $plugin->getEasyMode(),
                array_values(array_map('strval', $plugin->getPermissions())),
                $registeredGetRoutes,
                $screenIds,
                $plugin instanceof PluginRolesInterface ? array_map('strval', array_keys($plugin->getRoles())) : [],
            );
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getEasyMode');

            return null;
        }
        foreach ($problems as $problem) {
            $this->logWarning("[Plugin:{$pluginKey}] getEasyMode(): left out: {$problem}");
        }
        if ($part['next'] !== null) {
            $part['next']['source'] = $this->router->versionedPath($part['next']['source']);
        }

        return $part;
    }

    /**
     * Validate a plugin's dashboard part (SDK 1.115). The setup part needs one
     * of the plugin's own permissions and a GET status route of its own under
     * it; each point must open one of its guided-setup steps or screens. Each
     * widget needs one of its own permissions, a source that is its own GET
     * route under that permission, and blocks that pass as a blocks screen.
     * A bad point or widget is dropped alone, with a logged reason.
     *
     * @param array<string, string|null> $registeredGetRoutes
     * @param array<string, string|null> $registeredWriteRoutes
     * @param list<string> $screenIds
     * @return array{setup: array<string, mixed>|null, widgets: list<array<string, mixed>>}|null
     */
    private function collectDashboard(PluginInterface $plugin, string $pluginKey, array $registeredGetRoutes, array $registeredWriteRoutes, array $screenIds): ?array
    {
        if (!$plugin instanceof \Whity\Sdk\PluginDashboardInterface) {
            return null;
        }
        try {
            // Read untyped: a plugin's array is runtime data whatever its
            // declared shape, so every field is checked here.
            /** @var array<string, mixed> $declared */
            $declared = $plugin->getDashboard();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'getDashboard');

            return null;
        }
        $name = $plugin->getName();
        $ownPermissions = $plugin->getPermissions();
        $ownRoute = static fn (mixed $path, mixed $permission): bool => is_string($path)
            && array_key_exists($path, $registeredGetRoutes)
            && $registeredGetRoutes[$path] === $permission;

        $setup = null;
        $rawSetup = $declared['setup'] ?? null;
        if (is_array($rawSetup)) {
            $permission = $rawSetup['permission'] ?? null;
            $status = $rawSetup['status'] ?? null;
            if (!is_string($permission) || !in_array($permission, $ownPermissions, true) || !$ownRoute($status, $permission)) {
                $this->logWarning("[Plugin:{$pluginKey}] getDashboard(): setup needs one of its own permissions and one of its own GET routes under it as status; no setup points added.");
            } else {
                $onboarding = $this->onboardings[$pluginKey] ?? null;
                $steps = is_array($onboarding) ? array_column((array) $onboarding['steps'], 'id') : [];
                $points = [];
                $rawPoints = $rawSetup['points'] ?? [];
                foreach (is_array($rawPoints) ? $rawPoints : [] as $i => $point) {
                    $errors = \Whity\Sdk\Manifest\DashboardValidator::pointErrors($point, "setup.points[{$i}]");
                    if ($errors === [] && is_array($point)) {
                        if (isset($point['step']) && !in_array($point['step'], $steps, true)) {
                            $errors[] = "setup.points[{$i}].step: not a step of this plugin's guided setup";
                        }
                        if (isset($point['screen']) && !in_array($point['screen'], $screenIds, true)) {
                            $errors[] = "setup.points[{$i}].screen: not a screen of this plugin";
                        }
                        if (in_array($point['id'], array_column($points, 'id'), true)) {
                            $errors[] = "setup.points[{$i}].id: used twice";
                        }
                        if (count($points) >= \Whity\Sdk\Manifest\DashboardValidator::MAX_POINTS) {
                            $errors[] = "setup.points[{$i}]: at most " . \Whity\Sdk\Manifest\DashboardValidator::MAX_POINTS . ' points';
                        }
                    }
                    if ($errors !== [] || !is_array($point)) {
                        $this->logWarning("[Plugin:{$pluginKey}] getDashboard(): a setup point dropped: " . implode('; ', $errors));
                        continue;
                    }
                    $points[] = [
                        'id' => (string) $point['id'],
                        'label' => $point['label'],
                        'why' => $point['why'] ?? null,
                        'action' => $point['action'] ?? null,
                        'step' => $point['step'] ?? null,
                        'screen' => $point['screen'] ?? null,
                        'icon' => $point['icon'] ?? null,
                    ];
                }
                if ($points !== []) {
                    $setup = [
                        'permission' => $permission,
                        'status' => $this->router->versionedPath((string) $status),
                        'points' => $points,
                    ];
                }
            }
        } elseif ($rawSetup !== null) {
            $this->logWarning("[Plugin:{$pluginKey}] getDashboard(): setup must be an object; no setup points added.");
        }

        $slug = \Whity\Sdk\PluginNamespace::slug($name) ?? 'plugin';
        $widgets = [];
        $rawWidgets = $declared['widgets'] ?? [];
        foreach (is_array($rawWidgets) ? $rawWidgets : [] as $i => $widget) {
            $errors = \Whity\Sdk\Manifest\DashboardValidator::widgetErrors($widget, "widgets[{$i}]");
            if ($errors === [] && is_array($widget)) {
                $permission = $widget['permission'];
                if (!in_array($permission, $ownPermissions, true)) {
                    $errors[] = "widgets[{$i}].permission: not one of this plugin's permissions";
                }
                if (isset($widget['source']) && !$ownRoute($widget['source'], $permission)) {
                    $errors[] = "widgets[{$i}].source: not a GET route of this plugin gated on the widget's permission";
                }
                if (isset($widget['screen']) && !in_array($widget['screen'], $screenIds, true)) {
                    $errors[] = "widgets[{$i}].screen: not a screen of this plugin";
                }
                if (in_array($widget['id'], array_column($widgets, 'id'), true)) {
                    $errors[] = "widgets[{$i}].id: used twice";
                }
                if (count($widgets) >= \Whity\Sdk\Manifest\DashboardValidator::MAX_WIDGETS) {
                    $errors[] = "widgets[{$i}]: at most " . \Whity\Sdk\Manifest\DashboardValidator::MAX_WIDGETS . ' widgets';
                }
            }
            if ($errors !== [] || !is_array($widget)) {
                $this->logWarning("[Plugin:{$pluginKey}] getDashboard(): a widget dropped: " . implode('; ', $errors));
                continue;
            }
            // The blocks pass exactly as a blocks screen's would: owned
            // endpoints, versioned sources. Checked as a pseudo screen, never
            // registered as one.
            $dropped = [];
            $normalized = $this->validateFrontendFeature(
                ['id' => $slug . '-widget-' . $widget['id'], 'label' => $widget['title'], 'screen' => 'blocks', 'requiredPermission' => $widget['permission'], 'blocks' => $widget['blocks']],
                $name,
                $pluginKey,
                $ownPermissions,
                $registeredGetRoutes,
                $registeredWriteRoutes,
                $dropped,
            );
            if ($normalized === null) {
                continue;
            }
            $widgets[] = [
                'id' => (string) $widget['id'],
                'kind' => $widget['kind'],
                'title' => $widget['title'],
                'description' => $widget['description'] ?? null,
                'permission' => $widget['permission'],
                'source' => isset($widget['source']) ? $this->router->versionedPath((string) $widget['source']) : null,
                'sizes' => \Whity\Sdk\Manifest\DashboardValidator::sizesOf($widget),
                'blocks' => $normalized['blocks'] ?? [],
                'screen' => $widget['screen'] ?? null,
                'icon' => $widget['icon'] ?? null,
            ];
        }

        if ($setup === null && $widgets === []) {
            return null;
        }

        return ['setup' => $setup, 'widgets' => $widgets];
    }

    private string $paidAccessFingerprint = '';

    /**
     * Every active paid plugin's declaration (SDK 1.107), by plugin name. A
     * malformed one is logged and the plugin is treated as paid with no way in
     * but the operator's "free for every workspace": failing open would give a
     * paid plugin away.
     *
     * @return array<string, array{entitlement: string, product: string, trialDays: int}>
     */
    public function getPaidAccess(): array
    {
        // Rebuilt whenever the set of loaded plugins changes (load, reload,
        // enable, uninstall), so a worker never serves a stale declaration.
        $fingerprint = implode('|', array_keys($this->registeredPlugins));
        if ($this->paidAccess !== null && $this->paidAccessFingerprint === $fingerprint) {
            return $this->paidAccess;
        }
        $this->paidAccessFingerprint = $fingerprint;
        $paid = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if (!$plugin instanceof \Whity\Sdk\PluginAccessInterface) {
                continue;
            }
            $name = $plugin->getName();
            try {
                $declared = $plugin->getAccess();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getAccess');
                $declared = [];
            }
            if ($declared === null) {
                continue;
            }
            $slug = \Whity\Sdk\PluginNamespace::slug($name);
            $entitlement = $declared['entitlement'] ?? '';
            $product = $declared['product'] ?? '';
            $trialDays = $declared['trialDays'] ?? 0;
            // The entitlement must be a boolean key of the plugin's own shape
            // (`front_office.access`); pointing at someone else's only gives
            // the plugin away, so the shape is all that is checked here.
            // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
            if (!is_string($entitlement) || preg_match('/^[a-z][a-z0-9_-]*\.[a-z0-9._-]+$/', $entitlement) !== 1 || !is_string($product) || preg_match('/^plugin\.[a-z0-9][a-z0-9._-]{0,127}$/', $product) !== 1 || !is_int($trialDays) || $trialDays < 0 || $trialDays > 90) {
                $this->logWarning("[Plugin:{$pluginKey}] getAccess(): the declaration is malformed; the plugin is paid with no way in but 'free for every workspace'.");
                // No entitlement can grant it and no trial: only the operator's switch.
                $paid[$name] = ['entitlement' => '', 'product' => 'plugin.' . $slug, 'trialDays' => 0];
                continue;
            }
            $paid[$name] = ['entitlement' => $entitlement, 'product' => $product, 'trialDays' => $trialDays];
            // SDK 1.110: sold per seat, counted by one of its own settings.
            $seats = self::seatsDeclaration($declared['seats'] ?? null);
            if ($seats !== null) {
                $paid[$name]['seats'] = $seats;
            }
        }

        return $this->paidAccess = $paid;
    }

    /**
     * The plugins this one declares it depends on that are loaded here, by
     * name (WHIT-1148): turning it on in a workspace turns them on too.
     *
     * @return list<string>
     */
    public function workspaceDependenciesOf(string $pluginName): array
    {
        $loaded = [];
        foreach ($this->registeredPlugins as $info) {
            $loaded[$info['plugin']->getName()] = $info['plugin'];
        }
        $plugin = $loaded[$pluginName] ?? null;
        if (!$plugin instanceof \Whity\Sdk\PluginRequirementsInterface) {
            return [];
        }
        try {
            $declared = array_keys($plugin->getPluginDependencies());
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $declared), static fn (string $name): bool => isset($loaded[$name])));
    }

    /**
     * The loaded plugins that depend on this one, by name.
     *
     * @return list<string>
     */
    public function dependentsOf(string $pluginName): array
    {
        $dependents = [];
        foreach ($this->registeredPlugins as $info) {
            $name = $info['plugin']->getName();
            if ($name !== $pluginName && in_array($pluginName, $this->workspaceDependenciesOf($name), true)) {
                $dependents[] = $name;
            }
        }

        return $dependents;
    }

    /**
     * A plugin's `seats` declaration (SDK 1.110), read untyped: the plugin's
     * array is runtime data whatever its documented shape.
     *
     * @return array{setting: string, unit: mixed, units: mixed}|null
     */
    private static function seatsDeclaration(mixed $seats): ?array
    {
        if (!is_array($seats) || !is_string($seats['setting'] ?? null) || preg_match('/^[a-z][a-z0-9_]*$/', $seats['setting']) !== 1) {
            return null;
        }

        return ['setting' => $seats['setting'], 'unit' => $seats['unit'] ?? null, 'units' => $seats['units'] ?? null];
    }

    /**
     * Tell a plugin a workspace turned it on or off (SDK 1.107). A throw is
     * logged and doesn't undo the switch.
     */
    public function notifyWorkspaceSwitch(string $pluginName, int $tenantId, bool $enabled): void
    {
        foreach ($this->workspaceSwitchListeners as $listener) {
            try {
                $listener($pluginName, $tenantId, $enabled);
            } catch (Throwable $e) {
                $this->logWarning('[PluginLoader] workspace switch listener failed for ' . $pluginName . ': ' . $e->getMessage());
            }
        }
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if ($plugin->getName() !== $pluginName || !$plugin instanceof \Whity\Sdk\PluginWorkspaceLifecycleInterface) {
                continue;
            }
            try {
                $enabled ? $plugin->onWorkspaceEnabled($tenantId) : $plugin->onWorkspaceDisabled($tenantId);
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, $enabled ? 'onWorkspaceEnabled' : 'onWorkspaceDisabled');
            }
        }
    }

    public function isPluginOffForWorkspace(string $pluginName, ?int $tenantId = null): bool
    {
        return $this->workspaceActivation !== null && !$this->workspaceActivation->isOn($pluginName, $tenantId);
    }

    /**
     * Whether the plugin loaded under this slug runs, and is on in this
     * workspace, read-only included. False for one that was disabled or removed.
     */
    public function pluginIsOn(string $slug, int $tenantId): bool
    {
        foreach ($this->registeredPlugins as $info) {
            try {
                if (\Whity\Core\Plugin\PluginIdentity::slugOf($info['plugin']) === $slug) {
                    return $this->workspaceActivation === null || $this->workspaceActivation->isVisible($info['plugin']->getName(), $tenantId);
                }
            } catch (\InvalidArgumentException) {
                continue; // not one that could have written anything
            }
        }

        return false;
    }

    public function isToolsetOffForWorkspace(?string $toolset, ?int $tenantId = null): bool
    {
        if ($this->workspaceActivation === null || $toolset === null || $toolset === '') {
            return false;
        }
        foreach ($this->registeredPlugins as $info) {
            $name = $info['plugin']->getName();
            $root = \Whity\Mcp\Tools\CoreToolsets::pluginToolsetId($name);
            if ($root !== '' && \Whity\Mcp\Tools\ToolSurface::isWithin($toolset, $root)) {
                return !$this->workspaceActivation->isOn($name, $tenantId);
            }
        }

        return false;
    }

    /**
     * The loaded plugin a toolset belongs to, by name (WHIT-1960). Null for a
     * core toolset, and for a plugin the operator disabled or that failed.
     */
    public function pluginOfToolset(?string $toolset): ?string
    {
        if ($toolset === null || $toolset === '') {
            return null;
        }
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $root = \Whity\Mcp\Tools\CoreToolsets::pluginToolsetId($info['plugin']->getName());
            if ($root !== '' && \Whity\Mcp\Tools\ToolSurface::isWithin($toolset, $root)) {
                return $this->runs($pluginKey) ? $info['plugin']->getName() : null;
            }
        }

        return null;
    }

    /** The loaded plugin a screen belongs to, by name (WHIT-1960), as {@see pluginOfToolset()}. */
    public function pluginOfFeature(string $featureId): ?string
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if ($this->runs($pluginKey) && in_array($featureId, array_column($info['frontendFeatures'], 'id'), true)) {
                return $info['plugin']->getName();
            }
        }

        return null;
    }

    private function runs(string $pluginKey): bool
    {
        return !isset($this->administrativelyDisabled[$pluginKey]) && ($this->lifecycles[$pluginKey] ?? null)?->isActive() === true;
    }

    public function isClassOffForWorkspace(string $class, ?int $tenantId = null): bool
    {
        if ($this->workspaceActivation === null) {
            return false;
        }
        $class = ltrim($class, '\\');
        foreach ($this->registeredPlugins as $info) {
            $prefix = rtrim($info['namespacePrefix'], '\\');
            if ($prefix !== '' && str_starts_with($class, $prefix . '\\')) {
                return !$this->workspaceActivation->isOn($info['plugin']->getName(), $tenantId);
            }
        }

        return false;
    }

    /**
     * Enable caching with an optional custom cache file path
     *
     * @param string|null $cacheFile Custom cache file path
     * @return void
     */
    public function enableCache(?string $cacheFile = null): void
    {
        $this->cacheFile = $cacheFile ?? ($this->pluginDir . '/plugin_manifest.json');
    }

    /**
     * Register the host callback fired when the registered capability set changes.
     *
     * Fires on: a {@see reload()} that actually rebuilt the registry (which is
     * also how an install and an update arrive, via PluginInstaller), an
     * administrative {@see disablePlugin()}, and a {@see reEnablePlugin()}.
     * {@see uninstallPlugin()} inherits it through the disable it performs.
     *
     * Deliberately does NOT fire on: the initial {@see load()} at worker boot —
     * nothing has been memoized yet, and with eight FrankenPHP workers booting,
     * a boot-time announcement would be eight announcements of nothing; a
     * {@see reload()} that found no disk change; or a plugin tripping the runtime
     * error boundary, which leaves its capabilities registered and
     * short-circuited, so its declarations are unchanged even though its
     * behaviour is not.
     *
     * The listener is invoked inside an error boundary: a host that fails to
     * refresh its own caches gets a log line, and the plugin operation that
     * triggered it still completes.
     *
     * @param (\Closure(string): void)|null $listener Receives the triggering
     *        operation's name, for logging. Null unregisters.
     * @return void
     */
    public function onRegistryChanged(?\Closure $listener): void
    {
        $this->registryChangeListener = $listener;
    }

    /**
     * Fire the registry-change listener, absorbing anything it throws.
     *
     * Same contract the loader applies to plugins: one participant's failure
     * costs itself its effect and costs the host nothing. A listener that throws
     * must not abort a reload half-way through, and must not turn the admin
     * request that triggered it into a 500.
     *
     * @param string $trigger The operation that changed the registry.
     * @return void
     */
    private function announceRegistryChange(string $trigger): void
    {
        if ($this->registryChangeListener === null) {
            return;
        }

        try {
            ($this->registryChangeListener)($trigger);
        } catch (Throwable $e) {
            $this->logWarning(
                "Registry-change listener failed after {$trigger}: " . $e->getMessage()
            );
        }
    }

    /**
     * Clear the manifest cache file
     *
     * @return void
     */
    public function clearCache(): void
    {
        if ($this->cacheFile && file_exists($this->cacheFile)) {
            unlink($this->cacheFile);
        }
    }

    /**
     * Register dynamic PSR-4 autoloader for plugin subdirectories
     *
     * @return void
     */
    private function registerAutoloader(): void
    {
        if (self::$autoloaderRegistered) {
            return;
        }

        spl_autoload_register(function (string $class): void {
            foreach (self::$psr4Mappings as $prefix => $baseDir) {
                $len = strlen($prefix);
                if (strncmp($prefix, $class, $len) === 0) {
                    $relativeClass = substr($class, $len);
                    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                        return;
                    }
                }
            }
        });

        self::$autoloaderRegistered = true;
    }

    /**
     * Register PSR-4 namespace mappings for direct subdirectories of the plugins directory
     *
     * @return void
     */
    private function registerPluginNamespaces(): void
    {
        if (!is_dir($this->pluginDir)) {
            return;
        }

        $items = scandir($this->pluginDir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            // Skip ALL dot-prefixed entries (`.`, `..`, `.gitkeep`, and the
            // installer's atomic-commit temp sibling `.<Name>.tmp_<rand>`):
            // dotfiles/dot-dirs are never plugins, so they must not register a
            // PSR-4 namespace prefix (WC-220 minor).
            if (str_starts_with($item, '.')) {
                continue;
            }

            $dirPath = $this->pluginDir . '/' . $item;
            if (is_dir($dirPath)) {
                $prefix = $item . '\\';
                self::$psr4Mappings[$prefix] = rtrim(str_replace('\\', '/', (string)realpath($dirPath)), '/') . '/';
            }
        }
    }

    /**
     * Load and register plugins from the plugin directory
     *
     * Records the current plugin-tree fingerprint so that subsequent reload()
     * calls can cheaply detect whether anything changed on disk.
     *
     * @return void
     */
    public function load(): void
    {
        $this->loadDiscovered($this->discover());

        $this->fingerprint = $this->computeFingerprint();
        $this->loaded = true;
    }

    /**
     * Instantiate, gate, order, and register a discovered plugin set (WC-165).
     *
     * Two-phase loading: every plugin is instantiated first (no capability
     * registration), then the SDK-constraint and inter-plugin dependency
     * gates run via composer/semver, satisfied plugins are topologically
     * ordered by dependency, and only then registered. Unsatisfied plugins
     * are quarantined: PluginState::Failed with an admin-visible reason and
     * ZERO capabilities registered.
     *
     * @param array<string, string> $discovered Map of FQCN to file path.
     * @return void
     */
    private function loadDiscovered(array $discovered): void
    {
        // THE SELLABLE-LIMIT CATALOGUE IS REBUILT, NOT APPENDED TO — here rather
        // than in load(), because reload() reaches this method directly and
        // would otherwise be registering into a sealed catalogue and having
        // every declaration refused.
        //
        // Both halves matter. Emptying makes a second pass — a dev reload, a
        // test, a reinstall — produce the same catalogue rather than a growing
        // one. Closing it is the real guarantee: a production host runs several
        // worker processes, and a limit registered after boot would exist in one
        // of them and not the others, so a workspace's access would depend on
        // which worker answered. That reads as flakiness and gets chased for
        // days; refusing the late registration turns it into an error naming the
        // plugin.
        PluginEntitlements::reset();

        $this->roleSeeder?->finishCoreGrantRemovals();

        $candidates = [];
        foreach ($discovered as $fqcn => $filePath) {
            $candidate = $this->instantiatePlugin($fqcn, $filePath);
            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        [$ordered, $quarantined] = $this->gateAndOrder($candidates);

        foreach ($ordered as $candidate) {
            $this->registerPlugin($candidate['plugin'], $candidate['namespacePrefix'], $candidate['fqcn']);

            // WC-210: a plugin carrying a persisted disable signal on disk (a
            // directory `.disabled` sentinel) is registered exactly as if
            // disablePlugin() had been called — its routes/hooks are torn down
            // and its lifecycle is Disabled — so a FRESH loader (another worker)
            // converges on the administratively disabled state. The signal is
            // already on disk, so this teardown must NOT re-persist it.
            if (isset($this->discoveredDisabledByDisk[$candidate['fqcn']])) {
                $this->disableInMemory($candidate['fqcn']);
            }
        }

        foreach ($quarantined as $entry) {
            $this->quarantinePlugin($entry['candidate'], $entry['reason']);
        }

        // WC-220 M4: register a Disabled lifecycle for each directory plugin
        // discovered with a persisted disable, WITHOUT loading its code. A fresh
        // worker thus converges on the Disabled state (and the plugin appears in
        // listings) while its untrusted top-level/constructor code stays unrun
        // until an explicit enable lazily loads it.
        foreach ($this->disabledDirectoryPlugins as $fqcn => $entryFile) {
            $this->registerDisabledPlaceholder($fqcn, $entryFile);
        }

        // Every plugin that is going to declare a limit has now done so. See the
        // note at the top of this method for why the catalogue closes.
        PluginEntitlements::seal();
    }

    /**
     * Register a Disabled, UNLOADED lifecycle for a directory plugin discovered
     * carrying a persisted disable signal (WC-220 M4).
     *
     * The plugin's code is NOT `require`d or instantiated here: a disabled
     * plugin contributes no routes/hooks, so there is nothing to register and no
     * reason to run its (untrusted) top-level + constructor code in the host
     * worker. A lifecycle keyed by the lexically-resolved FQCN is created in
     * state Disabled so {@see getLifecycle()} reports it, and a metadata-only
     * record is retained so {@see getPluginMetadata()} surfaces it (status
     * disabled) and the enable path can resolve and lazily load it.
     *
     * @param string $fqcn The plugin's stable identity (lexically-resolved FQCN).
     * @param string $entryFile The plugin's entry file path (for lazy load).
     * @return void
     */
    private function registerDisabledPlaceholder(string $fqcn, string $entryFile): void
    {
        // Skip if this plugin is already tracked (e.g. an active plugin of the
        // same key) — a loaded plugin's real bookkeeping always wins.
        if (isset($this->lifecycles[$fqcn])) {
            return;
        }

        // The human-readable name without executing the plugin: the name on
        // disk, which is also the name the installer enforces equals getName().
        $displayName = self::installedName($fqcn);

        $lifecycle = new PluginLifecycle($fqcn, $displayName);
        $lifecycle->markLoaded();
        $lifecycle->disable();
        $this->lifecycles[$fqcn] = $lifecycle;
    }

    /**
     * Reload plugins if the plugin directory changed since the last load
     *
     * Designed for FrankenPHP persistent workers: a single PluginLoader instance
     * survives across many requests, so this method is called at the start of a
     * request to pick up plugins that were added, modified, or removed on disk
     * without restarting the worker.
     *
     * Behaviour:
     *  - Added plugins are discovered and registered in-process.
     *  - Removed plugins have their routes and hooks unregistered.
     *  - A modified ALREADY-LOADED plugin cannot be redefined in a live process,
     *    so the old class keeps serving this request and a worker recycle is
     *    requested ({@see consumePendingWorkerRecycle()}); a freshly-respawned
     *    worker recompiles the new source (see {@see materializeClass()}).
     *
     * @return bool True if a change was detected and applied, false if nothing changed
     */
    public function reload(): bool
    {
        if (!$this->loaded) {
            $this->load();
            return true;
        }

        $current = $this->computeFingerprint();

        if ($current === $this->fingerprint) {
            return false;
        }
        $this->noteReplacedCode($this->fingerprint, $current);

        // The set of plugin files changed. Drop the stale manifest cache so the
        // next discover() performs a full filesystem scan instead of trusting
        // outdated FQCN -> path mappings.
        $this->clearCache();

        // Unregister everything currently loaded, then rebuild from disk. This
        // uniformly handles additions, modifications, and removals — and runs
        // the same WC-165 gate/ordering as the initial load.
        $this->unregisterAll();

        $this->loadDiscovered($this->discover());

        $this->fingerprint = $current;

        // Announced only after the registry is whole again: a listener that reads
        // the catalogue must not see it mid-rebuild, with the old plugins already
        // unregistered and the new ones not yet in.
        $this->announceRegistryChange('reload');

        return true;
    }

    /**
     * Get a freshly computed fingerprint of the plugin tree on disk
     *
     * The fingerprint maps each plugin PHP file currently on disk to a
     * "mtime:size" signature. Callers can compare successive fingerprints to
     * decide whether a reload is warranted.
     *
     * @return array<string, string>
     */
    public function getFingerprint(): array
    {
        return $this->computeFingerprint();
    }

    /**
     * The plugins whose files, or whose being on or off, changed since they were loaded here.
     *
     * @return list<string> their folder's name, or the file's for a plugin that is one file
     */
    public function changedOnDisk(): array
    {
        clearstatcache();
        $now = $this->computeFingerprint();
        $root = str_replace('\\', '/', (string) realpath($this->pluginDir)) . '/';
        $names = [];
        foreach (array_keys(array_diff_assoc($now, $this->fingerprint) + array_diff_assoc($this->fingerprint, $now)) as $path) {
            $names[str_starts_with($path, $root) ? explode('/', substr($path, strlen($root)))[0] : $path] = true;
        }

        return array_map(strval(...), array_keys($names));
    }

    /**
     * Compute a fingerprint of every PHP file under the plugin directory
     *
     * @return array<string, string> Map of file path => "mtime:size" signature
     */
    private function computeFingerprint(): array
    {
        if (!is_dir($this->pluginDir)) {
            return [];
        }

        $fingerprint = [];
        try {
            $directory = new \RecursiveDirectoryIterator(
                $this->pluginDir,
                \RecursiveDirectoryIterator::SKIP_DOTS
            );
            $iterator = new \RecursiveIteratorIterator($directory);
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                // WC-210: fingerprint the `.php` sources AND the persisted
                // disable signals. A directory plugin is disabled by writing a
                // non-`.php` `.disabled` sentinel into its folder; without it in
                // the signature, reload() would not detect the change and other
                // workers would never converge on the disabled state. Single-file
                // disables rename `Foo.php` -> `Foo.php.disabled` (also caught
                // here, and the vanished `.php` already perturbs the signature).
                // WHIT-758: and a manifest plugin's `plugin.json`, which holds
                // its declarations; editing it must reload the plugin just as
                // editing its class would.
                $isPhp = $fileInfo->getExtension() === 'php';
                $isDisableSignal = str_ends_with($fileInfo->getFilename(), self::DIR_DISABLED_SENTINEL);
                $isManifest = $fileInfo->getFilename() === ManifestPlugin::FILE_NAME;
                if ($isPhp || $isDisableSignal || $isManifest) {
                    $path = str_replace('\\', '/', (string) $fileInfo->getRealPath());
                    $fingerprint[$path] = $fileInfo->getMTime() . ':' . $fileInfo->getSize();
                }
            }
        } catch (\Throwable) {
            // Treat an unreadable tree as empty rather than crashing the request.
            return [];
        }

        // #1831: the reference-plugins switch decides what discovery finds, so
        // it is part of the signature: flipping it invalidates the manifest
        // cache and makes reload() converge, like a file change would.
        $fingerprint['@' . \Whity\Core\Plugin\ReferencePlugins::ENV] = \Whity\Core\Plugin\ReferencePlugins::enabled() ? 'on' : 'off';

        ksort($fingerprint);

        return $fingerprint;
    }

    /**
     * Unregister all currently loaded plugins (routes, hooks, instances)
     *
     * @return void
     */
    /**
     * Where plugins' document declarations go (SDK 1.56, WHIT-742): template
     * slots and record types as merge fields. Both entry points call this
     * before load(); a host without it registers neither.
     */
    public function setDocumentRegistries(
        \Whity\Core\Document\Slots\TemplateSlotRegistry $slots,
        \Whity\Core\Document\Fields\DocumentFieldRegistry $fields,
        // SDK 1.103 (editor M7): blocks plugins add to the document editor.
        ?\Whity\Core\Document\Blocks\DocumentBlockRegistry $blocks = null,
    ): void {
        $this->templateSlotRegistry = $slots;
        $this->documentFieldRegistry = $fields;
        $this->documentBlockRegistry = $blocks;
    }

    /**
     * Where plugins' agent presets go (SDK 1.61, WHIT-818). Both entry points
     * call this before load(); a host without it registers none.
     */
    public function setAgentPresetRegistry(\Whity\Core\Agent\AgentPresetRegistry $presets): void
    {
        $this->agentPresetRegistry = $presets;
    }

    private function unregisterAll(): void
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $this->agentPresetRegistry?->unregisterPlugin((string) $pluginKey);
            $this->router->unregisterByNamespace($info['namespacePrefix']);
            \Whity\Core\Plugin\PluginCapabilities::forget($info['plugin']->getName());
            \Whity\Core\Plugin\PluginRouteLimits::removeOwner((string) $info['namespacePrefix']);
            // A reload re-declares them from the plugin as it is now.
            $this->templateSlotRegistry?->unregister($info['plugin']->getName());
            $this->documentFieldRegistry?->removeOwner($info['plugin']->getName());
            $this->documentBlockRegistry?->unregister($info['plugin']->getName());
            // A reload must not leave a removed plugin's webhook public (WHIT-671).
            \Whity\Core\Plugin\PluginPublicRoutes::removeOwner($info['namespacePrefix']);
            // Nor its customer-grade permissions (#1872). Only this loader's
            // plugins: another loader in the same process keeps its own.
            \Whity\Core\Identity\CustomerGradePermissions::remove((string) $pluginKey);
        \Whity\Core\Plugin\PluginServiceRoutes::removeOwner($info['namespacePrefix']);
        \Whity\Core\Plugin\PluginCustomerRoutes::removeOwner((string) $info['namespacePrefix']);

            if ($this->hookManager !== null) {
                foreach ($info['hooks'] as $hook) {
                    $this->hookManager->removeListener($hook['event'], $hook['callback']);
                }
            }
        }

        $this->registeredPlugins = [];
        $this->plugins = [];
        $this->administrativelyDisabled = [];
        $this->claimedFeatureIds = [];
        $this->claimedPermissions = [];

        // Reset lifecycle state machines. A reload re-registers every plugin
        // from disk, so each plugin (including a previously failed one whose
        // file changed) gets a fresh lifecycle and a clean error counter.
        $this->lifecycles = [];
    }

    /**
     * Discover all valid plugin classes in the plugin directory
     *
     * Scans `/plugins/` recursively. For each subdirectory under `/plugins/`,
     * maps its directory name to a PSR-4 namespace prefix. It validates
     * that discovered classes implement PluginInterface.
     *
     * @return array<string, string> Array mapping FQCN to file path
     */
    public function discover(): array
    {
        if (!is_dir($this->pluginDir)) {
            return [];
        }

        // Recompute the persisted-disable signal for directory plugins on every
        // discovery pass (WC-210). A fresh loader converges on whatever is on
        // disk now, not on a stale snapshot.
        $this->discoveredDisabledByDisk = [];
        $this->disabledDirectoryPlugins = [];
        $this->killedPlugins = [];

        // 1. Initialize namespaces for all direct subdirectories of pluginDir
        $this->registerPluginNamespaces();

        // 2. Try loading from manifest cache if enabled
        $cachedPlugins = $this->loadManifest();
        if ($cachedPlugins !== null) {
            $validDiscovered = [];
            $cacheValid = true;
            foreach ($cachedPlugins as $fqcn => $filePath) {
                if (file_exists($filePath)) {
                    // A directory plugin carrying a persisted disable is LISTED
                    // disabled but NOT executed in-host (WC-220 M4): record it
                    // for lazy loading on enable and never `require` it here.
                    if ($this->hasDirectoryDisableSentinel($filePath)) {
                        $this->disabledDirectoryPlugins[$fqcn] = $filePath;
                        continue;
                    }
                    // A killed plugin is listed the same way and never run (WHIT-1338).
                    if ($this->isKilledName(self::installedName($fqcn))) {
                        $this->disabledDirectoryPlugins[$fqcn] = $filePath;
                        $this->killedPlugins[$fqcn] = true;
                        continue;
                    }
                    // A refused file is SKIPPED rather than treated as a cache
                    // miss (#841). The rest of the manifest is still an accurate
                    // description of the tree — the entry that cannot be loaded
                    // could not be loaded by a rescan either, and forcing a full
                    // scan on every warm boot would trade a request-killing
                    // fatal for a permanent boot cost.
                    if (!$this->requirePluginFile($filePath, $fqcn)) {
                        continue;
                    }
                    // Check if the class is actually a plugin (triggers autoloading if needed)
                    if (class_exists($fqcn)) {
                        try {
                            $reflection = new ReflectionClass($fqcn);
                            if ($reflection->implementsInterface(PluginInterface::class)) {
                                $validDiscovered[$fqcn] = $filePath;
                                continue;
                            }
                        } catch (\Throwable) {
                            // Fall through to cache invalidation
                        }
                    }
                }
                $cacheValid = false;
                break;
            }
            if ($cacheValid) {
                return $validDiscovered;
            }

            // The cache was invalidated; discard the partial sentinel snapshot
            // and let the full scan below rebuild it from scratch.
            $this->discoveredDisabledByDisk = [];
            $this->disabledDirectoryPlugins = [];
            $this->killedPlugins = [];
        }

        // 3. Scan the plugins directory
        $discovered = [];

        // WC-213: capture the filesystem fingerprint ONCE, immediately before the
        // scan that builds the $discovered map, and thread it through to
        // saveManifest() below. Recomputing the fingerprint inside saveManifest()
        // would sample the tree at a LATER instant than this scan, so a file
        // changing in between would let the manifest persist an OLD plugins map
        // beside a NEW signature — a TOCTOU race that would make the next warm
        // load HIT and serve a stale map. Computing it here (and reusing the same
        // value) guarantees the persisted fingerprint describes the content this
        // scan actually saw, and collapses three tree walks down to one.
        $fingerprint = $this->computeFingerprint();

        // Scan direct items in the pluginDir
        $items = scandir($this->pluginDir);
        if ($items === false) {
            return [];
        }

        foreach ($items as $item) {
            // Skip ALL dot-prefixed entries (`.`, `..`, `.gitkeep`, and the
            // installer's atomic-commit temp sibling `.<Name>.tmp_<rand>`):
            // dotfiles/dot-dirs are never plugins. This also fails closed if a
            // temp dir is leaked by a hard crash mid-commit (before its
            // sentinel) — discovery never require_once's its top-level code
            // (WC-220 minor).
            if (str_starts_with($item, '.')) {
                continue;
            }

            // #1831: HelloWorld and ExamplePlugin ship in the image as examples;
            // with WHITY_REFERENCE_PLUGINS=off (the release image) they don't run.
            if (\Whity\Core\Plugin\ReferencePlugins::skips($item)) {
                continue;
            }

            $itemPath = $this->pluginDir . '/' . $item;

            if (is_dir($itemPath)) {
                // This is a plugin directory (e.g. plugins/MyPlugin)
                // Find all PHP files recursively inside it
                $phpFiles = $this->findPhpFilesRecursively($itemPath);
                $foundValidPluginInDir = false;

                // A directory plugin carries a persisted administrative disable
                // as an empty `.disabled` marker in its folder (WC-210). When
                // present, the plugin is LISTED disabled but its (untrusted) code
                // is NOT executed in the host worker — a disabled plugin
                // contributes no routes/hooks, so requiring/instantiating it
                // would only run its top-level + constructor code for nothing
                // (WC-220 M4). Its entry class is identified WITHOUT execution
                // (source tokenizer, no `require`) and recorded for lazy loading
                // on enable.
                $dirDisabled = file_exists($itemPath . '/' . self::DIR_DISABLED_SENTINEL);
                // A plugin a signed revocation list killed is treated the same
                // way: listed, never executed (WHIT-1338). The directory name is
                // the plugin's name (the installer enforces it).
                $dirKilled = !$dirDisabled && $this->isKilledName($item);

                if ($dirDisabled || $dirKilled) {
                    $entryFile = $this->detectPluginEntryFile($phpFiles);
                    if ($entryFile !== null) {
                        $fqcn = $this->resolveClassFromFile($entryFile);
                        if ($fqcn !== null) {
                            $this->disabledDirectoryPlugins[$fqcn] = $entryFile;
                            if ($dirKilled) {
                                $this->killedPlugins[$fqcn] = true;
                            }
                            $foundValidPluginInDir = true;
                        }
                    }
                    if (!$foundValidPluginInDir) {
                        $warningMsg = "No valid plugin class found in directory {$itemPath}.";
                        if ($this->logger !== null) {
                            $this->logger->warning($warningMsg);
                        } else {
                            error_log($warningMsg);
                        }
                    }
                    continue;
                }

                foreach ($phpFiles as $filePath) {
                    $fqcn = $this->resolveClassFromFile($filePath);
                    if ($fqcn === null) {
                        continue;
                    }

                    // Require the file — unless doing so would redeclare a class
                    // another file already declared, which is a FATAL (#841).
                    if (!$this->requirePluginFile($filePath, $fqcn)) {
                        continue;
                    }

                    // Attempt to load and inspect class
                    if (class_exists($fqcn)) {
                        try {
                            $reflection = new ReflectionClass($fqcn);
                            if ($reflection->implementsInterface(PluginInterface::class)) {
                                $discovered[$fqcn] = $filePath;
                                $foundValidPluginInDir = true;
                            }
                        } catch (\Throwable) {
                            // Ignore
                        }
                    }
                }

                if (!$foundValidPluginInDir) {
                    // No valid plugin class was found in this folder
                    $warningMsg = "No valid plugin class found in directory {$itemPath}.";
                    if ($this->logger !== null) {
                        $this->logger->warning($warningMsg);
                    } else {
                        error_log($warningMsg);
                    }
                }
            } else {
                // This is a file directly under plugins/
                if (pathinfo($item, PATHINFO_EXTENSION) === 'php') {
                    $fqcn = $this->resolveClassFromFile($itemPath);
                    // A killed plugin of one file is listed, never executed, as a
                    // folder is above. Its file name is the plugin's name.
                    if ($fqcn !== null && $this->isKilledName(self::installedName($fqcn))) {
                        $this->disabledDirectoryPlugins[$fqcn] = $itemPath;
                        $this->killedPlugins[$fqcn] = true;
                        continue;
                    }
                    if ($fqcn !== null && $this->requirePluginFile($itemPath, $fqcn)) {
                        if (class_exists($fqcn)) {
                            try {
                                $reflection = new ReflectionClass($fqcn);
                                if ($reflection->implementsInterface(PluginInterface::class)) {
                                    $discovered[$fqcn] = $itemPath;
                                } else {
                                    $warningMsg = "Plugin class {$fqcn} does not implement PluginInterface.";
                                    if ($this->logger !== null) {
                                        $this->logger->warning($warningMsg);
                                    } else {
                                        error_log($warningMsg);
                                    }
                                }
                            } catch (\Throwable) {
                                // Ignore
                            }
                        }
                    }
                }
            }
        }

        // 4. Save to manifest cache if enabled, persisting the SAME fingerprint
        // captured before the scan above (not a freshly recomputed one) so the
        // stored signature matches the scanned content exactly (WC-213).
        $this->saveManifest($discovered, $fingerprint);

        return $discovered;
    }

    /**
     * `require_once` a plugin file, unless doing so would take the host down.
     *
     * THE FAILURE THIS EXISTS TO PREVENT (#841)
     * -----------------------------------------
     * `require_once` deduplicates by PATH, not by class name, so two DIFFERENT
     * files declaring the same fully-qualified name are both executed and the
     * second declaration is `Cannot redeclare class …` — a FATAL. Fatals are not
     * Throwables: the per-plugin error boundary cannot catch one, and discovery
     * runs at boot, so a single bad pair used to 500 EVERY request until someone
     * deleted a directory from the disk. There was no in-product way out.
     *
     * The `class_exists()` calls at the discovery sites ran AFTER the require,
     * which is too late to prevent anything. Prevention has to happen before the
     * file is executed, and the only thing available before execution is the
     * source — hence {@see DeclaredClassScanner}, a lexical pass that reports
     * what a plain require of this file WOULD declare, without running it.
     *
     * TWO REASONS A FILE IS REFUSED
     * -----------------------------
     *  1. COLLISION. Something the file declares is already declared by a
     *     DIFFERENT file. Requiring it would be the fatal. Note that a
     *     `class_exists($fqcn, false)` check alone would not have caught the
     *     likeliest real case — an operator copying `plugins/HelloWorld/` to
     *     `plugins/HelloWorld-old/` — because the name discovery looks for is
     *     derived from the PATH (`HelloWorld-old\HelloWorldPlugin`, which nothing
     *     has declared) while the name the file DECLARES comes from its
     *     `namespace` line (`HelloWorld\HelloWorldPlugin`, which the original
     *     already declared). The declaration, not the lookup, is what fatals.
     *  2. ORPHAN DECLARATION. The file declares class-likes, but none of them is
     *     the $fqcn its location implies. Such a file can contribute nothing:
     *     discovery looks up $fqcn and will not find it, and the PSR-4 autoloader
     *     (which maps a plugin directory to a namespace prefix of the same name)
     *     could never load its classes either — on a WARM boot, where only the
     *     manifest's entry file is required, they simply do not exist. Requiring
     *     it anyway would run its top-level code for nothing AND squat on another
     *     plugin's class name, which is exactly how the copied-directory case
     *     turns into case 1 for the ORIGINAL plugin when the copy is scanned
     *     first (`plugins/Copy of HelloWorld/`). Skipping it makes the outcome
     *     independent of directory order: the real plugin keeps loading.
     *
     * Either way the file is refused, the reason is logged, and — when the file
     * is a plugin's entry file — quarantined against that plugin so the admin
     * plugins list shows WHY it did not load. Every other plugin loads normally:
     * a defective plugin costing itself its load is the established behaviour
     * here; a defective plugin costing the host every request is not.
     *
     * @param string $filePath The plugin file to require.
     * @param string $fqcn The class discovery expects this path to provide.
     * @param string|null $source The already-read source, when the caller has it.
     * @return bool True when the file is loaded; false when it was refused.
     */
    private function requirePluginFile(string $filePath, string $fqcn, ?string $source = null): bool
    {
        $source ??= @file_get_contents($filePath);

        // An unreadable file tells us nothing about its declarations. Requiring
        // it fails on its own terms (a warning, and $fqcn stays undefined),
        // which is not the fatal this guard is about.
        if ($source === false) {
            require_once $filePath;

            return true;
        }

        $declared = DeclaredClassScanner::declaredIn($source);

        $conflict = $this->findRedeclarationConflict($declared, $filePath);
        if ($conflict !== null) {
            $this->refusePluginFile(
                $filePath,
                $fqcn,
                $source,
                "it declares {$conflict['class']}, which {$conflict['declaredIn']} already declares. "
                . 'Two plugins cannot declare the same class; remove or rename one of them'
            );

            return false;
        }

        // PHP class names are case-insensitive, so the lookup has to be too.
        $names = array_map('strtolower', $declared);
        if ($declared !== [] && !in_array(strtolower($fqcn), $names, true)) {
            $this->refusePluginFile(
                $filePath,
                $fqcn,
                $source,
                'it declares ' . implode(', ', $declared) . " rather than the {$fqcn} its location "
                . 'implies, so nothing can load it from here'
            );

            return false;
        }

        require_once $filePath;

        return true;
    }

    /**
     * The first of $declared that a DIFFERENT file has already declared.
     *
     * Autoloading is deliberately OFF: the question is whether the name is
     * already declared in this process, not whether it could be made to load.
     *
     * A name already declared BY THIS SAME FILE is not a conflict — that is the
     * ordinary case of a second discovery pass (a reload) re-requiring a file it
     * loaded earlier, where `require_once` is a no-op. Sameness is decided on
     * the resolved path, and it FAILS CLOSED: if the declaring file's path
     * cannot be resolved (it has since been deleted — a temp fixture, an
     * uninstalled plugin) we cannot prove the two are the same file, and
     * refusing costs one plugin its load while being wrong the other way costs
     * the whole host.
     *
     * @param list<string> $declared Names a require of $filePath would declare.
     * @param string $filePath The file about to be required.
     * @return array{class: string, declaredIn: string}|null The collision, or
     *         null when requiring the file declares nothing that is taken.
     */
    private function findRedeclarationConflict(array $declared, string $filePath): ?array
    {
        foreach ($declared as $name) {
            // Autoload off, and asked in the positive so the name is narrowed
            // to a class-string for the reflection below.
            if (
                !class_exists($name, false)
                && !interface_exists($name, false)
                && !trait_exists($name, false)
            ) {
                continue;
            }

            /** @var class-string $name A name PHP just confirmed is declared. */
            $owner = $this->declaringFileOf($name);
            if ($owner !== null && $this->isSameFile($owner, $filePath)) {
                continue;
            }

            return [
                'class' => $name,
                // Internal (extension) classes have no file. Naming the loaded
                // definition is still more useful than saying nothing.
                'declaredIn' => $owner ?? 'a PHP extension or an evaluated definition',
            ];
        }

        return null;
    }

    /**
     * The file that declared an already-declared class-like, if it has one.
     *
     * @param class-string $name The declared class, interface, or trait name.
     * @return string|null The declaring file, or null for an internal class.
     */
    private function declaringFileOf(string $name): ?string
    {
        try {
            $file = (new ReflectionClass($name))->getFileName();
        } catch (\Throwable) {
            return null;
        }

        return $file === false ? null : $file;
    }

    /**
     * Whether two paths resolve to the same file on disk.
     *
     * Compared case-insensitively on Windows, whose filesystem is: the same file
     * legitimately reaches us spelled two ways (the path an `include` recorded
     * versus the one a directory scan produced), and reading that as two files
     * would refuse a plugin for loading itself.
     *
     * @param string $left One path.
     * @param string $right The other path.
     * @return bool True only when both resolve and refer to the same file.
     */
    private function isSameFile(string $left, string $right): bool
    {
        $leftReal = realpath($left);
        $rightReal = realpath($right);
        if ($leftReal === false || $rightReal === false) {
            return false;
        }

        $leftReal = str_replace('\\', '/', $leftReal);
        $rightReal = str_replace('\\', '/', $rightReal);

        return DIRECTORY_SEPARATOR === '\\'
            ? strcasecmp($leftReal, $rightReal) === 0
            : $leftReal === $rightReal;
    }

    /**
     * Log a refused plugin file and, when it is a plugin's entry file, record
     * the refusal against that plugin so an admin can see it.
     *
     * The lifecycle record is created for the ENTRY file only — the file whose
     * source declares a class implementing {@see PluginInterface}, detected
     * lexically ({@see sourceDeclaresPluginClass()}) because the whole point is
     * that this code must not run. A package's migrations and helpers are
     * refused with a log line and nothing else; without that test a copied
     * directory would post one quarantine record per file in it, all under the
     * same name.
     *
     * @param string $filePath The refused file.
     * @param string $fqcn The class its location implies (the plugin's key).
     * @param string $source The file's source (already read).
     * @param string $reason Why it was refused, phrased to follow "was not loaded:".
     * @return void
     */
    private function refusePluginFile(string $filePath, string $fqcn, string $source, string $reason): void
    {
        $this->logWarning("Plugin file {$filePath} was not loaded: {$reason} (#841).");

        if ($this->sourceDeclaresPluginClass($source)) {
            $this->registerCollisionPlaceholder($fqcn, "Class collision: {$reason}.");
        }
    }

    /**
     * Quarantine a plugin whose entry file was refused before it ever ran.
     *
     * Mirrors {@see registerDisabledPlaceholder()}: a lifecycle record WITHOUT a
     * plugin instance, because the point is that the code was never executed.
     * The display name is the namespace root of the resolved FQCN, which is the
     * on-disk directory name — the same key the admin plugins listing matches
     * on-disk entries by, so a refused copy appears in the list as failed, with
     * the reason, instead of being invisible outside the log.
     *
     * Quarantine (rather than Failed-by-errors) is also what stops an admin from
     * "enabling" it back into the fatal: {@see reEnablePlugin()} refuses a
     * quarantined plugin, and only a disk change can clear the condition.
     *
     * @param string $fqcn The plugin's stable identity (path-resolved FQCN).
     * @param string $reason Admin-visible explanation.
     * @return void
     */
    private function registerCollisionPlaceholder(string $fqcn, string $reason): void
    {
        if (isset($this->lifecycles[$fqcn])) {
            return;
        }

        $lifecycle = new PluginLifecycle($fqcn, explode('\\', $fqcn)[0]);
        $lifecycle->markLoaded();
        $lifecycle->quarantine($reason);
        $this->lifecycles[$fqcn] = $lifecycle;
    }

    /**
     * Find all PHP files in a directory recursively
     *
     * @param string $dir Path to directory
     * @return array<string> List of absolute file paths
     */
    private function findPhpFilesRecursively(string $dir): array
    {
        $phpFiles = [];
        try {
            $directory = new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS);
            $iterator = new \RecursiveIteratorIterator($directory);
            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                    $phpFiles[] = str_replace('\\', '/', $fileInfo->getRealPath());
                }
            }
        } catch (\Throwable) {
            // Ignore
        }
        return $phpFiles;
    }

    /**
     * Identify, WITHOUT EXECUTING ANY CODE, the entry file of a directory plugin
     * (the file declaring a class that implements {@see PluginInterface}).
     *
     * Used for a directory plugin discovered DISABLED (WC-220 M4): we must NOT
     * `require` the (untrusted) file to find its plugin class, so each candidate
     * file's source is read and tokenized ({@see token_get_all}) — a pure
     * lexical pass that never runs the code — to detect a `class … implements …`
     * declaration whose interface list mentions `PluginInterface`. The first
     * matching file (scanned in sorted order for determinism) is returned.
     *
     * This is a heuristic sufficient for the loader's own directory-plugin
     * convention (one plugin class per package); a false positive at most lists
     * a non-plugin disabled (harmless, it is never activated without a later
     * successful instantiation on enable).
     *
     * @param array<string> $phpFiles Candidate PHP file paths inside the dir.
     * @return string|null The entry file path, or null when none is detected.
     */
    private function detectPluginEntryFile(array $phpFiles): ?string
    {
        $sorted = $phpFiles;
        sort($sorted);

        foreach ($sorted as $filePath) {
            $source = @file_get_contents($filePath);
            if ($source === false || $source === '') {
                continue;
            }
            if ($this->sourceDeclaresPluginClass($source)) {
                return $filePath;
            }
        }

        return null;
    }

    /**
     * Whether a PHP source string declares a class implementing PluginInterface,
     * determined purely by tokenizing (no execution) (WC-220 M4).
     *
     * Scans tokens for a `class` declaration followed (before the class body's
     * opening brace) by an `implements` clause whose name list includes
     * `PluginInterface` (matched on the short name, so both the imported alias
     * and a fully-qualified `\Whity\Sdk\PluginInterface` are caught).
     *
     * @param string $source The PHP source to inspect.
     * @return bool
     */
    private function sourceDeclaresPluginClass(string $source): bool
    {
        try {
            $tokens = \PhpToken::tokenize($source);
        } catch (\Throwable) {
            return false;
        }

        $inClass = false;
        $inImplements = false;
        foreach ($tokens as $token) {
            if ($token->is(T_CLASS)) {
                $inClass = true;
                $inImplements = false;
                continue;
            }
            if (!$inClass) {
                continue;
            }
            if ($token->is(T_IMPLEMENTS)) {
                $inImplements = true;
                continue;
            }
            // The class body opens: stop scanning this declaration's header.
            if ($token->text === '{') {
                $inClass = false;
                $inImplements = false;
                continue;
            }
            if ($inImplements && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $short = (string) substr((string) strrchr('\\' . $token->text, '\\'), 1);
                if ($short === 'PluginInterface') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve the fully qualified class name for a given plugin file path
     *
     * @param string $filePath Absolute or relative file path
     * @return string|null Fully qualified class name, or null if cannot resolve
     */
    private function resolveClassFromFile(string $filePath): ?string
    {
        $realPath = realpath($filePath);
        $realPluginDir = realpath($this->pluginDir);
        if ($realPath === false || $realPluginDir === false) {
            return null;
        }

        // Normalize paths to forward slashes for cross-platform matching
        $realPath = str_replace('\\', '/', $realPath);
        $realPluginDir = str_replace('\\', '/', $realPluginDir);

        if (strncmp($realPluginDir, $realPath, strlen($realPluginDir)) !== 0) {
            return null;
        }

        // Get relative path within the plugins directory
        $relative = substr($realPath, strlen($realPluginDir));
        $relative = ltrim($relative, '/');

        if ($relative === '') {
            return null;
        }
        $parts = explode('/', $relative);

        if (count($parts) === 1) {
            // File directly in the plugins directory (e.g. plugins/ExamplePlugin.php)
            $className = pathinfo($parts[0], PATHINFO_FILENAME);
            return 'Whity\\Plugins\\' . $className;
        }

        // File inside a subdirectory (e.g. plugins/MyPlugin/Plugin.php)
        $subDir = $parts[0];
        $classParts = array_slice($parts, 1);
        $classPartsStr = implode('\\', $classParts);
        $className = pathinfo($classPartsStr, PATHINFO_FILENAME);

        return $subDir . '\\' . $className;
    }

    /**
     * The notification types active plugins declare, with their labels
     * (WHIT-1030). A declaration that throws or is malformed costs that plugin
     * its entries here and nothing else.
     *
     * `email_default`: whether email starts on for a person who never chose
     * for the type (#2209).
     *
     * @return list<array{type: string, label: array{en: string, ar: string}, plugin: string, email_default: bool}>
     */
    public function declaredNotificationTypes(): array
    {
        $declared = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (
                !$plugin instanceof \Whity\Sdk\Notification\PluginNotificationsInterface
                || isset($this->administrativelyDisabled[$pluginKey])
                || $lifecycle === null
                || !$lifecycle->isActive()
            ) {
                continue;
            }
            try {
                $slug = \Whity\Core\Plugin\PluginIdentity::slugOf($plugin);
                foreach (\Whity\Core\Notification\PluginNotificationTypes::declared($plugin, $slug) as $type => $declaration) {
                    $declared[] = ['type' => $type, 'label' => $declaration['label'], 'plugin' => $slug, 'email_default' => $declaration['emailDefault']];
                }
            } catch (Throwable $e) {
                $this->logWarning("Plugin {$pluginKey} declares invalid notification types: " . $e->getMessage());
            }
        }

        return $declared;
    }

    /**
     * What active plugins declare to run on a schedule (WHIT-1031). A declaration
     * that throws or is malformed is logged and reported under `unreadable`, so
     * the plugin's existing schedules are left alone.
     *
     * @return array{schedules: array<string, string>, unreadable: list<string>}
     */
    public function collectSchedules(): array
    {
        $schedules = [];
        $unreadable = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (
                !$plugin instanceof \Whity\Sdk\Jobs\PluginScheduledJobsInterface
                || isset($this->administrativelyDisabled[$pluginKey])
                || $lifecycle === null
                || !$lifecycle->isActive()
            ) {
                continue;
            }
            try {
                $slug = \Whity\Core\Plugin\PluginIdentity::slugOf($plugin);
            } catch (Throwable) {
                continue;
            }
            try {
                $schedules += \Whity\Core\Scheduler\PluginSchedules::of($plugin, $slug);
            } catch (Throwable $e) {
                $unreadable[] = $slug;
                $this->logWarning("Plugin {$pluginKey} declares invalid schedules: " . $e->getMessage());
            }
        }

        return ['schedules' => $schedules, 'unreadable' => $unreadable];
    }

    /**
     * Get all registered plugins
     *
     * @return array<PluginInterface> Array of registered plugin instances
     */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /**
     * Register MCP prompts contributed by plugins (WC-7abb732f).
     *
     * Iterates every loaded plugin; those that implement {@see PluginMcpInterface}
     * have their descriptors collected and registered into $registry.
     *
     * Rules:
     * - First registration wins: a plugin prompt whose name is already taken
     *   (by a core prompt or an earlier plugin) is dropped with a warning.
     * - A descriptor with a missing or empty `name` is dropped with a warning.
     * - A getMcpPrompts() call that throws is caught, logged, and treated as
     *   if the plugin contributed nothing; remaining plugins still run.
     * - A plugin that is administratively disabled, auto-failed, or otherwise
     *   not active contributes NOTHING, exactly as in {@see collectJobs()}. A
     *   disabled plugin whose prompts an AI agent could still list and fetch
     *   would still be part of the platform's surface, which is not what
     *   disabling one means — and it is what made prompts/list keep advertising
     *   a plugin after it was turned off (#952).
     * - SDK 1.80 (WHIT-993): only a plugin the operator granted agent context
     *   contributes, and each prompt must declare `requiredPermission`. With no
     *   $granted, no plugin is granted.
     *
     * @param (\Closure(string): bool)|null $granted whether the plugin of this name may reach agents
     */
    public function collectMcpPrompts(PromptRegistry $registry, ?\Closure $granted = null): void
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if (!$plugin instanceof PluginMcpInterface) {
                continue;
            }
            if ($granted === null || !$granted($plugin->getName())) {
                continue;
            }

            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }
            try {
                $descriptors = $plugin->getMcpPrompts();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getMcpPrompts');
                continue;
            }
            foreach ($descriptors as $descriptor) {
                $this->registerMcpPrompt($registry, $descriptor, $pluginKey, $plugin->getName());
            }
        }
    }

    /**
     * Register the async-job handlers contributed by plugins.
     *
     * The same shape as {@see collectMcpPrompts()}, and separate from
     * {@see registerPluginCapabilities()} for the same reason: the registry the
     * handlers go into is not built at plugin-load time. The queue has two ends
     * — the web request path validates submittable names, the `queue:work`
     * worker RUNS them — and each builds its own registry after loading plugins,
     * so the loader hands its declarations to whichever one asks.
     *
     * Rules:
     * - A plugin that is administratively disabled, auto-failed, or otherwise
     *   not in the active lifecycle state contributes NOTHING. A disabled plugin
     *   that kept processing queued work would still be running, which is not
     *   what disabling one means.
     * - Names are namespaced under the plugin (see
     *   {@see JobRegistry::registerFromSource()}), so no plugin can shadow a core
     *   handler or claim another plugin's.
     * - A malformed declaration is refused WHOLE and logged; the plugin
     *   contributes no jobs and every other plugin is unaffected.
     * - A getJobs() call that THROWS goes through the lifecycle error boundary —
     *   the worker runs core's notification delivery and error alerting too, so
     *   no plugin defect may stop it.
     */
    public function collectJobs(JobRegistry $registry): void
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if (!$plugin instanceof PluginJobsInterface) {
                continue;
            }

            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            try {
                // Read BOTH declarations inside the boundary: an exposure list
                // is worthless without the handlers it names, so half a
                // declaration is no declaration.
                $jobs = $plugin->getJobs();
                $submittable = array_values($plugin->getSubmittableJobs()); // @phpstan-ignore arrayValues.list (plugin-supplied value; the SDK type is PHPDoc only)
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getJobs');
                continue;
            }

            try {
                $registry->registerFromSource($plugin->getName(), $jobs, $submittable);
            } catch (InvalidPluginJobException $e) {
                $this->logWarning("Plugin {$pluginKey} declares invalid jobs: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getJobs');
            }
        }
    }

    private function registerMcpPrompt(PromptRegistry $registry, mixed $descriptor, string $pluginKey, string $pluginName): void
    {
        if (!is_array($descriptor)) {
            $this->logWarning("[Plugin:{$pluginKey}] getMcpPrompts() returned a non-array descriptor — skipped.");
            return;
        }
        $name = $descriptor['name'] ?? null;
        if (!is_string($name) || $name === '') {
            $this->logWarning("[Plugin:{$pluginKey}] getMcpPrompts() descriptor missing or empty 'name' — skipped.");
            return;
        }
        if ($registry->has($name)) {
            $this->logWarning("[Plugin:{$pluginKey}] getMcpPrompts() prompt '{$name}' already registered — skipped (first-registration-wins).");
            return;
        }
        $description        = is_string($descriptor['description'] ?? null) ? $descriptor['description'] : '';
        $requiredRole       = is_string($descriptor['requiredRole'] ?? null) && $descriptor['requiredRole'] !== '' ? $descriptor['requiredRole'] : null;
        $requiredPermission = is_string($descriptor['requiredPermission'] ?? null) && $descriptor['requiredPermission'] !== '' ? $descriptor['requiredPermission'] : null;
        // SDK 1.80 (WHIT-993): never open to every caller.
        if ($requiredPermission === null) {
            $this->logWarning("[Plugin:{$pluginKey}] getMcpPrompts() prompt '{$name}' declares no requiredPermission — skipped (SDK 1.80).");
            return;
        }

        $arguments = [];
        foreach (array_slice(is_array($descriptor['arguments'] ?? null) ? $descriptor['arguments'] : [], 0, self::MAX_PROMPT_ITEMS) as $argument) {
            if (is_array($argument) && is_string($argument['name'] ?? null) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $argument['name']) === 1) {
                $arguments[] = new PromptArgument(
                    $argument['name'],
                    is_string($argument['description'] ?? null) ? mb_substr($argument['description'], 0, 500) : '',
                    ($argument['required'] ?? false) === true,
                );
            }
        }
        $messages = [];
        foreach (array_slice(is_array($descriptor['messages'] ?? null) ? $descriptor['messages'] : [], 0, self::MAX_PROMPT_ITEMS) as $message) {
            $role = is_array($message) ? ($message['role'] ?? null) : null;
            $text = is_array($message) && is_array($message['content'] ?? null) ? ($message['content']['text'] ?? null) : null;
            if (in_array($role, ['user', 'assistant'], true) && is_string($text)) {
                $messages[] = new PromptMessage($role, mb_substr($text, 0, self::MAX_PROMPT_TEXT));
            }
        }

        $registry->register(new Prompt(
            name:               $name,
            description:        $description,
            arguments:          $arguments,
            messages:           $messages,
            requiredRole:       $requiredRole,
            requiredPermission: $requiredPermission,
            plugin:             $pluginName,
            toolset:            CoreToolsets::pluginToolsetIdForClass($pluginKey),
        ));
    }

    /**
     * Register the MCP resources plugins offer agents (SDK 1.80, WHIT-993,
     * {@see PluginMcpResourcesInterface}). The same rules as
     * {@see collectMcpPrompts()}: active plugins only, and only those the
     * operator granted agent context; with no $granted, none.
     *
     * @param (\Closure(string): bool)|null $granted whether the plugin of this name may reach agents
     */
    public function collectMcpResources(PluginResourceRegistry $registry, ?\Closure $granted = null): void
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if (!$plugin instanceof PluginMcpResourcesInterface) {
                continue;
            }
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }
            if ($granted === null || !$granted($plugin->getName())) {
                continue;
            }
            try {
                $descriptors = $plugin->getMcpResources();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getMcpResources');
                continue;
            }
            foreach ($descriptors as $descriptor) {
                $refused = is_array($descriptor) // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                    ? $registry->register($descriptor, $plugin->getName(), CoreToolsets::pluginToolsetIdForClass($pluginKey))
                    : 'getMcpResources() returned a non-array descriptor';
                if ($refused !== null) {
                    $this->logWarning("[Plugin:{$pluginKey}] {$refused} — skipped.");
                }
            }
        }
    }

    /**
     * Register the HAND-AUTHORED MCP tools contributed by plugins (SDK 1.43,
     * {@see PluginMcpToolsInterface}).
     *
     * The same shape as {@see collectMcpPrompts()}, and for the same reasons —
     * including the one that matters most: a plugin that is administratively
     * disabled, auto-failed, or otherwise not active contributes NOTHING. A
     * disabled plugin whose TOOLS an AI agent could still list and call would
     * still be part of the platform's surface, which is not what disabling one
     * means. That is #952 exactly, and tools are the half of it where the
     * consequence is an action rather than a listing.
     *
     * `suppressesDerivedMcpTools()` is read here rather than by the deriver,
     * because this is the only place that holds both the plugin instance and
     * its lifecycle state. A suppression from a DISABLED plugin is ignored for
     * the same reason its tools are: a plugin that is off does not get to keep
     * shaping the surface.
     */
    public function collectMcpTools(AuthoredToolRegistry $registry): void
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            if (!$plugin instanceof PluginMcpToolsInterface && !$plugin instanceof PluginMcpToolsetsInterface && !$plugin instanceof PluginMcpGuidanceInterface) {
                continue;
            }

            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            // SDK 1.49 (WHIT-752): the plugin's toolset titles and descriptions.
            if ($plugin instanceof PluginMcpToolsetsInterface) {
                try {
                    foreach ($registry->registerToolsets($plugin->getMcpToolsets(), $pluginKey, $plugin->getName()) as $reason) {
                        $this->logWarning("[Plugin:{$pluginKey}] getMcpToolsets(): {$reason}.");
                    }
                } catch (Throwable $e) {
                    $this->handlePluginThrowable($pluginKey, $e, 'getMcpToolsets');
                }
            }
            // SDK 1.302 (WHIT-2353): what it tells AI apps about doing its jobs.
            if ($plugin instanceof PluginMcpGuidanceInterface) {
                try {
                    foreach ($registry->registerGuidance($plugin->getMcpGuidance(), $pluginKey, $plugin->chooseMcpGuidance(...)) as $reason) {
                        $this->logWarning("[Plugin:{$pluginKey}] getMcpGuidance(): {$reason}.");
                    }
                } catch (Throwable $e) {
                    $this->handlePluginThrowable($pluginKey, $e, 'getMcpGuidance');
                }
            }
            if (!$plugin instanceof PluginMcpToolsInterface) {
                continue;
            }

            try {
                $descriptors = $plugin->getMcpTools();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getMcpTools');
                continue;
            }

            foreach ($descriptors as $descriptor) {
                if (!is_array($descriptor)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                    $this->logWarning("[Plugin:{$pluginKey}] getMcpTools() returned a non-array descriptor — skipped.");
                    continue;
                }
                $reason = $registry->register($descriptor, $pluginKey);
                if ($reason !== null) {
                    $this->logWarning("[Plugin:{$pluginKey}] getMcpTools(): {$reason}.");
                }
            }
            foreach ($registry->drainWarnings() as $warning) {
                $this->logWarning("[Plugin:{$pluginKey}] getMcpTools(): {$warning}.");
            }

            // Read AFTER the descriptors, and in its own try: a plugin whose
            // getMcpTools() threw has contributed nothing, so honouring a
            // suppression from it would remove its derived tools and leave it
            // with no tools at all — the failure would read as "this plugin has
            // no MCP surface" rather than "this plugin errored".
            try {
                if ($plugin->suppressesDerivedMcpTools()) {
                    // The NAMESPACE PREFIX, not the plugin key. That is what a
                    // route carries (`$route['namespacePrefix']`, the same field
                    // `Router::unregisterByNamespace()` filters on), so it is
                    // the only identifier that lets the deriver tell this
                    // plugin's routes from anyone else's. Recording the plugin
                    // key here would produce a suppression that matches nothing
                    // and silently derives the tools anyway.
                    $registry->suppressDerivationFor($info['namespacePrefix']);
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'suppressesDerivedMcpTools');
            }
        }
    }

    /**
     * Get a single registered plugin instance by its stable key (original FQCN).
     *
     * Returns the retained instance from the registration bookkeeping, which
     * includes plugins that are currently DISABLED (administratively or via a
     * persisted disk sentinel) — their instance is kept so they can be
     * re-enabled without a disk reload. Used by the migration-on-enable path
     * (WC-220) to read {@see PluginInterface::getMigrations()} from a
     * still-disabled plugin before flipping it active.
     *
     * For a directory plugin discovered DISABLED and not yet loaded (WC-220 M4),
     * the instance is materialised on demand here (its code is required +
     * instantiated the first time an enable flow asks for it), then retained, so
     * the migration-on-enable path can read its declared migrations without the
     * loader ever having executed it during plain discovery.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return PluginInterface|null The instance, or null if the key is unknown.
     */
    public function getPluginInstance(string $pluginKey): ?PluginInterface
    {
        if (isset($this->registeredPlugins[$pluginKey]['plugin'])) {
            return $this->registeredPlugins[$pluginKey]['plugin'];
        }

        // Lazily load a disabled-but-unloaded directory plugin so its instance
        // (and declared migrations) become available for the enable flow.
        if (isset($this->disabledDirectoryPlugins[$pluginKey])) {
            $this->materializeDisabledDirectoryPlugin($pluginKey);
        }

        return $this->registeredPlugins[$pluginKey]['plugin'] ?? null;
    }

    /**
     * Materialise a disabled-but-unloaded directory plugin into the loader's
     * bookkeeping WITHOUT activating it (WC-220 M4).
     *
     * Requires + instantiates the plugin's code (the first time its untrusted
     * code runs in-host — only ever on an explicit enable flow), registers it
     * into {@see registeredPlugins} as administratively disabled (no routes/
     * hooks registered, lifecycle stays Disabled), and removes it from the
     * unloaded set. Idempotent: a no-op once the plugin is loaded. A load
     * failure leaves the plugin in its disabled-unloaded state.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return bool True if the plugin is now loaded (registered) and disabled.
     */
    private function materializeDisabledDirectoryPlugin(string $pluginKey): bool
    {
        if (isset($this->registeredPlugins[$pluginKey])) {
            return true;
        }
        // A killed plugin's code never runs here, not even to read its metadata
        // for an enable flow (WHIT-1338).
        if (isset($this->killedPlugins[$pluginKey])) {
            return false;
        }
        $entryFile = $this->disabledDirectoryPlugins[$pluginKey] ?? null;
        if ($entryFile === null) {
            return false;
        }

        $candidate = $this->instantiatePlugin($pluginKey, $entryFile);
        if ($candidate === null) {
            return false;
        }

        // Register the plugin's bookkeeping (instance + namespace) but DISABLED:
        // do not register routes/hooks. registerPlugin() would mark it Active, so
        // build the bookkeeping directly and immediately mark it disabled.
        unset($this->disabledDirectoryPlugins[$pluginKey]);

        // Reuse / refresh the lifecycle so it remains in the Disabled state.
        $lifecycle = $this->lifecycles[$pluginKey] ?? null;
        if ($lifecycle === null) {
            $lifecycle = new PluginLifecycle($pluginKey, $candidate['plugin']->getName());
            $lifecycle->markLoaded();
            $lifecycle->disable();
            $this->lifecycles[$pluginKey] = $lifecycle;
        }

        $this->plugins[] = $candidate['plugin'];
        $this->registeredPlugins[$pluginKey] = [
            'plugin' => $candidate['plugin'],
            'namespacePrefix' => $candidate['namespacePrefix'],
            'hooks' => [],
            'frontendFeatures' => [],
            'droppedFrontendFeatures' => [],
            'themeOverrideRoute' => null,
            'homeCard' => null,
        ];
        // Mark administratively disabled so reEnablePlugin() re-registers its
        // capabilities from this retained instance.
        $this->administrativelyDisabled[$pluginKey] = true;

        return true;
    }

    /**
     * Get the lifecycle state machine for a plugin, keyed by its original FQCN.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return PluginLifecycle|null The lifecycle, or null if the plugin is unknown.
     */
    public function getLifecycle(string $pluginKey): ?PluginLifecycle
    {
        return $this->lifecycles[$pluginKey] ?? null;
    }

    /**
     * Get all plugin lifecycle state machines, keyed by original FQCN.
     *
     * @return array<string, PluginLifecycle>
     */
    public function getLifecycles(): array
    {
        return $this->lifecycles;
    }

    /**
     * Get a serialisable status snapshot of every loaded plugin.
     *
     * Intended for the admin plugins API. Each entry exposes the plugin's
     * lifecycle state, consecutive-error count, and last error details.
     *
     * @return array<int, array{id: string, name: string, state: string, consecutive_errors: int, last_error: array{message: string, type: string, trace: string, at: int}|null}>
     */
    public function getPluginStatuses(): array
    {
        $statuses = [];
        foreach ($this->lifecycles as $lifecycle) {
            $statuses[] = $lifecycle->toArray();
        }

        return $statuses;
    }

    /**
     * Every discovered plugin's declared core constraint and dependencies,
     * with whether it is loaded right now (WHIT-587 update pre-flight).
     *
     * `currently_loaded` is true for a plugin that passed the gates and is
     * registered, whatever its lifecycle state since; a plugin quarantined at
     * boot is false. Directory plugins discovered disabled were never read, so
     * they are not listed: their requirements are unknown until enabled.
     *
     * @return list<array{name: string, version: string, core_constraint: string, dependencies: array<string, string>, currently_loaded: bool}>
     */
    public function getDeclaredRequirements(): array
    {
        $loaded = [];
        foreach ($this->registeredPlugins as $info) {
            $loaded[$info['plugin']->getName()] = true;
        }

        $requirements = [];
        foreach ($this->declaredRequirements as $name => $declared) {
            $requirements[] = $declared + ['currently_loaded' => isset($loaded[$name])];
        }

        return $requirements;
    }

    /**
     * Get admin-facing metadata for every registered plugin.
     *
     * Combines each plugin's static descriptor (name, version, declared route
     * and permission counts) with its live lifecycle status, producing the shape
     * the plugins admin API lists. Plugins keep their bookkeeping (and therefore
     * appear here) even while administratively disabled, so the status reflects
     * the current lifecycle state rather than disappearing from the listing.
     *
     * @return array<int, array{id: string, name: string, version: string, status: string, routes_count: int, permissions_count: int}>
     */
    public function getPluginMetadata(): array
    {
        $metadata = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            $plugin = $info['plugin'];
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;

            $metadata[] = [
                'id' => $pluginKey,
                'name' => $plugin->getName(),
                'version' => $plugin->getVersion(),
                'status' => $lifecycle?->getState()->value ?? PluginState::Loaded->value,
                'routes_count' => count($plugin->getRoutes()),
                'permissions_count' => count($plugin->getPermissions()),
            ];
        }

        // WC-220 M4: surface directory plugins discovered disabled but NOT
        // loaded (their code is never executed in-host until enable). They are
        // not in registeredPlugins, so list them here from their lifecycle-only
        // record. Counts/version are unknown without loading, so report safe
        // zeros/empty — the plugin is disabled and contributes nothing anyway.
        foreach ($this->disabledDirectoryPlugins as $fqcn => $entryFile) {
            if (isset($this->registeredPlugins[$fqcn])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$fqcn] ?? null;

            $metadata[] = [
                'id' => $fqcn,
                // Name without executing the plugin: the name on disk, which the
                // installer enforces equals the declared getName().
                'name' => self::installedName($fqcn),
                'version' => '',
                'status' => $lifecycle?->getState()->value ?? PluginState::Disabled->value,
                'routes_count' => 0,
                'permissions_count' => 0,
            ];
        }

        return $metadata;
    }

    /**
     * Manually re-enable a failed or administratively disabled plugin.
     *
     * Returns the plugin to the active state with a clean error counter so it can
     * serve requests again. When the plugin had been administratively disabled
     * via {@see disablePlugin()} (its routes and hooks unregistered), those
     * capabilities are re-registered from the retained instance so it serves
     * traffic again. Used by the admin plugins API.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return bool True if the plugin existed and was re-enabled, false if unknown.
     */
    public function reEnablePlugin(string $pluginKey): bool
    {
        $lifecycle = $this->lifecycles[$pluginKey] ?? null;
        if ($lifecycle === null) {
            return false;
        }

        // A QUARANTINED plugin (WC-165: unsatisfied SDK/dependency
        // requirements) cannot be re-enabled by an admin action: nothing about
        // its requirements changed, no capabilities were ever registered, and
        // reEnable() would destroy the only record of WHY it was refused.
        // Only a disk change (re-gated by reload()) can clear the condition.
        if ($lifecycle->isQuarantined()) {
            return false;
        }

        $this->roleSeeder?->finishCoreGrantRemovals();

        // WC-220 M4: a directory plugin discovered disabled was deliberately NOT
        // loaded. Enabling it is the first time its code runs in-host — lazily
        // materialise it (require + instantiate, still disabled) so its
        // capabilities can be registered below from a retained instance.
        if (
            !isset($this->registeredPlugins[$pluginKey])
            && isset($this->disabledDirectoryPlugins[$pluginKey])
        ) {
            if (!$this->materializeDisabledDirectoryPlugin($pluginKey)) {
                return false;
            }
        }

        // A plugin disabled via disablePlugin() had its routes and hooks
        // unregistered but its bookkeeping retains the instance. Re-register its
        // capabilities so it can serve traffic once active again. Auto-failed
        // plugins keep their capabilities registered (short-circuited by the
        // error boundary) and so must not be re-registered.
        $info = $this->registeredPlugins[$pluginKey] ?? null;
        if ($info === null) {
            return false;
        }
        $reRegister = isset($this->administrativelyDisabled[$pluginKey]);

        // WC-210 / #2520: clear any persisted disable signal BEFORE transitioning
        // lifecycle to Active, so a disk persistence failure leaves the plugin
        // cleanly Disabled in memory instead of phantom-Active with a lingering
        // .disabled sentinel on disk.
        $this->clearDisableSignal($pluginKey, $info['plugin']->getName());

        if ($reRegister) {
            try {
                $registered = $this->registerCapabilities(
                    $info['plugin'],
                    $info['namespacePrefix'],
                    $pluginKey
                );
            } catch (Throwable $e) {
                // Roll back partial registrations and restore disable sentinel so
                // the plugin stays cleanly Disabled on capability registration failure.
                $this->router->unregisterByNamespace($info['namespacePrefix']);
                try {
                    $this->persistDisableSignal($pluginKey, $info['plugin']->getName());
                } catch (Throwable) {
                    // Best-effort rollback; surface original capability registration error.
                }
                throw $e;
            }
            $this->registeredPlugins[$pluginKey] = [
                'plugin' => $info['plugin'],
                'namespacePrefix' => $info['namespacePrefix'],
                'hooks' => $registered['hooks'],
                'frontendFeatures' => $registered['frontendFeatures'],
                'droppedFrontendFeatures' => $registered['droppedFrontendFeatures'],
                'themeOverrideRoute' => $registered['themeOverrideRoute'],
                'homeCard' => $registered['homeCard'],
            ];
            unset($this->administrativelyDisabled[$pluginKey]);
        }

        $lifecycle->reEnable();

        // Enabling a plugin that was discovered disabled is the first time its
        // permissions reach the catalogue.
        $enabled = $this->registeredPlugins[$pluginKey]['plugin'] ?? null;
        if ($enabled instanceof PluginInterface) {
            $this->roleSeeder?->catalogue($enabled);
        }

        unset($this->discoveredDisabledByDisk[$pluginKey]);
        $this->fingerprint = $this->computeFingerprint();

        $this->announceRegistryChange('enable');

        return true;
    }

    /**
     * Administratively disable an active (or failed) plugin at runtime.
     *
     * Transitions the plugin's lifecycle to {@see PluginState::Disabled} and
     * removes its registered capabilities: routes are dropped from the router via
     * {@see Router::unregisterByNamespace()} (WC-8) and hook subscriptions are
     * removed from the hook manager. The plugin instance and namespace prefix are
     * retained in bookkeeping so {@see reEnablePlugin()} can restore it without a
     * disk reload. Worker-level state by design.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return bool True if the plugin existed and was disabled, false if unknown.
     */
    public function disablePlugin(string $pluginKey): bool
    {
        if (!$this->disableInMemory($pluginKey)) {
            // #2520: an unloaded disabled directory plugin is already Disabled
            // on disk and in the lifecycle table; treat disable as idempotent
            // instead of returning false (404 Plugin not found).
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if (
                $lifecycle !== null
                && $lifecycle->getState() === PluginState::Disabled
                && isset($this->disabledDirectoryPlugins[$pluginKey])
            ) {
                return true;
            }

            return false;
        }

        // WC-210: persist the disable to disk so every OTHER FrankenPHP worker
        // converges on this state at its next load()/reload(), instead of
        // continuing to serve the plugin from its own in-memory bookkeeping.
        $info = $this->registeredPlugins[$pluginKey] ?? null;
        if ($info !== null) {
            $this->persistDisableSignal($pluginKey, $info['plugin']->getName());
        }
        $this->fingerprint = $this->computeFingerprint();

        // Announced from here rather than from disableInMemory(): that helper also
        // runs once per already-disabled plugin during loadDiscovered(), and a
        // boot is not a change (see onRegistryChanged()). uninstallPlugin() goes
        // through this method, so it is covered without announcing twice.
        $this->announceRegistryChange('disable');

        return true;
    }

    /**
     * Tear down a plugin's runtime capabilities and mark it Disabled in-memory.
     *
     * Shared by the public {@see disablePlugin()} (which then persists the
     * disable to disk) and by {@see loadDiscovered()} when a plugin is
     * discovered already carrying a persisted disable signal (so the signal must
     * NOT be re-written). Routes are dropped from the router, hook subscriptions
     * removed, and the lifecycle transitioned to {@see PluginState::Disabled};
     * the plugin instance and namespace prefix are retained so
     * {@see reEnablePlugin()} can restore it without a disk reload.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return bool True if the plugin existed and was disabled, false if unknown.
     */
    private function disableInMemory(string $pluginKey): bool
    {
        $lifecycle = $this->lifecycles[$pluginKey] ?? null;
        $info = $this->registeredPlugins[$pluginKey] ?? null;
        if ($lifecycle === null || $info === null) {
            return false;
        }

        // Drop the plugin's routes and hook subscriptions so it stops serving.
        $this->router->unregisterByNamespace($info['namespacePrefix']);
        // ...and its public webhook paths with them (WHIT-671), so a disabled
        // plugin leaves nothing reachable without tenant resolution.
        \Whity\Core\Plugin\PluginPublicRoutes::removeOwner($info['namespacePrefix']);
        \Whity\Core\Plugin\PluginServiceRoutes::removeOwner($info['namespacePrefix']);
        \Whity\Core\Plugin\PluginCustomerRoutes::removeOwner((string) $info['namespacePrefix']);
        \Whity\Core\Plugin\PluginCapabilities::forget($info['plugin']->getName());
        \Whity\Core\Plugin\PluginRouteLimits::removeOwner((string) $info['namespacePrefix']);
        // A disabled or uninstalled plugin vouches for nothing (#1872): its
        // customer-grade permissions are privileged for customers again.
        \Whity\Core\Identity\CustomerGradePermissions::remove($pluginKey);
        \Whity\Auth\RoleChecker::clearCache();

        if ($this->hookManager !== null) {
            foreach ($info['hooks'] as $hook) {
                $this->hookManager->removeListener($hook['event'], $hook['callback']);
            }
        }

        // Hooks are now unregistered; clear the recorded subscriptions so a later
        // re-enable does not attempt to remove stale callbacks. Mark the plugin
        // as administratively disabled so re-enable knows to re-register it.
        $this->registeredPlugins[$pluginKey]['hooks'] = [];
        $this->administrativelyDisabled[$pluginKey] = true;

        // What its roles were given stays: this also runs for an update and at a
        // boot that finds the plugin off, and a permission an administrator took
        // away must not come back with the next enable. uninstallPlugin() removes
        // it, and the operator's switch-off ends the approved core permissions
        // (PluginCoreGrants::removeEverywhere()).

        // THE PLUGIN'S DECLARED LIMITS STAY IN THE CATALOGUE, and that is a
        // decision rather than an omission.
        //
        // Withdrawing them here looked right — a disabled plugin enforces
        // nothing, so why keep its limits priced — and it is wrong for a
        // specific reason: re-enabling re-registers a plugin's CAPABILITIES
        // (above) but reaches this class's activation path not at all, and the
        // catalogue is sealed after boot. So a disable followed by an enable
        // would leave an ACTIVE plugin whose limits had silently vanished, with
        // its gates reading "unlimited" until the next restart. That is the
        // harmful direction: a running feature with no limits beats a stopped
        // feature with stale ones.
        //
        // They are withdrawn on UNINSTALL instead, where the plugin is actually
        // going away — see uninstallPlugin(). A disabled plugin that is never
        // re-enabled loses them at the next restart anyway, because it will not
        // be there to declare them.

        $lifecycle->disable();

        return true;
    }

    /**
     * Return a dry-run plan for uninstalling a plugin without mutating anything.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @return array{plugin: string, status: string, migrations_to_roll_back: list<string>, directory: string|null, will_remove_directory: bool}|null
     *   Null when the plugin is not known to this loader.
     */
    public function planUninstall(string $pluginKey): ?array
    {
        $info = $this->registeredPlugins[$pluginKey] ?? null;
        if ($info === null) {
            return null;
        }

        $plugin = $info['plugin'];
        $lifecycle = $this->lifecycles[$pluginKey] ?? null;
        $status = $lifecycle?->getState()->value ?? 'unknown';

        $directory = $this->resolvePluginDirectory($pluginKey, $plugin->getName());

        // Migrations cannot be queried without a PDO, so report what is declared.
        $declaredMigrations = [];
        foreach ($plugin->getMigrations() as $fqcn) {
            if (is_string($fqcn)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                $short = substr((string) strrchr('\\' . $fqcn, '\\'), 1);
                $declaredMigrations[] = 'plugin:' . $plugin->getName() . ':' . $short;
            }
        }

        return [
            'plugin' => $plugin->getName(),
            'status' => $status,
            'migrations_to_roll_back' => $declaredMigrations,
            'directory' => $directory,
            'will_remove_directory' => $directory !== null,
        ];
    }

    /**
     * Orchestrate full plugin uninstall: disable → rollback migrations → remove directory.
     *
     * When $force is false and migration rollback returns errors, the directory
     * is NOT removed (the plugin is left disabled but its files intact) and the
     * errors are surfaced in the return value. Pass $force = true to remove the
     * directory even when rollback had errors.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param \PDO   $pdo       Live database connection for migration tracking.
     * @param bool   $force     When true, remove the directory even after migration errors.
     * @return array{plugin: string, disabled: bool, migrations_rolled_back: list<string>, directory_removed: bool, errors: list<string>}
     */
    public function uninstallPlugin(string $pluginKey, \PDO $pdo, bool $force = false): array
    {
        $info = $this->registeredPlugins[$pluginKey] ?? null;
        $pluginName = $info !== null ? $info['plugin']->getName() : $pluginKey;

        // Step 1: disable (tears down routes and hooks).
        $disabled = $this->disablePlugin($pluginKey);

        // Step 2: roll back migrations.
        $rollback = new PluginMigrationRollback($pdo);
        $rollbackResult = $rollback->rollback($pluginName);

        $errors = $rollbackResult['errors'];
        $migrationsRolledBack = $rollbackResult['rolled_back'];

        // Step 3: remove directory only when safe (or forced).
        $directoryRemoved = false;
        if ($errors === [] || $force) {
            // Before the files: if this fails, the plugin is still here to try again.
            \Whity\Core\Plugin\PersonalSwitches::forget($pdo, $pluginName);
            // The plugin is going away, so what it gave its roles goes too. Role
            // rows stay (PluginRoleSeeder::removeGrants()). Errors are swallowed
            // by the seeder. The queue worker's loader, which ends the 30 days, has
            // no seeder of its own.
            $seeder = $this->roleSeeder ?? new PluginRoleSeeder($pdo, $this->logger);
            if ($info !== null && $info['plugin'] instanceof PluginRolesInterface) {
                $seeder->removeGrants($info['plugin'], TenantContext::getTenantId() ?? PluginRoleSeeder::SYSTEM_TENANT_ID);
            }
            $seeder->removeAllGrantsOf($info !== null ? $pluginName : self::installedName($pluginKey));

            $directory = $this->resolvePluginDirectory($pluginKey, $pluginName);
            if ($directory !== null) {
                $this->removeRecursive($directory);
                $directoryRemoved = true;
                // An update that still waited would block installing it again (WHIT-2116).
                (new PluginInstaller($this->pluginDir))->discardStagedUpdate($pluginName);
            }
        }

        // WITHDRAW THE LIMITS THIS PLUGIN SOLD, now that it is actually gone.
        // Leaving them would keep a priced feature in the tier editor with
        // nothing left to enforce it — worse than never selling it, because
        // somebody is paying for it.
        //
        // Only after the removal has actually been committed, so a uninstall
        // that stopped at an error leaves the catalogue as it found it.
        //
        // The VALUES tiers hold against those keys are deliberately NOT deleted.
        // Resolution ignores a value whose key is not declared, so they gate
        // nothing; and an operator who reinstalls the plugin gets their pricing
        // back rather than having to rebuild it. Removing pricing is a
        // deliberate act on the tier screen, not a side effect of an uninstall.
        if ($directoryRemoved) {
            PluginEntitlements::forget($pluginName);
        }

        return [
            'plugin' => $pluginName,
            'disabled' => $disabled,
            'migrations_rolled_back' => $migrationsRolledBack,
            'directory_removed' => $directoryRemoved,
            'errors' => $errors,
        ];
    }

    /**
     * Resolve the on-disk path for a plugin, validating it stays under pluginDir.
     *
     * Supports both single-file plugins (plugins/Name.php) and directory-based
     * plugins (plugins/Name/). Returns null for plugins with no on-disk presence
     * or when the resolved path would escape the plugins directory (path traversal
     * guard).
     *
     * @param string $pluginKey  The plugin's FQCN key.
     * @param string $pluginName The plugin's declared getName() value.
     * @return string|null Absolute path, or null if not determinable / unsafe.
     */
    private function resolvePluginDirectory(string $pluginKey, string $pluginName): ?string
    {
        $parts = explode('\\', $pluginKey);
        $lastPart = (string) end($parts);
        $candidates = array_unique([$pluginName, $lastPart]);

        // Hoist realpath() outside the loop — one syscall per call, not one per candidate.
        $realPluginDir = realpath($this->pluginDir);

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            // Path traversal guard: candidate must be a plain name with no
            // directory separators or relative components.
            if (str_contains($candidate, '/') || str_contains($candidate, '\\')
                || $candidate === '.' || $candidate === '..') {
                continue;
            }

            $dirPath = $this->pluginDir . '/' . $candidate;
            $filePath = $this->pluginDir . '/' . $candidate . '.php';
            $disabledPath = $this->pluginDir . '/' . $candidate . '.php.disabled';

            // Validate the resolved path sits under the plugin directory.
            if ($realPluginDir !== false) {
                // Anchor with a trailing separator so "/var/plugins_evil" cannot
                // pass a prefix check against "/var/plugins".
                $anchor = rtrim($realPluginDir, '/\\') . DIRECTORY_SEPARATOR;

                $realDir = realpath($dirPath);
                $realFile = realpath($filePath);
                $realDisabled = realpath($disabledPath);

                if ($realDir !== false && str_starts_with($realDir . DIRECTORY_SEPARATOR, $anchor)) {
                    return $dirPath;
                }
                if ($realFile !== false && str_starts_with($realFile . DIRECTORY_SEPARATOR, $anchor)) {
                    return $filePath;
                }
                if ($realDisabled !== false && str_starts_with($realDisabled . DIRECTORY_SEPARATOR, $anchor)) {
                    return $disabledPath;
                }
            } else {
                // pluginDir does not exist yet (tests); fall back to string check.
                if (is_dir($dirPath)) {
                    return $dirPath;
                }
                if (file_exists($filePath)) {
                    return $filePath;
                }
                if (file_exists($disabledPath)) {
                    return $disabledPath;
                }
            }
        }

        return null;
    }

    /**
     * Whether the directory plugin owning $filePath carries a persisted disable.
     *
     * Walks up from the plugin's entry file to the immediate child directory of
     * the plugin root and checks for the {@see DIR_DISABLED_SENTINEL} marker.
     * Single-file plugins (whose entry sits directly under the plugin root) have
     * no enclosing directory and therefore never match here — they persist a
     * disable via the `.php.disabled` rename instead.
     *
     * @param string $filePath Absolute path to a discovered plugin entry file.
     * @return bool
     */
    private function hasDirectoryDisableSentinel(string $filePath): bool
    {
        $realPluginDir = realpath($this->pluginDir);
        $realFile = realpath($filePath);
        if ($realPluginDir === false || $realFile === false) {
            return false;
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $realPluginDir), '/');
        $dir = rtrim(str_replace('\\', '/', dirname($realFile)), '/');

        // Walk up until the directory immediately under the plugin root.
        while ($dir !== $normalizedRoot && str_starts_with($dir . '/', $normalizedRoot . '/')) {
            $parent = dirname($dir);
            if ($parent === $normalizedRoot) {
                return file_exists($dir . '/' . self::DIR_DISABLED_SENTINEL);
            }
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return false;
    }

    /** How long the jobs of a plugin that is turned off wait for it. */
    private const JOBS_WAIT = 86400;

    /**
     * Until when the jobs of the plugin with this slug may wait, for a worker
     * that has no code for them (WHIT-2144). Turned off for everybody, as an
     * update leaves it: a day from then. Blocked, or not here any more: 0, they
     * never run. On: null, this worker is only older than the job.
     */
    public function jobsWaitUntil(string $slug): ?int
    {
        clearstatcache();
        foreach (glob($this->pluginDir . '/*') ?: [] as $path) {
            $isFile = !is_dir($path);
            $name = $isFile ? preg_replace('/\.php(\.disabled)?$/D', '', basename($path), 1, $isPlugin) : basename($path);
            if (($isFile && $isPlugin === 0) || \Whity\Core\Support\SourceSlug::from((string) $name) !== $slug) {
                continue;
            }
            if ($this->isKilledName((string) $name)) {
                return 0;
            }
            // A plugin of one file is marked by its file's new name, which only the change time tells.
            $since = match (true) {
                !$isFile => @filemtime($path . '/' . self::DIR_DISABLED_SENTINEL),
                str_ends_with($path, '.disabled') => @filectime($path),
                default => false,
            };

            return $since === false ? null : $since + self::JOBS_WAIT;
        }

        return 0;
    }

    /**
     * Persist an administrative disable to disk so other workers converge (WC-210).
     *
     * Single-file plugins are renamed `Foo.php` -> `Foo.php.disabled` (discovery
     * already skips the latter). Directory plugins keep their entry file intact
     * (renaming it breaks PSR-4 autoloading) and instead get an empty
     * {@see DIR_DISABLED_SENTINEL} marker written into their folder, which
     * discovery honours. Idempotent: a no-op when the plugin is already
     * persistently disabled. The plugin identity is resolved through the
     * traversal-guarded {@see resolvePluginDirectory()}.
     *
     * @param string $pluginKey  The plugin's stable identity (original FQCN).
     * @param string $pluginName The plugin's declared getName() value.
     * @return void
     */
    private function persistDisableSignal(string $pluginKey, string $pluginName): void
    {
        $path = $this->resolvePluginDirectory($pluginKey, $pluginName);
        if ($path === null) {
            return;
        }

        if (is_dir($path)) {
            $sentinel = rtrim($path, '/\\') . '/' . self::DIR_DISABLED_SENTINEL;
            if (!file_exists($sentinel) && @file_put_contents($sentinel, '') === false) {
                throw new \Whity\Core\Exception\PluginPersistenceException(
                    "Could not persist the disable for plugin '{$pluginName}': writing the sentinel failed."
                );
            }
            return;
        }

        // Single-file plugin. Already-disabled file: nothing to do (idempotent).
        if (str_ends_with($path, '.php.disabled')) {
            return;
        }

        if (str_ends_with($path, '.php')) {
            $disabledPath = $path . '.disabled';
            if (!file_exists($disabledPath) && !@rename($path, $disabledPath)) {
                throw new \Whity\Core\Exception\PluginPersistenceException(
                    "Could not persist the disable for plugin '{$pluginName}': renaming the file failed."
                );
            }
        }
    }

    /**
     * Clear a persisted administrative disable so other workers converge (WC-210).
     *
     * Reverses {@see persistDisableSignal()}: removes the directory sentinel, or
     * renames `Foo.php.disabled` back to `Foo.php`. Idempotent: a no-op when the
     * plugin is already persistently enabled.
     *
     * @param string $pluginKey  The plugin's stable identity (original FQCN).
     * @param string $pluginName The plugin's declared getName() value.
     * @return void
     */
    private function clearDisableSignal(string $pluginKey, string $pluginName): void
    {
        $path = $this->resolvePluginDirectory($pluginKey, $pluginName);
        if ($path === null) {
            return;
        }

        if (is_dir($path)) {
            $sentinel = rtrim($path, '/\\') . '/' . self::DIR_DISABLED_SENTINEL;
            if (file_exists($sentinel) && !@unlink($sentinel)) {
                throw new \Whity\Core\Exception\PluginPersistenceException(
                    "Could not persist the re-enable for plugin '{$pluginName}': removing the sentinel failed."
                );
            }
            return;
        }

        // Single-file plugin: rename the `.php.disabled` file back to `.php`.
        if (str_ends_with($path, '.php.disabled')) {
            $enabledPath = substr($path, 0, -strlen('.disabled'));
            if (!file_exists($enabledPath) && !@rename($path, $enabledPath)) {
                throw new \Whity\Core\Exception\PluginPersistenceException(
                    "Could not persist the re-enable for plugin '{$pluginName}': renaming the file failed."
                );
            }
        }
    }

    /**
     * Recursively remove a directory or single file.
     *
     * Silently returns when the path does not exist.
     *
     * @param string $path Absolute path to remove.
     */
    private function removeRecursive(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }
        $files = array_diff($entries, ['.', '..']);
        foreach ($files as $file) {
            $this->removeRecursive($path . '/' . (string) $file);
        }

        @rmdir($path);
    }

    /**
     * Load a single plugin class and register it
     *
     * When the same plugin file has already been required earlier in this
     * process with DIFFERENT contents (a hot-reload of a modified plugin), the
     * original class is already locked into memory and cannot be redefined.
     * In that case the source is re-evaluated under a content-versioned
     * namespace so the updated code actually runs. Brand-new plugins are loaded
     * directly. See the class docblock / PR notes for the tradeoff.
     *
     * @param string $fqcn Fully qualified class name of the plugin
     * @param string $filePath File path of the plugin
     * @return void
     */
    /**
     * Materialize and instantiate a plugin class WITHOUT registering it.
     *
     * @param string $fqcn Original fully qualified class name
     * @param string $filePath Plugin file path
     * @return array{fqcn: string, plugin: PluginInterface, namespacePrefix: string}|null
     */
    private function instantiatePlugin(string $fqcn, string $filePath): ?array
    {
        $effectiveFqcn = $this->materializeClass($fqcn, $filePath);
        if ($effectiveFqcn === null) {
            return null;
        }

        // Use reflection to validate and get instance
        try {
            $reflectionClass = new ReflectionClass($effectiveFqcn);
            if (!$reflectionClass->implementsInterface(PluginInterface::class)) {
                $warningMsg = "Plugin class {$fqcn} does not implement PluginInterface.";
                if ($this->logger !== null) {
                    $this->logger->warning($warningMsg);
                } else {
                    error_log($warningMsg);
                }
                return null;
            }

            // Extract namespace prefix
            $namespacePrefix = $reflectionClass->getNamespaceName();

            /** @var PluginInterface $plugin */
            $plugin = new $effectiveFqcn();
        } catch (\Throwable $e) {
            $errorMsg = "Failed to load plugin {$fqcn}: " . $e->getMessage();
            if ($this->logger !== null) {
                $this->logger->error($errorMsg);
            } else {
                error_log($errorMsg);
            }
            return null;
        }

        return ['fqcn' => $fqcn, 'plugin' => $plugin, 'namespacePrefix' => $namespacePrefix];
    }

    /**
     * Evaluate the WC-165 compatibility gates and order plugins by dependency.
     *
     * Gates, evaluated with composer/semver:
     *  - duplicate plugin names (the later discovery is quarantined);
     *  - the SDK constraint ({@see PluginRequirementsInterface::getSdkConstraint()})
     *    against {@see Sdk::VERSION};
     *  - the host CORE constraint ({@see PluginRequirementsInterface::getCoreConstraint()})
     *    against {@see CoreVersion::VERSION} (WC-211);
     *  - inter-plugin dependencies (existence + version range), iterated to a
     *    fixpoint so quarantine CASCADES to dependents of failed plugins;
     *  - dependency cycles (every member quarantined).
     *
     * Plugins without a {@see PluginRequirementsInterface} declaration load
     * unconditionally (backward compatible). Ordering is Kahn's algorithm,
     * stable with respect to discovery order among unconstrained peers.
     *
     * @param list<array{fqcn: string, plugin: PluginInterface, namespacePrefix: string}> $candidates
     * @return array{
     *   0: list<array{fqcn: string, plugin: PluginInterface, namespacePrefix: string}>,
     *   1: list<array{candidate: array{fqcn: string, plugin: PluginInterface, namespacePrefix: string}, reason: string}>
     * }
     */
    private function gateAndOrder(array $candidates): array
    {
        $quarantined = [];
        $this->declaredRequirements = [];

        // Index by declared plugin name; duplicates are quarantined. The name
        // and requirements are captured ONCE here — every later phase works
        // from these snapshots, so a plugin whose accessors return varying
        // values cannot end up half-registered, half-quarantined.
        /** @var array<string, array{fqcn: string, plugin: PluginInterface, namespacePrefix: string, sdkConstraint: string, coreConstraint: string, deps: array<string, string>}> $byName */
        $byName = [];
        foreach ($candidates as $candidate) {
            $name = $candidate['plugin']->getName();
            if (isset($byName[$name])) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => "duplicate plugin name '{$name}' (already provided by {$byName[$name]['fqcn']})",
                ];
                continue;
            }

            // A throwing requirements declaration fails CLOSED: it is a
            // stronger incompatibility signal than an unparseable string
            // (e.g. plugin code referencing SDK symbols this host lacks).
            try {
                $candidate['sdkConstraint'] = $this->sdkConstraintOf($candidate['plugin']);
                $candidate['coreConstraint'] = $this->coreConstraintOf($candidate['plugin']);
                $candidate['deps'] = $this->dependenciesOf($candidate['plugin']);
            } catch (\Throwable $e) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => 'requirements declaration threw ' . get_class($e) . ': ' . $e->getMessage(),
                ];
                continue;
            }

            try {
                $declaredVersion = $candidate['plugin']->getVersion();
            } catch (\Throwable) {
                $declaredVersion = '';
            }
            $this->declaredRequirements[$name] = [
                'name' => $name,
                'version' => $declaredVersion,
                'core_constraint' => $candidate['coreConstraint'],
                'dependencies' => $candidate['deps'],
            ];

            $byName[$name] = $candidate;
        }

        // SDK-constraint gate.
        foreach ($byName as $name => $candidate) {
            $constraint = $candidate['sdkConstraint'];
            if ($constraint === '') {
                continue;
            }

            try {
                $satisfied = Semver::satisfies(Sdk::VERSION, $constraint);
            } catch (\UnexpectedValueException) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => "declares an unparseable SDK constraint '{$constraint}'",
                ];
                unset($byName[$name]);
                continue;
            }

            if (!$satisfied) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => "requires plugin SDK '{$constraint}', but the host provides " . Sdk::VERSION,
                ];
                unset($byName[$name]);
                continue;
            }

            $this->warnZeroMajorCaret($name, ZeroMajorCaret::warning($constraint, Sdk::VERSION, 'plugin SDK'));
        }

        // Core-version gate (WC-211). Mirrors the SDK gate above but evaluates
        // the declared constraint against the host CORE version rather than the
        // SDK version, so a plugin built for a newer (or specific) host core is
        // quarantined independently of the SDK gate.
        foreach ($byName as $name => $candidate) {
            $constraint = $candidate['coreConstraint'];
            if ($constraint === '') {
                continue;
            }

            try {
                $satisfied = Semver::satisfies(CoreVersion::VERSION, $constraint);
            } catch (\UnexpectedValueException) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => "declares an unparseable core constraint '{$constraint}'",
                ];
                unset($byName[$name]);
                continue;
            }

            if (!$satisfied) {
                $quarantined[] = [
                    'candidate' => $candidate,
                    'reason' => "requires core '{$constraint}', but the host provides " . CoreVersion::VERSION,
                ];
                unset($byName[$name]);
                continue;
            }

            // WHIT-587: loads today, refused by the next minor. Say so now,
            // while the plugin still works, not after the release breaks it.
            $this->warnZeroMajorCaret($name, ZeroMajorCaret::warning($constraint, CoreVersion::VERSION, 'core'));
        }

        // Dependency gate, iterated to a fixpoint so removal cascades.
        do {
            $removed = false;
            foreach ($byName as $name => $candidate) {
                foreach ($candidate['deps'] as $depName => $depConstraint) {
                    if (!isset($byName[$depName])) {
                        $quarantined[] = [
                            'candidate' => $candidate,
                            'reason' => "depends on plugin '{$depName}' ({$depConstraint}), which is missing or failed",
                        ];
                        unset($byName[$name]);
                        $removed = true;
                        break;
                    }

                    $depVersion = $byName[$depName]['plugin']->getVersion();
                    try {
                        $satisfied = Semver::satisfies($depVersion, $depConstraint);
                    } catch (\UnexpectedValueException) {
                        $quarantined[] = [
                            'candidate' => $candidate,
                            'reason' => "dependency on '{$depName}' is unevaluable (constraint '{$depConstraint}', found version '{$depVersion}')",
                        ];
                        unset($byName[$name]);
                        $removed = true;
                        break;
                    }

                    if (!$satisfied) {
                        $quarantined[] = [
                            'candidate' => $candidate,
                            'reason' => "requires plugin '{$depName}' {$depConstraint}, found {$depVersion}",
                        ];
                        unset($byName[$name]);
                        $removed = true;
                        break;
                    }
                }
            }
        } while ($removed);

        // Topological sort (Kahn), stable by discovery order, tracked by the
        // byName KEYS so unstable getName() implementations cannot desync it.
        $inDegree = [];
        $dependents = [];
        foreach ($byName as $name => $candidate) {
            $inDegree[$name] = 0;
        }
        foreach ($byName as $name => $candidate) {
            foreach (array_keys($candidate['deps']) as $depName) {
                $inDegree[$name]++;
                $dependents[$depName][] = $name;
            }
        }

        $queue = [];
        foreach ($inDegree as $name => $degree) {
            if ($degree === 0) {
                $queue[] = $name;
            }
        }

        $ordered = [];
        $orderedKeys = [];
        while ($queue !== []) {
            $name = array_shift($queue);
            $ordered[] = $byName[$name];
            $orderedKeys[$name] = true;
            foreach ($dependents[$name] ?? [] as $dependent) {
                if (isset($inDegree[$dependent]) && --$inDegree[$dependent] === 0) {
                    $queue[] = $dependent;
                }
            }
        }

        // Anything not ordered sits on a dependency cycle.
        if (count($ordered) < count($byName)) {
            foreach ($byName as $name => $candidate) {
                if (!isset($orderedKeys[$name])) {
                    $quarantined[] = [
                        'candidate' => $candidate,
                        'reason' => "is part of a plugin dependency cycle and cannot be ordered",
                    ];
                }
            }
        }

        return [$ordered, $quarantined];
    }

    /**
     * The plugin's declared SDK constraint, or '' when undeclared.
     *
     * Deliberately does NOT catch: a throwing declaration is handled
     * fail-closed by the caller (quarantine with the exception named).
     */
    private function sdkConstraintOf(PluginInterface $plugin): string
    {
        if (!$plugin instanceof PluginRequirementsInterface) {
            return '';
        }

        return $plugin->getSdkConstraint();
    }

    /**
     * The plugin's declared host CORE-version constraint, or '' when undeclared.
     *
     * Deliberately does NOT catch: a throwing declaration is handled
     * fail-closed by the caller (quarantine with the exception named).
     */
    private function coreConstraintOf(PluginInterface $plugin): string
    {
        if (!$plugin instanceof PluginRequirementsInterface) {
            return '';
        }

        return $plugin->getCoreConstraint();
    }

    /**
     * The plugin's declared inter-plugin dependencies, or [] when undeclared.
     *
     * Deliberately does NOT catch: a throwing declaration is handled
     * fail-closed by the caller (quarantine with the exception named).
     *
     * @return array<string, string>
     */
    private function dependenciesOf(PluginInterface $plugin): array
    {
        if (!$plugin instanceof PluginRequirementsInterface) {
            return [];
        }

        $valid = [];
        foreach ($plugin->getPluginDependencies() as $name => $constraint) {
            if (is_string($name) && is_string($constraint)) { // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                $valid[$name] = $constraint;
            }
        }

        return $valid;
    }

    /**
     * Quarantine a gated plugin: Failed lifecycle with an admin-visible
     * reason, no capabilities registered.
     *
     * @param array{fqcn: string, plugin: PluginInterface, namespacePrefix: string} $candidate
     * @param string $reason Why the plugin was refused.
     */
    private function quarantinePlugin(array $candidate, string $reason): void
    {
        $name = $candidate['plugin']->getName();
        $message = "Plugin {$name} quarantined: {$reason}";
        if ($this->logger !== null) {
            $this->logger->warning($message);
        } else {
            error_log($message);
        }

        $lifecycle = new PluginLifecycle($candidate['fqcn'], $name);
        $lifecycle->markLoaded();
        $lifecycle->quarantine($reason);
        $this->lifecycles[$candidate['fqcn']] = $lifecycle;
    }

    /**
     * Log a {@see ZeroMajorCaret} warning for a plugin that passed its gate.
     *
     * A warning, not a quarantine: the plugin is compatible with this host and
     * keeps loading. Only the NEXT minor release will refuse it.
     */
    private function warnZeroMajorCaret(string $pluginName, ?string $warning): void
    {
        if ($warning === null) {
            return;
        }

        $message = "Plugin {$pluginName} {$warning}";
        if ($this->logger !== null) {
            $this->logger->warning($message);
        } else {
            \Whity\Core\Log\ScrubbedErrorLog::write($message);
        }
    }

    /**
     * Ensure the plugin class is defined and return its FQCN to instantiate.
     *
     * A plain loader (WC-212): it `require_once`s the file and tracks the
     * source content hash so it can tell first loads, unchanged content, and
     * changed-but-already-loaded apart. It ALWAYS returns the plugin's real,
     * plain FQCN (never a versioned one), so the namespace prefix flowing into
     * route/hook registration is always the plugin's real namespace.
     *
     * Once a PHP class is `require`d into a long-lived FrankenPHP worker it
     * cannot be safely redefined in-process. So when an already-loaded class's
     * source changed on disk this method does NOT try to re-execute it: it
     * records that a worker recycle is required (see
     * {@see consumePendingWorkerRecycle()}), invalidates the file's opcache
     * entry so a freshly-respawned worker recompiles the new source, and
     * returns the existing FQCN — the old class keeps serving for the rest of
     * THIS request, and the recycle brings in the new code.
     *
     * The changed-content path is gated to development (WC-160): outside
     * development a changed-on-disk plugin must NOT start executing without a
     * deploy/restart, and no worker recycle is signalled.
     *
     * @param string $fqcn Original fully qualified class name
     * @param string $filePath Plugin file path
     * @return string|null FQCN to instantiate, or null on failure
     */
    private function materializeClass(string $fqcn, string $filePath): ?string
    {
        $source = @file_get_contents($filePath);

        // If we cannot read the source, fall back to a plain require.
        if ($source === false) {
            if (!$this->requirePluginFile($filePath, $fqcn)) {
                return null;
            }
            return class_exists($fqcn) ? $fqcn : null;
        }

        $contentHash = substr(hash('xxh128', $source), 0, 12);
        $previousHash = $this->loadedContentHashes[$fqcn] ?? null;

        // First time this loader loads this class in the process: require the
        // file as-is. (discover() may already have required it, but no prior
        // version was loaded, so the original definition is correct.) A
        // brand-new class loads cleanly — no recycle needed.
        //
        // The guard matters here even though discovery already ran: enabling a
        // plugin that was discovered DISABLED (WC-220 M4) reaches this line with
        // a file NOTHING has required yet, so this is the one require of an
        // unexamined file outside discover() (#841).
        if ($previousHash === null) {
            if (!$this->requirePluginFile($filePath, $fqcn, $source)) {
                return null;
            }
            if (!class_exists($fqcn)) {
                return null;
            }
            $this->loadedContentHashes[$fqcn] = $contentHash;
            return $fqcn;
        }

        // Previously loaded with identical content: reuse the live class.
        if ($previousHash === $contentHash) {
            return $fqcn;
        }

        // The source of an ALREADY-LOADED class changed on disk. WC-160 gates
        // this to development: outside (or with an unset) APP_ENV a changed-on-
        // disk plugin must NOT start executing without a deploy/restart, so the
        // loaded definition keeps serving and no recycle is signalled. (This
        // gate does not cover brand-new files — first load above requires them
        // unconditionally — that runtime vector is closed by gating the
        // per-request reload() loop to development in public/index.php.)
        if (($_ENV['APP_ENV'] ?? 'production') !== 'development') {
            $gateMsg = "Plugin {$fqcn} changed on disk, but picking up modified plugin "
                . "code is development-only (WC-160); keeping the loaded version.";
            if ($this->logger !== null) {
                $this->logger->warning($gateMsg);
            } else {
                error_log($gateMsg);
            }
            return class_exists($fqcn) ? $fqcn : null;
        }

        // Development: the class is locked into this worker's memory and cannot
        // be redefined in-process (WC-212 — no eval, no versioned namespace).
        // Request a worker recycle so a freshly-respawned worker recompiles the
        // new source, and invalidate the file's opcache entry so that respawn
        // sees the new bytes. The old class keeps serving the rest of THIS
        // request. The content hash is recorded so a later reload before the
        // recycle does not re-signal for the same change.
        $this->pendingWorkerRecycle = true;
        $this->loadedContentHashes[$fqcn] = $contentHash;

        // opcache may be off (e.g. php:8.4-cli), so guard the call; the recycle
        // signal alone is enough to converge on the new code.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($filePath, true);
        }

        return class_exists($fqcn) ? $fqcn : null;
    }

    /**
     * Whether a reload detected a modified already-loaded plugin and therefore
     * the worker should recycle to pick up the fresh code (WC-212).
     *
     * Reads and clears the pending-recycle flag (set by
     * {@see materializeClass()} when an already-loaded class's source changed
     * on disk). The FrankenPHP worker loop calls this once per request — AFTER
     * the response is sent — and, when true, breaks the loop so FrankenPHP
     * respawns a fresh worker that recompiles the opcache-invalidated source.
     *
     * Check-and-clear semantics keep the flag per-request: a single recycle
     * request is consumed exactly once, never leaking into the next request the
     * worker (or its replacement) serves.
     *
     * @return bool True if a worker recycle is pending (and now cleared).
     */
    public function consumePendingWorkerRecycle(): bool
    {
        $pending = $this->pendingWorkerRecycle;
        $this->pendingWorkerRecycle = false;

        return $pending;
    }

    /**
     * Non-destructive peek at the pending-recycle flag for STATUS REPORTING only
     * (WC-212).
     *
     * Returns whether a worker recycle is pending WITHOUT clearing it, so the
     * admin reload endpoint can surface `worker_restart_required` while leaving
     * the flag intact for the worker loop. The loop's
     * {@see consumePendingWorkerRecycle()} remains the single authoritative
     * read-and-clear consumer: were a caller to consume the flag mid-request,
     * the loop's later consume would return false and the worker would never
     * recycle, serving the stale already-loaded class forever.
     *
     * @return bool True if a worker recycle is pending (flag left unchanged).
     */
    public function isWorkerRecyclePending(): bool
    {
        return $this->pendingWorkerRecycle;
    }

    /**
     * Register a plugin with the core capabilities
     *
     * @param PluginInterface $plugin The plugin instance to register
     * @param string $namespacePrefix The plugin namespace prefix
     * @param string $pluginKey Stable identity (original FQCN) for bookkeeping
     * @return void
     */
    private function registerPlugin(
        PluginInterface $plugin,
        string $namespacePrefix,
        string $pluginKey
    ): void {
        // Establish the plugin's lifecycle: discovered -> loaded. It becomes
        // active once its capabilities are registered below.
        $lifecycle = new PluginLifecycle($pluginKey, $plugin->getName());
        $lifecycle->markLoaded();
        $this->lifecycles[$pluginKey] = $lifecycle;

        $registered = $this->registerCapabilities($plugin, $namespacePrefix, $pluginKey);

        // What it declared it uses (SDK 1.151, #1693): in discovery order, so the
        // first plugin to declare a table owns it in every process.
        \Whity\Core\Plugin\PluginCapabilities::register($plugin, $this->logger);

        // Catalogue the permissions this plugin declares, so roles can be
        // granted them (WHIT-1352: a plugin that seeds no roles, like Whity Pay,
        // otherwise had no catalogue rows and no role could hold its
        // permissions). Runs on every boot, which is also the backfill for
        // installs already running. Before seeding, so the seeder's grants
        // find their rows.
        $this->roleSeeder?->catalogue($plugin);

        // Seed plugin-declared roles and permission grants into the database.
        // The seeder is optional (not wired in tests that lack a DB); errors
        // are swallowed internally so a seeding failure never prevents the
        // plugin from becoming active.
        if ($plugin instanceof PluginRolesInterface) {
            if ($this->roleSeeder !== null) {
                $tenantId = TenantContext::getTenantId() ?? PluginRoleSeeder::SYSTEM_TENANT_ID;
                $this->roleSeeder->seed($plugin, $tenantId);
            } else {
                // Silent no-op here is exactly what made #527 expensive to
                // debug: a plugin's declared roles never appear and nothing
                // says why. Surface it once, at activation.
                $this->logger?->warning(
                    "Plugin '{$plugin->getName()}' implements PluginRolesInterface but no "
                        . 'PluginRoleSeeder is wired into this PluginLoader — its declared '
                        . 'roles will NOT be seeded.',
                    ['event' => 'plugin.role_seeder.missing', 'plugin' => $plugin->getName()]
                );
            }
        }

        // Add the limits this plugin SELLS to the platform's catalogue, so they
        // appear in the tier editor beside storage and seats and are resolved by
        // the same three layers.
        //
        // NO SEEDER TO INJECT, unlike roles: the catalogue is process-level and
        // needs no database, so there is no configuration to forget and no
        // silent no-op of the #527 shape. A refused DECLARATION still says so —
        // see PluginEntitlementRegistrar.
        if ($plugin instanceof PluginEntitlementsInterface) {
            $added = (new PluginEntitlementRegistrar($this->logger))
                ->register($plugin, $plugin->getName());

            if ($added > 0) {
                $this->logger?->debug(
                    "Plugin '{$plugin->getName()}' declared {$added} sellable limit(s).",
                    ['event' => 'plugin.entitlements.registered', 'plugin' => $plugin->getName()]
                );
            }
        }

        // Store the plugin instance and its registration bookkeeping
        $this->plugins[] = $plugin;
        $this->registeredPlugins[$pluginKey] = [
            'plugin' => $plugin,
            'namespacePrefix' => $namespacePrefix,
            'hooks' => $registered['hooks'],
            'frontendFeatures' => $registered['frontendFeatures'],
            'droppedFrontendFeatures' => $registered['droppedFrontendFeatures'],
            'themeOverrideRoute' => $registered['themeOverrideRoute'],
            'homeCard' => $registered['homeCard'],
        ];

        // The plugin is now fully registered and ready to serve.
        $lifecycle->markActive();
    }

    /**
     * Record which of this plugin's own permissions it says a customer may hold
     * (#1872). A slug it does not own (claimed first by another plugin, or not
     * declared at all) is refused here; the rest is decided by
     * {@see \Whity\Core\Identity\CustomerGradePermissions}. Refusals are
     * logged and the rest stays, like a refused role grant.
     */
    private function registerCustomerPermissions(PluginInterface $plugin, string $pluginKey): void
    {
        // Every resource the plugin declares counts against other plugins'
        // vouches, so it is recorded even when the declaration below throws.
        // The registry holds the set registered above; asking the plugin again
        // could answer differently.
        $declared = [];
        try {
            $source = $this->permissionRegistry !== null
                ? $this->permissionRegistry->getBySource($plugin->getName())
                : $plugin->getPermissions();
            foreach ($source as $permission) {
                if (is_string($permission)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                    $declared[] = $permission;
                }
            }
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'customer permission declaration');
        }

        $namespace = \Whity\Sdk\PluginNamespace::slug($plugin->getName());
        $customer = [];
        $refused = [];
        try {
            if ($plugin instanceof \Whity\Sdk\PluginCustomerPermissionsInterface) {
                foreach ($plugin->getCustomerPermissions() as $slug) {
                    if (!is_string($slug)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                        continue;
                    }
                    if (($this->claimedPermissions[$slug] ?? null) !== $pluginKey) {
                        $refused[] = $slug;
                        continue;
                    }
                    $customer[] = $slug;
                }
            }
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'customer permission declaration');
            $customer = [];
            $refused = [];
        }

        $refused = [
            ...$refused,
            ...\Whity\Core\Identity\CustomerGradePermissions::declare($pluginKey, $namespace, $declared, $customer),
        ];
        foreach ($refused as $slug) {
            $this->logWarning(sprintf(
                'Plugin %s declares "%s" customer-grade, but a plugin may vouch only for permissions it '
                . 'declares under its own name (its slug or slug_*), never a core or administrative one; '
                . 'customers will not hold it',
                $pluginKey,
                $slug
            ));
        }
    }

    private function registerDocumentBlocks(PluginInterface&\Whity\Sdk\PluginDocumentBlocksInterface $plugin, string $pluginKey): void
    {
        $registry = $this->documentBlockRegistry;
        if ($registry === null) {
            return;
        }
        try {
            $declared = $plugin->getDocumentBlocks();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'document blocks');

            return;
        }
        $blocks = [];
        foreach ($declared as $block) {
            if (!$block instanceof \Whity\Sdk\Documents\DocumentBlock) { // @phpstan-ignore instanceof.alwaysTrue (plugin-supplied value; the SDK type is PHPDoc only)
                $this->logWarning("Plugin {$pluginKey} declares a document block that is not a DocumentBlock");
                continue;
            }
            if (isset($blocks[$block->name])) {
                $this->logWarning("Plugin {$pluginKey} declares document block '{$block->name}' twice; the second is dropped");
                continue;
            }
            $blocks[$block->name] = $block->definition;
        }
        $name = $plugin->getName();
        $registry->register($name, ['en' => $name, 'ar' => $name], $blocks);
    }

    /**
     * A plugin's document declarations (SDK 1.56, WHIT-742): record types
     * first, so its slots can name them.
     */
    private function registerDocuments(PluginInterface&PluginDocumentsInterface $plugin, string $pluginKey): void
    {
        $owner = $plugin->getName();
        $fields = $this->documentFieldRegistry;
        $slotRegistry = $this->templateSlotRegistry;
        try {
            $providers = $plugin->getDocumentFieldProviders();
            $declaredSlots = $plugin->getTemplateSlots();
            $background = $plugin->issuesInBackground();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'document declarations');

            return;
        }

        if ($fields !== null) {
            foreach ($providers as $provider) {
                if (!$provider instanceof \Whity\Sdk\Documents\DocumentFieldProvider) { // @phpstan-ignore instanceof.alwaysTrue (plugin-supplied value; the SDK type is PHPDoc only)
                    $this->logWarning("Plugin {$pluginKey} declares a document field provider that is not a DocumentFieldProvider");
                    continue;
                }
                $type = $provider->recordType();
                if (!str_starts_with($type, $owner . '.') || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}\.[a-z][a-z0-9_]{0,63}$/', $type) !== 1) {
                    $this->logWarning("Plugin {$pluginKey} declares document record type '{$type}', which must be {$owner}.<type>");
                    continue;
                }
                try {
                    $fields->addOwned($owner, new \Whity\Core\Document\Fields\PluginFieldProvider($provider));
                } catch (\LogicException $e) {
                    $this->logWarning("Plugin {$pluginKey} declares document record type '{$type}', which is taken: " . $e->getMessage());
                }
            }
        }

        if ($slotRegistry !== null) {
            $slots = [];
            foreach ($declaredSlots as $slot) {
                if (!$slot instanceof \Whity\Sdk\Documents\TemplateSlot) { // @phpstan-ignore instanceof.alwaysTrue (plugin-supplied value; the SDK type is PHPDoc only)
                    $this->logWarning("Plugin {$pluginKey} declares a template slot that is not a TemplateSlot");
                    continue;
                }
                if ($fields !== null && !$fields->has($slot->recordType)) {
                    $this->logWarning("Plugin {$pluginKey} declares template slot '{$slot->name}' for record type '{$slot->recordType}', which nothing serves");
                    continue;
                }
                $slots[] = new \Whity\Core\Document\Slots\TemplateSlot(
                    key: $owner . '.' . $slot->name,
                    plugin: $owner,
                    label: $slot->label,
                    recordType: $slot->recordType,
                    kinds: $slot->kinds,
                    numbering: $slot->numbering,
                );
            }
            $slotRegistry->register($owner, $slots);
            $slotRegistry->declareBackground($owner, $background);
        }
    }

    /**
     * Register a plugin's routes, permissions, and hooks with the core services.
     *
     * Shared by initial registration and by re-enable, so a plugin that was
     * administratively disabled (its routes/hooks removed) can be brought back
     * online without re-reading or re-instantiating it from disk. Returns the
     * hook subscriptions actually registered (so the caller can record them
     * for later unsubscription) and the validated frontend feature descriptors
     * (WC-169).
     *
     * @param PluginInterface $plugin The plugin instance to register.
     * @param string $namespacePrefix The plugin namespace prefix.
     * @param string $pluginKey Stable identity (original FQCN) for bookkeeping.
     * @return array{hooks: array<array{event: string, callback: callable}>, frontendFeatures: list<array<string, mixed>>, droppedFrontendFeatures: list<array{plugin: string, featureId: string|null, reason: string}>, themeOverrideRoute: array{plugin: string, path: string, requiredPermission: ?string, handler: callable}|null, homeCard: array<string, mixed>|null}
     */
    private function registerCapabilities(
        PluginInterface $plugin,
        string $namespacePrefix,
        string $pluginKey
    ): array {
        // WHIT-1030: the name a plugin's own services are bound to, fixed here
        // rather than read from the plugin each time it asks.
        \Whity\Core\Plugin\PluginIdentity::bind($plugin, $plugin->getName());

        // Snapshot the declared routes ONCE so registration and the frontend
        // descriptor validation below judge the same declaration set.
        $routes = $plugin->getRoutes();

        // GET routes the router ACTUALLY accepted for this plugin, mapped to
        // their requiredPermission. Frontend descriptor ownership (rule c) is
        // judged against this — what registered, not what was declared — so a
        // route refused for colliding with core can never back a screen.
        $registeredGetRoutes = [];
        // EVERY write route the router ACTUALLY accepted (POST/PUT/PATCH/DELETE),
        // keyed "METHOD /normalized/path" — each `{param}` collapsed to `{}` by
        // {@see normalizeRouteKey()} — and mapped to its requiredPermission.
        // This is the ownership basis for an 'action' frontend screen, for an
        // `inbox` action's endpoint, for an `accessGate`'s write `check`, and for
        // a `form`/`actionButton` endpoint, exactly as $registeredGetRoutes backs
        // a 'crud' screen and every read-side block prop.
        //
        // ONE MAP, and it used to be two. There was a raw-keyed POST/PUT map for
        // the 'action' screen and the interactive block endpoints, and a
        // normalized POST/PUT/PATCH/DELETE map for inbox actions and access
        // gates — two answers to "is this a write route this plugin owns?", and
        // the interactive block endpoints were reading the wrong one. Every prop
        // a record page uses to READ compared with parameters normalized; the two
        // props that WRITE compared literally, against a map that had never heard
        // of PATCH. So the pattern the SDK documents — a form submitting to
        // `/api/x/things/{record}` — matched nothing and dropped the entire
        // feature at load, fail-closed and silently, and a described record page
        // could display a record, gate an editor on the caller's write
        // permission, and never save.
        //
        // A parameter's NAME is not part of a route: the renderer substitutes a
        // concrete value there and the dispatcher matches the route's own
        // compiled pattern, so a declared `{record}` and a registered `{id}` — or
        // `{id:\d+}`, whose inline constraint (WC-160) no declaration can
        // restate — name the same segment. Normalizing is what the read side has
        // always done, for that reason.
        //
        // The gate is NOT widened. The path SHAPE must still be one this plugin
        // actually registered, the METHOD must still be one it registered a
        // handler for, and the permission pin below still compares the route's
        // requiredPermission with the block's. Merging the two maps removes a
        // duplicated fact rather than adding a permission.
        $registeredWriteRoutes = [];
        // Paths declared `'customer' => true` (SDK 1.174), as the plugin wrote them.
        /** @var array<string, true> $customerRoutePaths */
        $customerRoutePaths = [];
        // GET path => the SAME wrapped handler passed to Router::register(),
        // so a theme-override route (WC-242) can be invoked in-process
        // without a second HTTP round-trip; keyed identically to
        // $registeredGetRoutes so ownership and dispatch always agree.
        $registeredGetHandlers = [];

        // 1. Register routes with the router, each wrapped in an error boundary
        //    so a throwing handler cannot crash the host or other plugins.
        foreach ($routes as $route) {
            $method = $route['method'];
            $path = $route['path'];
            $handler = $route['handler'];
            $requiredRole = $route['requiredRole'] ?? null;

            // Route-level requiredPermission (SDK 1.2, WC-169): validated and
            // passed through to the router so RbacMiddleware enforces it. A
            // malformed declaration fails CLOSED — the route is NOT registered,
            // because registering it without the permission would silently
            // serve a route its author believed protected.
            $requiredPermission = $route['requiredPermission'] ?? null;
            if (
                $requiredPermission !== null
                && (!is_string($requiredPermission) || preg_match(self::ROUTE_PERMISSION_PATTERN, $requiredPermission) !== 1) // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
            ) {
                $this->logWarning(
                    "Plugin {$pluginKey} route {$method} {$path} declares an invalid requiredPermission; "
                    . 'the route was NOT registered (fail-closed).'
                );
                continue;
            }

            // A PUBLIC route (WHIT-671): one shape only, refused otherwise. The
            // key must be the boolean true; anything else that is not absent or
            // false is treated as a request to be public and judged as one, so a
            // typo can never quietly produce a public route OR a private one its
            // author believed public.
            // Read untyped: the SDK's documented route shape predates the key,
            // and a plugin's array is runtime data whatever its declared type.
            /** @var array<string, mixed> $declared */
            $declared = $route;
            $wantsPublic = array_key_exists('public', $declared) && $declared['public'] !== false;
            // A public FORM (WHIT-906): `'public' => 'form'`, the only other value.
            $wantsPublicForm = $wantsPublic && $declared['public'] === 'form';
            // A public READ (WHIT-704): `'public' => 'read'` on a keyed GET.
            $wantsPublicRead = $wantsPublic && $declared['public'] === 'read';
            // A WORKSPACE WEBHOOK (WHIT-1579): `'public' => 'webhook'` on a keyed POST.
            $wantsPublicWebhook = $wantsPublic && $declared['public'] === 'webhook';
            // A SIGN-IN EXCHANGE (WHIT-1810): `'public' => 'token'` on a POST under /auth/.
            $wantsPublicToken = $wantsPublic && $declared['public'] === 'token';
            // A SERVICE route (SDK 1.84, WHIT-1011): called server to server with
            // the trusted issuer's token for this scope, never by a person.
            $wantsService = array_key_exists('service', $declared);
            $serviceScope = $wantsService && is_string($declared['service']) ? $declared['service'] : null;
            if ($wantsService) {
                $refusal = \Whity\Core\Plugin\PluginServiceRoutes::refusal(
                    $declared['service'],
                    $requiredPermission,
                    $requiredRole,
                    $declared['public'] ?? null,
                );
                if ($refusal !== null) {
                    $this->logWarning(
                        "Plugin {$pluginKey} route {$method} {$path} asks to be a service route: {$refusal}; "
                        . 'the route was NOT registered (fail-closed).'
                    );
                    continue;
                }
            }

            // A CUSTOMER route (SDK 1.174, WHIT-1424): the only kind the
            // customer area's token opens. Refused, never quietly made
            // private or public, when the declaration is off.
            $wantsCustomer = array_key_exists('customer', $declared) && $declared['customer'] !== false;
            if ($wantsCustomer) {
                $refusal = \Whity\Core\Plugin\PluginCustomerRoutes::refusal($declared['customer'], $requiredPermission, $declared['public'] ?? null, $wantsService);
                if ($refusal !== null) {
                    $this->logWarning(
                        "Plugin {$pluginKey} route {$method} {$path} asks to be a customer route: {$refusal}; "
                        . 'the route was NOT registered (fail-closed).'
                    );
                    continue;
                }
            }

            if ($wantsPublic) {
                $refusal = match (true) {
                    $declared['public'] === true => \Whity\Core\Plugin\PluginPublicRoutes::refusal(
                        $plugin->getName(),
                        (string) $method,
                        (string) $path,
                        $requiredPermission,
                        $requiredRole,
                    ),
                    $wantsPublicForm => \Whity\Core\Plugin\PluginPublicRoutes::formRefusal(
                        $plugin->getName(),
                        (string) $method,
                        (string) $path,
                        $requiredPermission,
                        $requiredRole,
                    ),
                    $wantsPublicRead => \Whity\Core\Plugin\PluginPublicRoutes::readRefusal(
                        $plugin->getName(),
                        (string) $method,
                        (string) $path,
                        $requiredPermission,
                        $requiredRole,
                    ),
                    $wantsPublicWebhook => \Whity\Core\Plugin\PluginPublicRoutes::webhookRefusal(
                        $plugin->getName(),
                        (string) $method,
                        (string) $path,
                        $requiredPermission,
                        $requiredRole,
                    ),
                    $wantsPublicToken => \Whity\Core\Plugin\PluginPublicRoutes::tokenRefusal(
                        $plugin->getName(),
                        (string) $method,
                        (string) $path,
                        $requiredPermission,
                        $requiredRole,
                        $declared['rateLimit'] ?? null,
                    ),
                    default => "'public' must be the boolean true, 'form', 'read', 'webhook' or 'token'",
                };
                if ($refusal !== null) {
                    $this->logWarning(
                        "Plugin {$pluginKey} route {$method} {$path} asks to be public: {$refusal}; "
                        . 'the route was NOT registered (fail-closed).'
                    );
                    continue;
                }
            }

            if (is_callable($handler)) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                // The optional 'schema' key (WC-166) carries the route's typed
                // OpenAPI declaration through to the router/generator.
                $schema = isset($route['schema']) && is_array($route['schema']) ? $route['schema'] : null;

                $wrappedHandler = $this->wrapHandler($pluginKey, $handler, $wantsPublic, $wantsPublicForm, $wantsPublicRead, $wantsService, $wantsCustomer, $wantsPublicWebhook, $wantsPublicToken);
                $accepted = $this->router->register(
                    $method,
                    $path,
                    $wrappedHandler,
                    $requiredRole,
                    $namespacePrefix,
                    $requiredPermission,
                    $schema
                );

                // First registration wins (core routes register before plugins
                // since WC-169): a colliding plugin route is refused so it can
                // never shadow an existing handler. The refusal is logged and
                // the path is NOT recorded as plugin-owned, so a frontend
                // descriptor over it fails ownership validation below.
                if (!$accepted) {
                    $this->logWarning(
                        "Plugin {$pluginKey} route {$method} {$path} collides with an already-registered "
                        . 'route and was NOT registered (first registration wins).'
                    );
                    continue;
                }

                // A per-route limit (SDK 1.152, #1686), kept for the route the
                // router really resolves to this plugin's handler. A sign-in
                // exchange's is counted by its own gate instead (WHIT-1810).
                if (array_key_exists('rateLimit', $route) && !$wantsPublicToken) {
                    $limitRefusal = \Whity\Core\Plugin\PluginRouteLimits::refusal($route['rateLimit']);
                    $served = $this->router->versionedPath((string) $path);
                    $probe = (string) preg_replace('/\{[^}]+\}/', '1', $served);
                    $resolved = $limitRefusal === null
                        ? $this->router->match(new \Whity\Core\Request(strtoupper((string) $method), $probe, [], ''))
                        : null;
                    if ($limitRefusal === null && $resolved !== null && ($resolved['namespacePrefix'] ?? null) === $namespacePrefix) {
                        \Whity\Core\Plugin\PluginRouteLimits::add((string) $namespacePrefix, (string) $method, (string) $resolved['path'], (int) $route['rateLimit']);
                    } else {
                        $this->logWarning(
                            "Plugin {$pluginKey} route {$method} {$path}: "
                            . ($limitRefusal ?? 'its rateLimit could not be tied to the route')
                            . '; it is registered without a limit of its own.'
                        );
                    }
                }

                if ($serviceScope !== null) {
                    $served = $this->router->versionedPath((string) $path);
                    // A value every parameter pattern accepts, digits included.
                    $probe = (string) preg_replace('/\{[^}]+\}/', '1', $served);
                    $resolved = $this->router->match(new \Whity\Core\Request(strtoupper((string) $method), $probe, [], ''));
                    if ($resolved !== null && ($resolved['namespacePrefix'] ?? null) === $namespacePrefix) {
                        \Whity\Core\Plugin\PluginServiceRoutes::add($namespacePrefix, (string) $method, (string) $resolved['path'], $serviceScope);
                    } else {
                        $this->logWarning(
                            "Plugin {$pluginKey} service route {$method} {$path} could not be resolved to itself; "
                            . 'it stays registered but no token can open it.'
                        );
                    }
                }

                if ($wantsCustomer && is_string($requiredPermission)) {
                    $served = $this->router->versionedPath((string) $path);
                    $probe = (string) preg_replace('/\{[^}]+\}/', '1', $served);
                    $resolved = $this->router->match(new \Whity\Core\Request(strtoupper((string) $method), $probe, [], ''));
                    if ($resolved !== null && ($resolved['namespacePrefix'] ?? null) === $namespacePrefix) {
                        \Whity\Core\Plugin\PluginCustomerRoutes::add((string) $namespacePrefix, (string) $method, (string) $resolved['path'], (string) $path, $requiredPermission);
                        $customerRoutePaths[(string) $path] = true;
                    } else {
                        $this->logWarning(
                            "Plugin {$pluginKey} customer route {$method} {$path} could not be resolved to itself; "
                            . 'it stays registered but the customer area cannot open it.'
                        );
                    }
                }

                if ($wantsPublic) {
                    // The SERVED path, exactly: the middleware sees /api/v1/...
                    // Public only if THIS route is what the router resolves for
                    // it: a core pattern route registered earlier (first match
                    // wins) could otherwise capture the literal path.
                    $served = $this->router->versionedPath((string) $path);
                    // A form's path has a parameter, so it is probed with a real value.
                    $probe = str_replace('{key}', str_repeat('0', 64), $served);
                    $probeMethod = $wantsPublicRead ? 'GET' : 'POST';
                    $resolved = $this->router->match(new \Whity\Core\Request($probeMethod, $probe, [], ''));
                    if ($resolved !== null && ($resolved['namespacePrefix'] ?? null) === $namespacePrefix) {
                        if ($wantsPublicForm || $wantsPublicRead || $wantsPublicWebhook) {
                            $recorded = match (true) {
                                $wantsPublicRead => \Whity\Core\Plugin\PluginPublicRoutes::addRead($namespacePrefix, $plugin->getName(), (string) $resolved['path'], (string) $path),
                                $wantsPublicWebhook => \Whity\Core\Plugin\PluginPublicRoutes::addWebhook($namespacePrefix, $plugin->getName(), (string) $resolved['path'], (string) $path),
                                default => \Whity\Core\Plugin\PluginPublicRoutes::addForm($namespacePrefix, $plugin->getName(), (string) $resolved['path'], (string) $path),
                            };
                            if (!$recorded) {
                                // Registered, but never public: the wrapper refuses it
                                // without the gate's result, which it can't get.
                                $this->logWarning(
                                    "Plugin {$pluginKey} route {$probeMethod} {$path} shares its name with another of "
                                    . "this plugin's keyed routes; it was registered PRIVATE."
                                );
                            }
                        } elseif ($wantsPublicToken) {
                            \Whity\Core\Plugin\PluginPublicRoutes::addToken($namespacePrefix, self::installedName($pluginKey), $plugin->getName(), (string) $resolved['path'], (int) ($declared['rateLimit'] ?? 1));
                        } else {
                            \Whity\Core\Plugin\PluginPublicRoutes::add($namespacePrefix, 'POST', $served);
                        }
                    } else {
                        $this->logWarning(
                            "Plugin {$pluginKey} route {$probeMethod} {$path} asks to be public, but another route answers "
                            . 'that path; it was registered PRIVATE.'
                        );
                    }
                }

                $upperMethod = strtoupper((string) $method);
                if ($upperMethod === 'GET') {
                    $registeredGetRoutes[$path] = $requiredPermission;
                    $registeredGetHandlers[$path] = $wrappedHandler;
                }

                if (in_array($upperMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                    // The permission is the VALUE, not a second map: every
                    // consumer that needs the pin reads it here, and every
                    // consumer that only needs ownership uses array_key_exists.
                    $registeredWriteRoutes[self::normalizeRouteKey($upperMethod, $path)] = $requiredPermission;
                }
            }
        }

        // 2. Register permissions with the permission registry. Permissions are
        //    validated against the `resource:action` pattern; a plugin declaring a
        //    malformed permission is rejected with a logged warning rather than
        //    crashing the host (per-plugin error boundary, same as routes/hooks).
        if ($this->permissionRegistry !== null) {
            try {
                $this->permissionRegistry->register($plugin->getName(), $plugin->getPermissions());
            } catch (InvalidPermissionException $e) {
                $warningMsg = "Plugin {$pluginKey} declares an invalid permission: " . $e->getMessage();
                if ($this->logger !== null) {
                    $this->logger->warning($warningMsg);
                } else {
                    error_log($warningMsg);
                }
            }
        }

        // 2a. Register declared RESOURCE TYPES (WC-712 §2). Optional interface:
        //     a plugin that does not need per-record authority implements
        //     nothing and is skipped, so this is additive for every existing
        //     plugin. The source is $plugin->getName() — supplied here, never
        //     taken from the plugin's own return value — so a plugin cannot
        //     choose its own namespace, and therefore cannot collide with
        //     another plugin or shadow a core type.
        //
        //     Same per-plugin error boundary as permissions: a malformed slug is
        //     a logged warning, not a dead host.
        if ($this->resourceTypeRegistry !== null && $plugin instanceof PluginResourceTypesInterface) {
            try {
                $this->resourceTypeRegistry->register($plugin->getName(), $plugin->getResourceTypes());
            } catch (InvalidResourceTypeException $e) {
                $warningMsg = "Plugin {$pluginKey} declares an invalid resource type: " . $e->getMessage();
                if ($this->logger !== null) {
                    $this->logger->warning($warningMsg);
                } else {
                    error_log($warningMsg);
                }
            }
        }

        // 2a-pre. Register declared OU TYPES (#822). Same shape as (2a): an
        //     OPTIONAL interface, so a plugin that contributes no vocabulary
        //     implements nothing and is skipped, and the source is
        //     $plugin->getName() — supplied here, never taken from the plugin's
        //     own return value — so a key is namespaced under its real owner.
        //     That is what stops two plugins colliding on `clinic`, and what
        //     stops any plugin minting a BARE key and squatting on a name a
        //     tenant's own vocabulary might want.
        //
        //     Registering a type does NOT write it into any tenant: the
        //     vocabulary is tenant data (`ou_types`), and an administrator
        //     adopts a declared key explicitly. This only makes the key
        //     ADOPTABLE, and supplies the label/rank a tenant starts from.
        //
        //     Same per-plugin error boundary as permissions: a malformed
        //     declaration is a logged warning, not a dead host.
        //     Two boundaries, because two different things can go wrong: a
        //     malformed DECLARATION is a logged warning (the plugin keeps
        //     serving, it simply contributes no types), while a getOuTypes()
        //     that THROWS is plugin code misbehaving and goes through the
        //     lifecycle error boundary that can eventually fail the plugin.
        if ($this->ouTypeRegistry !== null && $plugin instanceof PluginOuTypesInterface) {
            try {
                $this->ouTypeRegistry->register($plugin->getName(), $plugin->getOuTypes());
            } catch (InvalidOuTypeException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid OU type: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getOuTypes');
            }
        }

        // 2a-pre-ter. Register declared TIME-WINDOW TYPES (#1070). The same shape
        //     as (2a-pre) and for the same reasons: an OPTIONAL interface, so a
        //     plugin bringing no period vocabulary implements nothing and is
        //     skipped, and the source is $plugin->getName() — supplied here,
        //     never taken from the plugin's own return value — so a key is
        //     namespaced under its real owner and no plugin can mint a BARE key
        //     that shadows a tenant's own vocabulary.
        //
        //     A declaration makes a key ADOPTABLE and supplies the label and the
        //     nesting a tenant starts from. It creates no period and writes into
        //     no tenant: force-seeding one deployment's period vocabulary into
        //     another's picker would be a cross-tenant write driven by an
        //     install-wide plugin.
        //
        //     Two boundaries, because two different things can go wrong: a
        //     malformed DECLARATION is a logged warning (the plugin keeps
        //     serving, it simply contributes no types), while a getWindowTypes()
        //     that THROWS is plugin code misbehaving and goes through the
        //     lifecycle error boundary that can eventually fail the plugin.
        if ($this->windowTypeRegistry !== null && $plugin instanceof PluginWindowTypesInterface) {
            try {
                $this->windowTypeRegistry->register($plugin->getName(), $plugin->getWindowTypes());
            } catch (InvalidWindowTypeException $e) {
                $this->logWarning(
                    "Plugin {$pluginKey} declares an invalid time-window type: " . $e->getMessage()
                );
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getWindowTypes');
            }
        }

        // 2a-pre-bis. Register declared DOCUMENT ROUTING RULES (#947 item 3).
        //     Same shape as (2a) and (2a-pre): an OPTIONAL interface, so a plugin
        //     contributing no rule kinds implements nothing and is skipped, and
        //     the source is $plugin->getName() — supplied here, never taken from
        //     the plugin's own return value — so a kind is namespaced under its
        //     real owner.
        //
        //     That is what stops two plugins colliding on `committee`, and what
        //     stops any plugin minting a BARE kind and shadowing core's `role` or
        //     `role_below_actor`. A route step already stored naming `role`
        //     therefore cannot be re-pointed by installing a plugin, which
        //     matters more here than in most catalogues: the step decides WHO
        //     RECEIVES a document, so a shadowed kind would silently redirect a
        //     circulation.
        //
        //     Registering a rule does NOT create any route, step or recipient. It
        //     makes the kind nameable by whoever composes a route and supplies the
        //     resolver the engine calls when a step naming it is reached.
        //
        //     Two boundaries, because two different things can go wrong: a
        //     malformed DECLARATION is a logged warning (the plugin keeps serving,
        //     it simply contributes no rules), while a getRoutingRules() that
        //     THROWS is plugin code misbehaving and goes through the lifecycle
        //     error boundary that can eventually fail the plugin.
        if ($this->routingRuleRegistry !== null && $plugin instanceof PluginRoutingRulesInterface) {
            try {
                $this->routingRuleRegistry->register($plugin->getName(), $plugin->getRoutingRules());
            } catch (InvalidRoutingRuleException $e) {
                $this->logWarning(
                    "Plugin {$pluginKey} declares an invalid routing rule: " . $e->getMessage()
                );
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getRoutingRules');
            }
        }

        // 2a-bis. Register declared STATUS-PAGE PROBES (WC-status-probes). Same
        //     shape as (2a): an OPTIONAL interface, so a plugin with no
        //     dependency worth watching implements nothing and is skipped; the
        //     source is $plugin->getName(), supplied here rather than taken
        //     from the plugin, so a probe is namespaced under its real owner
        //     and can neither collide with another plugin's nor shadow one of
        //     core's four.
        //
        //     Two boundaries, because two different things can go wrong: a
        //     malformed DECLARATION is a logged warning (the plugin keeps
        //     serving, it simply contributes no probe), while a getHealthProbes()
        //     that THROWS is plugin code misbehaving and goes through the
        //     lifecycle error boundary that can eventually fail the plugin.
        if ($this->healthProbeRegistry !== null && $plugin instanceof PluginHealthProbesInterface) {
            try {
                $this->healthProbeRegistry->register($plugin->getName(), $plugin->getHealthProbes());
            } catch (InvalidHealthProbeException $e) {
                $this->logWarning(
                    "Plugin {$pluginKey} declares an invalid health probe: " . $e->getMessage()
                );
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getHealthProbes');
            }
        }

        // 2a-ter-bis. Accept a plugin's BOOKING PAYMENT STEP and CALENDAR BUSY
        //     TIMES (SDK 1.98, ADR 0017). One payment step per deployment: a
        //     second is refused and logged by the registry. Busy sources are
        //     wrapped so a slow or failing plugin never stops bookings.
        if ($this->calendarPlugins !== null && $plugin instanceof PluginBookingPaymentInterface) {
            try {
                if (!$this->calendarPlugins->offerPaymentStep($plugin->getName(), $plugin->getBookingPaymentStep())) {
                    $this->logWarning("Plugin {$pluginKey} offers a booking payment step, but another plugin already provides one; it was not used.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getBookingPaymentStep');
            }
        }
        if ($this->calendarPlugins !== null && $plugin instanceof PluginCalendarBusyInterface) {
            $this->calendarPlugins->addBusyPlugin($plugin->getName(), $plugin);
        }
        // WHIT-2114: a plugin that answers before its own settings change, kept
        // under its own name so it is asked about its own keys only.
        if ($this->settingsGuards !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginSettingsGuardInterface) {
            $this->settingsGuards->add($plugin->getName(), $plugin);
        }
        // 2a-ter-ter. Accept a plugin's PAYMENT GATEWAYS (SDK 1.193, WHIT-1518).
        //     A key someone else has is refused: payments are kept under it.
        $gateways = $this->paymentGateways;
        if ($gateways !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginPaymentGatewaysInterface) {
            try {
                foreach ($plugin->getPaymentGateways() as $gateway) {
                    $refused = $gateways->offer($plugin->getName(), $gateway);
                    if ($refused !== null) {
                        $this->logWarning("Plugin {$pluginKey} offers a payment gateway that was not used: {$refused}.");
                    }
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getPaymentGateways');
            }
        }

        // 2a-ter-quater. Accept a plugin's CONNECTORS to outside products (SDK
        //     1.214, WHIT-1583). A key another plugin has is refused: connections
        //     are kept under it.
        $connectors = $this->connectors;
        if ($connectors !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginConnectorsInterface) {
            try {
                foreach ($plugin->getConnectors() as $connector) {
                    $refused = $connectors->offer($plugin->getName(), $connector);
                    if ($refused !== null) {
                        $this->logWarning("Plugin {$pluginKey} offers a connector that was not used: {$refused}.");
                    }
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getConnectors');
            }
        }

        // 2a-quater. Accept a plugin BILLING PORTAL (SDK 1.77, WHIT-1010). One
        //     per deployment: the slot refuses a second and says so, because two
        //     plugins both taking a deployment's subscription money would make
        //     "which provider holds this customer" a question with two answers.
        if ($this->billingPortals !== null && $plugin instanceof PluginBillingPortalInterface) {
            try {
                if (!$this->billingPortals->offer($plugin->getName(), $plugin->getBillingPortal())) {
                    $this->logWarning(
                        "Plugin {$pluginKey} offers a billing portal, but "
                        . ($this->billingPortals->ownerName() ?? 'another plugin')
                        . ' already provides one; it was not used.'
                    );
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getBillingPortal');
            }
        }

        // 2a-quater-bis. Accept a plugin's INBOX SOURCES and MESSAGE CHANNELS
        //     (SDK 1.97, #881, ADR 0016). Both registries namespace by the
        //     plugin's own name. A malformed declaration is the plugin's mistake
        //     and is logged; a getter that throws goes through the lifecycle
        //     error boundary like every other contribution point.
        if ($this->inboxSources !== null && $plugin instanceof PluginInboxSourcesInterface) {
            try {
                $this->inboxSources->register($plugin->getName(), $plugin->getInboxSources());
            } catch (\Whity\Core\Inbox\InvalidInboxSourceException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid inbox source: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getInboxSources');
            }
        }
        if ($this->chatLists !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginChatListsInterface) {
            try {
                $this->chatLists->register($plugin->getName(), $plugin->getChatLists());
            } catch (\InvalidArgumentException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid chat list: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getChatLists');
            }
            // Its own words for them (SDK 1.247). Without good ones, Whity's show.
            try {
                $this->chatLists?->label($plugin->getName(), $plugin instanceof \Whity\Sdk\Contribute\PluginChatListLabelsInterface ? $plugin->getChatListLabels() : []);
            } catch (\InvalidArgumentException $e) {
                $this->logWarning("Plugin {$pluginKey} declares invalid chat list labels: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getChatListLabels');
            }
        }
        if ($this->messageChannels !== null && $plugin instanceof PluginMessageChannelsInterface) {
            try {
                $this->messageChannels->register($plugin->getName(), $plugin->getMessageChannels());
            } catch (\InvalidArgumentException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid message channel: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getMessageChannels');
            }
        }

        // 2a-quater-ter. Accept a plugin's LOYALTY CARD ISSUERS (SDK 1.201, WHIT-1525).
        if ($this->walletIssuers !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginWalletPassIssuersInterface) {
            try {
                $walletIssuers = $this->walletIssuers;
                foreach ($plugin->getWalletPassIssuers() as $issuer) {
                    $refused = $walletIssuers->offer($plugin->getName(), $issuer);
                    if ($refused !== null) {
                        $this->logWarning("Plugin {$pluginKey} offers a wallet card issuer that was not used: {$refused}.");
                    }
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getWalletPassIssuers');
            }
        }

        // 2a-quater-quater. Accept a plugin's DATA FEED DATASETS (SDK 1.202,
        //     WHIT-1554): each an OData entity set under the plugin's namespace,
        //     read only in a workspace where the plugin is on. A bad one is left
        //     out with a logged reason; the plugin keeps loading.
        $feedSlug = \Whity\Sdk\PluginNamespace::slug($plugin->getName());
        if ($this->feedDatasets !== null && $feedSlug !== null && $plugin instanceof \Whity\Sdk\Contribute\FeedDatasets) {
            try {
                $coreNames = array_flip(\Whity\Core\RBAC\CorePermissions::all());
                $refusedDatasets = $this->feedDatasets->registerPlugin(
                    $feedSlug,
                    $plugin->getFeedDatasets(),
                    array_values(array_map('strval', $plugin->getPermissions())),
                    static fn (string $permission): bool => isset($coreNames[$permission]),
                    fn (int $tenantId): bool => !isset($this->administrativelyDisabled[$pluginKey])
                        && ($this->lifecycles[$pluginKey] ?? null)?->isActive() === true
                        && !$this->isOffForWorkspace($pluginKey, $tenantId),
                );
                foreach ($refusedDatasets as $refusedDataset) {
                    $this->logWarning("Plugin {$pluginKey} offers a data feed dataset that was left out: {$refusedDataset}.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getFeedDatasets');
            }
        }

        // 2a-quater-quinquies. Accept a plugin's METRICS for KPIs (SDK 1.221,
        //     WHIT-1511), each under the plugin's namespace and offered only
        //     where the plugin is on. A bad one is left out with a logged reason.
        if ($this->metrics !== null && $feedSlug !== null && $plugin instanceof \Whity\Sdk\Contribute\WorkspaceMetrics) {
            try {
                $coreNames = array_flip(\Whity\Core\RBAC\CorePermissions::all());
                $refusedMetrics = $this->metrics->registerPlugin(
                    $feedSlug,
                    $plugin->getWorkspaceMetrics(),
                    array_values(array_map('strval', $plugin->getPermissions())),
                    static fn (string $permission): bool => isset($coreNames[$permission]),
                    fn (int $tenantId): bool => !isset($this->administrativelyDisabled[$pluginKey])
                        && ($this->lifecycles[$pluginKey] ?? null)?->isActive() === true
                        && !$this->isOffForWorkspace($pluginKey, $tenantId),
                );
                foreach ($refusedMetrics as $refusedMetric) {
                    $this->logWarning("Plugin {$pluginKey} offers a metric that was left out: {$refusedMetric}.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getWorkspaceMetrics');
            }
        }

        // 2a-quater-sexies. Accept a plugin's LIVE-UPDATES TOPICS (SDK 1.223,
        //     #2862), each gated on a permission of the plugin's or core's and
        //     heard only where the plugin is on. A bad one is left out with a
        //     logged reason.
        if ($this->liveTopics !== null && $feedSlug !== null && $plugin instanceof \Whity\Sdk\Contribute\PluginLiveTopicsInterface) {
            try {
                $coreNames = array_flip(\Whity\Core\RBAC\CorePermissions::all());
                $refusedTopics = $this->liveTopics->registerPlugin(
                    $feedSlug,
                    $plugin->getLiveTopics(),
                    array_values(array_map('strval', $plugin->getPermissions())),
                    static fn (string $permission): bool => isset($coreNames[$permission]),
                    fn (int $tenantId): bool => !isset($this->administrativelyDisabled[$pluginKey])
                        && ($this->lifecycles[$pluginKey] ?? null)?->isActive() === true
                        && !$this->isOffForWorkspace($pluginKey, $tenantId),
                );
                foreach ($refusedTopics as $refusedTopic) {
                    $this->logWarning("Plugin {$pluginKey} declares a live topic that was left out: {$refusedTopic}.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getLiveTopics');
            }
        }

        // 2a-quinquies. Accept a plugin's STORE-LICENCE SELLER (SDK 1.86,
        //     WHIT-1013). One per deployment, stamped with the plugin's own
        //     name: the store must reach exactly one seller and know which, so
        //     a second offer is refused rather than allowed to answer for it.
        if ($this->licenceSales !== null && $plugin instanceof PluginLicenceSalesInterface) {
            try {
                if (!$this->licenceSales->offer($plugin->getName(), $plugin->getLicenceSales())) {
                    $this->logWarning(
                        "Plugin {$pluginKey} offers to sell store licences, but "
                        . ($this->licenceSales->providerName() ?? 'another plugin')
                        . ' already does; it was not used.'
                    );
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getLicenceSales');
            }
        }

        // 2a-ter. Register declared TABLE OWNERSHIP (WC-723 Piece 1). The whole
        //     point of routing this through the loader is that the plugin says
        //     WHICH tables it claims and the host stamps WHO claimed them, from
        //     $plugin->getName(). A plugin may name any table; it cannot name
        //     itself something else, and a table core or an earlier plugin
        //     already owns is refused outright — with the ENTIRE declaration,
        //     so ownership never depends on how far the loop got.
        //
        //     Optional interface, same per-plugin error boundary as permissions:
        //     a bad declaration is a logged warning, never a dead host.
        if ($this->tableOwnershipRegistry !== null && $plugin instanceof PluginTablesInterface) {
            try {
                $this->tableOwnershipRegistry->register($plugin->getName(), $plugin->getOwnedTables());
            } catch (TableOwnershipException $e) {
                $this->logWarning("Plugin {$pluginKey} declares invalid table ownership: " . $e->getMessage());
            }
        }

        // 2a-quater. Register declared DATA TYPES (WC-723 Piece 2, `registerDataType`).
        //     Ordered AFTER table ownership deliberately: every table a data type
        //     names — its own and every referencing table in blocks_delete — must
        //     already be owned by THIS plugin, and that check is only meaningful
        //     once the claim above has been stamped (or refused).
        //
        //     Registration is per type, so one malformed declaration does not
        //     discard the plugin's other types; the first failure is logged
        //     against the plugin.
        if ($this->dataTypeRegistry !== null && $plugin instanceof PluginDataTypesInterface) {
            try {
                $this->dataTypeRegistry->register($plugin->getName(), $plugin->getDataTypes());
            } catch (InvalidDataTypeException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid data type: " . $e->getMessage());
            }
        }

        // 2a-sexies. DOCUMENTS (SDK 1.56, WHIT-742): the plugin's record types
        //     as merge fields, then its template slots. Same shape as the
        //     declarations above: optional, owned under $plugin->getName(), and
        //     a bad one is dropped with a logged reason while the plugin keeps
        //     loading. A record type must be `<plugin name>.<type>`, so a plugin
        //     can't take over core's or another plugin's; a slot must name a
        //     record type the host serves once the plugin's own are in.
        if ($plugin instanceof PluginDocumentsInterface) {
            $this->registerDocuments($plugin, $pluginKey);
        }

        // 2a-sexies-bis. Document blocks (SDK 1.103, editor M7): declarations
        //     Whity's renderer draws. A DocumentBlock can't be built invalid, so
        //     only a non-DocumentBlock or a name used twice is dropped, with a
        //     logged reason, while the plugin keeps loading.
        if ($plugin instanceof \Whity\Sdk\PluginDocumentBlocksInterface) {
            $this->registerDocumentBlocks($plugin, $pluginKey);
        }

        // 2a-quater-bis. Agent presets (SDK 1.61, WHIT-818). Same shape: optional,
        //     and a bad one is dropped with a logged reason while the plugin keeps
        //     loading. A preset may start a read at Allowed but never a write.
        if ($plugin instanceof PluginAgentPresetsInterface && $this->agentPresetRegistry !== null && $this->permissionRegistry !== null) {
            try {
                foreach ($this->agentPresetRegistry->registerPlugin($pluginKey, $plugin->getAgentPresets(), $this->permissionRegistry->exists(...)) as $reason) {
                    $this->logWarning("[Plugin:{$pluginKey}] getAgentPresets(): {$reason}.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getAgentPresets');
            }
        }

        // 2a-quater-ter. Plugin agents (SDK 1.64, WHIT-893). Same shape: optional,
        //     and a bad declaration is dropped with a logged reason while the
        //     plugin keeps loading. They join the plugin's presets, so a workspace
        //     starts an agent from one as a copy. Scope is the plugin's own root:
        //     another plugin's or core's agent, a write at Allowed, and an unknown
        //     feature are refused.
        if ($plugin instanceof PluginAgentsInterface && $this->agentPresetRegistry !== null && $this->permissionRegistry !== null) {
            try {
                foreach ($this->agentPresetRegistry->registerPluginAgents($pluginKey, $plugin->getAgents(), $this->permissionRegistry->exists(...)) as $reason) {
                    $this->logWarning("[Plugin:{$pluginKey}] getAgents(): {$reason}.");
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getAgents');
            }
        }

        // 2a-quinquies. Register declared SETTINGS (#713 item 1). Same shape as
        //     every declaration above: an OPTIONAL interface, so a plugin that
        //     needs no configuration implements nothing and is skipped, and the
        //     source is $plugin->getName() — supplied here, never taken from the
        //     plugin's return value — so a key is namespaced under its real
        //     owner and can neither collide with another plugin's nor shadow a
        //     core key such as `mail.transport`.
        //
        //     Registration is per setting, so one malformed declaration does not
        //     discard the plugin's other keys; the first failure is logged
        //     against the plugin. Two boundaries for two different failures: a
        //     malformed DECLARATION is a logged warning (the plugin keeps
        //     serving, it simply contributes no settings), while a getSettings()
        //     that THROWS is plugin code misbehaving and goes through the
        //     lifecycle error boundary that can eventually fail the plugin.
        if ($this->pluginSettingsRegistry !== null && $plugin instanceof PluginSettingsInterface) {
            try {
                $this->pluginSettingsRegistry->register($plugin->getName(), $plugin->getSettings());
            } catch (InvalidSettingDeclarationException $e) {
                $this->logWarning("Plugin {$pluginKey} declares an invalid setting: " . $e->getMessage());
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getSettings');
            }
        }

        // 2b. Claim permission OWNERSHIP for descriptor gating (WC-169 review
        //     hardening): the first plugin (discovery order) to declare a name
        //     owns it; re-claiming one's own name (re-enable) is idempotent.
        //     Ownership only affects frontend descriptors — route-level RBAC
        //     and the registry are untouched.
        try {
            foreach ($plugin->getPermissions() as $permission) {
                if (is_string($permission) && !isset($this->claimedPermissions[$permission])) { // @phpstan-ignore function.alreadyNarrowedType (plugin-supplied value; the SDK type is PHPDoc only)
                    $this->claimedPermissions[$permission] = $pluginKey;
                }
            }
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'permission declaration');
        }

        // 2c. Customer-grade permissions (#1872, SDK 1.104): the plugin's own
        //     permissions it scopes to the caller's own records, which a
        //     customer membership may then hold. Only slugs this plugin claimed
        //     above are passed on; CustomerGradePermissions refuses core and
        //     admin resources and, at ask time, any resource another plugin
        //     also declares. Every plugin's resources are recorded, so a later
        //     plugin on the same resource cancels the vouch.
        $this->registerCustomerPermissions($plugin, $pluginKey);

        // 3. Register hooks with the hook manager, tracking each subscription so
        //    it can be unsubscribed on a later reload/removal/disable. Hook
        //    callbacks are wrapped in the same error boundary as route handlers.
        $registeredHooks = [];
        if ($this->hookManager !== null) {
            // Record the namespace this plugin owns so a dispatch under a
            // MIS-SPELLED namespaced name can be reported rather than matching
            // no listener in silence (#843). Diagnostic bookkeeping only.
            $this->hookManager->registerPluginNamespace($plugin->getName());

            foreach ($plugin->getHooks() as $eventName => $hookData) {
                foreach ($this->registerHook($pluginKey, $eventName, $hookData) as $callback) {
                    $registeredHooks[] = ['event' => $eventName, 'callback' => $callback];
                }
            }
        }

        // 3b. Subscribe the audit writer to the events this plugin declared
        //     audited ({@see PluginEventsInterface}, SDK 1.29). Optional
        //     interface, so a plugin declaring nothing is skipped and every
        //     existing plugin is unaffected.
        //
        //     Registered HERE, with the plugin's own hooks, and not in a
        //     collect*() method of its own like jobs: the audit subscription IS
        //     a hook subscription, and the hook manager exists at plugin-load
        //     time (the job registry does not — it is built later by whichever
        //     of the two queue ends asked for it). Being part of the tracked
        //     subscription set is what makes disablePlugin() remove these
        //     listeners and reEnablePlugin() restore them, so a disabled plugin
        //     contributes nothing without a lifecycle check written twice.
        //
        //     The source is $plugin->getName() — supplied here, never taken from
        //     the plugin's return value — so an event is filed under its real
        //     owner and can neither be attributed to another plugin nor shadow a
        //     core audit action such as `user.deleted`.
        //
        //     Two boundaries for two different failures, matching settings: a
        //     malformed DECLARATION is a logged warning (the plugin keeps
        //     serving, its events simply are not audited), while a
        //     getAuditedEvents() that THROWS is plugin code misbehaving and goes
        //     through the lifecycle error boundary that can eventually fail it.
        //     Either way the refusal is whole — a plugin with half its events
        //     audited would ship a trail that looks complete.
        if ($this->auditLogger !== null && $this->hookManager !== null && $plugin instanceof PluginEventsInterface) {
            try {
                $declaration = $plugin->getAuditedEvents();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getAuditedEvents');
                $declaration = null;
            }

            if ($declaration !== null) {
                try {
                    foreach ($this->auditLogger->subscribeFromSource($this->hookManager, $plugin->getName(), $declaration) as $subscription) {
                        $registeredHooks[] = $subscription;
                    }
                } catch (InvalidPluginAuditEventException $e) {
                    $this->logWarning("Plugin {$pluginKey} declares an invalid audited event: " . $e->getMessage());
                } catch (Throwable $e) {
                    $this->handlePluginThrowable($pluginKey, $e, 'getAuditedEvents');
                }
            }
        }

        // 4. Collect and validate the plugin's frontend feature descriptors
        //    (WC-169). Inside the same per-plugin error boundary philosophy:
        //    invalid descriptors are dropped with a warning, a throwing
        //    declaration contributes nothing, and the plugin keeps loading.
        $collected = $this->collectFrontendFeatures(
            $plugin,
            $pluginKey,
            $registeredGetRoutes,
            $registeredWriteRoutes
        );

        // 4a'. Screens for the workspace's customers (SDK 1.174, WHIT-1424):
        //      checked like staff screens, and every route they touch must
        //      be one of the plugin's customer routes.
        $this->customerScreens[$pluginKey] = $this->collectCustomerScreens($plugin, $pluginKey, $registeredGetRoutes, $registeredWriteRoutes, $customerRoutePaths);

        // 4b. The plugin's guided setup (SDK 1.109, WHIT-1148): each step is
        //     checked exactly like a blocks screen, so its forms may only post
        //     to the plugin's own routes.
        $this->onboardings[$pluginKey] = $this->collectOnboarding($plugin, $pluginKey, $registeredGetRoutes, $registeredWriteRoutes);

        // 4c. What the plugin adds to the dashboard (SDK 1.115, WHIT-1177):
        //     setup points and widgets, checked against its own routes,
        //     screens and guided-setup steps.
        $screenIds = [];
        foreach ($collected['features'] as $feature) {
            if (is_string($feature['id'] ?? null)) {
                $screenIds[] = $feature['id'];
            }
        }
        $this->dashboards[$pluginKey] = $this->collectDashboard($plugin, $pluginKey, $registeredGetRoutes, $registeredWriteRoutes, $screenIds);

        // 4c'. Commands it adds to team chat (SDK 1.191, WHIT-1503).
        $this->chatCommands[$pluginKey] = $this->collectChatCommands($plugin, $pluginKey, $registeredWriteRoutes);

        // What it adds to easy mode (SDK 1.252, WHIT-1820).
        $this->easyModes[$pluginKey] = $this->collectEasyMode($plugin, $pluginKey, $registeredGetRoutes, $screenIds);

        // 4c''. States and steps it adds to core's records (SDK 1.195, WHIT-1520).
        unset($this->stateExtensions[$pluginKey]);
        $stateExtension = $this->collectStateExtensions($plugin, $pluginKey);
        if ($stateExtension !== null) {
            $this->stateExtensions[$pluginKey] = $stateExtension;
        }

        // 4c'''. Ways to price what workspaces sell (SDK 1.196, WHIT-1520).
        $this->listingPricing[$pluginKey] = $plugin instanceof \Whity\Sdk\Contribute\ListingPricingInterface
            ? $this->collectLabelled($plugin, $pluginKey, \Whity\Sdk\Catalogue\ListingPricing::class, 'getListingPricing', $plugin->getListingPricing(...)) : [];
        // Uses of customers' data it asks them to agree to (SDK 1.220, WHIT-1593).
        $this->consentPurposes[$pluginKey] = $plugin instanceof \Whity\Sdk\Contribute\ConsentPurposesInterface
            ? $this->collectConsentPurposes($plugin, $pluginKey) : [];
        $this->promotionConditions[$pluginKey] = $plugin instanceof \Whity\Sdk\Contribute\PromotionConditionsInterface
            ? $this->collectLabelled($plugin, $pluginKey, \Whity\Sdk\Promotions\PromotionCondition::class, 'getPromotionConditions', $plugin->getPromotionConditions(...)) : [];

        // 4c''''. What it adds to platforms (SDK 1.198, WHIT-1519): data only,
        //       each checked alone.
        $this->platformParts[$pluginKey] = \Whity\Core\Platform\PlatformPart::of(
            $plugin,
            $screenIds,
            fn (string $why) => $this->logWarning("[Plugin:{$pluginKey}] {$why}"),
        );

        // 4d. Workspace templates (SDK 1.116, WHIT-1194): data only, each
        //     checked alone.
        $this->workspaceTemplates[$pluginKey] = $this->collectWorkspaceTemplates($plugin, $pluginKey);
        // SDK 1.170 (WHIT-1413): pieces it adds to other plugins' templates.
        $this->workspaceTemplateExtensions[$pluginKey] = $this->collectWorkspaceTemplateExtensions($plugin, $pluginKey);

        // 4d'. Themes (SDK 1.125, WHIT-1225): data only, each checked alone.
        $this->themes[$pluginKey] = $this->collectThemes($plugin, $pluginKey);
        $this->skins[$pluginKey] = $this->collectSkins($plugin, $pluginKey);
        $this->roleNames[$pluginKey] = $this->collectRoleNames($plugin, $pluginKey);
        $this->splashes[$pluginKey] = $this->collectSplashes($plugin, $pluginKey);

        // 4e. Fields on contacts (SDK 1.119, WHIT-1209): data only, each
        //     checked alone and named under the plugin.
        $this->contactFields[$pluginKey] = $this->collectContactFields($plugin, $pluginKey);

        // 5. Collect the plugin's optional theme-override route (WC-242),
        //    same error-boundary + ownership-verification philosophy as (4).
        $themeOverrideRoute = $this->collectThemeOverrideRoute(
            $plugin,
            $pluginKey,
            $registeredGetRoutes,
            $registeredGetHandlers
        );

        // 6. The plugin's optional home card (SDK 1.62, WHIT-872), same philosophy.
        $homeCard = $this->collectHomeCard($plugin, $pluginKey, $registeredGetRoutes);

        return [
            'hooks' => $registeredHooks,
            'frontendFeatures' => $collected['features'],
            'droppedFrontendFeatures' => $collected['dropped'],
            'themeOverrideRoute' => $themeOverrideRoute,
            'homeCard' => $homeCard,
        ];
    }

    /**
     * Collect and validate a plugin's optional home card (SDK 1.62, WHIT-872).
     *
     * Fail-closed like {@see collectThemeOverrideRoute()}: a throwing declaration, a
     * bad shape, or a source that isn't a GET route THIS plugin registered under the
     * card's own permission is dropped with a logged warning, and the plugin keeps
     * loading. The permission must match so the person who is offered the card can
     * read what it shows, and a `record` card is for workspace plugins, which don't
     * come through here.
     *
     * @param array<string, string|null> $registeredGetRoutes GET path => requiredPermission, ACTUALLY registered for this plugin.
     * @return array<string, mixed>|null
     */
    private function collectHomeCard(PluginInterface $plugin, string $pluginKey, array $registeredGetRoutes): ?array
    {
        if (!$plugin instanceof PluginHomeCardInterface) {
            return null;
        }

        try {
            $card = $plugin->getHomeCard();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'home card declaration');
            return null;
        }
        if ($card === null) {
            return null;
        }

        $errors = HomeCardValidator::errors($card);
        if ($errors !== []) {
            $this->logWarning("Plugin {$pluginKey} declares an invalid home card; ignored: " . implode('; ', $errors));
            return null;
        }

        $source = $card['source'] ?? null;
        if (!is_string($source) || !array_key_exists($source, $registeredGetRoutes)) {
            $this->logWarning("Plugin {$pluginKey} declares a home card whose source is not a GET route it registered; ignored (fail-closed).");
            return null;
        }
        if ($registeredGetRoutes[$source] !== $card['permission']) {
            $this->logWarning("Plugin {$pluginKey} declares a home card whose source is gated on another permission; ignored (fail-closed).");
            return null;
        }

        return ['plugin' => $plugin->getName()] + $card;
    }

    /**
     * Collect and validate a plugin's optional theme-override route (WC-242).
     *
     * Mirrors {@see collectFrontendFeatures()}'s error-boundary and ownership
     * philosophy: a throwing declaration, a non-string return, or a path the
     * plugin did NOT itself register as a GET route is dropped with a logged
     * warning — the plugin itself keeps loading either way, this is metadata
     * only. Returns null when the plugin doesn't implement
     * {@see PluginThemeInterface} or its declaration was rejected.
     *
     * @param array<string, string|null> $registeredGetRoutes GET path => requiredPermission, ACTUALLY registered for this plugin.
     * @param array<string, callable> $registeredGetHandlers GET path => the SAME wrapped handler passed to Router::register(), for in-process invocation.
     * @return array{plugin: string, path: string, requiredPermission: ?string, handler: callable}|null
     */
    private function collectThemeOverrideRoute(
        PluginInterface $plugin,
        string $pluginKey,
        array $registeredGetRoutes,
        array $registeredGetHandlers
    ): ?array {
        if (!$plugin instanceof PluginThemeInterface) {
            return null;
        }

        try {
            $path = $plugin->getThemeOverrideRoute();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'theme-override route declaration');
            return null;
        }

        if ($path === '') {
            $this->logWarning(
                "Plugin {$pluginKey} declares a theme-override route that is not a non-empty string; ignored."
            );
            return null;
        }

        // Ownership (same invariant as data-bound block sources, WC-230): the
        // path must be a GET route THIS plugin actually registered.
        if (!array_key_exists($path, $registeredGetRoutes)) {
            $this->logWarning(
                "Plugin {$pluginKey} declares theme-override route '{$path}' which is not a GET route "
                . 'it registered; ignored (fail-closed).'
            );

            return null;
        }

        return [
            'plugin' => $plugin->getName(),
            'path' => $path,
            'requiredPermission' => $registeredGetRoutes[$path],
            'handler' => $registeredGetHandlers[$path],
        ];
    }

    /**
     * Collect, validate, and normalize a plugin's frontend feature descriptors.
     *
     * Validation is fail-closed and PER DESCRIPTOR (an invalid descriptor is
     * dropped with a logged warning naming the plugin, the descriptor id when
     * present, and the exact reason — the plugin itself keeps loading):
     *
     *  (a) shape — id/label/screen/requiredPermission present and well-typed;
     *      id matches the kebab-case slug pattern; screen ∈ {crud, custom, action, blocks};
     *  (b) requiredPermission matches the `resource:action` pattern, is one of
     *      the permissions THIS plugin declares via getPermissions(), is NOT a
     *      core permission name (self-declaring 'users:read' does not make it
     *      ownable), and is OWNED by this plugin (first declarant across all
     *      plugins wins) — a descriptor gated on a foreign permission cannot
     *      expose a screen over someone else's resource;
     *  (c) screen='crud' requires resource.basePath (string starting '/api/');
     *      the plugin must have ACTUALLY REGISTERED a GET route at exactly
     *      basePath (a declaration the router refused — e.g. a collision with
     *      a core route — does not count), and that route's requiredPermission
     *      must EQUAL the descriptor's (a menu gated on X over a data route
     *      gated on Y, or unprotected, fails closed);
     *  (c2) screen='action' requires an action.{method,path} pointing at a
     *      POST/PUT route THIS plugin actually registered, whose
     *      requiredPermission EQUALS the descriptor's — same ownership +
     *      gate-alignment rule as (c), for a route rather than a collection.
     *      action.fields (optional) declare the generic form's inputs;
     *  (c3) screen='blocks' requires a 'blocks' array tree that passes the SDK
     *      {@see BlockValidator::validate()} contract; a missing, non-array, or
     *      invalid tree drops the descriptor (fail-closed) and the valid tree is
     *      carried through under 'blocks';
     *  (d) ids are unique across all plugins (first claimant wins).
     *
     * Surviving descriptors are normalized: defaults filled (group 'plugins',
     * order 100, icon null, titleField null, resource null for resource-less
     * custom/action screens, action null for non-action screens) and the owning
     * plugin name attached under 'plugin'.
     *
     * @param PluginInterface $plugin The plugin being registered.
     * @param string $pluginKey Stable identity (original FQCN) for bookkeeping.
     * @param array<string, string|null> $registeredGetRoutes GET path => requiredPermission, ACTUALLY registered for this plugin.
     * @param array<string, string|null> $registeredWriteRoutes "METHOD /normalized/path" => requiredPermission, every POST/PUT/PATCH/DELETE route ACTUALLY registered for this plugin.
     * @return array{
     *     features: list<array<string, mixed>>,
     *     dropped: list<array{plugin: string, featureId: string|null, reason: string}>
     * } The validated, normalized descriptors, and the ones that were refused (#953).
     */
    private function collectFrontendFeatures(
        PluginInterface $plugin,
        string $pluginKey,
        array $registeredGetRoutes,
        array $registeredWriteRoutes = []
    ): array {
        if (!$plugin instanceof PluginFrontendInterface) {
            return ['features' => [], 'dropped' => []];
        }

        // A throwing declaration must not break the plugin (or its peers):
        // like the other capability failures it is logged and contributes
        // nothing. getPermissions() is snapshotted under the same boundary
        // because rule (b) depends on it.
        try {
            $declared = $plugin->getFrontendFeatures();
            $ownPermissions = $plugin->getPermissions();
        } catch (Throwable $e) {
            $this->handlePluginThrowable($pluginKey, $e, 'frontend feature declaration');
            return ['features' => [], 'dropped' => []];
        }

        $validated = [];
        $dropped = [];
        // SDK 1.88: the secrets a `secretField` block may name.
        $secretFields = [];
        if ($plugin instanceof PluginSecretFieldsInterface) {
            try {
                $secretFields = $plugin->getSecretFields();
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'getSecretFields');
            }
        }
        foreach ($declared as $descriptor) {
            $normalized = $this->validateFrontendFeature(
                $descriptor,
                $plugin->getName(),
                $pluginKey,
                $ownPermissions,
                $registeredGetRoutes,
                $registeredWriteRoutes,
                $dropped,
                $secretFields
            );
            if ($normalized !== null) {
                $validated[] = $normalized;
            }
        }

        return ['features' => $validated, 'dropped' => $dropped];
    }

    /**
     * The comparison key for a write route (#868): `METHOD /path` with every
     * `{param}` collapsed to `{}`.
     *
     * @param string $method HTTP method (case-insensitive).
     * @param string $path   A route path or a block endpoint template.
     * @return string The normalized key.
     */
    private static function normalizeRouteKey(string $method, string $path): string
    {
        // Every `{…}` segment collapses to `{}`: a route path and a block's
        // endpoint TEMPLATE name the same parameter with different words
        // (`/tasks/{id}/approve` vs `/tasks/{taskId}/approve`), and the renderer
        // substitutes a concrete value there in either case. Comparing the
        // literal strings would reject a correct declaration for a naming
        // difference the dispatcher does not care about.
        return strtoupper($method) . ' ' . self::normalizePathKey($path);
    }

    /**
     * The comparison key for a PATH alone (#883): every `{param}` collapsed to
     * `{}`.
     *
     * The path half of {@see normalizeRouteKey()}, split out because a
     * `dataRecord.source` is matched against the GET-route map, which is keyed
     * by path with no method in the key.
     *
     * IT COLLAPSES TWO DIFFERENT SYNTAXES, which is why the pattern is what it
     * is. One side is a ROUTE path, whose placeholders are `{name}` or
     * `{name:constraint}` (WC-160). The other is a BLOCK declaration's context
     * token — `{demo-record-pick}`, `{edit-person.id}` — which carries hyphens
     * and dots a route parameter may not. So the inner rule cannot be the
     * Router's placeholder grammar: applying that would stop collapsing every
     * context token in the contract and refuse every block declaration there is.
     *
     * The braces close on the first `}` that is not part of a `{n}` / `{n,m}`
     * QUANTIFIER, which is the one piece the previous `\{[^}]*\}` got wrong. A
     * constraint may legitimately contain one (`{code:[a-f0-9]{10}}`, WC-569 —
     * `Router::pathToPattern()` accepts it and compiles it), and `[^}]*` cannot
     * span the inner `}`: it matched `{code:[a-f0-9]{10}` and left a stray brace
     * behind, so the key became `/api/x/codes/{}}` and could never equal the
     * `/api/x/codes/{}` a declaration normalises to. A route registered with a
     * quantifier constraint was therefore unnameable from any block tree.
     *
     * No in-tree route uses one today, so this is preventive rather than a live
     * break — but it is the same helper every ownership comparison in this file
     * now runs through, on the read side and (since this change) the write side
     * alike, so the failure it prevents would have been a whole feature silently
     * dropped at load.
     *
     * @param string $path A route path or a block's `recordPath` template.
     * @return string The normalized key.
     */
    private static function normalizePathKey(string $path): string
    {
        return (string) preg_replace('/\{(?:[^{}]|\{\d+(?:,\d*)?\})*\}/', '{}', $path);
    }

    /**
     * Whether a `recordPath` source names a GET route this plugin registered,
     * comparing with route parameters normalized (#883).
     *
     * Falls back to the same answer an exact comparison would give for a source
     * carrying no `{token}` at all, so a singleton record source is judged
     * exactly as a `dataTable`'s collection source is.
     *
     * @param array<string, string|null> $registeredGetRoutes GET path => requiredPermission.
     */
    private static function matchesRegisteredGetRoute(string $source, array $registeredGetRoutes): bool
    {
        if (array_key_exists($source, $registeredGetRoutes)) {
            return true;
        }

        $key = self::normalizePathKey($source);
        foreach (array_keys($registeredGetRoutes) as $registered) {
            if (self::normalizePathKey((string) $registered) === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate and normalize a single frontend feature descriptor.
     *
     * See {@see collectFrontendFeatures()} for the rule catalogue. Returns the
     * normalized descriptor, or null when it was dropped (the exact reason is
     * logged as a warning).
     *
     * @param mixed $descriptor The raw descriptor as declared by the plugin.
     * @param string $pluginName The plugin's declared name (attached as 'plugin').
     * @param string $pluginKey Stable identity (original FQCN) for log messages.
     * @param array<int|string, mixed> $ownPermissions The plugin's own declared permissions.
     * @param array<string, string|null> $registeredGetRoutes GET path => requiredPermission, ACTUALLY registered for this plugin.
     * @param array<string, string|null> $registeredWriteRoutes "METHOD /normalized/path" => requiredPermission, every POST/PUT/PATCH/DELETE route ACTUALLY registered for this plugin.
     * @param list<array{plugin: string, featureId: string|null, reason: string}> $dropped
     *        Collects every refusal, by reference (#953). Every rule in this
     *        method reports through the one `$drop` closure, so recording there
     *        captures the whole catalogue at once — and a rule added later
     *        cannot forget to surface itself.
     * @param array<string, mixed> $secretFields The secrets a `secretField` block may name (SDK 1.88).
     * @return array<string, mixed>|null The normalized descriptor, or null when dropped.
     */
    private function validateFrontendFeature(
        mixed $descriptor,
        string $pluginName,
        string $pluginKey,
        array $ownPermissions,
        array $registeredGetRoutes,
        array $registeredWriteRoutes = [],
        array &$dropped = [],
        array $secretFields = []
    ): ?array {
        $drop = function (string $reason, ?string $id) use ($pluginKey, $pluginName, &$dropped): null {
            $idLabel = $id !== null ? "'{$id}'" : '(no id)';
            $this->logWarning(
                "Plugin {$pluginKey} frontend feature {$idLabel} dropped: {$reason}"
            );
            // The log line stays exactly as it was — operators grep for it —
            // and the same fact is also kept where an administrator can be
            // shown it without opening a container log (#953). The plugin's
            // declared NAME is recorded rather than its FQCN key, so this
            // matches the `plugin` field every served feature already carries.
            $dropped[] = ['plugin' => $pluginName, 'featureId' => $id, 'reason' => $reason];

            return null;
        };

        if (!is_array($descriptor)) {
            return $drop('descriptor must be an associative array', null);
        }

        // (a) shape: id / label / screen.
        $id = $descriptor['id'] ?? null;
        if (!is_string($id) || preg_match(self::FEATURE_ID_PATTERN, $id) !== 1) {
            return $drop('id must be a kebab-case slug matching ' . self::FEATURE_ID_PATTERN, is_string($id) ? $id : null);
        }

        // SDK 1.101: the label may be {en, ar}. It is KEPT as written and
        // resolved per request, where the reader's language is known
        // (FrontendFeaturesApiHandler via BlockText::resolve, the nav through
        // PluginNavigationBridge::toNavItem). Resolving it to English here,
        // once, at load, left every Arabic reader with an English page title
        // and nav entry while the screen under it was Arabic. `$label` is the
        // English text, for validation and log messages only.
        $servedLabel = $descriptor['label'] ?? null;
        $label = BlockText::isLocalized($servedLabel)
            ? LocalizedText::resolve($servedLabel, 'en')
            : $servedLabel;
        if (!is_string($label) || $label === '') {
            return $drop('label must be a non-empty string', $id);
        }

        $screen = $descriptor['screen'] ?? null;
        if ($screen !== 'crud' && $screen !== 'custom' && $screen !== 'action' && $screen !== 'blocks' && $screen !== 'embed') {
            return $drop("screen must be 'crud', 'custom', 'action', 'blocks', or 'embed'", $id);
        }

        // (b) requiredPermission: well-formed AND owned by THIS plugin. A
        // descriptor gated on a core permission or another plugin's permission
        // is rejected — it could otherwise expose a screen over a resource the
        // plugin does not own. Fail-closed: no permissionless screens.
        $permission = $descriptor['requiredPermission'] ?? null;
        if (!is_string($permission) || preg_match(self::PERMISSION_PATTERN, $permission) !== 1) {
            return $drop('requiredPermission must be a resource:action permission string', $id);
        }
        if (!in_array($permission, $ownPermissions, true)) {
            return $drop(
                "requiredPermission '{$permission}' is not declared by this plugin's getPermissions()",
                $id
            );
        }
        // Ownership is NOT self-asserted (review hardening): a core permission
        // name is never plugin-ownable even when self-declared, and across
        // plugins the FIRST declarant (discovery order) owns the name.
        if (in_array($permission, CorePermissions::all(), true)) {
            return $drop(
                "requiredPermission '{$permission}' collides with a core permission — core names are not plugin-ownable",
                $id
            );
        }
        $permissionOwner = $this->claimedPermissions[$permission] ?? null;
        if ($permissionOwner !== $pluginKey) {
            return $drop(
                "requiredPermission '{$permission}' is owned by plugin "
                . ($permissionOwner ?? '(unclaimed)') . ' (first declarant wins)',
                $id
            );
        }

        // (c) resource: REQUIRED for crud screens; when present (any screen)
        // it must point at the plugin's OWN REST collection — an exact-path
        // GET route in its own route declarations.
        $resource = null;
        $rawResource = $descriptor['resource'] ?? null;
        if ($screen === 'crud' && !is_array($rawResource)) {
            return $drop("screen 'crud' requires a resource array with basePath", $id);
        }
        if (is_array($rawResource)) {
            $basePath = $rawResource['basePath'] ?? null;
            if (!is_string($basePath) || !str_starts_with($basePath, '/api/')) {
                return $drop("resource.basePath must be a string starting with '/api/'", $id);
            }
            // Ownership is judged by what the router ACTUALLY registered for
            // this plugin — a declared route the router refused (e.g. a
            // collision with a core route) can never back a screen.
            if (!array_key_exists($basePath, $registeredGetRoutes)) {
                return $drop(
                    "resource.basePath '{$basePath}' is not a GET route this plugin registered",
                    $id
                );
            }
            // The menu gate and the data gate must be the SAME permission: a
            // screen gated on X over a route gated on Y (or unprotected) is a
            // misalignment that fails closed.
            if ($registeredGetRoutes[$basePath] !== $permission) {
                return $drop(
                    "resource.basePath '{$basePath}' route requiredPermission '"
                    . ($registeredGetRoutes[$basePath] ?? 'none')
                    . "' does not match the descriptor's '{$permission}'",
                    $id
                );
            }

            $titleField = $rawResource['titleField'] ?? null;
            if ($titleField !== null && !is_string($titleField)) {
                return $drop('resource.titleField must be a string when present', $id);
            }

            // The plugin declared the unversioned path (e.g. /api/hello/greetings).
            // Rewrite it to the versioned URL the browser must actually call so the
            // normalized descriptor is ready to use without further transformation.
            $basePath = $this->router->versionedPath($basePath);

            $resource = ['basePath' => $basePath, 'titleField' => $titleField];
        }

        // (c1) embed: REQUIRED for embed screens (WC-246). Declares the plugin's
        // own GET route the host iframes into the admin shell — validated
        // IDENTICALLY to crud's resource.basePath: the plugin must have
        // ACTUALLY REGISTERED this GET route, and its requiredPermission must
        // EQUAL the descriptor's (menu gate and data gate can never diverge).
        $embed = null;
        if ($screen === 'embed') {
            $rawEmbed = $descriptor['embed'] ?? null;
            if (!is_array($rawEmbed)) {
                return $drop("screen 'embed' requires an embed array with path", $id);
            }

            $embedPath = $rawEmbed['path'] ?? null;
            if (!is_string($embedPath) || !str_starts_with($embedPath, '/api/')) {
                return $drop("embed.path must be a string starting with '/api/'", $id);
            }
            if (!array_key_exists($embedPath, $registeredGetRoutes)) {
                return $drop("embed.path '{$embedPath}' is not a GET route this plugin registered", $id);
            }
            if ($registeredGetRoutes[$embedPath] !== $permission) {
                return $drop(
                    "embed.path '{$embedPath}' route requiredPermission '"
                    . ($registeredGetRoutes[$embedPath] ?? 'none')
                    . "' does not match the descriptor's '{$permission}'",
                    $id
                );
            }

            // Same versioning rewrite as resource.basePath/action.path above.
            $embedPath = $this->router->versionedPath($embedPath);

            $embed = ['path' => $embedPath];
        }

        // (c2) action: REQUIRED for action screens. Declares the POST/PUT route
        // the host's generic action form submits to (a JSON body) and the
        // optional input fields it renders. Ownership is judged exactly like
        // crud's basePath — the plugin must have ACTUALLY REGISTERED that
        // POST/PUT route and its requiredPermission must EQUAL the descriptor's.
        $action = null;
        if ($screen === 'action') {
            $rawAction = $descriptor['action'] ?? null;
            if (!is_array($rawAction)) {
                return $drop("screen 'action' requires an action array with method/path", $id);
            }

            $method = $rawAction['method'] ?? null;
            if (!is_string($method) || !in_array(strtoupper($method), ['POST', 'PUT'], true)) {
                return $drop("action.method must be 'POST' or 'PUT'", $id);
            }
            $method = strtoupper($method);

            $path = $rawAction['path'] ?? null;
            if (!is_string($path) || !str_starts_with($path, '/api/')) {
                return $drop("action.path must be a string starting with '/api/'", $id);
            }
            // Keyed the same way every other write-route lookup in this file is
            // keyed. For a token-free `action.path` — which is what an action
            // screen normally declares, since its generic form submits to one
            // fixed route — this is byte-for-byte the comparison it replaces.
            // The METHOD is still restricted to POST/PUT above, before this
            // lookup, so widening the MAP to PATCH/DELETE cannot let an action
            // screen point at one.
            $routeKey = self::normalizeRouteKey($method, $path);
            if (!array_key_exists($routeKey, $registeredWriteRoutes)) {
                return $drop("action.path '{$path}' is not a {$method} route this plugin registered", $id);
            }
            if ($registeredWriteRoutes[$routeKey] !== $permission) {
                return $drop(
                    "action.path '{$path}' route requiredPermission '"
                    . ($registeredWriteRoutes[$routeKey] ?? 'none')
                    . "' does not match the descriptor's '{$permission}'",
                    $id
                );
            }

            // Input fields the generic form renders (optional). When ANY field
            // is 'file' (WC-247), the host submits the whole form as real
            // multipart/form-data instead of JSON — read via the plugin's own
            // Request::getUploadedFiles(), same as the core plugin-upload route.
            $fields = [];
            $rawFields = $rawAction['fields'] ?? [];
            if (!is_array($rawFields)) {
                return $drop('action.fields must be a list when present', $id);
            }
            foreach ($rawFields as $rawField) {
                if (!is_array($rawField)) {
                    return $drop('each action.fields entry must be an array', $id);
                }
                $fieldName = $rawField['name'] ?? null;
                if (!is_string($fieldName) || $fieldName === '') {
                    return $drop('action.fields[].name must be a non-empty string', $id);
                }
                $fieldLabel = $rawField['label'] ?? $fieldName;
                // Kept as written and resolved per request, as the screen's own label is.
                if (!BlockText::isLocalized($fieldLabel) && (!is_string($fieldLabel) || $fieldLabel === '')) {
                    return $drop("action.fields '{$fieldName}' label must be a non-empty string or {en, ar}", $id);
                }
                $fieldKind = $rawField['kind'] ?? 'text';
                if (!in_array($fieldKind, ['text', 'textarea', 'file'], true)) {
                    return $drop("action.fields '{$fieldName}' kind must be text, textarea, or file", $id);
                }
                $fieldAccept = $rawField['accept'] ?? null;
                if ($fieldAccept !== null && !is_string($fieldAccept)) {
                    return $drop("action.fields '{$fieldName}' accept must be a string when present", $id);
                }
                $fieldRequired = $rawField['required'] ?? false;
                if (!is_bool($fieldRequired)) {
                    return $drop("action.fields '{$fieldName}' required must be a boolean when present", $id);
                }
                $fields[] = [
                    'name' => $fieldName,
                    'label' => $fieldLabel,
                    'kind' => $fieldKind,
                    'accept' => $fieldAccept,
                    'required' => $fieldRequired,
                ];
            }

            $submitLabel = $rawAction['submitLabel'] ?? null;
            if ($submitLabel !== null && !is_string($submitLabel) && !BlockText::isLocalized($submitLabel)) {
                return $drop('action.submitLabel must be a string or {en, ar} when present', $id);
            }

            // Same versioning rewrite as for resource.basePath above.
            $path = $this->router->versionedPath($path);

            $action = [
                'method' => $method,
                'path' => $path,
                'submitLabel' => $submitLabel,
                'fields' => $fields,
            ];
        }

        // (c3) blocks: REQUIRED for blocks screens (SDK 1.6, WC-225/226). A
        // `screen:'blocks'` feature carries a platform-neutral `blocks` tree the
        // host validates against the SDK block whitelist before any renderer
        // sees it. Fail-closed exactly like the other screen kinds: a missing,
        // non-array, or contract-invalid tree drops the descriptor with the
        // exact reason logged. A valid tree passes through to the normalized
        // descriptor under 'blocks', where the frontend-features endpoint
        // re-validates it as a defence-in-depth gate (WC-226).
        $blocks = null;
        if ($screen === 'blocks') {
            $rawBlocks = $descriptor['blocks'] ?? null;
            if (!is_array($rawBlocks)) {
                return $drop("screen 'blocks' requires a 'blocks' array tree", $id);
            }
            $result = BlockValidator::validate($rawBlocks);
            if ($result['ok'] !== true) {
                return $drop(
                    'blocks tree failed contract validation: ' . implode('; ', $result['errors']),
                    $id
                );
            }

            // (c3-b) data-bound source ownership + versioning (WC-230).
            // Walk the validated tree depth-first. For each node whose type's
            // contract rule has a `source` prop of kind `apiPath` (data-bound
            // leaf), verify the unversioned `source` is a GET route this plugin
            // actually registered (ownership, fail-closed — any foreign source
            // drops the ENTIRE feature, mirroring how crud's basePath works),
            // then rewrite it to the versioned URL exactly as basePath/path are
            // rewritten for crud and action screens.

            // $dropSource / $dropReason captures the violating path or reason
            // from any depth so the outer $drop() call can include it in the
            // logged reason. $dropReason is set by any violation (data-bound or
            // interactive); $dropSource is the legacy data-bound form used as a
            // fallback when $dropReason is not explicitly set.
            $dropSource = null;
            $dropReason = null;

            /**
             * Walk a node array depth-first, rewriting data-bound sources and
             * validating + versioning interactive endpoint nodes (form, actionButton).
             * Returns the (possibly-rewritten) node array, or null when a
             * violation is found (signals the caller to drop the feature).
             * $dropReason is set to the human-readable reason on any violation.
             *
             * @param array<string, mixed> $node
             * @return array<string, mixed>|null
             */
            // Captured rather than reached through `$this`: the walk is a STATIC
            // closure, so it has no `$this` to call `versionedPath()` on.
            $router = $this->router;

            $slug = \Whity\Sdk\PluginNamespace::slug($pluginName);

            $walkNode = null;
            $walkNode = static function (array $node) use (
                $slug,
                $secretFields,
                $registeredGetRoutes,
                $registeredWriteRoutes,
                $router,
                &$walkNode,
                &$dropSource,
                &$dropReason
            ): ?array {
                $type = $node['type'] ?? null;
                if (is_string($type)) {
                    // SDK 1.88: the host, not the screen, decides where a secret
                    // field reads and writes.
                    if ($type === 'secretField') {
                        $secret = $node['secret'] ?? null;
                        if (!is_string($secret) || $slug === null || !array_key_exists($secret, $secretFields)) {
                            $dropReason = "secretField '" . (is_string($secret) ? $secret : '') . "' is not a secret this plugin declares";

                            return null;
                        }
                        $node['endpoint'] = $router->versionedPath('/api/plugin-secrets/' . $slug . '/' . $secret);
                    }

                    $rule = \Whity\Sdk\Frontend\Blocks\BlockContract::rulesFor($type);
                    $sourceKind = $rule !== null ? ($rule['props']['source']['type'] ?? null) : null;
                    // `array_key_exists` and not just the kind: since `fieldArray`
                    // a `source` prop may be OPTIONAL, so a node of a
                    // source-bearing type need not carry one. Reading
                    // `$node['source']` unconditionally warned and produced null,
                    // which failed the ownership check and DROPPED the whole
                    // feature — every source-less `fieldArray` on the platform,
                    // silently, for a prop it never declared. BlockValidator has
                    // already refused a `source` of the wrong shape by here; what
                    // it cannot do is invent one that was never written.
                    if (
                        ($sourceKind === 'apiPath' || $sourceKind === 'recordPath')
                        && array_key_exists('source', $node)
                    ) {
                        /** @var string $source — guaranteed a valid apiPath/recordPath by BlockValidator */
                        $source = $node['source'];
                        // #883: a `recordPath` (`dataRecord.source`) may carry
                        // `{token}` segments the renderer substitutes from the
                        // master-detail context, so it is compared with route
                        // parameters normalized — exactly as an inbox action's
                        // endpoint is, and for the same reason: a declared
                        // `{record}` and a registered `{id}` name the same
                        // segment with different words, and the dispatcher does
                        // not care which word was used. The gate is NOT widened
                        // by this: the shape still has to be one THIS plugin
                        // registered, and the concrete path the renderer builds
                        // is dispatched and permission-checked like any other.
                        // An `apiPath` keeps its exact-string comparison, which
                        // is stricter — nothing that validates today starts
                        // matching by shape.
                        // The query string is a filter on the route, not part
                        // of it: `/api/x/adjustments?status=pending` is the GET
                        // the plugin registered as `/api/x/adjustments`, and the
                        // dispatcher routes and checks it as that. BlockValidator
                        // accepts a query and the renderer appends `params` after
                        // one, so comparing the whole string dropped every screen
                        // that filtered its source (Front Office's Stock and
                        // Reports). Only the path is compared; the query is kept.
                        $sourceRoute = explode('?', $source, 2)[0];
                        $owned = $sourceKind === 'apiPath'
                            ? array_key_exists($sourceRoute, $registeredGetRoutes)
                            : self::matchesRegisteredGetRoute($sourceRoute, $registeredGetRoutes);
                        if (!$owned) {
                            // Ownership violation — record the offending path
                            // and signal the caller to drop the feature.
                            $dropSource = $source;
                            return null;
                        }
                        $node['source'] = $router->versionedPath($source);
                    }

                    // (c3-l) `liveTopic` (SDK 1.223, #2862) names a topic of THIS
                    // plugin, written bare (`results`). The host qualifies it
                    // with the plugin's namespace (`exam_board:results`), the key
                    // the renderer matches a nudge's {plugin, topic} against, so a
                    // block can only ever follow its own plugin's topics. A
                    // plugin that writes a qualified name itself is refused like
                    // a foreign `source`: it meant someone else's topic.
                    if (array_key_exists('liveTopic', $node)) {
                        $liveTopic = $node['liveTopic'];
                        if ($slug === null || !is_string($liveTopic) || !\Whity\Sdk\Live\LiveTopic::isName($liveTopic)) {
                            $dropReason = "liveTopic '" . (is_string($liveTopic) ? $liveTopic : '') . "' must be one of this plugin's own topics, written without a namespace";

                            return null;
                        }
                        $node['liveTopic'] = $slug . \Whity\Sdk\PluginNamespace::SEPARATOR . $liveTopic;
                    }

                    // (c3-g) A `form`'s PRELOAD endpoint. Same gate as `source`
                    // directly above, because it is the same kind of thing: a
                    // GET the client issues with the user's session, whose body
                    // lands on the screen.
                    //
                    // It had no gate at all. `dataSource` was absent from
                    // BlockContract, and an undeclared prop is neither validated
                    // (validateProps iterates the DECLARED rules, never the
                    // node's keys) nor stripped (this walk returns the node it
                    // was handed) — so it reached the renderer untouched. Every
                    // other endpoint a block can name is checked against the
                    // routes THIS plugin registered: `submit` below, every
                    // `source` above, `inbox.actions`, every `rowActionList`.
                    // This was the one that was not, which made it the way
                    // around all of them.
                    //
                    // Compared with route parameters normalized, like a
                    // `recordPath`: `dataSource.path` carries the same `{token}`
                    // segments (#949) and a declared `{record}` names the same
                    // segment as a registered `{id}`.
                    //
                    // Version-rewritten for the reason (c3-d) gives: an
                    // unversioned path matches no route, so the preload would
                    // fail and hand the author an enabled, EMPTY form — which
                    // against an update endpoint that replaces rather than
                    // merges writes blanks over every field and reports success
                    // (#957). Fixing ownership without the rewrite would have
                    // traded a security gap for a data-loss one.
                    if ($type === 'form' && array_key_exists('dataSource', $node)) {
                        $preload = $node['dataSource'];
                        $preloadPath = is_array($preload) ? ($preload['path'] ?? null) : null;

                        // Fail closed on a shape BlockValidator would have
                        // refused. It runs before this walk, so reaching here
                        // with a malformed spec means it was not validated at
                        // all — the state this block exists to end.
                        if (!is_string($preloadPath) || $preloadPath === '') {
                            $dropReason = 'form.dataSource must be an object with a GET path';
                            return null;
                        }

                        if (!self::matchesRegisteredGetRoute($preloadPath, $registeredGetRoutes)) {
                            $dropSource = $preloadPath;
                            $dropReason = "form.dataSource path '{$preloadPath}' is not a GET route this plugin registered";
                            return null;
                        }

                        $node['dataSource']['path'] = $router->versionedPath($preloadPath);
                    }

                    // (c3-c) Interactive endpoint ownership + versioning (WC-234).
                    // A `form` node's `submit` spec and an `actionButton` node's
                    // `action` spec declare a POST/PUT/PATCH endpoint the block
                    // submits to (the verb set `BlockValidator::validateSubmitSpec()`
                    // accepts). The endpoint must be a route THIS plugin actually
                    // registered — compared with route parameters normalized, so a
                    // record page's `/api/x/things/{record}` matches the plugin's
                    // own `PUT /api/x/things/{id}` — and the route's
                    // requiredPermission must EQUAL the block's declared
                    // requiredPermission (fail-closed). Mirrors the
                    // screen:'action' pattern exactly, and now shares its map.
                    $endpointSpec = null;
                    if ($type === 'form' && isset($node['submit']) && is_array($node['submit'])) {
                        $endpointSpec = [
                            'ref'      => 'submit',
                            'method'   => $node['submit']['method']   ?? '',
                            'endpoint' => $node['submit']['endpoint'] ?? '',
                            'perm'     => $node['requiredPermission'] ?? null,
                        ];
                    } elseif ($type === 'actionButton' && isset($node['action']) && is_array($node['action'])) {
                        $endpointSpec = [
                            'ref'      => 'action',
                            'method'   => $node['action']['method']   ?? '',
                            'endpoint' => $node['action']['endpoint'] ?? '',
                            'perm'     => $node['requiredPermission'] ?? null,
                        ];
                    }

                    // (c3-d) #868: an `inbox` node's `actions` each declare a
                    // write endpoint the block submits to, templated with
                    // `{field}` tokens from the item. Ownership-checked like a
                    // form's `submit` — the METHOD + path must be a route THIS
                    // plugin registered, compared with route params normalized so
                    // a declared `{taskId}` matches a registered `{id}` — and
                    // version-rewritten the same way, so both the renderer and
                    // the host's permitted-actions resolver (which matches the
                    // CONCRETE path against the live route table) address the
                    // route that actually exists. An unversioned endpoint would
                    // match no route and resolve to "not permitted": fail-closed,
                    // but silently, and every action would be invisible.
                    //
                    // Deliberately NOT permission-pinned the way `form` and
                    // `actionButton` are. Those pin the route's
                    // requiredPermission to the block's declared one because the
                    // block declares one. An inbox action declares NO permission
                    // — the host resolves the route's own gate per caller at
                    // render time — so there is no second value here that could
                    // fall out of step with the route.
                    if ($type === 'inbox' && isset($node['actions']) && is_array($node['actions'])) {
                        $rewrittenActions = [];
                        foreach ($node['actions'] as $action) {
                            if (!is_array($action)
                                || !is_string($action['endpoint'] ?? null)
                                || !is_string($action['method'] ?? null)
                            ) {
                                // Shape is BlockValidator's job; leave it alone.
                                $rewrittenActions[] = $action;
                                continue;
                            }

                            $actionMethod = strtoupper($action['method']);
                            $actionEndpoint = $action['endpoint'];
                            $routeKey = self::normalizeRouteKey($actionMethod, $actionEndpoint);
                            if (!array_key_exists($routeKey, $registeredWriteRoutes)) {
                                $dropReason = "inbox action endpoint '{$actionMethod} {$actionEndpoint}' "
                                    . 'is not a write route this plugin registered';
                                return null;
                            }

                            $action['endpoint'] = $router->versionedPath($actionEndpoint);

                            $rewrittenActions[] = $action;
                        }
                        $node['actions'] = $rewrittenActions;
                    }

                    // (c3-e) #909: an `accessGate`'s `check` names the one
                    // concrete request whose permission the host resolves for the
                    // caller. Ownership-checked and version-rewritten exactly like
                    // an inbox action's endpoint, and for the same two reasons: a
                    // plugin may only ask about routes it actually owns, and the
                    // permitted-actions resolver matches the CONCRETE path against
                    // the live route table, so an unversioned endpoint would match
                    // no route and resolve to "not permitted" — fail-closed, but
                    // silently, and the gated region would be refused for everyone.
                    //
                    // Not permission-pinned, and that is the point of the type:
                    // the gate declares no permission of its own, so there is no
                    // second value here to fall out of step with the route.
                    if ($type === 'accessGate' && isset($node['check']) && is_array($node['check'])) {
                        $checkMethod = strtoupper((string) ($node['check']['method'] ?? ''));
                        $checkEndpoint = $node['check']['endpoint'] ?? null;
                        if (!is_string($checkEndpoint)) {
                            // Shape is BlockValidator's job and it already ran.
                            $dropReason = 'accessGate check endpoint is not a string';
                            return null;
                        }

                        // GET lives in the path-keyed map (a `check` may carry
                        // `{token}` segments, so it is compared with route params
                        // normalized, as a `recordPath` source is); the write verbs
                        // live in the method+path-keyed one an inbox action uses.
                        $owned = $checkMethod === 'GET'
                            ? self::matchesRegisteredGetRoute($checkEndpoint, $registeredGetRoutes)
                            : array_key_exists(
                                self::normalizeRouteKey($checkMethod, $checkEndpoint),
                                $registeredWriteRoutes
                            );

                        if (!$owned) {
                            $dropReason = "accessGate check '{$checkMethod} {$checkEndpoint}' is not a route "
                                . 'this plugin registered';
                            return null;
                        }

                        $node['check']['endpoint'] = $router->versionedPath($checkEndpoint);
                    }

                    // (c3-f) a `rowActionList` prop — `dataTable.rowActions`,
                    // `flow.nodeActions` — may carry `{method, endpoint}` mutation
                    // entries, and those came through this walk UNTOUCHED: neither
                    // ownership-checked nor version-rewritten. Both halves matter.
                    //
                    // The endpoint reached the browser unversioned, so the action
                    // POSTed to a path the router does not serve and answered 404
                    // on click. The block rendered, the button looked live, and
                    // only pressing it said otherwise — the failure was invisible
                    // to every check that stops at "does the feature load".
                    //
                    // And this was the one write endpoint in the contract a plugin
                    // could aim at a route it does not own, while `form.submit`,
                    // `actionButton.action` and an inbox action are each refused
                    // for precisely that.
                    //
                    // Found from the contract rather than by name, so a third type
                    // declaring a `rowActionList` is covered the day it is added
                    // instead of the day somebody notices it 404s.
                    foreach (($rule['props'] ?? []) as $propName => $propRule) {
                        $entries = $node[$propName] ?? null;
                        if ($propRule['type'] !== 'rowActionList' || !is_array($entries)) {
                            continue;
                        }

                        $rewrittenEntries = [];
                        foreach ($entries as $entry) {
                            // An `href` entry is internal navigation and an `open`
                            // entry is a block id. Neither names a route, and
                            // BlockValidator already refused any other shape.
                            if (!is_array($entry)
                                || !is_string($entry['endpoint'] ?? null)
                                || !is_string($entry['method'] ?? null)
                            ) {
                                $rewrittenEntries[] = $entry;

                                continue;
                            }

                            $rowMethod   = strtoupper($entry['method']);
                            $rowEndpoint = $entry['endpoint'];

                            // Same key an inbox action and an `accessGate` write
                            // check use, so a declared `{record}` matches a
                            // registered `{id}`.
                            if (!array_key_exists(
                                self::normalizeRouteKey($rowMethod, $rowEndpoint),
                                $registeredWriteRoutes
                            )) {
                                $dropReason = "{$type}.{$propName} action endpoint "
                                    . "'{$rowMethod} {$rowEndpoint}' is not a write route this plugin registered";

                                return null;
                            }

                            $entry['endpoint'] = $router->versionedPath($rowEndpoint);

                            $rewrittenEntries[] = $entry;
                        }

                        $node[$propName] = $rewrittenEntries;
                    }

                    if ($endpointSpec !== null) {
                        $method   = strtoupper((string) $endpointSpec['method']);
                        $endpoint = (string) $endpointSpec['endpoint'];
                        // The declaration as written, for the log message: a
                        // reason quoting a normalized key would name a path the
                        // author never typed.
                        $declared = "{$method} {$endpoint}";

                        // Keyed by {@see normalizeRouteKey()} — the SAME key an
                        // inbox action and an `accessGate` write check already
                        // use, and the same normalization
                        // {@see matchesRegisteredGetRoute()} applies on the read
                        // side. A `submit`/`action` endpoint is a TEMPLATE the
                        // renderer substitutes context values into, exactly as
                        // those are, so a declared `{record}` and a registered
                        // `{id}` (or `{id:\d+}`) name the same segment. Comparing
                        // the literals refused the pattern the SDK documents and
                        // dropped the whole feature for a naming difference the
                        // dispatcher does not read.
                        $key = self::normalizeRouteKey($method, $endpoint);
                        if (!array_key_exists($key, $registeredWriteRoutes)) {
                            $dropReason = "interactive block endpoint '{$declared}' is not a write route "
                                . 'this plugin registered';
                            return null;
                        }
                        if ($registeredWriteRoutes[$key] !== $endpointSpec['perm']) {
                            $dropReason = "interactive block endpoint '{$declared}' route requiredPermission does not match the block's requiredPermission";
                            return null;
                        }
                        // Version-rewrite the endpoint in place — same insertion
                        // logic as $source above (keep the /api/ prefix so that
                        // FrontendFeaturesApiHandler re-validation still passes).
                        $ref = (string) $endpointSpec['ref'];
                        $node[$ref]['endpoint'] = $router->versionedPath(
                            (string) $endpointSpec['endpoint']
                        );
                    }
                }

                // Recurse into EVERY child list the type declares, not just
                // `children` (#909). `accessGate` carries a second one, and a walk
                // that hard-codes the name would leave everything in it
                // unchecked — which for this walk means a `source` that never got
                // ownership-checked and never got version-rewritten. The contract
                // states its own slots so this stays true of whatever is added
                // next.
                $slots = \Whity\Sdk\Frontend\Blocks\BlockContract::childSlots(is_string($type) ? $type : '');
                if (!in_array('children', $slots, true)) {
                    // Defence in depth. BlockValidator already refuses a
                    // `children` list on a type that declares none, but this walk
                    // is the OWNERSHIP gate: it must never stop descending into a
                    // list merely because the contract says it should not be there.
                    $slots[] = 'children';
                }

                foreach ($slots as $slot) {
                    if (!isset($node[$slot]) || !is_array($node[$slot])) {
                        continue;
                    }

                    $rewrittenChildren = [];
                    foreach ($node[$slot] as $child) {
                        if (!is_array($child)) {
                            $rewrittenChildren[] = $child;
                            continue;
                        }
                        $rewritten = $walkNode($child);
                        if ($rewritten === null) {
                            return null; // propagate violation up.
                        }
                        $rewrittenChildren[] = $rewritten;
                    }
                    $node[$slot] = $rewrittenChildren;
                }

                return $node;
            };

            $rewrittenBlocks = [];
            foreach ($rawBlocks as $topNode) {
                if (!is_array($topNode)) {
                    $rewrittenBlocks[] = $topNode;
                    continue;
                }
                $rewritten = $walkNode($topNode);
                if ($rewritten === null) {
                    // A block referenced a route this plugin does not own, or one
                    // whose permission does not match — drop the feature fail-closed.
                    return $drop(
                        $dropReason ?? "data-bound block source '{$dropSource}' is not a GET route this plugin registered",
                        $id
                    );
                }
                $rewrittenBlocks[] = $rewritten;
            }
            $rawBlocks = $rewrittenBlocks;

            $blocks = $rawBlocks;
        }

        // Optional presentation fields: type-checked fail-closed (a mistyped
        // declaration is a bug worth surfacing, not silently defaulting).
        $icon = $descriptor['icon'] ?? null;
        if ($icon !== null && !is_string($icon)) {
            return $drop('icon must be a string when present', $id);
        }
        $group = $descriptor['group'] ?? 'plugins';
        if (!is_string($group) || $group === '') {
            return $drop('group must be a non-empty string when present', $id);
        }
        $order = $descriptor['order'] ?? 100;
        if (!is_int($order)) {
            return $drop('order must be an integer when present', $id);
        }

        // #2864: a blocks screen prints as a dated PDF snapshot unless its
        // plugin says `printable => false`, and on the paper it names
        // (`printOrientation`, portrait by default). Type-checked fail-closed
        // like the presentation fields above; meaningless on other screens.
        $printable = $descriptor['printable'] ?? true;
        if (!is_bool($printable)) {
            return $drop('printable must be true or false when present', $id);
        }
        $printOrientation = $descriptor['printOrientation'] ?? 'portrait';
        if ($printOrientation !== 'portrait' && $printOrientation !== 'landscape') {
            return $drop("printOrientation must be 'portrait' or 'landscape' when present", $id);
        }

        // #2888: `nav: false` keeps a screen out of every menu (and so out of
        // the palette's pages, which read the nav). It stays routable at
        // /admin/x/{id}, listed by /api/frontend/features and gated by its
        // permission: a record screen opened from a list, not a destination.
        $nav = $descriptor['nav'] ?? true;
        if (!is_bool($nav)) {
            return $drop('nav must be a boolean when present', $id);
        }

        // #2887: `navGroup` names this feature's `group` for the menus — a
        // bilingual heading, and the core group it follows — so a plugin that
        // is the product a workspace runs is not a block of English headings
        // under Settings. One feature per group is enough; the first declared
        // wins (PluginNavigationBridge).
        $navGroup = $descriptor['navGroup'] ?? null;
        if ($navGroup !== null) {
            if (!is_array($navGroup)) {
                return $drop('navGroup must be an object when present', $id);
            }
            $groupLabel = $navGroup['label'] ?? null;
            $groupLabelEn = BlockText::isLocalized($groupLabel)
                ? LocalizedText::resolve($groupLabel, 'en')
                : $groupLabel;
            if (!is_string($groupLabelEn) || trim($groupLabelEn) === '') {
                return $drop('navGroup.label must be a non-empty string or {en, ar}', $id);
            }
            $after = $navGroup['after'] ?? null;
            if ($after !== null && (!is_string($after) || $after === '')) {
                return $drop('navGroup.after must be a group id when present', $id);
            }
            $navGroup = ['label' => $groupLabel, 'after' => $after];
        }

        // `count`: the plugin's own GET route that says how much waits behind
        // this screen, shown beside its menu entry. Owned and gated exactly like
        // embed.path, so a count can't tell more than the screen itself.
        // Written as a customer screen writes its own.
        $count = $descriptor['count'] ?? null;
        if ($count !== null) {
            $count = is_array($count) ? ($count['apiPath'] ?? null) : null;
            if (!is_string($count) || !str_starts_with($count, '/api/') || str_contains($count, '{')) {
                return $drop("count.apiPath must be a route starting with '/api/', without parameters, when count is present", $id);
            }
            if (!array_key_exists($count, $registeredGetRoutes)) {
                return $drop("count '{$count}' is not a GET route this plugin registered", $id);
            }
            if ($registeredGetRoutes[$count] !== $permission) {
                return $drop("count '{$count}' route requiredPermission does not match the descriptor's '{$permission}'", $id);
            }
            $count = $this->router->versionedPath($count);
        }

        // (d) cross-plugin id uniqueness: first claimant (discovery order)
        // wins; re-claiming one's own id (re-enable) is idempotent.
        $claimant = $this->claimedFeatureIds[$id] ?? null;
        if ($claimant !== null && $claimant !== $pluginKey) {
            return $drop("id '{$id}' is already claimed by plugin {$claimant} (first wins)", $id);
        }
        $this->claimedFeatureIds[$id] = $pluginKey;

        $normalized = [
            'id' => $id,
            'plugin' => $pluginName,
            'label' => $servedLabel,
            'icon' => $icon,
            'group' => $group,
            'order' => $order,
            'screen' => $screen,
            'resource' => $resource,
            'action' => $action,
            'embed' => $embed,
            'requiredPermission' => $permission,
        ];

        // A `screen:'blocks'` feature carries its validated tree under 'blocks';
        // every other screen omits the key so the existing contract is unchanged.
        if ($blocks !== null) {
            $normalized['blocks'] = $blocks;
            $normalized['print'] = ['printable' => $printable, 'orientation' => $printOrientation];
        }

        // Served only when declared, so a descriptor that says neither keeps
        // exactly the shape it had (#2887, #2888).
        if ($nav === false) {
            $normalized['nav'] = false;
        }
        if ($navGroup !== null) {
            $normalized['navGroup'] = $navGroup;
        }
        if ($count !== null) {
            $normalized['count'] = ['apiPath' => $count];
        }

        return $normalized;
    }

    /**
     * Get every active plugin's validated frontend feature descriptors (WC-169).
     *
     * Flat list across plugins, each entry carrying its owning plugin's name
     * under 'plugin'. Plugins that are administratively disabled, auto-failed,
     * or otherwise not in the active lifecycle state contribute NOTHING — the
     * features reappear when the plugin is re-enabled.
     *
     * @return list<array<string, mixed>> The exposed descriptors.
     */
    public function getFrontendFeatures(): array
    {
        $features = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }

            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            if ($this->isOffForWorkspace($pluginKey)) {
                continue;
            }

            // A paid plugin in grace or read-only says so on its own screens
            // (WHIT-1127); the people using it are rarely the ones who buy it.
            $access = $this->screenAccessNote($info['plugin']->getName());

            foreach ($info['frontendFeatures'] as $feature) {
                if ($access !== null) {
                    $feature['pluginAccess'] = $access;
                }
                $features[] = $feature;
            }
        }

        return $features;
    }

    /**
     * The route namespace a loaded plugin's routes are registered under
     * (`Router` `namespacePrefix`), by the plugin's name; null when no loaded
     * plugin has that name. WHIT-1608 reads it to tell a plugin's own routes.
     */
    public function namespaceOf(string $pluginName): ?string
    {
        foreach ($this->registeredPlugins as $info) {
            if ($info['plugin']->getName() === $pluginName) {
                return (string) $info['namespacePrefix'];
            }
        }

        return null;
    }

    /**
     * The plugins whose screens, jobs and events a workspace's apps may list as
     * modules (WHIT-1608): active, not turned off by the operator, and on for
     * the workspace (read-only still shows, as their screens do). The same
     * filter {@see getFrontendFeatures()} applies, in load order.
     *
     * @return list<PluginInterface>
     */
    public function getPluginsOnForWorkspace(?int $tenantId = null): array
    {
        $plugins = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }
            if ($this->isOffForWorkspace($pluginKey, $tenantId)) {
                continue;
            }
            $plugins[] = $info['plugin'];
        }

        return $plugins;
    }

    /**
     * Every active plugin's validated home card (SDK 1.62, WHIT-872), in load order.
     * A plugin that is disabled or failed contributes none, so its card goes on the
     * next request and comes back when it does.
     *
     * @return list<array{plugin: string, permission: string, source: string, label: array{en: string, ar: string}, caption?: array{en: string, ar: string}, screen?: string, icon?: string}>
     */
    public function getHomeCards(): array
    {
        $cards = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }

            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            if ($this->isOffForWorkspace($pluginKey)) {
                continue;
            }

            if ($info['homeCard'] !== null) {
                $cards[] = $info['homeCard'];
            }
        }

        /** @var list<array{plugin: string, permission: string, source: string, label: array{en: string, ar: string}, caption?: array{en: string, ar: string}, screen?: string, icon?: string}> */
        return $cards;
    }

    /**
     * Every frontend feature descriptor that was REFUSED, and why (#953).
     *
     * The mirror image of {@see getFrontendFeatures()}, and gated identically:
     * a plugin that is administratively disabled or not in the active lifecycle
     * state contributes nothing, so this never reports screens the operator
     * already knows are switched off.
     *
     * A dropped descriptor is a defect in the plugin's declaration, not a
     * per-caller decision, so the list is the same for everyone. Deciding WHO
     * may read it is the caller's business — {@see \Whity\Api\FrontendFeaturesApiHandler}
     * serves it only to a plugin administrator — because the reasons quote
     * route paths and permission names, which are diagnostics for whoever can
     * fix the plugin and noise to everybody else.
     *
     * @return list<array{plugin: string, featureId: string|null, reason: string}>
     */
    public function getDroppedFrontendFeatures(): array
    {
        $dropped = [];
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }

            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            foreach ($info['droppedFrontendFeatures'] as $entry) {
                $dropped[] = $entry;
            }
        }

        return $dropped;
    }

    /**
     * Get the active theme-override route descriptor, if any plugin
     * contributes one (WC-242).
     *
     * First-registration-wins across plugins (same convention as frontend
     * feature ids / MCP prompt names): only ONE plugin's route is ever
     * returned. A plugin that is administratively disabled, auto-failed, or
     * otherwise not in the active lifecycle state contributes nothing.
     *
     * @return array{plugin: string, path: string, requiredPermission: ?string, handler: callable}|null
     */
    public function getThemeOverrideRoute(): ?array
    {
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if (isset($this->administrativelyDisabled[$pluginKey])) {
                continue;
            }

            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle === null || !$lifecycle->isActive()) {
                continue;
            }

            if ($info['themeOverrideRoute'] !== null) {
                return $info['themeOverrideRoute'];
            }
        }

        return null;
    }

    /**
     * Log a warning through the wired logger, falling back to error_log.
     *
     * @param string $message The warning message.
     * @return void
     */
    private function logWarning(string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->warning($message);
        } else {
            error_log($message);
        }
    }

    /** The answer of a plugin's route that may not run in this workspace, or null when it may. */
    private function accessRefusal(string $pluginKey, string $method, ?int $tenantId = null): ?Response
    {
        // Off for this workspace (WHIT-1122): it isn't there at all. The
        // answer is the same as for a route that doesn't exist, so a
        // workspace can't learn what another workspace has turned on.
        if ($this->isOffForWorkspace($pluginKey, $tenantId)) {
            return Response::error('Not Found', 404, ['reason' => 'plugin_off']);
        }

        // Read-only after paid access ended (WHIT-1125): reads keep
        // working, nothing can be changed until access is back.
        if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)
            && $this->workspaceActivation !== null
            && ($plugin = $this->registeredPlugins[$pluginKey]['plugin'] ?? null) !== null
            && $this->workspaceActivation->stateFor($plugin->getName(), $tenantId)['state'] === \Whity\Core\Plugin\Workspace\CodePluginActivation::STATE_READ_ONLY
        ) {
            return Response::error('This plugin is read-only until its access is renewed', 402, ['reason' => 'plugin_read_only']);
        }

        return null;
    }

    public function routeRefusal(?string $namespacePrefix, string $method, ?int $tenantId = null): ?Response
    {
        if ($namespacePrefix === null || $namespacePrefix === '') {
            return null;
        }
        foreach ($this->registeredPlugins as $pluginKey => $info) {
            if ($info['namespacePrefix'] === $namespacePrefix) {
                return $this->accessRefusal($pluginKey, $method, $tenantId);
            }
        }

        return null;
    }

    /**
     * Wrap a plugin route handler in a per-plugin error boundary.
     *
     * The returned closure has the same calling convention the kernel uses
     * (Request, params) so it can be registered transparently in place of the
     * raw handler. It:
     *  - short-circuits with a safe 503 when the plugin is already failed;
     *  - catches any Throwable, logs it (structured, with stack trace and
     *    tenant_id), records the error against the plugin's lifecycle, and
     *    returns a safe 500 without leaking the exception to the client;
     *  - resets the consecutive-error counter on a successful invocation.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param callable $handler The raw plugin route handler.
     * @return callable(Request, array<string, string>): Response
     */
    private function wrapHandler(string $pluginKey, callable $handler, bool $public = false, bool $publicForm = false, bool $publicRead = false, bool $service = false, bool $customer = false, bool $publicWebhook = false, bool $publicToken = false): callable
    {
        return function (Request $request, array $params = []) use ($pluginKey, $handler, $public, $publicForm, $publicRead, $service, $customer, $publicWebhook, $publicToken): Response {
            // SDK 1.174 (WHIT-1424): the customer area's token opens only
            // customer routes; on one, who the customer is goes on the request.
            if ($request instanceof \Whity\Core\Request) {
                $refused = \Whity\Core\Plugin\PluginCustomerRoutes::guard($request, $customer);
                if ($refused !== null) {
                    return $refused;
                }
            }
            // Defence in depth: a service route runs only once the tenant
            // isolation middleware has verified a service token and attached the call.
            if ($service && \Whity\Sdk\Http\ServiceCall::from($request) === null) {
                return Response::error('Not Found', 404);
            }
            // A public form's handler never runs on a request the gate didn't pass,
            // however that request got here (WHIT-906).
            if ($publicForm && \Whity\Sdk\Http\PublicForm::from($request) === null) {
                return Response::error('Not Found', 404);
            }
            // The same for a public read (WHIT-704), which also covers reads the
            // operator hasn't switched on: the gate then passes nothing.
            if ($publicRead && \Whity\Sdk\Http\PublicRead::from($request) === null) {
                return Response::error('Not Found', 404);
            }
            // And for a workspace webhook (WHIT-1579): without the gate's resolved
            // key there is no workspace to run it for, so it never runs.
            if ($publicWebhook && \Whity\Sdk\Http\PublicWebhook::from($request) === null) {
                return Response::error('Not Found', 404);
            }
            // And for a sign-in exchange (WHIT-1810), which only its own gate opens.
            if ($publicToken && $request->getAttribute(\Whity\Core\Plugin\PluginPublicRoutes::TOKEN_ATTRIBUTE) !== true) {
                return Response::error('Not Found', 404);
            }

            $lifecycle = $this->lifecycles[$pluginKey] ?? null;

            if ($lifecycle !== null && $lifecycle->isFailed()) {
                return Response::error('Plugin temporarily unavailable', 503);
            }

            $refused = $this->accessRefusal($pluginKey, $request->getMethod());
            if ($refused !== null) {
                return $refused;
            }

            try {
                $result = $handler($request, $params);

                // A plugin that does not return a Response is misbehaving; treat
                // it as a failure rather than letting a bad value escape.
                if (!$result instanceof Response) {
                    throw new \UnexpectedValueException(
                        'Plugin handler did not return a Response instance'
                    );
                }

                $lifecycle?->recordSuccess();

                return $result;
            } catch (Throwable $e) {
                if (self::needsWorkspace($e)) {
                    return Response::error(
                        $request->getLanguage() === 'ar' ? 'افتح هذا في مساحة عمل.' : 'Open this in a workspace.',
                        409,
                        ['reason' => 'workspace_needed']
                    )->withHeaders(['X-Whity-Workspace-Needed' => '1']);
                }
                // The kernel puts this 500 on the operator's error list; this is its cause.
                if (!$publicToken) {
                    \Whity\Core\Log\ScrubbedErrorLog::remember($e);
                }
                // A PUBLIC route's failures do not count toward quarantine: an
                // anonymous caller must not be able to switch a plugin off by
                // sending it input it throws on (WHIT-671).
                $this->handlePluginThrowable($pluginKey, $e, $publicToken ? 'sign-in exchange' : 'route handler', !$public, $publicToken, listed: true);
                return $this->pluginFault($request);
            }
        };
    }

    /**
     * Wrap a plugin hook callback in a per-plugin error boundary.
     *
     * A throwing hook callback is isolated so the surrounding dispatch loop
     * continues. On error the original data is returned unchanged so the failing
     * listener cannot corrupt the pipeline.
     *
     * ONE exception crosses the boundary: {@see HookVetoException} (WC-713).
     * The isolation above is what makes a broken plugin survivable, but it also
     * meant a plugin could never say "do not do this" — its objection was logged
     * and the host carried on regardless. That is exactly wrong for the
     * `*.deleting` / `*.deleted` cleanup hooks, where the plugin owns rows the
     * core knows nothing about and has no foreign key to protect them. So a veto
     * is re-thrown for the dispatching handler to act on (it rolls the delete
     * back and answers 409), while every other Throwable stays isolated as
     * before. The lifecycle error counter is deliberately NOT ticked for a veto:
     * it is a deliberate, correct signal from a HEALTHY plugin, not a fault, and
     * counting it would show the operator a faulty plugin for
     * doing its job.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param callable $callback The raw hook callback.
     * @param string|null $refuse The event's name when it is one of
     *        {@see REFUSES_WHEN_BROKEN}: a fault then vetoes it. It isn't counted
     *        as the plugin's error, because what the plugin is given there
     *        comes from another workspace.
     * @param bool $undoes The event is one of {@see UNDONE_WHEN_BROKEN}: a fault
     *        goes on to the dispatcher, which takes the delete back.
     * @return callable(array<mixed>, array<mixed>): array<mixed>
     */
    private function wrapHookCallback(string $pluginKey, callable $callback, ?string $refuse = null, bool $undoes = false): callable
    {
        return function (array $data, array $context = []) use ($pluginKey, $callback, $refuse, $undoes): array {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;

            if ($lifecycle !== null && $lifecycle->isFailed() && !$this->isPausedForWorkspace($pluginKey, self::hookTenant($context))) {
                return $refuse === null ? $data : throw self::brokenCheck($refuse);
            }

            // Off for the workspace this event belongs to (WHIT-1123): the
            // listener doesn't run, and the data passes through unchanged.
            if ($this->isPausedForWorkspace($pluginKey, self::hookTenant($context))) {
                return $data;
            }

            try {
                $result = $this->guarded(static fn (): mixed => $callback($data, $context));
                $lifecycle?->recordSuccess();
                return is_array($result) ? $result : $data;
            } catch (HookVetoException $e) {
                // A successful, intentional objection — the plugin ran fine.
                $lifecycle?->recordSuccess();
                $this->logVeto($pluginKey, $e);
                throw $e;
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'hook callback', $refuse === null);
                if ($undoes) {
                    throw $e;
                }
                return $refuse === null ? $data : throw self::brokenCheck($refuse);
            }
        };
    }

    /**
     * A plugin's listener as the relay runs it, for a queued event (#3445).
     *
     * Nothing waits for a queued event, so an error doesn't need hiding: it goes
     * on to the relay, which tries this listener again later. So does the event
     * of a plugin that is marked failed. Of the tries for one event only the
     * first counts among the plugin's errors.
     *
     * @return \Closure(array<mixed>, array<mixed>, bool): void
     */
    private function wrapQueuedCallback(string $pluginKey, callable $callback, bool $observe): \Closure
    {
        return function (array $data, array $context, bool $firstTry) use ($pluginKey, $callback, $observe): void {
            // Off for this workspace: it isn't owed the event.
            if ($this->isPausedForWorkspace($pluginKey, self::hookTenant($context))) {
                return;
            }
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;
            if ($lifecycle !== null && $lifecycle->isFailed()) {
                throw new \RuntimeException('The plugin is marked as failed, so its listeners do not run.');
            }
            try {
                $this->guarded(static fn (): mixed => $callback($data, $context));
                $lifecycle?->recordSuccess();
            } catch (HookVetoException $e) {
                $lifecycle?->recordSuccess();
                $this->logVeto($pluginKey, $e);
                if (!$observe) {
                    throw $e;
                }
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'hook callback', $firstTry);
                throw $e;
            }
        };
    }

    /** @param \Closure(): ?\PDO $connection the connection plugins' listeners write to */
    public function setListenerConnection(\Closure $connection): void
    {
        $this->listenerConnection = $connection;
    }

    /**
     * Runs a listener so that its failed statement costs core nothing (#3446).
     * Inside a transaction PostgreSQL refuses everything after a statement that
     * failed, and the commit then quietly keeps nothing. A savepoint limits that
     * to what the listener itself did.
     *
     * @param \Closure(): mixed $listener
     */
    private function guarded(\Closure $listener): mixed
    {
        $pdo = $this->listenerConnection === null ? null : ($this->listenerConnection)();
        if ($pdo === null || !$pdo->inTransaction()) {
            return $listener();
        }
        $name = 'plugin_listener_' . ++$this->savepoints;
        $pdo->exec('SAVEPOINT ' . $name);
        try {
            $result = $listener();
            if (self::stillOpen($pdo)) {
                // Fails when the listener caught its own failed statement and went on.
                $pdo->exec('RELEASE SAVEPOINT ' . $name);
            }

            return $result;
        } catch (Throwable $e) {
            if (self::stillOpen($pdo)) {
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
                    $pdo->exec('RELEASE SAVEPOINT ' . $name);
                } catch (\PDOException) {
                    // The listener ended core's transaction and opened one of its own.
                }
            }
            throw $e;
        }
    }

    /**
     * A listener can have ended the transaction meanwhile.
     *
     * @phpstan-impure
     */
    private static function stillOpen(\PDO $pdo): bool
    {
        return $pdo->inTransaction();
    }

    private static function brokenCheck(string $event): HookVetoException
    {
        return new HookVetoException($event, 'A plugin that checks this is not working right now. Try again later.');
    }

    /**
     * The error boundary for an observe-only listener (SDK 1.89).
     *
     * The wrapper returns nothing, so the hook manager keeps the payload it
     * already has, and the listener only ever holds this call's own copy, even
     * if it takes the array by reference. A veto does not cross this boundary:
     * a listener that asked not to affect the operation cannot stop it. That is
     * a mistake in the plugin rather than a fault at run time, so it is logged
     * and does not count as the plugin's error.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param callable $callback The raw hook callback.
     * @return callable(array<mixed>, array<mixed>): void
     */
    private function wrapObserveOnlyCallback(string $pluginKey, callable $callback): callable
    {
        return function (array $data, array $context = []) use ($pluginKey, $callback): void {
            $lifecycle = $this->lifecycles[$pluginKey] ?? null;

            if ($lifecycle !== null && $lifecycle->isFailed()) {
                return;
            }

            if ($this->isPausedForWorkspace($pluginKey, self::hookTenant($context))) {
                return;
            }

            try {
                $this->guarded(static fn (): mixed => $callback($data, $context));
                $lifecycle?->recordSuccess();
            } catch (HookVetoException $e) {
                $lifecycle?->recordSuccess();
                $this->logWarning(sprintf(
                    'Plugin "%s" threw a veto from an observe-only listener on "%s"; it was ignored.',
                    $pluginKey,
                    $e->eventName()
                ));
            } catch (Throwable $e) {
                $this->handlePluginThrowable($pluginKey, $e, 'hook callback');
            }
        };
    }

    /**
     * The workspace a hook event belongs to: the event's own `tenant_id` when
     * it names one (a job or a CLI run has no request workspace), else the
     * current request's.
     *
     * @param array<mixed> $context
     */
    private static function hookTenant(array $context): ?int
    {
        $tenant = $context['tenant_id'] ?? null;

        return is_int($tenant) ? $tenant : \Whity\Core\Tenant\TenantContext::getTenantId();
    }

    /**
     * Record a plugin's deliberate veto (WC-713).
     *
     * Logged at INFO, not ERROR: nothing malfunctioned — a plugin exercised the
     * one sanctioned way to stop a core operation, and the dispatching handler
     * turns it into a clean 409. It is still worth a line, because "why did that
     * delete refuse?" is otherwise invisible to an operator.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param HookVetoException $e The veto raised by the plugin.
     * @return void
     */
    private function logVeto(string $pluginKey, HookVetoException $e): void
    {
        $message = sprintf(
            'Plugin "%s" vetoed "%s": %s',
            $pluginKey,
            $e->eventName(),
            $e->reason()
        );

        if ($this->logger !== null) {
            $this->logger->info($message, [
                'plugin' => $pluginKey,
                'event' => $e->eventName(),
                'reason' => $e->reason(),
                'tenant_id' => TenantContext::getTenantId(),
            ]);
        } else {
            error_log($message);
        }
    }

    /** @var (\Closure(): bool)|null Whether a failed page reaches the operator's error list. */
    private ?\Closure $faultsAreCollected = null;

    /** @param \Closure(): bool $collected Asked only when a plugin page fails. */
    public function setFaultsAreCollected(\Closure $collected): void
    {
        $this->faultsAreCollected = $collected;
    }

    /** What the person sees when a plugin page breaks (WHIT-1999). "We've been told" only where it's true. */
    private function pluginFault(\Whity\Sdk\Http\Request $request): Response
    {
        $told = $this->faultsAreCollected !== null && ($this->faultsAreCollected)();
        $words = $request->getLanguage() === 'ar'
            ? ['في هذه الصفحة مشكلة.', 'وصلنا إشعار بها.', 'حاول مجددًا بعد قليل.']
            : ['This page has a problem.', "We've been told.", 'Try again in a moment.'];
        if (!$told) {
            unset($words[1]);
        }

        return Response::error(implode(' ', $words), 500, ['reason' => \Whity\Core\Observability\ErrorReference::PLUGIN_FAULT]);
    }

    /** How many different faults this process remembers having reported. */
    private const REPORTED_FAULTS = 100;

    /** @var array<string, int> When each fault was last put on the error list. */
    private array $reportedFaults = [];

    /** @var list<array{error: Throwable, workspace: int|null}> */
    private array $faultsToReport = [];

    /**
     * What broke outside a route's own answer (a hook, the brand, the menu) since
     * the last call, for the operator's error list (WHIT-1994). Taken when the
     * request is over, so nothing is written inside the host's transaction.
     *
     * @return list<array{error: Throwable, workspace: int|null}>
     */
    public function takeFaults(): array
    {
        [$faults, $this->faultsToReport] = [$this->faultsToReport, []];

        return $faults;
    }

    /** Such code can run at every request, so the same fault is kept once an hour. */
    private function keepForErrorList(string $fault, Throwable $e): void
    {
        if (($this->reportedFaults[$fault] ?? 0) > time() - 3600) {
            return;
        }
        unset($this->reportedFaults[$fault]);
        $this->reportedFaults = array_slice($this->reportedFaults, 1 - self::REPORTED_FAULTS, null, true) + [$fault => time()];
        // A process that never takes them (a command) keeps only the last few.
        $this->faultsToReport = [...array_slice($this->faultsToReport, -9), ['error' => $e, 'workspace' => TenantContext::getTenantId()]];
    }

    /**
     * Did the plugin fail only because this call has no workspace? The System
     * workspace (0) is for running Whity and holds no plugin's records, so it is
     * the wrong place to be, not a fault of the plugin (WHIT-1994).
     */
    private static function needsWorkspace(Throwable $e): bool
    {
        return (TenantContext::getTenantId() ?? 0) <= 0
            && ($e instanceof \Whity\Core\Plugin\NeedsWorkspace
                || ($e instanceof \Whity\Sdk\SdkException && property_exists($e, 'reason') && $e->reason === 'no_workspace'));
    }

    /**
     * Log and record a Throwable raised by a plugin invocation.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN).
     * @param Throwable $e The throwable raised by the plugin.
     * @param string $boundary Human-readable description of the boundary that caught it.
     * @param bool $listed Whether the error list gets it another way, as a route's 500 does.
     * @return void
     */
    private function handlePluginThrowable(string $pluginKey, Throwable $e, string $boundary, bool $countsTowardQuarantine = true, bool $secretInput = false, bool $listed = false): void
    {
        $lifecycle = $this->lifecycles[$pluginKey] ?? null;
        // A sign-in exchange (WHIT-1810): the message and the trace's arguments
        // can hold the one-time code or the token, so only where it broke is kept.
        if ($secretInput) {
            $this->logWarning(sprintf('Plugin "%s" threw %s in %s at %s:%d (details withheld)', $pluginKey, $e::class, $boundary, basename($e->getFile()), $e->getLine()));

            return;
        }
        if ($countsTowardQuarantine && !self::needsWorkspace($e)) {
            $lifecycle?->recordError($e);
        }
        if (!$listed && !self::needsWorkspace($e)) {
            $this->keepForErrorList($pluginKey . '|' . $boundary . '|' . $e->getFile() . ':' . $e->getLine(), $e);
        }

        $context = [
            'plugin' => $pluginKey,
            'boundary' => $boundary,
            'tenant_id' => TenantContext::getTenantId(),
            'exception' => $e::class,
            'trace' => $e->getTraceAsString(),
            'consecutive_errors' => $lifecycle?->getConsecutiveErrors() ?? 0,
            'state' => $lifecycle?->getState()->value,
        ];

        $message = sprintf(
            'Plugin "%s" threw in %s: %s',
            $pluginKey,
            $boundary,
            $e->getMessage()
        );

        if ($this->logger !== null) {
            $this->logger->error($message, $context);
        } else {
            error_log($message . ' ' . $e->getTraceAsString());
        }
    }

    /**
     * Helper to register a hook subscription
     *
     * Each plugin callback is wrapped in a per-plugin error boundary before being
     * handed to the HookManager. The returned callables are the wrapped versions,
     * so the registration bookkeeping records exactly what was subscribed and can
     * unsubscribe it cleanly on a later reload/removal.
     *
     * @param string $pluginKey The plugin's stable identity (original FQCN)
     * @param string $eventName Event name
     * @param mixed $hookData Callback or structured configuration
     * @return array<callable> The callbacks that were registered
     */
    private function registerHook(string $pluginKey, string $eventName, mixed $hookData): array
    {
        if ($this->hookManager === null) {
            return [];
        }

        $registered = [];

        $hooks = $this->hookManager;
        $subscribe = function (callable $callback, int $priority = 10, bool $observe = false) use ($hooks, $pluginKey, $eventName, &$registered): void {
            $wrapped = $observe
                ? $this->wrapObserveOnlyCallback($pluginKey, $callback)
                : $this->wrapHookCallback($pluginKey, $callback, in_array($eventName, self::REFUSES_WHEN_BROKEN, true) ? $eventName : null, in_array($eventName, self::UNDONE_WHEN_BROKEN, true));
            $hooks->listen($eventName, $wrapped, $priority, [
                // The method, never the class: a reload gives the class a new name.
                $pluginKey . (is_array($callback) ? '::' . $callback[1] : ''),
                $this->wrapQueuedCallback($pluginKey, $callback, $observe),
            ]);
            $registered[] = $wrapped;
        };

        if (is_callable($hookData)) {
            $subscribe($hookData);
        } elseif (is_array($hookData)) {
            // Check if it is a single structured subscription with a callback
            if (isset($hookData['callback']) && is_callable($hookData['callback'])) {
                $subscribe($hookData['callback'], $hookData['priority'] ?? 10, ($hookData['observe'] ?? false) === true);
            } else {
                // Check if it is a list of callbacks/subscriptions
                foreach ($hookData as $sub) {
                    if (is_array($sub) && isset($sub['callback']) && is_callable($sub['callback'])) {
                        $subscribe($sub['callback'], $sub['priority'] ?? 10, ($sub['observe'] ?? false) === true);
                    } elseif (is_callable($sub)) {
                        $subscribe($sub);
                    }
                }
            }
        }

        return $registered;
    }


    /**
     * Load plugin manifest from cache file
     *
     * The manifest is trusted only when its stored filesystem fingerprint still
     * matches the current plugin tree (WC-213). The fingerprint maps each plugin
     * file path to a "mtime:size" signature (see {@see computeFingerprint()}), so
     * any added, removed, or in-place-modified file — even one keeping the same
     * path and an already-loaded class — perturbs the signature and invalidates
     * the cache. A manifest predating WC-213 (no `fingerprint` key, or the wrong
     * shape) is likewise treated as a miss so a previous worker/deploy's
     * fingerprint-less manifest cannot be trusted on a cold-boot worker. On any
     * miss this returns null and {@see discover()} falls through to a full
     * filesystem rescan (which rebuilds and re-saves a fresh-fingerprint
     * manifest). The per-entry file_exists/class_exists/interface checks in
     * discover() remain as a secondary guard.
     *
     * @return array<string, string>|null List of plugin classes and files, or null if cache miss/disabled
     */
    private function loadManifest(): ?array
    {
        if ($this->cacheFile && file_exists($this->cacheFile)) {
            try {
                $content = file_get_contents($this->cacheFile);
                if ($content !== false) {
                    $manifest = json_decode($content, true);
                    if (
                        is_array($manifest)
                        && isset($manifest['plugins'], $manifest['fingerprint'])
                        && is_array($manifest['plugins'])
                        && is_array($manifest['fingerprint'])
                        && $manifest['fingerprint'] === $this->computeFingerprint()
                    ) {
                        /** @var array<string, string> $plugins */
                        $plugins = $manifest['plugins'];
                        return $plugins;
                    }
                }
            } catch (\Throwable $e) {
                if ($this->logger) {
                    $this->logger->warning("Failed to load plugin manifest: " . $e->getMessage());
                }
            }
        }
        return null;
    }

    /**
     * Save plugin manifest to cache file
     *
     * Persists the filesystem fingerprint alongside the FQCN -> path map so
     * {@see loadManifest()} can self-invalidate the cache when any plugin file is
     * added, removed, or modified in place (WC-213).
     *
     * The fingerprint is supplied by the caller rather than recomputed here: the
     * caller ({@see discover()}) captures it ONCE immediately before the scan that
     * built $pluginsData, so the persisted signature describes the same content
     * the scan saw. Recomputing it here would sample the tree at a later instant
     * and could persist a stale map beside a fresher signature (a TOCTOU race).
     *
     * @param array<string, string> $pluginsData List of plugin classes and files
     * @param array<string, string> $fingerprint Filesystem signature captured by the caller before the scan
     * @return void
     */
    private function saveManifest(array $pluginsData, array $fingerprint): void
    {
        if ($this->cacheFile) {
            try {
                $manifest = [
                    'scanned_at' => time(),
                    'fingerprint' => $fingerprint,
                    'plugins' => $pluginsData,
                ];
                $content = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if ($content !== false) {
                    // Ensure directory exists
                    $dir = dirname($this->cacheFile);
                    if (!is_dir($dir)) {
                        mkdir($dir, 0755, true);
                    }
                    file_put_contents($this->cacheFile, $content);
                }
            } catch (\Throwable $e) {
                if ($this->logger) {
                    $this->logger->warning("Failed to save plugin manifest: " . $e->getMessage());
                }
            }
        }
    }
}

