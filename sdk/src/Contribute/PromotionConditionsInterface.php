<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Promotions\PromotionCondition;

/**
 * Conditions a plugin adds to promotions (SDK 1.197, WHIT-1520, design section
 * 45 §6.6).
 *
 * Implement it on the plugin's main class. A condition whose key doesn't start
 * with the plugin's slug is dropped with a logged reason. While the plugin is
 * off, a promotion that asks for its condition applies to nobody.
 */
interface PromotionConditionsInterface
{
    /** @return list<PromotionCondition> */
    public function getPromotionConditions(): array;
}
