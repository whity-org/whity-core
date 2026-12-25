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
 * Idempotent and reversible.
 */
final class AddLostAnswersToSessions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS lost_answers SMALLINT NOT NULL DEFAULT 0');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE sessions DROP COLUMN IF EXISTS lost_answers');
    }
}
