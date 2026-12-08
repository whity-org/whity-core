<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * A coupon to give one customer, for something that happened in your plugin
 * or a core feature: a referral, an apology, a birthday (SDK 1.203, WHIT-1552).
 * Hand it to {@see CouponIssuer::issue()}.
 *
 * THE SOURCE makes it once: `(sourceType, sourceId)` is what earned it, in
 * your namespace, such as `referrals.attribution` and its id. Issuing for the
 * same source again gives back the coupon already made, whatever else differs.
 *
 * Exactly one of `percentBp` and `amountMinor`. It is used like any coupon
 * with a code, by its customer only, on what the workspace sells.
 */
final class NewCoupon
{
    /** The longest a coupon may run. */
    public const MAX_DAYS = 3_660;

    /**
     * @param int $profileId who it is for: a customer or member of the workspace
     * @param string $sourceType what earned it, in your namespace: `referrals.attribution`
     * @param int $sourceId its id
     * @param array<string, string> $name what the customer reads, by language: `['en' => 'Thanks for the friend', 'ar' => '…']`
     * @param int|null $percentBp hundredths of a percent: 1000 is 10%
     * @param int|null $amountMinor in `currency`
     * @param string|null $currency of `amountMinor`; the workspace's when null
     * @param \DateTimeImmutable|null $expiresAt the first moment it no longer counts; null never ends
     * @param bool $singleUse used once, then gone; otherwise until it ends or is revoked
     * @param int|null $minSubtotalMinor what the goods must come to at least, in the coupon's currency
     * @param string|null $codePrefix up to 10 letters and digits the code starts with: `FRIEND` gives `FRIEND-7KQ2MX9D`
     */
    public function __construct(
        public readonly int $profileId,
        public readonly string $sourceType,
        public readonly int $sourceId,
        public readonly array $name,
        public readonly ?int $percentBp = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?\DateTimeImmutable $expiresAt = null,
        public readonly bool $singleUse = true,
        public readonly ?int $minSubtotalMinor = null,
        public readonly ?string $codePrefix = null,
    ) {
        if ($profileId <= 0 || $sourceId <= 0) {
            throw new \InvalidArgumentException('A coupon is for a person, and comes from something with an id');
        }
        if (!self::isSourceType($sourceType)) {
            throw new \InvalidArgumentException('The source is a type such as referrals.attribution');
        }
        if (($percentBp === null) === ($amountMinor === null)) {
            throw new \InvalidArgumentException('Say how much comes off: a percentage or an amount, not both');
        }
        if ($percentBp !== null && ($percentBp < 1 || $percentBp > 10_000)) {
            throw new \InvalidArgumentException('A percentage is between 1 (0.01%) and 10000 (100%)');
        }
        if (($amountMinor !== null && $amountMinor < 1) || ($minSubtotalMinor !== null && $minSubtotalMinor < 1)) {
            throw new \InvalidArgumentException('An amount is more than nothing');
        }
        if ($currency !== null && preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('A currency is three capital letters, such as USD');
        }
        if ($codePrefix !== null && preg_match('/^[A-Z0-9]{1,10}$/D', $codePrefix) !== 1) {
            throw new \InvalidArgumentException('A code prefix is 1 to 10 capital letters and digits');
        }
        // Looked at as it came: a plugin's array may not be what its PHPDoc says.
        /** @var array<mixed> $given */
        $given = $name;
        $names = array_filter($given, static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v) && trim($v) !== '' && mb_strlen($v) <= 100, ARRAY_FILTER_USE_BOTH);
        if ($names === [] || count($names) !== count($given)) {
            throw new \InvalidArgumentException('A coupon has a name of up to 100 characters in at least one language');
        }
    }

    /** `plugin.thing` or a core feature's `thing`, as what was bought is named. */
    public static function isSourceType(string $type): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,29}(\.[a-z][a-z0-9_]{0,29})?$/D', $type) === 1;
    }
}
