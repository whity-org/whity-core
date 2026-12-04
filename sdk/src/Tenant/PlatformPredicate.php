<?php

declare(strict_types=1);

namespace Whity\Sdk\Tenant;

/**
 * Whether one SQL statement reads a platform's tables the way it may
 * (SDK 1.194, design section 45 §4.1, register MK.3). Used by
 * {@see TenantPredicateScanner}; a plugin never calls it.
 *
 * A platform is one workspace over many vendor workspaces. The tables its owner
 * reads across vendors carry `platform_id` as well as `tenant_id`, so for them
 * (and only them) there is a second way to be scoped. This class is stricter
 * than the tenant check beside it, because `platform_id` opens many workspaces
 * at once:
 *
 *  - EVERY table reference is checked, not the statement as a whole. Each one
 *    needs its own equality in a WHERE or ON that always applies: not under an
 *    OR or a NOT, not in a SET, not in another sub-select, and not in the ON of
 *    an outer join for the table the join keeps.
 *  - The equality is with a BOUND value (`platform_id = :platform_id`). A
 *    literal, a list, a range or an expression is refused. Or it is with a
 *    table already scoped in the same statement (`p.id = v.platform_id`).
 *  - A statement scoped by platform may touch NO other tenant-owned table. That
 *    is how a vendor's books, contacts and chats stay out of an owner's reach
 *    even through `i.tenant_id = v.tenant_id`.
 *  - A vendor's own row never opens the platform: from `v.tenant_id = :tenant_id`
 *    a statement may go on to the platform's rules and plans, and never to
 *    other vendors' rows.
 *
 * It reads SQL by its words, so it errs toward refusing: write the simple form,
 * or two statements.
 *
 * @internal
 *
 * @phpstan-type Token array{0: string, 1: string, 2: int} kind, text (upper case for words), depth
 * @phpstan-type Ref array{table: string, alias: string, scope: string, at: int, join: string, kind: string}
 */
final class PlatformPredicate
{
    /** Rows of one workspace. */
    private const TENANT = 'tenant';
    /** Everything on one platform. */
    private const PLATFORM = 'platform';
    /** The platform's own rows, reached from a vendor's membership. */
    private const MEMBER = 'member';

    private const WORD = 'word';
    private const BIND = 'bind';
    private const SYMBOL = 'symbol';

    /** Words that can't be a table's alias. */
    private const NOT_ALIAS = [
        'WHERE', 'SET', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'FULL', 'CROSS', 'NATURAL', 'ON', 'USING', 'GROUP', 'ORDER',
        'HAVING', 'LIMIT', 'OFFSET', 'FOR', 'RETURNING', 'UNION', 'INTERSECT', 'EXCEPT', 'WINDOW', 'FETCH', 'AND', 'OR',
        'LATERAL', 'TABLESAMPLE', 'SELECT', 'VALUES', 'DEFAULT',
    ];

    /** Words no condition goes back past at its own depth. */
    private const OPENS_CLAUSE = [
        'WHERE', 'ON', 'JOIN', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'RETURNING', 'UNION', 'INTERSECT', 'EXCEPT',
        'SET', 'SELECT', 'FROM', 'CASE', 'WHEN', 'THEN', 'ELSE',
    ];

    public function __construct(private readonly TenantTableRegistry $registry)
    {
    }

