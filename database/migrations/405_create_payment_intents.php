<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreatePaymentIntents: a workspace takes money from its customers (WHIT-1518,
 * design section 45 §7.1, §7.2, register MK.12 to MK.14, MK.16).
 *
 * - `pay_gateways`: which gateways a workspace turned on. `webhook_key` is in
 *   the address it gives its provider; it names the workspace and nothing else,
 *   the provider's signature is what is trusted. `deposits` is `now` or `hold`
 *   on the one that takes the booking deposits.
 * - `pay_intents`: one attempt to take money. `reference` is ours and goes to
 *   the provider; `gateway_ref` is the provider's, and the only thing a
 *   notification is matched on. `outcome` is what the payment did to what it was
 *   for: `kept`, `late` (paid when it could no longer be kept), `released` (not
 *   paid) or `returned` (paid, and all of it went back).
 *   `problem` is something a person has to look at: `amount`, `currency`,
 *   `late`, `hold` or `refund`. `pay_url` and `instructions` are what the
 *   customer needs to pay, while they still can. `platform_id` has no foreign key until the
 *   platform tables exist (MK1). Amounts are minor units.
 * - `pay_events`: everything that happened to one, kept for good.
 *   `gateway_event_id` is unique in a workspace and gateway, so a notification
 *   delivered twice acts once.
 * - `pay_refunds`: money given back. A row is made before the gateway is asked
 *   and counts against what is left until it fails, so two people can't refund
 *   the same money. `request_key` makes one request one refund.
 * - `calendar_bookings.payment_intent_id`: the payment of a booking's deposit.
 * - `payments:refund`, to the roles that record payments (`payments:write`),
 *   and `payments:settings`, to the roles that run the workspace
 *   (`settings:write`). Forward and idempotent.
 *
 * All four tables are tenant-owned. Idempotent and reversible.
 */
