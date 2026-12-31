<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\TestCase;

/** #3480: every reason an undo is refused for has words in the reader's language. */
final class UndoRefusalWordsTest extends TestCase
{
    public function testTheScreensHaveWordsForEveryUndoRefusal(): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all("/'code' => '([a-z_]+)'/", (string) file_get_contents($root . '/src/Api/AgentActionsApiHandler.php'), $found);
        $codes = array_unique($found[1]);
        self::assertGreaterThan(5, count($codes));

        $words = (string) file_get_contents($root . '/web/components/agents/use-proposal-refusal.ts');
        foreach ($codes as $code) {
            self::assertStringContainsString("    {$code}: t('proposalRefused.", $words, $code);
        }
    }
}
