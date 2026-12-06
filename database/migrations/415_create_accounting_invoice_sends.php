<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * When a sales invoice was sent to its customer (WHIT-1542, design section 32
 * §5.2): the address it went to, the language, the printed copy attached, and
 * the person who sent it (and the agent, when the person approved an agent's
 * proposal to send it). The invoice page lists them.
 *
 * Owned by the workspace, so it goes with it. Idempotent and reversible.
 */
final class CreateAccountingInvoiceSends
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS acc_invoice_sends (
                id                  SERIAL PRIMARY KEY,
                tenant_id           INTEGER      NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                invoice_id          INTEGER      NOT NULL REFERENCES acc_invoices(id) ON DELETE CASCADE,
                sent_to             VARCHAR(254) NOT NULL,
                language            VARCHAR(8)   NOT NULL DEFAULT \'en\',
                document_id         BIGINT                REFERENCES documents(id)    ON DELETE SET NULL,
                attached            BOOLEAN      NOT NULL DEFAULT FALSE,
                sent_by_profile_id  INTEGER               REFERENCES profiles(id)     ON DELETE SET NULL,
                agent_principal_id  VARCHAR(64),
                sent_at             TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_invoice_sends_invoice ON acc_invoice_sends (tenant_id, invoice_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS acc_invoice_sends');
    }
}
