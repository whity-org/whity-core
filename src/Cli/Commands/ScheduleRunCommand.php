<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\CronExpression;
use Whity\Core\Scheduler\ScheduledJobRepository;
use Whity\Core\Scheduler\SchedulerHeartbeat;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Database\Database;

/**
 * `schedule:run` — the cron-tick scheduler (WC-scheduler / #a934420e).
 *
 * Each TICK:
 *  1. Acquire an EXACTLY-ONCE-PER-MINUTE lock across all workers via the shared
 *     store: `increment('scheduler:tick:<YYYYMMDDHHMM>', ttl)`. The FIRST worker
 *     to increment this minute's key gets counter == 1 and owns the tick; every
 *     other worker sees ≥ 2 and skips. This is what makes N schedulers safe.
 *  2. Claim every ENABLED schedule whose `next_run_at <= now` (across tenants),
 *     enqueue each onto the durable jobs queue under its ORIGIN tenant (with a
 *     per-(schedule, minute) idempotency key as belt-and-suspenders), and advance
 *     `next_run_at` to the cron's next occurrence — a missed minute catches up
 *     ONCE, never replays.
 *  3. Run built-in retention GC: prune completed jobs older than the retention
 *     window (wires JobRepository::pruneCompleted into the scheduler).
 *  4. Record the tick's heartbeat ({@see SchedulerHeartbeat}), whether or not
 *     anything was due, so the health probe sees the tick alive (WHIT-1013).
 *
 * `--once` runs a single tick and exits (cron-style / tests); otherwise it loops
 * (sleep between ticks), recycling on `--max-runtime` so a supervisor respawns a
 * fresh process (bounding memory, like queue:work). All times are UTC.
 *
 * No-arg constructable (Database::connect) so CliRunner + public/index.php can
 * dispatch it; deps are injectable for tests.
 */
final class ScheduleRunCommand implements CliCommand
{
    private ScheduledJobRepository $schedules;
    private QueueService $queue;
    private SharedStoreInterface $store;
    private JobRepository $jobs;
    private LoggerInterface $logger;
    /** @var \Closure(int): void */
    private \Closure $sleeper;
    /** @var (\Closure(): void)|null */
    private ?\Closure $syncPluginSchedules;
    private bool $pluginSchedulesSynced = false;
    private ?SchedulerHeartbeat $heartbeat;
    private ?GlobalSettingsRepository $globals;

    /**
     * #2205: the scheduler's repositories hold the raw PDO, so `Database`'s
     * own connection lifetime never rotates it; the scheduler recycles once it
     * has run that long. Null: never, as when a test injects its own deps.
     */
    private ?int $connectionMaxAge = null;
    private ?Database $database = null;

    public function recycleAfterConnectionAge(?int $seconds): void
    {
        $this->connectionMaxAge = $seconds;
    }

    /** The connection wrapper a tick may use: reset after each one, so what a tick lost ends with it (WHIT-2088). */
    public function resetAfterEach(Database $database): void
    {
        $this->database = $database;
    }

