<?php

declare(strict_types=1);

namespace Whity\Core\ApiKeys;

use PDO;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\MembershipRepository;

/**
 * Service accounts: who a workspace's own API keys act as (WHIT-1497, design
 * section 46 §3.1).
 *
 * A service account is a profile that can never sign in (`auth_method`
 * 'service', which is terminal) with one membership in one workspace, of status
 * 'service'. It has a role like anyone else, so what it may do is the role's
 * permissions at the time of each call, and what it made carries its name. It
 * has no email, is not staff, takes no seat and is on no people list or picker.
 *
 * TENANT-OWNED reads: every membership statement binds `tenant_id`.
 */
final class ServiceAccounts
{
    public const NAME_MAX = 120;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Makes a service account in a workspace, with a role there. Returns its profile id. */
    public function create(int $tenantId, string $name, int $roleId): int
    {
        // Unscoped by design: profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $profile = $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, auth_method, created_at, updated_at)
             VALUES (:name, '', :auth_method, NOW(), NOW()) RETURNING id"
        );
        $profile->execute([':name' => $name, ':auth_method' => AuthMethod::SERVICE]);
        $profileId = (int) $profile->fetchColumn();
        $profile->closeCursor();

        $membership = $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             VALUES (:profile_id, :tenant_id, :role_id, :status, NOW())'
        );
        $membership->execute([
            ':profile_id' => $profileId,
            ':tenant_id' => $tenantId,
            ':role_id' => $roleId,
            ':status' => MembershipRepository::STATUS_SERVICE,
        ]);

        return $profileId;
    }

    /**
     * A workspace's service accounts, by name. Not the ones plugins act as
     * (WHIT-1592, `plugin_actors`): those are the plugin's, with the plugin's
     * role, and no API key acts as them.
     *
     * @return list<array{id: int, name: string, role: array{id: int, name: string}}>
     */
    public function list(int $tenantId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.display_name, r.id AS role_id, r.name AS role_name
               FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
               JOIN roles r ON r.id = m.role_id
              WHERE m.tenant_id = :tenant_id AND m.status = :status
                AND NOT EXISTS (
                    SELECT 1 FROM plugin_actors pa WHERE pa.tenant_id = m.tenant_id AND pa.profile_id = m.profile_id
                )
              ORDER BY LOWER(p.display_name), p.id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':status' => MembershipRepository::STATUS_SERVICE]);

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['display_name'],
            'role' => ['id' => (int) $r['role_id'], 'name' => (string) $r['role_name']],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array{id: int, name: string, role: array{id: int, name: string}}|null */
    public function get(int $tenantId, int $profileId): ?array
    {
        foreach ($this->list($tenantId) as $account) {
            if ($account['id'] === $profileId) {
                return $account;
            }
        }

        return null;
    }

    public function setRole(int $tenantId, int $profileId, int $roleId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE memberships SET role_id = :role_id WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = :status'
        );
        $stmt->execute([
            ':role_id' => $roleId,
            ':tenant_id' => $tenantId,
            ':profile_id' => $profileId,
            ':status' => MembershipRepository::STATUS_SERVICE,
        ]);

        return $stmt->rowCount() > 0;
    }
}
