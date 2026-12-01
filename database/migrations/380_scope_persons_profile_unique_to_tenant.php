<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * ScopePersonsProfileUniqueToTenant — replaces the global UNIQUE(profile_id)
 * constraint on `persons` (from migration 041) with a tenant-scoped partial
 * unique index `UNIQUE (tenant_id, profile_id) WHERE profile_id IS NOT NULL`
 * so multi-tenant profiles can hold a shadow person row in each workspace
 * without colliding (#2583).
 *
 * Idempotent and reversible.
 */
final class ScopePersonsProfileUniqueToTenant
{
    public static function up(Database $db): void
    {
        $pdo = $db->getPdo();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'pgsql') {
            $db->exec('ALTER TABLE persons DROP CONSTRAINT IF EXISTS persons_profile_id_key');
            $db->exec('DROP INDEX IF EXISTS idx_persons_profile_id');
            // migration-lint: allow index-not-concurrent (partial unique replacement for dropped global constraint)
            $db->exec(
                'CREATE UNIQUE INDEX IF NOT EXISTS idx_persons_tenant_profile_id
                 ON persons (tenant_id, profile_id)
                 WHERE profile_id IS NOT NULL'
            );

            return;
        }

        // SQLite: drop the global unique index if present and add the tenant-scoped one.
        $db->exec('DROP INDEX IF EXISTS idx_persons_profile_id');
        // migration-lint: allow index-not-concurrent (SQLite)
        $db->exec(
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_persons_tenant_profile_id
             ON persons (tenant_id, profile_id)
             WHERE profile_id IS NOT NULL'
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_persons_tenant_profile_id');
    }
}
