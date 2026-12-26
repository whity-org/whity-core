<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;

/**
 * Whether a person may act, or be written to, in a workspace right now
 * (WHIT-2045): a membership that is active, and an account that is on.
 *
 * Everything that speaks for a person without them being there asks this one
 * question on every use: sessions, apps on a computer or phone, AI apps, API
 * and feed keys, the private calendar link, emails and phone messages. What
 * they may do beyond that is their permissions', read each time as well.
 *
 * {@see \Tests\Integration\EveryWayInRealEngineTest} holds each of them to it;
 * a new one belongs there too.
 */
final class MemberStanding
{
    /** Anybody who belongs here: staff and customers. */
    public static function active(PDO $db, int $tenantId, int $profileId): bool
    {
        return self::holds($db, $tenantId, $profileId, "m.status = 'active'");
    }

    /** One of the workspace's own people. */
    public static function activeStaff(PDO $db, int $tenantId, int $profileId): bool
    {
        return self::holds($db, $tenantId, $profileId, "m.status = 'active' AND m.kind = 'member'");
    }

    /** Also a service account (WHIT-1497), which only an API key can act as. */
    public static function mayAct(PDO $db, int $tenantId, int $profileId): bool
    {
        return self::holds($db, $tenantId, $profileId, "m.status IN ('active', 'service')");
    }

    private static function holds(PDO $db, int $tenantId, int $profileId, string $membership): bool
    {
        $stmt = $db->prepare(
            "SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = :tenant_id AND m.profile_id = :profile_id AND p.status <> 'inactive' AND {$membership} LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }
}
