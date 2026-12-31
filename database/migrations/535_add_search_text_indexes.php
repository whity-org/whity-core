<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\Search\SearchIndex;
use Whity\Core\Text\SearchText;
use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * Indexes of the longer texts inside records, for search (WHIT-2300): what was
 * filled in on a document, and notes. The text isn't kept anywhere else.
 *
 * Migration 534 adds pg_trgm where it can. Without it, search works the same,
 * only slower: this never fails an update.
 *
 * Idempotent and reversible.
 */
final class AddSearchTextIndexes
{
    private const TABLES = ['documents', 'contacts', 'acc_invoices', 'crm_activities'];

    public static function up(Database $db): void
    {
        $pdo = $db->getPdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return;
        }
        $known = $pdo->query("SELECT 1 FROM pg_opclass o JOIN pg_am a ON a.oid = o.opcmethod WHERE o.opcname = 'gin_trgm_ops' AND a.amname = 'gin' AND pg_opclass_is_visible(o.oid)");
        if ($known === false || $known->fetchColumn() === false) {
            return;
        }
        foreach (self::TABLES as $table) {
            SafeIndex::create($db, SearchIndex::textName($table), $table, '(' . SearchText::postgresFold(SearchIndex::text($table)) . ') gin_trgm_ops', using: 'gin');
        }
    }

    public static function down(Database $db): void
    {
        foreach (self::TABLES as $table) {
            SafeIndex::drop($db, SearchIndex::textName($table));
        }
    }
}
