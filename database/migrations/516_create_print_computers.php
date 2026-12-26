<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreatePrintComputers: the computers that print for a workspace, their
 * printers, and the two permissions (WHIT-2155, whity-desktop ADR 0011).
 *
 * - `print_pair_codes`: a one-time code an admin reads to the computer. Only
 *   its SHA-256 is stored; it lasts ten minutes and works once.
 * - `print_computers`: a computer running Whity Runner. `credential_hash` is
 *   the SHA-256 of what it signs in with, NULL once it is removed. It can do
 *   nothing until `approved_at`. A removed one keeps its row for the history.
 * - `print_printers`: what the computer reports. `allowed_at` is NULL until an
 *   admin turns the printer on; `missing_since` is set while the computer no
 *   longer sees it. `settings` is a JSON object: the most copies of a label or
 *   receipt, and a label printer's paper.
 * - `print_printer_roles`: who may use a printer. `print_printer_plugins`:
 *   which plugins may; none until an admin says so.
 * - `printers:manage` and `printers:print`, granted to the roles that run the
 *   workspace (`settings:write`: Owner and Admin). Printing itself is off until
 *   an admin turns it on (`printing.enabled`).
 *
 * Idempotent and reversible.
 */
final class CreatePrintComputers
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::PRINTERS_MANAGE => 'Connect computers that print for Whity, and choose their printers',
        CorePermissions::PRINTERS_PRINT => 'Print on the workspace\'s printers',
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS print_pair_codes (
                id          BIGSERIAL    PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                created_by  INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                code_hash   VARCHAR(64)  NOT NULL,
                expires_at  TIMESTAMP    NOT NULL,
                used_at     TIMESTAMP,
                created_at  TIMESTAMP    NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS print_pair_codes_tenant_idx ON print_pair_codes (tenant_id, code_hash)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS print_computers (
                id              BIGSERIAL    PRIMARY KEY,
                tenant_id       INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name            VARCHAR(80)  NOT NULL,
                credential_hash VARCHAR(64),
                check_number    VARCHAR(6)   NOT NULL,
                platform        VARCHAR(20)  NOT NULL,
                version         VARCHAR(40)  NOT NULL,
                approved_at     TIMESTAMP,
                approved_by     INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                last_seen_at    TIMESTAMP,
                removed_at      TIMESTAMP,
                created_at      TIMESTAMP    NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS print_computers_credential_unique ON print_computers (credential_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS print_computers_tenant_idx ON print_computers (tenant_id)');

        $db->exec("
            CREATE TABLE IF NOT EXISTS print_printers (
                id            BIGSERIAL     PRIMARY KEY,
                tenant_id     INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                computer_id   BIGINT        NOT NULL REFERENCES print_computers(id) ON DELETE CASCADE,
                system_key    VARCHAR(200)  NOT NULL,
                system_name   VARCHAR(200)  NOT NULL,
                language      VARCHAR(20),
                name          VARCHAR(80),
                kind          VARCHAR(10)   NOT NULL DEFAULT 'document',
                settings      TEXT          NOT NULL DEFAULT '{}',
                allowed_at    TIMESTAMP,
                allowed_by    INTEGER       REFERENCES profiles(id) ON DELETE SET NULL,
                missing_since TIMESTAMP,
                created_at    TIMESTAMP     NOT NULL DEFAULT NOW(),
                CONSTRAINT print_printers_kind_check CHECK (kind IN ('document', 'receipt', 'label'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS print_printers_key_unique ON print_printers (computer_id, system_key)');
        $db->exec('CREATE INDEX IF NOT EXISTS print_printers_tenant_idx ON print_printers (tenant_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS print_printer_roles (
                printer_id  BIGINT   NOT NULL REFERENCES print_printers(id) ON DELETE CASCADE,
                role_id     INTEGER  NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                tenant_id   INTEGER  NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                PRIMARY KEY (printer_id, role_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS print_printer_roles_tenant_idx ON print_printer_roles (tenant_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS print_printer_plugins (
                printer_id  BIGINT        NOT NULL REFERENCES print_printers(id) ON DELETE CASCADE,
                plugin      VARCHAR(120)  NOT NULL,
                tenant_id   INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                PRIMARY KEY (printer_id, plugin)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS print_printer_plugins_tenant_idx ON print_printer_plugins (tenant_id)');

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
        foreach (['print_printer_plugins', 'print_printer_roles', 'print_printers', 'print_computers', 'print_pair_codes'] as $table) {
            $db->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
