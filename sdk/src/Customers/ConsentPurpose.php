<?php

declare(strict_types=1);

namespace Whity\Sdk\Customers;

/**
 * Something a plugin wants to use a customer's data for, that the customer
 * agrees to or not (SDK 1.220, design section 45 §5.4), such as sending them
 * offers from a loyalty programme across a platform's shops.
 *
 *     new ConsentPurpose(
 *         'loyalty.offers',
 *         ['en' => 'Offers from the loyalty programme', 'ar' => 'عروض برنامج الولاء'],
 *         ['en' => 'We send you offers that use your points.', 'ar' => 'نرسل لك عروضًا تستخدم نقاطك.'],
 *         '2027-01',
 *         ConsentPurpose::PLATFORM,
 *     );
 *
 * The customer turns it on or off under Account; check it with
 * {@see Consents::allows()} before every use. Changing the words means a new
 * `version`: what someone agreed to is kept with the version they read.
 */
final class ConsentPurpose
{
    /** Asked of the customer for each workspace they are a customer of. */
    public const WORKSPACE = 'workspace';
    /** Asked of the customer for each platform they are a customer on. */
    public const PLATFORM = 'platform';

    /**
     * @param string                        $key     `<your plugin's slug>.<name>`, such as `loyalty.offers`; never change it
     * @param array{en: string, ar: string} $label   what the customer turns on or off
     * @param array{en: string, ar: string} $text    what it means, in a sentence or two
     * @param string                        $version of the words, up to 40 characters
     * @param self::WORKSPACE|self::PLATFORM $scope  who the customer says yes to
     */
    public function __construct(
        private readonly string $key,
        private readonly array $label,
        private readonly array $text,
        public readonly string $version,
        public readonly string $scope = self::WORKSPACE,
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    /** @return array{en: string, ar: string} */
    public function label(): array
    {
        return $this->label;
    }

    /** @return array{en: string, ar: string} */
    public function text(): array
    {
        return $this->text;
    }
}
