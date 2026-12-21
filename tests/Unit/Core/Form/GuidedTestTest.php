<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Form;

use PHPUnit\Framework\TestCase;
use Whity\Core\Form\GuidedResults;
use Whity\Core\Form\GuidedRunReport;
use Whity\Core\Form\GuidedRuns;

/** How people are split between the two versions, and when a difference may be claimed (WHIT-1707). */
final class GuidedTestTest extends TestCase
{
    /** @return list<string> */
    private static function assign(int $share, int $people): array
    {
        $guided = 0;
        $given = [];
        for ($i = 0; $i < $people; $i++) {
            $version = GuidedRuns::pick($share, $guided, $i, random_int(0, 999_999) / 1_000_000);
            $guided += $version === GuidedRuns::GUIDED ? 1 : 0;
            $given[] = $version;
        }

        return $given;
    }

    public function testAtHalfTheTwoVersionsAreNeverMoreThanOnePersonApart(): void
    {
        for ($run = 0; $run < 50; $run++) {
            $difference = 0;
            foreach (self::assign(50, 41) as $version) {
                $difference += $version === GuidedRuns::GUIDED ? 1 : -1;
                self::assertLessThanOrEqual(1, abs($difference));
            }
        }
    }

    public function testEveryShareIsExactOverAHundredPeople(): void
    {
        for ($share = 1; $share <= 99; $share++) {
            self::assertSame($share, count(array_keys(self::assign($share, 100), GuidedRuns::GUIDED, true)), "share {$share}");
        }
    }

    public function testWhoGoesFirstIsChance(): void
    {
        $first = array_map(static fn (): string => self::assign(50, 1)[0], range(1, 400));

        self::assertGreaterThan(120, count(array_keys($first, GuidedRuns::GUIDED, true)));
        self::assertLessThan(280, count(array_keys($first, GuidedRuns::GUIDED, true)));
    }

    public function testTheRollDecidesInsideABlock(): void
    {
        self::assertSame(GuidedRuns::GUIDED, GuidedRuns::pick(50, 0, 0, 0.49));
        self::assertSame(GuidedRuns::NORMAL, GuidedRuns::pick(50, 0, 0, 0.5));
        // The other half of the pair is settled.
        self::assertSame(GuidedRuns::NORMAL, GuidedRuns::pick(50, 1, 1, 0.0));
        self::assertSame(GuidedRuns::GUIDED, GuidedRuns::pick(50, 0, 1, 0.999999));
    }

    public function testNoWinnerIsNamedWithTooFewPeople(): void
    {
        $many = range(600, 600 + GuidedResults::ENOUGH);
        $few = array_slice(range(60, 200), 0, GuidedResults::ENOUGH - 1);

        self::assertSame('too_few', GuidedResults::conclusion($many, $few));
        self::assertSame('too_few', GuidedResults::conclusion($few, $many));
        self::assertSame('too_few', GuidedResults::conclusion([], []));
    }

    public function testAClearDifferenceIsNamedAndAnythingLessIsNot(): void
    {
        $slow = range(600, 629);
        $fast = range(300, 329);

        self::assertSame('guided_faster', GuidedResults::conclusion($slow, $fast));
        self::assertSame('normal_faster', GuidedResults::conclusion($fast, $slow));
        self::assertSame('no_clear_difference', GuidedResults::conclusion($slow, $slow));
        self::assertSame('no_clear_difference', GuidedResults::conclusion(array_fill(0, 30, 300), array_fill(0, 30, 300)));
        // One form left open all day decides nothing.
        self::assertSame('no_clear_difference', GuidedResults::conclusion([...range(601, 629), 80000], range(600, 629)));
    }

    public function testAReportHoldsNothingItWasNotAskedFor(): void
    {
        foreach (
            [
                ['version' => 'other'],
                ['section' => 5],
                ['active_seconds' => -1],
                ['active_seconds' => '60'],
                ['active_seconds' => 1.5],
            ] as $wrong
        ) {
            self::assertIsString(GuidedRunReport::from($wrong));
        }
        self::assertInstanceOf(GuidedRunReport::class, GuidedRunReport::from([]));
        self::assertInstanceOf(GuidedRunReport::class, GuidedRunReport::from(['answers' => ['name' => 'x']]));
    }
}
