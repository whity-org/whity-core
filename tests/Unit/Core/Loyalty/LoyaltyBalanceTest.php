<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Loyalty;

use PHPUnit\Framework\TestCase;
use Whity\Core\Loyalty\LoyaltyBalance;

/** What a ledger adds up to (WHIT-1522): which points go first, and what expires. */
final class LoyaltyBalanceTest extends TestCase
{
    private const NOW = '2026-12-10 12:00:00';
    private const JAN = '2027-01-01 00:00:00';
    private const FEB = '2027-02-01 00:00:00';
    private const PAST = '2026-12-10 12:00:00';

    public function testNothingIsNothing(): void
    {
        $this->assertHas([0, 0, 0, null, 0], []);
    }

    public function testWhatExpiresFirstIsUsedFirst(): void
    {
        // 5 until February, 5 for ever, 5 until January; a reward for 7.
        $this->assertHas([8, 15, 0, self::FEB, 3], [['earn', 5, self::FEB], ['earn', 5], ['earn', 5, self::JAN], ['redeem', -7]]);
    }

    public function testTwoThatExpireTogetherAreCountedTogether(): void
    {
        $this->assertHas([9, 9, 0, self::JAN, 5], [['earn', 2, self::JAN], ['earn', 4, self::FEB], ['earn', 3, self::JAN]]);
    }

    public function testWhatIsPastItsLastDayIsLeftOutUntilItIsWritten(): void
    {
        $this->assertHas([4, 10, 6, null, 0], [['earn', 6, self::PAST], ['earn', 4]]);
        $this->assertHas([4, 10, 0, null, 0], [['earn', 6, self::PAST], ['earn', 4], ['expire', -6]]);
    }

    public function testUsingThemBeforeTheyExpireLeavesNothingToExpire(): void
    {
        $this->assertHas([4, 10, 0, null, 0], [['earn', 6, self::PAST], ['earn', 4], ['redeem', -6]]);
    }

    public function testUndoingARewardGivesBackWhatItTookWithItsLastDay(): void
    {
        $this->assertHas([10, 10, 0, self::JAN, 6], [['earn', 6, self::JAN], ['earn', 4], ['redeem', -8], ['reverse', 8, null, 3]]);
        // It had run out meanwhile, so it runs out again.
        $this->assertHas([4, 10, 6, null, 0], [['earn', 6, self::PAST], ['earn', 4], ['redeem', -8], ['reverse', 8, null, 3]]);
    }

    public function testUndoingAnEarnTakesBackThoseFirstAndLowersTheTier(): void
    {
        $this->assertHas([5, 5, 0, self::JAN, 5], [['earn', 5, self::JAN], ['earn', 3], ['reverse', -3, null, 2]]);
        // Some were used: the rest comes from the others.
        $this->assertHas([2, 5, 0, null, 0], [['earn', 5], ['earn', 3, self::JAN], ['redeem', -3], ['reverse', -3, null, 2]]);
    }

    public function testACorrectionCountsForTheBalanceAndNotForTheTier(): void
    {
        $this->assertHas([12, 5, 0, null, 0], [['earn', 5], ['adjust', 10], ['adjust', -3]]);
        $this->assertHas([5, 5, 0, null, 0], [['earn', 5], ['adjust', 10], ['reverse', -10, null, 2]]);
        $this->assertHas([5, 5, 0, null, 0], [['earn', 5], ['adjust', -2], ['reverse', 2, null, 2]]);
    }

    public function testAnEntryThatPartlyExpiredIsKnown(): void
    {
        $has = LoyaltyBalance::of(self::entries([['earn', 6, self::PAST], ['earn', 4], ['redeem', -2], ['expire', -4]]), self::NOW);
        self::assertTrue($has->partlyExpired(1));
        self::assertFalse($has->partlyExpired(2));
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: ?string, 4: int} $expected balance, lifetime, due, next day, how many then
     * @param list<array{0: string, 1: int, 2?: ?string, 3?: int}> $entries
     */
    private function assertHas(array $expected, array $entries): void
    {
        $has = LoyaltyBalance::of(self::entries($entries), self::NOW);
        self::assertSame($expected, [$has->balance, $has->lifetime, $has->due, $has->nextExpiresAt, $has->nextExpires]);
    }

    /**
     * @param list<array{0: string, 1: int, 2?: ?string, 3?: int}> $entries
     * @return list<array{id: int, kind: string, points: int, expires_at: ?string, reverses_entry_id: ?int}>
     */
    private static function entries(array $entries): array
    {
        $out = [];
        foreach ($entries as $i => $e) {
            $out[] = ['id' => $i + 1, 'kind' => $e[0], 'points' => $e[1], 'expires_at' => $e[2] ?? null, 'reverses_entry_id' => $e[3] ?? null];
        }

        return $out;
    }
}
