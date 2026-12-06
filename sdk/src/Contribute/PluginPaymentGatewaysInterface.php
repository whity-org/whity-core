<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Payments\PaymentGateway;

/**
 * A plugin that gives workspaces a way to take their customers' money (SDK
 * 1.193, design section 45 §7.1, register MK.12).
 *
 * Nothing is taken through a gateway until someone with `payments:settings`
 * turns it on for their workspace. A key another gateway already has is
 * refused, and `cash` is core's own.
 */
interface PluginPaymentGatewaysInterface
{
    /** @return list<PaymentGateway> */
    public function getPaymentGateways(): array;
}
