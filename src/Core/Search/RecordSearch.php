<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Text\SearchText;

/**
 * Finds the records of one source that fit what was typed (WHIT-2300).
 *
 * The database picks the likeliest among those the caller may see, and
 * {@see SearchScore} judges them. {@see find()} wants every word; {@see nearly()}
 * forgives a slip in the words found nowhere, and then a word left out. A {@see SearchIndex} makes it quick, but nothing depends on one.
 */
final class RecordSearch
{
    /** How many likely records are looked at closely. */
    private const LIKELY = 100;

    /** Alone, a word that stands in more texts than this tells little. */
    private const TEXTS = 300;

    /** More sets of words than this take longer to plan than to count. */
    private const SETS = 10;

    /** @var \WeakMap<SearchQuery, array<string, list<int>>>|null linked records found for a query, by what was looked for */
    private static ?\WeakMap $linked = null;

    /**
     * @param bool $inside whether the longer texts count too, which is slower
     * @return list<SearchMatch> the records with every word, best first
     */
    public static function find(PDO $db, SearchableRecords $records, SearchQuery $query, int $limit, bool $inside = false): array
    {
        if ($query->terms === [] || ($inside && !self::hasTexts($records))) {
            return [];
        }
        $params = $records->params;
        $needs = [];
        $more = false;
        foreach (self::telling($records, $query) as $i => $term) {
            $alone = self::met($db, $records, $query, $i, $term, false, $params);
            $texts = $inside ? self::inside($db, $records, $i, $term, $params) : [];
            $more = $more || $texts !== [];
            $needs[$i] = self::either([$alone, ...$texts]);
            if ($needs[$i] === 'FALSE') {
                return [];
            }
        }
        if ($inside && !$more) {
            return []; // Nothing to look for in the texts: it would find the same again.
        }
        // Source-written SQL; its $where holds the tenant and the caller's own view.
        $newest = CoreSearchSources::fetch(
            $db,
            'SELECT ' . self::idAndTime($records) . " FROM {$records->from} WHERE " . implode(' AND ', ["({$records->where})", ...$needs]) . '
              ORDER BY ' . ($inside ? '' : 'CASE WHEN LOWER(' . (array_values($records->fields)[0][0] ?? "''") . ') = :typed_ THEN 0 ELSE 1 END, ') . 'at DESC, id DESC LIMIT :limit',
            $params + ($inside ? [] : [':typed_' => $query->folded]),
            self::LIKELY
        );

        return array_slice(SearchScore::best(self::judge($db, $records, $query, array_column($newest, 'id'), $inside)), 0, $limit);
    }

    /** @return array<int, SearchTerm> without those that name the kind of record: every record of it meets them */
    private static function telling(SearchableRecords $records, SearchQuery $query): array
    {
        return array_filter($query->terms, static fn (SearchTerm $term): bool => !in_array($records->type, $term->types, true));
    }

    /**
     * No record has every word. Each is looked up alone, with a slip if it is nowhere, and the records with the most of them are judged.
     *
     * @param int $least fewer words than this aren't worth looking for
     * @return list<SearchMatch> best first
     */
    public static function nearly(PDO $db, SearchableRecords $records, SearchQuery $query, int $limit, int $least = 1): array
    {
        $terms = self::telling($records, $query);
        // With descriptions alone, all of them count.
        if (array_filter($terms, static fn (SearchTerm $term): bool => !$term->describes()) === []) {
            return [];
        }
        // The kind of record is one of the words that every record of it has.
        $kinds = count($query->terms) - count($terms);
        $least = max(1, $query->enough() - $kinds, $least - $kinds);
        $params = $records->params;
        $needs = [];
        $left = count($terms);
        foreach ($terms as $i => $term) {
            if (count($needs) + $left-- < $least) {
                return [];
            }
            // A record with all of one word was looked for already.
            $need = count($terms) === 1 ? 'FALSE' : self::met($db, $records, $query, $i, $term, false, $params);
            if (!self::any($db, $records, $need, $params)) {
                // The longer texts only for a word that stands in no name, and a slip only for one that stands nowhere.
                $need = self::readable($db, $records, $i, $term, $params);
                if ($need === 'FALSE' && $term->forgives()) {
                    $slip = self::met($db, $records, $query, $i, $term, true, $params);
                    $need = self::any($db, $records, $slip, $params) ? $slip : 'FALSE';
                }
            }
            if ($need !== 'FALSE') {
                $needs[] = $need;
            }
        }
        for ($some = count($needs); $some >= $least; $some--) {
            $newest = self::having($db, $records, self::atLeast($some, $needs), $params, self::LIKELY, ' ORDER BY at DESC, id DESC');
            $found = SearchScore::best(self::judge($db, $records, $query, array_column($newest, 'id')));
            if ($found !== []) {
                return array_slice($found, 0, $limit);
            }
        }

        return [];
    }

