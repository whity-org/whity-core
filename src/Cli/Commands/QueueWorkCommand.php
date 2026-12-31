<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Cli\StopSignal;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\PluginJobs;
use Whity\Database\Database;

/**
 * `queue:work` — the durable-queue worker loop (WC-627 follow-up).
 *
 * Drives {@see JobRunner::processNext()} in a loop: reserve a runnable job,
 * restore its tenant, run its handler, record the outcome; sleep briefly when
 * the queue is empty; periodically reclaim lease-expired jobs from crashed
 * workers.
 *
 * SHUTDOWN SAFETY: on SIGTERM (`docker stop`, every deploy) the loop takes no
 * new job, finishes the one it has and ends ({@see StopSignal}); the Compose
 * service's `stop_grace_period` is the time it gets for that (WHIT-2033). It
 * also exits cleanly at a JOB BOUNDARY on any recycle trigger — `--max-jobs`,
 * `--max-runtime`, or the `--memory` ceiling — so a supervisor (docker
 * `restart: unless-stopped`) starts a fresh process, bounding memory growth in
 * the persistent worker. After a HARD kill mid-job the job's lease expires and
 * the job is `stopped` ({@see JobRepository::stopAbandoned()}): the operator decides.
 * While its worker lives, a job is never given to another one, however long it
 * takes ({@see JobRepository::hold()}).
 *
 * OUTGOING WEBHOOKS (WHIT-1505) have a queue of their own, the
 * `webhook_deliveries` table. Any worker sends one whenever it finds no job to
 * run. Where they need a worker to themselves, run one with `--queue=webhooks`:
 * no job is ever put there, so it only sends webhooks.
 *
 * `--once` drains all currently-due jobs then exits (cron-style / tests).
 *
 * No-arg constructable (Database::connect) so CliRunner + public/index.php can
 * dispatch it; deps are injectable for tests. Registered handlers come from the
 * JobRegistry: the default (no-arg) worker registers the core jobs via
 * {@see CoreJobs::register()} and the plugin-declared ones via
 * {@see PluginJobs::register()} so it can run both; a job whose name has no
 * registered handler is dead-lettered as "no handler".
 *
 * Discovering plugin handlers HERE, in the shipped worker, is the point: without
 * it a plugin's only option was to ship a `queue:work` of its own that
 * re-registered the core handlers alongside its own — an operator running one
 * worker process per plugin, each of them a place core's own queued work could
 * be silently duplicated or dropped.
 */
final class QueueWorkCommand implements CliCommand
{
    private JobRunner $runner;
    private JobRepository $repo;
    private LoggerInterface $logger;
    /** @var \Closure(int): void */
    private \Closure $sleeper;

    /** @var (\Closure(): bool)|null Sends one outgoing webhook that is due. */
    private ?\Closure $sendWebhook;

    /** @var (\Closure(): bool)|null whether the plugins changed since this worker loaded them (WHIT-2042) */
    private ?\Closure $outdated;

    /**
     * #2205: the worker's services hold the raw PDO, so `Database`'s own
     * connection lifetime never rotates it. The worker recycles instead once it
     * has run that long. Null: never, as when a test injects its own deps.
     */
    private ?int $connectionMaxAge = null;
    private ?Database $database = null;
    private readonly StopSignal $stop;

    /**
     * The connection wrapper a job may use: reset after each one, so what it lost ends with it (WHIT-2088).
     * It keeps its connection, and the worker ends at that one's age between two
     * jobs; never a second connection in the middle of one (WHIT-2122).
     */
    public function resetAfterEach(Database $database): void
    {
        $this->database = $database;
        $age = $database->getMaxLifetimeSeconds();
        if ($age > 0) {
            $this->connectionMaxAge = $age;
            $database->setMaxLifetimeSeconds(PHP_INT_MAX);
        }
    }

    public function recycleAfterConnectionAge(?int $seconds): void
    {
        $this->connectionMaxAge = $seconds;
    }

