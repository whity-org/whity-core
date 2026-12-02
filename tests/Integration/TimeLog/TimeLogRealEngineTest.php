<?php

declare(strict_types=1);

namespace Tests\Integration\TimeLog;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\TimeLog\Host\HostTimeEntries;
use Whity\Core\TimeLog\TimeLog;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Time\TimeRejected;

/**
 * The time log against the real schema (WHIT-1466, design section 44 §6,
 * PQ.10): the seeded codes, logging with the code's billable default, a day's
 * 24 hours, closed codes, idempotent references, own time only unless the
 * person may read everyone's, the timer, locked entries, the summary, the
 * plugin host service, and tenant isolation.
 *
 * The Whity team logs its work for Example Bakery on 2 December 2026.
 */
final class TimeLogRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AHMAD = 13;

    private PDO $pdo;
    private TimeLog $log;
    private \DateTimeImmutable $now;
    /** @var list<array<string, mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active'), (13, 2, {$role}, 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $hooks = new HookManager();
        $hooks->listen(Events::TIME_ENTRY_LOGGED, function (array $data): array {
            $this->events[] = $data;

            return $data;
        });
        $this->now = new \DateTimeImmutable('2026-12-02 09:00:00', new \DateTimeZone('UTC'));
        $this->log = new TimeLog(new InventoryDb($this->pdo), $hooks, fn (): \DateTimeImmutable => $this->now);
    }

    public function testTheGeneralCodesAreSeededOnceInEachWorkspace(): void
    {
        $codes = $this->log->codes(1);
        self::assertSame(['client', 'internal', 'sales', 'training'], array_column($codes, 'code'));
        self::assertTrue($codes[0]['billable']);
        self::assertFalse($codes[1]['billable']);
        self::assertSame('عمل للعملاء', $codes[0]['names']['ar']);
        self::assertCount(4, $this->log->codes(1));
        self::assertCount(4, $this->log->codes(2));
        self::assertNotSame($codes[0]['id'], $this->log->codes(2)[0]['id']);
    }

    public function testLoggingFollowsTheCodesBillableDefaultAndFiresTheEvent(): void
    {
        [$client, $internal] = $this->codeIds();
        $entry = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 90, 'time_code_id' => $client, 'note' => 'Menu screens'])['entry'];
        self::assertTrue($entry['billable']);
        self::assertSame(90, $entry['minutes']);
        self::assertSame('Amro Saleh', $entry['person_name']);
        self::assertSame('client', $entry['code']);

        $other = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $internal, 'billable' => true])['entry'];
        self::assertTrue($other['billable'], 'a person may set billable against the code');

        self::assertCount(2, $this->events);
        self::assertSame(['tenant_id' => 1, 'entry_id' => $entry['id'], 'profile_id' => self::AMRO, 'work_date' => '2026-12-02', 'minutes' => 90, 'time_code_id' => $client, 'billable' => true, 'source' => 'manual', 'acting_profile_id' => self::AMRO], $this->events[0]);
    }

    public function testADayHoldsAtMostTwentyFourHoursAndNoFutureDays(): void
    {
        [$client] = $this->codeIds();
        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-01', 'minutes' => 1400, 'time_code_id' => $client]);
        $this->assertRejected('minutes', fn () => $this->log->log(1, self::AMRO, ['work_date' => '2026-12-01', 'minutes' => 41, 'time_code_id' => $client]));
        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-01', 'minutes' => 40, 'time_code_id' => $client]);
        // Someone else's day is their own.
        $this->log->log(1, self::AHMAD, ['work_date' => '2026-12-01', 'minutes' => 60, 'time_code_id' => $client]);

        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-03', 'minutes' => 30, 'time_code_id' => $client]);
        $this->assertRejected('work_date', fn () => $this->log->log(1, self::AMRO, ['work_date' => '2026-12-04', 'minutes' => 30, 'time_code_id' => $client]));
        $this->assertRejected('work_date', fn () => $this->log->log(1, self::AMRO, ['work_date' => '2026-02-30', 'minutes' => 30, 'time_code_id' => $client]));
        $this->assertRejected('minutes', fn () => $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 0, 'time_code_id' => $client]));
        $this->assertRejected('time_code_id', fn () => $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 5]));
    }

    public function testAClosedCodeTakesNoNewTimeAndKeepsItsOld(): void
    {
        [$client] = $this->codeIds();
        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client]);
        $closed = $this->log->updateCode(1, $client, ['closed' => true]);
        self::assertNotNull($closed['closed_at']);
        self::assertCount(3, $this->log->codes(1));
        self::assertCount(4, $this->log->codes(1, true));
        try {
            $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 10, 'time_code_id' => $client]);
            self::fail('a closed code takes no new time');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame(60, $this->log->entries(1, self::AMRO, false, ['from' => '2026-12-02', 'to' => '2026-12-02'])['total_minutes']);
        $this->log->updateCode(1, $client, ['closed' => false]);
        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 10, 'time_code_id' => $client]);
    }

    public function testAddingACodeNeedsAFreshKeyAndAName(): void
    {
        $code = $this->log->createCode(1, ['code' => 'bakery-support', 'name' => ['en' => 'Bakery support', 'ar' => 'دعم المخبز'], 'billable' => true], self::AMRO);
        self::assertSame('general', $code['kind']);
        self::assertSame(4, $code['position']);
        try {
            $this->log->createCode(1, ['code' => 'bakery-support', 'name' => 'Again'], self::AMRO);
            self::fail('a key is used once');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        $this->assertRejected('code', fn () => $this->log->createCode(1, ['code' => 'Bad Key', 'name' => 'x'], self::AMRO));
        $this->assertRejected('name', fn () => $this->log->createCode(1, ['code' => 'unnamed'], self::AMRO));
        // Another workspace may use the same key.
        $this->log->createCode(2, ['code' => 'bakery-support', 'name' => 'Bakery support'], self::AHMAD);
    }

    public function testTheSameReferenceReturnsTheEntryMadeBefore(): void
    {
        [$client] = $this->codeIds();
        $first = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 45, 'time_code_id' => $client], ['source' => 'plugin', 'external_ref' => 'git:41a']);
        $again = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 45, 'time_code_id' => $client], ['source' => 'plugin', 'external_ref' => 'git:41a']);
        self::assertFalse($first['repeated']);
        self::assertTrue($again['repeated']);
        self::assertSame($first['entry']['id'], $again['entry']['id']);
        self::assertSame('plugin', $first['entry']['source']);
    }

    public function testPeopleSeeAndChangeTheirOwnTimeOnly(): void
    {
        [$client, $internal] = $this->codeIds();
        $mine = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client])['entry'];
        $this->log->log(1, self::AHMAD, ['work_date' => '2026-12-02', 'minutes' => 120, 'time_code_id' => $internal]);
        $range = ['from' => '2026-12-01', 'to' => '2026-12-07'];

        self::assertSame(60, $this->log->entries(1, self::AMRO, false, $range)['total_minutes']);
        $this->assertForbidden(fn () => $this->log->entries(1, self::AMRO, false, $range + ['profile_id' => self::AHMAD]));
        $this->assertForbidden(fn () => $this->log->entries(1, self::AMRO, false, $range + ['profile_id' => 'all']));
        $all = $this->log->entries(1, self::AMRO, true, $range + ['profile_id' => 'all']);
        self::assertSame(180, $all['total_minutes']);
        self::assertSame(60, $all['billable_minutes']);

        $this->assertNotFound(fn () => $this->log->entry(1, self::AHMAD, false, $mine['id']));
        self::assertSame($mine['id'], $this->log->entry(1, self::AHMAD, true, $mine['id'])['id']);
        $this->assertNotFound(fn () => $this->log->update(1, self::AHMAD, $mine['id'], ['minutes' => 5]));
        $this->assertNotFound(fn () => $this->log->delete(1, self::AHMAD, $mine['id']));

        $changed = $this->log->update(1, self::AMRO, $mine['id'], ['minutes' => 75, 'time_code_id' => $internal, 'note' => 'Planning']);
        self::assertSame(75, $changed['minutes']);
        self::assertFalse($changed['billable'], 'billable follows the new code');
        $this->log->delete(1, self::AMRO, $mine['id']);
        $this->assertNotFound(fn () => $this->log->entry(1, self::AMRO, false, $mine['id']));
    }

    public function testALockedEntryCannotChangeOrGo(): void
    {
        [$client] = $this->codeIds();
        $entry = $this->log->log(1, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client])['entry'];
        $this->pdo->exec("UPDATE time_entries SET locked_at = '2026-12-02 10:00:00' WHERE id = " . (int) $entry['id']);
        self::assertTrue($this->log->entry(1, self::AMRO, false, $entry['id'])['locked']);
        foreach ([fn () => $this->log->update(1, self::AMRO, $entry['id'], ['minutes' => 5]), fn () => $this->log->delete(1, self::AMRO, $entry['id'])] as $work) {
            try {
                $work();
                self::fail('a locked entry stays as it is');
            } catch (TimeLogRejectedException $e) {
                self::assertSame(409, $e->status);
                self::assertSame('locked', $e->extra['code'] ?? null);
            }
        }
    }

    public function testTheTimerRunsOneAtATimeAndWritesItsMinutes(): void
    {
        [$client, $internal] = $this->codeIds();
        self::assertNull($this->log->running(1, self::AMRO));
        $started = $this->log->start(1, self::AMRO, ['time_code_id' => $client, 'note' => 'Checkout flow']);
        self::assertNull($started['stopped']);
        self::assertSame('2026-12-02 09:00:00', $started['entry']['running_since']);

        $this->now = $this->now->modify('+25 minutes');
        self::assertSame(25, $this->log->running(1, self::AMRO)['minutes'] ?? null);
        $this->assertConflict(fn () => $this->log->update(1, self::AMRO, $started['entry']['id'], ['minutes' => 5]));

        $this->now = $this->now->modify('+20 minutes 30 seconds');
        $switched = $this->log->start(1, self::AMRO, ['time_code_id' => $internal]);
        self::assertSame(46, $switched['stopped']['minutes'] ?? null, 'minutes round up');
        self::assertNotNull($switched['stopped']);
        self::assertNull($switched['stopped']['running_since']);
        self::assertSame($internal, $switched['entry']['time_code_id']);

        $this->now = $this->now->modify('+10 seconds');
        $stopped = $this->log->stop(1, self::AMRO);
        self::assertSame(1, $stopped['minutes'], 'at least one minute');
        self::assertNull($this->log->running(1, self::AMRO));
        $this->assertConflict(fn () => $this->log->stop(1, self::AMRO));
        self::assertSame(47, $this->log->entries(1, self::AMRO, false, ['from' => '2026-12-02', 'to' => '2026-12-02'])['total_minutes']);
        self::assertCount(2, $this->events, 'each stop is logged time');
    }

    public function testATimerBelongsToThePersonsOwnDay(): void
    {
        [$client] = $this->codeIds();
        // 22:30 UTC on 2 December is already the 3rd in Amman.
        $this->now = new \DateTimeImmutable('2026-12-02 22:30:00', new \DateTimeZone('UTC'));
        self::assertSame('2026-12-03', $this->log->start(1, self::AMRO, ['time_code_id' => $client, 'work_date' => '2026-12-03'])['entry']['work_date']);

        $amman = new TimeLog(new InventoryDb($this->pdo), null, fn (): \DateTimeImmutable => $this->now, static fn (int $tenantId): \DateTimeZone => new \DateTimeZone('Asia/Amman'));
        self::assertSame('2026-12-03', $amman->start(1, self::AMRO, ['time_code_id' => $client])['entry']['work_date'], 'the workspace\'s day when nobody says');
        self::assertSame('2026-12-02', $this->log->start(1, self::AHMAD, ['time_code_id' => $client])['entry']['work_date']);

        $this->assertRejected('work_date', fn () => $this->log->start(1, self::AMRO, ['time_code_id' => $client, 'work_date' => '2026-11-30']));
        $this->assertRejected('work_date', fn () => $this->log->start(1, self::AMRO, ['time_code_id' => $client, 'work_date' => '2026-12-04']));
        self::assertNotNull($this->log->running(1, self::AMRO), 'a refused start leaves the running timer alone');
    }

    public function testTheSummaryAddsUpPerPersonAndPerCode(): void
    {
        [$client, $internal] = $this->codeIds();
        $this->log->log(1, self::AMRO, ['work_date' => '2026-11-30', 'minutes' => 120, 'time_code_id' => $client]);
        $this->log->log(1, self::AMRO, ['work_date' => '2026-12-01', 'minutes' => 30, 'time_code_id' => $internal]);
        $this->log->log(1, self::AHMAD, ['work_date' => '2026-12-01', 'minutes' => 240, 'time_code_id' => $client]);
        $this->log->log(1, self::AHMAD, ['work_date' => '2026-11-01', 'minutes' => 60, 'time_code_id' => $client]);

        $mine = $this->log->summary(1, self::AMRO, false, ['from' => '2026-11-30', 'to' => '2026-12-06']);
        self::assertSame(150, $mine['total_minutes']);
        self::assertSame(120, $mine['billable_minutes']);
        $this->assertForbidden(fn () => $this->log->summary(1, self::AMRO, false, ['from' => '2026-11-30', 'to' => '2026-12-06', 'profile_id' => 'all']));

        $all = $this->log->summary(1, self::AMRO, true, ['from' => '2026-11-30', 'to' => '2026-12-06', 'profile_id' => 'all']);
        self::assertSame(390, $all['total_minutes']);
        self::assertSame(360, $all['billable_minutes']);
        self::assertSame(['Ahmad Khalil', 'Amro Saleh'], array_column($all['by_person'], 'person_name'));
        self::assertSame(['client' => 360, 'internal' => 30], array_combine(array_column($all['by_code'], 'code'), array_column($all['by_code'], 'minutes')));
        $this->assertRejected('to', fn () => $this->log->summary(1, self::AMRO, true, ['from' => '2026-12-06', 'to' => '2026-11-30']));
    }

    public function testAnotherWorkspacesCodesAndEntriesAreOutOfReach(): void
    {
        [$client] = $this->codeIds();
        $entry = $this->log->log(1, self::AHMAD, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client])['entry'];
        $this->assertRejected('time_code_id', fn () => $this->log->log(2, self::AHMAD, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client]));
        $this->assertNotFound(fn () => $this->log->entry(2, self::AHMAD, true, $entry['id']));
        $this->assertNotFound(fn () => $this->log->update(2, self::AHMAD, $entry['id'], ['minutes' => 5]));
        $this->assertNotFound(fn () => $this->log->updateCode(2, $client, ['closed' => true]));
        self::assertSame(0, $this->log->entries(2, self::AHMAD, true, ['from' => '2026-12-02', 'to' => '2026-12-02', 'profile_id' => 'all'])['total_minutes']);
        // Only people in the workspace log time in it.
        $this->assertForbidden(fn () => $this->log->log(2, self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $this->log->codes(2)[0]['id']]));
    }

    public function testPluginsLogAsAPersonWithTheRightToLogTime(): void
    {
        [$client] = $this->codeIds();
        $granted = [self::AMRO];
        $host = new HostTimeEntries(
            $this->log,
            new InventoryDb($this->pdo),
            static function (int $profileId, string $permission, int $tenantId) use (&$granted): bool {
                return $permission === 'time:log' && in_array($profileId, $granted, true);
            },
            static fn (): int => 1,
        );
        $entry = $host->log(self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client], 'git:9f2');
        self::assertSame('plugin', $entry->source);
        self::assertTrue($entry->billable);
        self::assertSame($entry->id, $host->log(self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client], 'git:9f2')->id);
        self::assertCount(1, $host->forPerson(self::AMRO, '2026-12-01', '2026-12-07'));
        self::assertCount(4, $host->codes());

        foreach ([
            [fn () => $host->log(self::AHMAD, ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client]), TimeRejected::FORBIDDEN],
            [fn () => $host->log(self::AMRO, ['work_date' => '2026-12-02', 'minutes' => 0, 'time_code_id' => $client]), TimeRejected::INVALID],
        ] as [$work, $reason]) {
            try {
                $work();
                self::fail('refused');
            } catch (TimeRejected $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        $nowhere = new HostTimeEntries($this->log, new InventoryDb($this->pdo), static fn (): bool => true, static fn () => null);
        try {
            $nowhere->codes();
            self::fail('no workspace, no codes');
        } catch (TimeRejected $e) {
            self::assertSame(TimeRejected::NO_WORKSPACE, $e->reason);
        }
    }

    /** @return array{0: int, 1: int} the Client work and Internal codes */
    private function codeIds(): array
    {
        $codes = $this->log->codes(1);

        return [(int) $codes[0]['id'], (int) $codes[1]['id']];
    }

    private function assertRejected(string $field, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $field);
        } catch (TimeLogRejectedException $e) {
            self::assertSame($field, $e->extra['field'] ?? null, $e->clientMessage);
        }
    }

    private function assertForbidden(\Closure $work): void
    {
        try {
            $work();
            self::fail('forbidden');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(403, $e->status);
        }
    }

    private function assertNotFound(\Closure $work): void
    {
        try {
            $work();
            self::fail('not found');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(404, $e->status);
        }
    }

    private function assertConflict(\Closure $work): void
    {
        try {
            $work();
            self::fail('conflict');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
        }
    }
}
