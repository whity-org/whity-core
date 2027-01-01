<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateProblemReports: "Report a problem" (WHIT-2180).
 *
 * - `problem_reports`: what a person, or a visitor of a workspace's public page,
 *   said went wrong. `number` counts within the workspace (P-1041 is 1041).
 *   `page`, `doing` and `steps` hold route patterns and keys of Whity's own
 *   texts, never what was on the screen. `passed_on_*` is set once an admin
 *   lets the platform administrators read it; `passed_on_picture` says whether
 *   the picture went along.
 * - `problem_report_answers`: the thread. `from_team` is false for what the
 *   person who reported it wrote back.
 * - `problem_reports:manage`, granted to the roles that run the workspace
 *   (`settings:write`), never to a role that is private to somebody.
 *
 * Idempotent and reversible.
 */
final class CreateProblemReports
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS problem_reports (
                id                   BIGSERIAL     PRIMARY KEY,
                tenant_id            INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number               INTEGER       NOT NULL,
                status               VARCHAR(10)   NOT NULL DEFAULT 'new',
                reporter_profile_id  INTEGER       REFERENCES profiles(id) ON DELETE CASCADE,
                reporter_email       VARCHAR(254),
                words                TEXT          NOT NULL DEFAULT '',
                language             VARCHAR(2)    NOT NULL,
                page                 VARCHAR(200),
                doing                VARCHAR(200),
                steps                TEXT          NOT NULL DEFAULT '[]',
                browser              VARCHAR(40),
                device               VARCHAR(40),
                screen_width         INTEGER,
                screen_height        INTEGER,
                app_version          VARCHAR(20),
                picture_file_id      BIGINT        REFERENCES stored_files(id) ON DELETE SET NULL,
                passed_on_at         TIMESTAMP,
                passed_on_by         INTEGER       REFERENCES profiles(id) ON DELETE SET NULL,
                passed_on_picture    BOOLEAN       NOT NULL DEFAULT FALSE,
                created_at           TIMESTAMP     NOT NULL,
                closed_at            TIMESTAMP,
                CONSTRAINT problem_reports_status_check CHECK (status IN ('new', 'looking', 'closed'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS problem_reports_number_unique ON problem_reports (tenant_id, number)');
        $db->exec('CREATE INDEX IF NOT EXISTS problem_reports_tenant_status_idx ON problem_reports (tenant_id, status, created_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS problem_reports_reporter_idx ON problem_reports (reporter_profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS problem_reports_passed_on_idx ON problem_reports (passed_on_at)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS problem_report_answers (
                id                 BIGSERIAL  PRIMARY KEY,
                tenant_id          INTEGER    NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                report_id          BIGINT     NOT NULL REFERENCES problem_reports(id) ON DELETE CASCADE,
                author_profile_id  INTEGER    REFERENCES profiles(id) ON DELETE SET NULL,
                from_team          BOOLEAN    NOT NULL,
                body               TEXT       NOT NULL,
                created_at         TIMESTAMP  NOT NULL
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS problem_report_answers_report_idx ON problem_report_answers (tenant_id, report_id)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, NOW())
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::PROBLEM_REPORTS_MANAGE, ':description' => 'Read and answer the problems people report']
        );
        $db->query(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT rp.role_id, added.id, NOW()
               FROM role_permissions rp
               JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
               JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
               JOIN permissions added ON added.name = :name
              WHERE NOT EXISTS (
                    SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id
              )',
            [':audience' => CorePermissions::SETTINGS_WRITE, ':name' => CorePermissions::PROBLEM_REPORTS_MANAGE]
        );
    }

    public static function down(Database $db): void
    {
        $name = [':name' => CorePermissions::PROBLEM_REPORTS_MANAGE];
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', $name);
        $db->query('DELETE FROM permissions WHERE name = :name', $name);
        $db->exec('DROP TABLE IF EXISTS problem_report_answers');
        $db->exec('DROP TABLE IF EXISTS problem_reports');
    }
}
