<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Who let which plugin read the documents they may see (SDK 1.285, WHIT-2083).
 *
 * One row for each person, workspace and plugin. Only the person makes one,
 * signed in; without it the plugin gets no title and no file of theirs.
 *
 * Idempotent and reversible.
 */
final class CreatePluginDocumentReaders
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS plugin_document_readers (
                id         SERIAL PRIMARY KEY,
                tenant_id  INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                plugin     VARCHAR(100) NOT NULL,
                created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_plugin_document_readers_person ON plugin_document_readers(tenant_id, profile_id, plugin)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS plugin_document_readers');
    }
}