    /**
     * SQL that is true for a record that meets so many of the conditions.
     *
     * @param list<string> $needs
     */
    private static function atLeast(int $some, array $needs): string
    {
        $sets = [[]];
        foreach ($needs as $need) {
            foreach ($sets as $set) {
                if (count($set) < $some) {
                    $sets[] = [...$set, $need];
                }
            }
        }
        $sets = array_filter($sets, static fn (array $set): bool => count($set) === $some);
        if (count($sets) <= self::SETS) {
            // Each set on its own: the indexes leave only the few records with all of it.
            return '((' . implode(') OR (', array_map(static fn (array $set): string => implode(' AND ', $set), $sets)) . '))';
        }

        // Too many sets. A record that lacks all of these can't meet enough of the others.
        return '((' . implode(' OR ', array_slice($needs, 0, count($needs) - $some + 1)) . ') AND '
            . implode(' + ', array_map(static fn (string $need): string => "CASE WHEN {$need} THEN 1 ELSE 0 END", $needs)) . " >= {$some})";
    }

    /**
     * SQL that is true for a record whose longer texts have the term, where the caller can read them; FALSE when there is none.
     *
     * @param array<string, int|string> $params
     */
    private static function readable(PDO $db, SearchableRecords $records, int $i, SearchTerm $term, array &$params): string
    {
        $need = self::either(self::inside($db, $records, $i, $term, $params));
        if (!self::guesses($records)) {
            return self::any($db, $records, $need, $params) ? $need : 'FALSE';
        }
        $ids = $need === 'FALSE' ? [] : array_column(self::having($db, $records, $need, $params, self::TEXTS), 'id');
        $sure = array_map(static fn (SearchMatch $match): int => (int) $match->hit->id, self::judge($db, $records, SearchQuery::only($term), $ids));

        return $sure === [] ? 'FALSE' : "{$records->id} IN (" . implode(', ', $sure) . ')';
    }

    /** @param array<string, int|string> $params */
    private static function any(PDO $db, SearchableRecords $records, string $need, array $params): bool
    {
        return $need !== 'FALSE' && self::having($db, $records, $need, $params, 1) !== [];
    }

    /**
     * The records the caller may see that meet one condition.
     *
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private static function having(PDO $db, SearchableRecords $records, string $need, array $params, int $limit, string $order = ''): array
    {
        // PostgreSQL refuses a value that the statement doesn't name.
        preg_match_all('/:[a-z]\w*/', "{$records->where} {$need}", $names);

        // Apart from the limit: told of it, PostgreSQL expects to come across a record soon and reads them all when there is none.
        return CoreSearchSources::fetch($db, 'WITH met AS MATERIALIZED (SELECT ' . self::idAndTime($records) . " FROM {$records->from} WHERE ({$records->where}) AND {$need})
            SELECT id, at FROM met{$order} LIMIT :limit", array_intersect_key($params, array_flip($names[0])), $limit);
    }

    private static function idAndTime(SearchableRecords $records): string
    {
        return "{$records->id} AS id, " . ($records->at ?? 'NULL') . ' AS at';
    }

    /**
     * @param list<mixed> $ids
     * @return list<SearchMatch> those that fit, by what the caller can read of them
     */
    private static function judge(PDO $db, SearchableRecords $records, SearchQuery $query, array $ids, bool $whole = false): array
    {
        $matches = [];
        foreach (self::read($db, $records, $ids) as $row) {
            $fields = [];
            foreach ($records->fields as $name => $field) {
                $read = $field[2] ?? false;
                $fields[$name] = [match (true) {
                    $read instanceof \Closure => $read($row[$name], $row),
                    $read                     => self::texts($row[$name]),
                    default                   => (string) ($row[$name] ?? ''),
                }, $field[1]];
            }
            $states = array_values(array_filter(array_keys($records->states), static fn (string $state): bool => (int) $row["is_{$state}"] === 1));
            $match = SearchScore::of($query, ($records->hit)($row), $fields, $states, isset($row['at']) ? substr((string) $row['at'], 0, 19) : null, $whole);
            if ($match !== null) {
                $matches[] = $match;
            }
        }

        return $matches;
    }

