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
 * (and only them) there is a second way to be scoped. `platform_id` opens many
 * workspaces at once, so this doesn't look for what is wrong: it reads a small,
 * plain part of SQL and REFUSES EVERYTHING ELSE.
 *
 *  - One SELECT, UPDATE, DELETE or INSERT. No WITH, comments or DO UPDATE. Its
 *    FROM is a table, then JOIN or LEFT JOIN with an ON; no comma lists. Only
 *    the functions listed here, as some run a statement of their own.
 *  - EVERY table needs its own equality, as one of the conditions joined by AND
 *    in its own WHERE or ON. Nothing under an OR, a NOT or a CASE, or with a
 *    cast, counts, nor the ON of a LEFT JOIN for the table the join keeps.
 *  - The equality is exactly `platform_id = :value`, with a bound value, or with
 *    the column of a table already scoped (`p.id = v.platform_id`).
 *  - A statement scoped by platform may touch NO other tenant-owned table. That
 *    is how a vendor's books, contacts and chats stay out of an owner's reach
 *    even through `i.tenant_id = v.tenant_id`.
 *  - A vendor's own row never opens the platform: from `v.tenant_id = :tenant_id`
 *    a statement may go on to the platform's rules and plans, and never to
 *    other vendors' rows.
 *  - Nothing changes which workspace or platform a row belongs to.
 *
 * Write the plain form, or two statements.
 *
 * @internal
 *
 * @phpstan-type Item  array{k: string, t: string, in: list<array<string, mixed>>}
 * @phpstan-type Ref   array{table: string, alias: string, kind: string}
 * @phpstan-type Block array{refs: list<int>, outer: int|null}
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
    private const NAME = 'name'; // A quoted one, which is never a keyword.
    private const BIND = 'bind';
    private const GROUP = 'group';
    private const SYMBOL = 'symbol';

    /** Never in a statement on a platform's tables. */
    private const NEVER = [
        'WITH', 'MERGE', 'TABLE', 'ONLY', 'LATERAL', 'NATURAL', 'RIGHT', 'FULL', 'CROSS', 'USING', 'TABLESAMPLE', 'OPERATOR', 'WINDOW',
    ];

    /** The clauses of a SELECT, in the only order they come. */
    private const CLAUSES = ['FROM' => 1, 'WHERE' => 2, 'GROUP' => 3, 'HAVING' => 4, 'ORDER' => 5, 'LIMIT' => 6, 'OFFSET' => 7, 'FETCH' => 8, 'FOR' => 9];

    /** What may come before a bracket without calling anything. */
    private const BEFORE_BRACKET = [
        'SELECT', 'DISTINCT', 'FROM', 'JOIN', 'ON', 'WHERE', 'AND', 'OR', 'NOT', 'IN', 'EXISTS', 'ANY', 'ALL', 'IS', 'LIKE', 'ILIKE', 'BETWEEN',
        'CASE', 'WHEN', 'THEN', 'ELSE', 'AS', 'BY', 'HAVING', 'OVER', 'FILTER', 'LIMIT', 'OFFSET', 'VALUES', 'CONFLICT', 'RETURNING', 'SET',
        'UNION', 'INTERSECT', 'EXCEPT', 'CHAR', 'VARCHAR', 'NUMERIC', 'DECIMAL',
    ];

    /**
     * The functions a statement may call. Some others run a statement of their
     * own from a text (`query_to_xml`, `dblink`), which nothing here would see.
     */
    private const FUNCTIONS = [
        'COUNT', 'SUM', 'MIN', 'MAX', 'AVG', 'BOOL_AND', 'BOOL_OR', 'STRING_AGG', 'GROUP_CONCAT', 'ARRAY_AGG', 'JSON_AGG', 'JSONB_AGG',
        'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE',
        'COALESCE', 'NULLIF', 'GREATEST', 'LEAST', 'CAST', 'ABS', 'ROUND', 'FLOOR', 'CEIL', 'CEILING', 'MOD', 'SIGN',
        'LOWER', 'UPPER', 'LENGTH', 'TRIM', 'LTRIM', 'RTRIM', 'BTRIM', 'REPLACE', 'SUBSTR', 'SUBSTRING', 'LEFT', 'POSITION', 'STRPOS', 'INSTR',
        'CONCAT', 'CONCAT_WS', 'SPLIT_PART', 'LPAD', 'MD5', 'TO_CHAR',
        'NOW', 'DATE', 'TIME', 'DATETIME', 'STRFTIME', 'JULIANDAY', 'DATE_TRUNC', 'DATE_PART', 'EXTRACT', 'AGE', 'MAKE_INTERVAL', 'TO_TIMESTAMP', 'TO_DATE',
        'JSON_EXTRACT', 'JSON_OBJECT', 'JSON_BUILD_OBJECT', 'JSONB_BUILD_OBJECT', 'JSON_ARRAY_LENGTH', 'JSONB_ARRAY_LENGTH', 'JSONB_EXISTS', 'TO_JSONB',
    ];

    private const SETS = ['UNION', 'INTERSECT', 'EXCEPT'];

    private const FIXED_COLUMNS = ['tenant_id', 'platform_id', 'owner_tenant_id'];

    /** @var list<Ref> */
    private array $refs = [];

    /** @var list<Block> */
    private array $blocks = [];

    /** @var list<array{ref: int, column: string, to: array{int, string}|null}> */
    private array $equalities = [];

    /** The table an INSERT adds to. */
    private ?string $into = null;

    public function __construct(private readonly TenantTableRegistry $registry)
    {
    }

    /**
     * Whether a text is SQL, or a part of it, on a platform table.
     *
     * A name with an underscore in it is no ordinary word, so any text that has
     * one counts, down to the name alone: a fragment kept in a constant, or a
     * table name a `sprintf()` puts in, would otherwise never be looked at.
     * Only a definition (CREATE TABLE and the like) and the key of an array,
     * where registries list their tables, are left alone.
     */
    public function concerns(string $text, bool $isKey = false): bool
    {
        $tables = $this->named($text);
        if ($tables === []) {
            return false;
        }
        if (in_array(strtolower(trim($text)), $tables, true)) {
            return !$isKey && str_contains($text, '_');
        }
        if (preg_match('/^\s*(?:CREATE|ALTER|DROP|COMMENT)\b/i', $text) === 1) {
            return preg_match('/\b(?:SELECT|TRUNCATE|COPY|AS\s+TABLE|INSERT\s+INTO|DELETE\s+FROM|UPDATE\s+["\w.]+\s+(?:\w+\s+)?SET|EXECUTE\s+(?!FUNCTION|PROCEDURE))\b/i', $text) === 1;
        }
        foreach ($tables as $table) {
            if (str_contains($table, '_')) {
                return true;
            }
            // "From platforms you choose" is a sentence, so a plain word needs SQL around it.
            $t = '["`(\s]+(?:\w+"?\s*\.\s*"?)?' . preg_quote($table, '/') . '\b';
            if (preg_match('/\b(?:SELECT\b.*\bFROM|(?:INSERT|MERGE)\s+INTO|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|COPY)' . $t . '|\bUPDATE' . $t . '["\s]+(?:\w+\s+)*SET\b/is', $text) === 1
                || preg_match('/\b(?:FROM|JOIN|UPDATE|INTO|ONLY|USING|TABLE)' . $t . '|\b' . $table . '\b"?(?:\s+(?:AS\s+)?\w+)?\s+(?:JOIN|LEFT|INNER|WHERE|ON|SET)\b/', $text) === 1
                || preg_match('/\b(?:from|join)' . $t . '(?:\s+\w+)?\s+(?:on|where|join|left|inner)\b|\b' . $table . '\b\s+(?:as\s+)?\w+\s+(?:on|where|join|left|inner)\s+\w+\.\w+/', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The platform tables a text names.
     *
     * @return list<string>
     */
    public function named(string $text): array
    {
        $words = array_flip(preg_split('/[^a-z0-9_]+/', strtolower($text)) ?: []);

        return array_values(array_filter($this->registry->platformTables(), static fn (string $t): bool => isset($words[$t])));
    }

    /**
     * The tables this statement uses without being allowed to; [] when it is
     * fine. A statement outside what this class reads is refused for every
     * platform table it names.
     *
     * @return list<string>
     */
    public function unscoped(string $sql): array
    {
        $this->refs = $this->blocks = $this->equalities = [];
        $this->into = null;
        try {
            $items = self::items($sql);
            $this->statement($items);
            $this->accounted($items);
        } catch (\UnexpectedValueException) {
            return $this->named($sql);
        }

        $reach = $this->reach();
        // Naming the vendor as well doesn't help: an owner choosing a workspace
        // is still an owner, and its books are still its own.
        $wide = in_array(self::PLATFORM, $reach, true)
            || array_filter($this->equalities, fn (array $e): bool => $e['to'] === null && self::bound($this->refs[$e['ref']]['kind'], $e['column']) === self::PLATFORM) !== [];
        $refused = [];
        foreach ($this->refs as $i => $ref) {
            if ($ref['kind'] !== '' && (!isset($reach[$i]) || ($ref['kind'] === self::TENANT && $wide))) {
                $refused[$ref['table']] = true;
            }
        }
        if ($wide && $this->into !== null && $this->kindOf($this->into) === self::TENANT) {
            $refused[$this->into] = true;
        }

        return array_keys($refused);
    }

    private static function refuse(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('Not a form this reads');
    }

    // ---- words ----

    /**
     * The statement as words, names, bound values and symbols, with what is in
     * brackets as one item. Any character with no place here refuses it, which
     * covers comments, `;`, `$$`, E'' and operators of other kinds.
     *
     * @return list<Item>
     */
    private static function items(string $sql): array
    {
        $pattern = <<<'REGEX'
            ~(?!--|/\*)(?:(?<skip>\s++)
            |(?<text>'(?:[^']|'')*+')
            |(?<name>"[^"]++")(?!")
            |(?<cast>::\s*+[A-Za-z_][A-Za-z0-9_]*+)
            |(?<bind>:[A-Za-z_][A-Za-z0-9_]*+|\?(?![?|&]))
            |(?<word>[A-Za-z_][A-Za-z0-9_]*+)(?!['"$&])
            |(?<number>\d++(?:\.\d++)?)(?![A-Za-z_])
            |(?<symbol><>|!=|<=|>=|\|\||[-+*/%=<>,.()])
            )~xA
            REGEX;
        $at = 0;
        $length = strlen($sql);
        /** @var non-empty-list<list<Item>> $open */
        $open = [[]];
        while ($at < $length) {
            if (preg_match($pattern, $sql, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
                throw self::refuse();
            }
            $at += strlen((string) $m[0]);
            if (isset($m['skip'])) {
                continue;
            }
            $level = count($open) - 1;
            if (($m['symbol'] ?? '') === '(') {
                $open[] = [];
                continue;
            }
            if (($m['symbol'] ?? '') === ')') {
                if ($level === 0) {
                    throw self::refuse();
                }
                $inside = array_pop($open);
                self::calls($open[$level - 1], $level === 1);
                $open[$level - 1][] = ['k' => self::GROUP, 't' => '()', 'in' => $inside];
                continue;
            }
            $open[$level][] = match (true) {
                isset($m['word']) => ['k' => self::WORD, 't' => strtoupper($m['word']), 'in' => []],
                isset($m['name']) => ['k' => self::NAME, 't' => substr($m['name'], 1, -1), 'in' => []],
                isset($m['bind']) => ['k' => self::BIND, 't' => $m['bind'], 'in' => []],
                default => ['k' => self::SYMBOL, 't' => isset($m['text']) ? "''" : (string) $m[0], 'in' => []],
            };
            if (isset($m['word']) && in_array(strtoupper($m['word']), self::NEVER, true)) {
                throw self::refuse();
            }
        }
        if (count($open) !== 1) {
            throw self::refuse();
        }

        return $open[0];
    }

    /**
     * What stands before a bracket is a function from the list, or no call at
     * all: `INSERT INTO t (a, b)` is the one name that isn't.
     *
     * @param list<Item> $before
     */
    private static function calls(array $before, bool $outermost): void
    {
        $at = count($before) - 1;
        $name = self::identifier($before[$at] ?? ['k' => self::SYMBOL, 't' => '', 'in' => []]);
        if ($name === null || ($outermost && $at === 2 && self::is($before, 0, 'INSERT') && self::is($before, 1, 'INTO'))) {
            return;
        }
        if ($before[$at]['k'] === self::NAME || !in_array($before[$at]['t'], [...self::BEFORE_BRACKET, ...self::FUNCTIONS], true)) {
            throw self::refuse();
        }
    }

    /** @param array<int, Item> $items */
    private static function is(array $items, int $at, string ...$words): bool
    {
        return isset($items[$at]) && $items[$at]['k'] === self::WORD && in_array($items[$at]['t'], $words, true);
    }

    /** @param array<int, Item> $items */
    private static function symbol(array $items, int $at, string $symbol): bool
    {
        return isset($items[$at]) && $items[$at]['k'] === self::SYMBOL && $items[$at]['t'] === $symbol;
    }

    /** @param Item $item */
    private static function identifier(array $item): ?string
    {
        return match ($item['k']) {
            self::WORD => strtolower($item['t']),
            self::NAME => $item['t'],
            default => null,
        };
    }

    /**
     * @param Item $item
     * @return list<Item>
     */
    private static function in(array $item): array
    {
        /** @var list<Item> $in */
        $in = $item['in'];

        return $in;
    }

    // ---- statements ----

    /** @param list<Item> $items */
    private function statement(array $items): void
    {
        if (self::is($items, 0, 'SELECT')) {
            $this->query($items, null);

            return;
        }
        if (self::is($items, 0, 'INSERT') && self::is($items, 1, 'INTO')) {
            $this->insert($items);

            return;
        }
        $block = $this->block(null);
        if (self::is($items, 0, 'UPDATE')) {
            $next = $this->ref($items, 1, $block, ['SET']);
            [$set, $where, $returning] = self::split(array_slice($items, $next + 1), 'WHERE', 'RETURNING');
            self::setsNoOwner($set);
            $this->inside($set, $block);
        } elseif (self::is($items, 0, 'DELETE') && self::is($items, 1, 'FROM')) {
            $next = $this->ref($items, 2, $block, ['WHERE']);
            [$between, $where, $returning] = self::split(array_slice($items, $next), 'WHERE', 'RETURNING');
            if ($between !== []) {
                throw self::refuse();
            }
        } else {
            throw self::refuse();
        }
        $this->conditions($where, $block, $this->blocks[$block]['refs']);
        $this->inside($where, $block);
        $this->inside($returning, $block);
    }

    /**
     * A new row names its workspace and platform as values, so a platform table
     * takes VALUES only: a SELECT could add a row for every workspace there is.
     * What the statement reads is checked like any other read.
     *
     * @param list<Item> $items
     */
    private function insert(array $items): void
    {
        $this->into = isset($items[2]) ? strtolower(self::identifier($items[2]) ?? '') : '';
        if ($this->into === '' || ($items[3]['k'] ?? '') !== self::GROUP) {
            throw self::refuse();
        }
        $block = $this->block(null);
        [$rows, $conflict, $returning] = self::split(array_slice($items, 4), 'CONFLICT', 'RETURNING');
        if ($conflict !== []) {
            $on = array_pop($rows);
            $last = count($conflict) - 1;
            // DO UPDATE would change a row nothing here chose.
            if ($on === null || !self::is([$on], 0, 'ON') || !self::is($conflict, $last, 'NOTHING') || !self::is($conflict, $last - 1, 'DO')) {
                throw self::refuse();
            }
        }
        if (self::is($rows, 0, 'SELECT') && $this->registry->platformKind($this->into) === null) {
            $this->query($rows, null);
        } elseif (self::is($rows, 0, 'VALUES')) {
            $this->inside(array_slice($rows, 1), $block);
        } else {
            throw self::refuse();
        }
        $this->inside($conflict, $block);
        $this->inside($returning, $block);
    }

    /**
     * What comes before one word at this level, between it and another, and
     * after that.
     *
     * @param list<Item> $items
     * @return array{list<Item>, list<Item>, list<Item>}
     */
    private static function split(array $items, string $first, string $second): array
    {
        $parts = [[], [], []];
        $part = 0;
        foreach ($items as $item) {
            $now = self::is([$item], 0, $first) ? 1 : (self::is([$item], 0, $second) ? 2 : 0);
            if ($now === 0) {
                $parts[$part][] = $item;
            } elseif ($now <= $part) {
                throw self::refuse();
            } else {
                $part = $now;
            }
        }

        return $parts;
    }

    /**
     * `column = value, column = value`, and no column says whose the row is.
     *
     * @param list<Item> $set
     */
    private static function setsNoOwner(array $set): void
    {
        $starts = true;
        foreach ($set as $i => $item) {
            if ($starts && (!self::symbol($set, $i + 1, '=') || in_array(strtolower(self::identifier($item) ?? 'tenant_id'), self::FIXED_COLUMNS, true))) {
                throw self::refuse();
            }
            if (self::is($set, $i, 'FROM') && !self::is($set, $i - 1, 'DISTINCT')) {
                throw self::refuse(); // UPDATE ... FROM another table.
            }
            $starts = self::symbol($set, $i, ',');
        }
    }

    /**
     * A SELECT, or several joined by UNION and the like, each checked by itself.
     *
     * @param list<Item> $items
     */
    private function query(array $items, ?int $outer): void
    {
        $sides = [[]];
        foreach ($items as $i => $item) {
            if (self::is($items, $i, ...self::SETS)) {
                $sides[] = [];
            } elseif (!(self::is($items, $i, 'ALL', 'DISTINCT') && self::is($items, $i - 1, ...self::SETS))) {
                $sides[count($sides) - 1][] = $item;
            }
        }
        foreach ($sides as $side) {
            if (count($side) === 1 && $side[0]['k'] === self::GROUP) {
                $this->query(self::in($side[0]), $outer);
            } else {
                $this->select($side, $outer);
            }
        }
    }

    /** @param list<Item> $items */
    private function select(array $items, ?int $outer): void
    {
        if (!self::is($items, 0, 'SELECT')) {
            throw self::refuse();
        }
        $parts = ['FROM' => [], 'WHERE' => []];
        $clause = 'SELECT';
        foreach ($items as $i => $item) {
            if ($i === 0) {
                continue;
            }
            $word = $item['k'] === self::WORD ? $item['t'] : '';
            if (in_array($word, ['INTO', 'SET'], true)) {
                throw self::refuse();
            }
            if (isset(self::CLAUSES[$word]) && !($word === 'FROM' && self::is($items, $i - 1, 'DISTINCT'))) {
                // `AS where` names a column, and a clause out of its order is nothing this reads.
                if (self::is($items, $i - 1, 'AS') || self::symbol($items, $i - 1, '.') || (self::CLAUSES[$clause] ?? 0) >= self::CLAUSES[$word]) {
                    throw self::refuse();
                }
                $clause = $word;
                continue;
            }
            $parts[$clause][] = $item;
        }
        $block = $this->block($outer);
        $this->from($parts['FROM'], $block);
        $this->conditions($parts['WHERE'], $block, $this->blocks[$block]['refs']);
        unset($parts['FROM']);
        foreach ($parts as $part) {
            $this->inside($part, $block);
        }
    }

    /** @param list<Item> $items */
    private function from(array $items, int $block): void
    {
        if ($items === []) {
            return;
        }
        $at = $this->ref($items, 0, $block, ['JOIN', 'INNER', 'LEFT']);
        while (isset($items[$at])) {
            $left = self::is($items, $at, 'LEFT');
            $at += $left || self::is($items, $at, 'INNER') ? 1 : 0;
            $at += $left && self::is($items, $at, 'OUTER') ? 1 : 0;
            if (!self::is($items, $at, 'JOIN')) {
                throw self::refuse();
            }
            $at = $this->ref($items, $at + 1, $block, ['ON']) + 1;
            $on = [];
            for (; isset($items[$at]); $at++) {
                if (self::is($items, $at, 'JOIN', 'INNER') || (self::is($items, $at, 'LEFT') && self::is($items, $at + 1, 'JOIN', 'OUTER'))) {
                    break;
                }
                if (self::is($items, $at, 'ON') || self::symbol($items, $at, ',')) {
                    throw self::refuse();
                }
                $on[] = $items[$at];
            }
            // The ON of an inner join limits all that is joined so far; the ON of
            // a LEFT JOIN limits only what it joins, the other side keeps every row.
            $refs = $this->blocks[$block]['refs'];
            $this->conditions($on, $block, $left ? array_slice($refs, -1) : $refs);
            $this->inside($on, $block);
        }
    }

    /**
     * Read `table [AS] alias` or `(SELECT ...) alias`, up to one of `$then` or
     * the end.
     *
     * @param list<Item>   $items
     * @param list<string> $then what may follow
     * @return int the item after it
     */
    private function ref(array $items, int $at, int $block, array $then): int
    {
        $item = $items[$at] ?? throw self::refuse();
        $table = '';
        if ($item['k'] === self::GROUP) {
            $this->query(self::in($item), null);
        } else {
            $table = strtolower(self::identifier($item) ?? throw self::refuse());
        }
        $at++;
        $as = self::is($items, $at, 'AS');
        $at += $as ? 1 : 0;
        $alias = $table;
        if (isset($items[$at]) && ($as || !self::is($items, $at, ...$then))) {
            $alias = self::identifier($items[$at]) ?? throw self::refuse();
            $at++;
        }
        if (isset($items[$at]) ? !self::is($items, $at, ...$then) : $then === ['ON'] || $then === ['SET']) {
            throw self::refuse();
        }
        foreach ($this->blocks[$block]['refs'] as $other) {
            if ($this->refs[$other]['alias'] === $alias) {
                throw self::refuse();
            }
        }
        $this->refs[] = ['table' => $table, 'alias' => $alias, 'kind' => $table === '' ? '' : $this->kindOf($table)];
        $this->blocks[$block]['refs'][] = count($this->refs) - 1;

        return $at;
    }

    private function block(?int $outer): int
    {
        $this->blocks[] = ['refs' => [], 'outer' => $outer];

        return count($this->blocks) - 1;
    }

    private function kindOf(string $table): string
    {
        $platform = $this->registry->platformKind($table);
        if ($platform !== null) {
            return $platform;
        }

        return $this->registry->isTenantOwned($table) && !$this->registry->isGlobal($table) ? self::TENANT : '';
    }

    /**
     * The sub-selects somewhere in an expression.
     *
     * @param list<Item> $items
     */
    private function inside(array $items, int $block): void
    {
        foreach ($items as $i => $item) {
            if (self::is($items, $i, 'SELECT', 'JOIN', 'INSERT', 'DELETE', 'VALUES', ...self::SETS)) {
                throw self::refuse();
            }
            if ($item['k'] !== self::GROUP) {
                continue;
            }
            $in = self::in($item);
            $sides = array_filter($in, static fn (array $one): bool => self::is([$one], 0, ...self::SETS));
            if (self::is($in, 0, 'SELECT') || $sides !== []) {
                $this->query($in, $block);
            } else {
                $this->inside($in, $block);
            }
        }
    }

    /**
     * Nothing named a platform table where this class did not look.
     *
     * @param list<Item> $items
     */
    private function accounted(array $items): void
    {
        $left = [];
        $todo = [$items];
        while ($todo !== []) {
            $level = array_pop($todo);
            foreach ($level as $i => $item) {
                if ($item['k'] === self::GROUP) {
                    $todo[] = self::in($item);
                    continue;
                }
                $name = strtolower(self::identifier($item) ?? '');
                if ($this->registry->platformKind($name) !== null && !self::symbol($level, $i + 1, '.')) {
                    $left[$name] = ($left[$name] ?? 0) + 1;
                }
            }
        }
        foreach ([...array_column($this->refs, 'table'), $this->into ?? ''] as $table) {
            if (isset($left[$table])) {
                $left[$table]--;
            }
        }
        if (array_filter($left) !== []) {
            throw self::refuse();
        }
    }

    // ---- conditions ----

    /**
     * Note the equalities that hold for every row these conditions keep.
     *
     * @param list<Item> $items
     * @param list<int>  $limits the references they limit
     */
    private function conditions(array $items, int $block, array $limits): void
    {
        foreach (self::conjuncts($items) as $one) {
            if (count($one) === 1 && $one[0]['k'] === self::GROUP) {
                $this->conditions(self::in($one[0]), $block, $limits);
                continue;
            }
            $equals = array_keys(array_filter($one, static fn (array $item): bool => $item['k'] === self::SYMBOL && $item['t'] === '='));
            if (count($equals) !== 1) {
                continue;
            }
            $left = self::operand(array_slice($one, 0, $equals[0]));
            $right = self::operand(array_slice($one, $equals[0] + 1));
            if ($left === null || $right === null) {
                continue;
            }
            foreach ([[$left, $right], [$right, $left]] as [$mine, $other]) {
                $ref = $mine['bind'] ? null : $this->resolve($mine, $block, false);
                if ($ref === null || !in_array($ref, $limits, true)) {
                    continue;
                }
                if ($other['bind']) {
                    $this->equalities[] = ['ref' => $ref, 'column' => $mine['column'], 'to' => null];
                    continue;
                }
                $to = $this->resolve($other, $block, true);
                if ($to !== null && $to !== $ref) {
                    $this->equalities[] = ['ref' => $ref, 'column' => $mine['column'], 'to' => [$to, $other['column']]];
                }
            }
        }
    }

    /**
     * The conditions joined by AND at this level. None when there is an OR, a
     * CASE (its WHENs have ANDs of their own) or a comma beside them.
     *
     * @param list<Item> $items
     * @return list<list<Item>>
     */
    private static function conjuncts(array $items): array
    {
        $out = [[]];
        $between = false;
        foreach ($items as $i => $item) {
            if (self::is($items, $i, 'OR', 'CASE', 'SELECT') || self::symbol($items, $i, ',')) {
                return [];
            }
            if (self::is($items, $i, 'BETWEEN')) {
                $between = true;
            } elseif (self::is($items, $i, 'AND')) {
                if (!$between) {
                    $out[] = [];
                    continue;
                }
                $between = false;
            }
            $out[count($out) - 1][] = $item;
        }

        return $out;
    }

    /**
     * Exactly a bound value, a column or `alias.column`.
     *
     * @param list<Item> $items
     * @return array{bind: bool, alias: string, column: string}|null
     */
    private static function operand(array $items): ?array
    {
        if (count($items) === 1 && $items[0]['k'] === self::BIND) {
            return ['bind' => true, 'alias' => '', 'column' => ''];
        }
        if (count($items) !== 1 && (count($items) !== 3 || !self::symbol($items, 1, '.'))) {
            return null;
        }
        $alias = count($items) === 3 ? self::identifier($items[0]) : '';
        $column = self::identifier($items[count($items) - 1]);

        return $alias === null || $column === null ? null : ['bind' => false, 'alias' => $alias, 'column' => $column];
    }

    /**
     * The reference a column belongs to: by its alias, or the only table of its
     * statement. `$outer` also looks in the statements around a sub-select.
     *
     * @param array{bind: bool, alias: string, column: string} $operand
     */
    private function resolve(array $operand, int $block, bool $outer): ?int
    {
        if ($operand['alias'] === '') {
            $refs = $this->blocks[$block]['refs'];

            return count($refs) === 1 ? $refs[0] : null;
        }
        for ($in = $block; $in !== null; $in = $outer ? $this->blocks[$in]['outer'] : null) {
            foreach ($this->blocks[$in]['refs'] as $i) {
                if ($this->refs[$i]['alias'] === $operand['alias']) {
                    return $i;
                }
            }
        }

        return null;
    }

    // ---- what each table is scoped to ----

    /**
     * How far each reference reaches: its own workspace, one platform, or the
     * platform's own rows from a membership. A reference missing here is
     * unscoped.
     *
     * @return array<int, string>
     */
    private function reach(): array
    {
        /** @var array<int, string> $reach */
        $reach = [];
        do {
            $before = $reach;
            foreach ($this->equalities as ['ref' => $i, 'column' => $column, 'to' => $to]) {
                $found = $to === null
                    ? self::bound($this->refs[$i]['kind'], $column)
                    : (isset($reach[$to[0]]) ? self::joined($this->refs[$i]['kind'], $column, $this->refs[$to[0]]['kind'], $to[1], $reach[$to[0]]) : null);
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
}
