<?php

declare(strict_types=1);

namespace Whity\Core\Health;

use PDO;
use Throwable;
use Whity\Core\Calendar\BusyCheckFailures;
use Whity\Core\Document\Render\RenderServiceClientInterface;
use Whity\Core\Scheduler\SchedulerHeartbeat;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Samples the health of each component this deployment depends on.
 *
 * Runs INSIDE the app (scheduled tick), so it sees things no outside prober
 * can: real database latency, queue backlog age, whether the scheduler is still
 * ticking. What it CANNOT see is itself being down — if the app is not running,
 * nothing here executes and no sample is written. That blind spot is exactly
 * why {@see \Whity\Cli\Commands\HealthWatchCommand} exists as a separate
 * process; the two together cover both failure shapes.
 *
 * Every probe is individually guarded: one component failing to answer must
 * record THAT component as down, never abort the tick and leave the rest of the
 * page stale — a status page that stops updating during an incident is worse
 * than no status page. That guarantee now also covers PLUGIN-contributed
 * probes ({@see HealthProbeRegistry}): a plugin's dependency going down, or its
 * probe throwing outright, records that plugin's component as down and leaves
 * every core component sampled exactly as before.
 */
final class HealthProbe
{
    /** Beyond this, the database is answering but unhappy. */
    private const DB_DEGRADED_MS = 250;

    /** A queue whose oldest pending job is older than this is not keeping up. */
    private const QUEUE_DEGRADED_SECONDS = 300;
    private const QUEUE_DOWN_SECONDS = 1800;

    /** The scheduler ticks every minute; this much silence means it stopped. */
    private const SCHEDULER_DEGRADED_SECONDS = 300;
    private const SCHEDULER_DOWN_SECONDS = 900;

    /**
     * @param HealthProbeRegistry|null $registry The component catalogue. Null
     *        means "core's four, exactly as before" — the registry is a widening
     *        of what is sampled, never a precondition for sampling at all, so a
     *        host that has not wired one still collects a full status page.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly HealthSampleRepository $samples,
        private readonly ?RenderServiceClientInterface $renderService = null,
        private readonly ?HealthProbeRegistry $registry = null,
    ) {
    }

    /**
     * Samples successfully WRITTEN by the most recent {@see runAll()}.
     *
     * Not the same number as the components probed. {@see runOne()} swallows a
     * failed INSERT on purpose (a database that is down cannot be told that it
     * is down), so "the probe ran" has never implied "an observation exists".
     * The collector needs the difference: its own liveness claim is "I recorded
     * a sample", and a claim it cannot substantiate is the whole bug class this
     * counter closes.
     */
    private int $recordedCount = 0;

    /**
     * Probe everything and persist one sample per component.
     *
     * @return array<string, HealthStatus> What was recorded, for CLI output.
     */
    public function runAll(): array
    {
        $this->recordedCount = 0;
        $results = [];
        foreach ($this->registry?->getAll() ?? HealthProbeRegistry::CORE_PROBES as $component) {
            $results[$component] = $this->runOne($component);
        }

        return $results;
    }

    /** How many samples the last {@see runAll()} actually persisted. */
    public function recordedCount(): int
    {
        return $this->recordedCount;
    }

    private function runOne(string $component): HealthStatus
    {
        try {
            // Core's four are matched BY NAME here, before the registry is ever
            // consulted, so no contributed probe can intercept them even if the
            // namespacing that already prevents it were somehow bypassed.
            [$status, $latency, $detail] = match ($component) {
                'database' => $this->probeDatabase(),
                'queue' => $this->probeQueue(),
                'scheduler' => $this->probeScheduler(),
                'render' => $this->probeRender(),
                'calendars' => $this->probeCalendars(),
                default => $this->probeContributed($component),
            };
        } catch (Throwable $e) {
            // A probe that throws IS a down signal for its component, not a
            // reason to lose the rest of the tick.
            $status = HealthStatus::Down;
            $latency = null;
            $detail = $e->getMessage();
        }

        try {
            $this->samples->record($component, $status, 'internal', $latency, $detail);
            $this->recordedCount++;
        } catch (Throwable) {
            // If the database is the thing that is down we cannot record that we
            // noticed. The external watchdog covers this case. The counter is
            // deliberately NOT incremented here: an unwritten observation must
            // never contribute to the collector's "I am recording" claim.
        }

        return $status;
    }

