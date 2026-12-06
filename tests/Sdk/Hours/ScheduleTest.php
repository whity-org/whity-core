<?php

declare(strict_types=1);

namespace Tests\Sdk\Hours;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Hours\OpeningHours;
use Whity\Sdk\Hours\Schedule;
use Whity\Sdk\Testing\FakeOpeningHours;

/** Opening hours (SDK 1.196, WHIT-1520): lunch breaks, evenings past midnight, days that differ, and clock changes. */
final class ScheduleTest extends TestCase
{
    /** Sunday to Thursday 08:00 to 12:00 and 13:00 to 18:00, Friday evening until 02:00. */
    private static function bakery(): Schedule
    {
        $weekly = [['weekday' => 5, 'opens' => '18:00', 'closes' => '02:00']];
        foreach ([7, 1, 2, 3, 4] as $day) {
            $weekly[] = ['weekday' => $day, 'opens' => '13:00', 'closes' => '18:00'];
            $weekly[] = ['weekday' => $day, 'opens' => '08:00', 'closes' => '12:00'];
        }

        return new Schedule($weekly, [
            ['date' => '2026-12-31', 'times' => [['opens' => '08:00', 'closes' => '11:00']]],
            ['date' => '2027-01-03', 'times' => [], 'note' => ['en' => 'Stocktaking']],
        ], new \DateTimeZone('Asia/Amman'));
    }

    private static function amman(string $at): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at, new \DateTimeZone('Asia/Amman'));
    }

    public function testOpenAndClosedThroughADay(): void
    {
        $hours = self::bakery();
        // 2026-12-28 is a Monday.
        self::assertFalse($hours->isOpen(self::amman('2026-12-28 07:59')));
        self::assertTrue($hours->isOpen(self::amman('2026-12-28 08:00')));
        self::assertFalse($hours->isOpen(self::amman('2026-12-28 12:00')), 'the closing minute is closed');
        self::assertEquals(self::amman('2026-12-28 13:00'), $hours->nextOpening(self::amman('2026-12-28 12:30')));
        self::assertEquals(self::amman('2026-12-28 18:00'), $hours->closesAt(self::amman('2026-12-28 15:00')));
        self::assertNull($hours->nextOpening(self::amman('2026-12-28 15:00')), 'it is open');
        self::assertTrue($hours->isOpen(new \DateTimeImmutable('2026-12-28 05:30', new \DateTimeZone('UTC'))), 'a moment in another time zone is the same moment');
    }

    public function testAnEveningPastMidnight(): void
    {
        $hours = self::bakery();
        // Friday 2027-01-01 18:00 to Saturday 02:00.
        self::assertTrue($hours->isOpen(self::amman('2027-01-02 01:30')));
        self::assertFalse($hours->isOpen(self::amman('2027-01-02 02:00')));
        self::assertEquals(self::amman('2027-01-02 02:00'), $hours->closesAt(self::amman('2027-01-01 23:00')));
    }

    public function testADayThatDiffersReplacesItsWeekday(): void
    {
        $hours = self::bakery();
        // 2026-12-31 is a Thursday.
        self::assertFalse($hours->isOpen(self::amman('2026-12-31 11:30')));
        self::assertFalse($hours->isOpen(self::amman('2027-01-03 09:00')), 'closed all day');
        self::assertEquals(self::amman('2027-01-04 08:00'), $hours->nextOpening(self::amman('2027-01-02 12:00')));
        self::assertSame([], $hours->on('2027-01-03'));
        self::assertSame(['en' => 'Stocktaking'], $hours->dates()[1]['note']);
    }

    public function testHoursThatRunStraightOnAreOneOpening(): void
    {
        $always = new Schedule(array_map(static fn (int $d): array => ['weekday' => $d, 'opens' => '00:00', 'closes' => '00:00'], range(1, 7)));
        self::assertTrue($always->isOpen(self::amman('2026-12-28 00:00')));
        self::assertNotNull($always->closesAt(self::amman('2026-12-28 12:00')));

        $late = new Schedule([['weekday' => 1, 'opens' => '20:00', 'closes' => '00:00'], ['weekday' => 2, 'opens' => '00:00', 'closes' => '03:00']]);
        self::assertEquals(new \DateTimeImmutable('2026-12-29 03:00'), $late->closesAt(new \DateTimeImmutable('2026-12-28 21:00')));
    }

    public function testTheClockOfThePlaceCountsWhenItChanges(): void
    {
        // Berlin goes from 02:00 to 03:00 on 28 March 2027, a Sunday.
        $zone = new \DateTimeZone('Europe/Berlin');
        $hours = new Schedule([['weekday' => 7, 'opens' => '09:00', 'closes' => '12:00']], [], $zone);
        self::assertTrue($hours->isOpen(new \DateTimeImmutable('2027-03-28 07:00', new \DateTimeZone('UTC'))));
        self::assertFalse($hours->isOpen(new \DateTimeImmutable('2027-03-21 07:00', new \DateTimeZone('UTC'))));
    }

    public function testWithNoHoursItIsAlwaysOpen(): void
    {
        $none = new Schedule([]);
        self::assertFalse($none->isSet());
        self::assertTrue($none->isOpen(self::amman('2026-12-28 03:00')));
        self::assertNull($none->closesAt(self::amman('2026-12-28 03:00')));
    }

    public function testWhatIsntHoursIsRefused(): void
    {
        foreach ([
            [[['weekday' => 8, 'opens' => '08:00', 'closes' => '09:00']], []],
            [[['weekday' => 1, 'opens' => '8:00', 'closes' => '09:00']], []],
            [[['weekday' => 1, 'opens' => '08:00', 'closes' => '24:00']], []],
            [[['weekday' => 1, 'opens' => '08:00', 'closes' => '12:00'], ['weekday' => 1, 'opens' => '11:00', 'closes' => '15:00']], []],
            [[['weekday' => 1, 'opens' => '18:00', 'closes' => '02:00'], ['weekday' => 1, 'opens' => '20:00', 'closes' => '22:00']], []],
            [[], [['date' => '2026-02-30', 'times' => []]]],
            [[], [['date' => '2026-02-20', 'times' => []], ['date' => '2026-02-20', 'times' => []]]],
        ] as $i => [$weekly, $dates]) {
            try {
                new Schedule($weekly, $dates);
                self::fail("case {$i} should be refused");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testTheFakeGivesABranchTheWorkspacesHours(): void
    {
        $fake = (new FakeOpeningHours())->put(self::bakery());
        self::assertTrue($fake->of(OpeningHours::BRANCH, 5)->isSet());
        self::assertFalse($fake->of(OpeningHours::LISTING, 5)->isSet(), 'a listing is sold whenever the workspace is open');
        $fake->put(new Schedule([['weekday' => 1, 'opens' => '10:00', 'closes' => '11:00']]), OpeningHours::BRANCH, 5);
        self::assertCount(1, $fake->of(OpeningHours::BRANCH, 5)->weekly());
    }
}