    /**
     * SQL that is true for a record that has the term: in its words, in a linked record's, or by its state or time.
     *
     * @param array<string, int|string> $params
     */
    private static function met(PDO $db, SearchableRecords $records, SearchQuery $query, int $i, SearchTerm $term, bool $slips, array &$params): string
    {
        $any = [];
        if (!$slips) {
            foreach (array_intersect_key($records->states, array_flip($term->states)) as $state) {
                $any[] = "({$state})";
            }
            if ($term->time !== null && $records->at !== null) {
                $any[] = "({$records->at} >= :t{$i}_from AND {$records->at} < :t{$i}_to)";
                $params[":t{$i}_from"] = $term->time[0];
                $params[":t{$i}_to"] = $term->time[1];
            }
        }
        $own = array_filter(array_diff_key($records->fields, $records->links, $records->amounts, $records->notes), static fn (array $field): bool => $field[1] > SearchableRecords::INSIDE);
        // The index can't help with a state or a time, and folding every record without it is slow.
        $table = $any === [] && $records->table !== null && SearchIndex::isBuilt($db, $records->table[0]) ? $records->table : null;
        if ($own !== []) {
            $text = implode(" || ' ' || ", array_map(static fn (array $field): string => "COALESCE({$field[0]}, '')", array_values($own)));
            $any[] = self::holds($db, $text, $table === null ? null : SearchIndex::words(...$table), $term, $slips, ":w{$i}" . ($slips ? 'b' : 'a'), $params);
        }
        foreach ($records->links as $link) {
            $ids = self::linked($db, $link, (int) $records->params[':tenant_id'], $query, $i, $term, $slips);
            if ($ids !== []) {
                $postgres = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
                $in = $postgres ? "= ANY(CAST(:l{$i}_{$link->table}" . ($slips ? 'b' : 'a') . ' AS INTEGER[]))' : 'IN (' . implode(', ', $ids) . ')';
                foreach ($link->from as $column) {
                    $any[] = "{$column} {$in}";
                }
                if ($postgres) {
                    // Thousands of customers, named once however often they are asked for.
                    $params[":l{$i}_{$link->table}" . ($slips ? 'b' : 'a')] = '{' . implode(',', $ids) . '}';
                }
            }
        }

        // Compared as a number: 522 in any currency, with or without its cents.
        if (!$slips && preg_match('/^[1-9]\d{0,11}$/', $term->word) === 1) {
            foreach ($records->amounts as $minor) {
                $any[] = "{$minor} BETWEEN {$term->word}00 AND {$term->word}99";
                $any[] = "{$minor} BETWEEN {$term->word}000 AND {$term->word}999";
                $any[] = "{$minor} = {$term->word}";
            }
        }

        return self::either($any);
    }

    /** @param list<string> $conditions */
    private static function either(array $conditions): string
    {
        $conditions = array_values(array_filter($conditions, static fn (string $sql): bool => $sql !== 'FALSE'));

        return $conditions === [] ? 'FALSE' : '(' . implode(' OR ', $conditions) . ')';
    }

    /** Whether a match in the database may be in a text the caller can't read. */
    private static function guesses(SearchableRecords $records): bool
    {
        return array_filter($records->fields, static fn (array $field): bool => ($field[2] ?? null) instanceof \Closure) !== [];
    }

    private static function hasTexts(SearchableRecords $records): bool
    {
        return $records->notes !== [] || array_filter($records->fields, static fn (array $field): bool => $field[1] <= SearchableRecords::INSIDE) !== [];
    }

