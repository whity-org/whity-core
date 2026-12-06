<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * AddPlatformPermissions: who may run a platform, or speak for a workspace on
 * one, and what its API keeps (WHIT-1519, design section 45 §4.3 to §4.5).
 *
 * - `platform:read`, `platform:vendors`, `platform:rules`, `platform:money` (the
 *   owner's workspace) and `platform:membership` (a vendor's), granted to the
 *   roles that run the workspace (`settings:write`: Owner and Admin).
 * - `platform_categories.fields`: what the owner filled in for the fields
 *   plugins add, as `<plugin>.<key>`.
 *
 * Idempotent and reversible.
 */
final class AddPlatformPermissions
{
    private const PERMISSIONS = [
        CorePermissions::PLATFORM_READ => 'See the platform: its vendors, plans, categories, rules and reports',
        CorePermissions::PLATFORM_VENDORS => 'Invite, approve, refuse, suspend and remove vendors, and set their plan and categories',
        CorePermissions::PLATFORM_RULES => 'Open the platform and set its rules, plans, categories and commission',
        CorePermissions::PLATFORM_MONEY => 'See what vendors owe and are owed, and pay them',
        CorePermissions::PLATFORM_MEMBERSHIP => 'Apply to a platform, accept its terms, pay its plan and leave it',
    ];

    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE platform_categories ADD COLUMN IF NOT EXISTS fields TEXT NOT NULL DEFAULT '{}'");

        foreach (self::PERMISSIONS as $name => $description) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT rp.role_id, added.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
                   JOIN permissions added ON added.name = :name
                  WHERE NOT EXISTS (
                        SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id
                  )',
                [':audience' => CorePermissions::SETTINGS_WRITE, ':name' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        $db->exec('ALTER TABLE platform_categories DROP COLUMN IF EXISTS fields');
    }
}
