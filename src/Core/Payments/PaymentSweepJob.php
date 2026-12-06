<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Closure;
use Whity\Sdk\JobInterface;

/**
 * Every five minutes: finish the payments nobody is waiting for (WHIT-1518,
 * {@see PaymentIntents::sweep()}). Internal: only `schedule:run` queues it.
 */
final class PaymentSweepJob implements JobInterface
{
    public const NAME = 'core.payments.sweep';

    /** @param Closure(): PaymentIntents $payments with the gateways plugins add */
    public function __construct(private readonly Closure $payments)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['looked_at' => ($this->payments)()->sweep()];
    }
}
