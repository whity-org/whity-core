<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What each learner keeps per question (design 57, section 3). Personal data.
 *
 *  - `learn_item_state`: seen, last right or wrong, flagged, crossed-out
 *    choices; `version` for If-Match.
 *  - `learn_notes`: the learner's own note on a question. Nobody else reads it:
 *    not staff, not the workspace's export, not an AI app (section 4).
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnItemState
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_item_state (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                seen INTEGER NOT NULL DEFAULT 0,
                last_correct BOOLEAN,
                flagged BOOLEAN NOT NULL DEFAULT FALSE,
                struck TEXT NOT NULL DEFAULT '[]',
                version INTEGER NOT NULL DEFAULT 1,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_notes (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                body TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 1,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_item_state ON learn_item_state(tenant_id, contact_id, item_id)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_notes ON learn_notes(tenant_id, contact_id, item_id)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_notes");
        $db->exec("DROP TABLE IF EXISTS learn_item_state");
    }
}
