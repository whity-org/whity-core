<?php

declare(strict_types=1);

namespace Whity\Core\EasyMode;

use PDO;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * What a workspace wants for people who haven't chosen easy mode or full Whity
 * (WHIT-1812, docs/design/53-easy-mode.md section 8). The person's own answer
 * always wins; this only says what they start with and whether they are asked.
 *
 * It is about a workspace's staff: customers, private people and the system
 * workspace start with the full app and are never asked.
 */
final class EasyModeStart
{
    public const FULL = 'full';
    public const EASY = 'easy';
    /** `easy_mode.start` for some roles: this, then role ids with commas. */
    public const ROLES = 'roles:';

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
    ) {
    }

    /** @return 'easy'|'full' What somebody who hasn't chosen starts with in this workspace. */
    public function startsWith(int $profileId, int $tenantId): string
    {
        $roles = $this->staffRoles($profileId)[$tenantId] ?? null;
        if ($roles === null || PrivatePeople::includes($this->db, $profileId, $tenantId)) {
            return self::FULL;
        }
        $start = $this->settings->effective($tenantId)[SettingsRegistry::EASY_MODE_START] ?? self::FULL;
        if ($start === self::EASY) {
            return self::EASY;
        }
        $easy = str_starts_with($start, self::ROLES) ? array_map('intval', explode(',', substr($start, strlen(self::ROLES)))) : [];

        return array_intersect($roles, $easy) !== [] ? self::EASY : self::FULL;
    }

    /**
     * Whether somebody signed in to this workspace is to be asked at all: when
     * any workspace they work in asks, because the answer holds in all of them.
     */
    public function asks(int $profileId, int $tenantId): bool
    {
        $workspaces = $this->staffRoles($profileId);
        if (!isset($workspaces[$tenantId]) || PrivatePeople::includes($this->db, $profileId, $tenantId)) {
            return false;
        }
        foreach (array_keys($workspaces) as $workspace) {
            if (($this->settings->effective($workspace)[SettingsRegistry::EASY_MODE_ASK] ?? 'false') === 'true') {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, list<int>> The person's roles in each workspace they work in. */
    private function staffRoles(int $profileId): array
    {
        // @tenant-guard-ignore: the signed-in person's own memberships, in every workspace they belong to.
        $stmt = $this->db->prepare(
            "SELECT tenant_id, role_id FROM memberships
              WHERE profile_id = :profile_id AND status = 'active' AND kind <> 'customer' AND tenant_id <> 0
              ORDER BY tenant_id, id"
        );
        $stmt->execute([':profile_id' => $profileId]);
        $roles = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roles[(int) $row['tenant_id']] ??= [];
            if ($row['role_id'] !== null) {
                $roles[(int) $row['tenant_id']][] = (int) $row['role_id'];
            }
        }

        return $roles;
    }
}