    /**
     * The tables this statement reads without being allowed to; [] when it is
     * fine; null when it touches no platform table, so the tenant check decides.
     *
     * @return list<string>|null
     */
    public function unscoped(string $sql): ?array
    {
        $lower = strtolower($sql);
        if (array_filter($this->registry->platformTables(), static fn (string $t): bool => str_contains($lower, $t)) === []) {
            return null;
        }
        $tokens = self::tokens($sql);
        $scopes = self::scopes($tokens);
        $refs = $this->refs($tokens, $scopes);
        $ours = array_filter($refs, static fn (array $r): bool => in_array($r['kind'], TenantTableRegistry::PLATFORM_KINDS, true));
        if ($ours === []) {
            return null;
        }
        // An outer join that keeps the unmatched rows of a table named earlier
        // undoes that table's own ON; nothing here needs one.
        foreach ($tokens as [$kind, $text]) {
            if ($kind === self::WORD && ($text === 'RIGHT' || $text === 'FULL')) {
                return self::names($ours);
            }
        }

        $equalities = $this->equalities($tokens, $scopes, $refs);
        $reach = $this->reach($refs, $equalities);
        // Naming the vendor as well doesn't help: an owner choosing a workspace
        // is still an owner, and its books are still its own.
        $wide = array_filter($equalities, static fn (array $e): bool => $e['to'] === null && self::bound($refs[$e['ref']]['kind'], $e['column']) === self::PLATFORM) !== [];
        $refused = [];
        foreach ($refs as $i => $ref) {
            if ($ref['kind'] === '') {
                continue;
            }
            if (!isset($reach[$i]) || ($ref['kind'] === self::TENANT && $wide)) {
                $refused[] = $ref;
            }
        }

        return self::names($refused);
    }

    // ---- reading the statement ----

    /**
     * The statement's words, bound values and symbols, without comments and
     * text in quotes.
     *
     * @return list<Token>
     */
    private static function tokens(string $sql): array
    {
        // A PHP single-quoted string keeps its quotes escaped.
        $sql = str_replace(["\\'", '\\"'], ["'", '"'], $sql);
        $pattern = <<<'REGEX'
            ~(?<skip>--[^\n]*|/\*.*?\*/|\s+)
            |(?<text>'(?:[^']|'')*')
            |(?<quoted>"[^"]+"|`[^`]+`)
            |(?<cast>::\s*[A-Za-z_][A-Za-z0-9_]*)
            |(?<bind>:[A-Za-z_][A-Za-z0-9_]*|\?)
            |(?<word>[A-Za-z_][A-Za-z0-9_]*)
            |(?<number>\d+(?:\.\d+)?)
            |(?<symbol><>|!=|<=|>=|\|\||.)~xs
            REGEX;
        preg_match_all($pattern, $sql, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $tokens = [];
        $depth = 0;
        foreach ($found as $m) {
            if (($m['skip'] ?? null) !== null || ($m['cast'] ?? null) !== null) {
                continue;
            }
            if (($m['word'] ?? null) !== null) {
                $tokens[] = [self::WORD, strtoupper($m['word']), $depth];
            } elseif (($m['quoted'] ?? null) !== null) {
                $tokens[] = [self::WORD, strtoupper(substr($m['quoted'], 1, -1)), $depth];
            } elseif (($m['bind'] ?? null) !== null) {
                $tokens[] = [self::BIND, $m['bind'], $depth];
            } else {
                $symbol = ($m['text'] ?? null) !== null ? "''" : ($m['number'] ?? $m['symbol'] ?? '');
                if ($symbol === ')') {
                    $depth--;
                }
                $tokens[] = [self::SYMBOL, $symbol, $depth];
                if ($symbol === '(') {
                    $depth++;
                }
            }
        }

        return $tokens;
    }

