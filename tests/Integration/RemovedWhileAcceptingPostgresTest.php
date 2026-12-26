<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;

/**
 * Somebody accepts an invitation while an administrator takes them out
 * (WHIT-1979): whoever comes first, they end up outside, and nobody gets an
 * error. SQLite lets one writer in at a time, so there is nothing to prove there.
 */
final class RemovedWhileAcceptingPostgresTest extends TestCase
{
    private const TOKEN = 'sent-before';

    private PDO $pdo;
    private int $tenant;
    private int $admin;
    private int $person;
    /** @var array{0: resource, 1: resource}|null The second process and what it says. */
    private ?array $second = null;

    protected function setUp(): void
    {
        if ($this->env('PHPUNIT_PG_DSN', '') === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Northwind', 'northwind', NOW())");
        $this->tenant = (int) $this->pdo->lastInsertId();
        $this->admin = $this->person('Sara Haddad', 'sara@northwind.example', 'admin', 'active');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($this->second !== null) {
            proc_terminate($this->second[0]);
        }
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    /** @return array<string, array{string}> */
    public static function places(): array
    {
        return ['a member already' => ['active'], 'asked in, not here yet' => ['invited']];
    }

    #[DataProvider('places')]
    public function testTheRemovalComesFirst(string $status): void
    {
        $this->invite($status);
        $this->pdo->beginTransaction();
        self::assertSame(200, $this->remove());
        $this->start('accept');
        $this->pdo->commit();

        self::assertSame(InvitationService::ACCEPT_INVALID, $this->answer());
        $this->assertOutside(InvitationService::STATUS_REVOKED);
    }

    #[DataProvider('places')]
    public function testTheAcceptanceComesFirst(string $status): void
    {
        $this->invite($status);
        $this->pdo->beginTransaction();
        $this->accept($status);
        $this->start('remove');
        $this->pdo->commit();

        self::assertSame('200', $this->answer());
        $this->assertOutside(InvitationService::STATUS_ACCEPTED);
    }

    /** Both hold on to the invitation first, so neither waits for the other for ever. */
    #[DataProvider('places')]
    public function testTheRemovalComesInTheMiddleOfTheAcceptance(string $status): void
    {
        $this->invite($status);
        $this->pdo->beginTransaction();
        // As accept() begins.
        $this->pdo->exec('UPDATE invitations SET updated_at = updated_at');
        $this->start('remove');
        $this->accept($status);
        $this->pdo->commit();

        self::assertSame('200', $this->answer());
        $this->assertOutside(InvitationService::STATUS_ACCEPTED);
    }

    private function assertOutside(string $invitation): void
    {
        self::assertSame('0', $this->value("SELECT COUNT(*) FROM memberships WHERE profile_id = {$this->person} AND tenant_id = {$this->tenant}"));
        self::assertSame($invitation, $this->value('SELECT status FROM invitations'));
    }

    private function accept(string $status): void
    {
        self::assertSame(
            $status === 'active' ? InvitationService::ACCEPT_ALREADY_MEMBER : InvitationService::ACCEPT_JOINED,
            (new InvitationService($this->pdo, new ProfileProvisioner($this->pdo)))->accept(self::TOKEN, null)['result']
        );
    }

    private function remove(): int
    {
        TenantContext::setTenantId($this->tenant);
        $request = new Request('DELETE', '/api/users/' . $this->person, [], '');
        $request->user = (object) ['profile_id' => $this->admin, 'active_tenant_id' => $this->tenant];

        return (new UsersApiHandler($this->pdo, new HookManager()))->delete($request, ['id' => (string) $this->person])->getStatusCode();
    }

    /** The second one, on a connection of its own, until it waits for the first. */
    private function start(string $do): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/removed-while-accepting-worker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        self::assertIsResource($process);
        $this->second = [$process, $pipes[1]];
        fwrite($pipes[0], json_encode([
            'dsn' => (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $this->value('SELECT current_database()'), $this->env('PHPUNIT_PG_DSN', '')),
            'user' => $this->env('PHPUNIT_PG_USER', 'whity'),
            'password' => $this->env('PHPUNIT_PG_PASSWORD', 'whity_dev'),
            'schema' => $this->value('SELECT current_schema()'),
            'do' => $do, 'tenant' => $this->tenant, 'admin' => $this->admin, 'person' => $this->person, 'token' => self::TOKEN,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        $until = microtime(true) + 30;
        do {
            usleep(50_000);
            // Inside a transaction the list of connections stays as first read.
            $this->pdo->query('SELECT pg_stat_clear_snapshot()');
            $waits = $this->value("SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'second-at-once' AND wait_event_type = 'Lock'");
        } while ($waits === '0' && proc_get_status($process)['running'] && microtime(true) < $until);
        self::assertSame('1', $waits, 'the second one waits for the first');
    }

    private function answer(): string
    {
        self::assertNotNull($this->second);
        $said = trim((string) stream_get_contents($this->second[1]));
        proc_close($this->second[0]);
        $this->second = null;

        return $said;
    }

    private function invite(string $status): void
    {
        $this->person = $this->person('Lina Odeh', 'lina@example.test', 'user', $status);
        $this->pdo->prepare(
            "INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, expires_at, created_at, updated_at)
             SELECT tenant_id, 'lina@example.test', role_id, ?, 'pending', '2090-01-01 00:00:00', NOW(), NOW() FROM memberships WHERE profile_id = ?"
        )->execute([hash('sha256', self::TOKEN), $this->person]);
    }

    private function person(string $name, string $email, string $role, string $status): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (?, 'x', false, NULL, 0, 0, 'active', NOW(), NOW())"
        )->execute([$name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES (?, ?, TRUE, TRUE, 'link', NOW())")->execute([$id, $email]);
        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             SELECT ?, ?, id, ?, NOW() FROM roles WHERE name = ? AND tenant_id IS NULL ORDER BY id LIMIT 1'
        )->execute([$id, $this->tenant, $status, $role]);

        return $id;
    }

    private function value(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }

    private function env(string $name, string $default): string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