    /**
     * @param \Closure(int): void|null $sleeper Idle sleeper (seconds); default sleep(), a no-op in tests.
     * @param \Closure(): bool|null $sendWebhook Sends one outgoing webhook that is due; false when there is none.
     * @param \Closure(): bool|null $outdated Whether the plugins changed since they were loaded: the worker then ends.
     */
    public function __construct(
        ?JobRunner $runner = null,
        ?JobRepository $repo = null,
        ?LoggerInterface $logger = null,
        ?\Closure $sleeper = null,
        ?\Closure $sendWebhook = null,
        ?\Closure $outdated = null
    ) {
        // First of all: a container's main process ignores a signal nobody listens for.
        $this->stop = StopSignal::listen();
        $this->sendWebhook = $sendWebhook;
        $this->logger = $logger ?? new NullLogger();
        if ($repo === null || $runner === null) {
            // WHIT-1247: every host service a request has, a plugin's job has
            // too: the web kernel's wiring runs first, and what the worker
            // builds below is added on top (its own loader, job registry,
            // hook manager and document services replace the kernel's where
            // it registers them).
            // One connection for both, as in a request.
            $kernel = \Whity\Core\Kernel\HostKernel::boot();
            $database = $kernel['db'];
            $this->resetAfterEach($database);
            $pdo = $database->getPdo();
            // A plugin builds its own job handlers and resolves what they need
            // from the host service container — the documented data-access seam.
            // The worker is a bare CLI process that registers nothing, so without
            // this every plugin handler that touches the database would throw at
            // declaration time and be quarantined: the HTTP/CLI divergence this
            // codebase has already paid for more than once (#717, #724, #727).
            \Whity\register_service(Database::class, $database);

            // Everything a job does is audited, and until #935 none of it was.
            //
            // The worker builds its own loader, so the audit writer the HTTP and
            // CLI kernels subscribe was simply absent here: core CRUD driven by a
            // job dispatched into nothing, and a plugin's declared events did too.
            //
            // The manager is REGISTERED as a service as well as handed to the
            // loader. HookManager's constructor arguments are all optional, so a
            // handler resolving `\Whity\app(HookManager::class)` from a worker
            // that had not registered one got a freshly built manager with no
            // subscribers — a dispatch that succeeds, reaches nobody, and reports
            // nothing. Registering the wired instance makes the container answer
            // with the audited manager instead of improvising an unaudited one.
            $hookManager = new HookManager();
            $auditLogger = new AuditLogger($pdo, $this->logger, AuditOrigin::job());
            $auditLogger->subscribe($hookManager);
            \Whity\register_service(HookManager::class, $hookManager);
            // The plugins load further down; what needs them asks through this.
            $loaded = new class {
                public ?\Whity\Core\PluginLoader $loader = null;
            };
            $workerThemes = static fn (): array => $loaded->loader?->getPluginThemes() ?? [];
            $workerSkins = new \Whity\Core\Skin\SkinLibrary(static fn (?int $tenantId): array => $loaded->loader?->getPluginSkins($tenantId) ?? []);
            $workerBranding = \Whity\Core\Branding\BrandingService::forBackground($pdo, $workerThemes, $workerSkins);
            \Whity\Core\Plugin\HostPluginServices::register($pdo, $auditLogger, $this->logger, $workerThemes, $workerSkins);

            $repo ??= new JobRepository($pdo);
            $registry = new JobRegistry();
            // Pass the PDO so the internal notification-delivery job (+ its default
            // log transports) is registered and thus RUNNABLE by the worker.
            // The kernel's kinds of request, invoices and orders included, so the
            // daily email knows who sent each one (WHIT-2139).
            $routeSubjects = \Whity\app(\Whity\Core\Document\Routing\RouteSubjectRegistry::class);
            CoreJobs::register($registry, $pdo, null, $this->logger, $routeSubjects instanceof \Whity\Core\Document\Routing\RouteSubjectRegistry ? $routeSubjects : null, $workerBranding);
            // Core FIRST, then plugins: core owns the unprefixed `core.` names and
            // a plugin's are namespaced under its own plugin name, so the order is
            // not load-bearing for correctness — but it does mean a plugin that
            // fails to load never delays or displaces core's own work.
            // WHIT-742: automations and plugin jobs issue documents, so the
            // worker gets the same issuing service a request does. It is built
            // on the first issue: a worker that never issues needs neither the
            // render service nor storage.
            // A plugin's job may issue with no person where the workspace
            // allowed it (slice 3): which plugin a job is, and what it
            // declares, is the host's answer from the registry and loader.
            $jobPlugin = static function (string $job) use ($registry, $loaded): ?array {
                $plugin = $registry->sourceOf($job);
                $loader = $loaded->loader;
                if ($plugin === null || !$loader instanceof \Whity\Core\PluginLoader) {
                    return null;
                }
                foreach ($loader->getPlugins() as $candidate) {
                    if ($candidate->getName() === $plugin) {
                        return ['plugin' => $plugin, 'permissions' => array_values(array_filter($candidate->getPermissions(), 'is_string'))];
                    }
                }

                return null;
            };
            $documentRegistries = \Whity\Core\Document\Issuing\WorkerDocumentServices::register(
                $pdo,
                $hookManager,
                $_ENV,
                getenv('STORAGE_ROOT') ?: (dirname(__DIR__, 3) . '/storage'),
                $this->logger,
                $jobPlugin,
                $workerBranding,
            );
            // Messages (ADR 0016): the worker hands queued messages to their
            // channels. Core's email and web chat are built here; a plugin's
            // channel joins the same registry as the plugins load below.
            $messageChannels = new \Whity\Core\Messaging\MessageChannelRegistry();
            \Whity\register_service(\Whity\Core\Messaging\MessageChannelRegistry::class, $messageChannels);
            $workerSecrets = \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV);
            // With the plugins' declared settings in the catalogue (WHIT-1526): without
            // them a job reading its own setting was told it never declared it.
            $pluginSettings = new \Whity\Core\Settings\PluginSettingsRegistry($hookManager);
            \Whity\register_service(\Whity\Core\Settings\PluginSettingsRegistry::class, $pluginSettings);
            $settingsCatalog = new \Whity\Core\Settings\SettingsCatalog($pluginSettings);
            \Whity\register_service(\Whity\Core\Settings\SettingsCatalog::class, $settingsCatalog);
            $workerSettings = new \Whity\Core\Settings\SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo),
                $settingsCatalog,
                $hookManager,
            );
            // WHIT-1243: a plugin's job reads its own secrets and settings here
            // exactly as its routes do. The worker isn't a BaseCommand, so the
            // CLI kernel's bindings never reached it, and a job that read a
            // provider key (Whity Pay's daily renewals) found no store at all.
            \Whity\register_service(\Whity\Sdk\Secrets\PluginSecrets::class, new \Whity\Core\Plugin\HostPluginSecrets(
                $pdo,
                static fn (): \Whity\Core\Security\EncryptedSecretStore => $workerSecrets,
                $auditLogger,
            ));
            \Whity\register_service(\Whity\Sdk\Settings\PluginSettings::class, new \Whity\Core\Plugin\HostPluginSettings(
                $workerSettings,
                static fn (): array => $loaded->loader instanceof \Whity\Core\PluginLoader ? $loaded->loader->getPlugins() : [],
            ));
            $workerLogger = $this->logger;
            $workerMailer = new \Whity\Core\Mail\LazyMailer(static fn (): \Whity\Core\Mail\Mailer => \Whity\Core\Mail\MailerFactory::fromSettings(
                $workerSettings,
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                $workerSecrets,
                $workerLogger
            ), new \Whity\Core\Mail\MailFailures(new \Whity\Core\Settings\GlobalSettingsRepository($pdo)));
            // E2: the customer's email is the workspace's HTML card, in its brand.
            $workerSender = new \Whity\Core\Mail\BrandedEmailSender($workerMailer, new \Whity\Core\Mail\EmailLayout(), $workerSettings, $workerLogger);
            $workerSender->useGate(new \Whity\Core\Mail\EmailGate($workerSettings, $pdo));
            $workerSender->useBranding($workerBranding);
            $workerSender->useWorkspaceNames(new \Whity\Core\Document\Print\WorkspaceName($pdo));
            // WHIT-1072: a final document this worker's retry makes (FinaliseRouteJob)
            // announces document.finalised here, so the form-decision email goes from
            // here too. The shared store keeps it to one email per route and decision,
            // whichever process gets there first. Storage is built on first use.
            (new \Whity\Core\Form\FormDecisionEmail(
                $pdo,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                $workerSender,
                $workerSettings,
                \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
                static function (): ?\Whity\Core\Document\DocumentArtifactStore {
                    $parts = \Whity\app(\Whity\Core\Document\Issuing\WorkerDocumentParts::class);

                    return $parts instanceof \Whity\Core\Document\Issuing\WorkerDocumentParts
                        ? new \Whity\Core\Document\DocumentArtifactStore($parts->storage())
                        : null;
                },
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
            ))->subscribe($hookManager);
            // WHIT-1625: the last retry runs here, so staff are told from here too.
            (new \Whity\Core\Document\Routing\FinalDocumentFailedNotice(
                $pdo,
                new \Whity\Core\Notification\NotificationDispatcher(
                    new \Whity\Core\Notification\NotificationRepository($pdo),
                    \Whity\Core\Notification\CoreTransports::make($workerLogger, $workerSender, new \Whity\Core\Identity\ProfileEmailRepository($pdo)),
                    new \Whity\Core\Queue\QueueService($repo),
                    new \Whity\Core\Notification\DatabaseNotificationRenderer(new \Whity\Core\Notification\NotificationTemplateRepository($pdo)),
                    $workerLogger,
                    new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                    $auditLogger,
                    $workerSender->gate(),
                ),
                new \Whity\Core\Mail\WorkspaceRecipients(
                    $pdo,
                    new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): \PDO => $pdo), new \Whity\Core\RBAC\PermissionRegistry()),
                ),
            ))->subscribe($hookManager);
            $messaging =\Whity\Core\Messaging\CoreMessaging::build(
                $pdo,
                $messageChannels,
                $workerMailer,
                $workerSecrets,
                static fn (string $name, array $payload, array $opts): ?int => (new \Whity\Core\Queue\QueueService($repo))->dispatch($name, $payload, $opts),
                null,
                (string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''),
                $workerSender,
                \Whity\Core\Usage\UsageLedger::forDatabase($pdo),
            );
            \Whity\register_service(\Whity\Core\Messaging\MessagingService::class, $messaging);
            \Whity\register_service(\Whity\Sdk\Messaging\CustomerMessages::class, new \Whity\Core\Messaging\HostCustomerMessages(static fn (): \Whity\Core\Messaging\MessagingService => $messaging));
            $registry->register(
                \Whity\Core\Messaging\Jobs\DeliverMessageJob::NAME,
                new \Whity\Core\Messaging\Jobs\DeliverMessageJob(static fn (): \Whity\Core\Messaging\MessagingService => $messaging),
                false
            );
            // WHIT-2042: which plugins are on in which workspace, the web wiring's own
            // object: paid access, cash cover, the store licence and the kill list
            // count here exactly as in a request, for the plugins' hooks and jobs.
            $activation = $kernel['workspaceActivation'];
            $walletIssuers = new \Whity\Core\Loyalty\WalletIssuers();
            // WHIT-1511: what KPIs are counted from, plugins' metrics included once they load below.
            $metricRegistry = \Whity\Core\Goals\GoalsServices::metrics($pdo, $workerSettings);
            \Whity\register_service(\Whity\Core\Goals\MetricRegistry::class, $metricRegistry);
            $loaded->loader = PluginJobs::register($registry, null, $this->logger, $hookManager, $auditLogger, $documentRegistries, $messageChannels, static fn (string $name): bool => $activation->isKilled($name), $pluginSettings, $walletIssuers, $metricRegistry, $activation);
            $loaded->loader?->setListenerConnection(static fn (): \PDO => $pdo);
            // What a workspace still pays platforms ends before the workspace is deleted.
            \Whity\Core\Platform\VendorBilling::outsideTheApp($pdo, static fn (): array => $loaded->loader?->getPlugins() ?? [], $this->logger)->subscribe($hookManager);
            // WHIT-997 (SDK 1.83): runs the bulk issues Documents::issueMany() queued. Internal.
            $registry->register(
                \Whity\Core\Document\Issuing\IssueBatchJob::NAME,
                new \Whity\Core\Document\Issuing\IssueBatchJob(\Whity\app(\Whity\Core\Document\Issuing\BulkIssuing::class)),
                false
            );

            // WHIT-1583: one sync job of one connected product. The engine is the
            // web wiring's, which this worker boots, so it has the plugins' connectors.
            $registry->register(
                \Whity\Core\Connectors\ConnectorSyncJob::NAME,
                new \Whity\Core\Connectors\ConnectorSyncJob(static function (): \Whity\Core\Connectors\ConnectorSync {
                    $sync = \Whity\app(\Whity\Core\Connectors\ConnectorSync::class);
                    if (!$sync instanceof \Whity\Core\Connectors\ConnectorSync) {
                        throw new \RuntimeException('The connector sync is not registered in this worker.');
                    }

                    return $sync;
                }),
                false
            );

            // WHIT-2154: sends what an approval held for half an hour. Through the web
            // wiring's own handler, so every check of an approval is made again.
            $registry->register(
                \Whity\Core\Agent\HeldProposalJob::NAME,
                new \Whity\Core\Agent\HeldProposalJob(static function (int $tenantId, int $proposalId, string $until): string {
                    $approvals = \Whity\app(\Whity\Api\AgentProposalsApiHandler::class);
                    if (!$approvals instanceof \Whity\Api\AgentProposalsApiHandler) {
                        throw new \RuntimeException('The approvals are not registered in this worker.');
                    }

                    return $approvals->runHeld($tenantId, $proposalId, $until);
                }, new \Whity\Core\Queue\QueueService($repo)),
                false
            );
            // WHIT-2274: the questions assistants asked within half an hour, told together.
            $registry->register(
                \Whity\Core\Notification\AgentQuestionsTogetherJob::NAME,
                new \Whity\Core\Notification\AgentQuestionsTogetherJob(static function (int $tenantId, int $profileId): bool {
                    $notifier = \Whity\app(\Whity\Core\Notification\AgentQuestionNotifier::class);
                    if (!$notifier instanceof \Whity\Core\Notification\AgentQuestionNotifier) {
                        throw new \RuntimeException('The question notifications are not registered in this worker.');
                    }

                    return $notifier->together($tenantId, $profileId);
                }),
                false
            );
            $registry->register(
                \Whity\Core\Agent\HeldProposalSweepJob::NAME,
                new \Whity\Core\Agent\HeldProposalSweepJob(
                    static fn (): \Whity\Core\Agent\AgentProposalRepository => new \Whity\Core\Agent\AgentProposalRepository($pdo),
                    new \Whity\Core\Queue\QueueService($repo),
                    $workerLogger,
                ),
                false
            );

            // WHIT-921: tries a route's final document again while the render
            // service was down. Internal: never API-submittable.
            $registry->register(
                \Whity\Core\Document\Routing\Jobs\FinaliseRouteJob::NAME,
                new \Whity\Core\Document\Routing\Jobs\FinaliseRouteJob(
                    static function (): \Whity\Core\Document\Routing\RouteFinaliseService {
                        $finaliser = \Whity\app(\Whity\Core\Document\Routing\RouteFinaliser::class);
                        if (!$finaliser instanceof \Whity\Core\Document\Routing\RouteFinaliseService) {
                            throw new \RuntimeException('The route finaliser is not registered in this worker.');
                        }

                        return $finaliser;
                    }
                ),
                false
            );
            // WHIT-1367: makes the copies of workspaces their owners ask for, and
            // removes them after a week. Internal: only the owner's own route asks.
            $exportStorage = static function (): \Whity\Storage\StorageDriverInterface {
                $parts = \Whity\app(\Whity\Core\Document\Issuing\WorkerDocumentParts::class);
                if (!$parts instanceof \Whity\Core\Document\Issuing\WorkerDocumentParts) {
                    throw new \RuntimeException('The file storage is not registered in this worker.');
                }

                return $parts->storage();
            };
            $exportNotifier = new \Whity\Core\Tenant\Export\WorkspaceExportNotifier(
                $pdo,
                new \Whity\Core\Notification\NotificationDispatcher(
                    new \Whity\Core\Notification\NotificationRepository($pdo),
                    \Whity\Core\Notification\CoreTransports::make($workerLogger, $workerSender, new \Whity\Core\Identity\ProfileEmailRepository($pdo)),
                    new \Whity\Core\Queue\QueueService($repo),
                    null,
                    $workerLogger,
                    new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                    null,
                    $workerSender->gate(),
                ),
                \Whity\Core\Http\FrontendUrls::fromEnv(),
                $workerSender,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
            );
            $registry->register(
                \Whity\Core\Tenant\Export\WorkspaceExportJob::NAME,
                new \Whity\Core\Tenant\Export\WorkspaceExportJob(
                    $pdo,
                    $exportStorage,
                    // Those that are off for the workspace too: their data is still in it.
                    static fn (int $tenantId): array => (new \Whity\Core\Tenant\Export\ExportPlugins($pdo))->of(
                        $tenantId,
                        $loaded->loader instanceof \Whity\Core\PluginLoader ? $loaded->loader->getPlugins() : [],
                    ),
                    $workerSender->language(...),
                    $exportNotifier,
                ),
                false
            );
            $registry->register(
                \Whity\Core\Tenant\Export\WorkspaceExportsSweepJob::NAME,
                new \Whity\Core\Tenant\Export\WorkspaceExportsSweepJob(
                    new \Whity\Core\Tenant\Export\WorkspaceExports($pdo),
                    $exportStorage,
                    $exportNotifier,
                ),
                false
            );
            $deletionNotifier = new \Whity\Core\Tenant\Deletion\DeletionNotifier(
                $pdo,
                $workerSender,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                $workerSettings,
                \Whity\Core\Http\FrontendUrls::fromEnv(),
            );
            $registry->register(
                \Whity\Core\Tenant\Deletion\DeletionNoticeJob::NAME,
                new \Whity\Core\Tenant\Deletion\DeletionNoticeJob($pdo, $deletionNotifier),
                false
            );
            // WHIT-1368: deletes workspaces whose 14 days are over. Internal: only the scheduler asks.
            $registry->register(
                \Whity\Core\Tenant\Deletion\WorkspacePurgeJob::NAME,
                new \Whity\Core\Tenant\Deletion\WorkspacePurgeJob(static function () use ($pdo, $hookManager, $loaded, $auditLogger, $deletionNotifier): \Whity\Core\Tenant\Deletion\WorkspacePurge {
                    if (!$loaded->loader instanceof \Whity\Core\PluginLoader) {
                        throw new \RuntimeException('The plugins are not loaded, so nothing may be deleted.');
                    }

                    return \Whity\Core\Tenant\Deletion\WorkspacePurge::forInstallation($pdo, $hookManager, $loaded->loader->getPlugins(...), $auditLogger, notifier: $deletionNotifier);
                }),
                false
            );
            // S.7: ends the 30-day keep on uninstalled plugins. Internal: never API-submittable.
            $registry->register(
                \Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob::NAME,
                new \Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob($pdo, static fn (): ?\Whity\Core\PluginLoader => $loaded->loader, $auditLogger, $this->logger),
                false
            );
            // WHIT-1235: batches expiring and expired, told once each. Internal.
            $registry->register(
                \Whity\Core\Inventory\LotExpiryJob::NAME,
                new \Whity\Core\Inventory\LotExpiryJob(
                    new \Whity\Core\Inventory\LotService(
                        new \Whity\Core\Inventory\InventoryDb($pdo),
                        static fn (int $tenantId): array => $workerSettings->effective($tenantId),
                    ),
                    $hookManager,
                ),
                false
            );
            // WHIT-1522: stamps and points past their last day. Internal.
            $loyalty = \Whity\Core\Loyalty\Loyalty::of(
                new \Whity\Core\Inventory\InventoryDb($pdo),
                static fn (int $tenantId): string => (string) ($workerSettings->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'),
                $walletIssuers,
                new \Whity\Core\Queue\QueueService(new \Whity\Core\Queue\JobRepository($pdo)),
            );
            $registry->register(
                \Whity\Core\Loyalty\LoyaltyExpiryJob::NAME,
                new \Whity\Core\Loyalty\LoyaltyExpiryJob($loyalty->accounts),
                false
            );
            // WHIT-1525: the cards in customers' wallets show what they have now. Internal.
            $registry->register(
                \Whity\Core\Loyalty\LoyaltyWalletJob::NAME,
                new \Whity\Core\Loyalty\LoyaltyWalletJob($loyalty->wallets),
                false
            );
            // WHIT-1153: reminders before a cash payment's cover ends. Internal.
            $cashRecipients = new \Whity\Core\Mail\WorkspaceRecipients(
                $pdo,
                new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): \PDO => $pdo), new \Whity\Core\RBAC\PermissionRegistry()),
            );
            $registry->register(
                \Whity\Core\Billing\Cash\CashRemindersJob::NAME,
                new \Whity\Core\Billing\Cash\CashRemindersJob(
                    new \Whity\Core\Billing\Cash\CashPayments($pdo),
                    static function (int $tenantId, string $subject, \Whity\Core\Mail\EmailContent $content) use ($cashRecipients, $workerSender): int {
                        $sent = 0;
                        foreach ($cashRecipients->holding($tenantId, \Whity\Core\RBAC\CorePermissions::BILLING_PAY) as $address) {
                            // Whity's own email: the instance's brand (tenant 0).
                            $sent += $workerSender->send(0, $address, $subject, $content) ? 1 : 0;
                        }

                        return $sent;
                    },
                    static fn (int $tenantId): string => $workerSender->language($tenantId),
                    static function (string $planKey) use ($pdo): string {
                        $stmt = $pdo->prepare('SELECT name FROM plans WHERE plan_key = :k');
                        $stmt->execute([':k' => $planKey]);
                        $name = $stmt->fetchColumn();

                        return is_string($name) && $name !== '' ? $name : $planKey;
                    },
                    rtrim(\Whity\Core\Http\FrontendUrls::fromEnv()->base(), '/') . '/billing',
                ),
                false
            );
            // WHIT-1519: what vendors pay their platforms, asked again once a day. Internal.
            $registry->register(
                \Whity\Core\Platform\VendorPaymentsJob::NAME,
                new \Whity\Core\Platform\VendorPaymentsJob(\Whity\Core\Platform\VendorBilling::outsideTheApp($pdo, static fn (): array => $loaded->loader?->getPlugins() ?? [], $this->logger)),
                false
            );
            // WHIT-1014: the Whity store's Verified marks for code plugins. Internal.
            $registry->register(
                \Whity\Core\Queue\Jobs\RefreshStoreMarksJob::NAME,
                new \Whity\Core\Queue\Jobs\RefreshStoreMarksJob(new \Whity\Core\Plugin\Store\StoreMarks(
                    new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                    new \Whity\Core\Plugin\PluginRecords($pdo),
                    static fn (string $url): ?array => (new \Whity\Core\Http\HttpFetcher(timeoutSeconds: 10))->getJson($url),
                )),
                false
            );
            if ($runner === null) {
                $runner = new JobRunner($repo, $registry, $this->logger);
                // WHIT-1123: a plugin's jobs don't run where it is off, and
                // WHIT-1125: pause while a paid plugin is read-only there.
                $runner->setWorkspaceActivation($activation);
                $runner->setAfterJob($kernel['resetRequest']);
                // WHIT-2042: a plugin switched off or updated for everybody counts from the next job.
                // The kernel loaded the plugins' classes first, so its loader is the one to ask.
                $outdated ??= PluginJobs::outdated((new \Whity\Core\Plugin\PluginTopologyEpoch($pdo))->current(...), $kernel['pluginLoader'], $kernel['pluginEpoch'], $this->logger);
                // WHIT-2144: while an update has a plugin turned off, its jobs wait.
                $runner->setPluginJobsWaitUntil(static fn (string $slug): ?int => $loaded->loader?->jobsWaitUntil($slug));
                // WHIT-1505: outgoing webhooks, whose queue is their own table.
                $webhooks = \Whity\app(\Whity\Core\Webhooks\WebhookSender::class);
                if ($webhooks instanceof \Whity\Core\Webhooks\WebhookSender) {
                    $this->sendWebhook = static function () use ($webhooks, $kernel): bool {
                        try {
                            return $webhooks->sendNext();
                        } finally {
                            $kernel['resetRequest']();
                        }
                    };
                }
            }
        }
        $this->repo = $repo;
        $this->runner = $runner;
        $this->outdated = $outdated;
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    /**
     * @param list<string> $argv
     */
    public function execute(array $argv): int
    {
        $opts = self::parseOptions($argv);
        $processed = 0;
        $startedAt = time();
        $lastReclaim = 0;

        $this->logger->info('[queue:work] started', ['queue' => $opts['queue'], 'once' => $opts['once']]);

        while (true) {
            // Before a job is taken, so it waits for the worker that starts next.
            if ($this->outdated !== null && ($this->outdated)()) {
                $this->logger->info('[queue:work] recycling (plugins changed)', ['processed' => $processed]);
                break;
            }

            // Periodically mark the jobs whose worker is gone: the operator decides about them.
            if (time() - $lastReclaim >= $opts['reclaim']) {
                foreach ($this->repo->stopAbandoned($opts['visibility']) as $stopped) {
                    $this->logger->warning('[queue:work] a job was cut off and stays stopped', ['job' => $stopped['name'], 'id' => $stopped['id']]);
                }
                $lastReclaim = time();
            }

            try {
                // WHIT-1505: a webhook goes out when no job is waiting, one between
                // two looks at the queue, so a slow program holds up no job for long.
                $ran = $this->runner->processNext($opts['queue']) || ($this->sendWebhook !== null && ($this->sendWebhook)());
            } finally {
                // #2575: reset DB session state between jobs so dangling
                // transactions or session settings never leak across tenants.
                $this->database?->resetSessionState();
            }

            if ($ran) {
                $processed++;
                if ($opts['maxJobs'] > 0 && $processed >= $opts['maxJobs']) {
                    $this->logger->info('[queue:work] recycling (max-jobs reached)', ['processed' => $processed]);
                    break;
                }
                if ($opts['memory'] > 0 && self::memoryMb() >= $opts['memory']) {
                    $this->logger->info('[queue:work] recycling (memory ceiling)', ['mb' => self::memoryMb()]);
                    break;
                }
            } else {
                if ($opts['once']) {
                    break; // queue drained
                }
                ($this->sleeper)($opts['sleep']);
            }

            if ($this->stop->asked()) {
                $this->logger->info('[queue:work] asked to stop', ['processed' => $processed]);
                break;
            }
            if ($opts['maxRuntime'] > 0 && (time() - $startedAt) >= $opts['maxRuntime']) {
                $this->logger->info('[queue:work] recycling (max-runtime reached)', ['seconds' => time() - $startedAt]);
                break;
            }
            if ($this->connectionMaxAge !== null && (time() - $startedAt) >= $this->connectionMaxAge) {
                $this->logger->info('[queue:work] recycling (database connection lifetime reached)', ['seconds' => time() - $startedAt]);
                break;
            }
        }

        $this->logger->info('[queue:work] stopped', ['processed' => $processed]);

        return 0;
    }

    /**
     * @param list<string> $argv
     * @return array{queue: string, once: bool, maxJobs: int, maxRuntime: int, memory: int, sleep: int, reclaim: int, visibility: int}
     */
    private static function parseOptions(array $argv): array
    {
        return [
            'queue'      => self::stringOpt($argv, 'queue', 'default'),
            'once'       => in_array('--once', $argv, true),
            'maxJobs'    => self::intOpt($argv, 'max-jobs', 0),      // 0 = unlimited
            'maxRuntime' => self::intOpt($argv, 'max-runtime', 0),  // seconds; 0 = unlimited
            'memory'     => self::intOpt($argv, 'memory', 256),     // MB RSS ceiling before a clean recycle; 0 = unlimited
            'sleep'      => self::intOpt($argv, 'sleep', 1),        // idle poll seconds
            'reclaim'    => self::intOpt($argv, 'reclaim', 60),     // reclaim sweep interval seconds
            'visibility' => self::intOpt($argv, 'visibility', 300), // reserved-lease seconds
        ];
    }

    /**
     * @param list<string> $argv
     */
    private static function stringOpt(array $argv, string $name, string $default): string
    {
        foreach ($argv as $arg) {
            if (str_starts_with($arg, "--{$name}=")) {
                return substr($arg, strlen($name) + 3);
            }
        }

        return $default;
    }

    /**
     * @param list<string> $argv
     */
    private static function intOpt(array $argv, string $name, int $default): int
    {
        foreach ($argv as $arg) {
            if (str_starts_with($arg, "--{$name}=")) {
                return max(0, (int) substr($arg, strlen($name) + 3));
            }
        }

        return $default;
    }

    private static function memoryMb(): int
    {
        return (int) round(memory_get_usage(true) / 1048576);
    }
}
