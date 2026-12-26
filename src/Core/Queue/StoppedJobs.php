<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Connectors\ConnectorSyncJob;
use Whity\Core\Events\FailedEvents;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\Export\WorkspaceExportJob;

/**
 * Jobs that were cut off (WHIT-2033) or failed on every try (WHIT-2143), for the
 * operator: over all workspaces, one line for each workspace and kind of job
 * however often it happened. Events that failed on every try stand among them. A dead job is settled once it has a `result`. The
 * operator runs them again or leaves them; nobody else. The kinds that are safe
 * to run twice went again by themselves ({@see StoppedJobWords::AGAIN}).
 *
 * @phpstan-type Stopped array{id: string, name: string, workspace: string, times: int, started_at: ?string, stopped_at: string, failed: bool, can_run: bool}
 */
final class StoppedJobs
{
    /** Goes on by itself, at its next run ({@see \Whity\Core\Connectors\ConnectorsDueJob}). */
    private const BY_ITSELF = [ConnectorSyncJob::NAME];

    /** A copy: a second run finds it taken and leaves it ({@see WorkspaceExportJob}). */
    private const NOT_AGAIN = [WorkspaceExportJob::NAME];

    private const MOST = 100;

    /** Older failures are history: running them again now would surprise people. */
    private const FAILED_DAYS = 14;

    /** @param \Closure(string): bool $known whether something still runs jobs of this name */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $known,
        private readonly ?AuditLogger $audit = null,
        private readonly ?FailedEvents $events = null,
    ) {
    }

    /** @return list<Stopped> newest first */
    public function list(): array
    {
        // @tenant-guard-ignore: the operator's list over all workspaces; the callers check the system workspace.
        $stmt = $this->db->prepare(
            "SELECT MAX(j.id) AS id, j.name, t.name AS workspace, j.status, COUNT(*) AS times, MAX(j.reserved_at) AS started_at, MAX(j.updated_at) AS stopped_at
               FROM jobs j JOIN tenants t ON t.id = j.tenant_id
              WHERE (j.status = 'stopped' OR (j.status = 'dead' AND j.result IS NULL AND j.updated_at > :since)) AND j.name <> :itself
              GROUP BY j.tenant_id, t.name, j.name, j.status
              ORDER BY MAX(j.updated_at) DESC, MAX(j.id) DESC LIMIT " . self::MOST
        );
        $stmt->execute([':itself' => self::BY_ITSELF[0], ':since' => self::since()]);

        $jobs = array_map(fn (array $r): array => [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'workspace' => (string) $r['workspace'],
            'times' => (int) $r['times'],
            'started_at' => is_string($r['started_at']) ? $r['started_at'] : null,
            'stopped_at' => (string) $r['stopped_at'],
            'failed' => $r['status'] === 'dead',
            'can_run' => $this->canRun((string) $r['name']),
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
        $events = array_map(static fn (array $e): array => [
            'id' => $e['id'],
            'name' => StoppedJobWords::EVENT . $e['area'],
            'workspace' => $e['workspace'],
            'times' => $e['times'],
            'started_at' => null,
            'stopped_at' => $e['stopped_at'],
            'failed' => true,
            'can_run' => true,
        ], $this->events?->list(self::since(), self::MOST) ?? []);
        if ($events === []) {
            return $jobs;
        }
        $all = [...$jobs, ...$events];
        usort($all, static fn (array $a, array $b): int => strcmp($b['stopped_at'], $a['stopped_at']));

        return array_slice($all, 0, self::MOST);
    }

    /**
     * Run a line's jobs again. False when it isn't there any more, or may not run
     * again. `attempts` goes on, never back: it tells an old worker's turn from
     * the new one ({@see JobRepository::markCompleted()}).
     */
    public function runAgain(string $id, int $actor): bool
    {
        return $this->settle($id, $actor, 'job.run_again', "status = 'pending', max_attempts = max_attempts + attempts, reserved_at = NULL, available_at = NOW()", true);
    }

    /** Leave them: they never run, and the line goes. */
    public function leave(string $id, int $actor): bool
    {
        return $this->settle($id, $actor, 'job.left', "status = 'dead', reserved_at = NULL, result = '{\"settled\":\"left\"}'", false);
    }

    private static function since(): string
    {
        return date('Y-m-d H:i:s', time() - self::FAILED_DAYS * 86400);
    }

    private function canRun(string $name): bool
    {
        return !in_array($name, self::NOT_AGAIN, true) && ($this->known)($name);
    }

    /** All of the line the operator saw: the ones up to this id, never one that stopped since. */
    private function settle(string $id, int $actor, string $action, string $set, bool $run): bool
    {
        if (!ctype_digit($id)) {
            $event = $this->events?->settle($id, $run, self::since());
            if ($event === null) {
                return false;
            }
            $this->note($action, $id, $actor, StoppedJobWords::EVENT . $event['area'], $event['tenant_id'], $event['times']);

            return true;
        }
        // @tenant-guard-ignore: the operator settles a line of any workspace; the callers check the system workspace.
        $stmt = $this->db->prepare("SELECT tenant_id, name, status FROM jobs WHERE id = :id AND (status = 'stopped' OR (status = 'dead' AND result IS NULL AND updated_at > :since))");
        $stmt->execute([':id' => $id, ':since' => self::since()]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($job) || in_array($job['name'], self::BY_ITSELF, true) || ($run && !$this->canRun((string) $job['name']))) {
            return false;
        }
        $change = $this->db->prepare("UPDATE jobs SET {$set}, updated_at = NOW() WHERE tenant_id = :tid AND name = :name AND id <= :id AND status = :status AND result IS NULL AND (status = 'stopped' OR updated_at > :since)");
        $change->execute([':tid' => $job['tenant_id'], ':name' => $job['name'], ':id' => $id, ':status' => $job['status'], ':since' => self::since()]);
        if ($change->rowCount() === 0) {
            return false; // Somebody else was first.
        }
        $this->note($action, $id, $actor, (string) $job['name'], (int) $job['tenant_id'], $change->rowCount());

        return true;
    }

    private function note(string $action, string $id, int $actor, string $name, int $workspace, int $times): void
    {
        $this->audit?->record($action, [
            'tenant_id' => SettingsService::SYSTEM_TENANT_ID,
            'actor_user_id' => $actor,
            'target_type' => 'job',
            'target_id' => ctype_digit($id) ? (int) $id : null,
            'metadata' => ['name' => StoppedJobWords::of($name)['label']['en'], 'job' => $name, 'workspace' => $workspace, 'times' => $times] + (ctype_digit($id) ? [] : ['event' => $id]),
        ]);
    }
}
