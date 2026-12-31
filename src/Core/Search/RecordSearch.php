<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Text\SearchText;

/**
 * Finds the records of one source that fit what was typed (WHIT-2300).
 *
 * One query reads only records the caller may see, keeps those that could fit
 * and hands the likeliest to {@see SearchScore}. A slip of one letter is part of
 * the pattern itself, so no extension is needed: PostgreSQL matches a regular
 * expression, SQLite a list of LIKEs.
 */
final class RecordSearch
{
    /** How many likely records are looked at closely. */
    private const LIKELY = 200;

    /** @return list<SearchMatch> best first */
    public static function find(PDO $db, SearchableRecords $records, SearchQuery $query, int $limit): array
    {
        if ($query->terms === []) {
            return [];
        }
        $postgres = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $params = $records->params;
        $columns = ["{$records->id} AS id", ($records->at ?? 'NULL') . ' AS at', ($records->states ?? "''") . ' AS states'];
        $texts = [];
        foreach ($records->fields as $name => $field) {
            $columns[] = "{$field[0]} AS {$name}";
            $texts[] = "COALESCE({$field[0]}, '')";
        }
        foreach ($records->also as $name => $sql) {
            $columns[] = "{$sql} AS {$name}";
        }
        $columns[] = self::fold(implode(" || ' ' || ", $texts), $postgres) . ' AS words_';

        $marks = $sum = [];
        foreach ($query->terms as $i => $term) {
            $exact = self::matches($i . 'a', self::written($term), $postgres, $params);
            $close = $term->forgives() ? self::matches($i . 'b', self::slips($term->word), $postgres, $params) : null;
            $fits = [];
            foreach ($term->states as $n => $state) {
                $fits[] = "states LIKE :s{$i}_{$n}";
                $params[":s{$i}_{$n}"] = "% {$state} %";
            }
            if ($term->time !== null && $records->at !== null) {
                $fits[] = "(at >= :t{$i}_from AND at < :t{$i}_to)";
                $params[":t{$i}_from"] = $term->time[0];
                $params[":t{$i}_to"] = $term->time[1];
            }
            $marks[] = 'CASE WHEN ' . implode(' OR ', [$exact, ...$fits]) . ' THEN 3'
                . ($close !== null ? " WHEN {$close} THEN 2" : '')
                . ' ELSE ' . (in_array($records->type, $term->types, true) ? 1 : 0) . " END AS m{$i}";
            $sum[] = "CASE WHEN m{$i} > 0 THEN 1 ELSE 0 END";
        }

        $order = implode(' + ', array_map(static fn (int $i): string => "m{$i}", array_keys($query->terms)));
        // Source-written SQL; its $where holds the tenant and the caller's own view. MATERIALIZED folds each text once.
        $sql = 'WITH records AS MATERIALIZED (SELECT ' . implode(', ', $columns) . " FROM {$records->from} WHERE {$records->where}),
                     marked AS MATERIALIZED (SELECT records.*, " . implode(', ', $marks) . ' FROM records)
                SELECT * FROM marked WHERE ' . implode(' + ', $sum) . ' >= ' . $query->enough() . "
                 ORDER BY {$order} DESC, at DESC, id DESC LIMIT :limit";

        $matches = [];
        foreach (CoreSearchSources::fetch($db, $sql, $params, self::LIKELY) as $row) {
            $fields = [];
            foreach ($records->fields as $name => $field) {
                $fields[$name] = [($field[2] ?? false) ? self::texts($row[$name]) : (string) ($row[$name] ?? ''), $field[1]];
            }
            $match = SearchScore::of($query, ($records->hit)($row), $fields, (string) $row['states'], isset($row['at']) ? substr((string) $row['at'], 0, 19) : null);
            if ($match !== null) {
                $matches[] = $match;
            }
        }

        return array_slice(SearchScore::best($matches), 0, $limit);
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

    private static function fold(string $text, bool $postgres): string
    {
        return $postgres ? SearchText::postgresFold($text) : SearchText::sqlFold($text);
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
     * SQL that is true when the folded text holds one of $written. Words hold letters and digits only, so nothing in them is a sign of the pattern.
     *
     * @param list<list<string>>        $written
     * @param array<string, int|string> $params
     */
    private static function matches(string $name, array $written, bool $postgres, array &$params): string
    {
        if ($postgres) {
            $params[":w{$name}"] = str_replace('_', '.', implode('|', array_map(static fn (array $parts): string => implode('[^[:alnum:]]*0*', $parts), $written)));

            return "words_ ~ :w{$name}";
        }
        $any = [];
        foreach ($written as $n => $parts) {
            $any[] = "words_ LIKE :w{$name}_{$n}";
            $params[":w{$name}_{$n}"] = '%' . implode('%', $parts) . '%';
        }

        return '(' . implode(' OR ', $any) . ')';
    }
}