final class CreatePaymentIntents
{
    /** permission => [description, the permission whose holders get it] */
    private const PERMISSIONS = [
        CorePermissions::PAYMENTS_REFUND => ['Give customers their money back', CorePermissions::PAYMENTS_WRITE],
        CorePermissions::PAYMENTS_SETTINGS => ['Choose how the workspace takes payments', CorePermissions::SETTINGS_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS pay_gateways (
                id           SERIAL PRIMARY KEY,
                tenant_id    INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                gateway      VARCHAR(40)  NOT NULL,
                enabled      BOOLEAN      NOT NULL DEFAULT FALSE,
                webhook_key  VARCHAR(64)  NOT NULL,
                deposits     VARCHAR(8),
                created_at   TIMESTAMP    NOT NULL DEFAULT NOW(),
                updated_at   TIMESTAMP    NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_gateways_gateway ON pay_gateways(tenant_id, gateway)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_gateways_key ON pay_gateways(webhook_key)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS pay_intents (
                id                     SERIAL PRIMARY KEY,
                tenant_id              INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: platforms arrive with MK1, which adds the foreign key
                platform_id            INTEGER,
                reference              VARCHAR(40)   NOT NULL,
                gateway                VARCHAR(40)   NOT NULL,
                gateway_ref            VARCHAR(255),
                subject_type           VARCHAR(40),
                -- @reference-lint-ignore: the id of whatever subject_type names
                subject_id             INTEGER,
                contact_id             INTEGER                REFERENCES contacts(id) ON DELETE SET NULL,
                description            VARCHAR(200)  NOT NULL DEFAULT \'\',
                amount_minor           BIGINT        NOT NULL CHECK (amount_minor > 0),
                captured_minor         BIGINT        NOT NULL DEFAULT 0 CHECK (captured_minor >= 0),
                refunded_minor         BIGINT        NOT NULL DEFAULT 0 CHECK (refunded_minor >= 0),
                currency               VARCHAR(3)    NOT NULL,
                capture_mode           VARCHAR(8)    NOT NULL DEFAULT \'now\',
                state                  VARCHAR(16)   NOT NULL DEFAULT \'created\',
                capture_by             TIMESTAMP,
                expires_at             TIMESTAMP,
                pay_url                VARCHAR(2048),
                instructions           TEXT,
                outcome                VARCHAR(16),
                problem                VARCHAR(16),
                created_by_profile_id  INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at             TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at             TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (refunded_minor <= captured_minor)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_intents_reference ON pay_intents(reference)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_intents_gateway_ref ON pay_intents(tenant_id, gateway, gateway_ref)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_pay_intents_list ON pay_intents(tenant_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_pay_intents_subject ON pay_intents(tenant_id, subject_type, subject_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_pay_intents_open ON pay_intents(state, updated_at) WHERE state IN (\'created\', \'requires_action\', \'authorised\')');

        $db->exec('
            CREATE TABLE IF NOT EXISTS pay_refunds (
                id             SERIAL PRIMARY KEY,
                tenant_id      INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                intent_id      INTEGER       NOT NULL REFERENCES pay_intents(id) ON DELETE CASCADE,
                amount_minor   BIGINT        NOT NULL CHECK (amount_minor > 0),
                reason         VARCHAR(200)  NOT NULL DEFAULT \'\',
                by_profile_id  INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                request_key    VARCHAR(80)   NOT NULL,
                gateway_ref    VARCHAR(255),
                outside        BOOLEAN       NOT NULL DEFAULT FALSE,
                state          VARCHAR(16)   NOT NULL DEFAULT \'pending\',
                created_at     TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at     TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_refunds_request ON pay_refunds(intent_id, request_key)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_refunds_gateway_ref ON pay_refunds(intent_id, gateway_ref)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_pay_refunds_pending ON pay_refunds(tenant_id, intent_id) WHERE state = \'pending\'');

        $db->exec('
            CREATE TABLE IF NOT EXISTS pay_events (
                id                SERIAL PRIMARY KEY,
                tenant_id         INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                intent_id         INTEGER       NOT NULL REFERENCES pay_intents(id) ON DELETE CASCADE,
                gateway           VARCHAR(40)   NOT NULL,
                type              VARCHAR(24)   NOT NULL,
                amount_minor      BIGINT,
                by_profile_id     INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the provider\'s id for its notification
                gateway_event_id  VARCHAR(255),
                payload_hash      VARCHAR(64),
                at                TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_pay_events_gateway_event ON pay_events(tenant_id, gateway, gateway_event_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_pay_events_intent ON pay_events(tenant_id, intent_id, id)');

        if (self::pgsql($db)) {
            // migration-lint: allow constraint-not-valid (a nullable foreign key on a new, empty column: there is nothing to check)
            $db->exec('ALTER TABLE calendar_bookings ADD COLUMN IF NOT EXISTS payment_intent_id INTEGER REFERENCES pay_intents(id) ON DELETE SET NULL');
        } elseif (!self::sqliteHasColumn($db)) {
            // migration-lint: allow not-idempotent (guarded by sqliteHasColumn: SQLite has no ADD COLUMN IF NOT EXISTS)
            $db->exec('ALTER TABLE calendar_bookings ADD COLUMN payment_intent_id INTEGER REFERENCES pay_intents(id) ON DELETE SET NULL');
        }

        foreach (self::PERMISSIONS as $name => [$description, $audience]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT rp.role_id, added.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
                   JOIN permissions added ON added.name = :name
                  WHERE NOT EXISTS (
                        SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id
                  )',
                [':audience' => $audience, ':name' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        if (self::pgsql($db)) {
            $db->exec('ALTER TABLE calendar_bookings DROP COLUMN IF EXISTS payment_intent_id');
        } elseif (self::sqliteHasColumn($db)) {
            $db->exec('ALTER TABLE calendar_bookings DROP COLUMN payment_intent_id');
        }
        $db->exec('DROP TABLE IF EXISTS pay_events');
        $db->exec('DROP TABLE IF EXISTS pay_refunds');
        $db->exec('DROP TABLE IF EXISTS pay_intents');
        $db->exec('DROP TABLE IF EXISTS pay_gateways');
    }

    private static function pgsql(Database $db): bool
    {
        return (string) $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    private static function sqliteHasColumn(Database $db): bool
    {
        $stmt = $db->query('PRAGMA table_info(calendar_bookings)');
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return in_array('payment_intent_id', array_column($rows, 'name'), true);
    }
}
