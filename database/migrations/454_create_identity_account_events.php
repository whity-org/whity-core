<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The account events the trusted issuer (Whity ID) pushed, by id (WHIT-1635).
 *
 * Whity ID tells each core when a person closes their account, reopens it
 * during the wait, or has it deleted, as a signed Security Event Token
 * (RFC 8417) pushed to /api/v1/identity/account-events (RFC 8935). It sends
 * the same event again until it hears 202, so a lost answer means a second
 * delivery: the `jti` is kept here and an event already seen is answered 202
 * and not applied twice.
 *
 * Only the id, the kind and when it came: not the person's subject, which this
 * deployment already holds in `external_identities` for as long as it should.
 *
 * GLOBAL (SanctionedGlobalTables): an event is about a person, not a workspace.
 */
final class CreateIdentityAccountEvents
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS identity_account_events (
                jti         VARCHAR(64)  PRIMARY KEY,
                event       VARCHAR(32)  NOT NULL,
                received_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS identity_account_events');
    }
}
