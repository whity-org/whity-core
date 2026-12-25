<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Whether staff ask a customer their name before they hand over a reward
 * (WHIT-1988). On unless the workspace turned it off. Adding stamps or points
 * never needs it. Only the workspace's own choice counts: an installation-wide
 * value never turns the check off for a workspace that didn't.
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
        $key = SettingsRegistry::LOYALTY_REDEEM_CHECK;

        return in_array($key, $this->settings->overriddenKeys($tenantId), true) && $this->settings->effective($tenantId)[$key] === self::OFF ? self::OFF : self::NAME;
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

    /**
     * Keep in the activity log who said the name matches, once per reward.
     *
     * @param array{account: array<string, mixed>, entry: array<string, mixed>, repeated: bool} $written
     */
    public static function record(?AuditLoggerInterface $audit, int $tenantId, ?int $actor, mixed $checked, array $written): void
    {
        if ($checked !== self::NAME || $written['repeated']) {
            return;
        }
        $audit?->record('loyalty.name_check.done', [
            'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'loyalty_account', 'target_id' => $written['account']['id'],
            'metadata' => ['name' => $written['account']['contact']['name'], 'entry_id' => $written['entry']['id'], 'points' => $written['entry']['points']],
        ]);
    }

    /** The last 3 digits of a mobile, for the person at the counter; empty without a mobile. */
    public static function mobileEnd(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';

        return strlen($digits) < 6 ? '' : substr($digits, -3);
    }
}
