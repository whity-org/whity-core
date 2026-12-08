<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateReferrals: a customer invites a friend, and both earn a perk once the
 * friend buys (WHIT-1551, design section 45 §11, after loyalty in migration 412).
 *
 * - `referral_settings`: one per workspace. Which loyalty programme the perks
 *   go to (`program_id`, checked by the code, not a foreign key, so loyalty's
 *   own migration can still go down on its own), what each side gets (`referrer_perk`, `friend_perk`: JSON `{kind,
 *   value}` with kind points, stamps, loyalty_reward or discount), what the
 *   friend must spend and how soon (`min_amount_minor` in `currency`,
 *   `qualify_days`), the most a referrer earns in a month (`monthly_cap`, null
 *   for none), how long a code lasts (`code_valid_days`, null for ever), what a
 *   point or stamp is worth for the report (`point_value_minor`) and whether a
 *   perk needs a person (`approval`: off, ask_first, allowed).
 * - `referral_codes`: a customer's code. The customer is a contact, as in
 *   loyalty; `profile_id` is their sign-in when they have one. One live code a
 *   customer; a code is never given twice in a workspace.
 * - `referral_attributions`: who invited whom. One referrer per friend
 *   (`uq_referral_attributions_friend`). `status` goes joined, qualified,
 *   rewarded, or rejected (with `reject_reason`) or reversed. A qualified one
 *   with `awaiting_approval` waits in Waiting for you. The perks are loyalty
 *   entries whose subject is the attribution, so they are append-only too;
 *   `cost_minor` is their money value when given, for the report, and
 *   `funded_by_tenant_id` is the workspace that runs the programme (owner
 *   answer 5).
 * - `referral_events`: links opened, codes entered and every refusal with its
 *   reason, for the report and for whoever runs the programme.
 *
 * `loyalty:referrals:view` goes to the roles that hold `loyalty:read`,
 * `loyalty:referrals:manage` to the roles that hold `loyalty:manage`.
 *
 * Idempotent and reversible.
 */
final class CreateReferrals
{
    /** @var array<string, array{0: string, 1: string}> permission => [description, what its first holders hold] */
    private const PERMISSIONS = [
        CorePermissions::LOYALTY_REFERRALS_VIEW => ['See who invited whom, the perks they earned and the referral report', CorePermissions::LOYALTY_READ],
        CorePermissions::LOYALTY_REFERRALS_MANAGE => ['Set up referrals, and give or refuse a perk that waits for you', CorePermissions::LOYALTY_MANAGE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS referral_settings (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                program_id            INTEGER,
                enabled               BOOLEAN       NOT NULL DEFAULT FALSE,
                referrer_perk         TEXT          NOT NULL DEFAULT \'{}\',
                friend_perk           TEXT          NOT NULL DEFAULT \'{}\',
                min_amount_minor      BIGINT        NOT NULL DEFAULT 0 CHECK (min_amount_minor >= 0),
                currency              VARCHAR(3),
                qualify_days          INTEGER       NOT NULL DEFAULT 30 CHECK (qualify_days > 0),
                monthly_cap           INTEGER                CHECK (monthly_cap IS NULL OR monthly_cap > 0),
                code_valid_days       INTEGER                CHECK (code_valid_days IS NULL OR code_valid_days > 0),
                point_value_minor     BIGINT        NOT NULL DEFAULT 0 CHECK (point_value_minor >= 0),
                approval              VARCHAR(10)   NOT NULL DEFAULT \'ask_first\' CHECK (approval IN (\'off\', \'ask_first\', \'allowed\')),
                updated_by_profile_id INTEGER                REFERENCES profiles(id)     ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_referral_settings_tenant ON referral_settings(tenant_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS referral_codes (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                program_id            INTEGER,
                contact_id            INTEGER       NOT NULL REFERENCES contacts(id)     ON DELETE CASCADE,
                profile_id            INTEGER                REFERENCES profiles(id)     ON DELETE SET NULL,
                code                  VARCHAR(12)   NOT NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                expires_at            TIMESTAMP,
                revoked_at            TIMESTAMP
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_referral_codes_code ON referral_codes(tenant_id, code)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_referral_codes_live ON referral_codes(tenant_id, contact_id) WHERE revoked_at IS NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS referral_attributions (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id)        ON DELETE CASCADE,
                code_id                 INTEGER       NOT NULL REFERENCES referral_codes(id) ON DELETE CASCADE,
                referrer_contact_id     INTEGER       NOT NULL REFERENCES contacts(id)       ON DELETE CASCADE,
                friend_contact_id       INTEGER       NOT NULL REFERENCES contacts(id)       ON DELETE CASCADE,
                friend_profile_id       INTEGER                REFERENCES profiles(id)       ON DELETE SET NULL,
                source                  VARCHAR(10)   NOT NULL CHECK (source IN (\'link\', \'counter\', \'signup\')),
                status                  VARCHAR(10)   NOT NULL DEFAULT \'joined\' CHECK (status IN (\'joined\', \'qualified\', \'rewarded\', \'rejected\', \'reversed\')),
                awaiting_approval       BOOLEAN       NOT NULL DEFAULT FALSE,
                reject_reason           VARCHAR(40),
                qualifying_subject_type VARCHAR(40),
                -- @reference-lint-ignore: names a row of whatever qualifying_subject_type says (an invoice now, an order after MK4)
                qualifying_subject_id   INTEGER,
                qualifying_amount_minor BIGINT,
                currency                VARCHAR(3),
                cost_minor              BIGINT        NOT NULL DEFAULT 0,
                funded_by_tenant_id     INTEGER                REFERENCES tenants(id)        ON DELETE SET NULL,
                created_by_profile_id   INTEGER                REFERENCES profiles(id)       ON DELETE SET NULL,
                decided_by_profile_id   INTEGER                REFERENCES profiles(id)       ON DELETE SET NULL,
                joined_at               TIMESTAMP     NOT NULL DEFAULT NOW(),
                qualified_at            TIMESTAMP,
                rewarded_at             TIMESTAMP,
                rejected_at             TIMESTAMP,
                reversed_at             TIMESTAMP
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_referral_attributions_friend ON referral_attributions(tenant_id, friend_contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_referral_attributions_referrer ON referral_attributions(tenant_id, referrer_contact_id, rewarded_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_referral_attributions_status ON referral_attributions(tenant_id, status, joined_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_referral_attributions_subject ON referral_attributions(tenant_id, qualifying_subject_type, qualifying_subject_id) WHERE qualifying_subject_id IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS referral_events (
                id                    BIGSERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)               ON DELETE CASCADE,
                kind                  VARCHAR(10)   NOT NULL CHECK (kind IN (\'opened\', \'entered\', \'rejected\')),
                code_id               INTEGER                REFERENCES referral_codes(id)        ON DELETE SET NULL,
                attribution_id        INTEGER                REFERENCES referral_attributions(id) ON DELETE SET NULL,
                reason                VARCHAR(40),
                created_by_profile_id INTEGER                REFERENCES profiles(id)              ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_referral_events_tenant ON referral_events(tenant_id, created_at)');

        foreach (self::PERMISSIONS as $name => [$description, $audience]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT DISTINCT rp.role_id, added.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
                   JOIN permissions added ON added.name = :name
                     ON CONFLICT (role_id, permission_id) DO NOTHING',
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
        $db->exec('DROP TABLE IF EXISTS referral_events');
        $db->exec('DROP TABLE IF EXISTS referral_attributions');
        $db->exec('DROP TABLE IF EXISTS referral_codes');
        $db->exec('DROP TABLE IF EXISTS referral_settings');
    }
}
