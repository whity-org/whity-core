<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

/**
 * WHIT-1834: the app wires every handler that serves customers without a
 * permission to the one check that takes the web's cookie or an app's token.
 * The handlers' own tests bring their check with them, so a cookie-only one
 * put back here would pass them all.
 */
final class CustomerRoutesTakeBothSessionsTest extends TestCase
{
    public function testTheAppGivesEachOneTheSharedCheck(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');

        foreach (['Whity\Api\CustomerAreaApiHandler', 'Whity\Api\MeCustomerApiHandler', 'Whity\Core\Calendar\BookingVisitor'] as $class) {
            self::assertMatchesRegularExpression('#new \\\\' . preg_quote($class, '#') . '\(\s*\$requestSession->claims\(\.\.\.\),#', $index, $class);
        }
        self::assertDoesNotMatchRegularExpression('#fn \(\)[^=]*=> \$tokenValidator->validateAccessToken\(\)#', $index, 'a check that reads the cookie alone');
    }
}
