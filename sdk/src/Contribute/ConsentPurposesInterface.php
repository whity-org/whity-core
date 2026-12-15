<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Uses of a customer's data a plugin asks them to agree to (SDK 1.220, design
 * section 45 §5.4).
 *
 * ```php
 * public function getConsentPurposes(): array
 * {
 *     return [new ConsentPurpose('loyalty.offers',
 *         ['en' => 'Offers from the loyalty programme', 'ar' => 'عروض برنامج الولاء'],
 *         ['en' => 'We send you offers that use your points.', 'ar' => 'نرسل لك عروضًا تستخدم نقاطك.'],
 *         '2027-01', ConsentPurpose::PLATFORM)];
 * }
 * ```
 *
 * A customer sees each one under Account › Privacy, for every workspace (or
 * platform) where the plugin is on, and turns it on or off. A key starts with
 * your plugin's name ({@see \Whity\Sdk\PluginNamespace::slug()}) and a dot;
 * one with another key, or without English and Arabic words, is dropped with a
 * logged reason. Check the answer with {@see \Whity\Sdk\Customers\Consents}
 * before every use: declaring a purpose allows nothing by itself.
 */
interface ConsentPurposesInterface
{
    /** @return list<\Whity\Sdk\Customers\ConsentPurpose> */
    public function getConsentPurposes(): array;
}
