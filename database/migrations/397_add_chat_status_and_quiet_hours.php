<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Notification levels, keywords, quiet hours and status (design section 47 §6,
 * WHIT-1499).
 *
 * - `chat_person_state.silent`: with `muted`, the person chose Nothing for this
 *   chat. Muted alone is Mentions, as it always was (UC.8).
 * - `chat_profile_settings`: a person's keywords and status in one workspace.
 *   `status_until` is UTC; null means until they clear it. `status_paused`:
 *   nothing is pushed to their devices while the status lasts.
 * - `profiles.quiet_hours`: when nothing is pushed to their devices, in every
 *   workspace, as JSON (see Whity\Core\Notification\QuietHours).
 *
 * Idempotent and reversible.
 */
final class AddChatStatusAndQuietHours
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE chat_person_state ADD COLUMN IF NOT EXISTS silent BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_profile_settings (
                tenant_id     INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id    INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                keywords      TEXT,
                status_emoji  VARCHAR(32),
                status_text   VARCHAR(100),
                status_until  TIMESTAMP,
                status_paused BOOLEAN      NOT NULL DEFAULT FALSE,
                updated_at    TIMESTAMP    NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, profile_id)
            )
        ');
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS quiet_hours TEXT');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS quiet_hours');
        $db->exec('DROP TABLE IF EXISTS chat_profile_settings');
        $db->exec('ALTER TABLE chat_person_state DROP COLUMN IF EXISTS silent');
    }
}