    /**
     * @param \Closure(int): void|null $sleeper Idle sleeper (seconds); default sleep(), a no-op in tests.
     * @param (\Closure(): void)|null $syncPluginSchedules Reconciles plugins' declared schedules (WHIT-1031).
     * @param (\Closure(): bool)|null $chatLaterDue Whether a chat reminder or scheduled message is due (WHIT-1500).
     * @param (\Closure(): bool)|null $chatInvitesWaiting Whether an invitation to a plugin's list waits to be sent (WHIT-1749).
     * @param SchedulerHeartbeat|null $heartbeat Where each completed tick is recorded (WHIT-1013).
     * @param (\Closure(): bool)|null $outdated Whether the plugins changed since they were loaded: the scheduler then ends (WHIT-2042).
     */
    public function __construct(
        ?ScheduledJobRepository $schedules = null,
        ?QueueService $queue = null,
        ?SharedStoreInterface $store = null,
        ?JobRepository $jobs = null,
        ?LoggerInterface $logger = null,
        ?\Closure $sleeper = null,
        private ?\Whity\Core\Plugin\PluginRecords $pluginRecords = null,
        ?\Closure $syncPluginSchedules = null,
        ?SchedulerHeartbeat $heartbeat = null,
        ?GlobalSettingsRepository $globals = null,
        private ?\Closure $chatLaterDue = null,
        private ?\Closure $chatInvitesWaiting = null,
        private ?\Closure $outdated = null
    ) {
        $this->logger = $logger ?? new NullLogger();
        if ($schedules === null || $queue === null || $store === null || $jobs === null) {
            $database = Database::connect();
            $this->database = $database;
            $pdo = $database->getPdo();
            $this->connectionMaxAge = $database->getMaxLifetimeSeconds() > 0 ? $database->getMaxLifetimeSeconds() : null;
            $this->chatLaterDue ??= static fn (): bool => \Whity\Core\Chat\ChatLater::anythingDue($pdo);
            $this->chatInvitesWaiting ??= static fn (): bool => \Whity\Core\Chat\Invites\ChatListInviteSending::anyWaiting($pdo);
            $this->pluginRecords ??= new \Whity\Core\Plugin\PluginRecords($pdo);
            $schedules ??= new ScheduledJobRepository($pdo);
            $syncPluginSchedules ??= $this->pluginScheduleSync($schedules, $pdo);
            $queue ??= new QueueService(new JobRepository($pdo));
            $store ??= new DatabaseSharedStore($pdo);
            $jobs ??= new JobRepository($pdo);
            $globals ??= new GlobalSettingsRepository($pdo);
            $heartbeat ??= new SchedulerHeartbeat($globals);
        }
        $this->heartbeat = $heartbeat;
        $this->globals = $globals;
        $this->syncPluginSchedules = $syncPluginSchedules;
        $this->schedules = $schedules;
        $this->queue = $queue;
        $this->store = $store;
        $this->jobs = $jobs;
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
        $startedAt = time();

        $this->logger->info('[schedule:run] started', ['once' => $opts['once']]);
        if ($this->globals === null) {
            // Never in production, where the constructor makes them; said aloud because nothing else would show it.
            $this->logger->error('[schedule:run] started without the global settings: no hourly, daily or monthly job will be queued');
        }

        while (true) {
            // Before the tick, which reads the plugins on disk again.
            if ($this->outdated !== null && ($this->outdated)()) {
                $this->logger->info('[schedule:run] recycling (plugins changed)');
                break;
            }
            try {
                $this->tick($opts['lockTtl'], $opts['retention']);
            } finally {
                $this->database?->resetSessionState();
            }
            // #2205: nothing resolved during one tick is trusted in the next.
            \Whity\Auth\RoleChecker::clearCache();

            if ($opts['once']) {
                break;
            }
            // To the start of the next minute, whatever this round took: otherwise each
            // one starts a little later, until a whole minute is passed over (WHIT-2135).
            ($this->sleeper)($opts['sleep'] === 0 ? 0 : $opts['sleep'] - time() % $opts['sleep']);

            if ($opts['maxRuntime'] > 0 && (time() - $startedAt) >= $opts['maxRuntime']) {
                $this->logger->info('[schedule:run] recycling (max-runtime reached)', ['seconds' => time() - $startedAt]);
                break;
            }
            if ($this->connectionMaxAge !== null && (time() - $startedAt) >= $this->connectionMaxAge) {
                $this->logger->info('[schedule:run] recycling (database connection lifetime reached)', ['seconds' => time() - $startedAt]);
                break;
            }
        }

        return 0;
    }

    /**
     * Run one tick. Returns the number of schedules dispatched (0 if this worker
     * did not win the minute's exactly-once lock).
     */
    public function tick(int $lockTtl, int $retentionSeconds): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $bucket = $now->format('YmdHi');

        // Exactly-once-per-minute across workers: only the first incrementer runs.
        if ($this->store->increment('scheduler:tick:' . $bucket, $lockTtl) !== 1) {
            $this->logger->debug('[schedule:run] tick skipped — another worker owns this minute', ['bucket' => $bucket]);

            return 0;
        }

        // WHIT-1031: declared plugin schedules, on start and every five minutes.
        if ($this->syncPluginSchedules !== null && (!$this->pluginSchedulesSynced || (int) $now->format('i') % 5 === 0)) {
            $this->pluginSchedulesSynced = true;
            try {
                ($this->syncPluginSchedules)();
            } catch (\Throwable $e) {
                $this->logger->error('[schedule:run] plugin schedule sync failed', ['error' => $e->getMessage()]);
            }
        }