    /**
     * The term in the longer texts. Only words that an index of letter groups can find: "a" or "5" stands in every text.
     *
     * @param array<string, int|string> $params
     * @return list<string>
     */
    private static function inside(PDO $db, SearchableRecords $records, int $i, SearchTerm $term, array &$params): array
    {
        // A state, a time or a kind describes the record; it isn't a word to look for in its text.
        $written = $term->describes() ? [] : array_values(array_filter(self::written($term), static fn (array $parts): bool => self::hasLetterGroups([$parts])));
        if ($written === []) {
            return [];
        }
        $any = [];
        $texts = array_filter(array_diff_key($records->fields, $records->notes), static fn (array $field): bool => $field[1] <= SearchableRecords::INSIDE);
        if ($texts !== []) {
            $index = $records->table !== null && SearchIndex::hasText($db, $records->table[0]) ? SearchText::postgresFold(SearchIndex::text(...$records->table)) : null;
            $text = implode(" || ' ' || ", array_map(static fn (array $field): string => "COALESCE({$field[0]}, '')", array_values($texts)));
            $any[] = self::holds($db, $text, $index, $term, false, ":n{$i}", $params, $written);
        }
        foreach (array_values($records->notes) as $n => $notes) {
            $index = SearchIndex::hasText($db, $notes->table) ? SearchText::postgresFold(SearchIndex::text($notes->table, 'n')) : null;
            $having = "SELECT n.{$notes->key} FROM {$notes->table} n WHERE n.tenant_id = :tenant_id AND {$notes->where} AND "
                . self::holds($db, SearchIndex::text($notes->table, 'n'), $index, $term, false, ":m{$i}_{$n}", $params, $written);
            // As an array, PostgreSQL reads the notes once and can still use the indexes of the records; with IN it reads every record.
            $any[] = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? "{$records->id} = ANY(ARRAY({$having}))" : "{$records->id} IN ({$having})";
        }

        return $any;
    }

    /** @return list<int> the linked records that have the term */
    private static function linked(PDO $db, SearchLink $link, int $tenantId, SearchQuery $query, int $i, SearchTerm $term, bool $slips): array
    {
        self::$linked ??= new \WeakMap();
        $key = implode(' ', [$link->table, $link->column, $link->key, $tenantId, $i, (int) $slips]);
        if (!isset(self::$linked[$query][$key])) {
            $params = [':tenant_id' => $tenantId];
            $where = '';
            if (SearchIndex::isBuilt($db, $link->table)) {
                // The index covers more than this column, so the column itself is looked at too.
                $where = self::holds($db, "COALESCE({$link->column}, '')", SearchIndex::words($link->table), $term, $slips, ':i', $params) . ' AND ';
            }
            $where .= self::holds($db, "COALESCE({$link->column}, '')", null, $term, $slips, ':w', $params);
            $stmt = $db->prepare("SELECT DISTINCT {$link->key} FROM {$link->table} WHERE tenant_id = :tenant_id AND {$where}");
            $stmt->execute($params);
            $known = self::$linked[$query] ?? [];
            $known[$key] = array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
            self::$linked[$query] = $known;
        }

        return self::$linked[$query][$key];
    }

    /**
     * SQL that is true when the text holds the term.
     *
     * @param string|null               $indexed the folded words of an index over the same text, when there is one
     * @param array<string, int|string> $params
     * @param list<list<string>>|null   $written the ways to write it that count here, or null for all
     */
    private static function holds(PDO $db, string $text, ?string $indexed, SearchTerm $term, bool $slips, string $name, array &$params, ?array $written = null): string
    {
        $written ??= $slips ? self::slips($term->word) : self::written($term);
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            $folded = SearchText::sqlFold($text);
            $any = [];
            foreach ($written as $n => $parts) {
                $any[] = "{$folded} LIKE {$name}_{$n}";
                $params["{$name}_{$n}"] = '%' . implode('%', $parts) . '%';
            }

            return '(' . implode(' OR ', $any) . ')';
        }

        // One slip leaves half of the word whole, which is much quicker to look for.
        $first = $slips ? self::halves($term->word) : $written;
        $byIndex = $indexed !== null && self::hasLetterGroups($first);
        $sql = [];
        foreach ($slips ? [$first, $written] : [$written] as $n => $these) {
            // Only what the index looks for needs the folded words; the few it leaves are quicker to read as they are.
            $folded = $byIndex && $n === 0;
            $sql[] = ($folded ? $indexed . ' ~ ' : "({$text}) ~* ") . "{$name}_{$n}";
            $params["{$name}_{$n}"] = implode('|', array_map(static fn (array $parts): string => implode('[^[:alnum:]]*0*', array_map(
                static fn (string $part): string => $folded ? $part : SearchText::unfold($part),
                $parts
            )), $these));
        }

