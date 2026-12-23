<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

use PDO;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Which of the operator's splash screens a workspace shows (WHIT-1804, design
 * section 52 §3; the owner, 23 December 2026).
 *
 * The one place this is decided. A `required` notice always shows, on every
 * plan. A workspace whose plan holds `splash.hide_news` turns each other kind
 * off or on by itself; without it every kind shows, and what it chose before is
 * kept for when the plan has it again.
 */
final class OperatorKinds
{
    /** Always shown: security, maintenance, changed terms or a payment problem. */
    public const REQUIRED = 'required';

    /** @var array<string, string> the kinds a workspace may turn off, each with its setting */
    public const SWITCHES = [
        'new' => SettingsRegistry::SPLASH_SHOW_NEW,
        'tips' => SettingsRegistry::SPLASH_SHOW_TIPS,
        'offers' => SettingsRegistry::SPLASH_SHOW_OFFERS,
    ];

    /** @var list<string> */
    public const ALL = [self::REQUIRED, 'new', 'tips', 'offers'];

    public function __construct(
        private readonly PDO $db,
        private readonly EntitlementService $entitlements,
        private readonly SettingsService $settings,
    ) {
    }

    public function mayChoose(int $tenantId): bool
    {
        return $tenantId !== Splashes::OPERATOR && $this->entitlements->isGranted($tenantId, EntitlementRegistry::SPLASH_HIDE_NEWS);
    }

    /** @return array<string, bool> kind => whether it shows here now */
    public function shows(int $tenantId): array
    {
        $chosen = $this->mayChoose($tenantId) ? $this->settings->effective($tenantId) : [];

        return array_map(static fn (string $key): bool => ($chosen[$key] ?? 'true') !== 'false', self::SWITCHES);
    }

    /**
     * @param array<array-key, mixed> $shows kind => whether to show it; what is left out stays
     * @throws SplashRefused
     */
    public function choose(int $tenantId, array $shows): void
    {
        if (!$this->mayChoose($tenantId)) {
            throw new SplashRefused('Your plan shows every kind. Choosing which ones to show comes with a paid plan.', 403);
        }
        foreach ($shows as $kind => $on) {
            if (!isset(self::SWITCHES[$kind]) || !is_bool($on)) {
                throw new SplashRefused('Some values need fixing.', 422, ['shows' => 'Give true or false for: ' . implode(', ', array_keys(self::SWITCHES)) . '.']);
            }
        }
        foreach ($shows as $kind => $on) {
            $this->settings->setTenant($tenantId, self::SWITCHES[$kind], $on ? 'true' : 'false');
        }
    }

    /**
     * For the operator: how many workspaces don't show each kind now. One whose
     * plan no longer lets it choose is not counted. Never which ones.
     *
     * @return array<string, int>
     */
    public function hiddenIn(): array
    {
        $keys = array_flip(self::SWITCHES);
        // @tenant-guard-ignore: system-tenant only, SplashesApiHandler asks for the operator alone; only totals leave this class
        $stmt = $this->db->prepare(
            "SELECT s.tenant_id, s.setting_key FROM tenant_settings s
               JOIN tenants t ON t.id = s.tenant_id AND t.lifecycle <> 'deleted'
              WHERE s.value = 'false' AND s.setting_key IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')'
        );
        $stmt->execute(array_keys($keys));
        $hidden = array_fill_keys(array_keys(self::SWITCHES), 0);
        $may = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tenantId = (int) $row['tenant_id'];
            if ($may[$tenantId] ??= $this->mayChoose($tenantId)) {
                $hidden[$keys[(string) $row['setting_key']]]++;
            }
        }

        return $hidden;
    }
}
