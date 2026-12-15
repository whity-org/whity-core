<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * AddSalesOrderInvoicing — invoices made from a sales order, and who may work
 * with orders (WHIT-1584, design section 31 §4, register IV.9).
 *
 * - `acc_invoices.sales_order_id`: the order an invoice was made from.
 * - `sales_order_invoice_lines`: how much of each order line each invoice
 *   bills, in the line's own unit steps. An order line's invoiced amount is
 *   the sum over its invoices that are not cancelled, so cancelling a draft
 *   invoice gives its lines back to the order.
 * - `sales_orders:read` and `sales_orders:write`, granted by capability to
 *   the roles that hold `quotes:read` and `quotes:write` (whoever sells),
 *   as migration 330 does and ci-grant-by-role-name-guard enforces.
 *
 * Tenant-owned and named literally for TenantOwnedTablesTest and
 * CoreTablesTest. Idempotent and reversible.
 */
final class AddSalesOrderInvoicing
{
    /** @var array<string, array{0: string, 1: string}> permission => [description, what its first holders hold] */
    private const PERMISSIONS = [
        CorePermissions::SALES_ORDERS_READ => ['See sales orders and their deliveries', CorePermissions::QUOTES_READ],
        CorePermissions::SALES_ORDERS_WRITE => ['Take sales orders, deliver them and invoice them', CorePermissions::QUOTES_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE acc_invoices ADD COLUMN IF NOT EXISTS sales_order_id INTEGER REFERENCES sales_orders(id) ON DELETE SET NULL');
        // migration-lint: allow index-not-concurrent (the column was added above and is empty; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_invoices_sales_order ON acc_invoices(tenant_id, sales_order_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS sales_order_invoice_lines (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)           ON DELETE CASCADE,
                order_id              INTEGER       NOT NULL REFERENCES sales_orders(id)      ON DELETE CASCADE,
                order_line_id         INTEGER       NOT NULL REFERENCES sales_order_lines(id) ON DELETE CASCADE,
                invoice_id            INTEGER       NOT NULL REFERENCES acc_invoices(id)      ON DELETE CASCADE,
                quantity              BIGINT        NOT NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_order_invoice_lines_order ON sales_order_invoice_lines(tenant_id, order_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_order_invoice_lines_invoice ON sales_order_invoice_lines(tenant_id, invoice_id)');

        foreach (self::PERMISSIONS as $name => [$description, $anchor]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $permissionId = self::permissionId($db, $name);
            if ($permissionId === null) {
                continue;
            }
            foreach (self::rolesHolding($db, $anchor) as $roleId) {
                $db->query(
                    'INSERT INTO role_permissions (role_id, permission_id, created_at)
                     VALUES (:role_id, :permission_id, NOW())
                     ON CONFLICT (role_id, permission_id) DO NOTHING',
                    [':role_id' => $roleId, ':permission_id' => $permissionId]
                );
            }
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $permissionId = self::permissionId($db, $name);
            if ($permissionId === null) {
                continue;
            }
            $db->query('DELETE FROM role_permissions WHERE permission_id = :permission_id', [':permission_id' => $permissionId]);
            $db->query('DELETE FROM permissions WHERE id = :id', [':id' => $permissionId]);
        }

        $db->exec('DROP TABLE IF EXISTS sales_order_invoice_lines');
        $db->exec('DROP INDEX IF EXISTS idx_acc_invoices_sales_order');
        $db->exec('ALTER TABLE acc_invoices DROP COLUMN IF EXISTS sales_order_id');
    }

    /** @return list<int> */
    private static function rolesHolding(Database $db, string $permission): array
    {
        $rows = $db->query(
            'SELECT rp.role_id
               FROM role_permissions rp
               JOIN permissions p ON p.id = rp.permission_id
              WHERE p.name = :name',
            [':name' => $permission]
        )->fetchAll();

        return array_values(array_unique(array_map(static fn (array $r): int => (int) $r['role_id'], $rows)));
    }

    private static function permissionId(Database $db, string $name): ?int
    {
        $result = $db->query('SELECT id FROM permissions WHERE name = :name', [':name' => $name])->fetch();

        return $result === false ? null : (int) $result['id'];
    }
}
