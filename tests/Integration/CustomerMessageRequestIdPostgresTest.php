<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;

/**
 * A customer's app sends the same message twice at the same moment (a retry
 * that overtakes the first try), for real: two PHP processes with their own
 * connections, let go together from one advisory lock, many times over. One
 * message is filed and the team is told once, whichever comes first; both
 * apps get the same message back (WHIT-2082).
 *
 * Needs PostgreSQL (PHPUNIT_PG_DSN). REQUEST_ID_ROUNDS sets the rounds
 * (default 25); REQUEST_ID_PHP adds arguments for the child processes.
 */
final class CustomerMessageRequestIdPostgresTest extends TestCase
{
    private PDO $db;

    /** @var list<array<int, resource>> */
    private array $phones = [];

    /** @var list<resource> */
    private array $procs = [];

    /** @var array<int, string> */
    private array $logs = [];
    private int $gate = 0;

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two sends at the same moment.');
        }
        $this->db = SchemaFromMigrations::make(true);
        $stmt = $this->db->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($stmt);
        $at = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $this->db->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->db->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (31, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->db);

        $childDsn = (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn);
        $extra = array_values(array_filter(explode(' ', (string) (getenv('REQUEST_ID_PHP') ?: ''))));
        $cmd = [PHP_BINARY, ...$extra, __DIR__ . '/request-id-worker.php', $childDsn, (string) $at['schema']];
        for ($i = 0; $i < 2; $i++) {
            $this->logs[$i] = (string) tempnam(sys_get_temp_dir(), 'phone');
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->logs[$i], 'w']], $pipes);
            self::assertIsResource($proc);
            $this->procs[] = $proc;
            $this->phones[] = $pipes;
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->query('SELECT pg_advisory_unlock_all()');
        }
        foreach ($this->phones as $pipes) {
            fclose($pipes[0]);
        }
        foreach ($this->procs as $proc) {
            proc_terminate($proc);
            proc_close($proc);
        }
        foreach ($this->logs as $log) {
            @unlink($log);
        }
    }

    public function testTheSameMessageSentTwiceAtOnceIsFiledOnceAndToldOnce(): void
    {
        $n = self::rounds();
        for ($i = 0; $i < $n; $i++) {
            $job = ['profile' => 31, 'text' => 'A reward was used and it was not me (' . $i . ').', 'request_id' => sprintf('same-%012d-0000', $i)];
            [$a, $b] = $this->together($job, $job);
            self::assertTrue($a['ok'] && $b['ok'], (string) json_encode([$a, $b]));
            self::assertSame($a['id'], $b['id'], 'both get the one message');
            self::assertSame(1, $a['told'] + $b['told'], 'the team is told once');
            self::assertSame(1, $this->filed($job['request_id']));
        }
    }

    /** Each order once on purpose: the phone that waits gets the first one back. */
    public function testEitherPhoneFirstFilesOneMessage(): void
    {
        foreach (['a waits' => [300, 0], 'b waits' => [0, 300]] as $round => [$waitA, $waitB]) {
            $job = ['profile' => 31, 'text' => 'Sent twice: ' . $round, 'request_id' => 'order-' . str_replace(' ', '-', $round) . '-000000'];
            [$a, $b] = $this->together($job + ['wait_ms' => $waitA], $job + ['wait_ms' => $waitB]);
            self::assertTrue($a['ok'] && $b['ok'], (string) json_encode([$a, $b]));
            self::assertSame($a['id'], $b['id'], $round);
            self::assertSame([$waitA === 0 ? 1 : 0, $waitB === 0 ? 1 : 0], [$a['told'], $b['told']], $round . ': the one that went first told the team');
            self::assertSame(1, $this->filed($job['request_id']));
        }
    }

    public function testOtherWordsUnderOneIdAtOnceFileOne(): void
    {
        for ($i = 0, $n = self::rounds(); $i < $n; $i++) {
            $id = sprintf('other-%012d-000', $i);
            [$a, $b] = $this->together(['profile' => 31, 'text' => 'One', 'request_id' => $id], ['profile' => 31, 'text' => 'Two', 'request_id' => $id]);
            self::assertSame(1, (int) $a['ok'] + (int) $b['ok'], (string) json_encode([$a, $b]));
            self::assertTrue(($a['conflict'] ?? false) || ($b['conflict'] ?? false), (string) json_encode([$a, $b]));
            self::assertSame(1, $this->filed($id));
        }
    }

    private static function rounds(): int
    {
        return max(1, (int) (getenv('REQUEST_ID_ROUNDS') ?: 25));
    }

    private function filed(string $requestId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM messages WHERE external_id = :e');
        $stmt->execute([':e' => \Whity\Core\Messaging\MessagingService::customerRequestId(31, $requestId)]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function together(array $first, array $second): array
    {
        $gate = 8_000_000 + ++$this->gate;
        $this->db->query("SELECT pg_advisory_lock($gate)");
        foreach ([$first, $second] as $i => $job) {
            fwrite($this->phones[$i][0], json_encode($job + ['gate' => $gate]) . "\n");
            fflush($this->phones[$i][0]);
        }
        foreach ($this->phones as $i => $pipes) {
            $line = trim((string) fgets($pipes[1]));
            if ($line !== 'ready') {
                self::fail('phone ' . $i . ' is not ready: ' . $line . ' ' . file_get_contents($this->logs[$i]));
            }
        }
        for ($tries = 0; $tries < 500; $tries++) {
            $waiting = $this->db->query("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND objid = $gate AND NOT granted");
            if ($waiting !== false && (int) $waiting->fetchColumn() === 2) {
                break;
            }
            usleep(2000);
        }
        $this->db->query("SELECT pg_advisory_unlock($gate)");
        $out = [];
        foreach ($this->phones as $i => $pipes) {
            $line = (string) fgets($pipes[1]);
            $out[] = json_decode($line !== '' ? $line : '{"error":"no answer"}', true, 512, JSON_THROW_ON_ERROR);
        }
        foreach ($out as $i => $r) {
            self::assertArrayNotHasKey('error', $r, json_encode($r) . ' ' . file_get_contents($this->logs[$i]));
        }

        return [$out[0], $out[1]];
    }
}
