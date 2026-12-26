<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2154: "Take back" and the worker that sends what waited meet on one row, and
 * exactly one of them wins. Proved with two real PostgreSQL connections and the
 * order driven by hand: the first makes its move and holds the row, the second is
 * shown to wait for it, and once the first commits the second finds nothing left to
 * take. PostgreSQL only: SQLite lets one writer in at a time, so it proves nothing.
 */
final class HeldProposalClaimConcurrencyTest extends TestCase
{
    private const PERSON = 101;

    private PDO $a;
    private PDO $b;

    protected function setUp(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if (!is_string($dsn)) {
            self::markTestSkipped('Two connections to one PostgreSQL are needed.');
        }
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $this->a  = SchemaFromMigrations::make();
        $database = $this->scalar('SELECT current_database()');
        $schema   = $this->scalar('SELECT current_schema()');
        $this->b  = new PDO(
            preg_match('/\bdbname=/i', $dsn) === 1 ? (string) preg_replace('/\bdbname=[^;]*/i', 'dbname=' . $database, $dsn) : rtrim($dsn, ';') . ';dbname=' . $database,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $this->b->exec('SET search_path TO "' . $schema . '", public');
        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery')");
        $this->a->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES (101, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->a);
    }

    protected function tearDown(): void
    {
        foreach (['a', 'b'] as $connection) {
            if (isset($this->{$connection}) && $this->{$connection}->inTransaction()) {
                $this->{$connection}->rollBack();
            }
        }
        unset($this->b);
        TenantContext::reset();
    }

    public function testTheWorkerWinsWhenItCameFirst(): void
    {
        $id = $this->held();
        $this->race(
            fn (PDO $db): bool => (new AgentProposalRepository($db))->startHeld($id, 1),
            fn (PDO $db): bool => (new AgentProposalRepository($db))->takeBackHeld($id, 1, self::PERSON),
        );

        $row = (new AgentProposalRepository($this->a))->find($id, 1);
        self::assertSame('approved', $row['status'] ?? null);
        self::assertNotNull($row['run_started_at'] ?? null);
    }

    public function testThePersonWinsWhenTheyCameFirst(): void
    {
        $id = $this->held();
        $this->race(
            fn (PDO $db): bool => (new AgentProposalRepository($db))->takeBackHeld($id, 1, self::PERSON),
            fn (PDO $db): bool => (new AgentProposalRepository($db))->startHeld($id, 1),
        );

        $row = (new AgentProposalRepository($this->a))->find($id, 1);
        self::assertSame(['waiting', null, null, null], [$row['status'] ?? '', $row['run_after'] ?? null, $row['run_started_at'] ?? null, $row['held'] ?? null]);
    }

    public function testTwoWorkersNeverBothSendIt(): void
    {
        $id    = $this->held();
        $claim = fn (PDO $db): bool => (new AgentProposalRepository($db))->startHeld($id, 1);

        $this->race($claim, $claim);
    }

    /**
     * @param \Closure(PDO): bool $first
     * @param \Closure(PDO): bool $second
     */
    private function race(\Closure $first, \Closure $second): void
    {
        $this->a->beginTransaction();
        self::assertTrue($first($this->a), 'the first one moves it');

        $this->b->exec("SET lock_timeout = '300ms'");
        try {
            $second($this->b);
            self::fail('The second one has to wait for the first.');
        } catch (PDOException $e) {
            self::assertSame('55P03', $e->getCode(), 'it waits for the row');
        }

        $this->a->commit();
        $this->b->exec('SET lock_timeout = 0');
        self::assertFalse($second($this->b), 'nothing is left for the second one');
    }

    private function scalar(string $sql): string
    {
        $stmt = $this->a->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }

    /** One that was approved, and whose half hour is just over. */
    private function held(): int
    {
        $proposals = new AgentProposalRepository($this->a);
        $id = $proposals->create(1, 'jti-assistant', self::PERSON, 'post_api_accounting_invoices_id_send', ['id' => 12], ['tools:call'], ['invoices:write'], 'Send an invoice');
        self::assertTrue($proposals->decide($id, 1, self::PERSON, AgentProposalRepository::APPROVED, held: ['until' => gmdate('Y-m-d H:i:s', time() - 1), 'with' => ['kept' => [1]]]));

        return $id;
    }
}
