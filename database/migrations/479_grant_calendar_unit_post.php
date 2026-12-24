<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * Lets an administrator give `calendar:unit_post` to a role (WHIT-1777).
 *
 * Migration 422 gave it to no role, and a person can only give what they hold,
 * so nobody could give it. Now the roles that change settings hold it, never a
 * private one. It lets them do nothing new: the same roles hold
 * `calendar:shared_manage`, which posts to every unit's calendar.
 *
 * Idempotent and reversible.
 */
final class GrantCalendarUnitPost
{
    public static function up(Database $db): void
    {
        $db->query(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT DISTINCT rp.role_id, wanted.id, NOW()
               FROM role_permissions rp
               JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
               JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
               JOIN permissions wanted ON wanted.name = :wanted
              WHERE NOT EXISTS (SELECT 1 FROM role_permissions had WHERE had.role_id = rp.role_id AND had.permission_id = wanted.id)',
            [':held' => CorePermissions::SETTINGS_WRITE, ':wanted' => CorePermissions::CALENDAR_UNIT_POST]
        );
    }

    /** Takes it back from the roles that change settings; one an administrator gave to another role stays. */
    public static function down(Database $db): void
    {
        $db->query(
            'DELETE FROM role_permissions
              WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)
                AND role_id IN (SELECT rp.role_id FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id AND p.name = :held)',
            [':name' => CorePermissions::CALENDAR_UNIT_POST, ':held' => CorePermissions::SETTINGS_WRITE]
        );
    }
}
