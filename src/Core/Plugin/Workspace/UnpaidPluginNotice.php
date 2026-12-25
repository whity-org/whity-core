<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Workspace;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\PluginLoader;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\WorkspaceOwnership;

/**
 * What to say when somebody reaches for a paid plugin that is off in their
 * workspace because it is not paid for (WHIT-1960): a direct link to one of
 * its screens, or an AI app calling one of its tools. One sentence, the same
 * in both places.
 *
 * Null for everything else, so an unknown name stays unknown, and so does a
 * plugin the operator doesn't offer. Null too for whoever doesn't work
 * here. It names the plugin and never a price or
 * another workspace.
 */
final class UnpaidPluginNotice
{
    public function __construct(
        private readonly PluginLoader $plugins,
        private readonly CodePluginActivation $activation,
        private readonly RoleChecker $roles,
        private readonly PDO $db,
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
        if ($plugin === null || !$this->activation->isOffUnpaid($plugin, $tenantId) || !$this->worksHere($tenantId, $profileId)) {
            return null;
        }
        $arabic = $language === 'ar';
        $name = $this->plugins->getDisplayNames()[$plugin][$arabic ? 'ar' : 'en'] ?? $plugin;
        $trial = $this->activation->trialAvailable($plugin, $tenantId);
        // What Settings › Plugins asks for: to open it, to turn a plugin on (a
        // trial does that at once), and, with no trial left, to pay.
        $mayTurnOn = $this->may($profileId, CorePermissions::PLUGINS_READ, $tenantId)
            && $this->may($profileId, CorePermissions::PLUGINS_ENABLE, $tenantId)
            && ($trial || $this->may($profileId, CorePermissions::BILLING_PAY, $tenantId));
        if ($arabic) {
            $message = "«{$name}» إضافة مدفوعة، وهي متوقفة في مساحة العمل هذه. " . match (true) {
                $trial && $mayTurnOn => 'يمكنك تجربتها مجاناً من الإعدادات › الإضافات.',
                $trial => 'يمكن تجربتها مجاناً: اطلب من أحد مسؤولي مساحة العمل بدء التجربة من الإعدادات › الإضافات.',
                $mayTurnOn => 'يمكنك شراؤها من الإعدادات › الإضافات.',
                default => 'اطلب من أحد مسؤولي مساحة العمل شراءها من الإعدادات › الإضافات.',
            };
        } else {
            $message = "{$name} is a paid plugin, and it is off in this workspace. " . match (true) {
                $trial && $mayTurnOn => 'You can try it free in Settings › Plugins.',
                $trial => 'It can be tried free: ask an admin of this workspace to start the trial in Settings › Plugins.',
                $mayTurnOn => 'You can buy it in Settings › Plugins.',
                default => 'Ask an admin of this workspace to buy it in Settings › Plugins.',
            };
        }

        return ['plugin' => $name, 'message' => $message, 'mayTurnOn' => $mayTurnOn];
    }

    /** What a workspace pays for is not for its customers, guests or private people, such as a school's learners. */
    private function worksHere(int $tenantId, int $profileId): bool
    {
        return (new WorkspaceOwnership($this->db))->isStaff($tenantId, $profileId)
            && !PrivatePeople::includes($this->db, $profileId, $tenantId);
    }

    private function may(int $profileId, string $permission, int $tenantId): bool
    {
        return $this->roles->hasPermissionForProfile($profileId, $permission, $tenantId);
    }
}
