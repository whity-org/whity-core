<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Rules a plugin adds to every platform (SDK 1.198, WHIT-1519, design section 45
 * §4.3): typed, with a default, set by the platform's owner beside core's.
 *
 * ```php
 * public function getPlatformRules(): array
 * {
 *     return [new PlatformRule('delivery.base_fee_minor', PlatformRule::INT, 250,
 *         ['en' => 'Delivery fee', 'ar' => 'رسوم التوصيل'], min: 0, unit: 'money')];
 * }
 * ```
 *
 * A key starts with your plugin's name ({@see \Whity\Sdk\PluginNamespace::slug()})
 * and a dot. Read a value with {@see \Whity\Sdk\Platform\Platforms::rule()}. A
 * change is kept with the moment it counts from, so what a rule was last month
 * can still be read. Another plugin's key, or core's, is dropped with a logged
 * reason.
 */
interface PlatformRulesInterface
{
    /** @return list<\Whity\Sdk\Platform\PlatformRule> */
    public function getPlatformRules(): array;
}
