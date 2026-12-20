<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Phones reach the Whity desktop app through the workspace's own core
 * (whity-desktop ADR 0006, WHIT-1672). Core keeps who is paired with whom and
 * moves end-to-end encrypted frames between them; it never sees their content.
 *
 * - `remote_pair_codes`: the hash of the one-time code a desktop shows in its
 *   pairing QR. One per device (a new one replaces it), valid two minutes,
 *   used once, and dead after five wrong tries. Core never sees the code.
 * - `remote_pairings`: a desktop (`devices`) and a phone sign-in (`sessions`)
 *   of the same person. `pending` until the person confirms at the desktop,
 *   then `active`. Signing the phone out, revoking the device or deleting
 *   either row removes it; the relay also checks membership and expiry on
 *   every call. `phone_public_key` is opaque to core.
 * - `remote_frames`: ciphertext waiting for the other side, addressed by
 *   `to_side`. Its id is the `seq` clients read after. Kept five minutes.
 *
 * Idempotent and reversible.
 */
final class CreateRemotePairings
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS remote_pair_codes (
                id          BIGSERIAL    PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                device_id   BIGINT       NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
                code_hash   CHAR(64)     NOT NULL,
                failures    INTEGER      NOT NULL DEFAULT 0,
                expires_at  TIMESTAMP    NOT NULL,
                used_at     TIMESTAMP,
                created_at  TIMESTAMP    NOT NULL DEFAULT NOW()
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS remote_pair_codes_device_unique ON remote_pair_codes (device_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS remote_pair_codes_tenant_idx ON remote_pair_codes (tenant_id)');

        $db->exec("
            CREATE TABLE IF NOT EXISTS remote_pairings (
                id               VARCHAR(36)  PRIMARY KEY,
                tenant_id        INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                device_id        BIGINT       NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
                profile_id       INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                session_id       BIGINT       NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
                phone_name       VARCHAR(80)  NOT NULL,
                phone_public_key TEXT         NOT NULL,
                status           VARCHAR(8)   NOT NULL DEFAULT 'pending',
                created_at       TIMESTAMP    NOT NULL DEFAULT NOW(),
                confirmed_at     TIMESTAMP,
                last_seen_at     TIMESTAMP,
                last_push_at     TIMESTAMP,
                CONSTRAINT remote_pairings_status_check CHECK (status IN ('pending', 'active'))
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS remote_pairings_device_idx ON remote_pairings (tenant_id, device_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS remote_pairings_session_idx ON remote_pairings (session_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS remote_pairings_profile_idx ON remote_pairings (profile_id)');

        $db->exec("
            CREATE TABLE IF NOT EXISTS remote_frames (
                id          BIGSERIAL    PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                pairing_id  VARCHAR(36)  NOT NULL REFERENCES remote_pairings(id) ON DELETE CASCADE,
                to_side     VARCHAR(8)   NOT NULL,
                frame       TEXT         NOT NULL,
                created_at  TIMESTAMP    NOT NULL DEFAULT NOW(),
                CONSTRAINT remote_frames_side_check CHECK (to_side IN ('desktop', 'phone'))
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS remote_frames_pairing_idx ON remote_frames (pairing_id, to_side, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS remote_frames_tenant_created_idx ON remote_frames (tenant_id, created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS remote_frames');
        $db->exec('DROP TABLE IF EXISTS remote_pairings');
        $db->exec('DROP TABLE IF EXISTS remote_pair_codes');
    }
}
