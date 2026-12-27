<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Auth\SessionService;
use Whity\Core\Identity\MembershipRepository;

/**
 * Pausing one person's access to one workspace, and giving it back (WHIT-2091).
 *
 * Every way in asks for an active membership each time, so keys, connected apps
 * and lent rights are refused while it is suspended and work again afterwards:
 * a suspension pauses, only {@see MemberDeparture} ends. Browser sessions do end
 * here, so the person signs in again when they are let back in. Their other
 * workspaces are untouched.
 *
 * A registration that was turned down is stored as suspended too, with
 * `rejected_at`. That one is answered under Approvals and never here.
 */
final class MemberSuspension
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return bool false when they were not in the workspace, or suspended already */
    public function suspend(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE memberships SET status = :to WHERE tenant_id = :t AND profile_id = :p AND status = :from'
        );
        $stmt->execute([
            ':to' => MembershipRepository::STATUS_SUSPENDED, ':t' => $tenantId, ':p' => $profileId,
            ':from' => MembershipRepository::STATUS_ACTIVE,
        ]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        (new SessionService($this->db))->revokeAllExcept($profileId, $tenantId, '');
        RoleChecker::clearCache();

        return true;
    }

    /** @return bool false when there was nothing suspended to give back */
    public function giveBack(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE memberships SET status = :to WHERE tenant_id = :t AND profile_id = :p AND status = :from AND rejected_at IS NULL'
        );
        $stmt->execute([
            ':to' => MembershipRepository::STATUS_ACTIVE, ':t' => $tenantId, ':p' => $profileId,
            ':from' => MembershipRepository::STATUS_SUSPENDED,
        ]);
        RoleChecker::clearCache();

        return $stmt->rowCount() > 0;
    }

    /**
     * What a suspended person holds here, the primary role first. In a
     * transaction the rows stay as read until it ends, so a role changed or a
     * person removed in the same moment waits, or is seen here.
     *
     * @return list<array{role_id: int, ou_id: int|null, kind: string}>
     */
    public function held(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT role_id, ou_id, kind FROM memberships
              WHERE tenant_id = :t AND profile_id = :p AND status = :status AND rejected_at IS NULL
              ORDER BY is_primary DESC, id ASC'
            . ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':t' => $tenantId, ':p' => $profileId, ':status' => MembershipRepository::STATUS_SUSPENDED]);

        return array_values(array_map(static fn (array $row): array => [
            'role_id' => (int) $row['role_id'],
            'ou_id' => $row['ou_id'] === null ? null : (int) $row['ou_id'],
            'kind' => (string) $row['kind'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }
}
