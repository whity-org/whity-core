<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Workspace;

use Whity\Auth\RoleChecker;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\CorePermissions;

/**
 * What to say when somebody reaches for a paid plugin that is off in their
 * workspace because it is not paid for (WHIT-1960): a direct link to one of
 * its screens, or an AI app calling one of its tools. One sentence, the same
 * in both places.
 *
 * Null for everything else, so an unknown name stays unknown, and so does a
 * plugin the operator doesn't offer. It names the plugin and never a price or
 * another workspace.
 */
final class UnpaidPluginNotice
{
    public function __construct(
        private readonly PluginLoader $plugins,
        private readonly CodePluginActivation $activation,
        private readonly RoleChecker $roles,
    ) {
    }

    /** @return array{plugin: string, message: string, mayTurnOn: bool}|null */
    public function forToolset(?string $toolset, int $tenantId, int $profileId, string $language): ?array
    {
        return $this->of($this->plugins->pluginOfToolset($toolset), $tenantId, $profileId, $language);
    }

    /** @return array{plugin: string, message: string, mayTurnOn: bool}|null */
    public function forFeature(string $featureId, int $tenantId, int $profileId, string $language): ?array
    {
        return $this->of($this->plugins->pluginOfFeature($featureId), $tenantId, $profileId, $language);
    }

    /** @return array{plugin: string, message: string, mayTurnOn: bool}|null */
    private function of(?string $plugin, int $tenantId, int $profileId, string $language): ?array
    {
        if ($plugin === null || !$this->activation->isOffUnpaid($plugin, $tenantId)) {
            return null;
        }
        $arabic = $language === 'ar';
        $name = $this->plugins->getDisplayNames()[$plugin][$arabic ? 'ar' : 'en'] ?? $plugin;
        $mayPay = $this->roles->hasPermissionForProfile($profileId, CorePermissions::BILLING_PAY, $tenantId);
        $message = $arabic
            ? "«{$name}» إضافة مدفوعة، وهي متوقفة في مساحة العمل هذه لأنها غير مدفوعة. "
                . ($mayPay ? 'يمكنك تشغيلها من الإعدادات › الإضافات.' : 'اطلب ممن يدير الفوترة في مساحة العمل تشغيلها من الإعدادات › الإضافات.')
            : "{$name} is a paid plugin, and it is off in this workspace because it is not paid for. "
                . ($mayPay ? 'You can turn it on in Settings › Plugins.' : 'Ask someone who manages billing in this workspace to turn it on in Settings › Plugins.');

        return ['plugin' => $name, 'message' => $message, 'mayTurnOn' => $mayPay];
    }
}
