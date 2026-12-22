<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\WorkspaceFromPath;
use Whity\Auth\RoleChecker;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Platform\InWorkspace;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Request;
use Whity\Core\Scheduler\ScheduledJobRepository;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\Export\WorkspaceExportJob;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceCreator;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\OwnershipException;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Http\Middleware\ClosedWorkspaces;
use Whity\Sdk\Http\Response;

/**
 * A workspace that is closing (WHIT-1368): Northwind closes, Orbit stays open.
 * Sara owns Northwind, Omar works there and owns Orbit.
 */
final class ClosedWorkspacesRealEngineTest extends TestCase
{
    private PDO $pdo;
    private WorkspaceLifecycle $lifecycle;
    private ClosedWorkspaces $door;
    private int $northwind;
    private int $orbit;
    private int $sara;
    private int $omar;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $settings = $this->settings();
        $settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'true');
        $this->sara = $this->profile('Sara Haddad');
        $this->omar = $this->profile('Omar Nasser');
        $creator = new WorkspaceCreator($this->pdo, $settings);
        $this->northwind = (int) $creator->createFor($this->sara, 'Northwind')['tenant_id'];
        $this->orbit = (int) $creator->createFor($this->omar, 'Orbit')['tenant_id'];
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (:p, :t, (SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL), 'active')")
            ->execute([':p' => $this->omar, ':t' => $this->northwind]);
        $this->lifecycle = new WorkspaceLifecycle($this->pdo);
        $this->door = new ClosedWorkspaces($this->lifecycle, new WorkspaceOwners($this->pdo));
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::useGate(null);
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    // ── requests ────────────────────────────────────────────────────────────

    public function testNothingIsRefusedWhileBothAreOpen(): void
    {
        foreach ([$this->northwind, $this->orbit] as $id) {
            self::assertSame(200, $this->enter($id, '/api/v1/contacts', 'POST', $this->omar)->getStatusCode());
            self::assertSame(200, $this->enter($id, '/api/v1/public/booking/x')->getStatusCode());
        }
    }

    public function testAnOwnerReadsAndNobodyWrites(): void
    {
        $this->close($this->northwind);

        self::assertSame(200, $this->enter($this->northwind, '/api/v1/contacts', 'GET', $this->sara)->getStatusCode());
        $write = $this->enter($this->northwind, '/api/v1/contacts', 'POST', $this->sara);
        self::assertSame(403, $write->getStatusCode());
        self::assertSame('workspace_closing', $this->body($write)['code'] ?? $this->body($write)['details']['code'] ?? null);

        $member = $this->enter($this->northwind, '/api/v1/contacts', 'GET', $this->omar);
        self::assertSame(403, $member->getStatusCode());
        self::assertStringContainsString('Sara Haddad', $member->getBody(), 'whom to ask');

        // The other workspace does not notice.
        self::assertSame(200, $this->enter($this->orbit, '/api/v1/contacts', 'POST', $this->omar)->getStatusCode());
    }

    public function testAPrivatePersonIsNotToldTheOwnersNames(): void
    {
        $this->pdo->prepare("UPDATE memberships SET kind = 'customer' WHERE profile_id = :p AND tenant_id = :t")->execute([':p' => $this->omar, ':t' => $this->northwind]);
        $this->close($this->northwind);

        $refused = $this->enter($this->northwind, '/api/v1/contacts', 'GET', $this->omar);
        self::assertSame(403, $refused->getStatusCode());
        self::assertStringNotContainsString('Sara', $refused->getBody());
    }

    public function testAMemberCanStillSwitchAwayAndSeeTheirWorkspaces(): void
    {
        $this->close($this->northwind);
        foreach ([['/api/v1/me', 'GET'], ['/api/v1/me/workspaces', 'GET'], ['/api/v1/auth/switch-tenant', 'POST'], ['/api/v1/auth/logout', 'POST']] as [$path, $method]) {
            self::assertSame(200, $this->enter($this->northwind, $path, $method, $this->omar)->getStatusCode(), $path);
        }
        // Whole segments only, and /me is one path, not everything under it.
        foreach (['/api/v1/me/workspacesx', '/api/v1/me/notifications', '/api/v1/authx'] as $path) {
            self::assertSame(403, $this->enter($this->northwind, $path, 'GET', $this->omar)->getStatusCode(), $path);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function anonymous(): iterable
    {
        yield 'a page' => ['/api/v1/public/booking/northwind', 404];
        yield 'a message coming in' => ['/api/v1/public/messages/inbound/sms/northwind', 503];
        yield 'a chat webhook' => ['/api/v1/public/chat-webhooks/abc', 503];
        yield 'a connected app' => ['/mcp', 403];
    }

    #[DataProvider('anonymous')]
    public function testNobodyElseGetsIn(string $path, int $status): void
    {
        $this->close($this->northwind);
        self::assertSame($status, $this->enter($this->northwind, $path, 'POST')->getStatusCode());
        self::assertSame(200, $this->enter($this->orbit, $path, 'POST')->getStatusCode());
    }

    public function testAHandlerThatHidesTheRefusalStillAnswersIt(): void
    {
        $this->close($this->northwind);
        $answer = $this->door->handle(new Request('GET', '/api/v1/public/chat/northwind'), function (): Response {
            try {
                TenantContext::assertOpen($this->northwind);
            } catch (\Throwable) {
                return Response::json(['data' => ['accepted' => true]], 202);
            }

            return Response::json([], 200);
        });
        self::assertSame(404, $answer->getStatusCode());
    }

    public function testASessionInAnotherWorkspaceOpensNothingHere(): void
    {
        $this->close($this->northwind);
        // Sara owns it, but this session is not in it: a public page is closed to her too.
        $answer = $this->door->handle($this->request('/api/v1/public/booking/northwind', 'GET', $this->sara, $this->orbit), fn (): Response => $this->entered($this->northwind));
        self::assertNotSame(200, $answer->getStatusCode());
    }

    public function testCoresOwnWorkInTheWorkspaceIsNotAWayIn(): void
    {
        $this->close($this->northwind);
        $answer = $this->door->handle($this->request('/api/v1/customer/orders', 'GET', $this->omar, $this->orbit), function (): Response {
            TenantContext::setTenantId($this->orbit);

            return Response::json(['in' => InWorkspace::run($this->northwind, static fn (): ?int => TenantContext::getTenantId()), 'back' => TenantContext::getTenantId()]);
        });
        self::assertSame(200, $answer->getStatusCode());
        self::assertSame(['in' => $this->northwind, 'back' => $this->orbit], $this->body($answer));
    }

    public function testTheGateIsGoneAfterTheRequest(): void
    {
        $this->close($this->northwind);
        $this->enter($this->northwind, '/api/v1/public/booking/x');
        TenantContext::reset();
        TenantContext::setTenantId($this->northwind);
        self::assertSame($this->northwind, TenantContext::getTenantId(), 'a worker has no gate');
    }

    public function testAFailureToReadIsNotTakenForOpen(): void
    {
        $broken = new WorkspaceLifecycle(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->expectException(PDOException::class);
        $broken->isOpen(1);
    }

    public function testAnOldDatabaseReadsAsOpen(): void
    {
        $old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $old->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT)');
        self::assertTrue((new WorkspaceLifecycle($old))->isOpen(1));
    }

    // ── from My workspaces, whichever workspace the session is in ───────────

    public function testNothingChangesInItFromMyWorkspacesExceptTheDeletionItself(): void
    {
        $path = new WorkspaceFromPath($this->pdo, null, null, $this->lifecycle);
        $request = $this->request('/api/v1/me/workspaces/x', 'POST', $this->sara, $this->orbit);
        $at = [WorkspaceFromPath::PARAM => (string) $this->northwind];
        self::assertIsArray($path->enterAsOwner($request, $at));

        $this->close($this->northwind);
        $refused = $path->enterAsOwner($request, $at);
        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(403, $refused->getStatusCode());
        self::assertIsArray($path->enter($request, $at, false), 'reading still works');
        self::assertIsArray($path->enter($request, $at, true, whileClosing: true));
        self::assertIsArray($path->see($request, $at), 'and so does leaving');
    }

    /** An offer is answered by its own number, so no path says which workspace it is about. */
    public function testNobodyBecomesAnOwnerOfItAndTheOfferWaits(): void
    {
        $ownership = new WorkspaceOwnership($this->pdo);
        $offer = $ownership->offer($this->northwind, $this->sara, $this->omar, WorkspaceOwnership::KIND_CO_OWNER);
        self::assertCount(1, $ownership->openForPerson($this->omar));

        $this->close($this->northwind);
        self::assertSame([], $ownership->openForPerson($this->omar));
        try {
            $ownership->accept($offer['id'], $this->omar);
            self::fail('an offer was accepted in a closed workspace');
        } catch (OwnershipException $e) {
            self::assertSame(OwnershipException::NOT_OPEN, $e->getMessage());
        }
        self::assertFalse((new WorkspaceOwners($this->pdo))->isOwner($this->northwind, $this->omar));

        $this->keep($this->northwind);
        $ownership->accept($offer['id'], $this->omar);
        self::assertTrue((new WorkspaceOwners($this->pdo))->isOwner($this->northwind, $this->omar));
    }

    public function testOnlyOwnersMaySignInToIt(): void
    {
        self::assertTrue($this->lifecycle->admits($this->northwind, $this->omar));
        $this->close($this->northwind);
        self::assertTrue($this->lifecycle->admits($this->northwind, $this->sara));
        self::assertFalse($this->lifecycle->admits($this->northwind, $this->omar));
        $this->purge($this->northwind);
        self::assertFalse($this->lifecycle->admits($this->northwind, $this->sara));
        $told = $this->lifecycle->refusalFor($this->northwind, $this->sara);
        self::assertSame([], $told['more'] ?? null, 'like a workspace that does not exist');
    }

    // ── workers ─────────────────────────────────────────────────────────────

    public function testItsJobsWaitUntouchedAndTheOwnersCopyIsStillMade(): void
    {
        $jobs = new JobRepository($this->pdo);
        $this->pdo->exec('DELETE FROM jobs');
        $waiting = $jobs->enqueue($this->northwind, 'demo.job', []);
        $this->close($this->northwind);

        self::assertNull($jobs->reserve());
        $row = $jobs->find($this->northwind, (int) $waiting);
        self::assertSame(['pending', 0], [$row['status'] ?? null, (int) ($row['attempts'] ?? -1)]);

        $jobs->enqueue($this->orbit, 'demo.job', []);
        self::assertSame($this->orbit, (int) (self::next($jobs)['tenant_id'] ?? 0));
        $jobs->enqueue($this->northwind, WorkspaceExportJob::NAME, []);
        self::assertSame(WorkspaceExportJob::NAME, self::next($jobs)['name'] ?? null);

        $this->keep($this->northwind);
        self::assertSame($waiting, (int) (self::next($jobs)['id'] ?? 0));

        $jobs->enqueue($this->northwind, WorkspaceExportJob::NAME, []);
        $this->close($this->northwind);
        $this->purge($this->northwind);
        self::assertNull($jobs->reserve(), 'nothing at all once it is being deleted');
    }

    public function testItsEventsAndSchedulesWait(): void
    {
        $events = new DomainEventStore($this->pdo);
        $this->pdo->exec('DELETE FROM event_outbox');
        $schedules = new ScheduledJobRepository($this->pdo);
        $this->pdo->exec('DELETE FROM scheduled_jobs');
        foreach ([$this->northwind, $this->orbit] as $id) {
            $events->append($id, 'demo.happened', []);
            $this->pdo->prepare("INSERT INTO scheduled_jobs (tenant_id, name, cron_expression, next_run_at) VALUES (:t, 'demo.job', '* * * * *', '2020-01-01 00:00:00')")->execute([':t' => $id]);
        }
        $this->close($this->northwind);

        self::assertSame([$this->orbit], array_map('intval', array_column($schedules->claimDue('2030-01-01 00:00:00'), 'tenant_id')));
        self::assertSame($this->orbit, (int) (self::next($events)['tenant_id'] ?? 0));
        self::assertNull($events->reserve());
        $this->keep($this->northwind);
        self::assertSame($this->northwind, (int) (self::next($events)['tenant_id'] ?? 0));
    }

    public function testItSendsNoEmail(): void
    {
        $gate = new EmailGate($this->settings(), $this->pdo);
        $this->close($this->northwind);
        self::assertFalse($gate->allows($this->northwind, $this->omar, 'calendar.reminder'));
        self::assertTrue($gate->allows($this->orbit, $this->omar, 'calendar.reminder'));
        self::assertTrue($gate->allows($this->northwind, $this->omar, 'security.sign_in'));
    }

    // ── the database's own checks ───────────────────────────────────────────

    public function testTheDatabaseHoldsTheOrder(): void
    {
        $this->refused("UPDATE tenants SET lifecycle = 'purging' WHERE id = {$this->northwind}", 'straight from active');
        $this->refused("UPDATE tenants SET lifecycle = 'deleted' WHERE id = {$this->northwind}", 'straight to deleted');
        $this->refused("UPDATE tenants SET lifecycle = 'closing' WHERE id = {$this->northwind}", 'without a date');
        $this->refused("UPDATE tenants SET lifecycle = 'closing', deletion_purge_at = '2020-01-01 00:00:00' WHERE id = 0", 'the System workspace');

        $this->close($this->northwind, '+1 day');
        $this->refused("UPDATE tenants SET lifecycle = 'purging' WHERE id = {$this->northwind}", 'before its date');
        // Not even by moving the date in the same statement.
        $this->refused("UPDATE tenants SET lifecycle = 'purging', deletion_purge_at = '2020-01-01 00:00:00' WHERE id = {$this->northwind}", 'moving the date');

        $this->keep($this->northwind);
        $this->close($this->northwind);
        $this->purge($this->northwind);
        $this->refused("UPDATE tenants SET lifecycle = 'active' WHERE id = {$this->northwind}", 'back from purging');
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'deleted' WHERE id = {$this->northwind}");
        $this->refused("UPDATE tenants SET lifecycle = 'active' WHERE id = {$this->northwind}", 'back from deleted');
        self::assertSame(WorkspaceLifecycle::ACTIVE, $this->lifecycle->stateOf($this->orbit)['state']);
    }

    public function testALedgerOpensOnlyForTheWorkspaceBeingPurged(): void
    {
        foreach ([$this->northwind, $this->orbit] as $id) {
            $this->pdo->prepare("INSERT INTO state_changes (tenant_id, subject, subject_id, from_state, to_state, by_kind) VALUES (:t, 'order', 1, 'a', 'b', 'system')")->execute([':t' => $id]);
        }
        $delete = fn (int $id): string => "DELETE FROM state_changes WHERE tenant_id = {$id}";
        $this->refused($delete($this->northwind), 'active');
        $this->close($this->northwind);
        $this->refused($delete($this->northwind), 'closing');
        $this->purge($this->northwind);
        $this->refused("UPDATE state_changes SET to_state = 'c' WHERE tenant_id = {$this->northwind}", 'still never changed');
        self::assertSame(1, $this->pdo->exec($delete($this->northwind)));
        $this->refused($delete($this->orbit), 'the other workspace');
    }

    /** A new use of `askGate: false` is a way past the gate, so it is listed here first. */
    public function testOnlyCoresOwnWorkGoesPastTheGate(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'askGate: false')) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($found);
        self::assertSame(['src/Core/Payments/PaymentIntents.php', 'src/Core/Platform/InWorkspace.php'], $found);
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function enter(int $tenantId, string $path, string $method = 'GET', ?int $as = null): Response
    {
        TenantContext::reset();

        return $this->door->handle($this->request($path, $method, $as, $tenantId), fn (): Response => $this->entered($tenantId));
    }

    private function entered(int $tenantId): Response
    {
        TenantContext::setTenantId($tenantId);

        return Response::json(['data' => 'in']);
    }

    private function request(string $path, string $method, ?int $as, int $activeTenant): Request
    {
        $request = new Request($method, $path);
        if ($as !== null) {
            $request->setAttribute(\Whity\Sdk\Http\Request::ATTR_JWT_CLAIMS, ['profile_id' => $as, 'active_tenant_id' => $activeTenant]);
            $request->user = (object) ['profile_id' => $as];
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);

        return is_array($body) ? $body : [];
    }

    private function close(int $tenantId, string $purge = '-1 minute'): void
    {
        $this->pdo->prepare("UPDATE tenants SET lifecycle = 'closing', deletion_purge_at = :at WHERE id = :id")
            ->execute([':at' => gmdate('Y-m-d H:i:s', (int) strtotime($purge)), ':id' => $tenantId]);
    }

    private function keep(int $tenantId): void
    {
        $this->pdo->prepare("UPDATE tenants SET lifecycle = 'active', deletion_purge_at = NULL WHERE id = :id")->execute([':id' => $tenantId]);
    }

    private function purge(int $tenantId): void
    {
        $this->pdo->prepare("UPDATE tenants SET lifecycle = 'purging' WHERE id = :id")->execute([':id' => $tenantId]);
    }

    /** @return array<string, mixed> */
    private static function next(JobRepository|DomainEventStore $queue): array
    {
        return $queue->reserve() ?? [];
    }

    private function refused(string $sql, string $why): void
    {
        try {
            $this->pdo->exec($sql);
        } catch (PDOException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('The database let it through: ' . $why);
    }

    private function profile(string $name): int
    {
        $this->pdo->prepare("INSERT INTO profiles (display_name, password_hash, status) VALUES (:n, 'x', 'active')")->execute([':n' => $name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function settings(): SettingsService
    {
        return new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
    }
}
