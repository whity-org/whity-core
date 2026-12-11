<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Native push for the phone app (design 45 §9.2, MK10, WHIT-1594): the
 * device tokens Firebase Cloud Messaging (Android) and Apple's push service
 * (iOS) give the Whity app.
 *
 * A token is the PERSON's, not a workspace's: one phone gets what happens in
 * every workspace the person works in or is a guest of, which is what the app's
 * role modes need. So the table has no `tenant_id`; it is scoped through the
 * person (`profile_id`), and reached only by the person themselves (their own
 * session registers and removes it) and by the `push` transport sending to
 * them. It is listed in `IndirectlyScopedTables`.
 *
 * - `session_id`: the app session that registered it. Signing out of the app
 *   (or the session ending) deletes the device, as for web push (migration 411).
 * - `provider`: `fcm` or `apns`; `platform`: `android` or `ios`.
 * - `app_id`: the build's package or bundle id, so a client's own build is
 *   sent to with its own credentials later.
 * - `token` is what the provider needs; `token_hash` makes one row per token.
 *
 * Quiet hours are not here: they are the person's, on `profiles.quiet_hours`
 * (WHIT-1499), and apply to the phone as to the browser.
 */
final class CreatePushDevices
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS push_devices (
                id              BIGSERIAL     PRIMARY KEY,
                profile_id      INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                session_id      BIGINT        REFERENCES sessions(id) ON DELETE CASCADE,
                provider        VARCHAR(8)    NOT NULL,
                platform        VARCHAR(8)    NOT NULL,
                app_id          VARCHAR(160)  NOT NULL DEFAULT '',
                token           VARCHAR(4096) NOT NULL,
                token_hash      CHAR(64)      NOT NULL,
                device_name     VARCHAR(120)  NOT NULL DEFAULT '',
                app_version     VARCHAR(40)   NOT NULL DEFAULT '',
                failures        INTEGER       NOT NULL DEFAULT 0,
                last_success_at TIMESTAMP,
                last_failure_at TIMESTAMP,
                created_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                CONSTRAINT push_devices_provider_check CHECK (provider IN ('fcm', 'apns')),
                CONSTRAINT push_devices_platform_check CHECK (platform IN ('android', 'ios'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS push_devices_token_unique ON push_devices (provider, token_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS push_devices_profile_idx ON push_devices (profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS push_devices_session_idx ON push_devices (session_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS push_devices');
    }
}
