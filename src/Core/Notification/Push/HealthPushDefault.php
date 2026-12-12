<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push;

use Whity\Core\Settings\SettingsRegistry;

/**
 * Clinics and other health workspaces keep what their phone pushes say off
 * Google and Apple from the start (WHIT-1607, owner 12 Dec 2026: "Yes, hide
 * by default").
 *
 * `notifications.push_show_content` is on for every other workspace. When a
 * health template is applied, the workspace gets it off, unless someone has
 * already chosen a value there; migration 444 did the same for the workspaces
 * that had applied one before. An admin can still turn it on in Settings.
 */
final class HealthPushDefault
{
    /**
     * The template keys of health work: Whity's own clinic template, and the
     * names a health template from another publisher is expected to use.
     */
    public const TEMPLATE_KEYS = ['clinic', 'dental', 'medical', 'health', 'pharmacy', 'physiotherapy', 'therapy'];

    public static function isHealthTemplate(string $templateKey): bool
    {
        return in_array($templateKey, self::TEMPLATE_KEYS, true);
    }

    /**
     * Turns phone push content off for a workspace that has no value of its
     * own yet. Returns whether it wrote one.
     */
    public static function hideIfUnchosen(\PDO $pdo, int $tenantId): bool
    {
        if ($tenantId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare(
            'INSERT INTO tenant_settings (tenant_id, setting_key, value, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT (tenant_id, setting_key) DO NOTHING'
        );
        $stmt->execute([$tenantId, SettingsRegistry::NOTIFICATIONS_PUSH_SHOW_CONTENT, 'false']);

        return $stmt->rowCount() > 0;
    }
}
