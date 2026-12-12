<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Short messages the phone and desktop apps show in the app: a banner or a
 * card with an optional link (WHIT-1605).
 *
 * - `tenant_id` 0: the operator's, for every workspace's apps, targeted by
 *   plan. Any other: that workspace's own, for its own apps only.
 * - `style`: `banner` (one line across the top) or `card` (on the home screen).
 * - `title`, `body`, `link_label`: JSON, language code => text.
 * - `link_url`: https, or a path on the workspace's own site; empty for none.
 * - Targeting, each empty for "any": `plans` (plan keys, operator only),
 *   `platforms` (`android`, `ios`, `windows`, `macos`, `linux`), `app_ids`
 *   (package or bundle ids, as `app_versions` and `push_devices` name them),
 *   `min_version` and `max_version` (bare semver, both inclusive).
 * - `starts_at`, `ends_at`: when it shows; `ends_at` null for no end.
 * - `shown_count`, `tapped_count`: anonymous totals the apps report. No person
 *   or device is recorded.
 *
 * TENANT-OWNED, with the system workspace (0) as the operator's.
 */
final class CreateAppMessages
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS app_messages (
                id           BIGSERIAL     PRIMARY KEY,
                tenant_id    INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                style        VARCHAR(8)    NOT NULL DEFAULT 'banner',
                title        TEXT          NOT NULL DEFAULT '{}',
                body         TEXT          NOT NULL DEFAULT '{}',
                link_url     VARCHAR(2048) NOT NULL DEFAULT '',
                link_label   TEXT          NOT NULL DEFAULT '{}',
                plans        TEXT          NOT NULL DEFAULT '[]',
                platforms    TEXT          NOT NULL DEFAULT '[]',
                app_ids      TEXT          NOT NULL DEFAULT '[]',
                min_version  VARCHAR(40)   NOT NULL DEFAULT '',
                max_version  VARCHAR(40)   NOT NULL DEFAULT '',
                dismissible  BOOLEAN       NOT NULL DEFAULT TRUE,
                starts_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ends_at      TIMESTAMP,
                shown_count  BIGINT        NOT NULL DEFAULT 0,
                tapped_count BIGINT        NOT NULL DEFAULT 0,
                created_by   INTEGER       REFERENCES profiles(id) ON DELETE SET NULL,
                created_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT app_messages_style_check CHECK (style IN ('banner', 'card'))
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS app_messages_tenant_idx ON app_messages (tenant_id, starts_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS app_messages');
    }
}
