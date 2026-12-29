<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use PDO;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Money\Currency;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceInterface;

/**
 * What every core feed dataset shares (WHIT-1469): keyset paging, pushing the
 * declared filters down as bound parameters, answering deleted rows, and the
 * report-source half of the contract.
 *
 * WHAT STAYS IN EACH DATASET'S OWN FILE
 * -------------------------------------
 * The query. {@see baseQuery()} is a literal `SELECT … FROM … WHERE
 * x.tenant_id = :tenant_id …` in the dataset's class, where the tenant guard
 * reads it and a reviewer can see the whole predicate. This class only appends
 * ` AND <declared column expression> <operator> :fN` for each filter, the
 * keyset step and the order: column expressions are code from the dataset's
 * {@see FeedColumn}s, operators come from a fixed list, and every value is a
 * bound parameter. Nothing a request sent becomes SQL text (DF.5).
 *
 * DELETED ROWS
 * ------------
 * Read from `feed_deletions` and merged into the page by key (or by
 * `updated_at`, then key). They are answered only when every filter is on the
 * key, `updated_at` or `deleted`: a deleted row has no status or date left to
 * match, and an incremental refresh filters on `updated_at` alone.
 */
abstract class SqlFeedDataset implements FeedDataset
{
    public function __construct(protected readonly PDO $pdo, private readonly ?BranchAccess $branches = null)
    {
    }

    /** The branches this dataset covers for its reader; everything when it is made for no reader in particular. */
    protected function branchesOf(int $tenantId, int $callerId): BranchScope
    {
        return $this->branches?->scope($tenantId, $callerId, $this->requiredPermission()) ?? BranchScope::whole();
    }

    /**
     * The dataset's query: a literal `SELECT … WHERE <alias>.tenant_id =
     * :tenant_id …`, ending in its WHERE clause so filters can be ANDed on.
     */
    abstract protected function baseQuery(): string;

    /**
     * One database row as the feed answers it, keyed by column name.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    abstract protected function present(array $row): array;

    /** @return array{en: string, ar: string} */
    abstract protected function titles(): array;

    /**
     * What narrows the dataset to the caller beyond its permission, ANDed onto
     * {@see baseQuery()}: ` AND …` with its own bound parameters, or nothing.
     * The deals of someone who sees only their own (`crm.own_deals_only`), for
     * example. Every parameter name starts with `:v_`. Code in the dataset's
     * own file, like the query (WHIT-1554).
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @return array{0: string, 1: array<string, int|string|bool>}
     */
    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($tenantId, $callerId, $hasPermission);