    /**
     * Run a PLUGIN-contributed probe (WC-status-probes).
     *
     * The registry hands back the plugin's own callable; the surrounding
     * try/catch in {@see runOne()} is what makes contributing one safe — a
     * probe that throws, or returns something that is not a
     * {@see \Whity\Sdk\Health\ProbeResult}, records ITS component as down and
     * the pass continues to the next component.
     *
     * An unknown component (registered nowhere, or a core key reaching here,
     * which cannot happen) keeps the historical default of "nothing to say" =
     * operational, so this arm never invents an outage.
     *
     * @return array{0: HealthStatus, 1: ?int, 2: ?string}
     */
    private function probeContributed(string $component): array
    {
        $definition = $this->registry?->definitionFor($component);
        if ($definition === null) {
            return [HealthStatus::Unknown, null, 'no probe is defined for this component'];
        }

        $result = $definition->run();

        // ProbeResult's private constructor guarantees one of the three states,
        // so from() cannot fail here; if a future SDK widened it, the ValueError
        // would land in runOne()'s boundary and read as "that component is down"
        // — the honest reading of a probe the host cannot interpret.
        return [
            HealthStatus::from($result->status),
            $result->latencyMs,
            $result->detail,
        ];
    }

    /** @return array{0: HealthStatus, 1: ?int, 2: ?string} */
    private function probeDatabase(): array
    {
        $start = microtime(true);
        $this->pdo->query('SELECT 1');
        $ms = (int) round((microtime(true) - $start) * 1000);

        return [
            $ms > self::DB_DEGRADED_MS ? HealthStatus::Degraded : HealthStatus::Operational,
            $ms,
            $ms > self::DB_DEGRADED_MS ? "SELECT 1 took {$ms}ms" : null,
        ];
    }

    /**
     * Backlog AGE, not depth: a thousand jobs enqueued a second ago is a busy
     * queue, while one job stuck for an hour is a broken worker. Depth alone
     * cannot tell those apart.
     *
     * @return array{0: HealthStatus, 1: ?int, 2: ?string}
     */
    private function probeQueue(): array
    {
        if (!$this->tableExists('jobs')) {
            return [HealthStatus::Unknown, null, 'the jobs table does not exist — migrations may not have run'];
        }

        // @tenant-guard-ignore: queue health is a property of the DEPLOYMENT, not of any one tenant — a stuck worker starves every tenant's jobs, so this reads the backlog across all of them (as the scheduler tick does). No tenant data is returned: the result is a single timestamp.
        $stmt = $this->pdo->query(
            // What a closing workspace waits for says nothing about the worker.
            "SELECT MIN(available_at) AS oldest FROM jobs WHERE status = 'pending' AND " . \Whity\Core\Tenant\WorkspaceLifecycle::open('jobs.tenant_id')
        );
        $oldest = $stmt ? ($stmt->fetch(PDO::FETCH_ASSOC)['oldest'] ?? null) : null;
        if ($oldest === null) {
            return [HealthStatus::Operational, null, null];
        }

        $ageSeconds = max(0, time() - (int) strtotime((string) $oldest));
        $status = match (true) {
            $ageSeconds >= self::QUEUE_DOWN_SECONDS => HealthStatus::Down,
            $ageSeconds >= self::QUEUE_DEGRADED_SECONDS => HealthStatus::Degraded,
            default => HealthStatus::Operational,
        };

        return [
            $status,
            null,
            $status === HealthStatus::Operational ? null : "oldest pending job is {$ageSeconds}s old",
        ];
    }

