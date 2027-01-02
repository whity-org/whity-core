<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Http\ReturnPath;

/**
 * Which page a sign-in may go back to (WHIT-2342). The cases are shared with
 * `web/__tests__/return-path.test.ts`, so the sign-in page and the server can't
 * come to disagree.
 */
final class ReturnPathTest extends TestCase
{
    /** @return array{kept: list<string>, refused: list<array{why: string, path: string}>} */
    private static function cases(): array
    {
        /** @var array{kept: list<string>, refused: list<array{why: string, path: string}>} $cases */
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/return-paths.json'), true);

        return $cases;
    }

    /** @return iterable<string, array{string}> */
    public static function kept(): iterable
    {
        foreach (self::cases()['kept'] as $path) {
            yield $path => [$path];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        foreach (self::cases()['refused'] as $case) {
            yield $case['why'] => [$case['path']];
        }
    }

    #[DataProvider('kept')]
    public function testAPageOnThisSiteIsKeptAsItWasAskedFor(string $path): void
    {
        self::assertSame($path, ReturnPath::clean($path));
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsNotKept(string $path): void
    {
        self::assertNull(ReturnPath::clean($path));
    }

    public function testNothingAskedForIsNothingKept(): void
    {
        self::assertNull(ReturnPath::clean(null));
    }
}
