<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Connectors\ConnectorSyncJob;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\Deletion\WorkspacePurgeJob;
use Whity\Core\Tenant\Export\WorkspaceExportJob;

/**
 * Jobs that were cut off, for the operator (WHIT-2033): over all workspaces,
 * one line for each workspace and kind of job however often it happened. The
 * operator runs them again or leaves them; nobody else. The kinds that are safe
 * to run twice went again by themselves ({@see StoppedJobWords::AGAIN}).
 *
 * @phpstan-type Stopped array{id: int, name: string, workspace: string, times: int, started_at: ?string, stopped_at: string, can_run: bool}
 */
final class StoppedJobs
{
    /** Goes on by itself, at its next run ({@see \Whity\Core\Connectors\ConnectorsDueJob}). */
    private const BY_ITSELF = [ConnectorSyncJob::NAME];

    /**
     * Half a deletion, until a test shows that a second run finishes it; and a
     * copy, which a second run finds taken and leaves ({@see WorkspaceExportJob}).
     */
    private const NOT_AGAIN = [WorkspacePurgeJob::NAME, WorkspaceExportJob::NAME];

    private const MOST = 100;

    /** @param \Closure(string): bool $known whether something still runs jobs of this name */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $known,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** @return list<Stopped> newest first */
    public function list(): array
    {
        // @tenant-guard-ignore: the operator's list over all workspaces; the callers check the system workspace.
        $stmt = $this->db->prepare(
            "SELECT MAX(j.id) AS id, j.name, t.name AS workspace, COUNT(*) AS times, MAX(j.reserved_at) AS started_at, MAX(j.updated_at) AS stopped_at
               FROM jobs j JOIN tenants t ON t.id = j.tenant_id
              WHERE j.status = 'stopped' AND j.name <> :itself
              GROUP BY j.tenant_id, t.name, j.name
              ORDER BY MAX(j.updated_at) DESC, MAX(j.id) DESC LIMIT " . self::MOST
        );
        $stmt->execute([':itself' => self::BY_ITSELF[0]]);

        return array_map(fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'workspace' => (string) $r['workspace'],
            'times' => (int) $r['times'],
            'started_at' => is_string($r['started_at']) ? $r['started_at'] : null,
            'stopped_at' => (string) $r['stopped_at'],
            'can_run' => $this->canRun((string) $r['name']),
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Run a line's jobs again. False when it isn't there any more, or may not run
     * again. `attempts` goes on, never back: it tells an old worker's turn from
     * the new one ({@see JobRepository::markCompleted()}).
     */
    public function runAgain(int $id, int $actor): bool
    {
        return $this->settle($id, $actor, 'job.run_again', "status = 'pending', max_attempts = max_attempts + attempts, reserved_at = NULL, available_at = NOW()", true);
    }

    /** Leave them: they never run, and the line goes. */
    public function leave(int $id, int $actor): bool
    {
        return $this->settle($id, $actor, 'job.left', "status = 'dead', reserved_at = NULL", false);
    }

    private function canRun(string $name): bool
    {
        return !in_array($name, self::NOT_AGAIN, true) && ($this->known)($name);
    }

    /** All of the line the operator saw: the ones up to this id, never one that stopped since. */
    private function settle(int $id, int $actor, string $action, string $set, bool $run): bool
    {
        // @tenant-guard-ignore: the operator settles a line of any workspace; the callers check the system workspace.
        $stmt = $this->db->prepare("SELECT tenant_id, name FROM jobs WHERE id = :id AND status = 'stopped'");
        $stmt->execute([':id' => $id]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($job) || in_array($job['name'], self::BY_ITSELF, true) || ($run && !$this->canRun((string) $job['name']))) {
            return false;
        }
        $change = $this->db->prepare("UPDATE jobs SET {$set}, updated_at = NOW() WHERE tenant_id = :tid AND name = :name AND id <= :id AND status = 'stopped'");
        $change->execute([':tid' => $job['tenant_id'], ':name' => $job['name'], ':id' => $id]);
        if ($change->rowCount() === 0) {
            return false; // Somebody else was first.
        }
        $this->audit?->record($action, [
            'tenant_id' => SettingsService::SYSTEM_TENANT_ID,
            'actor_user_id' => $actor,
            'target_type' => 'job',
            'target_id' => $id,
            'metadata' => ['name' => StoppedJobWords::of((string) $job['name'])['label']['en'], 'job' => $job['name'], 'workspace' => (int) $job['tenant_id'], 'times' => $change->rowCount()],
        ]);

        return true;
    }
}
