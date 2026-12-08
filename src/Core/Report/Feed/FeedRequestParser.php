<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Report\FeedDataset;

/**
 * Reads the OData query options a feed request may carry, against one
 * dataset's declared columns (WHIT-1469, design section 43 §5.2, DF.5, DF.6).
 *
 * - `$select`: any declared column.
 * - `$filter`: `eq ne gt ge lt le` joined by `and`, with brackets, on the
 *   dataset's filterable columns. A literal is checked against the column's
 *   type. Anything else (`or`, `not`, a function, a column that cannot be
 *   filtered on) is a 501 naming what was asked.
 * - `$orderby`: the key or `updated_at`, ascending.
 * - `$top`, `$count`, `$skiptoken` (the signed cursor), `$format=json`.
 * - `$skip`, `$expand`, `$apply`, `$search`, `$compute`: 501.
 *
 * The result is values and column NAMES only; no text from the request ever
 * reaches a query except as a bound parameter.
 */
final class FeedRequestParser
{
    private const REFUSED = [
        '$skip' => 'The feed pages on its own with @odata.nextLink; $skip is not supported. Remove it and the tool will follow the pages.',
        '$expand' => 'The feed does not expand related rows. Load each dataset and join them in the tool.',
        '$apply' => 'The feed does not aggregate. Load the rows and aggregate them in the tool.',
        '$search' => 'The feed does not search. Use $filter on the columns listed in $metadata.',
        '$compute' => 'The feed does not compute columns. Compute them in the tool.',
        '$levels' => 'The feed does not expand related rows.',
    ];

    /**
     * @param array<string, string> $params the request's query string
     * @return array{query: FeedQuery, token: string|null, hash: string}
     * @throws FeedQueryException
     */
    public static function parse(FeedDataset $dataset, array $params): array
    {
        foreach (self::REFUSED as $option => $message) {
            if (array_key_exists($option, $params)) {
                throw FeedQueryException::notImplemented($message);
            }
        }
        $format = strtolower(trim($params['$format'] ?? ''));
        if ($format !== '' && $format !== 'json' && !str_starts_with($format, 'application/json')) {
            throw FeedQueryException::notImplemented('The feed answers in JSON only.');
        }

        $columns = [];
        foreach ($dataset->feedColumns() as $column) {
            $columns[$column->name] = $column;
        }

        $select = null;
        $rawSelect = trim($params['$select'] ?? '');
        if ($rawSelect !== '' && $rawSelect !== '*') {
            $select = [];
            foreach (explode(',', $rawSelect) as $name) {
                $name = trim($name);
                if (!isset($columns[$name])) {
                    throw FeedQueryException::badRequest(sprintf('%s has no column "%s". The columns are listed in $metadata.', $dataset->entitySet(), $name));
                }
                if (!in_array($name, $select, true)) {
                    $select[] = $name;
                }
            }
        }

        $filters = self::filters($dataset, $columns, trim($params['$filter'] ?? ''));

        $orderByChange = false;
        $order = trim($params['$orderby'] ?? '');
        if ($order !== '') {
            $parts = preg_split('/\s+/', $order) ?: [];
            $column = $parts[0] ?? '';
            $direction = strtolower($parts[1] ?? 'asc');
            if (count($parts) > 2 || str_contains($order, ',') || !in_array($column, [$dataset->keyColumn(), $dataset->changeColumn()], true)) {
                throw FeedQueryException::notImplemented(sprintf(
                    'The feed sorts by %s or %s only, so that pages stay stable. Sort in the tool instead.',
                    $dataset->keyColumn(),
                    $dataset->changeColumn()
                ));
            }
            if ($direction !== 'asc') {
                throw FeedQueryException::notImplemented('The feed sorts ascending only, so that pages stay stable. Sort in the tool instead.');
            }
            $orderByChange = $column === $dataset->changeColumn();
        }

        $top = null;
        $rawTop = trim($params['$top'] ?? '');
        if ($rawTop !== '') {
            if (!ctype_digit($rawTop) || strlen($rawTop) > 12) {
                throw FeedQueryException::badRequest('$top is a whole number.');
            }
            $top = (int) $rawTop;
        }

        $count = strtolower(trim($params['$count'] ?? ''));
        if ($count !== '' && $count !== 'true' && $count !== 'false') {
            throw FeedQueryException::badRequest('$count is true or false.');
        }

        $token = isset($params['$skiptoken']) && $params['$skiptoken'] !== '' ? $params['$skiptoken'] : null;
        $hash = hash('sha256', json_encode([
            array_map(static fn (FeedFilter $f): array => [$f->column, $f->operator, $f->value], $filters),
            $orderByChange,
            $select,
        ], JSON_THROW_ON_ERROR));

        $pageSize = $top === null ? FeedDataset::MAX_PAGE : max(0, min(FeedDataset::MAX_PAGE, $top));

        return [
            'query' => new FeedQuery($filters, $orderByChange, $pageSize, $top, null, $select, $count === 'true'),
            'token' => $token,
            'hash' => $hash,
        ];
    }

