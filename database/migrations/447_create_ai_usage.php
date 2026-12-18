<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateAiUsage — what each workspace's calls to an AI model used (WHIT-1631).
 *
 * One row per call that reached a provider: the provider and the model that
 * answered, whose key it used (`workspace`, `instance`, `environment`, or
 * `local` for the server's own Claude Code or Codex), what it was for, the
 * agent and the person it ran for, and the tokens in, out, read from and
 * written to the cache. Never the prompt, the answer or the key.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateAiUsage
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS ai_usage (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                provider                VARCHAR(20)   NOT NULL,
                model                   VARCHAR(100)  NOT NULL,
                key_source              VARCHAR(12)   NOT NULL,
                purpose                 VARCHAR(100)  NOT NULL DEFAULT \'general\',
                -- @reference-lint-ignore: the agent a call was for, kept in the usage history like the audit trail keeps an actor; it outlives the agent
                agent_id                BIGINT,
                profile_id              INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                input_tokens            BIGINT        NOT NULL DEFAULT 0,
                output_tokens           BIGINT        NOT NULL DEFAULT 0,
                cache_read_tokens       BIGINT        NOT NULL DEFAULT 0,
                cache_write_tokens      BIGINT        NOT NULL DEFAULT 0,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (provider IN (\'anthropic\', \'google\', \'local\')),
                CHECK (key_source IN (\'workspace\', \'instance\', \'environment\', \'local\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_ai_usage_tenant ON ai_usage(tenant_id, created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS ai_usage');
    }
}
