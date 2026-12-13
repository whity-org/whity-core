<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * One-time codes emailed to sign somebody in without a password (WHIT-1617).
 *
 * - `id`: the random handle the browser holds while the person reads the mail.
 * - `code_hash`: the code, hashed with that handle. '' for an address the code
 *   was not sent to, so it answers like any wrong code.
 * - `form_id`: the form they came from, whose workspace they join; null from
 *   the sign-in page.
 * - `attempts`: wrong tries; the code is spent after five.
 * - `expires_at`: Unix seconds.
 *
 * GLOBAL, like `password_resets`: an address belongs to a person, and the
 * person may have no account yet. A row goes with its first right answer.
 */
final class CreateEmailSignInCodes
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS email_sign_in_codes (
                id         VARCHAR(64)  PRIMARY KEY,
                code_hash  VARCHAR(64)  NOT NULL DEFAULT '',
                email      VARCHAR(255) NOT NULL,
                form_id    INTEGER      REFERENCES forms(id) ON DELETE CASCADE,
                attempts   INTEGER      NOT NULL DEFAULT 0,
                expires_at BIGINT       NOT NULL
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_email_sign_in_codes_expires ON email_sign_in_codes (expires_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_email_sign_in_codes_email ON email_sign_in_codes (email)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS email_sign_in_codes');
    }
}
