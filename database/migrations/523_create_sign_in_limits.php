<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateSignInLimits (WHIT-2159): sign-ins stopped by a limit, counted until the
 * limit ends and then written to the activity log as one entry.
 *
 * `sign_in_limits` holds one row per limit reached: the counter it belongs to and
 * when that ends, how many tries were refused, and the first and last of them. The
 * log can't be changed once written, so the count is kept here until it is final;
 * the row is deleted when its entry is written, minutes after the limit ends.
 *
 * - `kind`: address · email · profile.
 * - `seen`: the internet address, or the email address masked as the log keeps it.
 * - `profile_id`: set to null when the account is deleted, so what was refused
 *   still gets its entry.
 *
 * Global like `shared_store`: nobody is signed in yet, so there is no workspace.
 * Safe to run twice.
 */
final class CreateSignInLimits
{
    public static function up(Database $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS sign_in_limits (
                limit_key  VARCHAR(255) NOT NULL,
                ends_at    TIMESTAMP    NOT NULL,
                kind       VARCHAR(10)  NOT NULL,
                seen       VARCHAR(255),
                profile_id INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                refused    INTEGER      NOT NULL DEFAULT 1,
                first_at   TIMESTAMP    NOT NULL,
                last_at    TIMESTAMP    NOT NULL,
                PRIMARY KEY (limit_key, ends_at)
            )'
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sign_in_limits_ends ON sign_in_limits(ends_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_sign_in_limits_ends');
        $db->exec('DROP TABLE IF EXISTS sign_in_limits');
    }
}