        return ['', []];
    }

    public function key(): string
    {
        return 'feed_' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $this->entitySet()));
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

    /** A dataset is narrowed by `$filter`, not by report query keys. */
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
        $this->checkBranches($hasPermission, $reachesOu, $query);
        $limit = $query->pageSize;
        if ($query->remaining !== null) {
            $limit = min($limit, $query->remaining);
        }
        if ($limit <= 0) {
            return new FeedPage([], null);
        }

        [$liveWanted, $deletedWanted] = $this->which($query);
        $merged = [];
        if ($liveWanted) {
            foreach ($this->liveRows($tenantId, $this->visibility($tenantId, $callerId, $hasPermission), $query, $limit + 1) as $row) {
                $merged[] = ['k' => (int) $row['__key'], 'u' => (string) $row['__changed'], 'row' => $row];
            }
        }
        if ($deletedWanted) {
            foreach ($this->deletedRows($tenantId, $query, $limit + 1) as $row) {
                $merged[] = ['k' => (int) $row['row_key'], 'u' => (string) $row['deleted_at'], 'row' => null];
            }
        }
        $byChange = $query->orderByChange;
        usort($merged, static function (array $a, array $b) use ($byChange): int {
            if ($byChange) {
                $c = strcmp($a['u'], $b['u']);
                if ($c !== 0) {
                    return $c;
                }
            }

            return $a['k'] <=> $b['k'];
        });

        $more = count($merged) > $limit;
        $merged = array_slice($merged, 0, $limit);
        $rows = [];
        foreach ($merged as $entry) {
            $values = $entry['row'] === null
                ? $this->deletedRow($entry['k'], $entry['u'])
                : ['deleted' => false, 'updated_at' => self::timestamp($entry['u'])] + $this->present($entry['row']);
            $rows[] = self::project($values, $query->select, $this->feedColumns());
        }
        $last = $merged === [] ? null : $merged[count($merged) - 1];
        $remainingAfter = $query->remaining === null ? null : $query->remaining - count($rows);
        $next = $more && $last !== null && ($remainingAfter === null || $remainingAfter > 0)
            ? ['k' => $last['k'], 'u' => $byChange ? $last['u'] : null]
            : null;

        return new FeedPage($rows, $next);
    }

    public function count(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, FeedQuery $query): int
    {
        $this->checkBranches($hasPermission, $reachesOu, $query);
        [$liveWanted, $deletedWanted] = $this->which($query);
        $total = 0;
        if ($liveWanted) {
            [$visible, $visibleParams] = $this->visibility($tenantId, $callerId, $hasPermission);
            [$where, $params] = $this->conditions($query->filters, null, false);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM (' . $this->baseQuery() . $visible . $where . ') feed_rows');
            self::bind($stmt, $params + $visibleParams + [':tenant_id' => $tenantId]);
            $stmt->execute();
            $total += (int) $stmt->fetchColumn();
        }
        if ($deletedWanted) {
            [$where, $params] = $this->deletedConditions($query->filters, null, false);
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM feed_deletions d WHERE d.tenant_id = :tenant_id AND d.dataset = :dataset AND d.deleted_at >= :kept_from' . $where
            );
            self::bind($stmt, $params + [':tenant_id' => $tenantId, ':dataset' => $this->entitySet(), ':kept_from' => self::keptFrom()]);
            $stmt->execute();
            $total += (int) $stmt->fetchColumn();
        }

        return $total;
    }

    // ── values ─────────────────────────────────────────────────────────

    /** Minor units as a decimal in the currency's own decimals: 312000 JOD is `312.000`. */
    protected static function money(mixed $minor, mixed $currency): ?string
    {
        if ($minor === null || !is_string($currency) || $currency === '') {
            return null;
        }
        $value = (int) $minor;
        $exponent = Currency::exponentFor($currency);
        if ($exponent === 0) {
            return (string) $value;
        }
        $sign = $value < 0 ? '-' : '';
        $magnitude = abs($value);
        $divisor = 10 ** $exponent;

        return $sign . intdiv($magnitude, $divisor) . '.' . str_pad((string) ($magnitude % $divisor), $exponent, '0', STR_PAD_LEFT);
    }

    /** A scaled integer (a quantity with its decimals, a rate in basis points) as a decimal. */
    protected static function scaled(mixed $value, int $decimals): ?string
    {
        if ($value === null) {
            return null;
        }
        $int = (int) $value;
        if ($decimals <= 0) {
            return (string) $int;
        }
        $sign = $int < 0 ? '-' : '';
        $magnitude = abs($int);
        $divisor = 10 ** $decimals;

        return $sign . intdiv($magnitude, $divisor) . '.' . str_pad((string) ($magnitude % $divisor), $decimals, '0', STR_PAD_LEFT);
    }

    protected static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    /** A stored UTC timestamp as ISO 8601: `2026-12-02T09:30:00Z`. */
    protected static function timestamp(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(\.\d+)?/', $value, $m) !== 1) {
            return null;
        }
        $fraction = isset($m[3]) ? rtrim($m[3], '0') : '';

        return $m[1] . 'T' . $m[2] . ($fraction === '.' ? '' : $fraction) . 'Z';
    }

    protected static function int(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    protected static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    protected static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    // ── querying ───────────────────────────────────────────────────────

    /**
     * @param array{0: string, 1: array<string, int|string|bool>} $visibility
     * @return list<array<string, mixed>>
     */
    private function liveRows(int $tenantId, array $visibility, FeedQuery $query, int $limit): array
    {
        [$where, $params] = $this->conditions($query->filters, $query->after, $query->orderByChange);
        [$visible, $visibleParams] = $visibility;
        $params += $visibleParams;
        // Every dataset's query selects its key and change column under the
        // fixed aliases __key and __changed, so the order needs no expression.
        $stmt = $this->pdo->prepare(
            'SELECT * FROM (' . $this->baseQuery() . $visible . $where . ') feed_rows ORDER BY '
            . ($query->orderByChange ? '__changed, __key' : '__key') . ' LIMIT ' . (int) $limit
        );
        self::bind($stmt, $params + [':tenant_id' => $tenantId]);
        $stmt->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return list<array{row_key: mixed, deleted_at: mixed}> */
    private function deletedRows(int $tenantId, FeedQuery $query, int $limit): array
    {
        [$where, $params] = $this->deletedConditions($query->filters, $query->after, $query->orderByChange);
        $order = $query->orderByChange ? 'd.deleted_at, d.row_key' : 'd.row_key';
        $stmt = $this->pdo->prepare(
            'SELECT d.row_key, d.deleted_at FROM feed_deletions d
              WHERE d.tenant_id = :tenant_id AND d.dataset = :dataset AND d.deleted_at >= :kept_from' . $where . '
              ORDER BY ' . $order . ' LIMIT ' . (int) $limit
        );
        self::bind($stmt, $params + [':tenant_id' => $tenantId, ':dataset' => $this->entitySet(), ':kept_from' => self::keptFrom()]);
        $stmt->execute();
        /** @var list<array{row_key: mixed, deleted_at: mixed}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param list<FeedFilter>                   $filters
     * @param array{k: int, u: string|null}|null $after
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function conditions(array $filters, ?array $after, bool $byChange): array
    {
        $sql = '';
        $params = [];
        foreach ($filters as $i => $filter) {
            if ($filter->column === 'deleted') {
                continue;
            }
            $expression = $this->expression($filter->column);
            if ($filter->value === null) {
                $sql .= ' AND ' . $expression . ($filter->operator === 'eq' ? ' IS NULL' : ' IS NOT NULL');
                continue;
            }
            $sql .= ' AND ' . $expression . ' ' . $filter->sqlOperator() . ' :f' . $i;
            $params[':f' . $i] = $filter->value;
        }
        if ($after !== null) {
            $key = $this->expression($this->keyColumn());
            if ($byChange && $after['u'] !== null) {
                $changed = $this->expression($this->changeColumn());
                $sql .= ' AND (' . $changed . ' > :after_u1 OR (' . $changed . ' = :after_u2 AND ' . $key . ' > :after_k))';
                $params[':after_u1'] = $after['u'];
                $params[':after_u2'] = $after['u'];
            } else {
                $sql .= ' AND ' . $key . ' > :after_k';
            }
            $params[':after_k'] = $after['k'];
        }

        return [$sql, $params];
    }

    /**
     * @param list<FeedFilter>                   $filters
     * @param array{k: int, u: string|null}|null $after
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function deletedConditions(array $filters, ?array $after, bool $byChange): array
    {
        $sql = '';
        $params = [];
        foreach ($filters as $i => $filter) {
            if ($filter->column === 'deleted') {
                continue;
            }
            $column = $filter->column === $this->keyColumn() ? 'd.row_key' : 'd.deleted_at';
            if ($filter->value === null) {
                $sql .= ' AND ' . $column . ($filter->operator === 'eq' ? ' IS NULL' : ' IS NOT NULL');
                continue;
            }
            $sql .= ' AND ' . $column . ' ' . $filter->sqlOperator() . ' :f' . $i;
            $params[':f' . $i] = $filter->value;
        }
        if ($after !== null) {
            if ($byChange && $after['u'] !== null) {
                $sql .= ' AND (d.deleted_at > :after_u1 OR (d.deleted_at = :after_u2 AND d.row_key > :after_k))';
                $params[':after_u1'] = $after['u'];
                $params[':after_u2'] = $after['u'];
            } else {
                $sql .= ' AND d.row_key > :after_k';
            }
            $params[':after_k'] = $after['k'];
        }

        return [$sql, $params];
    }

    /**
     * Whether live rows, deleted rows, or both can match.
     *
     * @return array{0: bool, 1: bool}
     */
    private function which(FeedQuery $query): array
    {
        $live = true;
        $deleted = true;
        foreach ($query->filters as $filter) {
            if ($filter->column === 'deleted') {
                $wantsDeleted = ($filter->operator === 'eq') === ($filter->value === true);
                if (!in_array($filter->operator, ['eq', 'ne'], true) || $filter->value === null) {
                    throw FeedQueryException::notImplemented('deleted is filtered with eq or ne, true or false.');
                }
                $live = $live && !$wantsDeleted;
                $deleted = $deleted && $wantsDeleted;
                continue;
            }
            if ($filter->column !== $this->keyColumn() && $filter->column !== $this->changeColumn()) {
                $deleted = false;
            }
        }

        return [$live, $deleted];
    }

    /**
     * A branch filter names one branch: the caller must hold this dataset's
     * permission there, and reach it.
     *
     * @param callable(string, int|null=): bool $hasPermission
     * @param callable(int): bool               $reachesOu
     */
    private function checkBranches(callable $hasPermission, callable $reachesOu, FeedQuery $query): void
    {
        $branches = [];
        foreach ($this->feedColumns() as $column) {
            if ($column->isBranch) {
                $branches[$column->name] = true;
            }
        }
        foreach ($query->filters as $filter) {
            if (!isset($branches[$filter->column]) || $filter->operator !== 'eq' || !is_int($filter->value)) {
                continue;
            }
            $ou = $filter->value;
            if (!$hasPermission($this->requiredPermission(), $ou) || !($reachesOu($ou) || $hasPermission($this->requiredPermission()))) {
                throw FeedQueryException::badRequest('That branch is not one you can read.');
            }
        }
    }

    private function expression(string $column): string
    {
        foreach ($this->feedColumns() as $c) {
            if ($c->name === $column && $c->expression !== null) {
                return $c->expression;
            }
        }
        throw new \LogicException(sprintf('%s.%s has no expression', $this->entitySet(), $column));
    }

    /** @return array<string, mixed> */
    private function deletedRow(int $key, string $deletedAt): array
    {
        $values = [];
        foreach ($this->feedColumns() as $column) {
            $values[$column->name] = null;
        }
        $values[$this->keyColumn()] = $key;
        $values['updated_at'] = self::timestamp($deletedAt);
        $values['deleted'] = true;

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>|null    $select
     * @param list<FeedColumn>     $columns
     * @return array<string, mixed>
     */
    private static function project(array $values, ?array $select, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            if ($select === null || in_array($column->name, $select, true)) {
                $out[$column->name] = $values[$column->name] ?? null;
            }
        }

        return $out;
    }

    private static function keptFrom(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::DELETIONS_KEPT_DAYS * 86400);
    }

    /** @param array<string, mixed> $params */
    private static function bind(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
    }
}
