<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Whity\Sdk\Payments\GatewayNotifications;

/** The SDK's {@see GatewayNotifications} host service (SDK 1.193). */
final class HostGatewayNotifications implements GatewayNotifications
{
    public function __construct(private readonly PaymentIntents $payments)
    {
    }

    public function received(int $tenantId, string $gateway, string $rawBody, array $headers): bool
    {
        return $this->payments->receive($tenantId, $gateway, $rawBody, $headers);
    }
}
