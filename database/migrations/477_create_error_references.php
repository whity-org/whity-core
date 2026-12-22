<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Which entry of the error list each error reference belongs to (WHIT-1761).
 *
 * `tenant_id` is the workspace the person was in, and null for an error met
 * outside any. Nothing here says who met it. Rows go with their entry, with
 * their workspace, or after `error_tracking.retention_days`, and only the newest
 * 1,000 are kept for one entry.
 *
 * Idempotent and reversible.
 */
final class CreateErrorReferences
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS error_references (
                id             BIGSERIAL   PRIMARY KEY,
                error_group_id BIGINT      NOT NULL REFERENCES error_groups(id) ON DELETE CASCADE,
                reference      VARCHAR(16) NOT NULL,
                tenant_id      INTEGER     REFERENCES tenants(id) ON DELETE CASCADE,
                created_at     TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS error_references_reference_idx ON error_references (reference)');
        $db->exec('CREATE INDEX IF NOT EXISTS error_references_group_idx ON error_references (error_group_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS error_references_tenant_idx ON error_references (tenant_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS error_references_created_idx ON error_references (created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS error_references CASCADE');
    }
}
