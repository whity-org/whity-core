<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Text\SearchText;

/**
 * An index of letter groups over the words that stand on one table's records
 * (WHIT-2300, PostgreSQL's pg_trgm), so a word is found without reading every
 * record. It holds nothing apart from its table: a deleted record leaves it too.
 *
 * Where a database has no pg_trgm the index isn't there, and the same records
 * are found by reading them all.
 *
 * A changed list of columns needs a migration that builds the index again.
 */
final class SearchIndex
{
    /** Table => the columns indexed together. */
    public const COLUMNS = [
        'documents'         => ['title', 'template_name', 'number'],
        'contacts'          => ['name', 'contact_person', 'email', 'phone', 'mobile'],
        'crm_deals'         => ['title', 'number'],
        'crm_leads'         => ['name', 'company_name', 'interest', 'email', 'mobile'],
        'inv_items'         => ['names', 'name'],
        'acc_invoices'      => ['number', 'supplier_number'],
        'calendar_bookings' => ['customer_name', 'customer_email', 'customer_phone'],
    ];

    /** Table => the longer texts inside its records, with an index of their own (migration 535). */
    public const TEXTS = [
        'documents'      => ['CAST(%svariable_data AS TEXT)'],
        'contacts'       => ['%snotes'],
        'acc_invoices'   => ['%snotes'],
        'crm_activities' => ['%ssubject', '%sbody'],
        'messages'       => ['%sbody_text'],
    ];

    /** @var \WeakMap<PDO, list<string>>|null the indexes each connection's database has */
    private static ?\WeakMap $built = null;

    public static function name(string $table): string
    {
        return "{$table}_search_words_idx";
    }

    public static function textName(string $table): string
    {
        // Chat's own search made this one (migration 396).
        return $table === 'messages' ? 'messages_words_idx' : "{$table}_search_text_idx";
    }

    /** The texts, folded exactly as {@see self::textName()} holds them. */
    public static function foldedText(string $table, string $alias): string
    {
        return $table === 'messages' ? SearchText::sqlFold("{$alias}.body_text") : SearchText::postgresFold(self::text($table, $alias));
    }

    /** The texts inside a record, as they are written. */
    public static function text(string $table, string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : "{$alias}.";

        return implode(" || ' ' || ", array_map(static fn (string $column): string => 'COALESCE(' . sprintf($column, $prefix) . ", '')", self::TEXTS[$table]));
    }

    /** The folded words, exactly as the index holds them: PostgreSQL uses it for no other expression. */
    public static function words(string $table, string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : "{$alias}.";

        return SearchText::postgresFold(implode(" || ' ' || ", array_map(static fn (string $column): string => "COALESCE({$prefix}{$column}, '')", self::COLUMNS[$table])));
    }

    public static function isBuilt(PDO $db, string $table): bool
    {
        return isset(self::COLUMNS[$table]) && self::has($db, self::name($table));
    }

    /** Whether there is an index of the texts inside the table's records. */
    public static function hasText(PDO $db, string $table): bool
    {
        return isset(self::TEXTS[$table]) && self::has($db, self::textName($table));
    }

    private static function has(PDO $db, string $index): bool
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return false;
        }
        self::$built ??= new \WeakMap();
        if (!isset(self::$built[$db])) {
            $stmt = $db->query("SELECT c.relname FROM pg_class c JOIN pg_index i ON i.indexrelid = c.oid
                WHERE i.indisvalid AND (c.relname LIKE '%\\_search\\_words\\_idx' OR c.relname LIKE '%\\_search\\_text\\_idx' OR c.relname = 'messages_words_idx') AND pg_table_is_visible(c.oid)");
            self::$built[$db] = $stmt === false ? [] : array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }

        return in_array($index, self::$built[$db], true);
    }
}
