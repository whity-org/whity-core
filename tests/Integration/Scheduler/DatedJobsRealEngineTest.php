<?php

declare(strict_types=1);

namespace Tests\Integration\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\TwoConnections;
use Whity\Core\Inventory\LotExpiryJob;
use Whity\Core\Proposals\ProposalsMonthlyJob;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\DatedJobs;
use Whity\Core\Settings\GlobalSettingsRepository;

/** What runs once an hour, a day or a month is queued once, also when the scheduler was away at its time (WHIT-2135). */
final class DatedJobsRealEngineTest extends TestCase
{
    use TwoConnections;

    private const DAILY = 14;

    /** Every hour, at minute 0; the goals' at minute 5, the unsent files at minute 10, problem reports at minute 20. */
    private const HOURLY = [
        \Whity\Core\Billing\Cash\CashRemindersJob::NAME,
        \Whity\Core\Loyalty\LoyaltyExpiryJob::NAME,
        \Whity\Core\Notification\Jobs\AgentDailySummaryJob::NAME,
        \Whity\Core\Form\FormDraftRemindersJob::NAME,
        \Whity\Core\Document\Routing\Jobs\WaitingEmailJob::NAME,
        \Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob::NAME,
        \Whity\Core\Document\Routing\Jobs\LateAnswersJob::NAME,
        \Whity\Core\Delegation\Jobs\StandInGoneJob::NAME,
        \Whity\Core\Calendar\AttendanceAutoMarkJob::NAME,
        \Whity\Core\Goals\KpiCountJob::NAME,
        \Whity\Core\Goals\GoalsDailyJob::NAME,
        \Whity\Core\Form\FormUploadsSweepJob::NAME,
        \Whity\Core\ProblemReports\ProblemReportsCleanupJob::NAME,
        \Whity\Core\Chat\PrivateChats\PrivateChatDailyJob::NAME,
        \Whity\Core\Tenant\Export\WorkspaceExportsSweepJob::NAME,
        \Whity\Core\Tenant\Deletion\WorkspacePurgeJob::NAME,
        \Whity\Core\Sales\QuoteExpiryJob::NAME,
        \Whity\Core\Proposals\ProposalProjectsJob::NAME,
        \Whity\Mcp\Tools\McpCallKeysPruneJob::NAME,
        \Whity\Core\Agent\DecidedSecretsJob::NAME,
    ];

    /** Tried every hour, and the day's key keeps it to one run. */
    private const USAGE = \Whity\Core\Usage\UsageSnapshotJob::NAME;

