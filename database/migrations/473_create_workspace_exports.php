<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * "Download everything" (WHIT-1367, design section 36, MW.5): the copies of a
 * workspace its owners asked for.
 *
 * One is made at a time per workspace, which the partial unique index holds.
 * `heartbeat_at` tells a long export from one whose worker is gone. The file
 * goes after `expires_at`; the row stays, as the record that somebody took a
 * copy. `missing_files` and `missing_plugins` are JSON lists.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent (IF NOT EXISTS) and reversible.
 */
final class CreateWorkspaceExports
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS workspace_exports (
                id                       BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id                INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                requested_by_profile_id  INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                status                   VARCHAR(16)  NOT NULL DEFAULT 'waiting'
                                         CHECK (status IN ('waiting', 'making', 'ready', 'failed', 'expired')),
                failure                  VARCHAR(32),
                storage_key              VARCHAR(255),
                byte_size                BIGINT,
                record_count             BIGINT,
                file_count               BIGINT,
                missing_files            TEXT,
                missing_plugins          TEXT,
                created_at               TIMESTAMP    NOT NULL,
                heartbeat_at             TIMESTAMP,
                finished_at              TIMESTAMP,
                expires_at               TIMESTAMP,
                downloaded_at            TIMESTAMP
            )
        ");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_workspace_exports_open
                       ON workspace_exports(tenant_id) WHERE status IN ('waiting', 'making')");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_workspace_exports_tenant ON workspace_exports(tenant_id, id)');
        // The hourly sweep reads only what can still change.
        $db->exec("CREATE INDEX IF NOT EXISTS idx_workspace_exports_live
                       ON workspace_exports(status) WHERE status IN ('waiting', 'making', 'ready')");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS workspace_exports');
    }
}
