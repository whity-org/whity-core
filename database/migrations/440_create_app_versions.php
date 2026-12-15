<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The newest and the oldest supported version of each app build, per platform
 * (WHIT-1606): what the phone app (and a client's own build of it) checks
 * before sign-in, to say "a new version is ready" or to stop at an update
 * screen.
 *
 * - `app_id`: the build's package or bundle id (`com.example.bakery`), as
 *   `push_devices.app_id` (migration 437) names it.
 * - `platform`: `android`, `ios`, `windows`, `macos` or `linux`. The desktop
 *   ones are the operating-system part of `desktop_app_releases.target`
 *   (migration 099), which still delivers the signed desktop builds.
 * - `latest_version` and `minimum_version`: bare semver; below the minimum the
 *   app must update.
 * - `store_url`: where to get the update (Play, the App Store, a download
 *   page); empty when the app updates itself.
 * - `release_notes`: JSON, language code => text.
 *
 * The same for every workspace, like `desktop_app_releases`: the operator sets
 * it from the system workspace, and a build pipeline may set it with an
 * operator's token. Listed in `IndirectlyScopedTables`.
 */
final class CreateAppVersions
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS app_versions (
                id              BIGSERIAL     PRIMARY KEY,
                app_id          VARCHAR(160)  NOT NULL,
                platform        VARCHAR(8)    NOT NULL,
                latest_version  VARCHAR(40)   NOT NULL,
                minimum_version VARCHAR(40)   NOT NULL,
                store_url       VARCHAR(2048) NOT NULL DEFAULT '',
                release_notes   TEXT          NOT NULL DEFAULT '{}',
                updated_by      INTEGER       REFERENCES profiles(id) ON DELETE SET NULL,
                created_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                CONSTRAINT app_versions_platform_check CHECK (platform IN ('android', 'ios', 'windows', 'macos', 'linux'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS app_versions_app_platform_unique ON app_versions (app_id, platform)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS app_versions');
    }
}
