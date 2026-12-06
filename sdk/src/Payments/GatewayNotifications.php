<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * Host service for a gateway that already has a notification address of its own
 * (SDK 1.193), so workspaces don't have to change it at their provider. Resolve
 * it with `\Whity\app(GatewayNotifications::class)`.
 *
 * A gateway without one needs nothing from here: core's own address
 * (`/api/webhooks/payments/{gateway}`) calls {@see PaymentGateway::receive()}.
 */
interface GatewayNotifications
{
    /**
     * Verify and apply a notification, exactly as core's own address does: core
     * calls the named gateway's {@see PaymentGateway::receive()} with it, so
     * nothing unverified can get in.
     *
     * @param array<string, string> $headers
     * @return bool whether it was about a payment core has; false leaves it to you
     * @throws PaymentGatewayException `unverified` when it isn't the provider's, and `unreachable` when it
     *     can't be applied yet: answer the provider with an error, so that it sends it again
     */
    public function received(int $tenantId, string $gateway, string $rawBody, array $headers): bool;
}
