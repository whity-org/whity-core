<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\Search\SearchIndex;
use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * Indexes of the words on records, so search finds one among hundreds of
 * thousands at once (WHIT-2300).
 *
 * They need pg_trgm, which comes with PostgreSQL. Where it isn't there and this
 * database user may not add it, search works the same without them, only
 * slower: this never fails an update.
 *
 * Idempotent and reversible.
 */
final class AddSearchWordsIndexes
{
    private const TABLES = ['documents', 'contacts', 'crm_deals', 'crm_leads', 'inv_items', 'acc_invoices', 'calendar_bookings'];

    public static function up(Database $db): void
    {
        $pdo = $db->getPdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return;
        }
        $db->exec("
            DO \$do\$
            BEGIN
                CREATE EXTENSION IF NOT EXISTS pg_trgm;
            EXCEPTION WHEN insufficient_privilege OR undefined_file OR feature_not_supported THEN
                RAISE NOTICE 'pg_trgm is not available: search works without its indexes';
            END
            \$do\$
        ");
        $known = $pdo->query("SELECT 1 FROM pg_opclass o JOIN pg_am a ON a.oid = o.opcmethod WHERE o.opcname = 'gin_trgm_ops' AND a.amname = 'gin' AND pg_opclass_is_visible(o.oid)");
        if ($known === false || $known->fetchColumn() === false) {
            return;
        }
        foreach (self::TABLES as $table) {
            SafeIndex::create($db, SearchIndex::name($table), $table, '(' . SearchIndex::words($table) . ') gin_trgm_ops', using: 'gin');
        }
    }

    public static function down(Database $db): void
    {
        foreach (self::TABLES as $table) {
            SafeIndex::drop($db, SearchIndex::name($table));
        }
    }
}
