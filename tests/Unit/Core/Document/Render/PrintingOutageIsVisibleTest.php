<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Render;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRenderServiceClient;
use Whity\Api\HealthApiHandler;
use Whity\Cli\Commands\RenderCheckCommand;
use Whity\Core\Document\Render\PrintingStatus;
use Whity\Core\Document\Render\RenderReadiness;
use Whity\Core\Document\Render\RenderServiceClient;
use Whity\Core\Document\Render\RenderServiceClientInterface;
use Whity\Core\Health\HealthProbe;
use Whity\Core\Health\HealthSampleRepository;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Request;
use Whity\Database\Database;

/**
 * The outage this was built after (WHIT-1720): a renderer several apps shared
 * was moved to a release one of them refuses. The renderer was up and healthy,
 * so every check stayed green while every print in that app failed, and a
 * person found it. Each place that could have said so must now say so.
 */
final class PrintingOutageIsVisibleTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    private string $file;
    private PDO $pdo;

    protected function setUp(): void
    {
        RenderServiceClient::resetReadinessCache();
        AfterResponse::reset();
        $this->file = sys_get_temp_dir() . '/whity-printing-test-' . bin2hex(random_bytes(6)) . '.json';
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE health_samples (id INTEGER PRIMARY KEY AUTOINCREMENT, component TEXT, status TEXT, source TEXT, latency_ms INTEGER, detail TEXT, observed_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec('CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT)');
    }

    protected function tearDown(): void
    {
        RenderServiceClient::resetReadinessCache();
        AfterResponse::reset();
        @unlink($this->file);
    }

    /** The real client, in front of a healthy renderer of another release. */
    private function movedRenderer(int $oldest, int $current): RenderServiceClient
    {
        $get = static fn (string $url): array => str_ends_with($url, '/health')
            ? [200, (string) json_encode(['status' => 'ok', 'core_version' => '9.9.9', 'render_contract_oldest' => $oldest, 'render_contract' => $current])]
            : [204, ''];

        return new RenderServiceClient('http://render:8130', self::SECRET, 30, 1024, $get, '0.3.0', 3);
    }

    /** @return array{0: string, 1: string} the recorded status and its detail */
    private function probed(RenderServiceClientInterface $client): array
    {
        $this->pdo->exec('DELETE FROM health_samples');
        (new HealthProbe($this->pdo, new HealthSampleRepository($this->pdo), $client))->runAll();
        $statement = $this->pdo->query("SELECT status, detail FROM health_samples WHERE component = 'render'");
        self::assertNotFalse($statement);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return [(string) $row['status'], (string) $row['detail']];
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function health(PrintingStatus $printing): array
    {
        $database = Database::withFactory(static fn (): PDO => new PDO('sqlite::memory:'));
        $response = (new HealthApiHandler($database, null, $printing))->handle(new Request('GET', '/api/health'));

        return [$response->getStatusCode(), (array) json_decode($response->getBody(), true), $response->getBody()];
    }

    /** @return array{0: int, 1: string, 2: list<string|null>} the exit code, the output, the addresses asked */
    private function check(RenderServiceClientInterface $client, string ...$argv): array
    {
        $asked = [];
        $command = new RenderCheckCommand(static function (?string $url) use ($client, &$asked): RenderServiceClientInterface {
            $asked[] = $url;

            return $client;
        });
        ob_start();
        try {
            $exit = $command->execute(array_values($argv));
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output, $asked];
    }

    private function printing(RenderServiceClientInterface $client, bool $switchedOn = true): PrintingStatus
    {
        return new PrintingStatus($client, static fn (): bool => $switchedOn, $this->file);
    }

    public function testARendererMovedToAReleaseTheAppRefusesIsSeenEverywhere(): void
    {
        $moved = $this->movedRenderer(4, 4);

        [$status, $detail] = $this->probed($moved);
        self::assertSame('down', $status);
        self::assertStringContainsString('9.9.9', $detail);
        self::assertStringContainsString('too new', $detail);

        $printing = $this->printing($moved);
        $printing->refresh();
        [$code, $body, $raw] = $this->health($printing);
        self::assertSame('down', $body['printing']);
        // The app itself is up: its container's own health check stays green.
        self::assertSame([200, 'ok'], [$code, $body['status']]);
        // One public word; the reason is the operator's.
        self::assertStringNotContainsString('9.9.9', $raw);
        self::assertStringNotContainsString('render:8130', $raw);

        [$exit, $output] = $this->check($moved, '--url=http://render-next:8130');
        self::assertSame(1, $exit);
        self::assertStringContainsString('too new', $output);
        self::assertStringNotContainsString(self::SECRET, $output . $detail . $raw);
    }

    public function testTheSameMoveIsFineWhenTheNewReleaseServesTheApp(): void
    {
        $moved = $this->movedRenderer(2, 4);

        self::assertSame('operational', $this->probed($moved)[0]);
        self::assertSame('ok', $this->printing($moved)->refresh());
        self::assertSame(0, $this->check($moved)[0]);
    }

    public function testAnAppWithoutPrintingIsNotDown(): void
    {
        $none = new RenderServiceClient('http://render:8130', '');

        self::assertSame('unknown', $this->probed($none)[0]);
        $printing = $this->printing($none);
        $printing->refresh();
        [$code, $body] = $this->health($printing);
        self::assertSame([200, 'off'], [$code, $body['printing']]);
    }

    public function testPrintingSwitchedOffByAnAdministratorIsNotDown(): void
    {
        $this->pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('documents.render_enabled', 'false')");
        $moved = $this->movedRenderer(4, 4);

        [$status, $detail] = $this->probed($moved);
        self::assertSame('unknown', $status);
        self::assertStringContainsString('switched off', $detail);
        self::assertSame('off', $this->printing($moved, false)->refresh());
    }

    public function testTheHealthEndpointNeverWaitsForTheRenderer(): void
    {
        $asked = 0;
        $client = new RenderServiceClient('http://render:8130', self::SECRET, 30, 1024, static function () use (&$asked): ?array {
            $asked++;

            return null;
        });
        $printing = $this->printing($client);

        self::assertSame('unknown', $this->health($printing)[1]['printing']);
        self::assertSame(0, $asked, 'the renderer was asked while the response was being built');

        AfterResponse::run(false);
        self::assertSame(1, $asked);
        // Another worker of the same app has the answer too, and asks nothing.
        self::assertSame('down', $this->health($this->printing($client))[1]['printing']);
        AfterResponse::run(false);
        self::assertSame(1, $asked);
    }

    public function testAnOldAnswerIsRefreshedAndAVeryOldOneIsNotGiven(): void
    {
        // A new object each time, as another worker would have.
        $current = fn (): string => $this->printing($this->movedRenderer(4, 4))->current();
        $kept = [];
        foreach (['fresh' => 1, 'old' => 60, 'very old' => 3600] as $name => $age) {
            file_put_contents($this->file, (string) json_encode(['state' => 'ok', 'at' => time() - $age]));
            $kept[$name] = $current();
            AfterResponse::run(false);
            $kept[$name . ', next'] = $current();
        }
        file_put_contents($this->file, 'nonsense');
        $kept['nonsense'] = $current();

        self::assertSame([
            'fresh' => 'ok',
            'fresh, next' => 'ok',
            'old' => 'ok',
            'old, next' => 'down',
            'very old' => 'unknown',
            'very old, next' => 'down',
            'nonsense' => 'unknown',
        ], $kept);
    }

    public function testCheckPrintsOneRealPageWhenAsked(): void
    {
        $client = new FakeRenderServiceClient();
        self::assertSame(0, $this->check($client)[0]);
        self::assertCount(0, $client->calls);

        self::assertSame(0, $this->check($client, '--print')[0]);
        self::assertCount(1, $client->flowCalls);

        $client->throwOnRender = true;
        [$exit, $output] = $this->check($client, '--print');
        self::assertSame(1, $exit);
        self::assertStringContainsString('did not print', $output);

        $client->throwOnRender = false;
        $client->flowPageCount = 2;
        self::assertSame(1, $this->check($client, '--print')[0]);
    }

    public function testCheckAsksTheAddressItWasGivenAndNeverPrintsWithARefusedOne(): void
    {
        $client = new FakeRenderServiceClient();
        self::assertSame(['http://render-next:8130'], $this->check($client, '--url=http://render-next:8130')[2]);
        self::assertSame([null], $this->check($client)[2]);

        $client->readiness = RenderReadiness::versionMismatch('0.3.0', '9.9.9');
        self::assertSame(1, $this->check($client, '--print')[0]);
        self::assertCount(0, $client->calls);
    }

    public function testCheckRefusesWhatItDoesNotUnderstandInsteadOfCheckingSomethingElse(): void
    {
        foreach (['--url', '--url=', '--url=render-next:8130', '--url=http://user:pass@render:8130', '--ulr=http://render-next:8130', 'http://render-next:8130'] as $wrong) {
            [$exit, , $asked] = $this->check(new FakeRenderServiceClient(), $wrong);
            self::assertSame(2, $exit, $wrong);
            self::assertSame([], $asked);
        }
    }
}
