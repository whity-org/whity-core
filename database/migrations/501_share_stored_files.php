<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use RuntimeException;
use Whity\Core\Document\DocumentContentFiles;
use Whity\Database\Database;

/**
 * One stored file, several documents (WHIT-2041).
 *
 *  - `document_source_files` may point at a stored file another document has
 *    too: a copy gets rows of its own. So the index that allowed one row per
 *    file goes, and a plain one takes its place.
 *  - `document_source_files.saved_block_id`: a saved block has files as a
 *    document does. A row belongs to a document or to a saved block, so
 *    `source_id` may be empty.
 *  - `document_source_files.copied_from`: the row this one was made from. An
 *    editor left open still sends the old address, and it is found by this. No
 *    foreign key on purpose: the first document may be gone.
 *  - `stored_files.unused_since`: when the last record that used the file was
 *    deleted. The file goes 30 days later.
 *
 * Pictures that lost their document before this are given back to the copies
 * that show them ({@see DocumentContentFiles::repair()}).
 *
 * Idempotent and reversible.
 */
final class ShareStoredFiles
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE stored_files ADD COLUMN IF NOT EXISTS unused_since TIMESTAMP');
        // migration-lint: allow constraint-not-valid (the column is new and empty, so the check is instant)
        $db->exec('ALTER TABLE document_source_files ADD COLUMN IF NOT EXISTS saved_block_id BIGINT REFERENCES saved_blocks(id) ON DELETE CASCADE');
        $db->exec('ALTER TABLE document_source_files ADD COLUMN IF NOT EXISTS copied_from BIGINT');
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE document_source_files ALTER COLUMN source_id DROP NOT NULL');
        } else {
            self::ownerOnSqlite($db->getPdo(), required: false);
        }
        $db->exec('DROP INDEX IF EXISTS ux_document_source_files_stored_file');
        // migration-lint: allow index-not-concurrent (one row per picture placed in a document: a small table)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_document_source_files_stored_file ON document_source_files (stored_file_id)');
        // migration-lint: allow index-not-concurrent (as above)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_document_source_files_saved_block ON document_source_files (tenant_id, saved_block_id)');

        (new DocumentContentFiles($db->getPdo()))->repair();
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_document_source_files_saved_block');
        $db->exec('DROP INDEX IF EXISTS idx_document_source_files_stored_file');
        // Unscoped by design (migration): the older table has one row per file, for a document.
        $db->exec('DELETE FROM document_source_files WHERE source_id IS NULL
            OR EXISTS (SELECT 1 FROM document_source_files kept WHERE kept.stored_file_id = document_source_files.stored_file_id
                          AND kept.source_id IS NOT NULL AND kept.id < document_source_files.id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_document_source_files_stored_file ON document_source_files (stored_file_id)');
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE document_source_files ALTER COLUMN source_id SET NOT NULL');
        } else {
            self::ownerOnSqlite($db->getPdo(), required: true);
        }
        $db->exec('ALTER TABLE document_source_files DROP COLUMN IF EXISTS copied_from');
        $db->exec('ALTER TABLE document_source_files DROP COLUMN IF EXISTS saved_block_id');
        $db->exec('ALTER TABLE stored_files DROP COLUMN IF EXISTS unused_since');
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    /**
     * SQLite can't change a column, so the table's stored definition is edited,
     * as migration 491 does. Only NOT NULL moves: no row is stored differently.
     */
    private static function ownerOnSqlite(PDO $pdo, bool $required): void
    {
        $sql = (string) self::value($pdo, "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'document_source_files'");
        $changed = $required
            ? preg_replace('/("?\bsource_id"?\s+\w+\b)(?!\s+NOT\s+NULL)/i', '$1 NOT NULL', $sql, 1, $count)
            : preg_replace('/("?\bsource_id"?\s+\w+)\s+NOT\s+NULL/i', '$1', $sql, 1, $count);
        if ($count !== 1 || !is_string($changed)) {
            $asWanted = preg_match('/"?\bsource_id"?\s+\w+\s+NOT\s+NULL/i', $sql) === ($required ? 1 : 0);
            if ($asWanted) {
                return;
            }
            throw new RuntimeException('document_source_files.source_id is not as this migration knows it; it was not changed.');
        }

        $version = (int) self::value($pdo, 'PRAGMA schema_version');
        $pdo->exec('PRAGMA writable_schema = ON');
        try {
            $update = $pdo->prepare("UPDATE sqlite_master SET sql = :sql WHERE type = 'table' AND name = 'document_source_files'");
            $update->execute([':sql' => $changed]);
            // Tells every connection that the stored definition changed.
            $pdo->exec('PRAGMA schema_version = ' . ($version + 1));
        } finally {
            $pdo->exec('PRAGMA writable_schema = OFF');
        }
        if (self::value($pdo, 'PRAGMA integrity_check') !== 'ok') {
            throw new RuntimeException('SQLite integrity check failed after changing document_source_files.');
        }
    }

    private static function value(PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        if ($stmt === false) {
            return null;
        }
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $value;
    }
}
