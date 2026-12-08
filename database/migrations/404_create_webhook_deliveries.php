<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateWebhookDeliveries: what each webhook was sent and what came back
 * (WHIT-1505, design section 46 §4).
 *
 * `webhook_deliveries` is both the queue and the log. `message_id` is the
 * `webhook-id` the receiver sees, the same on every attempt. `event_id` is the
 * outbox event, so one delivered twice there is sent once; null for a test.
 * `attempts` is a JSON list of {at, code, ms, reason}; `status` is pending,
 * sent or failed. The record itself is never kept here, only its kind and id.
 * Rows go after 30 days. Tenant-owned.
 *
 * Idempotent and reversible.
 */
final class CreateWebhookDeliveries
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS webhook_deliveries (
                id                SERIAL PRIMARY KEY,
                tenant_id         INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                subscription_id   INTEGER       NOT NULL REFERENCES webhook_subscriptions(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: the id sent in the webhook-id header, no row anywhere
                message_id        VARCHAR(64)   NOT NULL,
                event_id          VARCHAR(64),
                event             VARCHAR(60)   NOT NULL,
                record            VARCHAR(40),
                record_id         INTEGER,
                status            VARCHAR(16)   NOT NULL DEFAULT \'pending\',
                attempts          TEXT          NOT NULL DEFAULT \'[]\',
                last_code         INTEGER,
                next_attempt_at   TIMESTAMP,
                happened_at       TIMESTAMP     NOT NULL,
                created_at        TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_webhook_deliveries_message ON webhook_deliveries(message_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_webhook_deliveries_event ON webhook_deliveries(subscription_id, event_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_log ON webhook_deliveries(tenant_id, subscription_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_old ON webhook_deliveries(created_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_due ON webhook_deliveries(subscription_id, next_attempt_at) WHERE status = \'pending\'');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS webhook_deliveries');
    }
}
