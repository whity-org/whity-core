<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * How many refresh answers in a row this session lost (WHIT-1981).
 *
 * A phone whose refresh reached core but whose answer never arrived comes back
 * with the token core just rotated away. While that token's successor was never
 * used, core gives it a new pair instead of ending the session
 * ({@see \Whity\Auth\SessionService::recoverLostAnswer()}), at most three times
 * in a row. A normal refresh sets it back to 0.
 *
 * Only for a session that belongs to an app (`issued_to_app`): one started in
 * token mode, or renewed in token mode with its live token from the header or
 * body. A browser's session, whose tokens live in cookies, never recovers,
 * even when a replaced cookie token is sent in token mode.
 *
 * Idempotent and reversible.
 */
final class AddLostAnswersToSessions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS lost_answers SMALLINT NOT NULL DEFAULT 0');
        $db->exec('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS issued_to_app BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE sessions DROP COLUMN IF EXISTS issued_to_app');
        $db->exec('ALTER TABLE sessions DROP COLUMN IF EXISTS lost_answers');
    }
}
