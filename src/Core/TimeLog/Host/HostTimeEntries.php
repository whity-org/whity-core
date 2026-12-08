<?php

declare(strict_types=1);

namespace Whity\Core\TimeLog\Host;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Sdk\Time\TimeEntries;
use Whity\Sdk\Time\TimeEntry;
use Whity\Sdk\Time\TimeRejected;

/**
 * The time log for plugins (SDK 1.185, WHIT-1466), in the workspace the call
 * runs in ({@see TenantContext}, read on every call and never kept). Writes
 * log the acting person's own time after checking they are in the workspace
 * and hold `time:log`, as the routes do. Core's refusals become
 * {@see TimeRejected} with a stable reason.
 */
final class HostTimeEntries implements TimeEntries
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly TimeLog $timeLog,
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function log(int $actingProfileId, array $data, ?string $externalRef = null): TimeEntry
    {
        $tenantId = $this->tenant();
        $this->writer($tenantId, $actingProfileId);
        $result = self::run(fn (): array => $this->timeLog->log($tenantId, $actingProfileId, $data, ['source' => 'plugin', 'external_ref' => $externalRef]));

        return TimeEntry::fromArray($result['entry']);
    }

    public function forPerson(int $profileId, string $from, string $to): array
    {
        $tenantId = $this->tenant();
        $result = self::run(fn (): array => $this->timeLog->entries($tenantId, $profileId, false, ['from' => $from, 'to' => $to, 'profile_id' => $profileId]));

        return array_map(static fn (array $e): TimeEntry => TimeEntry::fromArray($e), $result['data']);
    }

    public function codes(): array
    {
        $tenantId = $this->tenant();

        return self::run(fn (): array => $this->timeLog->codes($tenantId));
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new TimeRejected('The time log needs a workspace, and this call has none.', 403, null, TimeRejected::NO_WORKSPACE);
        }

        return $id;
    }

    private function writer(int $tenantId, int $profileId): void
    {
        $member = $profileId > 0 && $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        if (!$member) {
            throw new TimeRejected('That person is not in this workspace.', 403, null, TimeRejected::FORBIDDEN);
        }
        if (!($this->hasPermission)($profileId, CorePermissions::TIME_LOG, $tenantId)) {
            throw new TimeRejected('That person can\'t log time here (time:log).', 403, null, TimeRejected::FORBIDDEN);
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (TimeLogRejectedException $e) {
            $field = $e->extra['field'] ?? null;
            $reason = match ($e->status) {
                403 => TimeRejected::FORBIDDEN,
                404 => TimeRejected::NOT_FOUND,
                409 => TimeRejected::CONFLICT,
                default => TimeRejected::INVALID,
            };

            throw new TimeRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, $reason);
        }
    }
}
