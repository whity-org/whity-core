<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * Learning's own settings, read from the workspace's own values only
 * (design 57, section 7). An installation-wide value never turns learning,
 * names for AI apps or self-approval on in a workspace that didn't choose
 * it: a workspace that never set one gets the default.
 */
final class LearningSwitches
{
    private const DEFAULTS = [
        SettingsRegistry::LEARNING_ENABLED => 'false',
        SettingsRegistry::LEARNING_KEEP_MONTHS => '24',
        SettingsRegistry::LEARNING_AI_NAMES => 'false',
        SettingsRegistry::LEARNING_SELF_APPROVE => 'false',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{enabled: bool, keep_months: int, ai_names: bool, self_approve: bool} */
    public function of(int $tenantId): array
    {
        $v = (new TenantSettingsRepository($this->db))->valuesFor($tenantId, array_keys(self::DEFAULTS)) + self::DEFAULTS;
        $months = (int) $v[SettingsRegistry::LEARNING_KEEP_MONTHS];

        return [
            'enabled' => $v[SettingsRegistry::LEARNING_ENABLED] === 'true',
            'keep_months' => $months >= 3 && $months <= 60 ? $months : 24,
            'ai_names' => $v[SettingsRegistry::LEARNING_AI_NAMES] === 'true',
            'self_approve' => $v[SettingsRegistry::LEARNING_SELF_APPROVE] === 'true',
        ];
    }
}
