<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What a document's PDF was printed from, beyond its values (#3475): the
 * record's name in the letterhead, the language, and the Record and Chart blocks
 * as they were read. So a PDF made again by itself, such as the one that shows
 * the number after the final approval, says what the approved one said. A
 * document from before this has no row, and is printed again as it was then.
 */
final class CreateDocumentPrintData
{
    public static function up(Database $db): void
    {
        // Text, not JSONB: a block keeps the order it was read in.
        $db->exec('
            CREATE TABLE IF NOT EXISTS document_print_data (
                document_id  INTEGER     NOT NULL PRIMARY KEY REFERENCES documents(id) ON DELETE CASCADE,
                tenant_id    INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                record_label TEXT,
                lang         VARCHAR(16) NOT NULL,
                blocks       TEXT        NOT NULL,
                printed_at   TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_document_print_data_tenant ON document_print_data(tenant_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS document_print_data');
    }
}
