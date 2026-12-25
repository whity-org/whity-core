<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Whether staff ask a customer their name before they hand over a reward
 * (WHIT-1988). On unless the workspace turned it off. Adding stamps or points
 * never needs it.
 */
final class RedeemCheck
{
    public const NAME = 'name';
    public const OFF = 'off';

    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** {@see self::NAME} or {@see self::OFF} */
    public function get(int $tenantId): string
    {
        return ($this->settings->effective($tenantId)[SettingsRegistry::LOYALTY_REDEEM_CHECK] ?? self::NAME) === self::OFF ? self::OFF : self::NAME;
    }

    public function asksName(int $tenantId): bool
    {
        return $this->get($tenantId) !== self::OFF;
    }

    /** Whether that changed anything. */
    public function set(int $tenantId, mixed $check): bool
    {
        if ($check !== self::NAME && $check !== self::OFF) {
            throw LoyaltyRejectedException::field('redeem_check', 'redeem_check is "name" or "off"');
        }
        if ($check === $this->get($tenantId)) {
            return false;
        }
        $this->settings->setTenant($tenantId, SettingsRegistry::LOYALTY_REDEEM_CHECK, $check);

        return true;
    }

    /** The last 3 digits of a mobile, for the person at the counter; empty without a mobile. */
    public static function mobileEnd(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';

        return strlen($digits) < 6 ? '' : substr($digits, -3);
    }
}