    /**
     * Which SELECT, UPDATE or DELETE each token belongs to, as a path: a
     * sub-select is below the statement it is in, and the two sides of a UNION
     * are apart. Brackets that only group a condition don't start a scope.
     *
     * @param list<Token> $tokens
     * @return list<string>
     */
    private static function scopes(array $tokens): array
    {
        $scopes = [];
        $stack = ['0'];
        $next = 0;
        foreach ($tokens as $i => [$kind, $text]) {
            if ($kind === self::SYMBOL && $text === '(') {
                $scopes[] = $stack[count($stack) - 1];
                $inner = $tokens[$i + 1] ?? null;
                $stack[] = $inner !== null && $inner[0] === self::WORD && in_array($inner[1], ['SELECT', 'WITH', 'UPDATE', 'DELETE', 'INSERT'], true)
                    ? $stack[count($stack) - 1] . '/' . ++$next
                    : $stack[count($stack) - 1];
                continue;
            }
            if ($kind === self::SYMBOL && $text === ')') {
                if (count($stack) > 1) {
                    array_pop($stack);
                }
                $scopes[] = $stack[count($stack) - 1];
                continue;
            }
            if (($kind === self::WORD && in_array($text, ['UNION', 'INTERSECT', 'EXCEPT'], true)) || ($kind === self::SYMBOL && $text === ';')) {
                $top = $stack[count($stack) - 1];
                $cut = strrpos($top, '/');
                $stack[count($stack) - 1] = ($cut === false ? '' : substr($top, 0, $cut)) . '/' . ++$next;
            }
            $scopes[] = $stack[count($stack) - 1];
        }

        return $scopes;
    }

    /**
     * Every table named after FROM, JOIN, UPDATE or USING, and after a comma in
     * a FROM list. A table the registry doesn't know has kind ''.
     *
     * @param list<Token>  $tokens
     * @param list<string> $scopes
     * @return list<Ref>
     */
    private function refs(array $tokens, array $scopes): array
    {
        $refs = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            [$kind, $text] = $tokens[$i];
            if ($kind !== self::WORD || !in_array($text, ['FROM', 'JOIN', 'UPDATE', 'USING'], true)) {
                continue;
            }
            if ($text === 'UPDATE' && in_array($tokens[$i - 1][1] ?? '', ['FOR', 'KEY', 'DO'], true)) {
                continue; // A row lock or an upsert, not a table.
            }
            $join = $text === 'JOIN' ? self::joinKind($tokens, $i) : '';
            $at = $i + 1;
            while (true) {
                while (($tokens[$at][1] ?? '') === 'ONLY' || ($tokens[$at][1] ?? '') === 'LATERAL') {
                    $at++;
                }
                $named = $tokens[$at] ?? null;
                if ($named === null || $named[0] !== self::WORD || in_array($named[1], self::NOT_ALIAS, true)) {
                    break;
                }
                $table = strtolower($named[1]);
                $at++;
                while (($tokens[$at][1] ?? '') === '.' && ($tokens[$at + 1][0] ?? '') === self::WORD) {
                    $table = strtolower($tokens[$at + 1][1]);
                    $at += 2;
                }
                $alias = $table;
                if (($tokens[$at][1] ?? '') === 'AS') {
                    $at++;
                }
                if (($tokens[$at][0] ?? '') === self::WORD && !in_array($tokens[$at][1], self::NOT_ALIAS, true)) {
                    $alias = strtolower($tokens[$at][1]);
                    $at++;
                }
                $refs[] = ['table' => $table, 'alias' => $alias, 'scope' => $scopes[$i], 'at' => $i, 'join' => $join, 'kind' => $this->kindOf($table)];
                if (($tokens[$at][1] ?? '') !== ',' || $text === 'UPDATE') {
                    break;
                }
                $at++;
            }
        }

