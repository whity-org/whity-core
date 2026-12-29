<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AwayApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Delegation\Jobs\StandInGoneJob;
use Whity\Core\Delegation\StandInNotice;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-2134: a stand-in is told once when chosen; the person away and the
 * administrators are told once when the stand-in can't act any more.
 */
final class StandInNoticeRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const DANA = 101;
    private const OMAR = 102;
    private const OWNER = 103;
    private const COLLEAGUE = 104;

    private PDO $pdo;
    private AwayApiHandler $api;
    private StandInGoneJob $job;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->pdo = SchemaFromMigrations::make();
        $now = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (900, 'staff', '', 1, {$now})");
        foreach ([self::DANA => 'Dana Saleh', self::OMAR => 'Omar Khalil', self::OWNER => 'Lina Nasser', self::COLLEAGUE => 'Sami Haddad'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, {$now}, {$now})");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$id}, 1, 900, 'active', {$now})");
        }
        $this->pdo->exec('DELETE FROM workspace_owners WHERE tenant_id = 1');
        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, ' . self::OWNER . ')');

        $pdo = $this->pdo;
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $notice = new StandInNotice(
            $pdo,
            new NotificationDispatcher(new NotificationRepository($pdo), new TransportRegistry(), new QueueService(new JobRepository($pdo))),
            new WorkspaceRecipients($pdo, new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $permissions, new NullLogger())),
        );
        $this->api = new AwayApiHandler(new AwayService($pdo));
        $this->api->notifyWith($notice);
        $this->job = new StandInGoneJob($pdo, $notice, new DatabaseSharedStore($pdo), 1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWhoeverIsChosenIsToldOnce(): void
    {
        $this->handOver(self::OMAR);
        $told = $this->told();
        self::assertSame([[self::OMAR, StandInNotice::NAMED, 'You stand in for Dana Saleh']], array_map(static fn (array $n): array => array_slice($n, 0, 3), $told));
        self::assertStringContainsString('approvals in flows', $told[0][3]);
        self::assertStringNotContainsString('documents to sign', $told[0][3], 'only what was handed over');
        self::assertStringContainsString('أنت تنوب عن', (string) json_decode($told[0][4], true)['subjectAr']);

        $this->handOver(self::OMAR);
        self::assertCount(1, $this->told(), 'saving the same again tells nobody');

        $this->handOver(self::OMAR, 9);
        self::assertCount(2, $this->told(), 'other days: what they were told is no longer true');

        $this->handOver(self::COLLEAGUE, 9);
        self::assertSame(
            [[self::OMAR, StandInNotice::OVER, "You don't stand in for Dana Saleh any more"], [self::COLLEAGUE, StandInNotice::NAMED, 'You stand in for Dana Saleh']],
            array_map(static fn (array $n): array => array_slice($n, 0, 3), array_slice($this->told(), 2)),
        );

        self::assertSame(422, $this->handOver(self::DANA));
        self::assertCount(4, $this->told(), 'a refused choice tells nobody');
    }

    public function testAStandInHearsThatThePersonIsBackEarly(): void
    {
        $this->handOver(self::OMAR);
        $this->pdo->exec('DELETE FROM notifications');
        self::assertSame(200, $this->comeBack());
        self::assertSame([[self::OMAR, StandInNotice::OVER]], array_map(static fn (array $n): array => array_slice($n, 0, 2), $this->told()));
        self::assertSame(404, $this->comeBack());
        self::assertCount(1, $this->told(), 'only when there was something to end');

        $this->handOver(self::OMAR);
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::OMAR);
        $this->pdo->exec('DELETE FROM notifications');
        $this->comeBack();
        self::assertSame([], $this->told(), 'somebody who has left hears nothing');
    }

    public function testBeforeTheFirstDayTheWordsSayFromWhen(): void
    {
        $this->handOver(self::OMAR, 9, 4);
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::OMAR);
        $this->pdo->exec('DELETE FROM notifications');
        self::assertSame(2, $this->job->handle([])['told']);

        $from = gmdate('j F Y', time() + 4 * 86400);
        $told = $this->told();
        self::assertSame(["Omar Khalil can't stand in for you from {$from}", "Nobody will stand in for Dana Saleh from {$from}"], array_column($told, 2));
        foreach ($told as $notice) {
            self::assertStringNotContainsString('is away until', $notice[3]);
            self::assertStringContainsString("from {$from} until", $notice[3]);
        }
        self::assertStringStartsWith('لن يتمكن Omar Khalil', (string) json_decode($told[0][4], true)['subjectAr']);
    }

    public function testWhenNobodyCouldBeToldTheNextRunTriesAgain(): void
    {
        $this->handOver(self::OMAR);
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::OMAR);
        $this->pdo->exec('DELETE FROM notifications');

        $this->pdo->exec('ALTER TABLE notifications RENAME TO notifications_away');
        self::assertSame(0, $this->job->handle([])['told']);
        $this->pdo->exec('ALTER TABLE notifications_away RENAME TO notifications');

        self::assertSame(2, $this->job->handle([])['told']);
        self::assertSame(0, $this->job->handle([])['told'], 'and then no more');
    }

    public function testSomebodyWithoutANameIsNotEnglishInTheArabicWords(): void
    {
        $this->pdo->exec("UPDATE profiles SET display_name = '' WHERE id = " . self::DANA);
        $this->handOver(self::OMAR);
        $told = $this->told()[0];
        self::assertSame('You stand in for A colleague', $told[2]);
        $data = json_decode($told[4], true);
        self::assertSame('أنت تنوب عن أحد زملائك', $data['subjectAr']);
        self::assertStringNotContainsString('colleague', $data['bodyAr']);
    }

    public function testThePersonAndTheAdministratorsHearOnceThatTheStandInIsGone(): void
    {
        $this->handOver(self::OMAR);
        $this->pdo->exec('DELETE FROM notifications');
        self::assertSame(0, $this->job->handle([])['told'], 'Omar is still there');

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::OMAR);
        self::assertSame(2, $this->job->handle([])['told']);
        self::assertSame(
            [[self::DANA, "Omar Khalil can't stand in for you any more"], [self::OWNER, 'Nobody stands in for Dana Saleh now']],
            array_map(static fn (array $n): array => [$n[0], $n[2]], $this->told()),
        );
        self::assertSame(0, $this->job->handle([])['told'], 'once');

        // Somebody else chosen, and gone too: that is news again.
        $this->handOver(self::COLLEAGUE);
        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = " . self::COLLEAGUE);
        self::assertSame(2, $this->job->handle([])['told'], 'an account switched off counts as gone');
    }

    public function testNobodyIsToldOnceThePersonIsBackOrGoneThemselves(): void
    {
        $this->handOver(self::OMAR);
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = ' . self::OMAR);
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::DANA);
        self::assertSame(0, $this->job->handle([])['told'], 'Dana has left as well');

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = " . self::DANA);
        (new AwayService($this->pdo))->end(self::TENANT, self::DANA);
        self::assertSame(0, $this->job->handle([])['told'], 'Dana is back');
    }

    private function handOver(int $to, int $days = 5, int $startsIn = 0): int
    {
        $request = new Request('PUT', '/api/me/away', ['Content-Type' => 'application/json'], (string) json_encode([
            'delegateProfileId' => $to,
            'startsOn' => gmdate('Y-m-d', time() + $startsIn * 86400),
            'backOn' => gmdate('Y-m-d', time() + $days * 86400),
            'covers' => ['flows'],
        ]));
        $request->user = (object) ['profile_id' => self::DANA];

        return $this->api->set($request)->getStatusCode();
    }

    private function comeBack(): int
    {
        $request = new Request('DELETE', '/api/me/away');
        $request->user = (object) ['profile_id' => self::DANA];

        return $this->api->end($request)->getStatusCode();
    }

    /** @return list<array{0: int, 1: string, 2: string, 3: string, 4: string}> */
    private function told(): array
    {
        $stmt = $this->pdo->query('SELECT recipient_profile_id, type, subject, body, data FROM notifications ORDER BY id');
        self::assertNotFalse($stmt);

        return array_map(static fn (array $n): array => [(int) $n[0], (string) $n[1], (string) $n[2], (string) $n[3], (string) $n[4]], array_values($stmt->fetchAll(PDO::FETCH_NUM)));
    }
}
