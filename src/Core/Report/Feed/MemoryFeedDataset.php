<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Report\FeedDataset;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceInterface;
use Whity\Sdk\Feed\Condition;
use Whity\Sdk\Feed\Request;

/**
 * A feed dataset whose rows come from code rather than a core query
 * (WHIT-1554): a plugin's {@see \Whity\Sdk\Feed\Dataset}, or an aggregated
 * report flattened ({@see ReportFeedDataset}).
 *
 * Whatever {@see candidates()} hands back is checked here the same way for
 * both: a row outside the request's filters or cursor is dropped, the rest are
 * ordered by key (or by `updated_at`, then key), cut to the page, and only the
 * declared columns are answered. Nothing here touches the database.
 */
abstract class MemoryFeedDataset implements FeedDataset
{
    /**
     * Rows that may be on this page, each with `id`, `updated_at` (UTC text)
     * and `deleted`, and the declared columns. At least `$limit` of them when
     * that many follow the cursor, or all there are.
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @return list<array<string, mixed>>
     * @throws FeedQueryException
     */
    abstract protected function candidates(int $tenantId, int $callerId, callable $hasPermission, FeedQuery $query, int $limit): array;

    /** @return array{en: string, ar: string} */
    abstract protected function titles(): array;

    public function key(): string
    {
        return 'feed_' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', str_replace('_', '', $this->entitySet())));
    }

    public function label(string $language): string
    {
        $titles = $this->titles();

        return str_starts_with(strtolower($language), 'ar') ? $titles['ar'] : $titles['en'];
    }

    /** @return list<ReportColumn> */
    public function columns(string $language): array
    {
        return array_map(static fn (FeedColumn $c): ReportColumn => $c->reportColumn($language), $this->feedColumns());
    }

    public function keyColumn(): string
    {
        return 'id';
    }

    public function changeColumn(): string
    {
        return 'updated_at';
    }

    /** @return list<string> */
    public function queryKeys(): array
    {
        return [];
    }

    public function withQuery(array $query, string $language): ReportSourceInterface
    {
        unset($language);
        if ($query !== []) {
            throw new InvalidReportQueryException('This dataset takes its filters from the feed request', (string) array_key_first($query));
        }

        return $this;
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        $query = new FeedQuery([new FeedFilter('deleted', 'eq', false)], false, max(0, min(self::MAX_PAGE, $limit)), max(0, $limit));

        return $this->page($tenantId, $callerId, $hasPermission, $reachesOu, $query)->rows;
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        return $this->count($tenantId, $callerId, $hasPermission, $reachesOu, new FeedQuery([new FeedFilter('deleted', 'eq', false)]));
    }

    public function page(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, FeedQuery $query): FeedPage
    {
        unset($reachesOu);
        $limit = $query->pageSize;
        if ($query->remaining !== null) {
            $limit = min($limit, $query->remaining);
        }
        if ($limit <= 0) {
            return new FeedPage([], null);
        }
        $rows = $this->kept($this->candidates($tenantId, $callerId, $hasPermission, $query, $limit + 1), $query);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->answer($row, $query->select);
        }
        $last = $rows === [] ? null : $rows[count($rows) - 1];
        $remainingAfter = $query->remaining === null ? null : $query->remaining - count($out);
        $next = $more && $last !== null && ($remainingAfter === null || $remainingAfter > 0)
            ? ['k' => (int) $last['id'], 'u' => $query->orderByChange ? (string) $last['updated_at'] : null]
            : null;

        return new FeedPage($out, $next);
    }

    public function count(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, FeedQuery $query): int
    {
        unset($reachesOu);

        return count($this->kept($this->candidates($tenantId, $callerId, $hasPermission, new FeedQuery($query->filters), PHP_INT_MAX), new FeedQuery($query->filters)));
    }

    /** The request in the SDK's terms. */
    protected static function sdkRequest(int $tenantId, int $callerId, FeedQuery $query, int $limit, bool $withCursor = true): Request
    {
        $after = $withCursor ? $query->after : null;

        return new Request(
            $tenantId,
            $callerId,
            array_map(static fn (FeedFilter $f): Condition => new Condition($f->column, $f->operator, $f->value), $query->filters),
            $query->orderByChange,
            $after === null ? null : (int) $after['k'],
            $after === null ? null : $after['u'],
            max(1, min($limit, self::MAX_PAGE + 1)),
        );
    }

    /** A time as the database's UTC text, `Y-m-d H:i:s[.u]`, from that or ISO 8601. */
    protected static function utcText(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value, $m) !== 1) {
            return null;
        }
        $fraction = $m[3] ?? '';
        $zone = $m[4] ?? '';
        if ($zone !== '' && $zone !== 'Z') {
            return FeedRequestParser::utc($m[1] . 'T' . $m[2] . $fraction . $zone);
        }

        return $m[1] . ' ' . $m[2] . $fraction;
    }

    /**
     * The candidates this request asks for, in page order.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function kept(array $rows, FeedQuery $query): array
    {
        $request = self::sdkRequest(0, 0, $query, self::MAX_PAGE);
        $kept = [];
        foreach ($rows as $row) {
            if (!is_int($row['id'] ?? null)) {
                continue;
            }
            $row['updated_at'] = self::utcText($row['updated_at'] ?? null);
            $row['deleted'] = ($row['deleted'] ?? false) === true;
            if ($row['updated_at'] === null || !$request->wants($row)) {
                continue;
            }
            $kept[$row['id']] = $row;
        }
        $kept = array_values($kept);
        $byChange = $query->orderByChange;
        usort($kept, static function (array $a, array $b) use ($byChange): int {
            if ($byChange) {
                $c = strcmp((string) $a['updated_at'], (string) $b['updated_at']);
                if ($c !== 0) {
                    return $c;
                }
            }

            return $a['id'] <=> $b['id'];
        });

        return $kept;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>|null    $select
     * @return array<string, mixed>
     */
    private function answer(array $row, ?array $select): array
    {
        $deleted = $row['deleted'] === true;
        $out = [];
        foreach ($this->feedColumns() as $column) {
            if ($select !== null && !in_array($column->name, $select, true)) {
                continue;
            }
            $out[$column->name] = match (true) {
                $column->name === 'updated_at' => self::iso((string) $row['updated_at']),
                $column->name === 'deleted' => $deleted,
                $column->name === 'id' => $row['id'],
                $deleted => null,
                default => self::typed($column, $row[$column->name] ?? null),
            };
        }

        return $out;
    }

    private static function typed(FeedColumn $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($column->type) {
            FeedColumn::INT => is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1) ? (int) $value : null,
            FeedColumn::BOOLEAN => is_bool($value) ? $value : null,
            FeedColumn::DECIMAL => is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1 ? $value : (is_int($value) ? (string) $value : null),
            FeedColumn::DATE => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($value, 0, 10)) === 1 ? substr($value, 0, 10) : null,
            FeedColumn::DATETIME => ($utc = self::utcText($value)) === null ? null : self::iso($utc),
            default => is_scalar($value) ? (string) $value : null,
        };
    }

    private static function iso(string $utc): string
    {
        $fraction = '';
        if (preg_match('/(\.\d+)$/', $utc, $m) === 1) {
            $fraction = rtrim($m[1], '0');
            $fraction = $fraction === '.' ? '' : $fraction;
        }

        return substr($utc, 0, 10) . 'T' . substr($utc, 11, 8) . $fraction . 'Z';
    }
}
