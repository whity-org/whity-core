<?php

declare(strict_types=1);

namespace Whity\Core\Document\Issuing;

use PDO;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Batches of documents that gave up, in the Inbox's Waiting for me of the person
 * who sent them (WHIT-2145). The line goes when the operator runs the batch again,
 * when it is cancelled, or after two weeks. A plugin's own batch has no person.
 */
final class FailedBatchesInboxSource implements InboxSource
{
    public const KEY = 'failed_batches';

    /** As long as the operator's list shows a failure. */
    private const DAYS = 14;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function label(): string
    {
        return 'Documents that could not all be made';
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_slice($this->items($tenantId, $profileId), $offset, $limit);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->items($tenantId, $profileId));
    }

    /** @return list<InboxItem> */
    private function items(int $tenantId, int $profileId): array
    {
        return array_map(static fn (array $b): InboxItem => new InboxItem(
            id: (string) $b['id'],
            title: sprintf('Making your documents stopped: %d of %d done', $b['made'], $b['total']),
            subtitle: 'Whoever runs Whity sees it too and can start it again. Those already made stay.',
            timestamp: $b['at'],
            status: 'waiting',
            resourceType: 'document_batch',
            resourceId: (string) $b['id'],
            meta: ['text' => 'batch_failed', 'made' => $b['made'], 'total' => $b['total']],
        ), BulkIssuing::gaveUpOf($this->pdo, $tenantId, $profileId, date('Y-m-d H:i:s', time() - self::DAYS * 86400)));
    }
}
