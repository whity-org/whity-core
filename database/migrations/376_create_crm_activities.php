<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateCrmActivities — what people do with a customer (WHIT-1455, design
 * section 42 §8, register CR.22-CR.23).
 *
 * - `crm_activities`: a note, a call, an email, a meeting or a task, on a deal
 *   or a contact (or a lead, from P4, which adds its foreign key). Done
 *   (`occurred_at`) or planned (`due_at`, an assignee, no `done_at` yet).
 *   A call keeps its direction, outcome and length; a meeting may name its
 *   calendar booking; a task names its Taskaat task. `mentions` is the JSON
 *   list of people the text mentions. Notes are edited by their author
 *   (`edited_at`) and deleted softly (`deleted_at`), so the timeline can say
 *   "Note deleted".
 *
 * The timeline also reads moves, quotes, invoices and bookings where they
 * are; nothing is copied here.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateCrmActivities
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_activities (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id)   ON DELETE CASCADE,
                kind                    VARCHAR(40)   NOT NULL,
                deal_id                 INTEGER                REFERENCES crm_deals(id) ON DELETE CASCADE,
                contact_id              INTEGER                REFERENCES contacts(id)  ON DELETE CASCADE,
                -- @reference-lint-ignore: crm_leads arrives with the leads phase (P4), which adds this foreign key
                lead_id                 INTEGER,
                subject                 VARCHAR(200)  NOT NULL DEFAULT \'\',
                body                    TEXT          NOT NULL DEFAULT \'\',
                outcome                 VARCHAR(20)   NOT NULL DEFAULT \'\',
                direction               VARCHAR(3)    NOT NULL DEFAULT \'\',
                duration_minutes        INTEGER,
                occurred_at             TIMESTAMP,
                due_at                  TIMESTAMP,
                done_at                 TIMESTAMP,
                assignee_profile_id     INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                booking_id              INTEGER                REFERENCES calendar_bookings(id) ON DELETE SET NULL,
                taskaat_task_ref        VARCHAR(128),
                mentions                TEXT          NOT NULL DEFAULT \'[]\',
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                edited_at               TIMESTAMP,
                deleted_at              TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_activities_deal ON crm_activities(tenant_id, deal_id, occurred_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_activities_contact ON crm_activities(tenant_id, contact_id, occurred_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_activities_assignee ON crm_activities(tenant_id, assignee_profile_id, done_at, due_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS crm_activities');
    }
}
