<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddDealLinks — quotes and invoices name their deal (WHIT-1455, design
 * section 42 §6.4, register CR.14).
 *
 * `sales_quotes.deal_id` and `acc_invoices.deal_id`, nullable. An invoice
 * made from a deal's quote is found through the quote's conversion, so the
 * invoice's own column is for invoices made from the deal directly. Set while
 * a draft; an issued invoice keeps it like everything else (AC rule 3.6).
 *
 * Idempotent and reversible.
 */
final class AddDealLinks
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS deal_id INTEGER REFERENCES crm_deals(id) ON DELETE SET NULL');
        $db->exec('ALTER TABLE acc_invoices ADD COLUMN IF NOT EXISTS deal_id INTEGER REFERENCES crm_deals(id) ON DELETE SET NULL');
        // migration-lint: allow index-not-concurrent (the columns were added above and are empty; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_quotes_deal ON sales_quotes(tenant_id, deal_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_invoices_deal ON acc_invoices(tenant_id, deal_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_acc_invoices_deal');
        $db->exec('DROP INDEX IF EXISTS idx_sales_quotes_deal');
        $db->exec('ALTER TABLE acc_invoices DROP COLUMN IF EXISTS deal_id');
        $db->exec('ALTER TABLE sales_quotes DROP COLUMN IF EXISTS deal_id');
    }
}