    private PDO $pdo;
    /** @var list<string> */
    private array $failed = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
    }

    public function testEachJobOnceADayAtItsTime(): void
    {
        $this->at('2026-12-04 23:59');
        $times = [];
        for ($minute = 0; $minute < 1440; $minute += 5) {
            $now = new DateTimeImmutable('2026-12-05 00:00 +' . $minute . ' minutes', new DateTimeZone('UTC'));
            foreach ($this->dated($this->jobs()->queueDue($now, $this->fails(...))) as $job) {
                $times[$job] = $now->format('H:i');
            }
        }
        self::assertCount(self::DAILY + 1, $times, 'the fifth: the monthly one too');
        self::assertSame(self::DAILY + 1, $this->queued());
        self::assertSame(['05:00', '05:00', '02:40', '03:00', '06:00'], [
            $times[LotExpiryJob::NAME],
            $times[ProposalsMonthlyJob::NAME],
            $times[\Whity\Core\Chat\Lists\ChatListsCheckJob::NAME],
            $times[\Whity\Core\Platform\VendorPaymentsJob::NAME],
            $times[\Whity\Core\Crm\DealsQuietJob::NAME],
        ]);
        self::assertSame([], $this->failed);
    }

    public function testOneThatWasMissedIsQueuedAtTheNextRoundAndOnlyOnce(): void
    {
        $this->at('2026-12-10 04:59');
        self::assertSame([LotExpiryJob::NAME], $this->at('2026-12-10 05:07'));
        // The queue forgets what is done; the scheduler doesn't.
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame([], $this->at('2026-12-10 05:08'));
        self::assertSame([LotExpiryJob::NAME], array_values(array_intersect($this->at('2026-12-11 05:00'), [LotExpiryJob::NAME])));
    }

    public function testAFirstStartQueuesNothingOfThePast(): void
    {
        self::assertSame([], $this->at('2026-12-06 12:00'));
        self::assertSame([], $this->at('2026-12-06 12:01'));
        self::assertCount(self::DAILY, $this->at('2026-12-07 06:00'), 'from then on all of them');
    }

    public function testAFirstStartInTheVeryMinuteQueuesIt(): void
    {
        self::assertSame([LotExpiryJob::NAME], $this->at('2026-12-06 05:00'));
    }

    /** @param int $jobs how many are queued when it is back */
    #[DataProvider('longStops')]
    public function testAfterALongStopEachJobAtMostOnce(string $back, int $jobs): void
    {
        $this->at('2026-10-20 12:00');
        self::assertCount($jobs, $this->at($back));
        self::assertSame($jobs, $this->queued());
        self::assertSame([], $this->at($back));
    }

    /** @return iterable<string, array{string, int}> */
    public static function longStops(): iterable
    {
        yield 'the fifth is three days ago at most' => ['2026-12-08 05:00', self::DAILY + 1];
        yield 'a minute more' => ['2026-12-08 05:01', self::DAILY];
        yield 'before the fifth' => ['2026-12-03 12:00', self::DAILY];
    }

    public function testACutBetweenKeepingItAndQueueingItLosesNothing(): void
    {
        $this->at('2026-12-10 04:59');
        $this->pdo->exec('ALTER TABLE jobs RENAME TO jobs_away');
        self::assertSame([], $this->at('2026-12-10 05:00'));
        self::assertSame([LotExpiryJob::NAME], $this->failed);
        self::assertFalse($this->pdo->inTransaction());
        $this->pdo->exec('ALTER TABLE jobs_away RENAME TO jobs');
        self::assertSame([LotExpiryJob::NAME], $this->at('2026-12-10 05:01'));
    }

    public function testTwoSchedulersAtTheSameTime(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Two connections at once need PostgreSQL.');
        }
        $this->at('2026-12-10 04:59');
        $other = $this->secondConnection($this->pdo);
        $other->exec("SET statement_timeout = '300ms'");
        $this->pdo->beginTransaction();
        self::assertSame([LotExpiryJob::NAME], $this->at('2026-12-10 05:00'));
        self::assertSame([], $this->at('2026-12-10 05:00', $other));
        self::assertSame([LotExpiryJob::NAME], $this->failed, 'it waits for the first');
        $this->pdo->commit();
        self::assertSame([], $this->at('2026-12-10 05:00', $other));
        self::assertSame(1, $this->queued());
    }

    /** The clock of one is a few seconds ahead: the other doesn't undo what it kept. */
    public function testTwoSchedulersWhoseClocksDiffer(): void
    {
        $this->at('2026-12-10 04:58');
        self::assertSame([LotExpiryJob::NAME], $this->at('2026-12-10 05:00'));
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame([], $this->at('2026-12-10 04:59'));
        self::assertSame([], $this->at('2026-12-10 05:00'));
    }

    public function testAClockSetBackRepeatsNothing(): void
    {
        $this->at('2026-12-10 04:59');
        self::assertCount(1, $this->at('2026-12-10 05:30'));
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame([], $this->at('2026-12-10 03:55'));
        self::assertSame([], $this->at('2026-12-10 05:00'));
        self::assertContains(LotExpiryJob::NAME, $this->at('2026-12-11 05:00'));
    }

    public function testAClockThatWasFarAheadStopsNothing(): void
    {
        $this->at('2026-12-10 12:00');
        self::assertNotSame([], $this->at('2027-12-10 12:00'));
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame([], $this->at('2026-12-10 12:01'), 'put right: nothing of the past again');
        self::assertCount(self::DAILY, $this->at('2026-12-11 06:00'));
        self::assertContains(ProposalsMonthlyJob::NAME, $this->at('2027-01-05 05:00'));
    }

    public function testEachHourlyJobOnceAnHour(): void
    {
        $this->at('2026-12-09 23:59');
        for ($minute = 0; $minute < 180; $minute++) {
            $this->all((new DateTimeImmutable('2026-12-10 00:00 +' . $minute . ' minutes'))->format('Y-m-d H:i'));
        }
        $times = array_count_values($this->rows());
        ksort($times);
        $expected = array_fill_keys(self::HOURLY, 3) + [self::USAGE => 1];
        ksort($expected);
        self::assertSame($expected, array_diff_key($times, array_flip($this->dated(array_keys($times)))));
    }

    /** A round that took longer than a minute passed over minute 0, and after a long stop only the latest hour counts. */
    public function testAnHourlyJobThatWasMissedIsQueuedAtTheNextRoundAndOnlyOnce(): void
    {
        $job = self::HOURLY[0];
        $this->all('2026-12-10 11:59');
        self::assertContains($job, $this->all('2026-12-10 12:02'));
        $this->pdo->exec('DELETE FROM jobs');
        self::assertSame([], array_diff($this->all('2026-12-10 12:06'), [\Whity\Core\Goals\GoalsDailyJob::NAME]));
        self::assertSame([], $this->all('2026-12-10 12:07'));
        self::assertContains($job, $this->all('2026-12-12 17:30'));
        self::assertNotContains($job, $this->all('2026-12-12 17:31'));
        self::assertSame(1, array_count_values($this->rows())[$job]);
    }

    public function testAnHourlyJobAndClocks(): void
    {
        $job = self::HOURLY[0];
        self::assertNotContains($job, $this->all('2026-12-10 11:30'), 'a first start queues nothing of the past');
        self::assertContains($job, $this->all('2026-12-10 12:00'));
        $this->pdo->exec('DELETE FROM jobs');
        self::assertNotContains($job, $this->all('2026-12-10 11:58'), 'set back a little');
        self::assertNotContains($job, $this->all('2026-12-10 12:01'));
        self::assertContains($job, $this->all('2026-12-10 20:00'));
        self::assertNotContains($job, $this->all('2026-12-10 13:30'), 'it was far ahead, and is right again');
        self::assertContains($job, $this->all('2026-12-10 14:00'));
    }

    /** Where clocks change at night, and far from UTC: the times are UTC, so nothing moves. */
    #[DataProvider('zones')]
    public function testTheTimeZoneDoesNotMatter(string $zone, string $day): void
    {
        $utc = new DateTimeZone('UTC');
        $this->at((new DateTimeImmutable($day . ' 00:00 -1 minute', $utc))->format('Y-m-d H:i'));
        $seen = [];
        for ($minute = 0; $minute < 2880; $minute += 5) {
            $now = (new DateTimeImmutable("{$day} 00:00 +{$minute} minutes", $utc))->setTimezone(new DateTimeZone($zone));
            foreach ($this->dated($this->jobs()->queueDue($now, $this->fails(...))) as $job) {
                $seen[$job][] = $now->setTimezone($utc)->format('d H:i');
            }
        }
        $first = substr($day, -2);
        self::assertSame(["{$first} 05:00", sprintf('%02d 05:00', (int) $first + 1)], $seen[LotExpiryJob::NAME]);
        self::assertSame([2], array_values(array_unique(array_map(count(...), $seen))));
    }

    /** @return iterable<string, array{string, string}> */
    public static function zones(): iterable
    {
        yield 'an hour less' => ['America/New_York', '2026-03-08'];
        yield 'an hour more' => ['America/New_York', '2026-11-01'];
        yield 'a day ahead' => ['Pacific/Kiritimati', '2026-12-10'];
    }

    /** @return list<string> */
    private function at(string $utc, ?PDO $pdo = null): array
    {
        return $this->dated($this->all($utc, $pdo));
    }

    /** @return list<string> the hourly ones too */
    private function all(string $utc, ?PDO $pdo = null): array
    {
        return $this->jobs($pdo)->queueDue(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $this->fails(...));
    }

    /**
     * @param list<string> $jobs
     * @return list<string> without the hourly ones
     */
    private function dated(array $jobs): array
    {
        return array_values(array_diff($jobs, self::HOURLY, [self::USAGE]));
    }

    private function jobs(?PDO $pdo = null): DatedJobs
    {
        $pdo ??= $this->pdo;

        return new DatedJobs(new GlobalSettingsRepository($pdo), new QueueService(new JobRepository($pdo)));
    }

    private function fails(string $job, \Throwable $e): void
    {
        array_push($this->failed, ...$this->dated([$job]));
    }

    private function queued(): int
    {
        return count($this->dated($this->rows()));
    }

    /** @return list<string> the job of each row in the queue */
    private function rows(): array
    {
        $stmt = $this->pdo->query('SELECT name FROM jobs');
        self::assertNotFalse($stmt);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
