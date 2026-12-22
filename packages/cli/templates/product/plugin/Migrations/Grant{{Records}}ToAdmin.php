<?php

declare(strict_types=1);

namespace {{plugin}}\Migrations;

use Whity\Sdk\MigrationInterface;

/** Without a grant nobody holds a new permission, not even an administrator. */
final class Grant{{Records}}ToAdmin implements MigrationInterface
{
    private const PERMISSIONS = ['{{table}}_{{recordsTable}}:view', '{{table}}_{{recordsTable}}:manage'];

    public function up(\PDO $pdo): void
    {
        $add = $pdo->prepare(
            'INSERT INTO permissions (name, description, created_at) VALUES (:name, :description, CURRENT_TIMESTAMP)
             ON CONFLICT (name) DO NOTHING'
        );
        $grant = $pdo->prepare(
            "INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT r.id, p.id, CURRENT_TIMESTAMP FROM roles r, permissions p
             WHERE r.name = 'admin' AND p.name = :name
             ON CONFLICT (role_id, permission_id) DO NOTHING"
        );
        foreach (self::PERMISSIONS as $name) {
            $add->execute([':name' => $name, ':description' => '{{name}}: ' . $name]);
            $grant->execute([':name' => $name]);
        }
    }

    public function down(\PDO $pdo): void
    {
        $revoke = $pdo->prepare('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)');
        $remove = $pdo->prepare('DELETE FROM permissions WHERE name = :name');
        foreach (self::PERMISSIONS as $name) {
            $revoke->execute([':name' => $name]);
            $remove->execute([':name' => $name]);
        }
    }
}
