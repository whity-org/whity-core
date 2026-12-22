<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Core's copy of the lists plugins supply (WHIT-1741, design section 51 §4):
 * a class with its staff and the private people they look after. The rule for
 * who may chat reads this copy, so chat doesn't wait for a plugin.
 *
 * - `chat_lists`: one row for each list of a workspace. `list_type` is the
 *   plugin's own type (`acme_classes:class`) and `list_key` the plugin's id.
 *   `version` goes up with every refresh, so of two refreshes at once the one
 *   that asked the plugin first can't write over the other. `gone_at` is set
 *   when the plugin says there is no such list any more.
 * - `chat_list_people`: who is on it now. Somebody taken off has no row.
 *
 * Nothing is copied where no plugin supplies a list. Idempotent and reversible.
 */
final class CreateChatLists
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS chat_lists (
                id              BIGSERIAL    PRIMARY KEY,
                tenant_id       INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                list_type       VARCHAR(90)  NOT NULL,
                list_key        VARCHAR(40)  NOT NULL,
                name_en         VARCHAR(200) NOT NULL,
                name_ar         VARCHAR(200),
                without_account INTEGER      NOT NULL DEFAULT 0,
                ends_on         DATE,
                defaults        TEXT         NOT NULL DEFAULT '{}',
                version         INTEGER      NOT NULL DEFAULT 1,
                refreshed_at    TIMESTAMP    NOT NULL DEFAULT NOW(),
                gone_at         TIMESTAMP,
                created_at      TIMESTAMP    NOT NULL DEFAULT NOW()
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chat_lists_list_unique ON chat_lists (tenant_id, list_type, list_key)');

        $db->exec("
            CREATE TABLE IF NOT EXISTS chat_list_people (
                id                     BIGSERIAL   PRIMARY KEY,
                tenant_id              INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                chat_list_id           BIGINT      NOT NULL REFERENCES chat_lists(id) ON DELETE CASCADE,
                profile_id             INTEGER     NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                side                   VARCHAR(8)  NOT NULL,
                manages                BOOLEAN     NOT NULL DEFAULT FALSE,
                takes_private_messages BOOLEAN     NOT NULL DEFAULT FALSE,
                CONSTRAINT chat_list_people_side_check CHECK (side IN ('staff', 'person'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chat_list_people_person_unique ON chat_list_people (chat_list_id, profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS chat_list_people_profile_idx ON chat_list_people (tenant_id, profile_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_list_people');
        $db->exec('DROP TABLE IF EXISTS chat_lists');
    }
}
