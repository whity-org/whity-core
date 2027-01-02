<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * Which earlier file a file took the place of (WHIT-2337).
 *
 * `form_uploads.replaces_id` is set when somebody pressed Replace on a file they had
 * already sent, and empty everywhere else: nothing is worked out for files from before.
 * It stands beside the answers on purpose. A saved version of a submission never
 * names it, so what people approved reads the same with and without it.
 *
 * Idempotent and reversible.
 */
final class AddFormUploadReplaces
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE form_uploads ADD COLUMN IF NOT EXISTS replaces_id BIGINT REFERENCES form_uploads(id) ON DELETE SET NULL');
        SafeIndex::create($db, 'idx_form_uploads_replaces', 'form_uploads', 'replaces_id', where: 'replaces_id IS NOT NULL');
    }

    public static function down(Database $db): void
    {
        SafeIndex::drop($db, 'idx_form_uploads_replaces');
        $db->exec('ALTER TABLE form_uploads DROP COLUMN IF EXISTS replaces_id');
    }
}