        return $refs;
    }

    private function kindOf(string $table): string
    {
        $platform = $this->registry->platformKind($table);
        if ($platform !== null) {
            return $platform;
        }

        return $this->registry->isTenantOwned($table) && !$this->registry->isGlobal($table) ? self::TENANT : '';
    }

    /** @param list<Token> $tokens */
    private static function joinKind(array $tokens, int $join): string
    {
        for ($i = $join - 1; $i >= max(0, $join - 2); $i--) {
            if ($tokens[$i][1] === 'LEFT') {
                return 'LEFT';
            }
        }

        return 'INNER';
    }

    /**
     * The equalities that always hold where they stand, each for one side: which
     * reference's column equals a bound value (`to` null) or another column.
     *
     * @param list<Token>  $tokens
     * @param list<string> $scopes
     * @param list<Ref>    $refs
     * @return list<array{ref: int, column: string, to: array{int, string}|null}>
     */
    private function equalities(array $tokens, array $scopes, array $refs): array
    {
        $out = [];
        foreach ($tokens as $i => [$kind, $text]) {
            if ($kind !== self::SYMBOL || $text !== '=') {
                continue;
            }
            [$left, $before] = self::operandBefore($tokens, $i);
            [$right, $after] = self::operandAfter($tokens, $i);
            if ($left === null || $right === null || !self::ends($tokens[$after] ?? null)) {
                continue;
            }
            $clause = self::clause($tokens, $before);
            if ($clause === null) {
                continue;
            }
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                if ($one['bind']) {
                    continue;
                }
                $ref = self::resolve($one, $scopes[$i], $refs, false);
                if ($ref === null || !self::applies($clause, $tokens, $refs[$ref])) {
                    continue;
                }
                if ($other['bind']) {
                    $out[] = ['ref' => $ref, 'column' => $one['column'], 'to' => null];
                    continue;
                }
                $to = self::resolve($other, $scopes[$i], $refs, true);
                if ($to !== null && $to !== $ref) {
                    $out[] = ['ref' => $ref, 'column' => $one['column'], 'to' => [$to, $other['column']]];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<Token> $tokens
     * @return array{0: array{bind: bool, alias: string, column: string}|null, 1: int} the operand, and the token before it
     */
    private static function operandBefore(array $tokens, int $at): array
    {
        $last = $tokens[$at - 1] ?? null;
        if ($last === null || $last[0] === self::SYMBOL) {
            return [null, $at - 1];
        }
        if ($last[0] === self::BIND) {
            return [['bind' => true, 'alias' => '', 'column' => ''], $at - 2];
        }
        if (($tokens[$at - 2][1] ?? '') === '.' && ($tokens[$at - 3][0] ?? '') === self::WORD) {
            return [['bind' => false, 'alias' => strtolower($tokens[$at - 3][1]), 'column' => strtolower($last[1])], $at - 4];
        }

        return [['bind' => false, 'alias' => '', 'column' => strtolower($last[1])], $at - 2];
    }

    /**
     * @param list<Token> $tokens
     * @return array{0: array{bind: bool, alias: string, column: string}|null, 1: int} the operand, and the token after it
     */
    private static function operandAfter(array $tokens, int $at): array
    {
        $first = $tokens[$at + 1] ?? null;
        if ($first === null || $first[0] === self::SYMBOL) {
            return [null, $at + 1];
        }
        if ($first[0] === self::BIND) {
            return [['bind' => true, 'alias' => '', 'column' => ''], $at + 2];
        }
        if (($tokens[$at + 2][1] ?? '') === '.' && ($tokens[$at + 3][0] ?? '') === self::WORD) {
            return [['bind' => false, 'alias' => strtolower($first[1]), 'column' => strtolower($tokens[$at + 3][1])], $at + 4];
        }

        return [['bind' => false, 'alias' => '', 'column' => strtolower($first[1])], $at + 2];
    }

    /**
     * Whether an equality may end here, rather than go on as an expression.
     *
     * @param Token|null $next
     */
    private static function ends(?array $next): bool
    {
        if ($next === null || $next[0] === self::BIND) {
            // A bind right after is the first key of the parameters, not SQL.
            return true;
        }
        if ($next[0] === self::WORD) {
            return !in_array($next[1], ['OR', 'IS', 'IN', 'NOT', 'LIKE', 'ILIKE', 'BETWEEN', 'COLLATE', 'AT'], true);
        }

        return in_array($next[1], [')', ';', ',', "''"], true);
    }

    /**
     * The WHERE or ON the condition starting after `$before` belongs to, when the
     * condition holds for every row it keeps: joined only by AND at its own level
     * and at each bracket around it. Null otherwise.
     *
     * @param list<Token> $tokens
     * @return int|null the index of its WHERE or ON
     */
    private static function clause(array $tokens, int $before): ?int
    {
        $at = $before;
        $opener = $tokens[$at] ?? null;
        while ($opener !== null) {
            if ($opener[0] === self::WORD && !in_array($opener[1], ['WHERE', 'ON', 'AND'], true)) {
                return null;
            }
            if ($opener[0] !== self::WORD && $opener[1] !== '(') {
                return null;
            }
            if ($opener[0] === self::WORD && $opener[1] !== 'AND') {
                return self::onlyAnd($tokens, $at) ? $at : null;
            }
            $start = $at;
            if ($opener[1] === 'AND') {
                // Back to what opened this level: its WHERE or ON, or a bracket.
                $depth = $opener[2];
                for ($start = $at - 1; $start >= 0; $start--) {
                    [$kind, $text, $here] = $tokens[$start];
                    if ($here < $depth) {
                        break;
                    }
                    if ($here === $depth && $kind === self::WORD && in_array($text, self::OPENS_CLAUSE, true)) {
                        break;
                    }
                }
                if ($start < 0) {
                    return null;
                }
                if (in_array($tokens[$start][1], ['WHERE', 'ON'], true) && $tokens[$start][0] === self::WORD) {
                    return self::onlyAnd($tokens, $start) ? $start : null;
                }
            }
            // A bracket: everything in it is joined by AND, and so is what it stands in.
            if ($tokens[$start][1] !== '(' || !self::onlyAnd($tokens, $start)) {
                return null;
            }
            $at = $start - 1;
            $opener = $tokens[$at] ?? null;
        }

        return null;
    }

    /**
     * Whether the level that opens at `$start` (a WHERE, an ON or a bracket) has
     * no OR in it. It reads a WHERE to the end of its level, since a word such as
     * LEFT may be a function there; an ON stops at the next JOIN or the WHERE.
     *
     * @param list<Token> $tokens
     */
    private static function onlyAnd(array $tokens, int $start): bool
    {
        $opens = $tokens[$start][1];
        $depth = $tokens[$start][2] + ($opens === '(' ? 1 : 0);
        $count = count($tokens);
        for ($i = $start + 1; $i < $count; $i++) {
            [$kind, $text, $here] = $tokens[$i];
            if ($here < $depth || ($here === $depth && $text === ';')) {
                break;
            }
            if ($here > $depth || $kind !== self::WORD) {
                continue;
            }
            if ($text === 'OR') {
                return false;
            }
            if (in_array($text, ['UNION', 'INTERSECT', 'EXCEPT'], true) || ($opens === 'ON' && in_array($text, ['JOIN', 'WHERE'], true))) {
                break;
            }
        }

        return true;
    }

    /**
     * The reference a column belongs to: by its alias, or the only table of its
     * scope. `$outer` also looks in the statements around a sub-select.
     *
     * @param array{bind: bool, alias: string, column: string} $operand
     * @param list<Ref> $refs
     */
    private static function resolve(array $operand, string $scope, array $refs, bool $outer): ?int
    {
        while (true) {
            $here = array_keys(array_filter($refs, static fn (array $r): bool => $r['scope'] === $scope));
            if ($operand['alias'] === '') {
                return count($here) === 1 ? $here[0] : null;
            }
            $named = array_values(array_filter($here, static fn (int $i): bool => $refs[$i]['alias'] === $operand['alias']));
            if ($named !== []) {
                return count($named) === 1 ? $named[0] : null;
            }
            $cut = strrpos($scope, '/');
            if (!$outer || $cut === false) {
                return null;
            }
            $scope = substr($scope, 0, $cut);
        }
    }

    /**
     * Whether a condition limits this table's rows. A WHERE always does, and the
     * ON of an inner join limits what is joined so far. The ON of a LEFT JOIN
     * limits only the table being joined: the other side keeps every row.
     *
     * @param list<Token> $tokens
     * @param Ref $ref
     */
    private static function applies(int $clause, array $tokens, array $ref): bool
    {
        if ($tokens[$clause][1] === 'WHERE') {
            return true;
        }
        for ($i = $clause - 1; $i >= 0; $i--) {
            if ($tokens[$i][1] === 'JOIN' && $tokens[$i][0] === self::WORD && $tokens[$i][2] === $tokens[$clause][2]) {
                return $i === $ref['at'] || (self::joinKind($tokens, $i) === 'INNER' && $ref['at'] < $i && $tokens[$ref['at']][2] === $tokens[$i][2]);
            }
        }

        return false;
    }

    // ---- what each table is scoped to ----

    /**
     * How far each reference reaches: its own workspace, one platform, or the
     * platform's own rows from a membership. A reference missing here is
     * unscoped.
     *
     * @param list<Ref> $refs
     * @param list<array{ref: int, column: string, to: array{int, string}|null}> $equalities
     * @return array<int, string>
     */
    private function reach(array $refs, array $equalities): array
    {
        /** @var array<int, string> $reach */
        $reach = [];
        do {
            $before = $reach;
            foreach ($equalities as ['ref' => $i, 'column' => $column, 'to' => $to]) {
                $found = $to === null
                    ? self::bound($refs[$i]['kind'], $column)
                    : (isset($reach[$to[0]]) ? self::joined($refs[$i]['kind'], $column, $refs[$to[0]]['kind'], $to[1], $reach[$to[0]]) : null);
                // The narrowest wins: a vendor's row on one platform is still one workspace's.
                if ($found !== null && ($reach[$i] ?? null) !== self::TENANT && ($found === self::TENANT || !isset($reach[$i]))) {
                    $reach[$i] = $found;
                }
            }
        } while ($reach !== $before);

        return $reach;
    }

    private static function bound(string $kind, string $column): ?string
    {
        return match (true) {
            $kind === TenantTableRegistry::PLATFORM_ROOT && $column === 'owner_tenant_id' => self::PLATFORM,
            $kind === TenantTableRegistry::PLATFORM_ROWS && $column === 'platform_id' => self::PLATFORM,
            $kind === TenantTableRegistry::VENDOR_ROWS && $column === 'platform_id' => self::PLATFORM,
            $kind === TenantTableRegistry::VENDOR_ROWS && $column === 'tenant_id' => self::TENANT,
            $kind === self::TENANT && $column === 'tenant_id' => self::TENANT,
            default => null,
        };
    }

    private static function joined(string $kind, string $column, string $toKind, string $toColumn, string $toReach): ?string
    {
        if ($column === 'tenant_id' && $toColumn === 'tenant_id') {
            return $toReach === self::TENANT && in_array($kind, [TenantTableRegistry::VENDOR_ROWS, self::TENANT], true) ? self::TENANT : null;
        }
        $fromPlatform = $toColumn === ($toKind === TenantTableRegistry::PLATFORM_ROOT ? 'id' : 'platform_id') && $toKind !== self::TENANT && $toKind !== '';
        $own = $column === ($kind === TenantTableRegistry::PLATFORM_ROOT ? 'id' : 'platform_id');
        if (!$fromPlatform || !$own) {
            return null;
        }
        if ($kind === TenantTableRegistry::VENDOR_ROWS) {
            return $toReach === self::PLATFORM ? self::PLATFORM : null;
        }
        if (in_array($kind, [TenantTableRegistry::PLATFORM_ROOT, TenantTableRegistry::PLATFORM_ROWS], true)) {
            return $toReach === self::PLATFORM ? self::PLATFORM : self::MEMBER;
        }

        return null;
    }

    /**
     * @param array<int, Ref> $refs
     * @return list<string>
     */
    private static function names(array $refs): array
    {
        return array_values(array_unique(array_map(static fn (array $r): string => $r['table'], $refs)));
    }
}
