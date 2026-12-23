<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Whether something already had the moment after this sign-in (WHIT-1798).
 *
 * A splash, a guided set-up, a tour and a plugin's own question all want the
 * moment after somebody signs in. They share one queue, once for each sign-in.
 * A session row is one sign-in: it stays the same row when it renews itself, so
 * a reload, a new tab and a renewed session find the moment already taken.
 *
 * Null until taken. Sessions older than this need no value: only a sign-in of
 * the last few minutes can take it ({@see \Whity\Auth\SessionService::takeAfterSignIn()}).
 *
 * Idempotent and reversible.
 */
final class AddAfterSignInToSessions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE sessions ADD COLUMN IF NOT EXISTS after_sign_in_at TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE sessions DROP COLUMN IF EXISTS after_sign_in_at');
    }
}
