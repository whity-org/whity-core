<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use PDO;
use Whity\Core\Report\FeedDataset;

/**
 * The rows the feed still answers as deleted (WHIT-1469, design section 43
 * §5.3, DF.7).
 *
 * A BI tool's incremental refresh asks for what changed since its last run; a
 * row that is simply gone is never in that answer, so the tool keeps it for
 * ever. Each place that really deletes a row a dataset serves writes its key
 * here, and the dataset answers it with `deleted = true` for 90 days.
 *
 * Voided, cancelled and archived rows are NOT deletions: they stay in their
 * dataset with their status.
 *
 * Written inside the deleting statement's transaction where there is one, so a
 * delete that rolls back leaves no record behind.
 */
final class FeedDeletions
{
    public const INVOICE_LINES = 'InvoiceLines';
    public const BILL_LINES = 'BillLines';
    public const ACTIVITIES = 'Activities';
    public const CONTACTS = 'Contacts';
    public const BRANCHES = 'Branches';

    /** @param list<int> $keys */
    public static function record(PDO $pdo, int $tenantId, string $dataset, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $insert = $pdo->prepare(
            'INSERT INTO feed_deletions (tenant_id, dataset, row_key, deleted_at) VALUES (:tenant_id, :dataset, :row_key, CURRENT_TIMESTAMP)'
        );
        foreach (array_values(array_unique($keys)) as $key) {
            $insert->execute([':tenant_id' => $tenantId, ':dataset' => $dataset, ':row_key' => $key]);
        }
        // Older records are of no use to anyone: a tool that has not refreshed
        // in 90 days reloads from the start. Cleared here, for this workspace,
        // rather than by a job that would have to run for every workspace.
        $purge = $pdo->prepare('DELETE FROM feed_deletions WHERE tenant_id = :tenant_id AND deleted_at < :before');
        $purge->execute([
            ':tenant_id' => $tenantId,
            ':before' => gmdate('Y-m-d H:i:s', time() - FeedDataset::DELETIONS_KEPT_DAYS * 86400),
        ]);
    }
}
