<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateSalesDeliveriesAndReservations — delivering a sales order in parts,
 * and the stock it holds meanwhile (WHIT-1584, design section 31 §3.6 and
 * §3.8, register IV.9 and IV.13).
 *
 * - `sales_deliveries`: one delivery note (`DN-0001`). Delivering goods from
 *   a place posts `place → customer` moves in one batch (`batch_key`); a
 *   delivery of an order without a place moves nothing and only counts.
 *   `document_id` is its printed note.
 * - `sales_delivery_lines`: how much of each order line went, in the line's
 *   own unit steps, and in base-unit steps for what moved.
 * - `inv_reservations`: stock promised and not yet gone (design 31 §3.6).
 *   `quantity` is what is still held, in base-unit steps; it falls as
 *   deliveries use it. Status `active`, `used`, `released` or `expired`. Each
 *   active reservation feeds `inv_levels.reserved` (lot 0) in the same
 *   transaction, so available = on hand − reserved.
 *
 * Every table is tenant-owned and named literally for TenantOwnedTablesTest
 * and CoreTablesTest. Idempotent and reversible.
 */
final class CreateSalesDeliveriesAndReservations
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS sales_deliveries (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                order_id                INTEGER       NOT NULL REFERENCES sales_orders(id) ON DELETE CASCADE,
                number                  VARCHAR(30)   NOT NULL,
                location_id             INTEGER                REFERENCES inv_locations(id),
                delivered_on            DATE          NOT NULL,
                batch_key               VARCHAR(64),
                note                    VARCHAR(1000) NOT NULL DEFAULT \'\',
                document_id             BIGINT                 REFERENCES documents(id) ON DELETE SET NULL,
                idempotency_key         VARCHAR(128),
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_deliveries_number ON sales_deliveries(tenant_id, number)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_deliveries_order ON sales_deliveries(tenant_id, order_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_deliveries_idempotency ON sales_deliveries(tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS sales_delivery_lines (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)           ON DELETE CASCADE,
                delivery_id           INTEGER       NOT NULL REFERENCES sales_deliveries(id)  ON DELETE CASCADE,
                order_line_id         INTEGER       NOT NULL REFERENCES sales_order_lines(id) ON DELETE CASCADE,
                quantity              BIGINT        NOT NULL,
                base_quantity         BIGINT,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_delivery_lines_delivery ON sales_delivery_lines(tenant_id, delivery_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS inv_reservations (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)       ON DELETE CASCADE,
                variant_id            INTEGER       NOT NULL REFERENCES inv_variants(id),
                location_id           INTEGER       NOT NULL REFERENCES inv_locations(id),
                -- @reference-lint-ignore: 0 means no lot, so it cannot carry a foreign key (as inv_levels.lot_id); core never deletes a lot
                lot_id                INTEGER       NOT NULL DEFAULT 0,
                quantity             BIGINT        NOT NULL,
                source_type           VARCHAR(60)   NOT NULL,
                -- @reference-lint-ignore: the record that holds the stock (a sales order, a plugin booking); its table depends on source_type
                source_id             BIGINT        NOT NULL,
                -- @reference-lint-ignore: the line of that record, as source_id
                source_line_id        BIGINT,
                status                VARCHAR(20)   NOT NULL DEFAULT \'active\',
                expires_at            TIMESTAMP,
                created_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_inv_reservations_level ON inv_reservations(tenant_id, variant_id, location_id, status)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_inv_reservations_source ON inv_reservations(tenant_id, source_type, source_id)');
    }

    public static function down(Database $db): void
    {
        // With the reservations gone, nothing is held: levels go back to on hand only.
        $db->exec('UPDATE inv_levels SET reserved = 0 WHERE reserved <> 0');
        $db->exec('DROP TABLE IF EXISTS inv_reservations');
        $db->exec('DROP TABLE IF EXISTS sales_delivery_lines');
        $db->exec('DROP TABLE IF EXISTS sales_deliveries');
    }
}
