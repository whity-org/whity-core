<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissionDescriptions;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * The learning permissions (design 57, sections 4 and 9; WHIT-1662).
 *
 * The roles that change settings hold them all, never a private role, so an
 * administrator can give them on. The Teacher role is made when a workspace
 * turns learning on, not here: until then nobody teaches. Customers practise
 * through the customer area's own rule (a customer member, the area on), as
 * every core customer route does; there is no customer permission to grant.
 *
 * Idempotent and reversible.
 */
final class GrantLearningPermissions
{
    private const PERMISSIONS = [
            CorePermissions::LEARN_COURSES_READ,
            CorePermissions::LEARN_COURSES_MANAGE,
            CorePermissions::LEARN_ITEMS_READ,
            CorePermissions::LEARN_ITEMS_WRITE,
            CorePermissions::LEARN_ITEMS_APPROVE,
            CorePermissions::LEARN_ENROLMENTS_MANAGE,
            CorePermissions::LEARN_RESULTS_READ,
            CorePermissions::LEARN_RESULTS_READ_ALL,
            CorePermissions::LEARN_LEARNERS_FORGET,
    ];

    public static function up(Database $db): void
    {
        $descriptions = CorePermissionDescriptions::all();
        foreach (self::PERMISSIONS as $name) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, CURRENT_TIMESTAMP)
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $descriptions[$name] ?? $name]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT DISTINCT rp.role_id, added.id, CURRENT_TIMESTAMP
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
                   JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
                   JOIN permissions added ON added.name = :name
                  WHERE NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id)',
                [':held' => CorePermissions::SETTINGS_WRITE, ':name' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (self::PERMISSIONS as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
    }
}
