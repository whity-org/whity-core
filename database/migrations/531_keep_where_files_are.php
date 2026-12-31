<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * KeepWhereFilesAre: a file is found after its workspace changes its storage
 * (WHIT-2278, issue 3473).
 *
 * Until now a workspace had one storage of its own, and every file was looked
 * for in the storage in use now. Two changes:
 *
 * - `tenant_storage_config` keeps the connections a workspace used earlier.
 *   `retired_at` is empty on the one in use, and only that one is unique.
 * - `stored_file_places` says where one file is: in a connection, or in the
 *   installation's own storage when `connection_id` is empty. It holds the
 *   connection's number, never its keys.
 *
 * NOTHING IS FILLED IN, on purpose. Where an older file is can't be proven: a
 * removed connection left no trace, and a process could go on using the
 * previous one. {@see \Whity\Storage\WorkspaceStorageDriver} looks for such a
 * file when somebody opens it, and writes down where it was. No file is read,
 * moved, copied or deleted here.
 *
 * `storage_key` has no reference to `stored_files`: plugins' files, logos and
 * exports have no row there. Table names spelled out literally for
 * TenantOwnedTablesTest and CoreTablesTest. Idempotent and reversible.
 */
final class KeepWhereFilesAre
{
    private const COLUMNS = 'id, tenant_id, driver, endpoint, region, bucket, access_key, secret_encrypted, path_style, public_base_url, created_at, updated_at';

    public static function up(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE tenant_storage_config ADD COLUMN IF NOT EXISTS retired_at TIMESTAMP NULL');
            $db->exec('ALTER TABLE tenant_storage_config DROP CONSTRAINT IF EXISTS tenant_storage_config_tenant_id_key');
        } elseif (!self::sqliteHasRetiredAt($db)) {
            // SQLite can't drop a UNIQUE that is part of the table: it is made again without it.
            self::rebuildOnSqlite($db, 'retired_at TIMESTAMP NULL', self::COLUMNS);
        }
        SafeIndex::create($db, 'idx_tenant_storage_config_tenant_id', 'tenant_storage_config', 'tenant_id');
        SafeIndex::create($db, 'uq_tenant_storage_config_in_use', 'tenant_storage_config', 'tenant_id', unique: true, where: 'retired_at IS NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS stored_file_places (
                tenant_id     INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                storage_key   TEXT      NOT NULL,
                connection_id BIGINT    NULL REFERENCES tenant_storage_config(id) ON DELETE CASCADE,
                noted_at      TIMESTAMP NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, storage_key)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_stored_file_places_connection ON stored_file_places (connection_id)');
    }

    /** The version before knows one connection per workspace, so the earlier ones go. */
    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS stored_file_places');
        $db->exec('DROP INDEX IF EXISTS uq_tenant_storage_config_in_use');
        if (!self::isPostgres($db) && !self::sqliteHasRetiredAt($db)) {
            return;
        }
        $db->exec('DELETE FROM tenant_storage_config WHERE retired_at IS NOT NULL');
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE tenant_storage_config DROP CONSTRAINT IF EXISTS tenant_storage_config_tenant_id_key');
            $db->exec('ALTER TABLE tenant_storage_config ADD CONSTRAINT tenant_storage_config_tenant_id_key UNIQUE (tenant_id)');
            $db->exec('ALTER TABLE tenant_storage_config DROP COLUMN IF EXISTS retired_at');
        } else {
            self::rebuildOnSqlite($db, 'UNIQUE (tenant_id)', self::COLUMNS);
            SafeIndex::create($db, 'idx_tenant_storage_config_tenant_id', 'tenant_storage_config', 'tenant_id');
        }
    }

    private static function rebuildOnSqlite(Database $db, string $last, string $columns): void
    {
        $db->exec('DROP TABLE IF EXISTS tenant_storage_config_new');
        // migration-lint: allow not-idempotent (SQLite only, and a half-made copy is dropped just above)
        $db->exec("
            CREATE TABLE IF NOT EXISTS tenant_storage_config_new (
                id               BIGSERIAL     NOT NULL PRIMARY KEY,
                tenant_id        INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                driver           VARCHAR(32)   NOT NULL DEFAULT 's3',
                endpoint         VARCHAR(512)  NOT NULL,
                region           VARCHAR(128)  NOT NULL,
                bucket           VARCHAR(255)  NOT NULL,
                access_key       VARCHAR(512)  NOT NULL,
                secret_encrypted TEXT          NOT NULL,
                path_style       BOOLEAN       NOT NULL DEFAULT TRUE,
                public_base_url  VARCHAR(512),
                created_at       TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at       TIMESTAMP     NOT NULL DEFAULT NOW(),
                {$last}
            )
        ");
        $db->exec("INSERT INTO tenant_storage_config_new ({$columns}) SELECT {$columns} FROM tenant_storage_config");
        // migration-lint: allow not-idempotent (SQLite only, right after its rows were copied)
        $db->exec('DROP TABLE tenant_storage_config');
        $db->exec('ALTER TABLE tenant_storage_config_new RENAME TO tenant_storage_config');
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    private static function sqliteHasRetiredAt(Database $db): bool
    {
        $columns = $db->getPdo()->query('PRAGMA table_info(tenant_storage_config)');

        return $columns !== false && in_array('retired_at', $columns->fetchAll(PDO::FETCH_COLUMN, 1), true);
    }
}
