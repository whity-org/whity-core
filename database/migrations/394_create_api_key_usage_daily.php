<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateApiKeyUsageDaily: how many calls an API key made each day, in the
 * workspace's time zone (WHIT-1497, design section 46 §3.2). Tenant-owned.
 *
 * The workspace's own total is on the usage ledger's `api.calls` meter; this is
 * the per-key count its page shows.
 *
 * Idempotent and reversible.
 */
final class CreateApiKeyUsageDaily
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS api_key_usage_daily (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                api_key_id            INTEGER       NOT NULL REFERENCES api_keys(id) ON DELETE CASCADE,
                day                   DATE          NOT NULL,
                calls                 INTEGER       NOT NULL DEFAULT 0
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_api_key_usage_daily_key_day ON api_key_usage_daily(api_key_id, day)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_api_key_usage_daily_tenant ON api_key_usage_daily(tenant_id, day)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS api_key_usage_daily');
    }
}
