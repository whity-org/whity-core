<?php

declare(strict_types=1);

namespace NeedsWorkspaceFixture\Migrations;

use Whity\Sdk\MigrationInterface;

/** Lets admins open the fixture's screen, as plugins/Glossary does for its own. */
final class GrantToAdmin implements MigrationInterface
{
    public function up(\PDO $pdo): void
    {
        $pdo->exec(
            "INSERT INTO permissions (name, description, created_at)
             VALUES ('needsworkspacefixture:view', 'Browser-test fixture', CURRENT_TIMESTAMP)
             ON CONFLICT (name) DO NOTHING"
        );
        $pdo->exec(
            "INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT r.id, p.id, CURRENT_TIMESTAMP FROM roles r, permissions p
             WHERE r.name = 'admin' AND p.name = 'needsworkspacefixture:view'
             ON CONFLICT (role_id, permission_id) DO NOTHING"
        );
    }

    public function down(\PDO $pdo): void
    {
        $pdo->exec("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'needsworkspacefixture:view')");
        $pdo->exec("DELETE FROM permissions WHERE name = 'needsworkspacefixture:view'");
    }
}
