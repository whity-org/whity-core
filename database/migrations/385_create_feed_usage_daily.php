<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateFeedUsageDaily — each feed key's requests and rows per day
 * (WHIT-1470, design section 43 §6.1, §7.1, DF.15).
 *
 * The key's page draws its last 30 days from here, and the keys list shows
 * today's requests. The day is the workspace's own. Tenant-owned.
 *
 * It also sets how many rows a workspace may read a day on Whity Cloud's
 * plans, where an instance has them (Q4): `feed.rows.per_day` is 2 million on
 * `free` (and the instance's default plan) and `team`, 20 million on
 * `business` and `dedicated`. The entitlement's own default stays unlimited,
 * because a self-hosted install has no plan limits. A plan that already sets
 * it is left as it is.
 *
 * Idempotent and reversible.
 */
final class CreateFeedUsageDaily
{
    /** @var array<string, string> plan key => rows a day */
    private const PLAN_ROWS = [
        'free' => '2000000',
        'team' => '2000000',
        'business' => '20000000',
        'dedicated' => '20000000',
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS feed_usage_daily (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)   ON DELETE CASCADE,
                feed_key_id           INTEGER       NOT NULL REFERENCES feed_keys(id) ON DELETE CASCADE,
                day                   DATE          NOT NULL,
                requests              INTEGER       NOT NULL DEFAULT 0,
                row_count             BIGINT        NOT NULL DEFAULT 0
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_feed_usage_daily_key_day ON feed_usage_daily(feed_key_id, day)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_feed_usage_daily_tenant ON feed_usage_daily(tenant_id, day)');

        $pdo = $db->getPdo();
        $plans = self::PLAN_ROWS;
        $setting = $pdo->prepare('SELECT value FROM app_settings WHERE setting_key = :key');
        $setting->execute([':key' => 'billing.default_plan']);
        $defaultKey = trim((string) ($setting->fetchColumn() ?: ''));
        $setting->closeCursor();
        if ($defaultKey !== '' && !isset($plans[$defaultKey])) {
            $plans[$defaultKey] = self::PLAN_ROWS['free'];
        }
        $find = $pdo->prepare('SELECT id FROM plans WHERE plan_key = :plan_key');
        $insert = $pdo->prepare(
            'INSERT INTO plan_entitlements (plan_id, entitlement_key, value)
             VALUES (:plan_id, :entitlement_key, :value)
             ON CONFLICT (plan_id, entitlement_key) DO NOTHING'
        );
        foreach ($plans as $planKey => $rows) {
            $find->execute([':plan_key' => $planKey]);
            $planId = $find->fetchColumn();
            $find->closeCursor();
            if ($planId === false) {
                continue;
            }
            $insert->execute([':plan_id' => (int) $planId, ':entitlement_key' => 'feed.rows.per_day', ':value' => $rows]);
        }
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS feed_usage_daily');
    }
}
