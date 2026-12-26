<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Plugin\Trust\PluginTrust;
use Whity\Core\Plugin\Trust\TrustedKeys;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/**
 * WHIT-2087: a plugin Whity blocks while one of its jobs runs starts no other,
 * in the same worker and with no restart: not one already waiting, not one the
 * running job queued, not the system workspace's, and not its own second try.
 */
final class BlockedPluginJobsRealEngineTest extends TestCase
{
    private const PLUGIN = 'BlockedMidway';

    private PDO $pdo;
    private JobRepository $jobs;
    private JobRegistry $registry;
    private JobRunner $runner;
    private string $bake;

    /** @var \ArrayObject<int, string> which jobs ran, in order */
    private \ArrayObject $ran;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Northwind', 'northwind')");
        $this->jobs = new JobRepository($this->pdo);
        $this->registry = new JobRegistry();
        $this->ran = new \ArrayObject();
        $this->runner = new JobRunner($this->jobs, $this->registry);
        $this->runner->setWorkspaceActivation(new CodePluginActivation($this->pdo));
        $this->bake = JobRegistry::canonicalName(self::PLUGIN, 'bake');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testNothingOfItStartsAfterTheJobThatWasRunning(): void
    {
        $this->plugin(function (string $which): void {
            if ($which === 'first') {
                $this->jobs->enqueue(1, $this->bake, ['which' => 'queued by the first']);
                $this->block();
            }
        });
        foreach ([[1, 'first'], [1, 'waiting'], [0, 'of the system workspace']] as [$tenant, $which]) {
            $this->jobs->enqueue($tenant, $this->bake, ['which' => $which]);
        }

        self::assertSame(4, $this->drain());

        self::assertSame(['first'], $this->ran->getArrayCopy());
        self::assertSame(['dead' => 3], $this->statuses(), 'the operator sees the three that never ran, and none is tried again');
    }

    public function testTheJobThatWasRunningGetsNoSecondTry(): void
    {
        $this->plugin(function (): void {
            $this->block();
            throw new \RuntimeException('failed after the block');
        });
        $id = (int) $this->jobs->enqueue(1, $this->bake, ['which' => 'first'], ['max_attempts' => 3]);
        $this->drain();
        self::assertSame(['pending' => 1], $this->statuses(), 'it waits for its second try');
        $this->pdo->prepare('UPDATE jobs SET available_at = ? WHERE id = ?')->execute(['2020-01-01 00:00:00', $id]);

        $this->drain();

        self::assertSame(['first'], $this->ran->getArrayCopy());
        self::assertSame(['dead' => 1], $this->statuses(), 'and no third');
    }

    /** @param \Closure(string): void $work */
    private function plugin(\Closure $work): void
    {
        $this->registry->registerFromSource(self::PLUGIN, ['bake' => new class ($this->ran, $work) implements JobInterface {
            /** @param \ArrayObject<int, string> $ran */
            public function __construct(private readonly \ArrayObject $ran, private readonly \Closure $work)
            {
            }

            public function handle(array $payload): array
            {
                $which = is_string($payload['which'] ?? null) ? $payload['which'] : '';
                $this->ran->append($which);
                ($this->work)($which);

                return [];
            }
        }]);
    }

    private function drain(): int
    {
        for ($done = 0; $done < 10 && $this->runner->processNext(); $done++) {
        }

        return $done;
    }

    /** @return array<string, int> */
    private function statuses(): array
    {
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS n FROM jobs WHERE name = ? GROUP BY status');
        $stmt->execute([$this->bake]);

        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** What the web side does when Whity's signed list blocks the plugin. */
    private function block(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $payload = (string) json_encode([
            'format' => PluginTrust::REVOCATIONS, 'sequence' => 1, 'issued_at' => time(), 'expires_at' => time() + 86400,
            'revoked' => [['plugin' => self::PLUGIN, 'version' => null, 'action' => 'kill', 'reason' => 'test']],
        ]);
        $applied = (new PluginTrust($this->pdo, new TrustedKeys([$public])))->applyRevocationList((string) json_encode([
            'key' => $public,
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached(PluginTrust::REVOCATIONS . "\n" . $payload, sodium_crypto_sign_secretkey($pair))),
        ]));
        self::assertTrue($applied['ok'], (string) json_encode($applied));
    }
}
