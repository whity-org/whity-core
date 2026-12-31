<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every fixed code these handlers refuse with has words on the screens that call them (#3480). */
final class StructureRefusalWordsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function handlers(): iterable
    {
        foreach (['Away', 'Delegations', 'Ous', 'Persons', 'Relations'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('handlers')]
    public function testEveryCodeHasWords(string $name): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all("/'code' => '([a-z_]*[a-z])'/", (string) file_get_contents("{$root}/src/Api/{$name}ApiHandler.php"), $found);
        $words = (string) file_get_contents("{$root}/web/components/use-structure-refusal.ts");

        self::assertNotEmpty($found[1]);
        foreach (array_unique($found[1]) as $code) {
            self::assertStringContainsString("        {$code}: t('", $words, $code);
        }
    }
}