        $nowStr = $now->format('Y-m-d H:i:s');
        $dispatched = 0;
        foreach ($this->schedules->claimDue($nowStr) as $schedule) {
            $id = (int) $schedule['id'];
            $tenantId = (int) $schedule['tenant_id'];
            $name = (string) $schedule['name'];

            try {
                $this->queue->dispatch($name, is_array($schedule['payload']) ? $schedule['payload'] : [], [
                    'tenant_id'       => $tenantId,
                    'queue'           => (string) $schedule['queue'],
                    'idempotency_key' => 'sched:' . $id . ':' . $bucket,
                    // A plugin can read its own scheduled runs back (WHIT-1031).
                    'retain_result'   => str_contains($name, ':'),
                ]);
                $next = (new CronExpression((string) $schedule['cron_expression']))->nextRunAfter($now)->format('Y-m-d H:i:s');
                $this->schedules->markRan($id, $nowStr, $next);
                $dispatched++;
            } catch (\Throwable $e) {
                // A bad cron / enqueue failure on one schedule must not abort the
                // whole tick. Log and continue; the row keeps its old next_run_at
                // and is retried next tick.
                $this->logger->error('[schedule:run] failed to dispatch schedule', [
                    'schedule_id' => $id,
                    'name'        => $name,
                    'tenant_id'   => $tenantId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // Built-in retention GC for the durable queue's retained completed jobs.
        $pruned = $this->jobs->pruneCompleted($retentionSeconds);

        // WHIT-1229 (WHIT-315): expired shared-store rows. prune() existed but
        // nothing called it, and several counters are keyed by the minute, hour
        // or day (push budgets, alert and summary e-mails), so every elapsed
        // window stayed in the table for good. One indexed range delete per
        // tick; a failure must not fail the tick.
        $storeExpired = 0;
        try {
            $storeExpired = $this->store->prune();
        } catch (\Throwable $e) {
            $this->logger->error('[schedule:run] shared store prune failed', ['error' => $e->getMessage()]);
        }

        // S.7: uninstalled plugins whose 30 days are over. Once an hour is plenty
        // (once a day while Whity's block is all that stops them),
        // and the queue worker does it because that's where plugin code is loaded.
        $purgeWindow = $this->pluginRecords?->purgeWindow();
        if ($purgeWindow !== null) {
            $this->queue->dispatch(\Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'plugins-purge-' . $purgeWindow,
            ]);
        }

        // WHIT-1014: the Whity store's Verified marks, every 15 minutes. The job fetches only
        // what is due, so a deployment with no store-installed plugin does nothing.
        if ((int) $now->format('i') % 15 === 0) {
            $this->queue->dispatch(\Whity\Core\Queue\Jobs\RefreshStoreMarksJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'plugins-store-marks-' . $bucket,
            ]);
        }

        // #2206: core's own subscription billing (once an hour) and dunning
        // (once a day), only where the operator turned local billing on. Off by
        // default: workspace subscriptions belong to Whity Pay, and these runs
        // issue invoices and lock tenants. Both runs are safe to repeat; the
        // keys keep it to one job per hour and per day.
        if ($this->localBillingEnabled()) {
            $this->queue->dispatch(\Whity\Core\Billing\Jobs\RunSubscriptionBillingJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'billing-run-' . $now->format('YmdH'),
            ]);
            $this->queue->dispatch(\Whity\Core\Billing\Jobs\RunDunningJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'billing-dunning-' . $now->format('Ymd'),
            ]);
        }

        // Once an hour, a day or a month (WHIT-2135).
        if ($this->globals !== null) {
            (new \Whity\Core\Scheduler\DatedJobs($this->globals, $this->queue))->queueDue($now, function (string $job, \Throwable $e): void {
                $this->logger->error('[schedule:run] failed to queue an hourly, daily or monthly job', ['name' => $job, 'error' => $e->getMessage()]);
            });
        }

        // WHIT-1583: connected products' sync jobs that are due, every minute.
        // The worker finds them and queues each one.
        $this->queue->dispatch(\Whity\Core\Connectors\ConnectorsDueJob::NAME, [], [
            'tenant_id' => 0,
            'idempotency_key' => 'connectors-due-' . $now->format('YmdHi'),
        ]);

