<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

use DateTimeImmutable;

/**
 * What a gateway made of a request (SDK 1.193). `gatewayRef` is the provider's
 * own id for it: core finds the payment by that id, and only by that id, when a
 * notification arrives.
 */
final class IntentResult
{
    /**
     * @param string|null $redirectUrl where to send the customer to pay
     * @param array<string, string> $instructions what the customer needs to pay by themselves, such as `alias` and `reference`
     * @param DateTimeImmutable|null $captureBy when a reservation runs out
     */
    public function __construct(
        public readonly string $gatewayRef,
        public readonly IntentState $state,
        public readonly ?string $redirectUrl = null,
        public readonly array $instructions = [],
        public readonly ?DateTimeImmutable $captureBy = null,
    ) {
        if ($gatewayRef === '' || strlen($gatewayRef) > 255) {
            throw new \InvalidArgumentException('A gateway gives every payment its own reference, up to 255 characters.');
        }
        if ($redirectUrl !== null && preg_match('#^https?://#i', $redirectUrl) !== 1) {
            throw new \InvalidArgumentException('The page to pay on needs an absolute URL.');
        }
        if (!in_array($state, [IntentState::RequiresAction, IntentState::Authorised, IntentState::Captured, IntentState::Failed], true)) {
            throw new \InvalidArgumentException('A new payment waits for the customer, is reserved, is taken, or failed.');
        }
    }
}