    /**
     * @param array<string, FeedColumn> $columns
     * @return list<FeedFilter>
     */
    private static function filters(FeedDataset $dataset, array $columns, string $filter): array
    {
        if ($filter === '') {
            return [];
        }
        if (strlen($filter) > 2048) {
            throw FeedQueryException::badRequest('$filter is too long (maximum 2048 characters).');
        }
        $tokens = self::tokens($filter);
        $filters = [];
        $depth = 0;
        $expectComparison = true;
        $i = 0;
        $n = count($tokens);
        while ($i < $n) {
            $token = $tokens[$i];
            if ($expectComparison) {
                if ($token === '(') {
                    $depth++;
                    if ($depth > 10) {
                        throw FeedQueryException::badRequest('$filter nesting depth exceeds the maximum of 10.');
                    }
                    $i++;
                    continue;
                }
                if (count($filters) >= 25) {
                    throw FeedQueryException::badRequest('$filter exceeds the maximum of 25 conditions.');
                }
                if ($i + 2 >= $n) {
                    throw self::unsupported($dataset, $filter);
                }
                $name = $token;
                $operator = strtolower($tokens[$i + 1]);
                $literal = $tokens[$i + 2];
                if (
                    preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1
                    || strtolower($name) === 'not'
                    || $operator === '(' || $literal === '(' || $literal === ')'
                ) {
                    throw self::unsupported($dataset, $filter);
                }
                if (!isset($columns[$name])) {
                    throw FeedQueryException::badRequest(sprintf('%s has no column "%s". The columns are listed in $metadata.', $dataset->entitySet(), $name));
                }
                $column = $columns[$name];
                if (!$column->filterable) {
                    throw FeedQueryException::notImplemented(sprintf(
                        '%s cannot be filtered on %s. Filter on %s, or filter in the tool.',
                        $dataset->entitySet(),
                        $name,
                        implode(', ', self::filterableNames($columns))
                    ));
                }
                if (!array_key_exists($operator, FeedFilter::OPERATORS)) {
                    throw FeedQueryException::notImplemented(sprintf(
                        'The feed filters %s with eq, ne, gt, ge, lt or le only.',
                        $name
                    ));
                }
                $filters[] = new FeedFilter($name, $operator, self::literal($column, $operator, $literal));
                $i += 3;
                $expectComparison = false;
                continue;
            }
            if ($token === ')') {
                if ($depth === 0) {
                    throw self::unsupported($dataset, $filter);
                }
                $depth--;
                $i++;
                continue;
            }
            if (strtolower($token) === 'and') {
                $expectComparison = true;
                $i++;
                continue;
            }
            throw self::unsupported($dataset, $filter);
        }
        if ($expectComparison || $depth !== 0) {
            throw self::unsupported($dataset, $filter);
        }

        return $filters;
    }