        // WHIT-1417 (AP.14): booking reminders the queue lost, every five
        // minutes; each reminder is claimed when sent, so it goes out once.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Calendar\BookingReminderSweepJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'calendar-reminder-sweep-' . $bucket,
            ]);
        }

        // WHIT-1518: customers' payments that ran out, reservations to take or let
        // go, and refunds nobody answered about, every five minutes.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Payments\PaymentSweepJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'payments-sweep-' . $bucket,
            ]);
        }

        // WHIT-2155: print jobs nobody took or answered for, with their documents, every five minutes.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Printing\PrintSweepJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'printing-sweep-' . $bucket,
            ]);
        }

        // WHIT-1712: opinions due soon or late, every five minutes; each notice is
        // claimed when sent, so it goes out once.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Document\Opinion\OpinionSweepJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'route-opinions-sweep-' . $bucket,
            ]);
        }

        // WHIT-2154: approvals that were to go and never did, every five minutes; each
        // is claimed when it runs, so it goes once at most.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Agent\HeldProposalSweepJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'agents-held-sweep-' . $bucket,
            ]);
        }

        // WHIT-1339: settled audit rows into the hash chain, every five minutes.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Core\Audit\AuditSealJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'audit-seal-' . $bucket,
            ]);
        }

        // WHIT-2159: sign-in limits that have ended into the activity log, every five minutes.
        if ((int) $now->format('i') % 5 === 0) {
            $this->queue->dispatch(\Whity\Auth\SignInLimitsJob::NAME, [], [
                'tenant_id' => 0,
                'idempotency_key' => 'sign-in-limits-' . $bucket,
            ]);
        }

        // WHIT-1500: chat reminders and messages to send later, in the minute they
        // are due; most minutes have none.
        try {
            if ($this->chatLaterDue !== null && ($this->chatLaterDue)()) {
                $this->queue->dispatch(\Whity\Core\Chat\ChatLaterJob::NAME, [], [
                    'tenant_id' => 0,
                    'idempotency_key' => 'chat-later-' . $bucket,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('[schedule:run] could not look for chat messages put off', ['error' => $e->getMessage()]);
        }

        // WHIT-1749: invitations to the people on plugins' lists, a few a minute
        // and behind every other job; most minutes have none.
        try {
            if ($this->chatInvitesWaiting !== null && ($this->chatInvitesWaiting)()) {
                $this->queue->dispatch(\Whity\Core\Chat\Invites\ChatListInvitesJob::NAME, [], [
                    'tenant_id' => 0,
                    'priority' => \Whity\Core\Chat\Invites\ChatListInvitesJob::PRIORITY,
                    'idempotency_key' => 'chat-invites-' . $bucket,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('[schedule:run] could not look for invitations that wait', ['error' => $e->getMessage()]);
        }

        // WHIT-1013: proof of life, due or not. A failed write must not fail the tick.
        try {
            $this->heartbeat?->beat($now->getTimestamp());
        } catch (\Throwable $e) {
            $this->logger->error('[schedule:run] heartbeat write failed', ['error' => $e->getMessage()]);
        }

        $this->logger->info('[schedule:run] tick complete', [
            'bucket'     => $bucket,
            'dispatched' => $dispatched,
            'pruned'     => $pruned,
            'store_expired' => $storeExpired,
        ]);

        return $dispatched;
    }

    /** #2206: a failed read counts as off, and must not fail the tick. */
    private function localBillingEnabled(): bool
    {
        if ($this->globals === null) {
            return false;
        }
        try {
            return $this->globals->get(\Whity\Core\Settings\SettingsRegistry::BILLING_LOCAL_RUNS_ENABLED) === 'true';
        } catch (\Throwable $e) {
            $this->logger->error('[schedule:run] could not read the local billing setting', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return \Closure(): void
     */
    private function pluginScheduleSync(ScheduledJobRepository $schedules, \PDO $pdo): \Closure
    {
        $loader = null;
        $epoch = new \Whity\Core\Plugin\PluginTopologyEpoch($pdo);
        $killSwitch = \Whity\Core\Plugin\Workspace\CodePluginActivation::killSwitch(static fn (): \PDO => $pdo);
        $activation = new \Whity\Core\Plugin\Workspace\CodePluginActivation($pdo);
        $outsideSyncs = new \Whity\Core\Calendar\OutsideSyncs($pdo);

        return function () use (&$loader, $schedules, $epoch, $killSwitch, $activation, $outsideSyncs): void {
            if ($loader === null) {
                $loadedAt = $epoch->current();
                $loader = \Whity\Core\Queue\PluginJobs::register(new \Whity\Core\Queue\JobRegistry(), null, $this->logger, killSwitch: $killSwitch);
                if ($loader !== null) {
                    $this->outdated = \Whity\Core\Queue\PluginJobs::outdated($epoch->current(...), $loader, $loadedAt, $this->logger);
                }
            } else {
                $loader->reload();
            }
            if ($loader !== null) {
                (new \Whity\Core\Scheduler\PluginSchedules($schedules, $this->logger))->sync($loader->collectSchedules());
                // WHIT-2075: a plugin that was disabled, removed or turned off takes its
                // outside events off people's calendars, and brings them back with it.
                $activation->resetRequest();
                $loader->setWorkspaceActivation($activation);
                $outsideSyncs->settle($loader->pluginIsOn(...));
            }
        };
    }

    /**
     * @param list<string> $argv
     * @return array{once: bool, sleep: int, maxRuntime: int, lockTtl: int, retention: int}
     */
    private static function parseOptions(array $argv): array
    {
        return [
            'once'       => in_array('--once', $argv, true),
            'sleep'      => self::intOpt($argv, 'sleep', 60),          // a tick at each multiple of this many seconds
            'maxRuntime' => self::intOpt($argv, 'max-runtime', 0),     // seconds; 0 = unlimited
            'lockTtl'    => self::intOpt($argv, 'lock-ttl', 300),      // per-minute tick lock TTL (s)
            'retention'  => self::intOpt($argv, 'job-retention', 86400), // completed-job retention (s)
        ];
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
}
