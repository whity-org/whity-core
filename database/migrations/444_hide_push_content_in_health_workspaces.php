<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Workspaces that applied a health template (the clinic template, or another
 * publisher's dental, medical, health, pharmacy, physiotherapy or therapy
 * template) stop showing what their phone pushes are about (WHIT-1607, owner
 * 12 Dec 2026). Each gets `notifications.push_show_content` = false, unless it
 * already has a value of its own. New ones get it when the template is
 * applied ({@see \Whity\Core\Notification\Push\HealthPushDefault}).
 *
 * Idempotent: a workspace that has a value keeps it. Down removes only the
 * rows that still say false for these workspaces, which brings back the
 * default (on).
 */
final class HidePushContentInHealthWorkspaces
{
    private const KEYS = "'clinic', 'dental', 'medical', 'health', 'pharmacy', 'physiotherapy', 'therapy'";

    public static function up(Database $db): void
    {
        $db->exec(
            "INSERT INTO tenant_settings (tenant_id, setting_key, value, updated_at)
             SELECT DISTINCT r.tenant_id, 'notifications.push_show_content', 'false', CURRENT_TIMESTAMP
             FROM workspace_template_runs r
             WHERE r.tenant_id > 0 AND r.template_key IN (" . self::KEYS . ")
             ON CONFLICT (tenant_id, setting_key) DO NOTHING"
        );
    }

    public static function down(Database $db): void
    {
        $db->exec(
            "DELETE FROM tenant_settings
             WHERE setting_key = 'notifications.push_show_content' AND value = 'false'
               AND tenant_id IN (SELECT tenant_id FROM workspace_template_runs WHERE template_key IN (" . self::KEYS . '))'
        );
    }
}