    /**
     * `schedule:run` records its own heartbeat on every tick it completes,
     * whether or not any schedule was due ({@see SchedulerHeartbeat}), so the
     * tick's liveness no longer depends on an install having schedules at all
     * (WHIT-1013). Unknown only when it has never ticked.
     *
     * @return array{0: HealthStatus, 1: ?int, 2: ?string}
     */
    private function probeScheduler(): array
    {
        if (!$this->tableExists('app_settings')) {
            return [HealthStatus::Unknown, null, 'the app_settings table does not exist — migrations may not have run'];
        }

        $last = (new SchedulerHeartbeat(new GlobalSettingsRepository($this->pdo)))->lastTick();
        if ($last === null) {
            // The tick has never run. Reporting that as operational is what let
            // this component show 100% uptime while nothing was scheduling.
            return [HealthStatus::Unknown, null, 'the scheduler has never ticked'];
        }

        $ageSeconds = max(0, time() - $last);
        $status = match (true) {
            $ageSeconds >= self::SCHEDULER_DOWN_SECONDS => HealthStatus::Down,
            $ageSeconds >= self::SCHEDULER_DEGRADED_SECONDS => HealthStatus::Degraded,
            default => HealthStatus::Operational,
        };

        return [
            $status,
            null,
            $status === HealthStatus::Operational ? null : "last scheduler tick was {$ageSeconds}s ago",
        ];
    }

    /**
     * External calendars (WHIT-1440, design section 39 §5.4, AP.17): how many
     * times in the last hour a person's Google or Microsoft calendar could
     * not be read. Booking stays open when one fails, and each workspace sees
     * its own on the calendar, so this only counts: one workspace's expired
     * sign-in is not an outage. Operational, with the count as the detail.
     *
     * @return array{0: HealthStatus, 1: ?int, 2: ?string}
     */
    private function probeCalendars(): array
    {
        if (!$this->tableExists('calendar_busy_check_failures')) {
            return [HealthStatus::Unknown, null, 'the calendar_busy_check_failures table does not exist — migrations may not have run'];
        }
        $count = (new BusyCheckFailures($this->pdo))->countSince(new \DateTimeImmutable('-1 hour', new \DateTimeZone('UTC')));

        return [HealthStatus::Operational, null, $count === 0 ? null : "{$count} external calendar checks failed in the last hour"];
    }

    /**
     * Whether a print would go through, from the SAME readiness answer the
     * print paths act on (WHIT-1720): the renderer answers, serves this app's
     * render contract and takes its secret. "It answers" alone is not health: a
     * renderer moved to a release this app refuses answers every check while
     * every print fails.
     *
     * Printing is optional, so not set up, or switched off by an
     * administrator, is unknown rather than down.
     *
     * @return array{0: HealthStatus, 1: ?int, 2: ?string}
     */
    private function probeRender(): array
    {
        if ($this->renderService === null) {
            return [HealthStatus::Unknown, null, 'no render service is configured'];
        }
        if (!$this->printingSwitchedOn()) {
            return [HealthStatus::Unknown, null, 'printing is switched off (documents.render_enabled)'];
        }

        $start = microtime(true);
        $readiness = $this->renderService->readiness(true);
        $ms = (int) round((microtime(true) - $start) * 1000);

        return match (true) {
            $readiness->isReady() => [HealthStatus::Operational, $ms, null],
            $readiness->isSetUp() => [HealthStatus::Down, $ms, $readiness->message . '. ' . $readiness->fix],
            default => [HealthStatus::Unknown, null, $readiness->message . '. ' . $readiness->fix],
        };
    }

    /** The operator's switch; on when it was never saved, or can't be read. */
    private function printingSwitchedOn(): bool
    {
        try {
            $stored = (new GlobalSettingsRepository($this->pdo))->get(SettingsRegistry::DOCUMENTS_RENDER_ENABLED);
        } catch (Throwable) {
            return true;
        }

        return ($stored ?? 'true') === 'true';
    }

    private function tableExists(string $table): bool
    {
        try {
            $this->pdo->query("SELECT 1 FROM {$table} LIMIT 1");

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
