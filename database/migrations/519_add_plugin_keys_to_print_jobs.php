<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * AddPluginKeysToPrintJobs: a plugin's key never prints twice in a workspace,
 * whoever asked (WHIT-2155, SDK 1.291).
 *
 * A person's key is theirs (517). A plugin's belongs to the plugin, so two
 * cashiers who press at the same moment make one receipt: only the database
 * can promise that. `asked_sha256` is of what the plugin asked for, so the same
 * key with something else on it is refused; the document itself is drawn later
 * and is emptied when the print ends.
 *
 * Idempotent and reversible.
 */
final class AddPluginKeysToPrintJobs
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE print_jobs ADD COLUMN IF NOT EXISTS asked_sha256 VARCHAR(64)');
        SafeIndex::create($db, 'print_jobs_plugin_key_unique', 'print_jobs', 'tenant_id, plugin, request_key', unique: true, where: 'plugin IS NOT NULL');
    }

    public static function down(Database $db): void
    {
        SafeIndex::drop($db, 'print_jobs_plugin_key_unique');
        $db->exec('ALTER TABLE print_jobs DROP COLUMN IF EXISTS asked_sha256');
    }
}
