<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use PDO;
use Whity\Core\Crm\DealViewer;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Who sees which CRM rows in the feed: the same rule as the Sales screens
 * (design section 42 §10.1, CR.16; WHIT-1554). With `crm.own_deals_only` off,
 * `deals:read` sees every deal and `leads:read` every lead. With it on, a
 * person without `deals:manage` sees the deals they own or have a next step
 * on, and the leads they own.
 */
final class CrmVisibility
{
    /** @param callable(string, int|null=): bool $hasPermission */
    public static function viewer(PDO $pdo, int $tenantId, int $callerId, callable $hasPermission): DealViewer
    {
        $canManage = $hasPermission(CorePermissions::DEALS_MANAGE);

        return DealViewer::person($callerId, !$canManage && self::ownDealsOnly($pdo, $tenantId), $canManage);
    }

    private static function ownDealsOnly(PDO $pdo, int $tenantId): bool
    {
        $stmt = $pdo->prepare('SELECT value FROM tenant_settings WHERE tenant_id = :tenant_id AND setting_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => SettingsRegistry::CRM_OWN_DEALS_ONLY]);

        return $stmt->fetchColumn() === 'true';
    }
}
