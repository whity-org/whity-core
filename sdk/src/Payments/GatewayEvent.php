<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

use DateTimeImmutable;

/**
 * One thing a provider told us, already verified (SDK 1.193).
 *
 * `id` is the provider's own id for the notification, the same each time it is
 * sent again: core acts on each id once in a workspace. When one notification
 * says two things, add to the id so that each has its own.
 *
 * About a payment, `state` is where it is now. About a refund, `refundRef` is
 * the provider's reference, `refundState` where it is, and `amountMinor` this
 * refund's amount, not the total given back.
 */
final class GatewayEvent
{
    private function __construct(
        public readonly string $id,
        public readonly string $gatewayRef,
        public readonly ?IntentState $state,
        public readonly ?int $amountMinor,
        public readonly ?string $currency,
        public readonly ?DateTimeImmutable $captureBy,
        public readonly ?string $refundRef,
        public readonly ?RefundState $refundState,
    ) {
        if ($id === '' || strlen($id) > 255 || $gatewayRef === '' || strlen($gatewayRef) > 255) {
            throw new \InvalidArgumentException('An event carries the provider\'s id for it and for the payment, up to 255 characters each.');
        }
    }

    public static function payment(
        string $id,
        string $gatewayRef,
        IntentState $state,
        ?int $amountMinor = null,
        ?string $currency = null,
        ?DateTimeImmutable $captureBy = null,
    ): self {
        self::check($state, $amountMinor, $currency);

        return new self($id, $gatewayRef, $state, $amountMinor, $currency, $captureBy, null, null);
    }

    public static function refund(string $id, string $gatewayRef, string $refundRef, int $amountMinor, string $currency, RefundState $state = RefundState::Done): self
    {
        if ($amountMinor <= 0 || $refundRef === '' || strlen($refundRef) > 255) {
            throw new \InvalidArgumentException('A refund has a reference, up to 255 characters, and an amount above nothing.');
        }

        return new self($id, $gatewayRef, null, $amountMinor, $currency, null, $refundRef, $state);
    }

    /** @internal */
    public static function check(IntentState $state, ?int $amountMinor, ?string $currency): void
    {
        if (in_array($state, [IntentState::PartlyRefunded, IntentState::Refunded], true)) {
            throw new \InvalidArgumentException('Core works out what was refunded from the refunds. Report each refund instead.');
        }
        if (in_array($state, [IntentState::Authorised, IntentState::Captured], true) && ($amountMinor === null || $currency === null)) {
            throw new \InvalidArgumentException('Say how much was reserved or taken, and in which currency.');
        }
    }
}
