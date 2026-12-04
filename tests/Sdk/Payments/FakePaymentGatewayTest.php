<?php

declare(strict_types=1);

namespace Tests\Sdk\Payments;

use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Testing\FakePaymentGateway;
use Whity\Sdk\Testing\PaymentGatewayContractTestCase;

/** The fake keeps the promises a real gateway does (WHIT-1518, MK.32). */
final class FakePaymentGatewayTest extends PaymentGatewayContractTestCase
{
    protected function gateway(): PaymentGateway
    {
        return new FakePaymentGateway(workspaces: [$this->workspace()]);
    }

    protected function pay(PaymentGateway $gateway, IntentRef $intent): array
    {
        self::assertInstanceOf(FakePaymentGateway::class, $gateway);

        return $gateway->customerPays($intent->gatewayRef);
    }
}
