<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The moment up to which a person was signed out everywhere (WHIT-2128).
 *
 * `profiles.signed_out_before`: Unix seconds, or NULL. Whity ID names the moment
 * when it ends a person's sign-ins ({@see \Whity\Core\Identity\AccountEventsHandler}),
 * and every token made at or before it is refused. A number and not a TIMESTAMP:
 * tokens say when they were made in Unix seconds, and nothing sets the
 * database's time zone.
 *
 * `profiles.signed_out_before_issuer`: the same moment as Whity ID's own clock gave
 * it, for the tokens Whity ID makes. The first is never ahead of this server's clock.
 *
 * `token_epoch` can't say it: raising that ends what began after the moment too.
 *
 * Idempotent and reversible.
 */
class AddProfileSignedOutBefore
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS signed_out_before BIGINT');
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS signed_out_before_issuer BIGINT');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS signed_out_before_issuer');
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS signed_out_before');
    }
}