    /** @return list<string> */
    private static function tokens(string $filter): array
    {
        $tokens = [];
        $length = strlen($filter);
        $i = 0;
        while ($i < $length) {
            $c = $filter[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            if ($c === '(' || $c === ')') {
                $tokens[] = $c;
                $i++;
                continue;
            }
            if ($c === "'") {
                $value = "'";
                $i++;
                $closed = false;
                while ($i < $length) {
                    if ($filter[$i] === "'") {
                        if (($filter[$i + 1] ?? '') === "'") {
                            $value .= "''";
                            $i += 2;
                            continue;
                        }
                        $value .= "'";
                        $i++;
                        $closed = true;
                        break;
                    }
                    $value .= $filter[$i];
                    $i++;
                }
                if (!$closed) {
                    throw FeedQueryException::badRequest('A text value in $filter is missing its closing quote.');
                }
                $tokens[] = $value;
                continue;
            }
            $start = $i;
            while ($i < $length && !ctype_space($filter[$i]) && $filter[$i] !== '(' && $filter[$i] !== ')') {
                $i++;
            }
            $tokens[] = substr($filter, $start, $i - $start);
        }

        return $tokens;
    }

    /** @throws FeedQueryException */
    private static function literal(FeedColumn $column, string $operator, string $raw): string|int|bool|null
    {
        if ($raw === 'null') {
            if ($operator !== 'eq' && $operator !== 'ne') {
                throw FeedQueryException::badRequest(sprintf('%s can be compared with null using eq or ne only.', $column->name));
            }

            return null;
        }
        $wrong = static fn (string $what): FeedQueryException => FeedQueryException::badRequest(sprintf('%s is %s.', $column->name, $what));

        switch ($column->type) {
            case FeedColumn::INT:
                if (preg_match('/^-?\d{1,18}$/', $raw) !== 1) {
                    throw $wrong('a whole number');
                }

                return (int) $raw;
            case FeedColumn::BOOLEAN:
                if ($raw !== 'true' && $raw !== 'false') {
                    throw $wrong('true or false');
                }

                return $raw === 'true';
            case FeedColumn::STRING:
                if (strlen($raw) < 2 || $raw[0] !== "'" || $raw[strlen($raw) - 1] !== "'") {
                    throw $wrong("text, in single quotes ('paid')");
                }

                return str_replace("''", "'", substr($raw, 1, -1));
            case FeedColumn::DATE:
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw $wrong('a date (2026-01-31)');
                }

                return $raw;
            case FeedColumn::DATETIME:
                return self::utc($raw) ?? throw $wrong('a date and time (2026-01-31T09:00:00Z)');
        }

        throw FeedQueryException::notImplemented(sprintf('%s cannot be filtered on.', $column->name));
    }

    /** An ISO 8601 date or date-time, as the database's UTC text (`Y-m-d H:i:s[.u]`). */
    public static function utc(string $raw): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $raw .= 'T00:00:00Z';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(:\d{2})?(\.\d{1,7})?(Z|[+-]\d{2}:\d{2})$/', $raw, $m) !== 1) {
            return null;
        }
        $fraction = $m[4] !== '' ? substr($m[4] . '000000', 0, 7) : '';
        try {
            $at = new \DateTimeImmutable($m[1] . 'T' . $m[2] . ($m[3] !== '' ? $m[3] : ':00') . $fraction . $m[5]);
        } catch (\Exception) {
            return null;
        }
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $text = $utc->format('Y-m-d H:i:s');
        $micro = $utc->format('u');

        return $micro !== '000000' ? $text . '.' . $micro : $text;
    }

    /**
     * @param array<string, FeedColumn> $columns
     * @return list<string>
     */
    private static function filterableNames(array $columns): array
    {
        return array_values(array_map(
            static fn (FeedColumn $c): string => $c->name,
            array_filter($columns, static fn (FeedColumn $c): bool => $c->filterable)
        ));
    }

    private static function unsupported(FeedDataset $dataset, string $filter): FeedQueryException
    {
        return FeedQueryException::notImplemented(sprintf(
            'The feed understands $filter comparisons joined by "and" only (for example: updated_at gt 2026-01-01T00:00:00Z and status eq \'paid\'). It could not use: %s. Filter in the tool, or on %s.',
            mb_substr($filter, 0, 200),
            $dataset->entitySet()
        ));
    }
}
