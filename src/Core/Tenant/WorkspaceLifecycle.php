<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use PDO;
use PDOException;
use Whity\Core\Privacy\PrivatePeople;

/**
 * Whether a workspace is open (WHIT-1368, design section 36, MW.6).
 *
 * A workspace that is being deleted goes active, closing, purging, deleted
 * (migration 474). While it is closing, one mark on its row says so and nothing
 * else changes, so keeping it is taking the mark away. Everything that would
 * run in the workspace asks here first:
 *
 *  - requests: {@see \Whity\Http\Middleware\ClosedWorkspaces}, through the gate
 *    on {@see TenantContext::setTenantId()}, so a new way in is covered too;
 *  - minting a session: {@see \Whity\Auth\AuthHandler};
 *  - workers: {@see self::OPEN}, in the queries that claim the next job, event,
 *    schedule or webhook. What waits is untouched and not counted as failed;
 *  - emails: {@see \Whity\Core\Mail\EmailGate}.
 *
 * `purging` and `deleted` answer like a workspace that doesn't exist.
 */
final class WorkspaceLifecycle
{
    public const ACTIVE = 'active';
    public const CLOSING = 'closing';
    public const PURGING = 'purging';
    public const DELETED = 'deleted';

    /**
     * For a query over many workspaces: true for a row whose workspace is open.
     * `%s` is the column naming the workspace.
     */
    private const OPEN = "NOT EXISTS (SELECT 1 FROM tenants closed_ws WHERE closed_ws.id = %s AND closed_ws.lifecycle <> 'active')";

    /** Jobs that still run while a workspace is closing: the owners' own copy of it. */
    private const JOBS_WHILE_CLOSING = [Export\WorkspaceExportJob::NAME];

    public function __construct(private readonly PDO $db)
    {
    }

    /** The condition that leaves out closed workspaces' rows, for a claim across workspaces. */
    public static function open(string $column): string
    {
        return sprintf(self::OPEN, $column);
    }

    /** The same for the job queue, where the owners' copy still gets made. */
    public static function openForJob(string $table): string
    {
        $names = "'" . implode("', '", self::JOBS_WHILE_CLOSING) . "'";

        return '(' . self::open($table . '.tenant_id') . " OR ({$table}.name IN ({$names})
            AND EXISTS (SELECT 1 FROM tenants closing_ws WHERE closing_ws.id = {$table}.tenant_id AND closing_ws.lifecycle = 'closing')))";
    }

    public function isOpen(int $tenantId): bool
    {
        return $this->stateOf($tenantId)['state'] === self::ACTIVE;
    }

    /**
     * Read fresh every time: a worker or a second server must see it at once.
     *
     * @return array{state: string, purge_at: ?string}
     */
    public function stateOf(int $tenantId): array
    {
        $open = ['state' => self::ACTIVE, 'purge_at' => null];
        if ($tenantId === 0) {
            return $open;
        }
        try {
            $stmt = $this->db->prepare('SELECT lifecycle, deletion_purge_at FROM tenants WHERE id = :id');
            $stmt->execute([':id' => $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // The code can be newer than the database for the minutes of an
            // update. Without the column nothing can be closing. Any other
            // failure goes up: it must not read as "open".
            if (self::isMissingColumn($e)) {
                return $open;
            }
            throw $e;
        }
        if (!is_array($row)) {
            return $open;
        }

        return ['state' => (string) $row['lifecycle'], 'purge_at' => $row['deletion_purge_at'] !== null ? (string) $row['deletion_purge_at'] : null];
    }

    /**
     * What a signed-in person is told when a closed workspace refuses them, or
     * null when it is open. Owners are told how to go on; the rest who to ask.
     * A private person (a customer, a learner) is not told anybody's name.
     *
     * @return array{message: string, more: array<string, mixed>}|null
     */
    public function refusalFor(int $tenantId, int $profileId): ?array
    {
        $now = $this->stateOf($tenantId);
        if ($now['state'] === self::ACTIVE) {
            return null;
        }
        if ($now['state'] !== self::CLOSING) {
            // As for a workspace that doesn't exist.
            return ['message' => 'Access to the requested tenant is forbidden', 'more' => []];
        }
        $owners = new WorkspaceOwners($this->db);
        $more = ['code' => 'workspace_closing', 'closes_at' => $now['purge_at']];
        if ($owners->isOwner($tenantId, $profileId)) {
            return ['message' => 'This workspace is closing, so nothing in it can change. Keep the workspace to use it again.', 'more' => $more];
        }
        if (!$this->isStaff($tenantId, $profileId) || PrivatePeople::includes($this->db, $profileId, $tenantId)) {
            return ['message' => 'This workspace is closing.', 'more' => $more];
        }
        $names = array_values(array_filter(array_map(static fn (array $o): string => trim($o['display_name']), $owners->list($tenantId))));

        return ['message' => 'This workspace is closing. Ask an owner if you still need it.', 'more' => $more + ['owners' => $names]];
    }

    /** Whether this person may sign in to it: anybody while it is open, its owners while it is closing. */
    public function admits(int $tenantId, int $profileId): bool
    {
        $state = $this->stateOf($tenantId)['state'];

        return $state === self::ACTIVE
            || ($state === self::CLOSING && (new WorkspaceOwners($this->db))->isOwner($tenantId, $profileId));
    }

    private function isStaff(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM memberships WHERE tenant_id = :t AND profile_id = :p AND status = 'active' AND kind <> 'customer' LIMIT 1");
        $stmt->execute([':t' => $tenantId, ':p' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    private static function isMissingColumn(PDOException $e): bool
    {
        return $e->getCode() === '42703' || str_contains($e->getMessage(), 'no such column');
    }
}
