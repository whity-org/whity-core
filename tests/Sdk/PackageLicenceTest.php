<?php

declare(strict_types=1);

namespace Tests\Sdk;

use PHPUnit\Framework\TestCase;

/** An MIT package carries the licence's text: the repository's own is another one (#3557). */
final class PackageLicenceTest extends TestCase
{
    public function testEveryMitPackageShipsTheLicenceText(): void
    {
        $root = dirname(__DIR__, 2);
        $text = self::read($root . '/sdk/LICENSE');
        $mit  = 0;

        foreach (glob($root . '/packages/*/package.json') ?: [] as $file) {
            $package = json_decode(self::read($file), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($package) || ($package['license'] ?? null) !== 'MIT') {
                continue;
            }
            $mit++;
            self::assertFileExists(dirname($file) . '/LICENSE', 'Copy sdk/LICENSE next to ' . $file);
            self::assertSame($text, self::read(dirname($file) . '/LICENSE'), $file);
        }

        self::assertGreaterThan(0, $mit);
    }

    private static function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($path));
    }
}
