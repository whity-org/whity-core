<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Where a person is a customer (WHIT-1593, design section 45 §5.2): every
 * workspace they hold an active membership in, and the platform each one sells
 * on or owns. "My orders" and the export read across exactly these.
 *
 * A session confined to one workspace's own sign-in provider (#2249) reaches
 * that workspace alone. The system workspace is never one.
 */
final class CustomerReach
{
    /** More than anyone is a customer of; the rest are left out, newest kept. */
    public const MAX_WORKSPACES = 50;

    public function __construct(
        private readonly PDO $db,
        private readonly PlatformCustomers $platforms,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * @return list<array{id: int, name: string, handle: string, area: bool, platform_id: ?int}>
     */
    public function workspaces(int $profileId, ?int $confinedTo): array
    {
        // the person's own memberships across workspaces, bound to the session's profile (like My workspaces); each workspace's records are then read with its own tenant_id
        $stmt = $this->db->prepare(
            "SELECT m.tenant_id, t.name, t.slug
               FROM memberships m
               JOIN tenants t ON t.id = m.tenant_id
              WHERE m.profile_id = :profile_id AND m.status = 'active' AND m.tenant_id <> 0
              ORDER BY m.created_at DESC, m.id DESC
              LIMIT " . self::MAX_WORKSPACES
        );
        $stmt->execute([':profile_id' => $profileId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tenantId = (int) $r['tenant_id'];
            if ($confinedTo !== null && $confinedTo !== $tenantId) {
                continue;
            }
            $out[] = [
                'id' => $tenantId,
                'name' => (string) $r['name'],
                'handle' => (string) $r['slug'],
                'area' => ($this->settings->effective($tenantId)[SettingsRegistry::CUSTOMER_AREA_ENABLED] ?? 'true') === 'true',
                'platform_id' => $this->platforms->platformOf($tenantId)['platform_id'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * The platforms the person is a customer of. A confined session sees only
     * the platform its workspace is on or owns.
     *
     * @return list<array{platform_id: int, name: string, handle: string, owner_tenant_id: int, status: string, joined_at: string, marketing: bool, marketing_since: ?string, share: bool}>
     */
    public function platforms(int $profileId, ?int $confinedTo): array
    {
        $mine = $this->platforms->forProfile($profileId);
        if ($confinedTo === null) {
            return $mine;
        }
        $only = $this->platforms->platformOf($confinedTo)['platform_id'] ?? null;

        return array_values(array_filter($mine, static fn (array $p): bool => $p['platform_id'] === $only));
    }

    /**
     * The workspace, when the person reaches it.
     *
     * @return array{id: int, name: string, handle: string, area: bool, platform_id: ?int}|null
     */
    public function workspace(int $profileId, ?int $confinedTo, int $tenantId): ?array
    {
        foreach ($this->workspaces($profileId, $confinedTo) as $ws) {
            if ($ws['id'] === $tenantId) {
                return $ws;
            }
        }

        return null;
    }

    /**
     * The platform, when the person is its active customer and reaches it.
     *
     * @return array{platform_id: int, name: string, handle: string, owner_tenant_id: int, status: string, joined_at: string, marketing: bool, marketing_since: ?string, share: bool}|null
     */
    public function platform(int $profileId, ?int $confinedTo, int $platformId): ?array
    {
        foreach ($this->platforms($profileId, $confinedTo) as $p) {
            if ($p['platform_id'] === $platformId && $p['status'] === 'active') {
                return $p;
            }
        }

        return null;
    }
}
