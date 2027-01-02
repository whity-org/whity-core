<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\Jobs\SendNotificationDeliveryJob;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Observability\ErrorGroupRepository;
use Whity\Core\Observability\Jobs\NotifyErrorGroupJob;
use Whity\Core\Queue\Jobs\EchoJob;

/**
 * Registers the core (non-plugin) job handlers into a {@see JobRegistry}.
 *
 * Called at BOTH ends of the queue so producer and consumer agree on what
 * exists and what is publicly submittable: the web request path (index.php)
 * uses it so {@see \Whity\Api\JobsApiHandler} can validate submittable names,
 * and the `queue:work` worker uses it so it can actually RUN those jobs. Plugins
 * layer their own handlers onto the same registry.
 *
 * Some core jobs need runtime deps (a PDO / transports) and so are only
 * registered when a `$pdo` is supplied (the worker + the web boot path); a
 * dep-free caller (e.g. a unit test that only checks the submittable allowlist)
 * still gets a valid registry with the stateless jobs.
 */
final class CoreJobs
{
    public static function register(
        JobRegistry $registry,
        ?PDO $pdo = null,
        ?TransportRegistry $transports = null,
        ?LoggerInterface $logger = null,
        ?\Whity\Core\Document\Routing\RouteSubjectRegistry $routeSubjects = null,
        // How emails and notifications sent from here look. Without it, a skin
        // or a theme that came with a plugin isn't known.
        ?\Whity\Core\Branding\BrandingService $branding = null
    ): void {
        // The diagnostic echo job is currently the only API-submittable core job
        // (it opts in via the third arg). Internal core jobs register WITHOUT that
        // flag so they can run but not be submitted from the API.
        $registry->register(EchoJob::NAME, new EchoJob(), true);

        if ($pdo !== null) {
            // The notification-delivery job (WC-notifications) is internal: the
            // dispatcher enqueues it, never a public caller. It needs the
            // notification data layer + the transport registry (defaulting to the
            // built-in log transports so a fresh deployment never hard-fails).
            //
            // E2: the `email` channel is delivered through core mail, the same
            // sender and gate as the web app. The mailer is built on the first
            // send, so a worker boot never reads mail settings.
            $mailSettings = new \Whity\Core\Settings\SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo)
            );
            $coreSender = new \Whity\Core\Mail\BrandedEmailSender(
                new \Whity\Core\Mail\LazyMailer(static fn (): \Whity\Core\Mail\Mailer => \Whity\Core\Mail\MailerFactory::fromSettings(
                    $mailSettings,
                    new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                    \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
                    $logger ?? new \Psr\Log\NullLogger()
                ), new \Whity\Core\Mail\MailFailures(new \Whity\Core\Settings\GlobalSettingsRepository($pdo))),
                new \Whity\Core\Mail\EmailLayout(),
                $mailSettings,
                $logger
            );
            $coreSender->useGate(new \Whity\Core\Mail\EmailGate($mailSettings, $pdo));
            $branding ??= \Whity\Core\Branding\BrandingService::forBackground($pdo);
            $coreSender->useBranding($branding);
            $coreSender->useWorkspaceNames(new \Whity\Core\Document\Print\WorkspaceName($pdo));
            $transports ??= CoreTransports::make($logger, $coreSender, new \Whity\Core\Identity\ProfileEmailRepository($pdo));
            // WHIT-1910: tells a person by email that their sign-in started afresh.
            $registry->register(Jobs\AccountFreshStartEmailJob::NAME, new Jobs\AccountFreshStartEmailJob(new \Whity\Core\Mail\AccountSecurityMailer(
                $coreSender,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                $pdo,
                \Whity\Core\Http\FrontendUrls::fromEnv()->base() . '/settings',
            )), false);
            // WHIT-1074: web push to the devices a person turned on, and the
            // one digest push for a burst the rate limit held back.
            if (!$transports->has(\Whity\Core\Notification\Push\PushTransport::CHANNEL)) {
                $transports->register(\Whity\Core\Notification\Push\PushTransport::fromEnv($pdo, $logger, $_ENV, $branding));
            }
            $pushTransport = $transports->resolve(0, \Whity\Core\Notification\Push\PushTransport::CHANNEL);
            $registry->register(
                \Whity\Core\Notification\Push\PushDigestJob::NAME,
                new \Whity\Core\Notification\Push\PushDigestJob(
                    static fn (): ?\Whity\Core\Notification\Push\PushTransport => $pushTransport instanceof \Whity\Core\Notification\Push\PushTransport ? $pushTransport : null
                ),
                false
            );
            $registry->register(
                SendNotificationDeliveryJob::NAME,
                new SendNotificationDeliveryJob(
                    new NotificationRepository($pdo),
                    $transports,
                    $logger,
                    // Non-PII lifecycle audit of each delivery outcome (WC-notifications #4d40cc1c).
                    new \Whity\Core\Audit\AuditLogger($pdo, $logger)
                ),
                false
            );