        return '(' . implode(' AND ', $sql) . ')';
    }

    /**
     * The index knows groups of three letters; with less to go by it would hand back every record.
     *
     * @param list<list<string>> $written
     */
    private static function hasLetterGroups(array $written): bool
    {
        foreach ($written as $parts) {
            if (array_filter($parts, static fn (string $part): bool => mb_strlen($part) >= 3) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * What stands on the picked records. The same `where` again: this query too reads only what the caller may see.
     *
     * @param list<mixed> $ids
     * @return list<array<string, mixed>>
     */
    private static function read(PDO $db, SearchableRecords $records, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $columns = ["{$records->id} AS id", ($records->at ?? 'NULL') . ' AS at'];
        foreach ($records->states as $state => $sql) {
            $columns[] = "CASE WHEN {$sql} THEN 1 ELSE 0 END AS is_{$state}";
        }
        foreach ([...array_map(static fn (array $field): string => $field[0], $records->fields), ...$records->also] as $name => $sql) {
            $columns[] = "{$sql} AS {$name}";
        }
        $params = $records->params;
        $in = [];
        foreach ($ids as $n => $id) {
            $in[] = ":id_{$n}";
            $params[":id_{$n}"] = is_int($id) || ctype_digit((string) $id) ? (int) $id : (string) $id;
        }

        return CoreSearchSources::fetch($db, 'SELECT ' . implode(', ', $columns) . " FROM {$records->from}
            WHERE ({$records->where}) AND {$records->id} IN (" . implode(', ', $in) . ') LIMIT :limit', $params, count($ids));
    }

    /** The texts in a JSON object, without its keys. */
    private static function texts(mixed $json): string
    {
        $texts = [];
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (is_array($decoded)) {
            array_walk_recursive($decoded, static function (mixed $text) use (&$texts): void {
                $texts[] = is_scalar($text) ? (string) $text : '';
            });
        }

        return implode(' ', $texts);
    }

    /**
     * How the term may stand in a text: each a list of parts, with nothing but signs and spaces between them.
     *
     * @return list<list<string>>
     */
    private static function written(SearchTerm $term): array
    {
        $written = [];
        foreach (array_unique([$term->word, SearchText::stem($term->word), ...$term->same]) as $word) {
            $written[] = match (true) {
                $term->number                                => mb_str_split(str_replace(' ', '', $word)),
                ctype_digit($word) && strlen($word) >= 6     => str_split($word),
                default                                      => preg_split('/ |(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', $word) ?: [$word],
            };
        }

        return $written;
    }

    /**
     * The word with one slip: a letter too many, one missing, another one, or two swapped. `_` is any letter.
     *
     * @return list<list<string>>
     */
    private static function slips(string $typed): array
    {
        $letters = mb_str_split(SearchText::stem($typed));
        $count = count($letters);
        $slips = [];
        for ($i = 0; $i < $count; $i++) {
            $before = implode('', array_slice($letters, 0, $i));
            $after = implode('', array_slice($letters, $i + 1));
            if ($count > 4) {
                $slips[] = $before . $after;
            }
            if ($i > 0) {
                $slips[] = "{$before}_{$letters[$i]}{$after}";
            }
            $slips[] = "{$before}_{$after}";
            if ($i + 1 < $count) {
                $slips[] = $before . $letters[$i + 1] . $letters[$i] . implode('', array_slice($letters, $i + 2));
            }
        }

        return array_map(static fn (string $slip): array => [$slip], array_values(array_unique($slips)));
    }

    /**
     * What a word with one slip still holds: one of its halves, or the first with the two letters in the middle swapped.
     *
     * @return list<list<string>>
     */
    private static function halves(string $typed): array
    {
        $letters = mb_str_split(SearchText::stem($typed));
        $middle = intdiv(count($letters), 2);

        return [[implode('', array_slice($letters, 0, $middle))], [implode('', array_slice($letters, $middle))], [implode('', array_slice($letters, 0, $middle - 1)) . $letters[$middle] . $letters[$middle - 1]]];
    }
}
