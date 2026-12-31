<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Accounting;

use PHPUnit\Framework\TestCase;
use Whity\Core\Accounting\AccountingRejectedException;

final class AccountingRejectedExceptionTest extends TestCase
{
    /** `why` is for the reader; what plugins and core act on stays as it was (#3480). */
    public function testAReasonForTheReaderLeavesTheCodeAndTheFieldAlone(): void
    {
        $refusal = AccountingRejectedException::coded('period_closed', 'The books are locked', 409, 'date')
            ->because('books_locked', ['date' => '2026-03-31', 'code' => 'other', 'field' => 'other']);

        self::assertSame('The books are locked', $refusal->clientMessage);
        self::assertSame(409, $refusal->status);
        self::assertSame(['code' => 'period_closed', 'field' => 'date', 'why' => 'books_locked', 'date' => '2026-03-31'], $refusal->extra);
    }

    /** Every reason the books give has words on the screen. */
    public function testEveryReasonHasWords(): void
    {
        $root = dirname(__DIR__, 4);
        $words = (string) file_get_contents($root . '/web/components/money/use-accounting-error-text.ts');
        $reasons = [];
        foreach (glob($root . '/src/Core/Accounting/*.php') ?: [] as $file) {
            preg_match_all("/->because\\('([a-z_]+)'/", (string) file_get_contents($file), $found);
            array_push($reasons, ...$found[1]);
        }

        self::assertGreaterThan(80, count(array_unique($reasons)));
        foreach (array_unique($reasons) as $reason) {
            self::assertStringContainsString("        {$reason}: t('money.refused.", $words, $reason);
        }
    }
}
