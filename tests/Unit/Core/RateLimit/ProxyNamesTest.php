<?php

declare(strict_types=1);

namespace Tests\Unit\Core\RateLimit;

use PHPUnit\Framework\TestCase;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\ProxyNames;
use Whity\Sdk\Http\Request;

/** WHIT-1760: WHITY_TRUSTED_PROXIES by container name. */
final class ProxyNamesTest extends TestCase
{
    public function testOnlyRealNamesAreRead(): void
    {
        self::assertSame(['web', 'caddy.internal'], ProxyNames::parse(' web, 10.0.0.0/8, 172.18.0.4, 10.0.0, Caddy.internal, web/24, fe80::1, -x,'));
    }

    public function testANameHoldsItsAddressAndIsNotLookedUpEachTime(): void
    {
        $lookups = 0;
        $names = new ProxyNames(static function (string $name) use (&$lookups): array {
            ++$lookups;

            return $name === 'web' ? ['172.18.0.4'] : [];
        });

        self::assertTrue($names->hold('172.18.0.4', ['web'], 1000));
        self::assertTrue($names->hold('172.18.0.4', ['web'], 1059));
        self::assertSame(1, $lookups);
        self::assertTrue($names->hold('172.18.0.4', ['web'], 1060));
        self::assertSame(2, $lookups, 'asked again after a minute');
        self::assertFalse($names->hold('172.18.0.4', ['gone'], 1060));
    }

    public function testARecreatedContainerIsFoundAndAStrangerCannotForceLookups(): void
    {
        $address = '172.18.0.4';
        $lookups = 0;
        $names = new ProxyNames(static function () use (&$address, &$lookups): array {
            ++$lookups;

            return [$address];
        });
        self::assertTrue($names->hold('172.18.0.4', ['web'], 1000));

        $address = '172.18.0.9';
        self::assertFalse($names->hold('172.18.0.9', ['web'], 1004));
        self::assertTrue($names->hold('172.18.0.9', ['web'], 1005));
        self::assertFalse($names->hold('172.18.0.4', ['web'], 1006), 'the old address is no longer the proxy');
        self::assertSame(2, $lookups);
    }

    public function testClientIpBelievesANamedProxyAndNobodyElse(): void
    {
        $request = new Request('GET', '/api/v1/me', ['X-Whity-Client-Ip' => '203.0.113.7'], '');
        $env = [ClientIp::PROXIES_ENV => 'localhost'];

        self::assertSame('203.0.113.7', ClientIp::resolve($request, ['REMOTE_ADDR' => '127.0.0.1'], $env));
        self::assertSame('198.51.100.9', ClientIp::resolve($request, ['REMOTE_ADDR' => '198.51.100.9'], $env));
        self::assertTrue(ClientIp::trustsAddress('127.0.0.1', $env));
        self::assertFalse(ClientIp::trustsAddress('172.18.0.4', $env));
    }
}