            // WC-error-tracking: emails platform operators about a NEW or
            // REGRESSED error. Internal — capture enqueues it, never a public
            // caller. It needs the notification dispatcher so alerts honour the
            // same channels, preferences and transports as every other
            // notification instead of reaching for SMTP directly.
            $registry->register(
                NotifyErrorGroupJob::NAME,
                new NotifyErrorGroupJob(
                    $pdo,
                    new ErrorGroupRepository($pdo),
                    new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        new QueueService(new JobRepository($pdo)),
                        null,
                        $logger,
                        null,
                        // THE AUDIT LOGGER, which this call used to omit.
                        //
                        // Every other dispatch path passes one — the HTTP path
                        // in public/index.php and the delivery job a few lines
                        // above — so error-alert notifications were the single
                        // kind that reached a recipient with no
                        // `notification.delivery.queued` row behind them.
                        //
                        // Which is the worst kind to lose: this job exists to
                        // tell somebody the platform is failing, so "did the
                        // alert actually go out?" is asked precisely when
                        // things are already going wrong, and the trail that
                        // answers it was the one with the hole.
                        new \Whity\Core\Audit\AuditLogger($pdo, $logger),
                        // E2: the person can turn these emails off like any other.
                        $coreSender->gate()
                    ),
                    $logger,
                    \Whity\Core\Http\FrontendUrls::fromEnv()->link(\Whity\Core\Http\FrontendUrls::ERROR_DETAILS),
                    // At most NotifyErrorGroupJob::EMAILS_PER_HOUR alerts emailed an hour.
                    new \Whity\Core\Store\DatabaseSharedStore($pdo)
                ),
                false
            );

            // Whity Builder (WHIT-763): runs a workspace plugin's automation
            // run in the background. Internal: the record write path enqueues
            // it, never a public caller.
            \Whity\Core\Plugin\Tenant\Automation\AutomationJobs::register($registry, $pdo, $transports, $logger);

            // WHIT-942: one reminder per booking (ADR 0017). Internal: the
            // booking service queues it, never a public caller. The mailer is
            // built per send, as the web app's is, so a worker boot never
            // reads mail settings.
            $calendarSettings = new \Whity\Core\Settings\SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo)
            );
            $calendarLogger = $logger ?? new \Psr\Log\NullLogger();
            $calendarQueue = new QueueService(new JobRepository($pdo));
            $calendarBookings = \Whity\Core\Calendar\CalendarServices::bookingService(
                $pdo,
                $calendarSettings,
                null,
                // E2: the same sender as every core email: the workspace's brand and gate.
                $coreSender,
                \Whity\Core\Http\FrontendUrls::fromEnv(),
                $calendarQueue,
                $calendarLogger
            );
            // EM.1 daily summary: what agents did today, at 18:00 in each
            // workspace's time zone. Internal: the scheduler queues it hourly.
            $summarySender = new \Whity\Core\Mail\BrandedEmailSender(
                new \Whity\Core\Mail\LazyMailer(static fn (): \Whity\Core\Mail\Mailer => \Whity\Core\Mail\MailerFactory::fromSettings(
                    $calendarSettings,
                    new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                    \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
                    $calendarLogger
                ), new \Whity\Core\Mail\MailFailures(new \Whity\Core\Settings\GlobalSettingsRepository($pdo))),
                new \Whity\Core\Mail\EmailLayout(),
                $calendarSettings,
                $calendarLogger
            );
            // E2: the same email gate as the web app (workspace, agent and person switches).
            $summarySender->useGate(new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo));
            $summarySender->useBranding($branding);
            $summarySender->useWorkspaceNames(new \Whity\Core\Document\Print\WorkspaceName($pdo));
            $registry->register(
                \Whity\Core\Notification\Jobs\AgentDailySummaryJob::NAME,
                new \Whity\Core\Notification\Jobs\AgentDailySummaryJob(
                    $pdo,
                    $calendarSettings,
                    new \Whity\Core\Agent\AgentStatsRepository($pdo),
                    new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                    new \Whity\Core\Store\DatabaseSharedStore($pdo),
                    $summarySender,
                    \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
                ),
                false
            );
            // WHIT-1874: one email a day of what waits for each person, where the
            // workspace turned it on. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Document\Routing\Jobs\WaitingEmailJob::NAME, new \Whity\Core\Document\Routing\Jobs\WaitingEmailJob(
                $pdo,
                $calendarSettings,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
                $summarySender,
                \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
                subjects: $routeSubjects,
            ), false);
            // WHIT-1373: administrators hear of what waits at a step nobody is at any more.
            // Internal: the scheduler queues it hourly.
            $routePermissions = new \Whity\Core\RBAC\PermissionRegistry();
            $routePermissions->registerCorePermissions();
            $stuckNotifications = new NotificationDispatcher(
                new NotificationRepository($pdo),
                $transports,
                $calendarQueue,
                null,
                $calendarLogger,
                new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                null,
                new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
            );
            $registry->register(\Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob::NAME, new \Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob(
                $pdo,
                new \Whity\Core\Document\Routing\NobodyAtStepNotice(
                    $pdo,
                    $stuckNotifications,
                    new \Whity\Core\Mail\WorkspaceRecipients(
                        $pdo,
                        new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $routePermissions, $calendarLogger),
                    ),
                ),
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
                router: static fn (): \Whity\Core\Document\Routing\DocumentRouter => \Whity\Core\Document\Routing\WorkerRouter::make($pdo, $calendarSettings, $stuckNotifications),
                routes: new \Whity\Core\Document\Routing\RouteRepository($pdo),
            ), false);
            // WHIT-2133: people hear once that an answer is late, and administrators how many.
            // Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Document\Routing\Jobs\LateAnswersJob::NAME, new \Whity\Core\Document\Routing\Jobs\LateAnswersJob(
                $pdo,
                $calendarSettings,
                $stuckNotifications,
                new \Whity\Core\Mail\WorkspaceRecipients(
                    $pdo,
                    new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $routePermissions, $calendarLogger),
                ),
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
            ), false);
            // WHIT-2134: somebody away, and their administrators, hear that their stand-in can't
            // act any more. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Delegation\Jobs\StandInGoneJob::NAME, new \Whity\Core\Delegation\Jobs\StandInGoneJob(
                $pdo,
                new \Whity\Core\Delegation\StandInNotice(
                    $pdo,
                    new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        $calendarQueue,
                        null,
                        $calendarLogger,
                        new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                        null,
                        new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                    ),
                    new \Whity\Core\Mail\WorkspaceRecipients(
                        $pdo,
                        new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $routePermissions, $calendarLogger),
                    ),
                ),
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
            ), false);
            // WHIT-1762: reminders to people who started a form and did not send it.
            // Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Form\FormDraftRemindersJob::NAME, new \Whity\Core\Form\FormDraftRemindersJob(
                static function () use ($pdo, $calendarSettings, $calendarLogger, $calendarQueue, $transports, $summarySender): \Whity\Core\Form\FormDraftReminders {
                    $permissions = new \Whity\Core\RBAC\PermissionRegistry();
                    $permissions->registerCorePermissions();

                    return new \Whity\Core\Form\FormDraftReminders(
                        $pdo,
                        new \Whity\Core\Form\FormRepository($pdo),
                        new \Whity\Core\Form\FormFieldRepository($pdo),
                        new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $permissions, $calendarLogger),
                        new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                        $summarySender,
                        $calendarSettings,
                        new NotificationDispatcher(
                            new NotificationRepository($pdo),
                            $transports,
                            $calendarQueue,
                            null,
                            $calendarLogger,
                            new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                            null,
                            new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                        ),
                        \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
                    );
                }
            ), false);
            $registry->register(\Whity\Core\Calendar\BookingHoldExpiryJob::NAME, new \Whity\Core\Calendar\BookingHoldExpiryJob($calendarBookings), false);
            // WHIT-1321: sent quotes past their valid-until date expire. Internal:
            // the scheduler queues it hourly. Events go through the kernel's
            // hook manager where one is registered (the worker registers it).
            $registry->register(\Whity\Core\Sales\QuoteExpiryJob::NAME, new \Whity\Core\Sales\QuoteExpiryJob(
                static fn (): \Whity\Core\Sales\Quotes => \Whity\Core\Sales\SalesServices::quotes(
                    $pdo,
                    $calendarSettings,
                    isset($GLOBALS['whity_services'][\Whity\Core\Hooks\HookManager::class]) ? \Whity\app(\Whity\Core\Hooks\HookManager::class) : null,
                )
            ), false);
            // WHIT-1511: the KPIs of each workspace whose day ended. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Goals\KpiCountJob::NAME, new \Whity\Core\Goals\KpiCountJob(
                static function () use ($pdo, $calendarSettings, $calendarLogger): \Whity\Core\Goals\KpiCounter {
                    $metrics = isset($GLOBALS['whity_services'][\Whity\Core\Goals\MetricRegistry::class])
                        ? \Whity\app(\Whity\Core\Goals\MetricRegistry::class)
                        : \Whity\Core\Goals\GoalsServices::metrics($pdo, $calendarSettings);

                    return \Whity\Core\Goals\GoalsServices::counter($pdo, \Whity\Core\Goals\GoalsServices::kpis($pdo, $calendarSettings, $metrics), $metrics, $calendarLogger);
                }
            ), false);
            // WHIT-1512: each open goal's snapshot for the day, and the one quiet check-in reminder. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Goals\GoalsDailyJob::NAME, new \Whity\Core\Goals\GoalsDailyJob(
                static fn (): \Whity\Core\Goals\Goals => \Whity\Core\Goals\GoalsServices::goals($pdo, $calendarSettings),
                static function (int $tenantId, int $profileId, string $kind, array $message) use ($pdo, $transports, $calendarQueue, $calendarLogger, $calendarSettings): void {
                    (new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        $calendarQueue,
                        null,
                        $calendarLogger,
                        new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                        null,
                        new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                    ))->dispatch($tenantId, $profileId, $kind, [
                        'channels' => ['in_app'],
                        'subject' => $message['subject'],
                        'body' => $message['body'],
                        'data' => ['subjectAr' => $message['subjectAr'], 'bodyAr' => $message['bodyAr'], 'url' => $message['url']],
                    ]);
                },
            ), false);
            // WHIT-1484: once a month, the hourly rate and the usual hours looked at again. Internal.
            $registry->register(\Whity\Core\Proposals\ProposalsMonthlyJob::NAME, new \Whity\Core\Proposals\ProposalsMonthlyJob(
                static fn (): array => \Whity\Core\Proposals\ProposalsFactory::monthly(
                    $pdo,
                    $calendarSettings,
                    isset($GLOBALS['whity_services'][\Whity\Core\Hooks\HookManager::class]) ? \Whity\app(\Whity\Core\Hooks\HookManager::class) : null,
                )
            ), false);
            // WHIT-1486: the Taskaat project and tasks of accepted proposals, and the time codes of finished tasks. Internal.
            $registry->register(\Whity\Core\Proposals\ProposalProjectsJob::NAME, new \Whity\Core\Proposals\ProposalProjectsJob(
                static fn (): array => \Whity\Core\Proposals\ProposalsFactory::projects($pdo)
            ), false);
            // WHIT-1459: owners told, once, when a deal goes quiet. Internal: the scheduler queues it daily.
            $registry->register(\Whity\Core\Crm\DealsQuietJob::NAME, new \Whity\Core\Crm\DealsQuietJob(
                static function () use ($pdo, $calendarSettings): array {
                    $db = new \Whity\Core\Inventory\InventoryDb($pdo);

                    return [$db, new \Whity\Core\Crm\PipelineReports($db, new \Whity\Core\Crm\Pipelines($db), static function (int $tenantId) use ($calendarSettings): \DateTimeZone {
                        try {
                            return new \DateTimeZone((string) ($calendarSettings->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
                        } catch (\Throwable) {
                            return new \DateTimeZone('UTC');
                        }
                    })];
                },
                static function (int $tenantId, int $profileId, string $kind, array $message) use ($pdo, $transports, $calendarQueue, $calendarLogger, $calendarSettings): void {
                    (new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        $calendarQueue,
                        null,
                        $calendarLogger,
                        new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                        null,
                        new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                    ))->dispatch($tenantId, $profileId, $kind, [
                        'channels' => ['in_app'],
                        'subject' => $message['subject'],
                        'body' => $message['body'],
                        'data' => ['subjectAr' => $message['subjectAr'], 'bodyAr' => $message['bodyAr'], 'url' => $message['url']],
                    ]);
                },
            ), false);
            // WHIT-1712: opinions due soon or late, told once. Internal: the scheduler queues it every five minutes.
            $registry->register(\Whity\Core\Document\Opinion\OpinionSweepJob::NAME, new \Whity\Core\Document\Opinion\OpinionSweepJob(
                static fn (): \Whity\Core\Document\Opinion\RouteOpinions => \Whity\Core\Document\Opinion\OpinionServices::forWorker($pdo, $calendarSettings, $transports, $calendarQueue, $calendarLogger, $coreSender, \Whity\Core\Http\FrontendUrls::fromEnv()->base())
            ), false);
            // WHIT-1502: looks at a link somebody sent in Chat. Internal: sending queues it.
            $chatLinks = static fn (): \Whity\Core\Chat\ChatLinks => new \Whity\Core\Chat\ChatLinks(
                $pdo,
                new \Whity\Core\Settings\TenantSettingsRepository($pdo),
                null,
                $calendarQueue,
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
                \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal($calendarSettings, $_ENV, getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage', $calendarLogger),
            );
            $registry->register(\Whity\Core\Chat\ChatLinkJob::NAME, new \Whity\Core\Chat\ChatLinkJob(
                static fn (): array => [$chatLinks(), new \Whity\Core\Chat\LinkPage(), new \Whity\Core\Chat\ChatRepository($pdo)]
            ), false);
            // WHIT-1741: core's copy of the lists plugins supply for private chats. Internal: a plugin's
            // ChatLists::changed() queues the first, the scheduler the second once a night.
            $chatListCopy = static fn (): \Whity\Core\Chat\Lists\ChatListCopy => new \Whity\Core\Chat\Lists\ChatListCopy($pdo, \Whity\app(\Whity\Core\Chat\Lists\ChatListRegistry::class));
            $registry->register(\Whity\Core\Chat\Lists\ChatListRefreshJob::NAME, new \Whity\Core\Chat\Lists\ChatListRefreshJob($chatListCopy), false);
            $registry->register(\Whity\Core\Chat\Lists\ChatListsCheckJob::NAME, new \Whity\Core\Chat\Lists\ChatListsCheckJob($chatListCopy, $calendarQueue), false);
            // WHIT-1749: invitations to the people on those lists. Internal: the scheduler queues it in a minute that has some.
            $registry->register(\Whity\Core\Chat\Invites\ChatListInvitesJob::NAME, new \Whity\Core\Chat\Invites\ChatListInvitesJob(
                static fn (): array => \Whity\Core\Chat\Invites\ChatListInviteSending::workspaces($pdo),
                static function () use ($pdo, $calendarSettings, $calendarLogger, $coreSender): \Whity\Core\Chat\Invites\ChatListInviteSending {
                    $permissions = new \Whity\Core\RBAC\PermissionRegistry();
                    $permissions->registerCorePermissions();
                    $roles = new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $permissions, $calendarLogger);
                    $holds = static fn (string $permission): \Closure => static fn (int $tenantId, int $profileId): bool => $roles->hasPermissionForProfile($profileId, $permission, $tenantId);
                    $lists = \Whity\app(\Whity\Core\Chat\Lists\ChatListRegistry::class);
                    $rule = new \Whity\Core\Chat\Lists\PrivateChatRule($pdo, $lists);
                    $settings = new \Whity\Core\Chat\PrivateChats\PrivateChatSettings($pdo, new \Whity\Core\Chat\PrivateChats\PrivateChatModerators($rule, $holds(\Whity\Core\RBAC\CorePermissions::CHAT_MODERATE)), $calendarSettings);
                    $limits = new \Whity\Core\Chat\Invites\ChatListInviteLimits($pdo, $calendarSettings);
                    $audit = new \Whity\Core\Audit\AuditLogger($pdo, $calendarLogger);

                    return new \Whity\Core\Chat\Invites\ChatListInviteSending(
                        $pdo,
                        new \Whity\Core\Chat\Invites\ChatListInvites($pdo, $lists, $rule, new \Whity\Core\Chat\PrivateChats\PrivateChatSwitch($pdo, $lists, $settings), $settings, $calendarSettings, $limits, $holds(\Whity\Core\RBAC\CorePermissions::CHAT_INVITE_LIST), $audit),
                        $limits,
                        $settings,
                        new \Whity\Core\Identity\InvitationService($pdo, new \Whity\Core\Identity\ProfileProvisioner($pdo)),
                        new \Whity\Core\Chat\Invites\ChatListInviteMailer($coreSender, \Whity\Core\Http\FrontendUrls::fromEnv()->link(\Whity\Core\Http\FrontendUrls::INVITATION_ACCEPT)),
                        $audit,
                    );
                },
                $calendarQueue,
            ), false);
            // WHIT-1744: earlier words of private chats, kept 30 days. Internal: the scheduler queues it daily.
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatKeptWordsJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatKeptWordsJob(
                static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatLines => new \Whity\Core\Chat\PrivateChats\PrivateChatLines(
                    $pdo,
                    new \Whity\Core\Chat\ChatRepository($pdo),
                    new \Whity\Core\Chat\ChatAttachments($pdo, \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal($calendarSettings, $_ENV, getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage', $calendarLogger)),
                ),
                $calendarLogger,
            ), false);
            // WHIT-1746: private chats' notifications. Internal: a message queues the first, the scheduler the daily one, and they queue the rest.
            $privateParts = static function () use ($pdo, $calendarSettings): array {
                $lists = \Whity\app(\Whity\Core\Chat\Lists\ChatListRegistry::class);
                $rule = new \Whity\Core\Chat\Lists\PrivateChatRule($pdo, $lists);
                // Nothing here asks who handles reports.
                $settings = new \Whity\Core\Chat\PrivateChats\PrivateChatSettings($pdo, new \Whity\Core\Chat\PrivateChats\PrivateChatModerators($rule, static fn (): bool => false), $calendarSettings);

                return [$rule, new \Whity\Core\Chat\PrivateChats\PrivateChatSwitch($pdo, $lists, $settings), $settings];
            };
            $privateNotices = static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatNotices => new \Whity\Core\Chat\PrivateChats\PrivateChatNotices($pdo, ...[...$privateParts(), (new \Whity\Core\Branding\TenantHostRepository($pdo))->findSlugById(...)]);
            $privateHasDevice = static fn (int $tenantId, int $profileId): bool => $pushTransport instanceof \Whity\Core\Notification\Push\PushTransport && $pushTransport->hasDevice($tenantId, $profileId);
            $privatePushes = static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatPushes => new \Whity\Core\Chat\PrivateChats\PrivateChatPushes($privateNotices(), $calendarQueue, $privateHasDevice);
            $privateEmails = static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatEmails => new \Whity\Core\Chat\PrivateChats\PrivateChatEmails(
                $pdo,
                $privateNotices(),
                $calendarQueue,
                $privateHasDevice,
                $coreSender,
                new \Whity\Core\Identity\ProfileEmailRepository($pdo),
                new \Whity\Core\Store\DatabaseSharedStore($pdo),
                $calendarSettings,
                \Whity\Core\Http\FrontendUrls::fromEnv()->base(),
            );
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatNewsJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatNewsJob($privatePushes), false);
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatPushJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatPushJob(
                static fn (): ?\Whity\Core\Notification\Push\PushTransport => $pushTransport instanceof \Whity\Core\Notification\Push\PushTransport ? $pushTransport : null,
                new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
            ), false);
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatEmailJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatEmailJob($privateEmails), false);
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatDailyJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatDailyJob(
                $pdo,
                static function (int $tenantId) use ($calendarSettings): \DateTimeZone {
                    try {
                        return new \DateTimeZone((string) ($calendarSettings->effective($tenantId)[\Whity\Core\Settings\SettingsRegistry::TIMEZONE] ?? 'UTC'));
                    } catch (\Throwable) {
                        return new \DateTimeZone('UTC');
                    }
                },
                static fn (): array => [$privatePushes(), $privateEmails()],
                $calendarLogger,
            ), false);
            // WHIT-1747: deletes private chats a year after they ended. Internal: the scheduler queues it daily.
            $registry->register(\Whity\Core\Chat\PrivateChats\PrivateChatKeepingJob::NAME, new \Whity\Core\Chat\PrivateChats\PrivateChatKeepingJob(
                $pdo,
                static fn (): \Whity\Core\Chat\PrivateChats\PrivateChatKeeping => new \Whity\Core\Chat\PrivateChats\PrivateChatKeeping(
                    $pdo,
                    ...[
                        ...$privateParts(),
                        new \Whity\Core\Chat\ChatAttachments($pdo, \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal($calendarSettings, $_ENV, getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage', $calendarLogger)),
                        new \Whity\Core\Audit\AuditLogger($pdo, $calendarLogger),
                        $calendarLogger,
                    ],
                ),
                $calendarLogger,
            ), false);
            // WHIT-2115: the emails about a website request. Internal: the contact form queues them.
            $registry->register(\Whity\Core\Messaging\Jobs\WebsiteRequestEmailJob::NAME, new \Whity\Core\Messaging\Jobs\WebsiteRequestEmailJob(
                static fn (): \Whity\Core\Messaging\WebsiteRequestEmails => new \Whity\Core\Messaging\WebsiteRequestEmails(
                    $coreSender,
                    new \Whity\Core\Messaging\MessageRepository($pdo),
                    new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                    static fn (string $name, array $payload, array $opts): ?int => $calendarQueue->dispatch($name, $payload, $opts),
                    rtrim(\Whity\Core\Http\FrontendUrls::fromEnv()->base(), '/'),
                )
            ), false);
            // WHIT-2072: tells the team a customer wrote. Internal: filing the message queues it.
            $registry->register(\Whity\Core\Messaging\Jobs\NewMessageNoticeJob::NAME, new \Whity\Core\Messaging\Jobs\NewMessageNoticeJob(
                static function () use ($pdo, $transports, $calendarQueue, $calendarLogger, $coreSender): \Whity\Core\Messaging\NewMessageNotice {
                    $permissions = new \Whity\Core\RBAC\PermissionRegistry();
                    $permissions->registerCorePermissions();
                    $recipients = new \Whity\Core\Mail\WorkspaceRecipients(
                        $pdo,
                        new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $permissions, $calendarLogger),
                    );

                    $auditLogger = new \Whity\Core\Audit\AuditLogger($pdo, $calendarLogger);

                    return new \Whity\Core\Messaging\NewMessageNotice(
                        $pdo,
                        new NotificationDispatcher(
                            new NotificationRepository($pdo),
                            $transports,
                            $calendarQueue,
                            new \Whity\Core\Notification\DatabaseNotificationRenderer(new \Whity\Core\Notification\NotificationTemplateRepository($pdo)),
                            $calendarLogger,
                            new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                            $auditLogger,
                            $coreSender->gate(),
                        ),
                        static fn (int $tenantId): array => $recipients->profilesHolding($tenantId, \Whity\Core\RBAC\CorePermissions::MESSAGES_READ),
                        new \Whity\Core\Store\DatabaseSharedStore($pdo),
                        static fn (string $name, array $payload, array $opts): ?int => $calendarQueue->dispatch($name, $payload, $opts),
                    );
                }
            ), false);
            // WHIT-1500: chat reminders and messages to send later. Internal: the scheduler queues it in a minute that has some.
            $registry->register(\Whity\Core\Chat\ChatLaterJob::NAME, new \Whity\Core\Chat\ChatLaterJob(
                static function () use ($pdo, $transports, $calendarQueue, $calendarLogger, $calendarSettings, $chatLinks): \Whity\Core\Chat\ChatLater {
                    $notices = new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        $calendarQueue,
                        null,
                        $calendarLogger,
                        new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                        null,
                        new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                    );
                    $chats = new \Whity\Core\Chat\ChatRepository($pdo);
                    $store = new \Whity\Core\Store\DatabaseSharedStore($pdo);
                    $permissions = new \Whity\Core\RBAC\PermissionRegistry();
                    $permissions->registerCorePermissions();
                    $roles = new \Whity\Auth\RoleChecker(\Whity\Database\Database::withFactory(static fn (): PDO => $pdo), $permissions, $calendarLogger);
                    $chat = new \Whity\Core\Chat\ChatService(
                        $chats,
                        new \Whity\Core\Chat\ChatPushNotifier(
                            $notices,
                            $chats,
                            new \Whity\Core\Notification\Push\PushSubscriptionRepository($pdo),
                            $store,
                            $calendarLogger,
                            null,
                            new \Whity\Core\Chat\ChatPersonal($pdo, new \Whity\Core\Delegation\AwayService($pdo)),
                            new \Whity\Core\Chat\ChatGuestPush($pdo, \Whity\Core\Notification\Push\Native\NativePush::fromEnv($pdo, $_ENV, $calendarLogger), $calendarLogger),
                        ),
                        $store,
                        new \Whity\Core\Chat\ChatAttachments($pdo, \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal(
                            $calendarSettings,
                            $_ENV,
                            getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage',
                            $calendarLogger,
                        )),
                        isAdmin: static fn (int $tenantId, int $profileId): bool => $roles->hasPermissionForProfile($profileId, \Whity\Core\RBAC\CorePermissions::SETTINGS_WRITE, $tenantId),
                        links: $chatLinks(),
                    );

                    return new \Whity\Core\Chat\ChatLater($pdo, $chat, $notices, $calendarLogger);
                }
            ), false);
            // WHIT-1339: settled audit rows into the hash chain. Internal: the scheduler queues it every five minutes.
            $registry->register(\Whity\Core\Audit\AuditSealJob::NAME, new \Whity\Core\Audit\AuditSealJob(new \Whity\Core\Audit\AuditSeals($pdo)), false);
            // WHIT-2159: sign-in limits that have ended into the activity log. Internal: the scheduler queues it every five minutes.
            $registry->register(\Whity\Auth\SignInLimitsJob::NAME, new \Whity\Auth\SignInLimitsJob(
                new \Whity\Auth\SignInLimits($pdo),
                new \Whity\Core\Audit\AuditLogger($pdo, $logger, \Whity\Core\Audit\AuditOrigin::job()),
            ), false);
            // WHIT-931: MCP idempotency keys older than a day. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Mcp\Tools\McpCallKeysPruneJob::NAME, new \Whity\Mcp\Tools\McpCallKeysPruneJob(new \Whity\Mcp\Tools\McpCallKeys($pdo), new \Whity\Mcp\Tools\Chat\ChatQuestions($pdo)), false);
            // WHIT-2092: secret fields of decided AI app requests. Internal: the scheduler queues it hourly.
            $registry->register(\Whity\Core\Agent\DecidedSecretsJob::NAME, new \Whity\Core\Agent\DecidedSecretsJob(new \Whity\Core\Agent\DecidedSecrets($pdo, $logger)), false);
            // WHIT-1518: customers' payments nobody is waiting for. The kernel's own
            // service, with the gateways plugins add. Internal: every five minutes.
            $registry->register(
                \Whity\Core\Payments\PaymentSweepJob::NAME,
                new \Whity\Core\Payments\PaymentSweepJob(static fn (): \Whity\Core\Payments\PaymentIntents => \Whity\app(\Whity\Core\Payments\PaymentIntents::class)),
                false
            );
            // WHIT-2155: print jobs that ran out of time. Internal: every five minutes.
            $registry->register(
                \Whity\Core\Printing\PrintSweepJob::NAME,
                new \Whity\Core\Printing\PrintSweepJob(static fn (): \Whity\Core\Printing\PrintJobs => \Whity\app(\Whity\Core\Printing\PrintJobs::class)),
                false
            );
            // WHIT-1505: the log of outgoing webhooks, kept 30 days. Internal: the scheduler queues it daily.
            $registry->register(
                \Whity\Core\Webhooks\WebhooksPruneJob::NAME,
                new \Whity\Core\Webhooks\WebhooksPruneJob(new \Whity\Core\Webhooks\WebhookStore($pdo, static fn (): \Whity\Core\Security\EncryptedSecretStore => \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV))),
                false
            );
            // WHIT-2041: the files of documents and forms deleted 30 days ago. Internal: the scheduler queues it daily.
            $registry->register(
                \Whity\Core\Storage\UnusedFilesJob::NAME,
                new \Whity\Core\Storage\UnusedFilesJob(static function () use ($pdo, $calendarSettings, $calendarLogger): \Whity\Core\Storage\UnusedFiles {
                    $default = \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal(
                        $calendarSettings,
                        $_ENV,
                        getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage',
                        $calendarLogger,
                    );

                    return new \Whity\Core\Storage\UnusedFiles($pdo, new \Whity\Storage\TenantRoutingStorageDriver($default, new \Whity\Storage\TenantStorageResolver(
                        $default,
                        new \Whity\Storage\TenantStorageConfigRepository($pdo),
                        new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($pdo)),
                        \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
                    )));
                }),
                false
            );
            // WHIT-2180: problem reports past their time, with their pictures. Internal: the scheduler queues it hourly.
            $registry->register(
                \Whity\Core\ProblemReports\ProblemReportsCleanupJob::NAME,
                new \Whity\Core\ProblemReports\ProblemReportsCleanupJob(static function () use ($pdo, $calendarSettings, $calendarLogger): \Whity\Core\ProblemReports\ProblemReports {
                    $default = \Whity\Storage\StorageDriverFactory::fromSettingsOrLocal(
                        $calendarSettings,
                        $_ENV,
                        getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage',
                        $calendarLogger,
                    );

                    return new \Whity\Core\ProblemReports\ProblemReports($pdo, new \Whity\Storage\TenantRoutingStorageDriver($default, new \Whity\Storage\TenantStorageResolver(
                        $default,
                        new \Whity\Storage\TenantStorageConfigRepository($pdo),
                        new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($pdo)),
                        \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV),
                    )), static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
                }),
                false
            );
            // WHIT-1913: files attached to forms that were never sent, counted only. Internal: daily.
            $registry->register(\Whity\Core\Form\UnsentUploadsCountJob::NAME, new \Whity\Core\Form\UnsentUploadsCountJob(new \Whity\Core\Form\FormUploadRepository($pdo)), false);
            // WHIT-1600: the apps' event feed, kept a week. Internal: the scheduler queues it daily.
            $registry->register(\Whity\Core\Events\DeviceEventsPruneJob::NAME, new \Whity\Core\Events\DeviceEventsPruneJob(new \Whity\Core\Events\DeviceEvents($pdo)), false);
            // WHIT-1913: files of forms that were never sent. Internal: hourly, and nothing happens until it is turned on.
            $registry->register(
                \Whity\Core\Form\FormUploadsSweepJob::NAME,
                new \Whity\Core\Form\FormUploadsSweepJob(new \Whity\Core\Form\UnsentUploadsSwitch(new \Whity\Core\Settings\GlobalSettingsRepository($pdo)), static fn (): \Whity\Core\Form\FormUploadSweeper => \Whity\Core\Form\FormUploadSweeper::forInstallation(
                    $pdo,
                    $_ENV,
                    getenv('STORAGE_ROOT') ?: dirname(__DIR__, 3) . '/storage'
                )),
                false
            );
            // WHIT-1819: what a comparison of looks showed stays, the people in it don't. Internal: daily.
            $registry->register(\Whity\Core\Look\LookPutAwayJob::NAME, new \Whity\Core\Look\LookPutAwayJob(new \Whity\Core\Look\LookResults($pdo)), false);
            // WHIT-1761: errors and their references past the retention setting. Internal: daily.
            $registry->register(
                \Whity\Core\Observability\Jobs\PruneErrorsJob::NAME,
                new \Whity\Core\Observability\Jobs\PruneErrorsJob(
                    new \Whity\Core\Observability\ErrorGroupRepository($pdo),
                    new \Whity\Core\Observability\ErrorReferenceRepository($pdo),
                    static function () use ($pdo): int {
                        $days = (int) ((new \Whity\Core\Settings\GlobalSettingsRepository($pdo))->get(\Whity\Core\Observability\SettingKeys::RETENTION_DAYS) ?? '0');

                        return $days > 0 ? $days : 90;
                    }
                ),
                false
            );
            // WHIT-1583: connected products. Each minute the scheduler queues a look at
            // which sync jobs are due, and once a day the log older than 30 days goes.
            // Both internal. The sync job itself needs the plugins' connectors, so
            // `queue:work` registers it.
            $connectionStore = new \Whity\Core\Connectors\ConnectionStore($pdo, static fn (): \Whity\Core\Security\EncryptedSecretStore => \Whity\Core\Security\EncryptedSecretStore::fromEnv($_ENV));
            $registry->register(
                \Whity\Core\Connectors\ConnectorsDueJob::NAME,
                new \Whity\Core\Connectors\ConnectorsDueJob($connectionStore, new QueueService(new JobRepository($pdo))),
                false
            );
            $registry->register(\Whity\Core\Connectors\ConnectorsPruneJob::NAME, new \Whity\Core\Connectors\ConnectorsPruneJob($connectionStore), false);
            // Section 33 §5: every workspace's snapshot meters into the usage ledger. Internal: the scheduler queues it daily.
            $registry->register(\Whity\Core\Usage\UsageSnapshotJob::NAME, new \Whity\Core\Usage\UsageSnapshotJob($pdo, \Whity\Core\Usage\UsageSnapshots::forDatabase($pdo)), false);
            // ADR 0018: reminders before events and meetings, through the same
            // notices, preferences and push as every other notice.
            $registry->register(
                \Whity\Core\Calendar\EventReminderJob::NAME,
                new \Whity\Core\Calendar\EventReminderJob(new \Whity\Core\Calendar\EventReminders(
                    $pdo,
                    new \Whity\Core\Calendar\CalendarRepository($pdo),
                    $calendarQueue,
                    new NotificationDispatcher(
                        new NotificationRepository($pdo),
                        $transports,
                        $calendarQueue,
                        null,
                        $calendarLogger,
                        new \Whity\Core\Notification\NotificationPreferenceResolver(new \Whity\Core\Notification\NotificationPreferenceRepository($pdo)),
                        null,
                        new \Whity\Core\Mail\EmailGate($calendarSettings, $pdo),
                    ),
                    $calendarLogger,
                )),
                false
            );
            $reminderBookings = \Whity\Core\Calendar\CalendarServices::bookingService(
                $pdo,
                $calendarSettings,
                null,
                $coreSender,
                \Whity\Core\Http\FrontendUrls::fromEnv(),
                $calendarQueue,
                $calendarLogger
            );
            $registry->register(
                \Whity\Core\Calendar\BookingReminderJob::NAME,
                new \Whity\Core\Calendar\BookingReminderJob($reminderBookings, $calendarQueue),
                false
            );
            // WHIT-1427 (AP.4): end-of-day marking, once an hour, where a
            // workspace turned it on. Internal: only schedule:run queues it.
            $attendanceBookings = \Whity\Core\Calendar\CalendarServices::bookingService(
                $pdo,
                $calendarSettings,
                null,
                $coreSender,
                \Whity\Core\Http\FrontendUrls::fromEnv(),
                $calendarQueue,
                $calendarLogger
            );
            $attendanceBookings->setAudit(new \Whity\Core\Audit\AuditLogger($pdo, $logger));
            $registry->register(
                \Whity\Core\Calendar\AttendanceAutoMarkJob::NAME,
                new \Whity\Core\Calendar\AttendanceAutoMarkJob($attendanceBookings),
                false
            );
            // WHIT-1440 (AP.17): once a day, external-calendar failures older
            // than a week are deleted. Internal: only schedule:run queues it.
            $registry->register(
                \Whity\Core\Calendar\BusyCheckPruneJob::NAME,
                new \Whity\Core\Calendar\BusyCheckPruneJob(new \Whity\Core\Calendar\BusyCheckFailures($pdo)),
                false
            );
            // WHIT-1417 (AP.14): every 5 minutes, any due reminder the queue
            // lost is queued again. Internal: only schedule:run queues it.
            $registry->register(
                \Whity\Core\Calendar\BookingReminderSweepJob::NAME,
                new \Whity\Core\Calendar\BookingReminderSweepJob($reminderBookings, $calendarQueue),
                false
            );

            // #billing — the two scheduled runs. INTERNAL, both of them, and
            // registered without the submittable flag deliberately: one issues
            // invoices (so it spends the number sequence and puts debts in
            // front of customers) and the other WITHDRAWS ACCESS. An endpoint
            // anybody could POST to would be a way to lock tenants out on
            // demand, and to do it without appearing anywhere as an
            // administrative action.
            //
            // Both are safe to run twice, which is what makes them honest
            // members of an at-least-once queue: the billing run collides on
            // migration 145's unique index rather than double-billing, and
            // locking is a state rather than an event.
            $billingSettings = new \Whity\Core\Settings\SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo)
            );
            $billingInvoices = new \Whity\Core\Billing\InvoiceRepository($pdo);
            $billingSubscriptions = new \Whity\Core\Subscription\SubscriptionService(
                new \Whity\Core\Subscription\SubscriptionRepository($pdo),
                $billingSettings
            );

            $registry->register(
                \Whity\Core\Billing\Jobs\RunSubscriptionBillingJob::NAME,
                new \Whity\Core\Billing\Jobs\RunSubscriptionBillingJob(
                    new \Whity\Core\Billing\SubscriptionBillingRun(
                        $pdo,
                        $billingInvoices,
                        new \Whity\Core\Billing\InvoiceNumberAllocator(
                            new \Whity\Database\SequenceCounters($pdo)
                        ),
                        $billingSubscriptions,
                        $billingSettings,
                        $logger ?? new \Psr\Log\NullLogger()
                    )
                ),
                false
            );

            $registry->register(
                \Whity\Core\Billing\Jobs\RunDunningJob::NAME,
                new \Whity\Core\Billing\Jobs\RunDunningJob(
                    new \Whity\Core\Billing\DunningRun(
                        $billingInvoices,
                        new \Whity\Core\Billing\DunningService(
                            $billingInvoices,
                            new \Whity\Core\Payment\PaymentLedger($pdo),
                            $billingSubscriptions
                        ),
                        $billingSettings,
                        $logger ?? new \Psr\Log\NullLogger()
                    )
                ),
                false
            );

            // The two sweeps that keep local billing state honest against the
            // billing service: who may use paid features, and how many devices
            // they are being charged for.
            //
            // Registered even when no billing service is configured: both runs
            // answer with zero counts in that case rather than failing, so a
            // self-hosted deployment schedules jobs that cost nothing instead of
            // ones that error every night and teach an operator to ignore them.
            // The portal comes from the same factory public/index.php uses, so
            // "configured" cannot mean two different things.
            $billingPortal = \Whity\Core\Billing\External\BillingPortalFactory::fromEnvironment();

            $registry->register(
                \Whity\Core\Billing\Jobs\ReconcileExternalAccessJob::NAME,
                new \Whity\Core\Billing\Jobs\ReconcileExternalAccessJob(
                    new \Whity\Core\Billing\External\AccessReconciliationRun(
                        $pdo,
                        $billingPortal,
                        new \Whity\Core\Billing\External\AccessRecorder(
                            $billingSubscriptions,
                            new \Whity\Core\Plan\PlanRepository($pdo),
                            $logger ?? new \Psr\Log\NullLogger()
                        ),
                        $logger ?? new \Psr\Log\NullLogger()
                    )
                ),
                false
            );

            $registry->register(
                \Whity\Core\Billing\Jobs\SyncDeviceQuantityJob::NAME,
                new \Whity\Core\Billing\Jobs\SyncDeviceQuantityJob(
                    new \Whity\Core\Billing\External\DeviceQuantitySyncRun(
                        $pdo,
                        $billingPortal,
                        new \Whity\Core\Billing\LicensedDeviceCount($pdo, $billingSettings),
                        $logger ?? new \Psr\Log\NullLogger()
                    )
                ),
                false
            );

            // What referred customers paid, turned into what affiliates earned.
            //
            // BOTH SOURCES, ALWAYS, and not a choice between them: a workspace
            // with local invoices from before it moved to the billing service
            // and receipts from after earned its referrer money in both places.
            // Picking one by a deployment-wide flag would stop paying at the
            // moment of the move, silently, and the only person positioned to
            // notice is the affiliate reading their own statement.
            $registry->register(
                \Whity\Core\Affiliate\Jobs\AccrueAffiliateCommissionsJob::NAME,
                new \Whity\Core\Affiliate\Jobs\AccrueAffiliateCommissionsJob(
                    new \Whity\Core\Affiliate\CommissionAccrualRun(
                        $pdo,
                        new \Whity\Core\Affiliate\CombinedPaymentSources(
                            new \Whity\Core\Affiliate\LocalInvoicePayments($pdo),
                            new \Whity\Core\Affiliate\ExternalReceiptPayments(
                                $billingPortal,
                                $logger ?? new \Psr\Log\NullLogger()
                            )
                        ),
                        // Whether a refund claws the commission back is a
                        // commercial decision, so it is read from settings
                        // rather than decided here. Defaults to clawing back:
                        // absorbing a refund means paying out of money nobody
                        // collected, which somebody should choose deliberately.
                        ($billingSettings->getGlobal()[
                            \Whity\Core\Settings\SettingsRegistry::AFFILIATE_CLAWBACK_ON_REFUND
                        ] ?? 'true') !== 'false',
                        $logger ?? new \Psr\Log\NullLogger()
                    )
                ),
                false
            );
        }
    }
}
