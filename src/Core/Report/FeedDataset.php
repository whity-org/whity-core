<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\FeedPage;
use Whity\Core\Report\Feed\FeedQuery;

/**
 * One entity set of the data feed (WHIT-1469, design section 43 §4.1, DF.2).
 *
 * A dataset is a report source plus the three things a BI tool needs and the
 * report contract lacks: a stable KEY column, a CHANGE column (`updated_at`)
 * and KEYSET paging. Everything else the report contract promises still
 * holds: the dataset runs its own literal query with a `tenant_id` predicate
 * the tenant guard reads, it is gated on the EXISTING permission that governs
 * the same rows on their own screen, and visibility goes in the WHERE.
 *
 * Rows come back already shaped for the wire: money as a decimal string in the
 * row's own currency decimals with a `currency` column beside it, dates as
 * `Y-m-d`, times as ISO 8601 in UTC, column names as stable English
 * identifiers (DF.8, DF.9).
 *
 * A row deleted within the last 90 days is still answered, with its key, its
 * `updated_at` (when it was deleted) and `deleted = true`, so an incremental
 * refresh sees the delete (DF.7).
 */
interface FeedDataset extends QueryableReportSource
{
    /** The page size ceiling (DF.6). */
    public const MAX_PAGE = 5000;

    /** How long a deleted row is still answered (DF.7). */
    public const DELETIONS_KEPT_DAYS = 90;

    /** The entity set's name in the feed, e.g. `Invoices`. Stable within `/v1`. */
    public function entitySet(): string;

    /** The OData entity type's name, e.g. `Invoice`. */
    public function entityType(): string;

    /**
     * Every column, in order, with its type, both labels and whether it may be
     * filtered on.
     *
     * @return list<FeedColumn>
     */
    public function feedColumns(): array;

    /** The key column's name (an integer column). */
    public function keyColumn(): string;

    /** The change column's name: always `updated_at` in `/v1`. */
    public function changeColumn(): string;

    /**
     * One page of rows for this caller.
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @param callable(int): bool               $reachesOu
     * @throws Feed\FeedQueryException
     */
    public function page(
        int $tenantId,
        int $callerId,
        callable $hasPermission,
        callable $reachesOu,
        FeedQuery $query,
    ): FeedPage;

    /**
     * How many rows match the query's filters, counted by the same predicate.
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @param callable(int): bool               $reachesOu
     * @throws Feed\FeedQueryException
     */
    public function count(
        int $tenantId,
        int $callerId,
        callable $hasPermission,
        callable $reachesOu,
        FeedQuery $query,
    ): int;
}
