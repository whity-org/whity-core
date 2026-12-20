<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Assistant;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Whity\Core\Assistant\AssistantTasks;
use Whity\Core\Assistant\Briefing;

/** WHIT-1633: the Whity app's morning briefing and hand-off status. */
final class BriefingTest extends TestCase
{
    public function testLinesKeepTheirOrderLeaveOutWhatTheCallerMayNotSeeAndNameFailures(): void
    {
        $seen = [];
        $briefing = new Briefing([
            Briefing::APPROVALS => static function (int $tenant, int $profile) use (&$seen): array {
                $seen[] = [$tenant, $profile];

                return ['count' => 2];
            },
            Briefing::OVERDUE_INVOICES => static fn (): ?array => null,
            Briefing::APPOINTMENTS_TODAY => static fn (): array => throw new RuntimeException('down'),
            Briefing::GOALS_OFF_TRACK => static fn (): array => ['items' => []],
        ]);

        $out = @$briefing->for(7, 42);

        self::assertSame([[7, 42]], $seen);
        self::assertSame([
            ['key' => 'approvals', 'count' => 2],
            ['key' => 'goals_off_track', 'items' => [], 'count' => 0],
        ], $out['sections']);
        self::assertSame(['appointments_today'], $out['unavailable']);
    }

    public function testDaysSinceCountsWholeDaysAndNeverGoesNegative(): void
    {
        self::assertSame(21, Briefing::daysSince('2026-11-27', '2026-12-18'));
        self::assertSame(0, Briefing::daysSince('2026-12-20', '2026-12-18'));
        self::assertSame(0, Briefing::daysSince('not a date', '2026-12-18'));
    }

    /** @return iterable<string, array{0: list<array<string, mixed>>, 1: ?string, 2: string}> */
    public static function statuses(): iterable
    {
        yield 'nothing overdue' => [[], null, 'nothing_to_do'];
        yield 'could not run' => [[], 'Whity couldn\'t finish this.', 'failed'];
        yield 'one still waits' => [[['status' => 'done'], ['status' => 'waiting']], null, 'waiting'];
        yield 'all sent' => [[['status' => 'done'], ['status' => 'done']], null, 'done'];
        yield 'all declined' => [[['status' => 'declined']], null, 'declined'];
        yield 'turned off' => [[['status' => 'failed', 'error' => 'This agent is not granted this operation.']], null, 'off'];
        yield 'some went' => [[['status' => 'done'], ['status' => 'failed', 'error' => 'no_email']], null, 'partly_done'];
        yield 'none went' => [[['status' => 'failed', 'error' => 'no_email']], null, 'failed'];
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('statuses')]
    public function testAHandOffsStatusFollowsItsSteps(array $steps, ?string $message, string $status): void
    {
        self::assertSame($status, AssistantTasks::statusOf($steps, $message));
    }
}
