<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/** What became of a refund (SDK 1.193): the provider's reference for it, and whether it is done. */
final class RefundResult
{
    public function __construct(
        public readonly string $gatewayRef,
        public readonly RefundState $state = RefundState::Done,
    ) {
        if ($gatewayRef === '' || strlen($gatewayRef) > 255) {
            throw new \InvalidArgumentException('A gateway gives every refund its own reference, up to 255 characters.');
        }
    }
}
