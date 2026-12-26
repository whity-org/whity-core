<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use PDO;
use Whity\Auth\RoleChecker;

/**
 * The email addresses of a workspace's active members who hold a permission:
 * who to tell about something only they can act on (the plan limit goes to
 * whoever can pay for a plan). By capability, never by a role's name.
 */
class WorkspaceRecipients
{
    private const MAX_MEMBERS_SCANNED = 200;

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roles,
    ) {
    }

    /**
     * @return list<string>
     */
    public function holding(int $tenantId, string $permission): array
    {
        $stmt = $this->db->prepare(
            // WHIT-1547: mail goes to the address this workspace knows the
            // member by (the one that matched its domains), else the main one.
            "SELECT DISTINCT m.profile_id, COALESCE(m.contact_email, pe.email) AS email
               FROM memberships m
               JOIN profile_emails pe ON pe.profile_id = m.profile_id AND pe.is_primary = TRUE
              WHERE m.tenant_id = :tenant_id AND m.status = 'active'
              ORDER BY m.profile_id LIMIT " . self::MAX_MEMBERS_SCANNED
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        $emails = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $email = trim((string) $row['email']);
            if ($email !== '' && $this->roles->hasPermissionForProfile((int) $row['profile_id'], $permission, $tenantId)) {
                $emails[$email] = true;
            }
        }

        return array_keys($emails);
    }

    /**
     * The same people as {@see holding()}, as profile ids, whether or not they
     * have an email address: for an in-app notice (WHIT-1625).
     *
     * @return list<int>
     */
    public function profilesHolding(int $tenantId, string $permission): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT profile_id FROM memberships
              WHERE tenant_id = :tenant_id AND status = 'active'
              ORDER BY profile_id LIMIT " . self::MAX_MEMBERS_SCANNED
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        $profiles = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $profileId) {
            if ($this->roles->hasPermissionForProfile((int) $profileId, $permission, $tenantId)) {
                $profiles[] = (int) $profileId;
            }
        }

        return $profiles;
    }

    /**
     * Whoever holds the permission, and the owners: who hears that something waits
     * and nobody can act on it.
     *
     * @return list<int>
     */
    public function ownersAndHolding(int $tenantId, string $permission): array
    {
        $owners = $this->db->prepare(
            "SELECT o.profile_id FROM workspace_owners o
              WHERE o.tenant_id = :tenant_id
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = o.tenant_id AND m.profile_id = o.profile_id AND m.status = 'active')
              ORDER BY o.profile_id LIMIT 50"
        );
        $owners->execute([':tenant_id' => $tenantId]);

        return array_values(array_unique([
            ...$this->profilesHolding($tenantId, $permission),
            ...array_map(intval(...), $owners->fetchAll(PDO::FETCH_COLUMN)),
        ]));
    }
}
