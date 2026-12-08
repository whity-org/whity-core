<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A device gets push only while the session that turned it on is live
 * (WHIT-1521, #2477).
 *
 * - `push_subscriptions.session_id`: the session that turned this device on.
 *   Null for a device from before this; it goes at the person's next sign-out.
 * - `sessions.token_epoch`: the `profiles.token_epoch` its tokens carry. A
 *   password change, a 2FA recovery and "log out others" end sessions by
 *   raising the profile's number without touching the session rows, so this is
 *   how a row says it has ended. Null for a session not renewed since this,
 *   which counts as current: each renewal (every 15 minutes in use) fills it.
 *
 * A person with no live session at all has signed out everywhere, so their
 * devices are removed here.
 *
 * Idempotent and reversible.
 */
final class TiePushSubscriptionsToSessions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS token_epoch INTEGER');
        // migration-lint: allow constraint-not-valid (a new, all-NULL column: there is nothing to check)
        $db->exec('ALTER TABLE push_subscriptions ADD COLUMN IF NOT EXISTS session_id BIGINT REFERENCES sessions(id) ON DELETE CASCADE');
        // migration-lint: allow index-not-concurrent (one small row per device)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_push_subscriptions_session ON push_subscriptions (session_id)');
        // migration-lint: allow unbatched-backfill (one small row per device: a handful per person, and few to delete)
        $db->exec('
            DELETE FROM push_subscriptions
             WHERE session_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM sessions s
                                WHERE s.profile_id = push_subscriptions.profile_id
                                  AND s.revoked_at IS NULL AND s.expires_at > NOW())
        ');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_push_subscriptions_session');
        $db->exec('ALTER TABLE push_subscriptions DROP COLUMN IF EXISTS session_id');
        $db->exec('ALTER TABLE sessions DROP COLUMN IF EXISTS token_epoch');
    }
}
