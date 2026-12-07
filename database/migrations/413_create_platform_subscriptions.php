<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreatePlatformSubscriptions: what a vendor pays its platform for a plan
 * (WHIT-1519, design section 45 §4.3).
 *
 * One row per vendor and plan, made when the vendor first goes to pay. The
 * payment provider knows it as `platform-<id>-vendor-<id>-plan-<id>`, and the
 * row keeps what the provider last said: never a card, never an amount.
 * `renews` is whether the vendor will be charged again, so a plan it is no
 * longer on can be found and ended.
 *
 * Idempotent and reversible.
 */
final class CreatePlatformSubscriptions
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_subscriptions (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                platform_vendor_id      INTEGER       NOT NULL,
                plan_id                 INTEGER       NOT NULL,
                status                  VARCHAR(16)   NOT NULL DEFAULT \'started\',
                paid                    BOOLEAN       NOT NULL DEFAULT FALSE,
                renews                  BOOLEAN       NOT NULL DEFAULT FALSE,
                paid_until              TIMESTAMP,
                started_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (platform_vendor_id, plan_id),
                CHECK (status IN (\'started\', \'trialing\', \'active\', \'past_due\', \'canceled\', \'expired\')),
                FOREIGN KEY (platform_vendor_id, platform_id, tenant_id) REFERENCES platform_vendors(id, platform_id, tenant_id) ON DELETE CASCADE,
                FOREIGN KEY (plan_id, platform_id) REFERENCES platform_plans(id, platform_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_subscriptions_platform ON platform_subscriptions(platform_id, platform_vendor_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_subscriptions_tenant ON platform_subscriptions(tenant_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_subscriptions_plan ON platform_subscriptions(plan_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS platform_subscriptions');
    }
}
