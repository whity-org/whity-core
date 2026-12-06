<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Sdk\JobInterface;

/**
 * What vendors pay their platforms, asked again once a day (WHIT-1519): see
 * {@see VendorBilling::sweep()}. Safe to run twice, and internal: never
 * API-submittable.
 */
final class VendorPaymentsJob implements JobInterface
{
    public const NAME = 'core.platform.vendor_payments';

    public function __construct(private readonly VendorBilling $billing)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{read: int, failed: int}
     */
    public function handle(array $payload): array
    {
        return $this->billing->sweep();
    }
}
