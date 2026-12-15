<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateSalesOrders — what a customer ordered, between the quote and the
 * invoice (WHIT-1584, design section 31 §3.8, register IV.9).
 *
 * - `sales_orders`: an accepted quote, or an order taken directly. Numbered
 *   from the workspace's sequence (`SO-0001`), a customer contact, the deal
 *   and quote it came from, and the place it ships from (`location_id`, null
 *   when the workspace keeps no stock: nothing is reserved or moved then).
 *   Status: `open`, `partly_delivered`, `delivered`, `invoiced` (everything
 *   delivered and invoiced) or `cancelled`. Totals are minor units in the
 *   order's currency (CU.1-CU.4).
 * - `sales_order_lines`: an item variant or a free line, as on a quote.
 *   `quantity`, `delivered_quantity` and `invoiced_quantity` are whole steps
 *   of `quantity_decimals` in the line's own unit (IV.3: no floats);
 *   `base_quantity` is the ordered amount in the item's base unit.
 *   `needs_delivery` is true for goods (an item that is not a service): only
 *   those lines are delivered, reserved and moved.
 *
 * Both tables are tenant-owned and named literally for TenantOwnedTablesTest
 * and CoreTablesTest. Idempotent and reversible.
 */
final class CreateSalesOrders
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS sales_orders (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number                  VARCHAR(30)   NOT NULL,
                status                  VARCHAR(20)   NOT NULL DEFAULT \'open\',
                contact_id              INTEGER       NOT NULL REFERENCES contacts(id),
                deal_id                 INTEGER                REFERENCES crm_deals(id) ON DELETE SET NULL,
                quote_id                INTEGER                REFERENCES sales_quotes(id) ON DELETE SET NULL,
                location_id             INTEGER                REFERENCES inv_locations(id),
                order_date              DATE          NOT NULL,
                expected_on             DATE,
                currency                VARCHAR(3)    NOT NULL,
                prices_include_tax      BOOLEAN       NOT NULL DEFAULT FALSE,
                subtotal_minor          BIGINT        NOT NULL DEFAULT 0,
                tax_minor               BIGINT        NOT NULL DEFAULT 0,
                total_minor             BIGINT        NOT NULL DEFAULT 0,
                customer_ref            VARCHAR(100)  NOT NULL DEFAULT \'\',
                notes                   VARCHAR(2000) NOT NULL DEFAULT \'\',
                idempotency_key         VARCHAR(128),
                source_plugin           VARCHAR(60),
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                cancelled_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                cancel_reason           VARCHAR(500)  NOT NULL DEFAULT \'\',
                delivered_at            TIMESTAMP,
                invoiced_at             TIMESTAMP,
                cancelled_at            TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_orders_number ON sales_orders(tenant_id, number)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_orders_status ON sales_orders(tenant_id, status)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_orders_contact ON sales_orders(tenant_id, contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_orders_deal ON sales_orders(tenant_id, deal_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_orders_quote ON sales_orders(tenant_id, quote_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_sales_orders_idempotency ON sales_orders(tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS sales_order_lines (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                order_id              INTEGER       NOT NULL REFERENCES sales_orders(id) ON DELETE CASCADE,
                position              INTEGER       NOT NULL DEFAULT 0,
                variant_id            INTEGER                REFERENCES inv_variants(id),
                unit_id               INTEGER                REFERENCES inv_units(id),
                description           VARCHAR(500)  NOT NULL DEFAULT \'\',
                quantity              BIGINT        NOT NULL,
                quantity_decimals     SMALLINT      NOT NULL DEFAULT 0,
                base_quantity         BIGINT,
                delivered_quantity    BIGINT        NOT NULL DEFAULT 0,
                invoiced_quantity     BIGINT        NOT NULL DEFAULT 0,
                needs_delivery        BOOLEAN       NOT NULL DEFAULT FALSE,
                price_minor           BIGINT        NOT NULL DEFAULT 0,
                discount_bp           INTEGER       NOT NULL DEFAULT 0,
                tax_category          VARCHAR(40)   NOT NULL DEFAULT \'\',
                tax_bp                INTEGER       NOT NULL DEFAULT 0,
                line_total_minor      BIGINT        NOT NULL DEFAULT 0,
                -- @reference-lint-ignore: the quote line it was copied from; the quote may be revised or removed later
                quote_line_id         INTEGER,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_order_lines_order ON sales_order_lines(tenant_id, order_id, position)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_order_lines_variant ON sales_order_lines(tenant_id, variant_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS sales_order_lines');
        $db->exec('DROP TABLE IF EXISTS sales_orders');
    }
}
