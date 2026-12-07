<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * Coupons and offers on what a workspace sells (WHIT-1520, design section 45
 * §6.2). The installation's own promotions on its plans stay in `promotions`
 * (migration 141); both use the SDK's `PromotionRules`.
 *
 * `promo_rules.tenant_id` is who runs it. A platform's promotion (MK1) belongs
 * to the platform's own workspace and sets `platform_id`, which has no foreign
 * key until platforms exist; `funded_by` then says whose cost it is, and a
 * shop's own is always the shop's.
 *
 * `promo_redemptions` names what was bought by type and id, so orders (MK4)
 * and a plugin's bookings count the same way. A use is voided, never deleted.
 *
 * Nobody loses or gains anything else: whoever reads or changes the menu reads
 * or changes these, by the permission held, never by a role's name.
 */
final class CreateShopPromotions
{
    private const PERMISSIONS = [
        CorePermissions::PROMOTIONS_READ => ['See the coupons and offers on what you sell, and how much they were used', CorePermissions::CATALOGUE_READ],
        CorePermissions::PROMOTIONS_WRITE => ['Make and change coupons and offers on what you sell', CorePermissions::CATALOGUE_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS promo_rules (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: platforms come with MK1, which adds the foreign key
                platform_id           INTEGER,
                kind                  VARCHAR(20)   NOT NULL,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                code                  VARCHAR(32),
                percent_bp            INTEGER,
                amount_minor          BIGINT,
                currency              VARCHAR(3)    NOT NULL,
                applies_to            TEXT          NOT NULL DEFAULT \'{}\',
                min_subtotal_minor    BIGINT,
                starts_at             TIMESTAMP,
                ends_at               TIMESTAMP,
                max_uses              INTEGER,
                max_per_customer      INTEGER,
                funded_by             VARCHAR(10)   NOT NULL DEFAULT \'vendor\',
                vendor_share_bp       INTEGER,
                paused                BOOLEAN       NOT NULL DEFAULT FALSE,
                archived_at           TIMESTAMP,
                created_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (kind IN (\'code\', \'automatic\', \'free_delivery\', \'sponsored\')),
                CHECK (kind <> \'code\' OR code IS NOT NULL),
                CHECK (percent_bp IS NULL OR percent_bp BETWEEN 1 AND 10000),
                CHECK (amount_minor IS NULL OR amount_minor > 0),
                CHECK ((kind IN (\'code\', \'automatic\') AND (percent_bp IS NULL) <> (amount_minor IS NULL))
                    OR (kind IN (\'free_delivery\', \'sponsored\') AND percent_bp IS NULL AND amount_minor IS NULL)),
                CHECK (funded_by IN (\'vendor\', \'platform\', \'split\')),
                CHECK (max_uses IS NULL OR max_uses > 0),
                CHECK (max_per_customer IS NULL OR max_per_customer > 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_promo_rules_code ON promo_rules(tenant_id, code) WHERE code IS NOT NULL AND archived_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_rules_tenant ON promo_rules(tenant_id, archived_at)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS promo_redemptions (
                id                    BIGSERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                rule_id               INTEGER       NOT NULL REFERENCES promo_rules(id) ON DELETE CASCADE,
                subject_type          VARCHAR(61)   NOT NULL,
                -- @reference-lint-ignore: what `subject_type` names: an order, or a plugin record
                subject_id            BIGINT        NOT NULL,
                profile_id            INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                contact_id            INTEGER                REFERENCES contacts(id) ON DELETE SET NULL,
                guest_hash            CHAR(64),
                amount_minor          BIGINT        NOT NULL,
                currency              VARCHAR(3)    NOT NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                voided_at             TIMESTAMP,
                CHECK (amount_minor >= 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_promo_redemptions_subject ON promo_redemptions(rule_id, subject_type, subject_id) WHERE voided_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_redemptions_subject ON promo_redemptions(tenant_id, subject_type, subject_id)');

        foreach (self::PERMISSIONS as $name => [$description, $heldBy]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO UPDATE SET description = EXCLUDED.description',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT DISTINCT rp.role_id, wanted.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
                   JOIN permissions wanted ON wanted.name = :wanted
                     ON CONFLICT (role_id, permission_id) DO NOTHING',
                [':held' => $heldBy, ':wanted' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        $db->exec('DROP TABLE IF EXISTS promo_redemptions');
        $db->exec('DROP TABLE IF EXISTS promo_rules');
    }
}
