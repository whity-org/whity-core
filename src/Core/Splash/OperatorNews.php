<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * May a workspace turn the operator's news off, and has it? (WHIT-1802, SP.9)
 *
 * The one place this is decided: it may when its plan holds `splash.hide_news`,
 * and it is off when it may and chose to. A plan that no longer holds it shows
 * the news again and keeps the choice. The operator's `service` splashes, what
 * people need to know, are never turned off. The owner has not confirmed the
 * rule yet; a different answer changes {@see self::mayHide()} and nothing else.
 */
final class OperatorNews
{
    public function __construct(private readonly EntitlementService $entitlements, private readonly SettingsService $settings)
    {
    }

    public function mayHide(int $tenantId): bool
    {
        return $tenantId !== Splashes::OPERATOR && $this->entitlements->isGranted($tenantId, EntitlementRegistry::SPLASH_HIDE_NEWS);
    }

    public function isHidden(int $tenantId): bool
    {
        return ($this->settings->effective($tenantId)[SettingsRegistry::SPLASH_HIDE_NEWS] ?? 'false') === 'true' && $this->mayHide($tenantId);
    }

    /** @throws SplashRefused */
    public function set(int $tenantId, bool $hidden): void
    {
        if ($hidden && !$this->mayHide($tenantId)) {
            throw new SplashRefused('Your plan does not include turning off news from the operator.', 403);
        }
        $this->settings->setTenant($tenantId, SettingsRegistry::SPLASH_HIDE_NEWS, $hidden ? 'true' : 'false');
    }
}
