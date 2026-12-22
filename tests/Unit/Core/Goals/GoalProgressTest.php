<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Goals;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Goals\GoalProgress;
use Whity\Core\Goals\GoalsRejectedException;

/**
 * The verdict of design section 48 §3 (WHIT-1512): progress set against the
 * share of the period gone, ten points of slack, over December 2026.
 */
final class GoalProgressTest extends TestCase
{
    /** @return iterable<string, array{?int, string, string}> */
    public static function verdicts(): iterable
    {
        yield 'the first days' => [null, '2026-12-02', GoalProgress::JUST_STARTED];
        yield 'before it starts' => [0, '2026-11-20', GoalProgress::JUST_STARTED];
        yield 'nothing counted after the first tenth' => [null, '2026-12-10', GoalProgress::NO_PROGRESS];
        // 16 of 31 days: 51.6% gone.
        yield 'ten points behind' => [4200, '2026-12-16', GoalProgress::ON_TRACK];
        yield 'more than ten behind' => [4100, '2026-12-16', GoalProgress::BEHIND];
        yield 'ahead' => [9000, '2026-12-16', GoalProgress::ON_TRACK];
        yield 'reached early' => [10000, '2026-12-05', GoalProgress::REACHED];
        yield 'nearly there on the last day' => [9900, '2026-12-31', GoalProgress::ON_TRACK];
        yield 'far off on the last day' => [8900, '2026-12-31', GoalProgress::BEHIND];
        yield 'the period ended' => [9900, '2027-01-01', GoalProgress::MISSED];
        yield 'reached after all' => [10000, '2027-01-03', GoalProgress::REACHED];
    }

    #[DataProvider('verdicts')]
    public function testTheVerdictSetsProgressAgainstTimeGone(?int $progress, string $today, string $verdict): void
    {
        self::assertSame($verdict, GoalProgress::verdict($progress, '2026-12-01', '2026-12-31', $today));
    }

    public function testTimeGoneCountsWholeDays(): void
    {
        self::assertSame(0, GoalProgress::timeGone('2026-12-01', '2026-12-31', '2026-11-30'));
        self::assertSame(322, GoalProgress::timeGone('2026-12-01', '2026-12-31', '2026-12-01'));
        self::assertSame(5161, GoalProgress::timeGone('2026-12-01', '2026-12-31', '2026-12-16'));
        self::assertSame(10000, GoalProgress::timeGone('2026-12-01', '2026-12-31', '2026-12-31'));
        self::assertSame(10000, GoalProgress::timeGone('2026-12-01', '2026-12-01', '2026-12-01'));
    }

    public function testAKpiGoalCountsTheWayCoveredInEitherDirection(): void
    {
        self::assertSame(2500, GoalProgress::fromKpi(30, 20, 60));
        self::assertSame(0, GoalProgress::fromKpi(10, 20, 60), 'below the start is nowhere yet');
        self::assertSame(10000, GoalProgress::fromKpi(70, 20, 60));
        // Fewer late deliveries: from 40 down to 10.
        self::assertSame(5000, GoalProgress::fromKpi(25, 40, 10));
        self::assertSame(10000, GoalProgress::fromKpi(5, 40, 10));
    }

    public function testGoalsBelowAreAveragedLeavingOutThoseWithNothingYet(): void
    {
        self::assertNull(GoalProgress::average([]));
        self::assertNull(GoalProgress::average([null, null]));
        self::assertSame(5000, GoalProgress::average([2000, 8000, null]));
    }

    public function testATypedPercentage(): void
    {
        self::assertSame(4250, GoalProgress::typed('42.5'));
        self::assertSame(4205, GoalProgress::typed('42.05%'));
        self::assertSame(10000, GoalProgress::typed(100));
        foreach (['100.01', '-1', 'half', '1.234'] as $bad) {
            try {
                GoalProgress::typed($bad);
                self::fail($bad . ' should be refused');
            } catch (GoalsRejectedException $e) {
                self::assertSame('progress', $e->extra['field']);
            }
        }
    }
}
