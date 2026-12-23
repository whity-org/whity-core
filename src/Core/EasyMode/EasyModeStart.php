<?php

declare(strict_types=1);

namespace Whity\Core\EasyMode;

use Closure;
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
 *
 * A plugin that is on there may name roles of its own that start in easy mode,
 * while neither the workspace nor the installation chose, or say it brings an
 * easy mode of its own, and then core's stays out of the way (WHIT-1820).
 */
final class EasyModeStart
{
    public const FULL = 'full';
    public const EASY = 'easy';
    /** `easy_mode.start` for some roles: this, then role ids with commas. */
    public const ROLES = 'roles:';

    /** @param (Closure(int): list<array{plugin: string, startsEasy: list<string>, own: bool, ...}>)|null $plugins what the plugins on in a workspace say */
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly ?Closure $plugins = null,
    ) {
    }

    /** @return 'easy'|'full' What somebody who hasn't chosen starts with in this workspace. */
    public function startsWith(int $profileId, int $tenantId): string
    {
        $roles = $this->staffRoles($profileId)[$tenantId] ?? null;
        if ($roles === null || $this->ownIn($tenantId) || PrivatePeople::includes($this->db, $profileId, $tenantId)) {
            return self::FULL;
        }
        if (!$this->chosen($tenantId)) {
            return $this->startsByPlugin($tenantId, $roles) ? self::EASY : self::FULL;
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
        if (!isset($workspaces[$tenantId]) || $this->ownIn($tenantId) || PrivatePeople::includes($this->db, $profileId, $tenantId)) {
            return false;
        }
        foreach (array_keys($workspaces) as $workspace) {
            if (($this->settings->effective($workspace)[SettingsRegistry::EASY_MODE_ASK] ?? 'false') === 'true' && !$this->ownIn($workspace)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a plugin that is on in this workspace brings an easy mode of its own. */
    public function ownIn(int $tenantId): bool
    {
        return in_array(true, array_column($this->pluginParts($tenantId), 'own'), true);
    }

    /** Whether the workspace, or the installation for all of them, said what people start with. */
    private function chosen(int $tenantId): bool
    {
        return in_array(SettingsRegistry::EASY_MODE_START, $this->settings->overriddenKeys($tenantId), true)
            || isset($this->settings->storedGlobals()[SettingsRegistry::EASY_MODE_START]);
    }

    /** @param list<int> $roles the person's roles in this workspace */
    private function startsByPlugin(int $tenantId, array $roles): bool
    {
        $names = [];
        foreach ($this->pluginParts($tenantId) as $part) {
            foreach ($part['startsEasy'] as $name) {
                $names[$part['plugin'] . "\n" . $name] = true;
            }
        }
        if ($names === [] || $roles === []) {
            return false;
        }
        // The plugin's own roles only, this workspace's or the installation's: another role may have the same name.
        $stmt = $this->db->prepare(
            'SELECT name, plugin_key FROM roles
              WHERE (tenant_id = ? OR tenant_id IS NULL) AND id IN (' . implode(', ', array_fill(0, count($roles), '?')) . ')'
        );
        $stmt->execute([$tenantId, ...$roles]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $role) {
            if (isset($names[$role['plugin_key'] . "\n" . $role['name']])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{plugin: string, startsEasy: list<string>, own: bool, ...}> */
    private function pluginParts(int $tenantId): array
    {
        return $this->plugins === null ? [] : ($this->plugins)($tenantId);
    }

    /** @return array<int, list<int>> The person's roles in each workspace they work in. */
    private function staffRoles(int $profileId): array
    {
        // The signed-in person's own memberships, in every workspace they belong to.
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
