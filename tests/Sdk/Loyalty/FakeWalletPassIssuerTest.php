<?php

declare(strict_types=1);

namespace Tests\Sdk\Loyalty;

use Whity\Sdk\Loyalty\WalletPassIssuer;
use Whity\Sdk\Testing\FakeWalletPassIssuer;
use Whity\Sdk\Testing\WalletPassIssuerContractTestCase;

/** The wallet tests use keeps the promises a real one must (SDK 1.198). */
final class FakeWalletPassIssuerTest extends WalletPassIssuerContractTestCase
{
    protected function issuer(): WalletPassIssuer
    {
        return new FakeWalletPassIssuer([$this->workspace() => [WalletPassIssuer::APPLE, WalletPassIssuer::GOOGLE]]);
    }

    protected function shownBalance(WalletPassIssuer $issuer, int $tenantId, string $passId, string $wallet): ?int
    {
        self::assertInstanceOf(FakeWalletPassIssuer::class, $issuer);

        return $issuer->shown($tenantId, $passId, $wallet)?->balance;
    }
}
