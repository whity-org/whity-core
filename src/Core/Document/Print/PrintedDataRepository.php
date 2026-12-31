<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

use PDO;

/**
 * What each document's newest PDF was printed from (#3475). Only a print reads
 * it: no endpoint shows it, and it goes with its document.
 */
final class PrintedDataRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** Null for a document printed before this was kept, or never printed. */
    public function find(int $documentId, int $tenantId): ?PrintedData
    {
        $stmt = $this->db->prepare('SELECT record_label, lang, blocks FROM document_print_data WHERE document_id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $documentId, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $blocks = json_decode((string) $row['blocks'], true);

        return new PrintedData($row['record_label'] !== null ? (string) $row['record_label'] : null, (string) $row['lang'], is_array($blocks) ? $blocks : []);
    }

    public function save(int $documentId, int $tenantId, PrintedData $printed): void
    {
        $this->db->prepare(
            'INSERT INTO document_print_data (document_id, tenant_id, record_label, lang, blocks)
             VALUES (:id, :tenant_id, :label, :lang, :blocks)
             ON CONFLICT (document_id) DO UPDATE
                SET record_label = excluded.record_label, lang = excluded.lang, blocks = excluded.blocks, printed_at = NOW()
              WHERE document_print_data.tenant_id = excluded.tenant_id'
        )->execute([
            ':id' => $documentId,
            ':tenant_id' => $tenantId,
            ':label' => $printed->recordLabel,
            ':lang' => $printed->lang,
            ':blocks' => json_encode((object) $printed->blocks(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        ]);
    }
}
